<?php


namespace Kiniauth\Services\Account;


use Kiniauth\Exception\Security\InvalidUserEmailDomainException;
use Kiniauth\Exception\Security\UserAlreadyAttachedToAccountException;
use Kiniauth\Objects\Account\Account;
use Kiniauth\Objects\Account\AccountSecurityDomain;
use Kiniauth\Objects\Account\AccountSummary;
use Kiniauth\Objects\Communication\Email\AccountTemplatedEmail;
use Kiniauth\Objects\Communication\Email\UserTemplatedEmail;
use Kiniauth\Objects\Security\Role;
use Kiniauth\Objects\Security\User;
use Kiniauth\Objects\Security\UserRole;
use Kiniauth\Services\Application\ActivityLogger;
use Kiniauth\Services\Communication\Email\EmailService;
use Kiniauth\Services\Security\ActiveRecordInterceptor;
use Kiniauth\Services\Security\RoleService;
use Kiniauth\Services\Security\SecurityService;
use Kiniauth\Services\Workflow\PendingActionService;
use Kiniauth\ValueObjects\Account\AccountDiscoveryItem;
use Kiniauth\ValueObjects\Account\AccountInvitation;
use Kiniauth\ValueObjects\Security\ScopeObjectRolesAssignment;
use Kinikit\Core\Binding\ObjectBinder;
use Kinikit\Core\DependencyInjection\Container;
use Kinikit\Core\Exception\ItemNotFoundException;
use Kinikit\Core\Util\StringUtils;
use Kinikit\Core\Validation\FieldValidationError;
use Kinikit\Core\Validation\ValidationException;
use Kinikit\Persistence\ORM\Exception\ObjectNotFoundException;

class AccountService {

    /**
     * @var SecurityService $securityService
     */
    protected $securityService;

    /**
     * @var PendingActionService $pendingActionService
     */
    protected $pendingActionService;


    /**
     * @var EmailService $emailService
     */
    protected $emailService;


    /**
     * @var RoleService
     */
    protected $roleService;


    /**
     * @var UserService
     */
    protected $userService;

    /**
     * @var ActiveRecordInterceptor
     */
    protected $activeRecordInterceptor;

    /**
     * Construct with required deps.
     *
     * @param SecurityService $securityService
     * @param PendingActionService $pendingActionService
     * @param EmailService $emailService
     * @param RoleService $roleService
     * @param UserService $userService
     * @param ActiveRecordInterceptor $activeRecordInterceptor
     */
    public function __construct($securityService, $pendingActionService, $emailService, $roleService, $userService, $activeRecordInterceptor) {
        $this->securityService = $securityService;
        $this->pendingActionService = $pendingActionService;
        $this->emailService = $emailService;
        $this->roleService = $roleService;
        $this->userService = $userService;
        $this->activeRecordInterceptor = $activeRecordInterceptor;
    }


    /**
     * Get a full account object
     *
     * @param $id
     * @return
     */
    public function getAccount($id) {
        return Account::fetch($id);
    }


    /**
     * Get an account summary, default to the logged in account.
     *
     * @param string $id
     * @return AccountSummary
     */
    public function getAccountSummary($id = Account::LOGGED_IN_ACCOUNT) {
        $accountSummary = AccountSummary::fetch($id);
        return $accountSummary;
    }


    /**
     * Search for accounts, optionally limiting by string and paging.
     *
     * @param string $searchString
     * @param int $offset
     * @param int $limit
     * @param int $parentAccountId
     */
    public function searchForAccounts($searchString = "", $offset = 0, $limit = 10, $parentAccountId = null) {

        $whereClauses = [];
        $params = [];
        if ($searchString) {
            $whereClauses[] = "name LIKE ?";
            $params[] = "%$searchString%";
        }
        if ($parentAccountId !== null) {
            $whereClauses[] = "parentAccountId = ?";
            $params[] = $parentAccountId;
        }

        $query = (sizeof($whereClauses) ? "WHERE " : "") . join(" AND ", $whereClauses) . " ORDER BY name";

        if ($limit) {
            $query .= " LIMIT ?";
            $params[] = $limit;
        }

        if ($offset) {
            $query .= " OFFSET ?";
            $params[] = $offset;
        }

        return AccountSummary::filter($query, $params);

    }


    /**
     * Create a new active account.  If admin email address and password are supplied an initial admin user is created
     * and assigned to the account.
     *
     * @param $accountName
     * @param $adminUserName
     * @param $adminUserEmailAddress
     * @param $adminUserPassword
     * @param integer $parentAccountId
     * @param array $securityDomains
     */
    public function createAccount(
        $accountName,
        $adminEmailAddress = null,
        $adminHashedPassword = null,
        $adminName = null,
        $parentAccountId = null,
        $securityDomains = []
    ) {

        // Create an account to match with any name we can find.
        $account = Container::instance()->new(Account::class, false);
        $account->setName($accountName);
        $account->setParentAccountId($parentAccountId);
        $account->setStatus(Account::STATUS_ACTIVE);
        $account->setSecurityDomains(array_map(function ($domainName) {
            return new AccountSecurityDomain($domainName);
        }, $securityDomains));


        // Account closure.
        $accountClosure = function () use ($account) {
            $account->save();
        };

        // Get logged in securable and account
        list($loggedInSecurable, $loggedInAccount) = $this->securityService->getLoggedInSecurableAndAccount();
        if ($parentAccountId && $loggedInAccount->getSubAccountsEnabled() && ($loggedInAccount->getAccountId() == $parentAccountId)) {
            $this->activeRecordInterceptor->executeInsecure($accountClosure);
            $this->securityService->reloadLoggedInObjects();
        } else {
            $accountClosure();
        }


        if ($adminEmailAddress) {
            $this->userService->createUser($adminEmailAddress, $adminHashedPassword, $adminName, [
                new UserRole(Role::SCOPE_ACCOUNT, $account->getAccountId(), 0, $account->getAccountId()),
                new UserRole(Role::SCOPE_PROJECT, "*", 0, $account->getAccountId())
            ]);
        }


        return $account->getAccountId();
    }


    /**
     * @param $newName
     * @param $password
     * @return bool
     */
    public function changeAccountName($newName, $password, $accountId = Account::LOGGED_IN_ACCOUNT) {

        $accountObject = Account::fetch($accountId);

        $superUser = $this->securityService->isSuperUserLoggedIn();

        // if not super user logged in, check permissions
        if (!$superUser) {
            list($user, $account) = $this->securityService->getLoggedInSecurableAndAccount();
            if (!$this->securityService->validateUserPassword($user->getEmailAddress(), $password))
                return false;
        }


        $oldName = $accountObject->getName();

        $accountObject->setName($newName);
        $accountObject->save();

        ActivityLogger::log("Account name changed", null, null, [
            "From" => $oldName,
            "To" => $newName
        ], null, $accountId);

        if (!$superUser)
            $this->securityService->reloadLoggedInObjects();

        return true;

    }


    /**
     * Update a logo for a supplied account (defaulting to logged in account)
     *
     * @param $url
     * @param $accountId
     * @return bool
     */
    public function updateLogo($url, $accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $account->setLogo($url);
        $account->save();

    }


    /**
     * Get security domains as string array
     *
     * @param $accountId
     * @return array
     */
    public function getSecurityDomains($accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        return array_map(function ($domain) {
            return $domain->getDomainName();
        }, $account->getSecurityDomains());
    }

    /**
     * Update the security domains for an account
     *
     * @param $securityDomains
     * @param $accountId
     * @return void
     */
    public function updateSecurityDomains($securityDomains, $accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $account->setSecurityDomains(array_map(function ($domainName) {
            return new AccountSecurityDomain($domainName);
        }, $securityDomains));
        $account->save();
    }


    /**
     * Suspend an account
     *
     * @param $accountId
     */
    public function suspendAccount($accountId, $note) {
        $account = Account::fetch($accountId);
        $account->setStatus(Account::STATUS_SUSPENDED);
        $account->save();

        ActivityLogger::log("Account Suspended", null, null, [
            "note" => $note
        ], null, $accountId);
    }


    /**
     * Reactivate a suspended account
     *
     * @param $accountId
     *
     */
    public function reactivateAccount($accountId, $note) {
        $account = Account::fetch($accountId);
        $account->setStatus(Account::STATUS_ACTIVE);
        $account->save();

        ActivityLogger::log("Account Reactivated", null, null, [
            "note" => $note
        ], null, $accountId);

    }

    /** Add an expiry date to the Account
     *
     */
    public function setAccountExpiryDate( $accountId, $expiryDate) {
        $dateNow = new \DateTime();
        if ($expiryDate !== null) {
            $newExpiryDate = new \DateTime($expiryDate);
        } else {
            $newExpiryDate = null;
        }

        /** @var Account $account */
        $account = Account::fetch($accountId);
        if (($account->getStatus() == Account::STATUS_EXPIRED) && (!$newExpiryDate || ($newExpiryDate > $dateNow))) {
            $account->setStatus(Account::STATUS_ACTIVE);
        }
        else if (($account->getStatus() == Account::STATUS_ACTIVE) && $newExpiryDate && ($newExpiryDate <= $dateNow)){
            $account->setStatus(Account::STATUS_EXPIRED);
        }

        $account->setExpiryDate($newExpiryDate);
        $account->save();
    }


    /**
     * Process all accounts which need to be expired based on the expiry date.
     *
     * @return void
     */
    public function processAccountExpiries(){
        $accounts = Account::filter("WHERE expiryDate <= NOW() AND status = ?", Account::STATUS_ACTIVE);
        foreach ($accounts as $account) {
            $account->setStatus(Account::STATUS_EXPIRED);
            $account->save();
        }
    }


    /**
     * Invite a user to join an account.  In order to do this the user must be a super user for the account.
     * An array of user roles must be supplied as
     *
     * @param integer $accountId
     * @param string $emailAddress
     * @param ScopeObjectRolesAssignment[] $initialAssignedRoles
     *
     * @hasPrivilege ACCOUNT:*($accountId)
     * @objectInterceptorDisabled
     */
    public function inviteUserToAccount($accountId, $emailAddress, $initialAssignedRoles) {

        // Get the account summary
        $account = $this->getAccount($accountId);

        // Get existing user if exists
        $existingUsers = User::filter("WHERE emailAddress = ? AND parentAccountId = ?", $emailAddress, $account->getParentAccountId());

        $newUser = true;

        // Handle new and old cases correctly
        if (sizeof($existingUsers) > 0) {
            $existingUserRoles = $existingUsers[0]->getRoles();
            foreach ($existingUserRoles as $userRole) {
                if ($userRole->getScope() == Role::SCOPE_ACCOUNT && $userRole->getScopeId() == $accountId)
                    throw new UserAlreadyAttachedToAccountException($emailAddress);
            }


            $newUser = false;
        }


        // Check for any account security domains and deal with these if invalid.
        $securityDomains = $account->getSecurityDomains();
        if (sizeof($securityDomains)) {
            $found = false;
            foreach ($securityDomains as $securityDomain) {
                if (str_ends_with($emailAddress, $securityDomain->getDomainName())) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new InvalidUserEmailDomainException($emailAddress);
            }
        }


        // Create a pending action for the invite
        $invitationCode = $this->pendingActionService->createPendingAction("USER_INVITE", $accountId, [
            "emailAddress" => $emailAddress,
            "initialRoles" => $initialAssignedRoles,
            "newUser" => $newUser
        ]);


        // Send an invitation email attached to the account
        $invitationEmail = new AccountTemplatedEmail($accountId, "security/invite-user", [
            "emailAddress" => $emailAddress,
            "invitationCode" => $invitationCode,
            "newUser" => $newUser
        ]);

        $this->emailService->send($invitationEmail, $accountId);

    }


    /**
     * Get active account invitation email addresses
     *
     * @return AccountInvitation[]
     */
    public function getActiveAccountInvitationEmailAddresses($accountId = Account::LOGGED_IN_ACCOUNT) {
        $pendingActions = $this->pendingActionService->getAllPendingActionsForTypeAndObjectId("USER_INVITE", $accountId);
        return array_map(function ($pendingAction) use ($accountId) {
            return new AccountInvitation(
                $accountId,
                $pendingAction->getData()["emailAddress"] ?? null,
                $pendingAction->getExpiryDateTime()->format("Y-m-d H:i:s")
            );
        }, $pendingActions);
    }


    /**
     * Resend an active invitation email
     *
     * @param $emailAddress
     * @param $accountId
     * @return void
     */
    public function resendActiveAccountInvitationEmail($emailAddress, $accountId = Account::LOGGED_IN_ACCOUNT) {

        // Get the active account invitation email addresses
        $pendingActions = $this->pendingActionService->getAllPendingActionsForTypeAndObjectId("USER_INVITE", $accountId);

        foreach ($pendingActions as $pendingAction) {
            if ($pendingAction->getData()["emailAddress"] ?? null == $emailAddress) {

                // Send an invitation email attached to the account
                $invitationEmail = new AccountTemplatedEmail($accountId, "security/invite-user", [
                    "emailAddress" => $emailAddress,
                    "invitationCode" => $pendingAction->getIdentifier(),
                    "newUser" => $pendingAction->getData()["newUser"] ?? false,
                    "resent" => true,
                    "currentTime" => date("d/m/Y H:i:s")
                ]);

                $this->emailService->send($invitationEmail, $accountId);

                $pendingAction->resetExpiryTime();
                $pendingAction->save();

                break;
            }
        }
    }

    /**
     * Revoke an invitation
     *
     * @param $emailAddress
     * @param $accountId
     * @return void
     */
    public function revokeActiveAccountInvitationEmail($emailAddress, $accountId = Account::LOGGED_IN_ACCOUNT) {

        $pendingInvites = $this->pendingActionService->getAllPendingActionsForTypeAndObjectId("USER_INVITE", $accountId) ?? [];

        foreach ($pendingInvites as $invite) {
            if ($invite->getData()["emailAddress"] == $emailAddress) {
                $this->pendingActionService->removePendingAction("USER_INVITE", $invite->getIdentifier());
            }
        }

    }


    /**
     * Get email address associated with an invitation code, or report an issue.
     *
     * @param $invitationCode
     * @objectInterceptorDisabled
     */
    public function getInvitationDetails($invitationCode) {

        try {
            $pendingAction = $this->pendingActionService->getPendingActionByIdentifier("USER_INVITE", $invitationCode);

            $account = $this->getAccountSummary($pendingAction->getObjectId());

            return [
                "emailAddress" => $pendingAction->getData()["emailAddress"],
                "newUser" => $pendingAction->getData()["newUser"],
                "accountName" => $account->getName()
            ];
        } catch (ItemNotFoundException $e) {
            throw new ValidationException(["invitationCode" => new FieldValidationError("invitationCode", "invalid", "Invalid invitation code supplied for user invitation")]);
        }
    }


    /**
     * Accept a user invitation.  If this is a brand new user at least a password must also be supplied and optionally
     * a name for the user.
     *
     * @param string $invitationCode
     * @param string $password
     * @param string $name
     *
     * @objectInterceptorDisabled
     */
    public function acceptUserInvitationForAccount($invitationCode, $password = null, $name = null) {

        try {
            $pendingAction = $this->pendingActionService->getPendingActionByIdentifier("USER_INVITE", $invitationCode);

            // Grab the account summary
            $accountSummary = $this->getAccountSummary($pendingAction->getObjectId());

            $pendingData = $pendingAction->getData();

            if ($pendingData["newUser"]) {
                $user = new User($pendingData["emailAddress"], $password, $name, $accountSummary->getParentAccountId());
                $user->setStatus(User::STATUS_ACTIVE);
                $user->setRandomPersonalEncryptionKey();
                $user->save();
            } else {
                // Get existing user if exists
                $user = User::filter(
                    "WHERE emailAddress = ? AND parentAccountId = ?",
                    $pendingData["emailAddress"],
                    $accountSummary->getParentAccountId()
                )[0];
            }

            $objectBinder = Container::instance()->get(ObjectBinder::class);

            $this->roleService->updateAssignedScopeObjectRoles(
                Role::APPLIES_TO_USER, $user->getId(),
                $objectBinder->bindFromArray(
                    $pendingData["initialRoles"],
                    ScopeObjectRolesAssignment::class . "[]"
                ),
                $pendingAction->getObjectId()
            );

            // Remove the pending action once completed.
            $this->pendingActionService->removePendingAction("USER_INVITE", $invitationCode);

            // If a new user, send email
            if ($pendingData["newUser"]) {

                $this->emailService->send(
                    new UserTemplatedEmail(
                        $user->getId(),
                        "security/invited-user-welcome",
                        [
                            "emailAddress" => $pendingData["emailAddress"]
                        ]
                    ),
                    $accountSummary->getAccountId(),
                    $user->getId()
                );
            }

        } catch (ItemNotFoundException $e) {
            throw new ValidationException(
                [
                    "invitationCode" => new FieldValidationError(
                        "invitationCode",
                        "invalid",
                        "Invalid invitation code supplied for user invitation"
                    )
                ]
            );
        }


    }


    /**
     * Remove a user from an account.  Requires logged in user to be account owner.
     *
     * @param $accountId
     * @param $userId
     *
     * @hasPrivilege ACCOUNT:*($accountId)
     */
    public function removeUserFromAccount($accountId, $userId) {

        $matchingUserRoles = UserRole::filter("WHERE accountId = ? AND userId=?", $accountId, $userId);
        foreach ($matchingUserRoles as $userRole) {
            $userRole->remove();
        }

    }


    /**
     * Get account settings
     */
    public function getAccountSettings($accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        return $account->getSettings();
    }

    /**
     * Update account settings with a new full set
     *
     * @param mixed $settings
     */
    public function updateAccountSettings($settings, $accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $account->setSettings($settings);
        $account->save();
    }


    /**
     * Get account discovery settings for an account
     *
     * @param $accountId
     * @return AccountDiscoveryItem
     */
    public function getAccountDiscoverySettings($accountId = Account::LOGGED_IN_ACCOUNT): AccountDiscoveryItem {
        $account = $this->getAccount($accountId);
        return new AccountDiscoveryItem($account->getName(), $account->isDiscoverable(), $account->getExternalIdentifier());
    }


    /**
     * Generate an external identifier for the account
     *
     * @param $accountId
     * @return string
     */
    public function generateAccountExternalIdentifier($accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $identifier = StringUtils::generateRandomString(16);
        $account->setExternalIdentifier($identifier);
        $account->save();
        return $identifier;
    }


    /**
     * Unset the external identifier for an account
     *
     * @param $accountId
     */
    public function unsetAccountExternalIdentifier($accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $account->setExternalIdentifier(null);
        $account->save();
    }


    /**
     * @param bool $discoverable
     * @param integer $accountId
     *
     * @return void
     */
    public function setAccountDiscoverable($discoverable, $accountId = Account::LOGGED_IN_ACCOUNT) {
        $account = Account::fetch($accountId);
        $account->setDiscoverable($discoverable);
        $account->save();

        // If discoverable and no external identifier, generate one.
        if ($discoverable && !$account->getExternalIdentifier())
            $this->generateAccountExternalIdentifier($accountId);
    }


    /**
     * Search for discoverable accounts - optionally filtered by a search term
     *
     * @param string $searchTerm
     * @param int $offset
     * @param int $limit
     *
     * @return AccountDiscoveryItem[]
     * @objectInterceptorDisabled
     */
    public function searchForDiscoverableAccounts($searchTerm, $offset = 0, $limit = 25, $omitAccount = Account::LOGGED_IN_ACCOUNT) {
        $matches = Account::filter("WHERE discoverable = ? AND name LIKE ? AND account_id <> ? ORDER BY name LIMIT ? OFFSET ?",
            1, "%" . $searchTerm . "%", $omitAccount ?: PHP_INT_MAX, $limit, $offset);

        return array_map(function ($match) {
            return new AccountDiscoveryItem($match->getName(), true, $match->getExternalIdentifier());
        }, $matches);
    }


    /**
     * Lookup a discovery item for an external identifier.
     *
     * @param string $externalIdentifier
     *
     * @return AccountDiscoveryItem
     * @objectInterceptorDisabled
     */
    public function lookupDiscoverableAccountByExternalIdentifier($externalIdentifier) {
        $matches = Account::filter("WHERE external_identifier = ?", $externalIdentifier);
        if (sizeof($matches)) {
            return new AccountDiscoveryItem($matches[0]->getName(), $matches[0]->isDiscoverable(), $externalIdentifier);
        } else {
            throw new ItemNotFoundException("No such account matches the external identifier: " . $externalIdentifier);
        }
    }


    /**
     * Get an account summary by external identifier.
     *
     * @param $externalIdentifier
     * @return AccountSummary
     */
    public function getAccountByExternalIdentifier($externalIdentifier) {
        $matches = Account::filter("WHERE external_identifier = ?", $externalIdentifier);
        if (sizeof($matches)) {
            return $matches[0];
        } else {
            throw new ObjectNotFoundException(Account::class, $externalIdentifier);
        }
    }


    /**
     * Calculate the total number of active users and users that have been invited to this account
     *
     * @param $accountId
     * @return int
     */
    public function getTotalUsersOnAccount($accountId = Account::LOGGED_IN_ACCOUNT){
        // Get existing users for this account
        $existingUsers = UserRole::filter("WHERE accountId = ?", $accountId);

        // Get pending user invites
        $pendingInvites = $this->getActiveAccountInvitationEmailAddresses($accountId);

        return (sizeof($existingUsers) + sizeof($pendingInvites));
    }


}
