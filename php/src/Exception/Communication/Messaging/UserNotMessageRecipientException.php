<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class UserNotMessageRecipientException extends Exception {

    public function __construct(int $messageId, int $threadId, int $userId) {


        parent::__construct(
            "User (ID: $userId) is not a recipient of message (ID: $messageId) in thread (ID: $threadId)."
        );
    }

}
