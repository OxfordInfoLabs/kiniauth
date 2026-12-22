<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageThreadNotFoundException extends Exception {

    public function __construct(int $threadId) {
        parent::__construct("Message thread (ID: $threadId) cannot be found.");
    }

}
