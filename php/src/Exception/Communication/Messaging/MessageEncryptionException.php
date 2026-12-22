<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageEncryptionException extends Exception {

    public function __construct() {
        parent::__construct("Unable to encrypt message.");
    }

}
