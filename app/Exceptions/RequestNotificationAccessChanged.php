<?php

namespace App\Exceptions;

/** Stop an in-flight delivery without checkpointing an unsent step. */
class RequestNotificationAccessChanged extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Notification recipient access changed.');
    }
}
