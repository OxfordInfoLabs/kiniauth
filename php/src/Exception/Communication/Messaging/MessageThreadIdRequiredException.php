<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageThreadIdRequiredException extends Exception {

    public function __construct() {
        parent::__construct("Message thread id is required to save a message.");
    }

}
