<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsLog;

/**
 * The marks of a contract in the feeds — «Отправлен», «Подписан нами»,
 * «Подписан контрагентом», «Заявлен отказ», «Расторгнут», «Возвращён в
 * работу», «Срок изменён», «Продлён»: each is a log type of its own (Skeeks::$logTypes,
 * rendered by log\ContractLogRenderer, shown in the activity feeds).
 *
 * An entry is written to the feed of the client — the company or the person
 * of the contract — with the contract as the sub-record, so it is seen in the
 * client card and in the contract card (CmsContract::getLogs()); a limited
 * client feed shows it only for a contract the employee sees
 * (CmsLogFeedVisibilityInterface of the renderer).
 */
class ContractFeed
{
    const TYPE_SENT = 'contract_sent';
    const TYPE_SIGNED_OUR = 'contract_signed_our';
    const TYPE_SIGNED_PARTY = 'contract_signed_party';
    const TYPE_REFUSAL = 'contract_refusal';
    const TYPE_TERMINATED = 'contract_terminated';
    const TYPE_REOPENED = 'contract_reopened';
    const TYPE_TERM_CHANGED = 'contract_term_changed';
    /** The daily job prolonged the term (ContractService::prolong()). */
    const TYPE_PROLONGED = 'contract_prolonged';
    /** Files attached from the card (ContractService::attach()). */
    const TYPE_FILE = 'contract_file';
    /** Another contract replaced this one (ContractService::applyReplacement()); the other contract is never named in the text. */
    const TYPE_REPLACED = 'contract_replaced';
    /** This contract replaced an earlier one. */
    const TYPE_REPLACES = 'contract_replaces';
    /** «Отменить замену», and a word to a replaced contract whose replacer left. */
    const TYPE_UNREPLACED = 'contract_unreplaced';
    /** The sides were changed: the earlier signed copies and sendings confirm nothing (ContractService::resetProofs()). */
    const TYPE_PROOF_RESET = 'contract_proof_reset';
    /** A sent contract nobody signed was returned to work: its sendings are recalled (ContractService::reopen()). */
    const TYPE_SEND_RECALLED = 'contract_send_recalled';

    /** @return array log type => label */
    public static function labels(): array
    {
        return [
            self::TYPE_SENT => 'Договор отправлен',
            self::TYPE_SIGNED_OUR => 'Договор подписан нами',
            self::TYPE_SIGNED_PARTY => 'Договор подписан контрагентом',
            self::TYPE_REFUSAL => 'Заявлен отказ от договора',
            self::TYPE_TERMINATED => 'Договор расторгнут',
            self::TYPE_REOPENED => 'Договор возвращён в работу',
            self::TYPE_TERM_CHANGED => 'Срок договора изменён',
            self::TYPE_PROLONGED => 'Договор продлён',
            self::TYPE_FILE => 'К договору прикреплён файл',
            self::TYPE_REPLACED => 'Договор заменён',
            self::TYPE_REPLACES => 'Договор заменил прежний',
            self::TYPE_UNREPLACED => 'Замена договора',
            self::TYPE_PROOF_RESET => 'Стороны договора изменены',
            self::TYPE_SEND_RECALLED => 'Отправка договора отозвана',
        ];
    }

    /** @return string[] */
    public static function types(): array
    {
        return array_keys(self::labels());
    }

    /**
     * @param string $type    TYPE_*
     * @param string $comment the text of the entry: what happened, for a person
     * @param array  $data    extra values of the event (dates, the method)
     */
    public static function write(CmsContract $contract, string $type, string $comment, array $data = []): ?CmsLog
    {
        $client = $contract->getClient();
        if (!$client) {
            return null;
        }
        $log = new CmsLog();
        $log->model_code = (string)$client->skeeksModelCode;
        $log->model_id = (int)$client->id;
        $log->model_as_text = (string)$client->asText;
        $log->sub_model_code = (string)$contract->skeeksModelCode;
        $log->sub_model_id = (int)$contract->id;
        $log->sub_model_as_text = (string)$contract->asText;
        $log->log_type = $type;
        $log->comment = $comment;
        $log->data = ['id' => (int)$contract->id] + $data;
        if ($client instanceof CmsCompany) {
            $log->cms_company_id = (int)$client->id;
        } else {
            $log->cms_user_id = (int)$client->id;
        }
        if (!$log->save(false)) {
            throw new \RuntimeException('Не удалось записать событие договора в ленту.');
        }

        return $log;
    }
}
