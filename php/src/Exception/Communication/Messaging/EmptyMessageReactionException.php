<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class EmptyMessageReactionException extends Exception {

    public function __construct() {
        parent::__construct("New message reaction cannot be empty.");
    }

}
