<?php
/**
 * Simultaneous changes of one text by several processes (revision\Revisions). It commits to the database: only for a stand
 * whose database can be thrown away. The section it makes is removed at the end.
 *
 * SITE_REVISIONS_RACE_TEST=disposable php tests/site-revisions-race.php
 */
if (getenv('SITE_REVISIONS_RACE_TEST') !== 'disposable') {
    throw new RuntimeException('Set SITE_REVISIONS_RACE_TEST=disposable on a disposable database.');
}
require __DIR__.'/support/web-app.php';

use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsSiteRevision;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
use skeeks\cms\revision\RevisionException;
use skeeks\cms\revision\Revisions;

/** A deadlock on every row of the history. */
class DeadlockCommand extends yii\db\Command
{
    public function execute()
    {
        if (preg_match('/^INSERT INTO `?\w*cms_site_revision/', $this->getRawSql())) {
            throw new yii\db\Exception('Deadlock found', ['40001', 1213, 'Deadlock found']);
        }

        return parent::execute();
    }
}

$users = CmsUser::find()->andWhere(['is_active' => 1])->orderBy('id')->limit(2)->all();
if (($argv[1] ?? '') === 'worker') {
    [, , $id, $user, $old, $new, $revision] = $argv;
    Yii::$app->user->setIdentity($users[(int)$user]);
    $r = Revisions::instance();
    $page = CmsTree::findOne((int)$id);
    // Everything is loaded: wait for the others and start together.
    echo "ready\n";
    time_sleep_until((float)fgets(STDIN));
    try {
        if ($old === 'SAVE_IN_TRANSACTION') {
            $transaction = Yii::$app->db->beginTransaction();
            $page->description_full = $new;
            $page->save();
            usleep(100000);
            $transaction->commit();
            echo 'saved';
        } elseif ($old === 'SAVE') {
            $page->description_full = $new;
            echo $page->save() ? 'saved' : 'failed';
        } else {
            $done = $r->replace($page, 'description_full', [['old' => $old, 'new' => $new]], $revision ?: null);
            echo $done['changed'] ? 'changed' : 'repeated';
        }
    } catch (RevisionException $e) {
        echo $e->reason;
    }
    exit;
}

$checks = 0;
$check = static function ($ok, string $what) use (&$checks) {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$what);
    }
    $checks++;
};
$run = static function (int $id, array $calls): array {
    $processes = [];
    foreach ($calls as $i => [$user, $old, $new, $revision]) {
        $processes[$i] = proc_open([PHP_BINARY, __FILE__, 'worker', (string)$id, (string)$user, $old, $new, (string)$revision], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    foreach ($pipes as $pipe) {
        fgets($pipe[1]);
    }
    $at = sprintf("%.3F\n", microtime(true) + 0.2);
    foreach ($pipes as $pipe) {
        fwrite($pipe[0], $at);
        fclose($pipe[0]);
    }
    $said = [];
    foreach ($processes as $i => $process) {
        $said[$i] = trim(stream_get_contents($pipes[$i][1]).' '.substr(stream_get_contents($pipes[$i][2]), 0, 300));
        proc_close($process);
    }

    return $said;
};
$site = Yii::$app->skeeks->site = CmsSite::find()->default()->one();
Yii::$app->user->setIdentity($users[0]);
$r = Revisions::instance();
$page = new CmsTree(['name' => 'Гонка правок', 'description_full' => implode("\n", array_map(static fn($i) => "<p>место{$i}.</p>", range(1, 6))), 'active' => 'N']);
$page->appendTo($site->rootCmsTree)->save() || die('no section');
$text = static fn(): string => (string)CmsTree::find()->select('description_full')->andWhere(['id' => $page->id])->scalar();
$chain = static fn(): array => array_map(static fn($x) => $x->getText(), CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id])->orderBy('id')->all());
try {
    // Different pieces at one time: every one stays.
    $said = $run($page->id, array_map(static fn($i) => [$i % 2, "место{$i}.", "готово{$i}.", ''], range(1, 6)));
    $check($said === array_fill(0, 6, 'changed'), 'all are made: '.implode(', ', $said));
    foreach (range(1, 6) as $i) {
        $check(strpos($text(), "готово{$i}.") !== false, "the change $i is not lost");
    }
    $check(count($chain()) === 7 && $chain()[6] === $text(), 'one revision each and the text before them');

    // The same state was read by all: the first wins, the others are told.
    $state = $r->state(CmsTree::findOne($page->id))['description_full']['revision'];
    $said = $run($page->id, array_map(static fn($i) => [$i % 2, "готово{$i}.", "снова{$i}.", $state], range(1, 5)));
    $check(array_count_values($said) == ['changed' => 1, 'stale' => 4], 'one of five: '.implode(', ', $said));

    // One call sent several times at once.
    $said = $run($page->id, array_fill(0, 5, [0, '<p>готово6.</p>', '<p>готово6.</p><hr>', '']));
    $check(array_count_values($said) == ['changed' => 1, 'repeated' => 4] && substr_count($text(), '<hr>') === 1, 'a repeated insertion is made once: '.implode(', ', $said));

    // An ordinary save of a whole text beside a piece: whichever is last, both texts are in the history.
    $said = $run($page->id, [[1, 'SAVE', '<p>целиком готово6.</p>', ''], [0, 'готово6.', 'кусок6.', '']]);
    $check($said === ['saved', 'changed'], 'both are saved: '.implode(', ', $said));
    $kept = $chain();
    $check(in_array('<p>целиком готово6.</p>', $kept, true) && preg_grep('/кусок6/', $kept) && in_array($text(), $kept, true), 'nothing is lost');

    // Ordinary saves at one moment: each is told as a change of its author, none is taken for one past the history.
    $kinds = static fn(): array => CmsSiteRevision::find()->select('kind')->andWhere(['object_type' => 'cms_tree', 'object_id' => $page->id])->orderBy('id')->column();
    foreach (['SAVE', 'SAVE_IN_TRANSACTION'] as $how) {
        for ($round = 1; $round <= 3; $round++) {
            $was = count($chain());
            $wanted = array_map(static fn($i) => "<p>{$how} {$round}.{$i}</p>", range(1, 6));
            $said = $run($page->id, array_map(static fn($i) => [$i % 2, $how, $wanted[$i - 1], ''], range(1, 6)));
            $check($said === array_fill(0, 6, 'saved'), $how.': '.implode(', ', $said));
            $new = array_slice($chain(), $was);
            $check(!array_diff($wanted, $new) && count($new) === 6, "$how: each text once: ".implode(' ', $new));
            $check(!in_array('outside', array_slice($kinds(), $was), true), "$how: no false change past the history");
            $check(end($new) === $text(), "$how: the latest revision is the present text");
        }
    }

    // A page shown between the save and the commit has cached the former text: it must be dropped after the commit.
    $cache = new yii\caching\ArrayCache();
    Yii::$app->set('cache', $cache);
    $fresh = CmsTree::findOne($page->id);
    $committed = false;
    $seen = static function () use ($cache, $fresh, &$committed) {
        $committed = true;
        $cache->set('page', 'former text', 0, new yii\caching\TagDependency(['tags' => [$fresh->getTableCacheTag()]]));
    };
    Yii::$app->db->on(yii\db\Connection::EVENT_COMMIT_TRANSACTION, $seen);
    $r->replace($fresh, 'description_full', [['old' => '<p>', 'new' => '<p>кеш ']]);
    Yii::$app->db->off(yii\db\Connection::EVENT_COMMIT_TRANSACTION, $seen);
    $check($committed && $cache->get('page') === false, 'the cache is dropped after the commit too');

    // Several texts in one transaction: the locks are taken in one order and held until the commit, a failure undoes all of them.
    $fresh = CmsTree::findOne($page->id);
    $name = 'sx-rev-'.md5(Yii::$app->db->dsn.'|'.Yii::$app->db->tablePrefix.'|cms_tree|'.$page->id);
    $other = new yii\db\Connection(['dsn' => Yii::$app->db->dsn, 'username' => Yii::$app->db->username, 'password' => Yii::$app->db->password]);
    $free = static function () use ($other, $name) { return (int)$other->createCommand('SELECT IS_FREE_LOCK(:n)', [':n' => $name])->queryScalar(); };
    $during = null;
    $state = static function () use ($r, $page) { return $r->state(CmsTree::findOne($page->id))['description_full']['revision']; };
    $was = $text();
    $seen = static function () use (&$during, $free) { $during = $free(); };
    Yii::$app->db->on(yii\db\Connection::EVENT_COMMIT_TRANSACTION, $seen);
    $done = $r->together([$fresh], static function (array $models) use ($r, $page, $state) { return $r->set($models['cms_tree:'.$page->id], 'description_full', 'Вместе', $state()); });
    Yii::$app->db->off(yii\db\Connection::EVENT_COMMIT_TRANSACTION, $seen);
    $check($done['changed'] && $text() === 'Вместе' && $done['before']->getText() === $was, 'a whole text inside of a common transaction');
    $check($during === 0 && $free() === 1, 'its lock is held until the commit and given back after it');
    try {
        $r->together([$fresh], static function () use ($r, $page, $state) {
            $r->set(CmsTree::findOne($page->id), 'description_full', 'Не останется', $state());
            throw new LogicException('stop');
        });
        $check(false, 'the failure is told');
    } catch (LogicException $e) {
        $check($text() === 'Вместе' && $free() === 1 && !Yii::$app->db->getTransaction(), 'a failure undoes the change and gives the lock back');
    }
    foreach ([['stale', '0-0000000000000001'], ['bad_revision', 'x']] as [$reason, $revision]) {
        try {
            $r->set($fresh, 'description_full', 'Другое', $revision);
            $check(false, 'refused: '.$reason);
        } catch (RevisionException $e) {
            $check($e->reason === $reason && $text() === 'Вместе', 'set(): '.$e->reason);
        }
    }
    $transaction = Yii::$app->db->beginTransaction();
    try { $r->together([$fresh], static function () {}); $check(false, 'inside of a transaction'); } catch (yii\base\InvalidCallException $e) { $check(true, 'refused inside of a transaction'); }
    $transaction->rollBack();

    // A deadlock met by the history: without a transaction only its row is lost, inside one the database has undone everything.
    $command = Yii::$app->db->commandClass;
    foreach ([false, true] as $inside) {
        $fresh = CmsTree::findOne($page->id);
        $handled = false;
        $fresh->on(CmsTree::EVENT_AFTER_UPDATE, static function () use (&$handled) { $handled = true; });
        $fresh->description_full = 'Взаимная блокировка '.(int)$inside;
        $transaction = $inside ? Yii::$app->db->beginTransaction() : null;
        Yii::$app->db->commandClass = DeadlockCommand::class;
        $thrown = null;
        try { $fresh->save(); } catch (yii\db\Exception $e) { $thrown = $e; } finally { Yii::$app->db->commandClass = $command; }
        $transaction && $transaction->rollBack();
        $check($inside ? $thrown && !$handled : !$thrown && $handled && $text() === $fresh->description_full, $inside ? 'inside a transaction it is told' : 'without one the save goes on to its handlers');
    }
    echo "OK, $checks checks\n";
} finally {
    CmsSiteRevision::deleteAll(['object_type' => 'cms_tree', 'object_id' => $page->id]);
    CmsTree::findOne($page->id)->delete();
}
