<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class UserHasNotReactedToMessageException extends Exception {

    public function __construct(int $messageId, int $threadId, int $userId) {


        parent::__construct(
            "User (ID: $userId) has not reacted to message (ID: $messageId) in thread (ID: $threadId)."
        );
    }

}
