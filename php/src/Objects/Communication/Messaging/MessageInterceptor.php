<?php

namespace Kiniauth\Objects\Communication\Messaging;

use Kiniauth\Objects\Account\Account;
use Kiniauth\Services\Security\SecurityService;
use Kinikit\Persistence\ORM\Interceptor\DefaultORMInterceptor;

class MessageInterceptor extends DefaultORMInterceptor {

    /**
     * @var SecurityService
     */
    private $securityService;

    private bool $disabled = false;

    /**
     * @param SecurityService $securityService
     */
    public function __construct(SecurityService $securityService) {
        $this->securityService = $securityService;
    }

    /**
     * @param Message $object
     * @return bool
     */
    public function preSave($object): bool {

        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        } else {
            /** @var Account $loggedInAccount */
            $loggedInAccount = $this->securityService->getLoggedInSecurableAndAccount()[1];

            return true;
        }
    }

    /**
     * @param Message $object
     * @return bool
     */
    public function preDelete($object): bool {
        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        } else {
            /** @var Account $loggedInAccount */
            $loggedInAccount = $this->securityService->getLoggedInSecurableAndAccount()[1];

            return true;
        }
    }

}