<?php
/**
 * A conditional DOCX for the tests of contract templates (step Д2-2): made by code, with nobody's real
 * requisites. A paragraph is a list of text pieces — each piece is one run of Word, so a mark given as
 * two pieces is «torn by formatting».
 *
 *   $docx = require __DIR__.'/support/docx-fixture.php';
 *   $path = $docx->make([['Договор № ${contract.number}'], ['${party.', 'name}']]);       // paragraphs of runs
 *   $path = $docx->make($paragraphs, ['table' => [['${item.n}', '${item.name}']], 'header' => [...], 'footnotes' => [...]]);
 *   $text = $docx->text($path);            // the text of the body, paragraphs joined by "\n", breaks as "\n"
 *   $docx->cleanup();                      // the files made by this run
 */
return new class {
    /** @var string[] */
    private $files = [];

    const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

    private function run(string $text, bool $bold = false): string
    {
        return '<w:r>'.($bold ? '<w:rPr><w:b/></w:rPr>' : '').'<w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t></w:r>';
    }

    /** @param array $paragraphs list of paragraphs, a paragraph is a list of pieces (every second piece is bold: another formatting) */
    private function paragraphs(array $paragraphs): string
    {
        $xml = '';
        foreach ($paragraphs as $pieces) {
            $xml .= '<w:p>';
            foreach (array_values((array)$pieces) as $index => $piece) {
                $xml .= $this->run((string)$piece, $index % 2 === 1);
            }
            $xml .= '</w:p>';
        }

        return $xml;
    }

    /**
     * @param array $paragraphs the body
     * @param array $options    table — rows of cells (a table after the paragraphs); header, footer, footnotes — paragraphs;
     *                          no_settings — without the settings part; raw — bytes to write instead of a document (a file that is not a DOCX)
     */
    public function make(array $paragraphs, array $options = []): string
    {
        $path = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sx-docx-fixture-'.bin2hex(random_bytes(6)).'.docx';
        $this->files[] = $path;
        if (array_key_exists('raw', $options)) {
            file_put_contents($path, (string)$options['raw']);

            return $path;
        }
        $body = $this->paragraphs($paragraphs);
        if (!empty($options['table'])) {
            $body .= '<w:tbl><w:tblPr><w:tblW w:w="0" w:type="auto"/></w:tblPr><w:tr><w:tc><w:p>'.$this->run('№').'</w:p></w:tc><w:tc><w:p>'.$this->run('Наименование').'</w:p></w:tc></w:tr>';
            foreach ($options['table'] as $row) {
                $body .= '<w:tr>';
                foreach ($row as $cell) {
                    $body .= '<w:tc><w:p>'.$this->run((string)$cell).'</w:p></w:tc>';
                }
                $body .= '</w:tr>';
            }
            $body .= '</w:tbl>';
        }
        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .(empty($options['no_settings']) ? '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>' : '');
        // Word always writes the settings part; the library rewrites it when it saves a document. `no_settings` — a document made not by Word.
        $rels = empty($options['no_settings']) ? '<Relationship Id="rsettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>' : '';
        $sect = '';
        foreach (['header' => 'header', 'footer' => 'footer'] as $key => $kind) {
            if (!empty($options[$key])) {
                $types .= '<Override PartName="/word/'.$kind.'1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.'.$kind.'+xml"/>';
                $rels .= '<Relationship Id="r'.$kind.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$kind.'" Target="'.$kind.'1.xml"/>';
                $sect .= '<w:'.$kind.'Reference w:type="default" r:id="r'.$kind.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/>';
            }
        }
        if (!empty($options['footnotes'])) {
            $types .= '<Override PartName="/word/footnotes.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footnotes+xml"/>';
            $rels .= '<Relationship Id="rfootnotes" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="footnotes.xml"/>';
        }
        $types .= '</Types>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('docx fixture: the file is not created');
        }
        $zip->addFromString('[Content_Types].xml', $types);
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.self::NS.'><w:body>'.$body
            .'<w:sectPr>'.$sect.'<w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:body></w:document>');
        empty($options['no_settings']) && $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:settings '.self::NS.'><w:zoom w:percent="100"/></w:settings>');
        foreach (['header' => 'hdr', 'footer' => 'ftr'] as $key => $root) {
            if (!empty($options[$key])) {
                $zip->addFromString('word/'.$key.'1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:'.$root.' '.self::NS.'>'.$this->paragraphs($options[$key]).'</w:'.$root.'>');
            }
        }
        if (!empty($options['footnotes'])) {
            $zip->addFromString('word/footnotes.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:footnotes '.self::NS.'><w:footnote w:id="1">'
                .$this->paragraphs($options['footnotes']).'</w:footnote></w:footnotes>');
        }
        $zip->close();

        return $path;
    }

    /** The text of a part of a document: paragraphs joined by "\n", a break of Word as "\n". */
    public function text(string $path, string $part = 'word/document.xml'): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('docx fixture: not a zip: '.$path);
        }
        $xml = (string)$zip->getFromName($part);
        $zip->close();
        $document = new DOMDocument();
        if ($xml === '' || !$document->loadXML($xml)) {
            throw new RuntimeException('docx fixture: the part is not XML: '.$part);
        }
        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $lines = [];
        foreach ($document->getElementsByTagNameNS($ns, 'p') as $paragraph) {
            $line = '';
            $walk = static function (DOMNode $node) use (&$walk, &$line, $ns) {
                foreach ($node->childNodes as $child) {
                    if ($child->namespaceURI === $ns && $child->localName === 't') {
                        $line .= $child->textContent;
                    } elseif ($child->namespaceURI === $ns && $child->localName === 'br') {
                        $line .= "\n";
                    } else {
                        $walk($child);
                    }
                }
            };
            $walk($paragraph);
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /** The document opens as a DOCX: a zip whose every XML part is well-formed. */
    public function isReadable(string $path): bool
    {
        $zip = new ZipArchive();
        if (!is_file($path) || $zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('word/document.xml') !== false && $zip->locateName('[Content_Types].xml') !== false;
        for ($i = 0; $ok && $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (substr($name, -4) === '.xml' || substr($name, -5) === '.rels') {
                $document = new DOMDocument();
                $xml = (string)$zip->getFromIndex($i);
                $ok = $xml !== '' && @$document->loadXML($xml) !== false;
            }
        }
        $zip->close();

        return $ok;
    }

    public function cleanup(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->files = [];
    }
};
