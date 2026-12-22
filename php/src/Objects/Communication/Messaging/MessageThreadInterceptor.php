<?php

namespace Kiniauth\Objects\Communication\Messaging;

use Kiniauth\Objects\Account\Account;
use Kiniauth\Services\Security\SecurityService;
use Kinikit\Core\Exception\AccessDeniedException;
use Kinikit\Persistence\ORM\Interceptor\DefaultORMInterceptor;

class MessageThreadInterceptor extends DefaultORMInterceptor {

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
     * @param MessageThread $object
     *
     * @return bool
     * @throws AccessDeniedException
     */
    public function preSave($object): bool {

        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        } else {
            throw new AccessDeniedException("Only super users can create message threads");
        }

    }

    /**
     * @param MessageThread $object
     *
     * @return bool
     * @throws AccessDeniedException
     */
    public function preDelete($object): bool {
        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        } else {
            throw new AccessDeniedException("Only super users can delete message threads");
        }
    }

}