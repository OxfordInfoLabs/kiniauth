<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class NoValidMessageRecipientsException extends Exception {

    public function __construct() {
        parent::__construct("No valid users present for saving message.");
    }

}
