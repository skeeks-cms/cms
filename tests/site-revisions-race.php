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

$users = CmsUser::find()->andWhere(['is_active' => 1])->orderBy('id')->limit(2)->all();
if (($argv[1] ?? '') === 'worker') {
    [, , $id, $at, $user, $old, $new, $revision] = $argv;
    Yii::$app->user->setIdentity($users[(int)$user]);
    $r = Revisions::instance();
    $page = CmsTree::findOne((int)$id);
    time_sleep_until((float)$at);
    try {
        if ($old === 'SAVE') {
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
    $at = microtime(true) + 6;
    $processes = [];
    foreach ($calls as $i => [$user, $old, $new, $revision]) {
        $processes[$i] = proc_open([PHP_BINARY, __FILE__, 'worker', (string)$id, sprintf('%.3F', $at), (string)$user, $old, $new, (string)$revision], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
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
    echo "OK, $checks checks\n";
} finally {
    CmsSiteRevision::deleteAll(['object_type' => 'cms_tree', 'object_id' => $page->id]);
    CmsTree::findOne($page->id)->delete();
}
