<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class InvalidMessageThreadException extends Exception {

    public function __construct() {
        parent::__construct("Message thread is malformed.");
    }

}
