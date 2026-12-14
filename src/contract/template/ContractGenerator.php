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
use skeeks\cms\contract\ContractService;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\models\CmsContractTypeProperty;

/**
 * The file of a contract made from a template (step Д2-2).
 *
 * - The generated DOCX is a file of the contract with the kind «текст
 *   договора» (`draft`) and the mark `template_version_id`: the rule «без
 *   файла договор не отправляется и не подписывается» is met by it at once.
 * - A regeneration replaces only the files with that mark and never one a
 *   person uploaded; the replaced file leaves the storage after the commit
 *   (ContractFileRemoval), so a failure keeps the previous file.
 * - Allowed while the contract is a draft that was neither sent nor signed
 *   (isFixed()): after a sending the file and `template_data` do not change.
 *   «Вернуть в работу» makes a draft and allows it again; the file an
 *   earlier sending names is then kept as the sent one.
 * - The state of the generation (`generation_status`, `generated_at`,
 *   `generation_error`, `template_data`) is written past the journal of the
 *   contract (updateAttributes()): it is not a change made by a person.
 * - With the `jobs` component and the registered type the file is made by a
 *   background job; otherwise in the request.
 */
class ContractGenerator
{
    const STATUS_NONE = 'none';
    const STATUS_QUEUED = 'queued';
    const STATUS_DONE = 'done';
    const STATUS_ERROR = 'error';

    const JOB_TYPE = 'cms.contract-generate';

    /** A queued generation nobody picked up for this long may be asked again (a worker is not running). */
    const QUEUE_STALE_SECONDS = 300;

    const SENT_ERROR = 'Договор отправлен или подписан: файл по шаблону больше не формируется. Чтобы сформировать заново, администратор возвращает договор в работу.';
    const NO_TEMPLATE_ERROR = 'Выберите шаблон.';
    const FAILED_ERROR = 'Не удалось сформировать файл по шаблону. Попробуйте ещё раз; если ошибка повторится — обратитесь к администратору.';
    const PARENT_HIDDEN_ERROR = 'Основной договор вам недоступен: сформировать этот документ по шаблону может сотрудник, который видит основной договор.';

    /** What a line of «чего не хватает» points to: the controller turns it into a link. */
    const TARGET_CONTRACT = 'contract';
    const TARGET_CONTRACTOR = 'contractor';
    const TARGET_OUR_CONTRACTOR = 'our_contractor';
    const TARGET_TEMPLATES = 'templates';
    const TARGET_TYPE = 'type';

    public static function instance(): self
    {
        // Through the container: a project may replace the class.
        return \Yii::$container->get(self::class);
    }

    /** The stored state of the generation; `none` without the column. */
    public static function statusOf(CmsContract $contract): string
    {
        $status = $contract->hasAttribute('generation_status') ? (string)$contract->generation_status : '';

        return in_array($status, [self::STATUS_QUEUED, self::STATUS_DONE, self::STATUS_ERROR], true) ? $status : self::STATUS_NONE;
    }

    /**
     * Why a file cannot be generated for the contract now; null — it can.
     * The right is the one of editing the contract.
     *
     * @param \skeeks\cms\models\User|null $user null — the acting employee
     */
    public function denyReason(CmsContract $contract, $user = null): ?string
    {
        if (!CmsContractTemplate::ready()) {
            return CmsContractTemplate::NOT_MIGRATED_ERROR;
        }
        if ($reason = ContractService::instance()->denyReason(ContractService::ACTION_UPDATE, $contract, $user)) {
            return $reason;
        }

        return $this->isFixed($contract) ? self::SENT_ERROR : null;
    }

    /**
     * The contract is not a draft being prepared any more: it was sent or
     * signed. The sign is the one of Д1 — the snapshot of the requisites,
     * written by the first sending or signature and cleared by «Вернуть в
     * работу» (the summary of the sendings stays after a return, so it is
     * not asked).
     */
    public function isFixed(CmsContract $contract): bool
    {
        return $contract->status !== CmsContract::STATUS_DRAFT || $contract->snapshot_at || $contract->signed_our_at || $contract->signed_party_at;
    }

    public function can(CmsContract $contract, $user = null): bool
    {
        return $this->denyReason($contract, $user) === null;
    }

    /**
     * The card offers «Сформировать по шаблону» and the step «Сформируйте
     * файл договора»: the generation is allowed and the library is installed.
     * Without the library nothing is offered (owner's decision 13.12.2026) —
     * a direct request still gets the refusal of missing().
     */
    public function isOffered(CmsContract $contract, $user = null): bool
    {
        return DocxTemplate::available() && $this->can($contract, $user);
    }

    /** The generated files of the contract (the mark `template_version_id`). */
    public function generatedFiles(CmsContract $contract): array
    {
        if (!CmsContractTemplate::ready() || $contract->isNewRecord) {
            return [];
        }

        return CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id])->andWhere(['not', ['template_version_id' => null]])->all();
    }

    /**
     * What the contract lacks to be generated from the edition.
     *
     * @param CmsContractTemplateVersion|null $version null — no template is chosen (the kind has none)
     * @param \skeeks\cms\models\User|null    $user    the acting employee
     * @return array list of `['text' => string, 'blocking' => bool, 'target' => TARGET_*|null, 'id' => int|null, 'field' => string|null]`
     */
    public function missing(CmsContract $contract, ?CmsContractTemplateVersion $version, $user = null): array
    {
        $items = [];
        // $field — the attribute of the target to correct: the window of «Исправить» is opened at its input.
        $add = static function (string $text, bool $blocking, ?string $target = null, ?int $id = null, ?string $field = null) use (&$items) {
            $items[] = ['text' => $text, 'blocking' => $blocking, 'target' => $target, 'id' => $id, 'field' => $field];
        };
        $uses = static fn(array $tags) => $version ? $version->hasAnyTag($tags) : false;

        if (!DocxTemplate::available()) {
            $add(DocxTemplate::NO_LIBRARY_ERROR, true);
        }
        if (!$version) {
            $type = $contract->contractType;
            $add($contract->parent_id
                ? 'Для этого документа нет шаблона: добавьте шаблон вида «'.($type ? $type->name : '').'» для документа «'.$contract->kindName.'» и загрузите его редакцию.'
                : 'У вида договора «'.($type ? $type->name : '').'» нет шаблона с загруженной редакцией.', true, self::TARGET_TEMPLATES);
        } elseif (!$version->getFilePath()) {
            $add('Файл редакции шаблона не найден в хранилище: загрузите редакцию заново.', true, self::TARGET_TEMPLATES, (int)$version->cms_contract_template_id);
        }

        // The requisites of both sides — the rule of a sending and a signature (Д1-8).
        if ($error = $contract->requisitesError()) {
            $add($error, true, self::TARGET_CONTRACT, (int)$contract->id);
        }
        foreach ([
            ContractTags::SIDE_PARTY => [$contract->getPartyRequisites(), $contract->contractor, self::TARGET_CONTRACTOR, 'У контрагента'],
            ContractTags::SIDE_OUR => [$contract->getOurRequisites(), $contract->ourContractor, self::TARGET_OUR_CONTRACTOR, 'В наших реквизитах'],
        ] as $side => [$requisites, $live, $target, $whose]) {
            if (!$requisites) {
                continue;
            }
            $id = $live ? (int)$live->id : null;
            $name = trim((string)($requisites['name'] ?? ''));
            $whose .= $name !== '' ? ' «'.$name.'»' : '';
            $type = (string)($requisites['type'] ?? '');
            $empty = static fn(string $field) => trim((string)($requisites[$field] ?? '')) === '';
            $business = in_array($type, [CmsContractor::TYPE_LEGAL, CmsContractor::TYPE_INDIVIDUAL], true);
            $composite = [$side.'.intro', $side.'.requisites'];
            if ($business && $empty('inn')) {
                $add($whose.' не указан ИНН.', $uses(array_merge([$side.'.inn'], $composite)), $target, $id, 'inn');
            }
            if ($business && $empty('address')) {
                $add($whose.' не указан адрес.', $uses([$side.'.address', $side.'.requisites']), $target, $id, 'address');
            }
            // The signer: an organisation needs one; a sole proprietor signs himself.
            if ($type === CmsContractor::TYPE_LEGAL) {
                $fields = [
                    'signer_name' => ['ФИО подписанта', [$side.'.signer', $side.'.signer_short']],
                    'signer_name_genitive' => ['ФИО подписанта в родительном падеже', [$side.'.signer_genitive', $side.'.intro']],
                    'signer_position' => ['должность подписанта', [$side.'.position']],
                    'signer_position_genitive' => ['должность подписанта в родительном падеже', [$side.'.position_genitive', $side.'.intro']],
                    'signer_basis' => ['основание полномочий подписанта', [$side.'.basis', $side.'.intro']],
                ];
                $needed = $absent = [];
                $firstNeeded = null;
                foreach ($fields as $field => [$label, $tags]) {
                    if ($empty($field)) {
                        $absent[] = $label;
                        if ($uses($tags)) {
                            $needed[] = $label;
                            $firstNeeded = $firstNeeded ?? $field;
                        }
                    }
                }
                if ($needed) {
                    $add($whose.' не указаны данные подписанта, которые шаблон подставляет в текст: '.implode(', ', $needed).'.', true, $target, $id, $firstNeeded);
                } elseif ($absent && $empty('signer_name')) {
                    $add($whose.' не указан подписант.', false, $target, $id, 'signer_name');
                }
                // The gender (Д2-2а): a warning — without it the text says «действующего».
                if (CmsContract::contractorSnapshotHasSignerGender() && $empty('signer_gender')
                    && $uses([$side.'.intro', $side.'.acting'])) {
                    $add($whose.' не указан род подписанта: в тексте будет «действующего на основании…».', false, $target, $id, 'signer_gender');
                }
                // The genitive is a copy of the nominative (the form puts it as a draft): a warning — «в лице Генеральный директор …».
                $same = [];
                foreach ([
                    'signer_name_genitive' => ['signer_name', 'ФИО', [$side.'.signer_genitive', $side.'.intro']],
                    'signer_position_genitive' => ['signer_position', 'должность', [$side.'.position_genitive', $side.'.intro']],
                ] as $field => [$nominative, $label, $tags]) {
                    if (!$empty($field) && $uses($tags)
                        && mb_strtolower(trim((string)$requisites[$field])) === mb_strtolower(trim((string)($requisites[$nominative] ?? '')))) {
                        $same[$field] = $label;
                    }
                }
                if ($same) {
                    $add($whose.' родительный падеж подписанта совпадает с именительным ('.implode(', ', $same).'): проверьте падеж — иначе в тексте будет «в лице '
                        .trim(($requisites['signer_position_genitive'] ?? '').' '.($requisites['signer_name_genitive'] ?? '')).'».', false, $target, $id, array_key_first($same));
                }
            }
            if ($empty('doc_emails') && ($side === ContractTags::SIDE_PARTY || $uses([$side.'.emails']))) {
                $add($whose.' не указана почта для обмена документами.', false, $target, $id, 'doc_emails');
            }
        }

        if (trim((string)$contract->number) === '' && $uses(['contract.number'])) {
            $add('Укажите номер договора: шаблон подставляет его в текст.', true, self::TARGET_CONTRACT, (int)$contract->id, 'number');
        }
        if (!$contract->contract_date && $uses(['contract.date', 'contract.date_text'])) {
            $add('Не указана дата договора: в тексте на её месте будет пусто.', false, self::TARGET_CONTRACT, (int)$contract->id, 'contract_date');
        }
        if ($contract->parent_id && $uses(['parent.number', 'parent.date', 'parent.date_text']) && !ContractTags::parentOf($contract, $user)) {
            $add(self::PARENT_HIDDEN_ERROR, true);
        }
        // Д2-3а: an empty additional field of the kind. «Обязательно» stops the generation only when the template has
        // the mark of the field (a field the text does not use cannot spoil it) — else it is a warning, as «желательно».
        $properties = $contract->getTypeProperties();
        $texts = $properties ? $contract->getTypePropertyTexts() : [];
        $form = $properties ? $contract->getTypePropertiesModel() : null;
        foreach ($properties as $code => $property) {
            if (!$property->required_mode || ($texts[$code] ?? '') !== '') {
                continue;
            }
            $used = $uses([$property->tag]);
            $add('Не заполнено поле «'.$property->name.'»'.($used ? ': шаблон подставляет его в текст.' : '.'),
                $used && $property->required_mode === CmsContractTypeProperty::REQUIRED_BLOCK, self::TARGET_CONTRACT, (int)$contract->id);
            // The window of «Исправить» opens at the input of the field (its id in the form of the contract).
            $items[count($items) - 1]['anchor'] = '#'.\yii\helpers\Html::getInputId($form, $code);
        }

        $provider = ContractDataProviders::ofContract($contract);
        if ($provider) {
            foreach ($provider->missing($contract, $user) as $item) {
                $add((string)($item['text'] ?? ''), !empty($item['blocking']), null, null);
                $items[count($items) - 1]['url'] = $item['url'] ?? null;
            }
        }
        if ($version) {
            $known = array_flip(ContractTags::names($provider, CmsContractTypeProperty::forTemplate($version->template)));
            $unknown = array_values(array_filter($version->getTagList(), static fn($tag) => !isset($known[$tag])));
            if ($unknown) {
                $add('В шаблоне есть метки, которые нечем заполнить, — они останутся в тексте как есть: '
                    .implode(', ', array_map(static fn($tag) => '${'.$tag.'}', $unknown)).'.', false, self::TARGET_TEMPLATES, (int)$version->cms_contract_template_id);
            }
        }

        return $items;
    }

    /** The blocking lines of missing() as one text; null — nothing blocks. */
    public function blockingError(CmsContract $contract, ?CmsContractTemplateVersion $version, $user = null): ?string
    {
        $texts = [];
        foreach ($this->missing($contract, $version, $user) as $item) {
            if ($item['blocking']) {
                $texts[] = $item['text'];
            }
        }

        return $texts ? implode(' ', $texts) : null;
    }

    /** The edition suits the contract: a current edition of a template offered for it. */
    public function versionError(CmsContract $contract, ?CmsContractTemplateVersion $version): ?string
    {
        if (!$version) {
            return self::NO_TEMPLATE_ERROR;
        }
        foreach (CmsContractTemplate::forContract($contract) as $template) {
            if ((int)$template->id === (int)$version->cms_contract_template_id) {
                return $version->is_current ? null : 'Эта редакция шаблона уже не текущая: выберите шаблон заново.';
            }
        }

        return 'Этот шаблон не подходит договору: выберите шаблон его вида.';
    }

    /** The background jobs are installed and know the type. */
    public function jobsAvailable(): bool
    {
        try {
            return \Yii::$app->has('jobs')
                && method_exists(\Yii::$app->jobs, 'getRegistry')
                && \Yii::$app->jobs->getRegistry()->has(self::JOB_TYPE);
        } catch (\Throwable $e) {
            \Yii::warning('ContractGenerator: cms-job is not available: '.$e->getMessage(), __METHOD__);

            return false;
        }
    }

    /**
     * «Сформировать по шаблону» / «Сформировать заново»: checks everything
     * a person can correct, then makes the file — by a background job when
     * they are installed (the state is `queued` at once), in the request
     * otherwise.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee
     * @return string the state after the call: STATUS_QUEUED or STATUS_DONE
     */
    public function request(CmsContract $contract, ?CmsContractTemplateVersion $version, $user = null): string
    {
        $this->guard($contract, $version, $user);
        // Without the background jobs — in the request; and when a queued generation was not picked up for a
        // long time (no worker runs), the person is not left waiting: the job, if it ever starts, finds nothing queued.
        if (!$this->jobsAvailable() || $this->state($contract)['stale']) {
            try {
                $this->generate($contract, $version, $user);
            } catch (\yii\base\UserException $e) {
                throw $e;
            } catch (\Throwable $e) {
                \Yii::error('ContractGenerator: contract #'.(int)$contract->id.': '.$e->getMessage(), __METHOD__);
                $this->fail($contract, self::FAILED_ERROR);
                throw new ContractException(self::FAILED_ERROR);
            }

            return self::STATUS_DONE;
        }
        $this->transaction(function () use ($contract, $version, $user) {
            $this->lockedGuard($contract, $version, $user);
            // The asked-for state: the card shows «Файл формируется…» at once, the job reads the edition from here.
            $this->writeState($contract, [
                'template_version_id' => (int)$version->id,
                'generation_status' => self::STATUS_QUEUED,
                'generation_error' => null,
                'generated_at' => time(),
            ]);
        });
        try {
            \Yii::$app->jobs->push(self::JOB_TYPE, ['contract_id' => (int)$contract->id, 'user_id' => $user ? (int)$user->id : null]);
        } catch (\Throwable $e) {
            \Yii::error('ContractGenerator: the job is not pushed: '.$e->getMessage(), __METHOD__);
            $this->fail($contract, 'Не удалось поставить задание на формирование файла. Попробуйте ещё раз.');
            throw new ContractException('Не удалось поставить задание на формирование файла. Попробуйте ещё раз.');
        }

        return self::STATUS_QUEUED;
    }

    /**
     * The work of the job: the queued contract gets its file from the
     * edition it asks for. A refusal a person can correct is stored as the
     * state `error` and is not an error of the job.
     *
     * @return string STATUS_DONE, STATUS_ERROR, or STATUS_NONE when nothing was queued
     */
    public function runQueued(int $contractId, ?int $userId = null): string
    {
        $contract = CmsContractTemplate::ready() ? CmsContract::findOne($contractId) : null;
        if (!$contract || self::statusOf($contract) !== self::STATUS_QUEUED) {
            return self::STATUS_NONE;
        }
        $user = $userId ? \skeeks\cms\models\User::findOne($userId) : null;
        $version = $contract->template_version_id ? CmsContractTemplateVersion::findOne((int)$contract->template_version_id) : null;
        try {
            $this->guard($contract, $version, $user);
            $this->generate($contract, $version, $user);

            return self::STATUS_DONE;
        } catch (\yii\base\UserException $e) {
            $this->fail($contract, $e->getMessage());

            return self::STATUS_ERROR;
        } catch (\Throwable $e) {
            \Yii::error('ContractGenerator: contract #'.$contractId.': '.$e->getMessage(), __METHOD__);
            $this->fail($contract, self::FAILED_ERROR);
            throw $e;
        }
    }

    /**
     * Makes the file now: the values of the marks, the document, the file of
     * the contract instead of the earlier generated ones — one transaction
     * under the lock of the row of the contract.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee (the provider of the kind reads by his rights)
     */
    public function generate(CmsContract $contract, ?CmsContractTemplateVersion $version, $user = null): CmsContractFile
    {
        $this->guard($contract, $version, $user);
        $dir = rtrim(sys_get_temp_dir(), '/\\');
        $target = $dir.DIRECTORY_SEPARATOR.'sx-contract-'.(int)$contract->id.'-'.bin2hex(random_bytes(6)).'.docx';
        $storedPath = null;
        try {
            // Д2-4: with a converter the PDF is made right after the DOCX, in the same job or request; the state stays
            // «Файл формируется…» until the conversion ends, whatever its outcome.
            $pdf = ContractPdf::instance();
            $converting = $pdf->isAvailable();
            $file = $this->transaction(function () use ($contract, $version, $user, $target, &$storedPath, $pdf, $converting) {
                $this->lockedGuard($contract, $version, $user);
                $provider = ContractDataProviders::ofContract($contract);
                $values = ContractTags::values($contract, $user);
                $rows = $columns = [];
                if ($provider) {
                    $values = array_map('strval', $provider->values($contract, $user)) + $values;
                    $rows = $provider->rows($contract, $user);
                    foreach (array_keys($provider->tags()) as $tag) {
                        foreach (array_keys($rows) as $table) {
                            if (strpos((string)$tag, $table.'.') === 0) {
                                $columns[$table][] = (string)$tag;
                            }
                        }
                    }
                }
                $left = DocxTemplate::render($version->getFilePath(), $values, $rows, $target, $columns);

                $stored = \Yii::$app->storage->upload($target, ['original_name' => $this->fileName($contract)]);
                if (!$stored || !$stored->id) {
                    throw new \RuntimeException('Сформированный файл не сохранён в хранилище.');
                }
                $storedPath = $stored->cluster ? (string)$stored->rootSrc : null;

                $old = $this->generatedFiles($contract);
                $file = new CmsContractFile([
                    'cms_contract_id' => (int)$contract->id,
                    'storage_file_id' => (int)$stored->id,
                    'role' => CmsContractFile::ROLE_DRAFT,
                    'priority' => (int)CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id])->max('priority') + 100,
                ]);
                $file->template_version_id = (int)$version->id;
                if (!$file->save()) {
                    throw new \RuntimeException('Не удалось прикрепить сформированный файл к договору.');
                }
                // Only the links go now — a rollback brings them back; the files leave the storage after the commit.
                foreach ($old as $previous) {
                    // A PDF went with the DOCX it was made from (CmsContractFile, Д2-4).
                    if (!CmsContractFile::find()->andWhere(['id' => (int)$previous->id])->exists()) {
                        continue;
                    }
                    // A file a sending names (the contract was sent, returned to work and is generated again) is the
                    // history of what was sent: it stays as the sent file, no longer a generated one.
                    if (CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$contract->id, 'storage_file_id' => (int)$previous->storage_file_id])->exists()) {
                        $previous->updateAttributes(['role' => CmsContractFile::ROLE_SENT, 'template_version_id' => null]);
                        continue;
                    }
                    $previous->delete();
                    ContractFileRemoval::schedule((int)$previous->storage_file_id);
                }
                unset($contract->contractFiles);

                $this->writeState($contract, [
                    'template_version_id' => (int)$version->id,
                    'template_data' => json_encode(['values' => $values, 'rows' => $rows, 'left' => $left], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    'generated_at' => time(),
                    'generation_status' => $converting ? self::STATUS_QUEUED : self::STATUS_DONE,
                    'generation_error' => null,
                ]);
                // The reason the PDF of the former file was not made is not about the new file.
                $pdf->reset($contract);
                $template = $version->template;
                ContractFeed::write($contract, ContractFeed::TYPE_FILE,
                    ($old ? 'Файл договора сформирован заново' : 'Файл договора сформирован').' по шаблону «'.($template ? $template->name : '').'», редакция '.(int)$version->number,
                    ['role' => CmsContractFile::ROLE_DRAFT, 'storage_file_ids' => [(int)$stored->id], 'template_version_id' => (int)$version->id]);

                return $file;
            });
            if ($converting) {
                try {
                    // A refusal of the conversion is kept for the card and never cancels the DOCX.
                    $pdf->make($contract, $user);
                } finally {
                    CmsContract::updateAll(['generation_status' => self::STATUS_DONE], ['id' => (int)$contract->id, 'generation_status' => self::STATUS_QUEUED,
                        'template_version_id' => (int)$version->id]);
                    $contract->generation_status = self::STATUS_DONE;
                    $contract->setOldAttribute('generation_status', self::STATUS_DONE);
                }
            }

            return $file;
        } catch (\Throwable $e) {
            // The row of the stored file went with the rollback; its bytes must not stay in the public storage.
            if ($storedPath && is_file($storedPath)) {
                @unlink($storedPath);
            }
            throw $e;
        } finally {
            if (is_file($target)) {
                @unlink($target);
            }
        }
    }

    /** The generation did not happen: the reason is shown in the card; the previous file stays. */
    public function fail(CmsContract $contract, string $message): void
    {
        if (!CmsContractTemplate::ready()) {
            return;
        }
        $this->writeState($contract, ['generation_status' => self::STATUS_ERROR, 'generation_error' => mb_substr($message, 0, 2000), 'generated_at' => time()]);
    }

    /**
     * The state of the generation for the card.
     *
     * @return array status, at (int|null), error (string|null), version (CmsContractTemplateVersion|null), stale (bool: queued too long)
     */
    public function state(CmsContract $contract): array
    {
        $status = self::statusOf($contract);
        $at = $contract->hasAttribute('generated_at') && $contract->generated_at ? (int)$contract->generated_at : null;

        return [
            'status' => $status,
            'at' => $at,
            'error' => $status === self::STATUS_ERROR ? (string)$contract->generation_error : null,
            'version' => $contract->hasAttribute('template_version_id') && $contract->template_version_id
                ? CmsContractTemplateVersion::findOne((int)$contract->template_version_id) : null,
            'stale' => $status === self::STATUS_QUEUED && $at !== null && time() - $at > self::QUEUE_STALE_SECONDS,
        ];
    }

    /**
     * The contract was changed after its file was generated: a common mark
     * would get another value now. Asked only while a regeneration is allowed.
     */
    public function isOutdated(CmsContract $contract): bool
    {
        if (self::statusOf($contract) !== self::STATUS_DONE || $this->isFixed($contract) || !$this->generatedFiles($contract)) {
            return false;
        }
        $data = json_decode((string)$contract->template_data, true);
        $stored = is_array($data) && isset($data['values']) && is_array($data['values']) ? $data['values'] : null;
        if ($stored === null) {
            return false;
        }
        foreach (ContractTags::values($contract, null) as $name => $value) {
            // The main contract of a child is read without a viewer here: only the fact of a difference is told.
            if (array_key_exists($name, $stored) && (string)$stored[$name] !== (string)$value) {
                return true;
            }
        }

        return false;
    }

    /** «Договор № 15 от 10.12.2026.docx»: the kind of the document, its number and date. */
    public function fileName(CmsContract $contract): string
    {
        $type = $contract->contractType;
        $name = $contract->parent_id ? (string)$contract->kindName : (string)($type ? $type->name : 'Договор');
        $number = trim((string)$contract->number);
        $date = ContractTags::date($contract->contract_date);
        $name = trim($name.($number !== '' ? ' № '.$number : '').($date !== '' ? ' от '.$date : ''));
        $name = trim(preg_replace('/[^\p{L}\p{N} _.,()№«»-]+/u', ' ', $name));

        return mb_substr($name !== '' ? $name : 'Договор', 0, 200).'.docx';
    }

    private function guard(CmsContract $contract, ?CmsContractTemplateVersion $version, $user): void
    {
        if ($reason = $this->denyReason($contract, $user)) {
            throw new ContractException($reason);
        }
        if ($reason = $this->versionError($contract, $version)) {
            throw new ContractException($reason);
        }
        if ($reason = $this->blockingError($contract, $version, $user)) {
            throw new ContractException($reason);
        }
    }

    /** Inside a transaction: the row is locked and read again, the rules are asked of what is stored. */
    private function lockedGuard(CmsContract $contract, ?CmsContractTemplateVersion $version, $user): void
    {
        if (!$contract->refreshLocked()) {
            throw new ContractException('Договор не найден.');
        }
        $this->guard($contract, $version, $user);
    }

    /** The service columns of the generation: written past the rules and the journal of the contract. */
    private function writeState(CmsContract $contract, array $attributes): void
    {
        $contract->updateAttributes($attributes);
    }

    private function transaction(callable $work)
    {
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $result = $work();
            $transaction->commit();

            return $result;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }
}
