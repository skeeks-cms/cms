<?php
/**
 * History of the texts of a site (revision\Revisions) on the stand database, rolled back: every save of a section, a record and
 * a theme is kept with its author, a piece is replaced, a text is put back, somebody else's later change is not undone silently.
 *
 * SITE_REVISIONS_TEST=local php tests/site-revisions-stand.php   (TEST_APP_ROOT — /app by default)
 */
if (getenv('SITE_REVISIONS_TEST') !== 'local') {
    throw new RuntimeException('Set SITE_REVISIONS_TEST=local.');
}
require __DIR__.'/support/web-app.php';

use skeeks\cms\models\CmsContent;
use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsSiteRevision;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
use skeeks\cms\revision\RevisionException;
use skeeks\cms\revision\Revisions;

$checks = 0;
$check = static function ($ok, string $what) use (&$checks) {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$what);
    }
    $checks++;
};
$refused = static function (string $reason, callable $call, string $what) use ($check): string {
    try {
        $call();
    } catch (RevisionException $e) {
        $check($e->reason === $reason, $what.' — got '.$e->reason.': '.$e->getMessage());

        return $e->getMessage();
    }
    throw new RuntimeException('FAIL, not refused: '.$what);
};

/** The database refuses the rows of the history and nothing else. */
class NoHistoryCommand extends yii\db\Command
{
    public function execute()
    {
        if (preg_match('/^INSERT INTO `?\w*cms_site_revision/', $this->getRawSql())) {
            throw new yii\db\Exception('The history is refused by the test.');
        }

        return parent::execute();
    }
}

/** The database refuses to change sections. */
class NoUpdateCommand extends yii\db\Command
{
    public function execute()
    {
        if (preg_match('/^UPDATE `?\w*cms_tree`?\s/', $this->getRawSql())) {
            throw new yii\db\Exception('The change is refused by the test.');
        }

        return parent::execute();
    }
}

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $site = Yii::$app->skeeks->site = CmsSite::find()->default()->one();
    [$anna, $boris] = CmsUser::find()->andWhere(['is_active' => 1])->orderBy('id')->limit(2)->all();
    $as = static function (CmsUser $user, ?array $context = null) { Yii::$app->user->setIdentity($user); Yii::$app->siteRevisions->setContext($context); };
    $r = Revisions::instance();
    $check($r && $r->isReady(), 'the history is on and its table is there');
    $kinds = static fn($model, string $field): array => array_reverse($r->query($r->typeOf($model), (int)$model->id, $field)->select('kind')->column());
    $texts = static fn($model, string $field): array => array_map(static fn($i) => $i->getText(),
        CmsSiteRevision::find()->andWhere(['object_type' => $r->typeOf($model), 'object_id' => $model->id, 'field' => $field])->orderBy('id')->all());
    $stored = static fn($model, string $field) => (new yii\db\Query())->select($field)->from($model::tableName())->where(['id' => $model->id])->scalar();

    // ---------- a section ----------
    $as($anna);
    $page = new CmsTree(['name' => 'Проверка истории', 'description_full' => '<p>Один &amp; два</p>']);
    $check($page->appendTo($site->rootCmsTree)->save(), 'a section is made: '.json_encode($page->errors, 256));
    $page = CmsTree::findOne($page->id);
    $check(!$kinds($page, 'description_full'), 'a new section has no history yet');
    $check(preg_match('/^0-[0-9a-f]{16}$/', $r->state($page)['description_full']['revision']) === 1, 'its state has a fingerprint without a number');

    $page->name = 'Другое имя';
    $check($page->save() && !$kinds($page, 'description_full'), 'another field is not a revision');
    $page->description_full = '<p>Три</p>';
    $check($page->save(), 'an ordinary save');
    $check($kinds($page, 'description_full') === ['initial', 'change'] && $texts($page, 'description_full') === ['<p>Один &amp; два</p>', '<p>Три</p>'], 'the former text and the new one are kept');
    $check(!$kinds($page, 'description_short'), 'the short text did not change');
    [$new, $old] = $r->query('cms_tree', $page->id)->all();
    $check((int)$new->created_by === (int)$anna->id && $new->source === 'site' && (int)$new->cms_site_id === (int)$site->id, 'who and how');
    $check($old->created_by === null, 'the author of the former text is not known and is not invented');
    $check($page->save() && count($kinds($page, 'description_full')) === 2, 'the same text again is not a revision');

    // A record loaded long ago: what is replaced is the text of the database, not of its memory.
    $stale = CmsTree::findOne($page->id);
    $page->description_full = '<p>Четыре</p>';
    $page->save();
    $stale->description_full = '<p>Пять</p>';
    $stale->save();
    $check($texts($page, 'description_full') === ['<p>Один &amp; два</p>', '<p>Три</p>', '<p>Четыре</p>', '<p>Пять</p>'], 'a stale form does not break the chain');

    // Past the models.
    CmsTree::updateAll(['description_full' => '<p>SQL</p>'], ['id' => $page->id]);
    $page = CmsTree::findOne($page->id);
    $page->description_full = '<p>Шесть</p>';
    $page->save();
    $check(array_slice($kinds($page, 'description_full'), -2) === ['outside', 'change'] && in_array('<p>SQL</p>', $texts($page, 'description_full'), true), 'a change past the models is found and kept');

    CmsTree::updateAll(['description_full' => '<p>SQL после загрузки</p>'], ['id' => $page->id]);
    $page->description_full = '<p>Семь</p>';
    $page->save();
    $check(in_array('<p>SQL после загрузки</p>', $texts($page, 'description_full'), true), 'what is replaced is read from the database, not from the loaded record');

    // ---------- a piece ----------
    $as($anna, ['api', 'Программа']);
    $page->description_full = "<h1>Плитка</h1>\r\n<p>Цена 100</p>\r\n<p>Адрес</p>";
    $page->save();
    $read = $r->state($page)['description_full'];
    $done = $r->replace($page, 'description_full', [['old' => 'Цена 100', 'new' => 'Цена 200'], ['old' => 'Адрес', 'new' => 'Адрес: Москва']], $read['revision']);
    $check($done['changed'] && $stored($page, 'description_full') === "<h1>Плитка</h1>\r\n<p>Цена 200</p>\r\n<p>Адрес: Москва</p>", 'two pieces of a section');
    $check((int)$done['before']->id === $read['number'] && $done['after']->client === 'Программа' && $done['after']->source === 'api', 'what was before and by what');
    $count = count($kinds($page, 'description_full'));
    $refused('not_found', static fn() => $r->replace($page, 'description_full', [['old' => 'Плитка', 'new' => 'Камень'], ['old' => 'нет такого', 'new' => '']]), 'the second piece fails');
    $check(strpos($stored($page, 'description_full'), 'Плитка') && count($kinds($page, 'description_full')) === $count, 'none is made then');

    $again = $r->replace($page, 'description_full', [['old' => 'Цена 100', 'new' => 'Цена 200'], ['old' => 'Адрес', 'new' => 'Адрес: Москва']], $read['revision']);
    $check(!$again['changed'] && $again['repeated'] && count($kinds($page, 'description_full')) === $count, 'the same call again changes nothing');
    $insert = [['old' => '<h1>', 'new' => '<i>!</i><h1>']];
    $r->replace($page, 'description_full', $insert);
    $twice = $r->replace($page, 'description_full', $insert);
    $check($twice['repeated'] && substr_count($stored($page, 'description_full'), '<i>!</i>') === 1, 'an insertion sent twice is made once');
    $r->replace($page, 'description_full', $insert, $r->state(CmsTree::findOne($page->id))['description_full']['revision']);
    $check(substr_count($stored($page, 'description_full'), '<i>!</i>') === 2, 'with the present state named it is made again');

    $as($boris);
    $other = CmsTree::findOne($page->id);
    $before = $r->state($other)['description_full'];
    $other->description_full = $other->description_full.'<p>Борис</p>';
    $other->save();
    $as($anna, ['api', 'Программа']);
    $said = $refused('stale', static fn() => $r->replace($page, 'description_full', [['old' => 'Цена 200', 'new' => 'Цена 300']], $before['revision']), 'somebody changed the text since it was read');
    $check(strpos($said, (string)$boris->shortDisplayName) !== false, 'the refusal names who: '.$said);
    $refused('stale', static fn() => $r->replace($page, 'description_full', [['old' => 'Цена 200', 'new' => 'Цена 300']], (string)$before['number']), 'the same by the number alone');
    $refused('bad_revision', static fn() => $r->replace($page, 'description_full', [['old' => 'Цена 200', 'new' => 'Цена 300']], 'latest'), 'a nonsense revision');
    CmsTree::updateAll(['description_full' => $stored($page, 'description_full').'<!-- sql -->'], ['id' => $page->id]);
    $refused('stale', static fn() => $r->replace($page, 'description_full', [['old' => 'Цена 200', 'new' => 'Цена 300']], $r->state($other)['description_full']['revision']), 'a change past the history is noticed too');
    $r->replace($page, 'description_full', [['old' => 'Цена 200', 'new' => 'Цена 300']]);
    $check(strpos($stored($page, 'description_full'), '<p>Борис</p><!-- sql -->') && strpos($stored($page, 'description_full'), 'Цена 300'), 'a piece keeps what others changed beside it');
    $refused('no_field', static fn() => $r->replace($page, 'name', [['old' => 'a', 'new' => 'b']]), 'a field without a history');
    $refused('no_field', static fn() => $r->replace($page, 'css_code', [['old' => 'a', 'new' => 'b']]), 'a setting of a theme in a section');
    $refused('too_long', static fn() => $r->replace($page, 'description_full', [['old' => 'Цена 300', 'new' => str_repeat('я', 1100000)]]), 'a huge text');
    $check(strpos($stored($page, 'description_full'), 'Цена 300') !== false, 'nothing is changed by it');

    // Other fields of an old record are not judged and not saved by a piece.
    CmsTree::updateAll(['priority' => 777], ['id' => $page->id]);
    $loaded = CmsTree::findOne($page->id);
    $loaded->name = 'Не сохранять';
    $r->replace($loaded, 'description_full', [['old' => 'Цена 300', 'new' => 'Цена 400']]);
    $row = CmsTree::findOne($page->id);
    $check((int)$row->priority === 777 && $row->name === 'Другое имя' && (int)$row->updated_by === (int)$anna->id, 'only the text and who changed it');

    // ---------- a return ----------
    $list = $r->query('cms_tree', $page->id, 'description_full')->all();
    [$mine, $previous] = $list;
    $check(!isset($mine->content), 'a list does not carry the texts');
    $back = $r->restore($previous);
    $check($back['changed'] && !$back['later'] && strpos($stored($page, 'description_full'), 'Цена 300') && $back['after']->kind === 'restore' && (int)$back['after']->restored_id === (int)$previous->id, 'my own last change is undone at once, as a new revision');
    $check(!$r->restore($previous)['changed'] && !$r->restore($back['after'])['changed'], 'a return sent twice changes nothing');
    $r->restore($mine);
    $check(strpos($stored($page, 'description_full'), 'Цена 400') !== false, 'a return can be returned');

    $as($boris);
    $other = CmsTree::findOne($page->id);
    $other->description_full = '<p>Правка Бориса</p>';
    $other->save();
    $as($anna, ['api', 'Программа']);
    $warned = $r->restore($previous);
    $check(!$warned['changed'] && count($warned['later']) === 1 && (int)$warned['later'][0]['revision']->created_by === (int)$boris->id && $stored($page, 'description_full') === '<p>Правка Бориса</p>', 'somebody else\'s later change: a warning, nothing is changed');
    $check(!$r->restore($previous, null, true)['changed'], 'a confirmation without the state shown is not one');
    $check(!$r->restore($previous, $before['revision'], true)['changed'], 'a confirmation of another state is not one');
    $over = $r->restore($previous, $warned['state']['revision'], true);
    $check($over['changed'], 'confirmed: the change is made');
    $check(strpos($stored($page, 'description_full'), 'Цена 300') !== false && in_array('<p>Правка Бориса</p>', $texts($page, 'description_full'), true), 'and the change of the other is in the history');
    // The same person by hand and through a program: not the same hand.
    $as($anna);
    $other = CmsTree::findOne($page->id);
    $other->description_full = '<p>Анна сама</p>';
    $other->save();
    $as($anna, ['api', 'Программа']);
    $check(count($r->restore($previous)['later']) >= 1 && $stored($page, 'description_full') === '<p>Анна сама</p>', 'a change made by hand is not undone silently by the program of the same person');
    CmsTree::updateAll(['description_full' => '<p>SQL 2</p>'], ['id' => $page->id]);
    $warned = $r->restore($previous);
    $check($warned['later'][0]['revision'] === null && !$warned['changed'], 'a change past the history warns too');
    $check($r->restore($previous, $warned['state']['revision'], true)['changed'] && in_array('<p>SQL 2</p>', $texts($page, 'description_full'), true), 'and it is kept as well');

    // ---------- a text the history had long ago is on the site again, past the models ----------
    $again = static function () use ($site): CmsTree {
        $page = new CmsTree(['name' => 'Прежний текст', 'description_full' => 'A']);
        $page->appendTo($site->rootCmsTree)->save();

        return CmsTree::findOne($page->id);
    };
    $sql = static function (CmsTree $page, string $text): void { CmsTree::updateAll(['description_full' => $text], ['id' => $page->id]); };
    $page = $again();
    $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'B']]);
    $sql($page, 'A');
    $done = $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'C']]);
    $check($done['before']->getText() === 'A', 'before is the text that was on the site, not the one of the history: '.$done['before']->getText());
    $check($texts($page, 'description_full') === ['A', 'B', 'A', 'C'] && $kinds($page, 'description_full') === ['initial', 'change', 'outside', 'change'], 'it stands right before the new one');
    $sql($page, 'B');
    $first = $r->query('cms_tree', $page->id)->orderBy(['id' => SORT_ASC])->limit(1)->one();
    $warned = $r->restore($first);
    $done = $r->restore($first, $warned['state']['revision'], true);
    $check($done['changed'] && $done['before']->getText() === 'B' && array_slice($texts($page, 'description_full'), -3) === ['C', 'B', 'A'], 'the same for a return');
    $page = $again();
    foreach (['B', 'C'] as $text) { $page->description_full = $text; $page->save(); }
    $sql($page, 'A');
    $page->description_full = 'D';
    $page->save();
    $check(array_slice($texts($page, 'description_full'), -2) === ['A', 'D'], 'the same for an ordinary save');
    $r->limit = 3;
    $page = $again();
    foreach (['B', 'C'] as $text) { $page->description_full = $text; $page->save(); }
    $sql($page, 'A');
    $done = $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'D']]);
    $check($texts($page, 'description_full') === ['C', 'A', 'D'] && $done['before']->getText() === 'A', 'the replaced text is not removed by the same change: '.implode($texts($page, 'description_full')));
    $r->limit = 50;

    // The lock is free after a save, and after one that was stopped.
    $free = static fn(string $name): bool => (int)$db->createCommand('SELECT IS_FREE_LOCK(:n)', [':n' => $name])->queryScalar() === 1;
    $page = $again();
    $page->description_full = 'B';
    $name = $r->hold($page);
    $check($name && !$free($name), 'a save holds the record');
    $r->release($name);
    $check($page->save() && $free($name), 'and lets it go');
    $page->description_full = 'C';
    $stop = static function ($event) { throw new RuntimeException('stopped'); };
    $page->on(CmsTree::EVENT_BEFORE_UPDATE, $stop);
    try { $page->save(); $check(false, 'the save is stopped'); } catch (RuntimeException $e) { $check($e->getMessage() === 'stopped' && $free($name), 'a stopped one lets it go too'); }
    $page->off(CmsTree::EVENT_BEFORE_UPDATE, $stop);
    $page->name = 'Без текста';
    $page->refresh();
    $page->name = 'Без текста';
    $check($r->hold($page) === null, 'a save without these texts holds nothing');

    // ---------- a change without its history is not made ----------
    $page = $again();
    $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'B']]);
    $command = $db->commandClass;
    $db->commandClass = NoHistoryCommand::class;
    try {
        $refused('no_history', static fn() => $r->replace($page, 'description_full', [['old' => 'B', 'new' => 'C']]), 'the history cannot be written');
        $check($stored($page, 'description_full') === 'B', 'the change is taken back');
        $page = CmsTree::findOne($page->id);
        $page->description_full = 'D';
        $check($page->save() && $stored($page, 'description_full') === 'D', 'an ordinary save goes on');
    } finally {
        $db->commandClass = $command;
    }

    // ---------- a handler fails after the UPDATE ----------
    // Every case is told apart, so that all of them are seen on a code that loses the text.
    $lost = [];
    $case = static function (string $what, callable $call) use (&$lost, &$checks) {
        try {
            $call();
            $checks++;
        } catch (Throwable $e) {
            $lost[] = $what.': '.$e->getMessage();
        }
    };
    $must = static function ($ok, string $what) { if (!$ok) { throw new RuntimeException($what); } };
    $setText = static function ($model, string $text): string {
        if ($model instanceof CmsTheme) {
            $model->config = array_merge((array)$model->config, ['css_code' => $text]);

            return 'css_code';
        }
        $model->description_full = $text;

        return 'description_full';
    };
    $content = CmsContent::find()->andWhere(['base_role' => null])->one();
    $make = [
        'section' => static fn() => $again(),
        'record' => static function () use ($content) {
            $element = $content->createElement();
            $element->setAttributes(['name' => 'Запись'], false);
            $element->save();

            return CmsContentElement::findOne($element->id);
        },
        'theme' => static fn() => CmsTheme::findActiveForSite($site->id),
    ];
    $as($boris);
    foreach ($make as $kind => $new) {
        // After the standard behaviors and before them: a theme has its settings still serialized then.
        foreach (['after' => true, 'before' => false] as $place => $append) {
            foreach (['kept' => false, 'rolled back' => true] as $how => $isRolledBack) {
                $case("$kind, a handler $place the behaviors, $how", static function () use ($new, $append, $isRolledBack, $setText, $texts, $must, $db, $r, $boris, $kinds) {
                    $model = $new();
                    $field = $setText($model, 'Start');
                    $model->save();
                    $was = count($texts($model, $field));
                    $model = $model::findOne($model->id);
                    $error = new DomainException('the handler has failed');
                    $handler = static function () use ($error) { throw $error; };
                    $model->on($model::EVENT_AFTER_UPDATE, $handler, null, $append);
                    $inner = $isRolledBack ? $db->beginTransaction() : null;
                    $got = null;
                    $setText($model, 'Intermediate');
                    try { $model->save(); } catch (Throwable $e) { $got = $e; }
                    if ($inner) { $inner->rollBack(); }
                    $must($got === $error, 'the very exception of the handler comes out, got '.($got ? get_class($got).' '.$got->getMessage() : 'none'));
                    $must($r->value($model::findOne($model->id), $field) === ($isRolledBack ? 'Start' : 'Intermediate'), 'the text of the database');
                    $said = array_slice($texts($model, $field), $was);
                    $must($isRolledBack ? $said === [] : end($said) === 'Intermediate' && in_array('Start', $texts($model, $field), true), 'the history after the failure: '.json_encode($said, 256));
                    $model = $model::findOne($model->id);
                    $setText($model, 'Final');
                    $must($model->save(), 'the next save');
                    $tail = array_slice($texts($model, $field), $isRolledBack ? -2 : -3);
                    $must($tail === ($isRolledBack ? ['Start', 'Final'] : ['Start', 'Intermediate', 'Final']), 'the chain: '.json_encode($tail, 256));
                    $must(array_slice($kinds($model, $field), $isRolledBack ? -1 : -2) === ($isRolledBack ? ['change'] : ['change', 'change']), 'told as changes');
                    $last = $r->query($r->typeOf($model), (int)$model->id, $field)->limit(2)->all();
                    $must((int)$last[0]->created_by === (int)$boris->id && ($isRolledBack || (int)$last[1]->created_by === (int)$boris->id), 'with their author');
                });
            }
        }
    }
    $case('a class that fails before the common afterSave()', static function () use ($again, $texts, $must) {
        $id = $again()->id;
        $class = get_class(new class extends CmsTree {
            public function afterSave($insert, $changedAttributes) { throw new DomainException('own afterSave'); }
        });
        $model = $class::findOne($id);
        $model->description_full = 'B';
        try { $model->save(); $must(false, 'it fails'); } catch (DomainException $e) { }
        $must($texts($model, 'description_full') === ['A', 'B'], json_encode($texts($model, 'description_full'), 256));
    });
    $case('the address and the text of a section in one save: the core saves it once more from its handler', static function () use ($again, $texts, $must) {
        $model = $again();
        $model->code = 'novyj-adres-'.$model->id;
        $model->description_full = 'B';
        $must($model->save(), 'saved');
        $must($texts($model, 'description_full') === ['A', 'B'], json_encode($texts($model, 'description_full'), 256));
    });
    $case('a handler changes the text once more', static function () use ($again, $texts, $kinds, $must) {
        $model = $again();
        $model->on(CmsTree::EVENT_AFTER_UPDATE, static function ($event) {
            if ($event->sender->description_full === 'B') { $event->sender->description_full = 'C'; $event->sender->save(); }
        });
        $model->description_full = 'B';
        $model->save();
        $must($texts($model, 'description_full') === ['A', 'B', 'C'] && $kinds($model, 'description_full') === ['initial', 'change', 'change'], json_encode($texts($model, 'description_full'), 256));
    });
    $case('replace() with a failed handler: neither the change nor its history', static function () use ($again, $r, $texts, $stored, $must) {
        $model = $again();
        $handler = static function () { throw new DomainException('the handler has failed'); };
        yii\base\Event::on(CmsTree::class, CmsTree::EVENT_AFTER_UPDATE, $handler);
        try {
            $r->replace($model, 'description_full', [['old' => 'A', 'new' => 'B']]);
            $must(false, 'it fails');
        } catch (DomainException $e) {
            $must($stored($model, 'description_full') === 'A' && $texts($model, 'description_full') === [], 'nothing is left');
        } finally {
            yii\base\Event::off(CmsTree::class, CmsTree::EVENT_AFTER_UPDATE, $handler);
        }
    });
    $case('an UPDATE that failed leaves nothing for the next save', static function () use ($again, $db, $texts, $must) {
        $model = $again();
        $command = $db->commandClass;
        $db->commandClass = NoUpdateCommand::class;
        $model->description_full = 'B';
        try { $model->save(); $must(false, 'it fails'); } catch (yii\db\Exception $e) { } finally { $db->commandClass = $command; }
        $must($texts($model, 'description_full') === [], 'no history of what has not happened');
        $model->refresh();
        $model->name = 'Другое имя';
        $must($model->save() && $texts($model, 'description_full') === [], 'nor by the next save');
    });

    // ---------- a confirmation is for the very state that was shown ----------
    $shown = static function () use ($again, $as, $anna, $boris, $r): array {
        $as($anna, ['api', 'Программа']);
        $page = $again();
        $first = $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'X']])['after'];
        $as($boris);
        $page = CmsTree::findOne($page->id);
        $page->description_full = 'B';
        $page->save();
        $as($anna, ['api', 'Программа']);
        $warned = $r->restore($first);

        return [$page, $first, $warned];
    };
    $case('B → C → B by others after the warning', static function () use ($shown, $as, $boris, $anna, $r, $stored, $must, $texts) {
        [$page, $first, $warned] = $shown();
        $must(count($warned['later']) === 1, 'one change is shown');
        $as($boris);
        $page->description_full = 'C';
        $page->save();
        $as($anna);
        $page->description_full = 'B';
        $page->save();
        $as($anna, ['api', 'Программа']);
        $count = count($texts($page, 'description_full'));
        $answer = $r->restore($first, $warned['state']['revision'], true);
        $must(!$answer['changed'] && $stored($page, 'description_full') === 'B' && count($texts($page, 'description_full')) === $count, 'the old confirmation has worked');
        $must(count($answer['later']) === 3 && $answer['state']['revision'] !== $warned['state']['revision'], 'all the changes and the new state are shown');
        $must($r->restore($first, $answer['state']['revision'], true)['changed'] && $stored($page, 'description_full') === 'X', 'the new one works');
    });
    $case('a change past the history', static function () use ($shown, $sql, $r, $stored, $must) {
        [$page, $first] = $shown();
        $sql($page, 'SQL');
        $warned = $r->restore($first);
        $must($warned['later'][0]['revision'] === null, 'it is shown');
        $sql($page, 'SQL 2');
        $answer = $r->restore($first, $warned['state']['revision'], true);
        $must(!$answer['changed'] && $stored($page, 'description_full') === 'SQL 2', 'one more such change');
        $must($answer['state']['number'] === $warned['state']['number'], 'the number is the same, the text is not');
        $must($r->restore($first, $answer['state']['revision'], true)['changed'], 'the state shown last works, though its number is of another text');
    });
    $case('a number 0', static function () use ($shown, $again, $r, $stored, $must) {
        [$page, $first, $warned] = $shown();
        $zero = '0-'.explode('-', $warned['state']['revision'])[1];
        $must(!$r->restore($first, $zero, true)['changed'] && $stored($page, 'description_full') === 'B', 'the text of now with a number of no history is not the state shown');
        $page = $again();
        $state = $r->state($page)['description_full'];
        $must($state['number'] === 0 && $r->replace($page, 'description_full', [['old' => 'A', 'new' => 'B']], $state['revision'])['changed'], 'before the first revision it is a state as any other');
    });
    $case('a piece needs the same text and not the same number', static function () use ($shown, $r, $must) {
        [$page, , $warned] = $shown();
        foreach (['C', 'B'] as $text) { $page->description_full = $text; $page->save(); }
        $must($r->replace($page, 'description_full', [['old' => 'B', 'new' => 'D']], $warned['state']['revision'])['changed'], 'it is made');
    });
    if ($lost) {
        throw new RuntimeException('FAIL, '.count($lost)." cases:\n".implode("\n", $lost));
    }

    // ---------- a record ----------
    $content = CmsContent::find()->andWhere(['base_role' => null])->one();
    $element = $content->createElement();
    $element->setAttributes(['name' => 'Запись', 'description_short' => 'Кратко', 'description_full' => 'Полно'], false);
    $check($element->save(), 'a record: '.json_encode($element->errors, 256));
    $done = $r->replace($element, 'description_short', [['old' => 'Кратко', 'new' => 'Коротко']]);
    $check($done['changed'] && $stored($element, 'description_short') === 'Коротко' && $stored($element, 'description_full') === 'Полно', 'the short text of a record');
    $r->restore($done['before']);
    $check($stored($element, 'description_short') === 'Кратко', 'and back');
    $r->replace($element, 'description_full', [['old' => 'Полно', 'new' => 'Полно 😀']]);
    $check($stored($element, 'description_full') === 'Полно 😀', 'an emoji where the table holds it');

    // ---------- a theme ----------
    $theme = CmsTheme::findActiveForSite($site->id);
    $saved = (array)$theme->config;
    unset($saved['css_code'], $saved['header_custom_html']);
    $theme->config = $saved + ['css_code' => 'a{color:red}'];
    $check($theme->save(), 'a theme');
    $theme = CmsTheme::findOne($theme->id);
    $done = $r->replace($theme, 'css_code', [['old' => 'red', 'new' => 'blue']]);
    $theme = CmsTheme::findOne($theme->id);
    $check($theme->config['css_code'] === 'a{color:blue}' && array_diff_key($theme->config, ['css_code' => 1]) == $saved, 'CSS of a theme, its other settings are as they were');
    $check($done['before']->getText() === 'a{color:red}', 'the former CSS is in the history');
    $theme->config = array_merge($theme->config, ['header_custom_html' => '<header>Шапка</header>']);
    $theme->save();
    $check($texts($theme, 'header_custom_html') === [null, '<header>Шапка</header>'] && count($kinds($theme, 'css_code')) >= 2, 'a header set for the first time: before it there was none');
    $none = CmsSiteRevision::find()->andWhere(['object_type' => 'cms_theme', 'object_id' => $theme->id, 'field' => 'header_custom_html'])->orderBy('id')->one();
    $r->restore($none);
    $check(!array_key_exists('header_custom_html', CmsTheme::findOne($theme->id)->config), 'back to «not set», not to an empty text');
    // The settings of a theme lie in 64 KB of one column.
    $css = (string)CmsTheme::findOne($theme->id)->config['css_code'];
    $said = $refused('too_long', static fn() => $r->replace($theme, 'css_code', [['old' => 'blue', 'new' => 'blue;'.str_repeat('/*я*/', 12000)]]), 'more than the column holds');
    $check(CmsTheme::findOne($theme->id)->config['css_code'] === $css, 'the settings are whole: '.$said);
    $refused('not_stored', static fn() => $r->replace($theme, 'css_code', [['old' => 'blue', 'new' => 'blue;content:"😀"']]), 'an emoji in a table that cannot hold it');
    $db->createCommand("SET SESSION sql_mode = ''")->execute();
    $refused('not_stored', static fn() => $r->replace($theme, 'css_code', [['old' => 'blue', 'new' => 'blue;content:"😀"']]), 'the same where the database cuts silently');
    $db->createCommand("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'")->execute();
    $check((array)CmsTheme::findOne($theme->id)->config !== [] && CmsTheme::findOne($theme->id)->config['css_code'] === $css, 'the settings are whole after it');

    // ---------- limits ----------
    $r->limit = 5;
    $limited = CmsTree::findOne($page->id);
    for ($i = 1; $i <= 8; $i++) {
        $limited->description_full = 'Текст '.$i;
        $limited->save();
    }
    $check($texts($page, 'description_full') === ['Текст 4', 'Текст 5', 'Текст 6', 'Текст 7', 'Текст 8'], 'only the latest are kept');
    $r->limit = 50;
    $r->maxBytes = 30000;
    for ($i = 1; $i <= 4; $i++) {
        $limited->description_full = base64_encode(random_bytes(20000));
        $limited->save();
    }
    $check(count($kinds($page, 'description_full')) === 2, 'big texts: the latest two always stay');
    $row = CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id])->orderBy(['id' => SORT_DESC])->one();
    $check($row->getText() === $limited->description_full, 'a kept text is whole');
    $limited->description_full = str_repeat('<div class="card">Карточка</div>', 3000);
    $limited->save();
    $row = CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id])->orderBy(['id' => SORT_DESC])->one();
    $check(strlen($row->content) * 20 < $row->size, 'HTML is kept packed');
    $r->maxBytes = 3145728;

    $gone = (int)$element->id;
    $count = static fn(int $id): int => (int)CmsSiteRevision::find()->andWhere(['object_type' => 'cms_content_element', 'object_id' => $id])->count();
    $check((bool)$element->delete() && $r->cleanup() === 0 && $count($gone) > 0, 'the history of a deleted record stays for a while');
    CmsSiteRevision::updateAll(['created_at' => time() - 31 * 86400], ['object_type' => 'cms_content_element', 'object_id' => $gone]);
    $alive = (int)CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree'])->count();
    // What a package still needs is not removed by the limits (keepers); the others below are switched off, they belong to that package.
    $keepers = $r->keepers;
    foreach (range(1, 4) as $i) {
        $kept = CmsTree::findOne($page->id);
        $kept->description_short = "Нужное $i";
        $kept->save();
    }
    $needed = (int)CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id, 'field' => 'description_short'])->min('id');
    $r->limit = 2;
    $r->keepers = ['test' => static function (array $ids) use ($needed) { return array_intersect($ids, [$needed]); }, 'off' => null];
    $check($r->cleanup() > 0 && $count($gone) === 0, 'then it is removed');
    $check(CmsSiteRevision::find()->andWhere(['id' => $needed])->exists() && (int)CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id, 'field' => 'description_short'])->count() === 3, 'a needed revision stays over the limit');
    $r->keepers = [];
    $r->cleanup();
    $check(!CmsSiteRevision::find()->andWhere(['id' => $needed])->exists(), 'not needed any more: removed');
    $check(max(array_map('intval', CmsSiteRevision::find()->select('COUNT(*)')->groupBy(['object_type', 'object_id', 'field'])->column())) <= 2 && $alive > 0, 'a smaller limit is applied to what is there');
    $r->limit = 50;
    $r->keepers = $keepers;

    // ---------- a history that cannot be written ----------
    $as($boris);
    $table = CmsSiteRevision::tableName();
    $r->enabled = false;
    $limited->description_full = 'Без истории';
    $check($limited->save() && Revisions::instance() === null, 'switched off: an ordinary save goes on');
    $r->enabled = true;
    $broken = new class extends Revisions {
        public function classes(): array { return parent::classes(); }
        public function isReady(): bool { return true; }
    };
    Yii::$app->set('siteRevisions', $broken);
    $broken->themeFields = [str_repeat('x', 80), 'css_code'];
    $theme = CmsTheme::findOne($theme->id);
    $theme->config = array_merge($theme->config, [str_repeat('x', 80) => 'не влезает в имя поля']);
    $check($theme->save(), 'a failed history does not stop an ordinary save');
    echo "OK, $checks checks\n";
} finally {
    $transaction->rollBack();
}
