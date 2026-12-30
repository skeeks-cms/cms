<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use yii\helpers\ArrayHelper;

/**
 * One sending of a contract to the other side (a mark made by a person in
 * Д1): every sending, a repeated one too, is a row; the last one is the
 * summary `sent_at` / `send_method` of the contract. Written only by
 * contract\ContractService::markSent().
 *
 * @property int                 $id
 * @property int|null            $created_by
 * @property int|null            $created_at
 * @property int                 $cms_contract_id
 * @property int                 $sent_at
 * @property string              $method
 * @property string|null         $edo_operator a code of skeeks\cms\edo\EdoOperators, or the name of another operator
 * @property string              $edoOperatorName
 * @property string|null         $edoOperatorCode
 * @property string|null         $edo_external_id
 * @property string|null         $recipient
 * @property int|null            $storage_file_id
 * @property string|null         $comment
 * @property int|null            $recalled_at  the sending was recalled: the contract was returned to work unsigned
 * @property bool                $isRecalled
 * @property int|null            $stale_at
 *
 * @property CmsContract         $contract
 * @property CmsStorageFile|null $storageFile
 * @property string              $methodName
 */
class CmsContractSend extends ActiveRecord
{
    const METHOD_EMAIL = 'email';
    const METHOD_EDO = 'edo';
    const METHOD_PAPER = 'paper';

    public static function tableName()
    {
        return '{{%cms_contract_send}}';
    }

    /** @return array method => label */
    public static function methods(): array
    {
        return [
            self::METHOD_EMAIL => 'Электронной почтой',
            self::METHOD_EDO => 'Через ЭДО',
            self::METHOD_PAPER => 'На бумаге',
        ];
    }

    /**
     * A where condition: the sendings of the contract as it is — not the
     * ones made before its sides were changed (`stale_at`) and not the
     * recalled ones (`recalled_at`: the contract was returned to work before
     * anybody signed it). Such a row stays in the history and is neither the
     * summary of the contract nor a confirmation of a signature.
     *
     * @param string|null $table the table or alias of the sendings
     */
    public static function actualCondition(?string $table = null): array
    {
        $prefix = $table ? $table.'.' : '';

        return (CmsContract::hasColumn('stale_at', static::tableName()) ? [$prefix.'stale_at' => null] : [])
            + (static::hasRecallColumn() ? [$prefix.'recalled_at' => null] : []);
    }

    /** `recalled_at` is there (m261213_160000, step Д2-2а): without it a sent draft is not returned to work. */
    public static function hasRecallColumn(): bool
    {
        return CmsContract::hasColumn('recalled_at', static::tableName());
    }

    /** The sending was recalled: the contract was returned to work before any signature. */
    public function getIsRecalled(): bool
    {
        return $this->hasAttribute('recalled_at') && (bool)$this->recalled_at;
    }

    /**
     * A where condition: a sending through ЭДО names its operator — that is
     * what confirms a signature (CmsContract::hasSignProof()); the number or
     * a link is optional. The caller adds the method.
     *
     * @param string|null $table the table or alias of the sendings
     */
    public static function edoDocumentCondition(?string $table = null): array
    {
        $column = ($table ? $table.'.' : '').'edo_operator';

        return ['and', ['not', [$column => null]], ['<>', $column, '']];
    }

    /** The number of the ЭДО document is a link to it (http/https): a card shows it as a link. */
    public function getEdoDocumentUrl(): ?string
    {
        $value = trim((string)$this->edo_external_id);

        return preg_match('~^https?://\S+$~i', $value) ? $value : null;
    }

    /** «Контур.Диадок № 123», «Контур.Диадок, https://…», «Контур.Диадок» — the ЭДО document as a plain text. */
    public function getEdoDocumentText(): string
    {
        $value = trim((string)$this->edo_external_id);
        if ($value === '') {
            return $this->edoOperatorName;
        }

        return trim($this->edoOperatorName.($this->getEdoDocumentUrl() ? ', ' : ' № ').$value, ' ,');
    }

    /** The sending was made before the sides of the contract were changed. */
    public function getIsStale(): bool
    {
        return $this->hasAttribute('stale_at') && (bool)$this->stale_at;
    }

    /** Short labels for lists and tiles. */
    public static function methodShortNames(): array
    {
        return [
            self::METHOD_EMAIL => 'почта',
            self::METHOD_EDO => 'ЭДО',
            self::METHOD_PAPER => 'бумага',
        ];
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['edo_operator', 'edo_external_id', 'recipient', 'comment'], 'trim'],
            [['edo_operator', 'edo_external_id', 'recipient', 'comment', 'storage_file_id'], 'default', 'value' => null],
            [['cms_contract_id', 'sent_at', 'method'], 'required'],
            [['cms_contract_id', 'sent_at', 'storage_file_id'], 'integer'],
            [['method'], 'in', 'range' => array_keys(self::methods())],
            [['edo_operator', 'recipient'], 'string', 'max' => 255],
            [['edo_external_id'], 'string', 'max' => CmsContract::edoDocumentMax()],
            [['comment'], 'string', 'max' => 5000],
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'sent_at' => 'Дата отправки',
            'method' => 'Способ',
            'edo_operator' => 'Оператор ЭДО',
            'edo_external_id' => CmsContract::EDO_DOCUMENT_LABEL,
            'recipient' => 'Кому',
            'storage_file_id' => 'Файл',
            'comment' => 'Комментарий',
        ]);
    }

    /** The name of the ЭДО operator for a person: of the list (skeeks\cms\edo\EdoOperators), or the stored name of another one. */
    public function getEdoOperatorName(): string
    {
        return \skeeks\cms\edo\EdoOperators::name($this->edo_operator);
    }

    /** The code of the ЭДО operator: of the list, EdoOperators::OTHER for another one, null without an operator. */
    public function getEdoOperatorCode(): ?string
    {
        return \skeeks\cms\edo\EdoOperators::code($this->edo_operator);
    }

    public function getMethodName(): string
    {
        return (string)(self::methods()[$this->method] ?? $this->method);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContract()
    {
        return $this->hasOne(CmsContract::class, ['id' => 'cms_contract_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getStorageFile()
    {
        return $this->hasOne(CmsStorageFile::class, ['id' => 'storage_file_id']);
    }
}
