<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

/**
 * A DOCX template of a contract: what marks a file has (asked when an edition
 * is uploaded) and a document made from it (step Д2-2).
 *
 * Reading the marks needs only `zip` and `dom`; making a document needs the
 * library `phpoffice/phpword` (its TemplateProcessor) — available() tells
 * whether it is installed, and nothing else of the contracts depends on it.
 */
class DocxTemplate
{
    const NOT_DOCX_ERROR = 'Файл не читается как документ Word (DOCX). Сохраните шаблон в Word в формате «Документ Word (*.docx)» и загрузите его снова.';
    const NO_ZIP_ERROR = 'На сервере нет расширения PHP zip: файл шаблона прочитать нельзя. Обратитесь к администратору.';
    /** For who manages templates: what is switched off and what to install. */
    const NO_LIBRARY_NOTICE = 'Формирование договоров по шаблонам выключено: на сайте не установлена библиотека phpoffice/phpword. '
        .'Шаблоны и редакции можно добавлять и проверять уже сейчас. Чтобы включить формирование, установите пакет phpoffice/phpword версии 1.4 или новее '
        .'(composer require phpoffice/phpword; нужны расширения PHP zip и gd).';
    const NO_LIBRARY_ERROR = 'На сайте не установлена библиотека для документов Word (phpoffice/phpword): сформировать файл по шаблону нельзя. Обратитесь к администратору. Файл договора можно прикрепить вручную.';

    /** @var string the class of the library whose presence available() asks (a test names a missing one) */
    public static $libraryClass = 'PhpOffice\PhpWord\TemplateProcessor';

    /** @var string the class of the `zip` extension (a test names a missing one) */
    public static $zipClass = 'ZipArchive';

    /** The `zip` extension is there: a DOCX can be opened at all. */
    public static function zipAvailable(): bool
    {
        return class_exists(self::$zipClass, false);
    }

    /**
     * The library that writes a document is installed. It is optional
     * (`suggest` of the package, owner's decision 13.12.2026): without it the
     * generation is not offered, everything else of the contracts works.
     */
    public static function available(): bool
    {
        return self::zipAvailable() && class_exists(self::$libraryClass);
    }

    /**
     * The marks of a file.
     *
     * - `tags` — the names found, in the order of the text;
     * - `unknown` — found names nobody fills (a warning: the mark stays in the text);
     * - `broken` — marks Word has torn into pieces of different formatting, or left unclosed
     *   (`['tag' => string, 'text' => string]`): the edition is not accepted with them;
     * - `outside` — marks in footnotes and comments, where nothing is replaced (a warning);
     * - `error` — the file is not a readable DOCX.
     *
     * @param string[] $known the names that will be filled (ContractTags::names())
     */
    public static function inspect(string $path, array $known = []): array
    {
        $result = ['tags' => [], 'unknown' => [], 'broken' => [], 'outside' => [], 'error' => null];
        // Asked before the class is named: without the extension the upload is refused, not broken.
        if (!self::zipAvailable()) {
            $result['error'] = self::NO_ZIP_ERROR;

            return $result;
        }
        $zip = new \ZipArchive();
        if (!is_file($path) || $zip->open($path, \ZipArchive::RDONLY) !== true) {
            $result['error'] = self::NOT_DOCX_ERROR;

            return $result;
        }
        try {
            if ($zip->locateName('word/document.xml') === false || $zip->locateName('[Content_Types].xml') === false) {
                $result['error'] = self::NOT_DOCX_ERROR;

                return $result;
            }
            $tags = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                $filled = (bool)preg_match('~^word/(document|header\d+|footer\d+)\.xml$~', $name);
                $outside = (bool)preg_match('~^word/(footnotes|endnotes|comments)\.xml$~', $name);
                if (!$filled && !$outside) {
                    continue;
                }
                $paragraphs = self::paragraphs((string)$zip->getFromIndex($i));
                if ($paragraphs === null) {
                    $result['error'] = self::NOT_DOCX_ERROR;

                    return $result;
                }
                foreach ($paragraphs as $pieces) {
                    $found = self::scan($pieces);
                    if ($outside) {
                        foreach ($found['tags'] as $tag) {
                            $result['outside'][$tag] = true;
                        }
                        continue;
                    }
                    foreach ($found['tags'] as $tag) {
                        $tags[$tag] = true;
                    }
                    foreach ($found['broken'] as $broken) {
                        $result['broken'][$broken['tag'].'|'.$broken['text']] = $broken;
                    }
                }
            }
        } finally {
            $zip->close();
        }
        $result['tags'] = array_keys($tags);
        $result['broken'] = array_values($result['broken']);
        $result['outside'] = array_keys($result['outside']);
        $known = array_flip($known);
        foreach ($result['tags'] as $tag) {
            if (!isset($known[$tag])) {
                $result['unknown'][] = $tag;
            }
        }

        return $result;
    }

    /**
     * The text pieces of every paragraph of a part, as Word stored them (one
     * piece — one run of the same formatting).
     *
     * @return string[][]|null null — the part is not XML
     */
    private static function paragraphs(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $ok = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            return null;
        }
        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $paragraphs = [];
        foreach ($document->getElementsByTagNameNS($ns, 't') as $text) {
            // The nearest paragraph: a text box inside a paragraph has paragraphs of its own.
            $node = $text->parentNode;
            while ($node && !($node->namespaceURI === $ns && $node->localName === 'p')) {
                $node = $node->parentNode;
            }
            $key = $node ? spl_object_id($node) : 0;
            $paragraphs[$key][] = (string)$text->textContent;
        }

        return array_values($paragraphs);
    }

    /**
     * @param string[] $pieces the text pieces of one paragraph
     * @return array ['tags' => string[], 'broken' => [['tag' => string, 'text' => string]]]
     */
    private static function scan(array $pieces): array
    {
        $tags = $broken = [];
        $text = implode('', $pieces);
        if (strpos($text, '$') === false) {
            return ['tags' => [], 'broken' => []];
        }
        // The borders of the pieces as offsets of the whole text.
        $borders = [];
        $offset = 0;
        foreach ($pieces as $piece) {
            $offset += strlen($piece);
            $borders[] = $offset;
        }
        preg_match_all('/\$\{([^{}$]*)\}/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $rest = $text;
        foreach ($matches[0] as $index => [$whole, $start]) {
            $name = trim($matches[1][$index][0]);
            $end = $start + strlen($whole);
            $rest = substr_replace($rest, str_repeat(' ', strlen($whole)), $start, strlen($whole));
            $torn = false;
            foreach ($borders as $border) {
                if ($border > $start && $border < $end) {
                    $torn = true;
                    break;
                }
            }
            if ($torn) {
                $broken[] = ['tag' => $name, 'text' => 'Метка ${'.$name.'} разорвана оформлением Word: её части лежат в кусках текста с разным форматированием, '
                    .'и подставить значение нельзя. Удалите метку в документе и наберите её заново целиком, не меняя шрифт, цвет и язык внутри неё '
                    .'(проще всего вставить её из буфера как «только текст»).'];
            } elseif ($name === '' || !preg_match(ContractTags::NAME_PATTERN, $name)) {
                $broken[] = ['tag' => $name, 'text' => 'Метка ${'.$name.'} записана неверно: имя метки — латинские буквы, цифры, точка и знак подчёркивания, без пробелов.'];
            } else {
                $tags[] = $name;
            }
        }
        // «${» without its «}» in the paragraph: a mark never closed, or closed in another paragraph.
        if (preg_match('/\$\{([^{}$]{0,40})/u', $rest, $open)) {
            $broken[] = ['tag' => trim($open[1]), 'text' => 'Метка, которая начинается с «${'.trim($open[1]).'», не закрыта: после имени метки нужна фигурная скобка «}» в том же абзаце.'];
        }

        return ['tags' => $tags, 'broken' => $broken];
    }

    /**
     * Makes a document from a template.
     *
     * @param array  $values mark name => text
     * @param array  $rows   table name => rows (mark name => text): the table row holding the marks of a row is
     *                       repeated; without rows it is removed
     * @param string $target the file to write
     * @param array  $columns table name => the mark names of its row: lets a table without rows lose its row
     * @return string[] the names of the marks left in the text without a value
     */
    public static function render(string $templatePath, array $values, array $rows, string $target, array $columns = []): array
    {
        if (!self::available()) {
            throw new \yii\base\UserException(self::NO_LIBRARY_ERROR);
        }
        $escaping = \PhpOffice\PhpWord\Settings::isOutputEscapingEnabled();
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(false);
        $processor = null;
        try {
            $processor = new DocxProcessor($templatePath);
            foreach ($rows + array_fill_keys(array_keys($columns), []) as $table => $list) {
                $list = array_values((array)$list);
                $names = $list ? array_keys((array)$list[0]) : (array)($columns[$table] ?? []);
                $anchor = null;
                foreach ($names as $column) {
                    if ($processor->hasInBody((string)$column)) {
                        $anchor = (string)$column;
                        break;
                    }
                }
                if ($anchor === null) {
                    continue;
                }
                if (!$list) {
                    $processor->deleteRow($anchor);
                    continue;
                }
                $processor->cloneRow($anchor, count($list));
                foreach ($list as $index => $row) {
                    foreach ((array)$row as $name => $value) {
                        $values[$name.'#'.($index + 1)] = (string)$value;
                    }
                }
            }
            $left = $processor->fill($values);
            $processor->assertWellFormed();
            $processor->saveAs($target);
            $processor = null;

            return $left;
        } finally {
            \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled($escaping);
            // A failure leaves the working copy of the library in the temporary directory.
            if ($processor !== null) {
                $temp = $processor->getTempDocumentFilename();
                unset($processor);
                if ($temp && is_file($temp)) {
                    @unlink($temp);
                }
            }
        }
    }
}
