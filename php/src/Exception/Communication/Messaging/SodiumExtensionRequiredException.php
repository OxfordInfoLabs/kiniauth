<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class SodiumExtensionRequiredException extends Exception {

    public function __construct() {
        parent::__construct("Sodium is required for message encryption.");
    }

}
