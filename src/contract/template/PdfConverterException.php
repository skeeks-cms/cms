<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use yii\base\UserException;

/**
 * A conversion to PDF did not happen (step Д2-4): the message is a reason in
 * words for a person (PdfConverter::NOT_STARTED, TIMEOUT, FAILED,
 * EMPTY_RESULT, NOT_CONFIGURED). The contract and its DOCX are not touched.
 */
class PdfConverterException extends UserException
{
}
