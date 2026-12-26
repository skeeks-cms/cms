<?php

namespace skeeks\cms\revision;

use yii\base\UserException;

/** A refusal to change a text: nothing was changed. $reason is for a program, the message is for a person. */
class RevisionException extends UserException
{
    /** @var string */
    public $reason;

    public function __construct(string $reason, string $message, \Throwable $previous = null)
    {
        $this->reason = $reason;
        parent::__construct($message, 0, $previous);
    }

    public function getName()
    {
        return 'Text revision refusal';
    }
}
