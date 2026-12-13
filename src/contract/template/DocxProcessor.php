<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use PhpOffice\PhpWord\TemplateProcessor;

/**
 * The template processor of PHPWord with one pass over the marks.
 *
 * The library replaces mark after mark (`setValue()`), so a value that itself
 * holds `${…}` — a name typed by a person — would be replaced by a later
 * mark. Here every mark of the text is looked up once and a value is never
 * read again. A mark without a value stays in the text as it is: a leftover
 * `${…}` is seen by who checks the contract, an empty place is not.
 *
 * This class extends a class of an optional library: it is loaded only after
 * DocxTemplate::available().
 */
class DocxProcessor extends TemplateProcessor
{
    /** A mark in the XML of a part: no markup inside (a torn one is refused when the edition is uploaded). */
    const MACRO = '/\$\{([^{}$<>]*)\}/u';

    /**
     * @param array $values mark name => text
     * @return string[] the names of the marks left without a value
     */
    public function fill(array $values): array
    {
        $left = [];
        $replace = static function (array $match) use ($values, &$left) {
            $name = trim($match[1]);
            if (array_key_exists($name, $values)) {
                return self::xmlText((string)$values[$name]);
            }
            $left[$name] = true;

            return $match[0];
        };
        $pass = static function ($xml) use ($replace) {
            $result = preg_replace_callback(self::MACRO, $replace, (string)$xml);
            if ($result === null) {
                throw new \RuntimeException('Текст шаблона не удалось обработать.');
            }

            return $result;
        };
        foreach ($this->tempDocumentHeaders as $index => $xml) {
            $this->tempDocumentHeaders[$index] = $pass($xml);
        }
        $this->tempDocumentMainPart = $pass($this->tempDocumentMainPart);
        foreach ($this->tempDocumentFooters as $index => $xml) {
            $this->tempDocumentFooters[$index] = $pass($xml);
        }

        return array_keys($left);
    }

    /**
     * The library writes every part it has read back, the settings too — and a document without the settings
     * part (made not by Word) would get an empty file there. A part that was not in the template is not written.
     */
    protected function savePartWithRels($fileName, $xml): void
    {
        if ($xml === false || $xml === null || $xml === '') {
            return;
        }
        parent::savePartWithRels($fileName, $xml);
    }

    /** The body of the document holds the mark (rows of tables are repeated only there). */
    public function hasInBody(string $name): bool
    {
        return strpos($this->tempDocumentMainPart, '${'.$name.'}') !== false;
    }

    /** Every part the library writes is well-formed XML: a broken part is an unreadable document. */
    public function assertWellFormed(): void
    {
        $parts = array_merge(array_values($this->tempDocumentHeaders), [$this->tempDocumentMainPart], array_values($this->tempDocumentFooters));
        foreach ($parts as $xml) {
            $previous = libxml_use_internal_errors(true);
            $document = new \DOMDocument();
            $ok = $document->loadXML((string)$xml, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (!$ok) {
                throw new \RuntimeException('После подстановки значений документ повреждён: файл не сформирован.');
            }
        }
    }

    /** A value as the text of a run: escaped, line breaks as breaks of Word, no control characters. */
    public static function xmlText(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
        $value = htmlspecialchars(str_replace(["\r\n", "\r"], "\n", $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return str_replace("\n", '</w:t><w:br/><w:t xml:space="preserve">', $value);
    }
}
