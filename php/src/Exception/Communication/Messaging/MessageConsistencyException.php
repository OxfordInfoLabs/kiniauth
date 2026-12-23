<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageConsistencyException extends Exception {

    public function __construct(int $userId) {
        parent::__construct("User (ID: $userId) Attempting to redefine message ownership or identity");
    }

}
