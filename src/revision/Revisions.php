<?php

namespace skeeks\cms\revision;

use skeeks\cms\backend\BackendComponent;
use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsSiteRevision;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\Tree;
use skeeks\cms\web\SessionUser;
use Yii;
use yii\base\Component;
use yii\db\ActiveRecord;
use yii\db\PdoValue;
use yii\db\Query;
use yii\helpers\ArrayHelper;

/**
 * History of the texts a site is made of (`Yii::$app->siteRevisions`): the text of a section and of a record, the own header,
 * footer and CSS of a theme. Written on every save of these models, whoever saves them (HasRevisionsTrait).
 *
 * - The latest revision is the present value. The value before the first known change is kept as `initial`; a value put past the
 *   models (updateAll, SQL) is found at the next change and kept as `outside`. So whatever is replaced can be returned.
 * - Changes of the texts of one record go one after another (hold()): otherwise of two simultaneous saves nobody could tell which text
 *   each has replaced.
 * - An ordinary save never fails because of its history: the failure goes to the log. A change made here (replace, restore) is the
 *   other way round: without its history it is not made.
 * - Nothing is read when a page is shown; a save that does not touch these texts makes no query.
 *
 * Settings are properties of the application component. Test: tests/site-revisions-stand.php.
 */
class Revisions extends Component
{
    public const TREE = 'cms_tree';
    public const ELEMENT = 'cms_content_element';
    public const THEME = 'cms_theme';

    /** @var bool */
    public $enabled = true;
    /** @var int revisions of one text that are kept, the latest ones; at least 2 */
    public $limit = 50;
    /** @var int packed bytes of the history of one text: over it the oldest go earlier than by $limit, the latest two always stay */
    public $maxBytes = 3145728;
    /** @var int the longest text replace() and restore() write */
    public $maxTextBytes = 2097152;
    /** @var string[] what is kept of a section: its texts and what packages add. The added ones are changed as a whole, never by pieces */
    public $treeFields = self::RECORD_FIELDS;
    /** @var string[] what is kept of a record, the same way */
    public $elementFields = self::RECORD_FIELDS;
    /** @var array [package code => callable(ActiveRecord $model, string $field, ?string $value, string $kind): void], $kind of CmsSiteRevision: a change or a return; asked under the locks before replace(), set() and restore() write; refuses with an exception */
    public $guards = [];
    /** @var string[] settings of a theme that are texts */
    public $themeFields = ['header_custom_html', 'footer_custom_html', 'css_code'];
    /** @var bool keep changes of products made by console programs (imports, synchronization): they rewrite whole catalogs */
    public $productsFromConsole = false;
    /** @var int days the history of a deleted record stays */
    public $orphanDays = 30;
    /** @var array [package code => callable(int[] $ids): int[]] which of these revisions the limits must not remove: something still leads to them */
    public $keepers = [];

    /** The fingerprint of a value that is not set. */
    private const UNSET = '0000000000000000';
    /** Seconds a save waits for another one of the same record. */
    private const LOCK_SECONDS = 3;
    private const RECORD_FIELDS = ['description_short', 'description_full'];

    /** @var array|null [source, client] of the change being made, when it is not told by the application itself */
    private $_context;
    /** @var array|null what replace()/restore() writes now: [type, id, field, kind, restored_id] */
    private $_writing;
    /** @var bool|null */
    private $_ready;
    /** @var int[] name of a lock this process holds => how many times it was taken: only the outermost one is given back to the database */
    private $_held = [];

    /** The component, or null when the site has no history. */
    public static function instance(): ?self
    {
        $revisions = Yii::$app && Yii::$app->has('siteRevisions') ? Yii::$app->get('siteRevisions') : null;

        return $revisions instanceof self && $revisions->enabled ? $revisions : null;
    }

    // ---------- what has a history ----------

    /** @return string[] table => class */
    public function classes(): array
    {
        return [self::TREE => CmsTree::class, self::ELEMENT => CmsContentElement::class, self::THEME => CmsTheme::class];
    }

    public function typeOf(ActiveRecord $model): ?string
    {
        return $model instanceof Tree ? self::TREE : ($model instanceof CmsContentElement ? self::ELEMENT : ($model instanceof CmsTheme ? self::THEME : null));
    }

    /** @return string[] */
    public function fields(string $type): array
    {
        return $type === self::THEME ? array_values($this->themeFields) : ($type === self::TREE ? array_values($this->treeFields) : array_values($this->elementFields));
    }

    /** The value of the record as it is loaded; null — a setting the theme has its own value of. */
    public function value(ActiveRecord $model, string $field): ?string
    {
        if ($model instanceof CmsTheme) {
            return $this->ofConfig($model->config, $field);
        }

        return (string)$model->getAttribute($field);
    }

    /** The same, with the theme's own value in place of one that is not set: what the site shows. */
    public function shown(ActiveRecord $model, string $field): string
    {
        $value = $this->value($model, $field);
        if ($value === null) {
            $form = $this->themeForm($model);
            $value = $form && $form->canGetProperty($field) && is_string($form->{$field}) ? $form->{$field} : '';
        }

        return $value;
    }

    /**
     * The state of the texts, to be passed back with a change: [field => ['revision' => '12-9f8e7d6c5b4a3210', 'number' => 12]].
     * Before the first change the number is 0. The second half is a fingerprint of the text itself, so a change made past the
     * history is noticed as well.
     */
    public function state(ActiveRecord $model): array
    {
        $type = $this->typeOf($model);
        $result = [];
        if (!$type || $model->isNewRecord) {
            return $result;
        }
        $last = $this->isReady() ? $this->lastOnes($type, (int)$model->id) : [];
        foreach ($this->fields($type) as $field) {
            $number = isset($last[$field]) ? (int)$last[$field]['id'] : 0;
            $result[$field] = ['revision' => $number.'-'.$this->hash($this->value($model, $field)), 'number' => $number];
        }

        return $result;
    }

    // ---------- every save ----------

    /**
     * Before an update: the texts about to change as they are in the database now, not as the record was loaded once.
     *
     * @return array|null [field => ['value' => …, 'last' => the number of the latest revision at this moment]]
     */
    public function former(ActiveRecord $model): ?array
    {
        $type = $this->typeOf($model);
        $fields = $this->changing($model);
        if (!$type || !$fields) {
            return null;
        }
        try {
            // The numbers first: a save finished between the two queries is then seen as a newer revision, not as a change past the history.
            $last = $this->lastOnes($type, (int)$model->id);
            $stored = $this->stored($model);
            if ($stored === null) {
                return null;
            }
            $result = [];
            foreach ($fields as $field) {
                $result[$field] = ['value' => $stored[$field], 'last' => (int)($last[$field]['id'] ?? 0)];
            }

            return $result;
        } catch (\Throwable $e) {
            $this->failed($e);

            return null;
        }
    }

    /**
     * Makes others who change the texts of this record wait until release(). A named lock of the database and not a transaction: what
     * other packages do after a save goes on outside of one, as before. When it cannot be got, the save goes on without it.
     *
     * @return string|null the name, to be released
     */
    public function hold(ActiveRecord $model): ?string
    {
        return $this->changing($model) ? $this->lock((string)$this->typeOf($model), (int)$model->id) : null;
    }

    public function release(string $name): void
    {
        if (isset($this->_held[$name]) && --$this->_held[$name] > 0) {
            return;
        }
        unset($this->_held[$name]);
        try {
            $this->ask('SELECT RELEASE_LOCK(:name)', [':name' => $name]);
        } catch (\Throwable $e) {
            // The connection is gone and the lock with it.
            Yii::warning($e->getMessage(), self::class);
        }
    }

    private function lock(string $type, int $id): ?string
    {
        if ($this->db()->driverName !== 'mysql') {
            return null;
        }
        // Names are common to the whole server and at most 64 characters long.
        $name = 'sx-rev-'.md5($this->db()->dsn.'|'.$this->db()->tablePrefix.'|'.$type.'|'.$id);
        if (isset($this->_held[$name])) {
            $this->_held[$name]++;

            return $name;
        }
        try {
            if ((int)$this->ask('SELECT GET_LOCK(:name, :seconds)', [':name' => $name, ':seconds' => self::LOCK_SECONDS]) !== 1) {
                return null;
            }
            $this->_held[$name] = 1;

            return $name;
        } catch (\Throwable $e) {
            $this->failed($e);

            return null;
        }
    }

    /** Locks live in one server: with replicas Yii would take a SELECT to one of them, and nobody would wait for a lock held there. */
    private function ask(string $sql, array $params)
    {
        return $this->db()->useMaster(static function ($db) use ($sql, $params) { return $db->createCommand($sql, $params)->queryScalar(); });
    }

    /** @return string[] the texts this save changes and the history keeps */
    private function changing(ActiveRecord $model): array
    {
        $type = $this->typeOf($model);
        if (!$type) {
            return [];
        }
        $fields = $type === self::THEME
            ? ($model->isAttributeChanged('config') ? $this->fields($type) : [])
            : array_values(array_filter($this->fields($type), static function ($field) use ($model) { return $model->isAttributeChanged($field); }));

        return $fields && $this->isReady() && !$this->isSkipped($model) ? $fields : [];
    }

    /**
     * Right after the UPDATE, before the handlers of the save. The new values are read from the database as well: the settings of a
     * theme are still serialized in the record at this moment, and what was not saved has not changed there.
     *
     * @param array $former what former() gave
     */
    public function keep(ActiveRecord $model, array $former): void
    {
        $type = $this->typeOf($model);
        try {
            $stored = $this->stored($model);
            if ($stored === null) {
                return;
            }
            foreach ($former as $field => ['value' => $before, 'last' => $last]) {
                $now = $stored[$field] ?? null;
                if ($this->hash($before) === $this->hash($now)) {
                    continue;
                }
                $this->keepFormer($model, $type, $field, $before, $last);
                $writing = $this->_writing && [$this->_writing['type'], $this->_writing['id'], $this->_writing['field']] === [$type, (int)$model->id, $field] ? $this->_writing : null;
                $this->insert($model, $type, $field, $now, $writing['kind'] ?? CmsSiteRevision::KIND_CHANGE, $writing['restored_id'] ?? null);
                $this->prune($type, (int)$model->id, $field);
            }
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * The value being replaced must stand right before the new one. It is the latest revision; when it is not, it was put past the
     * history — even if the history had the same text long ago.
     *
     * @param int $seen the latest revision at the moment the value was read
     */
    private function keepFormer(ActiveRecord $model, string $type, string $field, ?string $value, int $seen): void
    {
        $last = $this->lastOnes($type, (int)$model->id, $field)[$field] ?? null;
        if (!$last) {
            $this->insert($model, $type, $field, $value, CmsSiteRevision::KIND_INITIAL);
        } elseif ($last['hash'] === $this->hash($value)) {
            return;
        } elseif ((int)$last['id'] === $seen || !(new Query())->from(CmsSiteRevision::tableName())
                ->where(['object_type' => $type, 'object_id' => (int)$model->id, 'field' => $field, 'hash' => $this->hash($value)])->exists($this->db())) {
            // A newer revision than the one seen means a save that went by without the lock (hold() had not waited long enough): it has
            // replaced this value itself, and only a value that is nowhere in the history is added then.
            $this->insert($model, $type, $field, $value, CmsSiteRevision::KIND_OUTSIDE);
        }
    }

    private function insert(ActiveRecord $model, string $type, string $field, ?string $value, string $kind, ?int $restored = null): void
    {
        $authored = in_array($kind, [CmsSiteRevision::KIND_CHANGE, CmsSiteRevision::KIND_RESTORE], true);
        [$source, $client] = $this->source();
        $this->db()->createCommand()->insert(CmsSiteRevision::tableName(), [
            'created_at' => time(),
            'created_by' => $authored ? $this->userId() : null,
            'impersonated_by' => $authored ? $this->impersonator() : null,
            'cms_site_id' => $model->getAttribute('cms_site_id') ?: null,
            'object_type' => $type,
            'object_id' => (int)$model->id,
            'field' => $field,
            'kind' => $kind,
            'source' => $source,
            'client' => $authored ? $client : '',
            'restored_id' => $restored,
            'size' => strlen((string)$value),
            'hash' => $this->hash($value),
            'content' => $value === null ? null : new PdoValue(gzcompress($value, 6), \PDO::PARAM_LOB),
        ])->execute();
    }

    /** The latest two — the present value and the one it has replaced — stay whatever the limits are. */
    private function prune(string $type, int $id, string $field): void
    {
        $rows = (new Query())->select(['id', 'bytes' => 'LENGTH([[content]])'])->from(CmsSiteRevision::tableName())
            ->where(['object_type' => $type, 'object_id' => $id, 'field' => $field])->orderBy(['id' => SORT_DESC])->all($this->db());
        $sum = 0;
        $old = [];
        foreach ($rows as $i => $row) {
            $sum += (int)$row['bytes'];
            if ($i >= 2 && ($i >= $this->limit || $sum > $this->maxBytes)) {
                $old[] = (int)$row['id'];
            }
        }
        foreach ($this->keepers as $keeper) {
            if ($keeper && $old) {
                // A keeper that fails stops the removal, not the save: keep() writes the failure to the log.
                $old = array_values(array_diff($old, array_map('intval', (array)call_user_func($keeper, $old))));
            }
        }
        if ($old) {
            $this->db()->createCommand()->delete(CmsSiteRevision::tableName(), ['id' => $old])->execute();
        }
    }

    /**
     * Daily (jobs\RevisionCleanupJobHandler): the history of deleted records, and histories over a limit that was made smaller.
     *
     * @return int removed revisions
     */
    public function cleanup(): int
    {
        if (!$this->isReady()) {
            return 0;
        }
        $table = CmsSiteRevision::tableName();
        $before = (int)(new Query())->from($table)->count('*', $this->db());
        foreach ($this->classes() as $type => $class) {
            $gone = (new Query())->select('r.object_id')->from(['r' => $table])->leftJoin(['o' => $class::tableName()], '[[o.id]] = [[r.object_id]]')
                ->where(['r.object_type' => $type, 'o.id' => null])->groupBy('r.object_id')
                ->having(['<', 'MAX([[r.created_at]])', time() - 86400 * max(0, (int)$this->orphanDays)])->column($this->db());
            foreach (array_chunk($gone, 500) as $ids) {
                $this->db()->createCommand()->delete($table, ['object_type' => $type, 'object_id' => $ids])->execute();
            }
        }
        $long = (new Query())->select(['object_type', 'object_id', 'field'])->from($table)->groupBy(['object_type', 'object_id', 'field'])
            ->having(['or', ['>', 'COUNT(*)', max(2, (int)$this->limit)], ['>', 'SUM(LENGTH([[content]]))', (int)$this->maxBytes]])->all($this->db());
        foreach ($long as $row) {
            $this->prune($row['object_type'], (int)$row['object_id'], $row['field']);
        }

        return max(0, $before - (int)(new Query())->from($table)->count('*', $this->db()));
    }

    // ---------- a change of a piece, a return ----------

    /**
     * Replaces pieces of a text: all of them or none (TextPatch). The record is locked, the pieces are looked for in the text of
     * this very moment, so what others changed beside them stays.
     *
     * @param string|null $revision the state the caller has read (state()) or its number: any change since is a refusal
     * @return array changed, repeated — the same change is the latest one already, model, before, after — revisions
     * @throws RevisionException nothing was changed
     */
    public function replace(ActiveRecord $object, string $field, array $edits, ?string $revision = null): array
    {
        [$type, $id] = $this->target($object, $field);
        if ($type !== self::THEME && !in_array($field, self::RECORD_FIELDS, true)) {
            throw new RevisionException('no_field', 'Править по кускам можно только: '.implode(', ', self::RECORD_FIELDS).'.');
        }

        return $this->locked($type, $id, function (ActiveRecord $model) use ($type, $field, $edits, $revision) {
            $text = $this->shown($model, $field);
            $last = $this->last($type, (int)$model->id, $field);
            $same = $revision === null ? null : $this->matches($revision, $model, $field, $last);
            if ($same !== true && $this->isRepeat($model, $field, $text, $edits, $last, $revision)) {
                return ['changed' => false, 'repeated' => true, 'model' => $model, 'before' => null, 'after' => $last];
            }
            if ($same === false) {
                throw new RevisionException('stale', 'Текст изменился после того, как вы его прочитали'.$this->lastChange($model, $field, $last).'. Ничего не изменено: прочитайте текст заново и повторите правку.');
            }
            $value = TextPatch::apply($text, $edits);
            if ($value === $text) {
                throw new RevisionException('bad_edits', 'Все замены вместе возвращают прежний текст, менять нечего.');
            }

            return ['changed' => true, 'repeated' => false] + $this->write($model, $type, $field, $value, CmsSiteRevision::KIND_CHANGE);
        });
    }

    /**
     * Puts a whole text in place of the one the caller has read.
     *
     * @param string|null $value null — a setting of a theme goes back to the theme's own value
     * @param string $revision the state the caller has read (state()): another text on the site now is a refusal
     * @return array changed, model, before, after — revisions
     * @throws RevisionException nothing was changed
     */
    public function set(ActiveRecord $object, string $field, ?string $value, string $revision): array
    {
        [$type, $id] = $this->target($object, $field);
        if ($value === null && $type !== self::THEME) {
            $value = '';
        }

        return $this->locked($type, $id, function (ActiveRecord $model) use ($type, $field, $value, $revision) {
            $last = $this->last($type, (int)$model->id, $field);
            if ($this->hash($this->value($model, $field)) === $this->hash($value)) {
                return ['changed' => false, 'model' => $model, 'before' => null, 'after' => $last];
            }
            if (!$this->matches($revision, $model, $field, $last)) {
                throw new RevisionException('stale', 'Текст изменился после того, как вы его прочитали'.$this->lastChange($model, $field, $last).'. Ничего не изменено.');
            }

            return ['changed' => true] + $this->write($model, $type, $field, $value, CmsSiteRevision::KIND_CHANGE);
        });
    }

    /**
     * Several texts in one transaction: all of them or none. replace(), set() and restore() called by $change take part in it.
     *
     * The locks of all the records are held until the transaction is over and are taken in one order. Without this a call inside of
     * somebody's transaction gives its lock back before the commit, the next save reads the former text, and two such changes
     * wait for each other.
     *
     * @param ActiveRecord[] $objects every record whose texts $change is going to change
     * @param callable $change function (array $models), [type:id => the record as it is now, locked]; one that is no more is absent.
     *     The first plain read of $change sees everything saved before the locks; rows it locks itself must be locked before that.
     * @return mixed what $change has returned
     */
    public function together(array $objects, callable $change)
    {
        $db = $this->db();
        if ($db->getTransaction()) {
            throw new \yii\base\InvalidCallException('Revisions::together() inside of a transaction: its locks would be released before the commit.');
        }
        if (!$this->isReady()) {
            throw new RevisionException('not_ready', 'История текстов на этом сайте ещё не готова: примените миграции.');
        }
        $order = [];
        foreach ($objects as $object) {
            $type = $this->typeOf($object);
            if (!$type || $object->isNewRecord) {
                throw new RevisionException('no_field', 'У этой записи нет текстов с историей.');
            }
            // Read now: a query for the schema after the start would fix an older snapshot.
            $object::getTableSchema();
            $order[sprintf('%s:%010d', $type, $object->id)] = [$type, (int)$object->id];
        }
        ksort($order, SORT_STRING);
        $held = [];
        $transaction = null;
        $models = [];
        try {
            foreach ($order as [$type, $id]) {
                $name = $this->lock($type, $id);
                if ($name === null && $db->driverName === 'mysql') {
                    throw new RevisionException('busy', 'Эти тексты сейчас меняют. Ничего не изменено, повторите через несколько секунд.');
                }
                $held[] = $name;
            }
            $held = array_filter($held);
            // An old server keeps one named lock for a connection: the second gives the first back.
            if (count($held) > 1 && !$this->ask('SELECT IS_USED_LOCK(:name) = CONNECTION_ID()', [':name' => $held[0]])) {
                throw new RevisionException('not_supported', 'Эта версия базы данных не держит несколько замков сразу: нужна MySQL 5.7.5 или MariaDB 10.0.2 и новее.');
            }
            $transaction = $db->beginTransaction();
            foreach ($order as [$type, $id]) {
                $class = $this->classes()[$type];
                $model = $class::findBySql('SELECT * FROM '.$class::tableName().' WHERE [[id]] = :id FOR UPDATE', [':id' => $id])->one();
                if ($model) {
                    $models[$type.':'.$id] = $model;
                }
            }
            $result = $change($models);
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction && $transaction->isActive) {
                $transaction->rollBack();
            }
            throw $this->explained($e);
        } finally {
            foreach (array_reverse($held) as $name) {
                if ($name) {
                    $this->release($name);
                }
            }
        }
        foreach ($models as $model) {
            // Saving has dropped the caches before the commit.
            $model->invalidateTableCache();
        }

        return $result;
    }

    /**
     * What others have changed in this text after a revision: [['revision' => CmsSiteRevision]…]; ['revision' => null] — a value put
     * past the history.
     */
    public function later(ActiveRecord $model, string $field, CmsSiteRevision $target): array
    {
        $type = $this->typeOf($model);
        $last = $this->last($type, (int)$model->id, $field);
        $later = [];
        if ($last && $last->hash !== $this->hash($this->value($model, $field))) {
            $later[] = ['revision' => null];
        }
        foreach ($this->query($type, (int)$model->id, $field)->andWhere(['>', 'id', $target->id])->all() as $item) {
            if (!$this->isOwn($item)) {
                $later[] = ['revision' => $item];
            }
        }

        return $later;
    }

    /**
     * Puts the text of a revision back. The present text stays in the history: a return is one more revision.
     *
     * Somebody else's later change is not undone silently: the answer has `later` and nothing is changed until the call is
     * repeated with $confirm and the whole state shown by that answer, not its number alone.
     *
     * @return array changed, later — revisions of others over this one (['revision' => ?CmsSiteRevision]), state, model, before, after
     * @throws RevisionException nothing was changed
     */
    public function restore(CmsSiteRevision $target, ?string $revision = null, bool $confirm = false): array
    {
        $class = $this->classes()[$target->object_type] ?? null;
        if (!$class || !in_array($target->field, $this->fields($target->object_type), true)) {
            throw new RevisionException('no_history', 'У этого текста больше нет истории.');
        }

        return $this->locked($target->object_type, (int)$target->object_id, function (ActiveRecord $model) use ($target, $revision, $confirm) {
            [$type, $field, $id] = [$target->object_type, $target->field, (int)$model->id];
            $target = CmsSiteRevision::findOne($target->id);
            if (!$target) {
                throw new RevisionException('no_revision', 'Этой редакции уже нет в истории.');
            }
            $last = $this->last($type, $id, $field);
            $answer = ['model' => $model, 'later' => [], 'state' => $this->state($model)[$field], 'before' => null, 'after' => $last];
            $now = $this->value($model, $field);
            if ($this->hash($now) === $target->hash) {
                return ['changed' => false] + $answer;
            }
            $later = $this->later($model, $field, $target);
            $same = $revision === null ? null : $this->matches($revision, $model, $field, $last);
            // Agreed upon is the very state shown: the same number and the same text. Others may have changed the text and put it back since.
            if ($later && !($confirm && $revision !== null && trim($revision) === $answer['state']['revision'])) {
                return ['changed' => false, 'later' => $later] + $answer;
            }
            if ($same === false) {
                throw new RevisionException('stale', 'Текст изменился после того, как вы его прочитали'.$this->lastChange($model, $field, $last).'. Ничего не изменено: прочитайте историю заново.');
            }

            return ['changed' => true, 'later' => $later] + $this->write($model, $type, $field, $target->getText(), CmsSiteRevision::KIND_RESTORE, (int)$target->id) + $answer;
        });
    }

    /** Revisions of the texts of a record, the latest first, without the texts themselves. */
    public function query(string $type, int $id, ?string $field = null): \yii\db\ActiveQuery
    {
        return CmsSiteRevision::find()->select(array_values(array_diff((new CmsSiteRevision())->attributes(), ['content'])))
            ->andWhere(['object_type' => $type, 'object_id' => $id])->andFilterWhere(['field' => $field])->orderBy(['id' => SORT_DESC]);
    }

    /** Whether the table is there: the code of an update comes before its migration. */
    public function isReady(): bool
    {
        if ($this->_ready) {
            return true;
        }
        $key = [__METHOD__, $this->db()->dsn, $this->db()->tablePrefix];
        $cache = Yii::$app->has('cache') ? Yii::$app->getCache() : null;
        // Only «yes» is remembered.
        if ($cache && $cache->get($key)) {
            return $this->_ready = true;
        }
        try {
            $this->_ready = $this->db()->getTableSchema(CmsSiteRevision::tableName(), true) !== null;
        } catch (\Throwable $e) {
            $this->_ready = false;
        }
        if ($this->_ready && $cache) {
            $cache->set($key, true, 86400);
        }

        return $this->_ready;
    }

    /**
     * Where the changes come from until the next call: ['api', 'name of the program'], null — told by the application.
     *
     * @return array|null the former context, to be put back
     */
    public function setContext(?array $context): ?array
    {
        $former = $this->_context;
        $this->_context = $context;

        return $former;
    }

    // ---------- inside ----------

    /** @return array [type, id] */
    private function target(ActiveRecord $object, string $field): array
    {
        $type = $this->typeOf($object);
        if (!$type || $object->isNewRecord || !in_array($field, $this->fields($type), true)) {
            throw new RevisionException('no_field', 'История есть только у: '.($type ? implode(', ', $this->fields($type)) : 'тексты разделов, записей и тем').'.');
        }

        return [$type, (int)$object->id];
    }

    private function locked(string $type, int $id, callable $change): array
    {
        if (!$this->isReady()) {
            throw new RevisionException('not_ready', 'История текстов на этом сайте ещё не готова: примените миграции.');
        }
        $class = $this->classes()[$type];
        // Before the row, as an ordinary save does: in the other order the two would wait for each other.
        $held = $this->lock($type, $id);
        $transaction = null;
        try {
            $transaction = $this->db()->beginTransaction();
            // The first query of the transaction: whatever is read after it is not older than the lock.
            $model = $class::findBySql('SELECT * FROM '.$class::tableName().' WHERE [[id]] = :id FOR UPDATE', [':id' => $id])->one();
            if (!$model) {
                throw new RevisionException('no_object', 'Записи #'.$id.' больше нет.');
            }
            $result = $change($model);
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction && $transaction->isActive) {
                $transaction->rollBack();
            }
            throw $this->explained($e);
        } finally {
            if ($held) {
                $this->release($held);
            }
        }
        if (!empty($result['changed'])) {
            // Saving has dropped the caches before the commit: a page shown meanwhile could have put the former text there.
            $result['model']->invalidateTableCache();
        }

        return $result;
    }

    private function write(ActiveRecord $model, string $type, string $field, ?string $value, string $kind, ?int $restored = null): array
    {
        if (strlen((string)$value) > $this->maxTextBytes) {
            throw new RevisionException('too_long', 'Текст получится слишком большим: '.$this->kb(strlen($value)).', можно не больше '.$this->kb($this->maxTextBytes).'. Ничего не изменено.');
        }
        foreach ($this->guards as $guard) {
            $guard && call_user_func($guard, $model, $field, $value, $kind);
        }
        $replaced = $this->hash($this->value($model, $field));
        $attribute = $type === self::THEME ? 'config' : $field;
        if ($type === self::THEME) {
            $value = $this->setTheme($model, $field, $value);
        } else {
            // Not a text: «not set» stays NULL.
            $model->setAttribute($field, $value === '' && !in_array($field, self::RECORD_FIELDS, true) ? null : $value);
        }
        $size = $type === self::THEME ? strlen(serialize($model->config)) : strlen((string)$value);
        $room = $this->room($model, $attribute);
        if ($size > $room) {
            throw new RevisionException('too_long', ($type === self::THEME ? 'Настройки темы вместе с этим текстом' : 'Текст').' не поместятся в базе: '
                .$this->kb($size).', место есть на '.$this->kb($room).'. Ничего не изменено.');
        }

        $this->_writing = ['type' => $type, 'id' => (int)$model->id, 'field' => $field, 'kind' => $kind, 'restored_id' => $restored];
        try {
            $saved = $model->save(true, [$attribute, 'updated_at', 'updated_by']);
        } finally {
            $this->_writing = null;
        }
        if (!$saved) {
            throw new RevisionException('not_valid', 'Не сохранено: '.implode('; ', $model->getFirstErrors()));
        }
        // A database without the strict mode cuts what does not fit and says nothing.
        $stored = $this->stored($model);
        if ($this->hash($stored[$field] ?? null) !== $this->hash($this->value($model, $field))) {
            throw new RevisionException('not_stored', 'База сохранила текст не полностью (не поместился или в нём есть знаки, которых база не принимает, например эмодзи). Правка отменена.');
        }
        $after = $this->last($type, (int)$model->id, $field);
        // By the text itself: the answer promises that this revision brings back what was on the site.
        $before = $after ? $this->query($type, (int)$model->id, $field)->andWhere(['<', 'id', $after->id])->andWhere(['hash' => $replaced])->limit(1)->one() : null;
        if (!$before || $after->hash !== $this->hash($this->value($model, $field))) {
            throw new RevisionException('no_history', 'Не удалось записать историю текста, поэтому правка отменена.');
        }

        return ['model' => $model, 'before' => $before, 'after' => $after];
    }

    private function setTheme(CmsTheme $theme, string $field, ?string $value): ?string
    {
        $config = (array)$theme->config;
        if ($value === null) {
            unset($config[$field]);
        } else {
            $form = $this->themeForm($theme);
            if (!$form || !in_array($field, $form->safeAttributes(), true)) {
                throw new RevisionException('no_field', 'У темы «'.$theme->code.'» нет настройки '.$field.'.');
            }
            $form->{$field} = $value;
            if (!$form->validate([$field])) {
                throw new RevisionException('not_valid', 'Не сохранено: '.implode('; ', $form->getFirstErrors()));
            }
            $config[$field] = $value = (string)$form->{$field};
        }
        $theme->config = $config;

        return $value;
    }

    private function themeForm(CmsTheme $theme): ?\yii\base\Model
    {
        $object = $theme->objectTheme;
        $form = $object ? $object->configFormModel : null;

        return $form instanceof \yii\base\Model ? $form : null;
    }

    /** The same change sent twice (an answer was lost): the latest revision is mine and is these very edits of the one before it. */
    private function isRepeat(ActiveRecord $model, string $field, string $text, array $edits, ?CmsSiteRevision $last, ?string $revision): bool
    {
        if (!$last || !$this->isOwn($last) || $last->kind !== CmsSiteRevision::KIND_CHANGE || $last->hash !== $this->hash($text)) {
            return false;
        }
        $previous = CmsSiteRevision::find()->andWhere(['object_type' => $last->object_type, 'object_id' => $last->object_id, 'field' => $field])
            ->andWhere(['<', 'id', $last->id])->orderBy(['id' => SORT_DESC])->limit(1)->one();
        // With a state named, it must be the one before my change: otherwise the caller has read something else.
        if (!$previous || ($revision !== null && !$this->isState($revision, $previous->hash, (int)$previous->id))) {
            return false;
        }
        try {
            return TextPatch::apply($previous->getText() ?? '', $edits) === $text;
        } catch (RevisionException $e) {
            return false;
        }
    }

    private function matches(string $revision, ActiveRecord $model, string $field, ?CmsSiteRevision $last): bool
    {
        $hash = $this->hash($this->value($model, $field));

        return $this->isState($revision, $hash, $last && $last->hash === $hash ? (int)$last->id : 0);
    }

    /** `12-9f8e7d6c5b4a3210` is compared by the text itself; a bare number — as the number of the latest revision. */
    private function isState(string $revision, string $hash, int $number): bool
    {
        if (!preg_match('/^(\d{1,10})(?:-([0-9a-f]{16}))?$/D', trim($revision), $m)) {
            throw new RevisionException('bad_revision', 'Непонятный номер редакции «'.mb_substr($revision, 0, 40).'». Возьмите revision из ответа с записью или темой либо number из истории.');
        }

        return isset($m[2]) ? $m[2] === $hash : $number > 0 && (int)$m[1] === $number;
    }

    /** Mine is what the same person changed through the same program: a person and their assistant work under one account. */
    private function isOwn(CmsSiteRevision $revision): bool
    {
        $user = $this->userId();

        return $user && $revision->getIsAuthored() && (int)$revision->created_by === $user && [$revision->source, $revision->client] === $this->source();
    }

    /** « (последнее изменение: 26.12.2026 21:30, Имя, Админка)» */
    private function lastChange(ActiveRecord $model, string $field, ?CmsSiteRevision $last): string
    {
        if (!$last || !$last->getIsAuthored() || $last->hash !== $this->hash($this->value($model, $field))) {
            return '';
        }

        return ' (последнее изменение: '.implode(', ', array_filter([Yii::$app->formatter->asDatetime($last->created_at, 'php:d.m.Y H:i'),
            $last->createdBy ? (string)$last->createdBy->shortDisplayName : null, $last->client !== '' ? $last->client : ArrayHelper::getValue(CmsSiteRevision::sources(), $last->source)])).')';
    }

    /** @return array [source, client] */
    private function source(): array
    {
        if ($this->_context) {
            return [(string)$this->_context[0], mb_substr(trim((string)($this->_context[1] ?? '')), 0, 128)];
        }
        if (Yii::$app instanceof \yii\console\Application) {
            return ['console', ''];
        }
        $backend = class_exists(BackendComponent::class) ? BackendComponent::getCurrent() : null;

        return [$backend && $backend->controllerPrefix === 'admin' ? 'admin' : 'site', ''];
    }

    private function userId(): ?int
    {
        $user = Yii::$app->has('user') && !Yii::$app instanceof \yii\console\Application ? Yii::$app->user : null;

        return $user && !$user->isGuest ? (int)$user->id : null;
    }

    private function impersonator(): ?int
    {
        if (!Yii::$app->has('impersonation') || !Yii::$app->has('user') || !Yii::$app->user instanceof SessionUser) {
            return null;
        }
        $session = Yii::$app->impersonation->currentSession();

        return $session ? (int)$session->impersonator_id : null;
    }

    private function isSkipped(ActiveRecord $model): bool
    {
        return !$this->productsFromConsole && Yii::$app instanceof \yii\console\Application && $model instanceof CmsContentElement
            && $model->cmsContent && $model->cmsContent->isProducts;
    }

    /** The texts of the record as they are in the database: [field => value]. */
    private function stored(ActiveRecord $model): ?array
    {
        $type = $this->typeOf($model);
        $row = (new Query())->select($type === self::THEME ? ['config'] : $this->fields($type))->from($model::tableName())->where(['id' => $model->id])->one($this->db());
        if (!$row) {
            return null;
        }
        $result = [];
        $config = $type === self::THEME ? @unserialize((string)$row['config'], ['allowed_classes' => false]) : null;
        foreach ($this->fields($type) as $field) {
            $result[$field] = $type === self::THEME ? $this->ofConfig($config, $field) : (string)$row[$field];
        }

        return $result;
    }

    private function ofConfig($config, string $field): ?string
    {
        return is_array($config) && isset($config[$field]) && is_scalar($config[$field]) ? (string)$config[$field] : null;
    }

    /** @return array [field => [id, field, hash]] */
    private function lastOnes(string $type, int $id, ?string $field = null): array
    {
        $table = CmsSiteRevision::tableName();
        $ids = (new Query())->select(['id' => 'MAX([[id]])'])->from($table)->where(['object_type' => $type, 'object_id' => $id])->andFilterWhere(['field' => $field])
            ->groupBy('field')->column($this->db());

        return $ids ? (new Query())->select(['id', 'field', 'hash'])->from($table)->where(['id' => $ids])->indexBy('field')->all($this->db()) : [];
    }

    private function last(string $type, int $id, string $field): ?CmsSiteRevision
    {
        return $this->query($type, $id, $field)->limit(1)->one();
    }

    private function hash(?string $value): string
    {
        return $value === null ? self::UNSET : substr(hash('sha256', $value), 0, 16);
    }

    /** Bytes the column holds. */
    private function room(ActiveRecord $model, string $attribute): int
    {
        $column = $model::getTableSchema()->getColumn($attribute);
        $sizes = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215];

        return $column ? $sizes[strtolower((string)$column->dbType)] ?? PHP_INT_MAX : 0;
    }

    private function kb(int $bytes): string
    {
        return ceil($bytes / 1024).' КБ';
    }

    /** An ordinary save goes on without its history, but not after a deadlock inside a transaction: the database has undone all of it. */
    private function failed(\Throwable $e): void
    {
        if ($e instanceof \yii\db\Exception && (int)($e->errorInfo[1] ?? 0) === 1213 && $this->db()->getTransaction()) {
            throw $e;
        }
        Yii::error('The history of a text is not written: '.$e->getMessage(), self::class);
    }

    private function explained(\Throwable $e): \Throwable
    {
        $code = 0;
        for ($cause = $e; $cause && !$code; $cause = $cause->getPrevious()) {
            // A handler of a save may have wrapped it.
            $code = $cause instanceof \yii\db\Exception ? (int)($cause->errorInfo[1] ?? 0) : 0;
        }
        if (in_array($code, [1205, 1213], true)) {
            return new RevisionException('busy', 'Эту запись сейчас меняют. Ничего не изменено, повторите через несколько секунд.', $e);
        }
        if (in_array($code, [1366, 1406], true)) {
            return new RevisionException('not_stored', 'База не приняла текст: он не поместился или в нём есть знаки, которых она не хранит, например эмодзи. Ничего не изменено.', $e);
        }

        return $e;
    }

    private function db(): \yii\db\Connection
    {
        return CmsSiteRevision::getDb();
    }
}
