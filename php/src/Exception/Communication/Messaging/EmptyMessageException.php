<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class EmptyMessageException extends Exception {

    public function __construct() {
        parent::__construct("New message cannot be empty.");
    }

}
