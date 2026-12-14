<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\contract\ContractException;
use skeeks\cms\contract\ContractFeed;
use skeeks\cms\contract\ContractFileRemoval;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractTemplate;

/**
 * The PDF of a generated contract (step Д2-4): made from the generated DOCX
 * by PdfConverter and kept beside it as a file of the contract of the same
 * kind («текст договора»).
 *
 * The pair is told by a link: `cms_contract_file.source_storage_file_id` of
 * the PDF names the DOCX it was made from, in the same contract. A PDF is
 * shown, downloaded and sent as the PDF of the contract only while its
 * source is the current generated DOCX; it goes with its DOCX (a
 * regeneration, a removal in the form — CmsContractFile).
 *
 * A refusal of the conversion never cancels the contract or its DOCX: the
 * reason is kept in `cms_contract.pdf_error` for the card, and «Сформировать
 * PDF» (request()) repeats the conversion alone.
 *
 * Without the columns (m261214_170000) or without a converter nothing here
 * runs a program: a contract is issued in DOCX as before.
 */
class ContractPdf
{
    const ALREADY_ERROR = 'PDF этого файла уже сформирован.';
    const NO_DOCX_ERROR = 'У договора нет файла, сформированного по шаблону: сначала сформируйте файл.';

    private static $_ready;

    public static function instance(): self
    {
        // Through the container: a project may replace the class.
        return \Yii::$container->get(self::class);
    }

    /** The columns of the step exist (m261214_170000). */
    public static function ready(): bool
    {
        if (self::$_ready === null) {
            self::$_ready = CmsContractTemplate::ready() && CmsContract::hasColumn('pdf_error') && CmsContract::hasColumn('source_storage_file_id', CmsContractFile::tableName());
        }

        return self::$_ready;
    }

    /** The schema was changed (a test of the migration). */
    public static function resetReady(): void
    {
        self::$_ready = null;
    }

    /** The site makes PDFs: the columns exist and a converter is configured. */
    public function isAvailable(): bool
    {
        return static::ready() && PdfConverter::instance()->isConfigured();
    }

    /** The generated DOCX of the contract — the generated file that is not itself made from another file; null — none. */
    public function docxOf(CmsContract $contract): ?CmsContractFile
    {
        foreach (ContractGenerator::instance()->generatedFiles($contract) as $file) {
            if (!static::ready() || !$file->source_storage_file_id) {
                return $file;
            }
        }

        return null;
    }

    /** The PDF made from the generated DOCX of the contract; null — none. */
    public function pdfOf(CmsContract $contract): ?CmsContractFile
    {
        if (!static::ready() || !($docx = $this->docxOf($contract))) {
            return null;
        }

        return CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id, 'source_storage_file_id' => (int)$docx->storage_file_id])
            ->orderBy(['id' => SORT_DESC])->one();
    }

    /**
     * What the card shows about the PDF.
     *
     * @return array docx, pdf (CmsContractFile|null), available (bool: the site has a converter),
     *               error (string|null: why the PDF of the current file was not made)
     */
    public function state(CmsContract $contract): array
    {
        $docx = $this->docxOf($contract);
        $pdf = $docx ? $this->pdfOf($contract) : null;

        return [
            'docx' => $docx,
            'pdf' => $pdf,
            'available' => $this->isAvailable(),
            'error' => static::ready() && $docx && !$pdf && trim((string)$contract->pdf_error) !== '' ? (string)$contract->pdf_error : null,
        ];
    }

    /**
     * Why «Сформировать PDF» is not offered; null — it is. The right and the state are those of the generation
     * of the file itself (a sent or signed contract keeps its files as they are).
     *
     * @param \skeeks\cms\models\User|null $user null — the acting employee
     */
    public function denyReason(CmsContract $contract, $user = null): ?string
    {
        if (!static::ready()) {
            return CmsContractTemplate::NOT_MIGRATED_ERROR;
        }
        if ($reason = ContractGenerator::instance()->denyReason($contract, $user)) {
            return $reason;
        }
        if (!PdfConverter::instance()->isConfigured()) {
            return PdfConverter::NOT_CONFIGURED;
        }
        if (!$this->docxOf($contract)) {
            return self::NO_DOCX_ERROR;
        }

        return $this->pdfOf($contract) ? self::ALREADY_ERROR : null;
    }

    public function can(CmsContract $contract, $user = null): bool
    {
        return $this->denyReason($contract, $user) === null;
    }

    /**
     * «Сформировать PDF»: the conversion alone, for the generated DOCX the contract has.
     *
     * @throws \yii\base\UserException a refusal with words for a person
     */
    public function request(CmsContract $contract, $user = null): CmsContractFile
    {
        if ($reason = $this->denyReason($contract, $user)) {
            throw new ContractException($reason);
        }
        $file = $this->make($contract, $user);
        if (!$file) {
            $fresh = CmsContract::findOne((int)$contract->id);
            throw new ContractException('PDF не сформирован: '.($fresh && trim((string)$fresh->pdf_error) !== '' ? $fresh->pdf_error : PdfConverter::FAILED).'.');
        }

        return $file;
    }

    /**
     * After a generation (ContractGenerator::generate()) and for «Сформировать PDF»: converts the generated DOCX
     * and attaches the PDF. Never throws a refusal of the conversion — it is stored for the card.
     *
     * @return CmsContractFile|null the PDF; null — not made (no converter, a refusal, nothing to convert)
     */
    public function make(CmsContract $contract, $user = null): ?CmsContractFile
    {
        if (!$this->isAvailable() || !($docx = $this->docxOf($contract)) || $this->pdfOf($contract)) {
            return null;
        }
        $stored = $docx->storageFile;
        $source = $stored && $stored->cluster ? (string)$stored->rootSrc : '';
        $target = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sx-contract-'.(int)$contract->id.'-'.bin2hex(random_bytes(6)).'.pdf';
        $storedPath = null;
        try {
            // The conversion takes seconds: it runs outside a transaction, the result is attached under the lock.
            PdfConverter::instance()->convert($source, $target);
            $transaction = \Yii::$app->db->beginTransaction();
            try {
                $file = $this->attach($contract, $docx, $target, $storedPath);
                $transaction->commit();

                return $file;
            } catch (\Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }
        } catch (PdfConverterException $e) {
            $this->writeError($contract, $e->getMessage());
        } catch (\yii\base\UserException $e) {
            // The contract changed while the document was converted (a new file, a sending): nothing to attach.
            \Yii::info('ContractPdf: contract #'.(int)$contract->id.': '.$e->getMessage(), __METHOD__);
        } catch (\Throwable $e) {
            \Yii::error('ContractPdf: contract #'.(int)$contract->id.': '.$e->getMessage(), __METHOD__);
            $this->writeError($contract, PdfConverter::FAILED);
        } finally {
            if (is_file($target)) {
                @unlink($target);
            }
        }
        // The row of the stored file went with the rollback; its bytes must not stay in the storage.
        if ($storedPath && is_file($storedPath)) {
            @unlink($storedPath);
        }

        return null;
    }

    /** Inside a transaction: the contract is locked, the DOCX is still the current one, the PDF becomes its pair. */
    private function attach(CmsContract $contract, CmsContractFile $docx, string $pdfPath, ?string &$storedPath): CmsContractFile
    {
        if (!$contract->refreshLocked()) {
            throw new ContractException('Договор не найден.');
        }
        if (ContractGenerator::instance()->isFixed($contract)) {
            throw new ContractException(ContractGenerator::SENT_ERROR);
        }
        unset($contract->contractFiles);
        $current = $this->docxOf($contract);
        if (!$current || (int)$current->storage_file_id !== (int)$docx->storage_file_id) {
            throw new ContractException('Файл договора сформирован заново: PDF прежнего файла не нужен.');
        }
        if ($this->pdfOf($contract)) {
            throw new ContractException(self::ALREADY_ERROR);
        }
        $name = preg_replace('/\.docx$/iu', '', ContractGenerator::instance()->fileName($contract)).'.pdf';
        $stored = \Yii::$app->storage->upload($pdfPath, ['original_name' => $name]);
        if (!$stored || !$stored->id) {
            throw new \RuntimeException('The PDF is not saved in the storage.');
        }
        $storedPath = $stored->cluster ? (string)$stored->rootSrc : null;
        $file = new CmsContractFile([
            'cms_contract_id' => (int)$contract->id,
            'storage_file_id' => (int)$stored->id,
            'role' => CmsContractFile::ROLE_DRAFT,
            'priority' => (int)$docx->priority + 1,
        ]);
        $file->template_version_id = (int)$docx->template_version_id;
        $file->source_storage_file_id = (int)$docx->storage_file_id;
        if (!$file->save()) {
            throw new \RuntimeException('The PDF is not attached to the contract.');
        }
        $contract->updateAttributes(['pdf_error' => null]);
        unset($contract->contractFiles);
        ContractFeed::write($contract, ContractFeed::TYPE_FILE, 'Сформирован PDF файла договора',
            ['role' => CmsContractFile::ROLE_DRAFT, 'storage_file_ids' => [(int)$stored->id], 'template_version_id' => (int)$docx->template_version_id]);

        return $file;
    }

    /** The reason for the card; written past the rules and the journal of the contract, as the state of a generation. */
    private function writeError(CmsContract $contract, string $reason): void
    {
        if (static::ready()) {
            CmsContract::updateAll(['pdf_error' => mb_substr($reason, 0, 255)], ['id' => (int)$contract->id]);
            $contract->pdf_error = mb_substr($reason, 0, 255);
        }
    }

    /**
     * A generation replaced the file of the contract: the reason of the former file is not about the new one.
     * Called by ContractGenerator inside its transaction.
     */
    public function reset(CmsContract $contract): void
    {
        if (static::ready() && trim((string)$contract->pdf_error) !== '') {
            $contract->updateAttributes(['pdf_error' => null]);
        }
    }

    /** The PDFs made from the file (the same contract): they go with it. Called when the link of the file is removed. */
    public static function removeMadeFrom(CmsContractFile $source): void
    {
        if (!static::ready() || !$source->storage_file_id) {
            return;
        }
        $made = CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$source->cms_contract_id, 'source_storage_file_id' => (int)$source->storage_file_id])->all();
        foreach ($made as $pdf) {
            // A PDF a sending names is the history of what was sent: it stays as the sent file, no longer a pair.
            if (\skeeks\cms\models\CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$pdf->cms_contract_id, 'storage_file_id' => (int)$pdf->storage_file_id])->exists()) {
                $pdf->updateAttributes(['role' => CmsContractFile::ROLE_SENT, 'template_version_id' => null, 'source_storage_file_id' => null]);
                continue;
            }
            $pdf->delete();
            ContractFileRemoval::schedule((int)$pdf->storage_file_id);
        }
    }
}
