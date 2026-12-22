<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageSenderMismatchException extends Exception {

    public function __construct(int $userId, int $messageId) {
        parent::__construct(
            "Access denied: User (ID: $userId) is not the sender of the message (ID: $messageId)."
        );
    }

}
