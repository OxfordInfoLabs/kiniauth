<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class InvalidMessagePaginationException extends Exception {

    public function __construct(string $message) {
        parent::__construct($message);
    }

}
