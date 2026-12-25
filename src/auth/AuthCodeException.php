<?php

namespace skeeks\cms\auth;

use yii\base\Exception;

/**
 * A login code is not sent: the reason code is for the journal, the message is for the visitor.
 */
class AuthCodeException extends Exception
{
    /** @var string AuthCodeGuard::REASON_* */
    public $reason;

    public function __construct(string $reason, string $message)
    {
        $this->reason = $reason;
        parent::__construct($message);
    }

    public function getName()
    {
        return 'Login code refused';
    }
}
