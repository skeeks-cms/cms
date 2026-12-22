<?php

namespace skeeks\cms\helpers;

use skeeks\cms\Skeeks;

/**
 * Page markup [sx]w=form&form_id=2[/sx].
 *
 * It is searched in finished HTML, which also carries text typed by visitors. So the markup is
 * never trusted: only listed widgets run, only with listed parameters of a checked format, and
 * only where the page shows text (not in attributes, scripts, titles, text areas and comments).
 * Everything else stays on the page as it was.
 *
 * @see Skeeks::$textWidgets
 */
final class TextWidgetMarkup
{
    const MARK = '\[sx\](?<body>(?:(?!\[/?sx\]).)*+)\[/sx\]';

    const NOT_TEXT = '<!--.*?-->|<(?<tag>script|style|textarea|title)\b.*?</\k<tag>\s*>'
        .'|<[a-z/!](?:[^>"\']|"[^"]*"|\'[^\']*\')*+>';

    /**
     * @param string $html
     * @param array  $widgets see Skeeks::$textWidgets
     * @return string
     */
    public static function render(string $html, array $widgets): string
    {
        if (stripos($html, '[sx]') === false) {
            return $html;
        }

        $replace = static function (array $match) use ($widgets) {
            return self::renderMark($match[0], $match['body'], $widgets);
        };

        $result = preg_replace_callback('~(?:'.self::NOT_TEXT.')(*SKIP)(*FAIL)|'.self::MARK.'~is', $replace, $html);
        if ($result === null) {
            // The page is too heavy for the context check. The list of widgets still applies.
            $result = preg_replace_callback('~'.self::MARK.'~is', $replace, $html);
        }

        return $result ?? $html;
    }

    private static function renderMark(string $mark, string $body, array $widgets): string
    {
        $body = html_entity_decode($body);
        parse_str($body, $data);

        $widget = is_string($data['w'] ?? null) ? self::find(self::trim($data['w']), $widgets) : null;
        if (!$widget) {
            return $mark;
        }

        $config = [];
        foreach ((array)($widget['params'] ?? []) as $name => $pattern) {
            // Never object settings: "on ...", "as ...", "class", "__class".
            if (!preg_match('~\A[a-z]\w*\z~i', $name) || strtolower($name) === 'class' || !is_string($data[$name] ?? null)) {
                continue;
            }
            $value = self::trim($data[$name]);
            if (preg_match($pattern, $value) === 1) {
                $config[$name] = $value;
            }
        }

        // The same code as before: stored settings of the block are found by it.
        $config += ['namespace' => md5($body)];

        return (string)Skeeks::textWidget($widget['class'], $config);
    }

    /**
     * By the short name, or by the full class name of old records ("-" instead of "\").
     */
    private static function find(string $name, array $widgets): ?array
    {
        $class = ltrim(str_replace('-', '\\', $name), '\\');
        foreach ($widgets as $code => $widget) {
            if (strcasecmp($name, (string)$code) === 0 || strcasecmp($class, ltrim($widget['class'], '\\')) === 0) {
                return class_exists($widget['class']) ? $widget : null;
            }
        }

        return null;
    }

    private static function trim(string $value): string
    {
        return trim(str_replace("\u{00A0}", ' ', $value));
    }
}
