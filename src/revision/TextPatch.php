<?php

namespace skeeks\cms\revision;

/**
 * Pieces of a text, old → new. Applied one after another, each to the result of the one before; every old piece must be in the
 * text exactly once at its turn. One that cannot be applied — nothing is.
 */
class TextPatch
{
    public const MAX_EDITS = 50;

    /**
     * @param array $edits [['old' => string, 'new' => string], …]
     * @throws RevisionException
     */
    public static function apply(string $text, array $edits): string
    {
        $edits = array_values($edits);
        if (!$edits || count($edits) > self::MAX_EDITS) {
            throw new RevisionException('bad_edits', 'Нужно от 1 до '.self::MAX_EDITS.' замен.');
        }
        $many = count($edits) > 1;
        foreach ($edits as $i => $edit) {
            $where = $many ? 'Замена '.($i + 1).': ' : '';
            $after = $many ? ' Ни одна замена не выполнена.' : '';
            if (!is_array($edit) || !is_string($edit['old'] ?? null) || !is_string($edit['new'] ?? null)) {
                throw new RevisionException('bad_edits', $where.'нужны обе строки, old и new; чтобы убрать кусок, передайте new пустой строкой.'.$after);
            }
            [$old, $new] = [$edit['old'], $edit['new']];
            if ($old === '') {
                throw new RevisionException('bad_edits', $where.'пустой old: непонятно, что заменять. Чтобы вставить текст, передайте в old соседний кусок, а в new — его же вместе со вставкой.'.$after);
            }
            if ($old === $new) {
                throw new RevisionException('bad_edits', $where.'old и new совпадают, менять нечего.'.$after);
            }
            if (!mb_check_encoding($old, 'UTF-8') || !mb_check_encoding($new, 'UTF-8')) {
                throw new RevisionException('bad_edits', $where.'текст не в UTF-8.'.$after);
            }
            $at = strpos($text, $old);
            if ($at === false && strpos($text, "\r\n") !== false && strpos($old, "\n") !== false && strpos($old, "\r") === false) {
                // Forms of a browser keep line ends as CRLF; the one who quotes the text writes them as LF.
                $old = str_replace("\n", "\r\n", $old);
                $new = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $new));
                $at = strpos($text, $old);
            }
            if ($at === false) {
                throw new RevisionException('not_found', $where.'такого куска в тексте нет.'.self::hint($text, $old).$after);
            }
            // From the next byte, not from the end of the piece: «aa» is in «aaa» twice.
            if (strpos($text, $old, $at + 1) !== false) {
                throw new RevisionException('ambiguous', $where.'такой кусок в тексте не один. Добавьте в old соседний текст, чтобы кусок стал единственным.'.$after);
            }
            $text = substr_replace($text, $new, $at, strlen($old));
        }

        return $text;
    }

    /** Why a piece that looks the same is not found. */
    private static function hint(string $text, string $old): string
    {
        $plain = static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (strpos($plain($text), $plain($old)) !== false) {
            return ' Похожий есть, но знаки в нём записаны иначе (например, &nbsp; или &amp;). Возьмите кусок из текста как он есть.';
        }
        $flat = static fn(string $value): string => trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $plain($value)));
        if ($flat($old) !== '' && strpos($flat($text), $flat($old)) !== false) {
            return ' Похожий есть, но пробелы в нём другие (переносы строк, &nbsp; или их число). Возьмите кусок из текста как он есть.';
        }

        return ' Прочитайте текст заново: возможно, его уже изменили.';
    }
}
