<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageDecryptionException extends Exception {

    public function __construct() {
        parent::__construct("Unable to decrypt message.");
    }

}
