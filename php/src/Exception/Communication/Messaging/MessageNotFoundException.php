<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageNotFoundException extends Exception {

    public function __construct(int $messageId, int $threadId, ?int $userId = null) {
        $message = "Message (ID: $messageId) not found in thread (ID: $threadId)";

        if ($userId) {
            $message .= " for user (ID: $userId).";
        } else {
            $message .= ".";
        }

        parent::__construct($message);
    }

}
