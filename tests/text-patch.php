<?php
/**
 * revision\TextPatch: pieces of a text, old → new. No database, no site.
 *
 * php tests/text-patch.php
 */
if (is_file($yii = (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/autoload.php')) {
    require_once $yii;
}
class_exists('Yii', false) || require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/src/revision/RevisionException.php';
require_once dirname(__DIR__).'/src/revision/TextPatch.php';

use skeeks\cms\revision\RevisionException;
use skeeks\cms\revision\TextPatch;

$checks = 0;
$same = static function (string $expected, string $text, array $edits, string $what) use (&$checks) {
    $got = TextPatch::apply($text, $edits);
    if ($got !== $expected) {
        throw new RuntimeException('FAIL: '.$what.': '.var_export($got, true));
    }
    $checks++;
};
$refused = static function (string $reason, string $text, $edits, string $what, string $says = '') use (&$checks) {
    try {
        TextPatch::apply($text, $edits);
    } catch (RevisionException $e) {
        if ($e->reason !== $reason || ($says !== '' && mb_strpos($e->getMessage(), $says) === false)) {
            throw new RuntimeException('FAIL: '.$what.': '.$e->reason.' — '.$e->getMessage());
        }
        $checks++;

        return;
    }
    throw new RuntimeException('FAIL, not refused: '.$what);
};
$edit = static fn($old, $new): array => ['old' => $old, 'new' => $new];

$page = "<h1>Плитка&nbsp;и камень</h1>\n<p>Цена: 1 200 ₽ &amp; доставка</p>\n<p>Тел. +7</p>";
$same(str_replace('1 200', '1 350', $page), $page, [$edit('1 200', '1 350')], 'one piece');
$same(str_replace('камень', 'керамогранит', $page), $page, [$edit('камень', 'керамогранит')], 'Russian letters');
$same(str_replace('Плитка&nbsp;и', 'Плитка и', $page), $page, [$edit('Плитка&nbsp;и', 'Плитка и')], 'an entity as it is written');
$same(str_replace("\n<p>Тел. +7</p>", '', $page), $page, [$edit("\n<p>Тел. +7</p>", '')], 'an empty new removes the piece');
$same('a $1 \\0 b', 'a X b', [$edit('X', '$1 \\0')], 'the new piece is not a pattern');
$same('<b>1</b>😀', '<b>1</b>', [$edit('</b>', '</b>😀')], 'four-byte signs');
$same('three', 'one', [$edit('one', 'two'), $edit('two', 'three')], 'pieces go one after another');
$same("a\r\nX\r\nY\r\nc", "a\r\nb\r\nc", [$edit("b\nc", "X\nY\nc")], 'LF of the caller against CRLF of the text');
$same("a\nX\nc", "a\nb\nc", [$edit('b', 'X')], 'LF stays LF');

$refused('not_found', $page, [$edit('гранит', 'x')], 'no such piece', 'Прочитайте текст заново');
$refused('not_found', $page, [$edit('Цена: 1 200 ₽ & доставка', 'x')], 'an entity written as a sign', '&amp;');
$refused('not_found', $page, [$edit("Плитка\u{00A0}и", 'x')], 'a non-breaking space for &nbsp;', '&nbsp;');
$refused('not_found', "<p>раз\n   два</p>", [$edit('раз два', 'x')], 'other spaces', 'пробелы');
$refused('not_found', $page, [$edit('ЦЕНА', 'x')], 'the case matters');
$refused('ambiguous', $page, [$edit('<p>', '<div>')], 'the piece is there twice');
$refused('ambiguous', 'xaaay', [$edit('aa', 'b')], 'the piece overlaps itself');
$refused('bad_edits', $page, [$edit('', 'x')], 'an empty old', 'пустой old');
$refused('bad_edits', '', [$edit('', 'x')], 'an empty old in an empty text');
$refused('not_found', '', [$edit('a', 'x')], 'an empty text');
$refused('bad_edits', $page, [$edit('камень', 'камень')], 'nothing to change');
$refused('bad_edits', $page, [['old' => 'камень']], 'a forgotten new does not remove the piece');
$refused('bad_edits', $page, [$edit('камень', null)], 'new is not a string');
$refused('bad_edits', $page, ['камень'], 'an edit is not a pair');
$refused('bad_edits', $page, [], 'no edits');
$refused('bad_edits', $page, array_fill(0, 51, $edit('a', 'b')), 'too many edits');
$refused('bad_edits', $page, [$edit('камень', "\xD0")], 'broken UTF-8');
$refused('not_found', $page, [$edit('камень', 'гранит'), $edit('нет такого', 'x')], 'the second fails — none is made', 'Ни одна замена не выполнена');
$refused('ambiguous', 'a b', [$edit('a', 'b'), $edit('b', 'c')], 'the piece became ambiguous by the first edit', 'Замена 2');

$big = str_repeat('<p>Строка текста</p>', 60000);
$started = microtime(true);
$same($big.'<i>1</i>', $big.'<b>1</b>', [$edit('<b>1</b>', '<i>1</i>')], 'a text of two megabytes');
$refused('not_found', $big, [$edit('нет такого', 'x')], 'a hint for two megabytes');
if (microtime(true) - $started > 3) {
    throw new RuntimeException('FAIL: a big text takes too long');
}
echo "OK, $checks checks\n";
