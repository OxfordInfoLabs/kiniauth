<?php

namespace Kiniauth\Objects\Communication\Messaging;

use Exception;
use Kiniauth\Exception\Communication\Messaging\MessageNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderMismatchException;
use Kiniauth\Exception\Communication\Messaging\UserNotMessageRecipientException;
use Kiniauth\Objects\Account\Account;
use Kiniauth\Objects\Security\User;
use Kiniauth\Services\Security\SecurityService;
use Kinikit\Core\Exception\AccessDeniedException;
use Kinikit\Persistence\ORM\Interceptor\DefaultORMInterceptor;

class MessageReactionInterceptor extends DefaultORMInterceptor {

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
     * Get the ID of the logged-in user
     *
     * @return int|null
     */
    private function getLoggedInUserId(): ?int {

        $loggedInDetails = $this->securityService->getLoggedInSecurableAndAccount();
        $loggedInUser = $loggedInDetails[0] ?? null;

        return $loggedInUser instanceof User ? $loggedInUser->getId() : null;
    }

    /**
     * Ensure the logged-in user is the sender of a message reaction
     *
     * @param MessageReaction $message
     *
     * @return void
     * @throws MessageSenderMismatchException
     */
    private function assertReactionOwner(MessageReaction $message): void {

        $userId = $this->getLoggedInUserId();

        if ($userId === null || $userId !== $message->getSenderUserId()) {
            throw new MessageSenderMismatchException(
                userId: $userId,
                messageId: $message->getMessageId()
            );
        }
    }

    /**
     * Ensure that a message exists and that the logged-in user is a recipient.
     *
     * @param MessageReaction $reaction
     *
     * @return void
     * @throws MessageNotFoundException|UserNotMessageRecipientException
     */
    private function assertValidMessageRecipient(MessageReaction $reaction): void {

        $userId = $this->getLoggedInUserId();

        // Fetch all recipient messages associated with this message ID
        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ?",
            [$reaction->getMessageThreadId(), $reaction->getMessageId()]
        );

        // Ensure the message exists
        if (empty($messages)) {
            throw new MessageNotFoundException(
                messageId: $reaction->getMessageId(),
                threadId: $reaction->getMessageThreadId()
            );
        }

        // Check whether the logged-in user is a recipient
        $isRecipient = false;

        foreach ($messages as $message) {
            if ($message->getReceiverUserId() === $userId) {
                $isRecipient = true;
                break;
            }
        }

        if (!$isRecipient) {
            throw new UserNotMessageRecipientException(
                messageId: $reaction->getMessageId(),
                threadId: $reaction->getMessageThreadId(),
                userId: $userId
            );
        }
    }

    /**
     * Validate a message reaction before saving
     *
     * @param MessageReaction $object
     *
     * @return bool
     * @throws Exception
     */
    public function preSave($object): bool {

        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        }

        $userId = $this->getLoggedInUserId();

        if ($userId === null) {
            throw new AccessDeniedException("Request from non-logged in user");
        }

        // Users cannot create reactions on behalf of another user
        $this->assertReactionOwner($object);

        // Validate message existence and recipient for new reactions
        if (!$object->getId()) {
            $this->assertValidMessageRecipient($object);
        }

        return true;
    }

    /**
     * Validate a message reaction before deletion
     *
     * @param MessageReaction $object
     *
     * @return bool
     * @throws MessageSenderMismatchException
     */
    public function preDelete($object): bool {

        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        }

        // Only the owner of the reaction can delete it
        $this->assertReactionOwner($object);

        return true;
    }

}