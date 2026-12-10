<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use yii\base\UserException;

/**
 * An action on a contract is refused by its rules (a terminated contract is
 * not signed, a refusal needs its date…): the message is for the person.
 */
class ContractException extends UserException
{
}
