<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MissingPersonalEncryptionKeyException extends Exception {

    public function __construct(int $userId) {
        parent::__construct("User (ID: $userId) does not have a personal encryption key.");
    }

}
