<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

/**
 * DOCX → PDF by LibreOffice without an interface (step Д2-4).
 *
 * The program is a setting of the site — `Skeeks::$contractPdfConverter`,
 * the path to `soffice`; empty — the site has no converter and nothing here
 * runs a process (a contract is issued in DOCX).
 *
 * How a run is made safe and predictable:
 * - no shell: the command is an array of arguments (proc_open());
 * - a working directory of its own for every run, removed afterwards whatever
 *   the outcome: the profile of the program (`-env:UserInstallation`), a copy
 *   of the document under a neutral name, the output. Two runs never share a
 *   profile, and the user of the web server needs no home directory;
 * - the profile is written before the start with the macros switched off and
 *   the links of a document never updated (registrymodifications.xcu), and
 *   the document is opened by the Word filter only (`--infilter`): a DOCX
 *   made from a template uploaded by an employee is still an untrusted file;
 * - a time limit: a run that does not finish is killed with every process it
 *   started (they carry the profile directory in their command line);
 * - the result is checked — it exists, is not empty and begins as a PDF.
 *
 * A refusal is a PdfConverterException with words for a person; the technical
 * text goes to the application log.
 */
class PdfConverter
{
    const NOT_CONFIGURED = 'На сайте не установлен конвертер PDF — договор выпускается в DOCX.';
    const NOT_STARTED = 'конвертер PDF не запустился';
    const TIMEOUT = 'конвертер PDF не уложился в отведённое время';
    const FAILED = 'конвертер PDF завершился с ошибкой';
    const EMPTY_RESULT = 'конвертер PDF вернул пустой или испорченный файл';

    /** The filter LibreOffice opens the document with: nothing but a Word document is read. */
    const INPUT_FILTER = 'MS Word 2007 XML';

    public static function instance(): self
    {
        // Through the container: a project may replace the class.
        return \Yii::$container->get(self::class);
    }

    /** The configured path of the program; '' — the site has no converter. */
    public function binary(): string
    {
        $skeeks = \Yii::$app->has('skeeks') ? \Yii::$app->skeeks : null;

        return $skeeks && isset($skeeks->contractPdfConverter) ? trim((string)$skeeks->contractPdfConverter) : '';
    }

    /** Seconds one conversion may take. */
    public function timeout(): int
    {
        $skeeks = \Yii::$app->has('skeeks') ? \Yii::$app->skeeks : null;
        $seconds = $skeeks && isset($skeeks->contractPdfTimeout) ? (int)$skeeks->contractPdfTimeout : 0;

        return $seconds > 0 ? $seconds : 60;
    }

    /** The site has a converter: the path is set (the program itself is not asked here). */
    public function isConfigured(): bool
    {
        return $this->binary() !== '';
    }

    /**
     * Makes $pdfPath from the document $docxPath.
     *
     * @throws PdfConverterException a refusal with a reason for a person
     */
    public function convert(string $docxPath, string $pdfPath): void
    {
        $binary = $this->binary();
        if ($binary === '') {
            throw new PdfConverterException(self::NOT_CONFIGURED);
        }
        if (!is_file($docxPath) || !is_readable($docxPath)) {
            throw $this->refusal(self::FAILED, 'the document is not readable: '.$docxPath);
        }
        if (!function_exists('proc_open') || !is_file($binary) || !is_executable($binary)) {
            throw $this->refusal(self::NOT_STARTED, 'the program is not found or not executable: '.$binary);
        }
        $work = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sx-contract-pdf-'.bin2hex(random_bytes(8));
        try {
            foreach ([$work, $work.'/profile/user', $work.'/in', $work.'/out'] as $dir) {
                if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw $this->refusal(self::NOT_STARTED, 'the working directory is not created: '.$dir);
                }
            }
            file_put_contents($work.'/profile/user/registrymodifications.xcu', $this->profileSettings());
            $input = $work.'/in/contract.docx';
            if (!@copy($docxPath, $input)) {
                throw $this->refusal(self::NOT_STARTED, 'the document is not copied into the working directory');
            }
            $this->run($this->command($binary, $work, $input), $work);
            $made = $work.'/out/contract.pdf';
            clearstatcache(true, $made);
            if (!is_file($made) || filesize($made) < 5 || file_get_contents($made, false, null, 0, 5) !== '%PDF-') {
                throw $this->refusal(self::EMPTY_RESULT, 'no PDF in the output directory, or it is empty or does not begin as a PDF');
            }
            if (!@copy($made, $pdfPath)) {
                throw $this->refusal(self::FAILED, 'the PDF is not copied to '.$pdfPath);
            }
        } finally {
            $this->removeDirectory($work);
        }
    }

    /** @return string[] the command: the program and its arguments, no shell */
    protected function command(string $binary, string $work, string $input): array
    {
        return [
            $binary,
            '-env:UserInstallation=file://'.str_replace(DIRECTORY_SEPARATOR, '/', $work).'/profile',
            '--headless', '--invisible', '--norestore', '--nolockcheck', '--nodefault', '--nologo', '--nofirststartwizard',
            '--infilter='.self::INPUT_FILTER,
            '--convert-to', 'pdf:writer_pdf_Export',
            '--outdir', $work.'/out',
            $input,
        ];
    }

    /**
     * The settings a fresh profile starts with: no macro is executed (the highest level and the execution switched
     * off), the links of a document are never updated, and content by a link of an untrusted document is not loaded.
     */
    protected function profileSettings(): string
    {
        $item = static fn(string $path, string $name, string $type, string $value) => '<item oor:path="'.$path.'"><prop oor:name="'.$name.'" oor:op="fuse"><value>'.$value.'</value></prop></item>';

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .$item('/org.openoffice.Office.Common/Security/Scripting', 'MacroSecurityLevel', 'int', '3')
            .$item('/org.openoffice.Office.Common/Security/Scripting', 'DisableMacrosExecution', 'boolean', 'true')
            .$item('/org.openoffice.Office.Common/Security/Scripting', 'BlockUntrustedRefererLinks', 'boolean', 'true')
            .$item('/org.openoffice.Office.Writer/Content/Update', 'Link', 'int', '0')
            .$item('/org.openoffice.Office.Common/Misc', 'FirstRun', 'boolean', 'false')
            .'</oor:items>'."\n";
    }

    /** Runs the command and waits for it no longer than the limit. */
    protected function run(array $command, string $work): void
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $work.'/stdout.log', 'w'], 2 => ['file', $work.'/stderr.log', 'w']];
        if (DIRECTORY_SEPARATOR === '\\') {
            $descriptors[0] = ['file', 'NUL', 'r'];
        }
        // An environment of its own: the home and the temporary directory are the working one.
        $env = ['HOME' => $work, 'TMPDIR' => $work, 'TMP' => $work, 'LANG' => 'C.UTF-8', 'PATH' => (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')];
        $process = @proc_open($command, $descriptors, $pipes, $work, $env);
        if (!is_resource($process)) {
            throw $this->refusal(self::NOT_STARTED, 'proc_open() failed for '.$command[0]);
        }
        $deadline = microtime(true) + $this->timeout();
        $exit = null;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = (int)$status['exitcode'];
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        if ($exit === null) {
            $this->killTree($process, $work);
            proc_close($process);
            throw $this->refusal(self::TIMEOUT, 'no answer in '.$this->timeout().' s');
        }
        proc_close($process);
        // The program may leave a helper behind even after a normal end.
        $this->killTree(null, $work);
        if ($exit !== 0) {
            throw $this->refusal(self::FAILED, 'exit code '.$exit.': '.mb_substr(trim((string)@file_get_contents($work.'/stderr.log')), 0, 500));
        }
    }

    /**
     * Kills the process and everything it started: the processes of a run carry its working directory in their
     * command line (the profile argument), so they are found by it.
     *
     * @param resource|null $process
     */
    protected function killTree($process, string $work): void
    {
        if (is_resource($process)) {
            @proc_terminate($process, 9);
        }
        if (!function_exists('posix_kill') || !is_dir('/proc')) {
            return;
        }
        foreach ($this->processesOf($work) as $pid) {
            @posix_kill($pid, 9);
        }
    }

    /** @return int[] the processes whose command line names the working directory (Linux) */
    public function processesOf(string $work): array
    {
        $pids = [];
        foreach (@scandir('/proc') ?: [] as $entry) {
            if (!ctype_digit((string)$entry) || (int)$entry === getmypid()) {
                continue;
            }
            $line = @file_get_contents('/proc/'.$entry.'/cmdline');
            if ($line !== false && $line !== '' && strpos($line, $work) !== false) {
                $pids[] = (int)$entry;
            }
        }

        return $pids;
    }

    protected function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /** A refusal for a person; the technical text goes to the log. */
    protected function refusal(string $reason, string $technical): PdfConverterException
    {
        \Yii::warning('PdfConverter: '.$reason.' — '.$technical, __METHOD__);

        return new PdfConverterException($reason);
    }
}
