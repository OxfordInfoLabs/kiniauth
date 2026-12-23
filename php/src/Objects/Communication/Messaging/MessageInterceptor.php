<?php

namespace Kiniauth\Objects\Communication\Messaging;

use Exception;
use Kiniauth\Exception\Communication\Messaging\MessageConsistencyException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderMismatchException;
use Kiniauth\Exception\Communication\Messaging\UserNotMessageRecipientException;
use Kiniauth\Objects\Security\User;
use Kiniauth\Services\Security\SecurityService;
use Kinikit\Core\Exception\AccessDeniedException;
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
     * Ensure the logged-in user is the sender of a message
     *
     * @param Message $message
     * @param int|null $userId
     *
     * @return void
     * @throws MessageSenderMismatchException
     */
    private function assertSender(Message $message, ?int $userId = null): void {

        $userId ??= $this->getLoggedInUserId();

        if ($userId === null || $userId !== $message->getSenderUserId()) {
            throw new MessageSenderMismatchException(
                userId: $userId,
                messageId: $message->getMessageId()
            );
        }
    }

    /**
     * Ensure the logged-in user is the receiver of a message
     *
     * @param Message $message
     * @param int|null $userId
     *
     * @return void
     * @throws UserNotMessageRecipientException
     */
    private function assertReceiver(Message $message, ?int $userId = null): void {

        $userId ??= $this->getLoggedInUserId();

        if ($userId === null || $userId !== $message->getReceiverUserId()) {
            throw new UserNotMessageRecipientException(
                messageId: $message->getMessageId(),
                threadId: $message->getMessageThreadId(),
                userId: $userId
            );
        }
    }

    /**
     * @param Message $object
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

        // New messages can only be created by their sender
        if (!$object->getId()) {
            $this->assertSender(message: $object, userId: $userId);
            return true;
        }

        // Fetch the original message to compare details
        /** @var Message $persistedMessage */
        $persistedMessage = Message::fetch($object->getId());

        // Prevent any redefinition of message ownership or identity
        if (
            $persistedMessage->getSenderUserId() !== $object->getSenderUserId() ||
            $persistedMessage->getReceiverUserId() !== $object->getReceiverUserId() ||
            $persistedMessage->getMessageThreadId() !== $object->getMessageThreadId() ||
            $persistedMessage->getMessageId() !== $object->getMessageId()
        ) {
            throw new MessageConsistencyException(userId: $userId);
        }

        // Check changes to message content
        if ($persistedMessage->getEncryptedMessage() !== $object->getEncryptedMessage()) {

            // Editing content is sender only
            if ($object->getEncryptedMessage() !== null) {
                $this->assertSender(message: $persistedMessage, userId: $userId);
            }

            // Clearing the content is allowed for the sender or receiver
            elseif (
                $userId !== $persistedMessage->getSenderUserId() &&
                $userId !== $persistedMessage->getReceiverUserId()
            ) {
                $this->assertReceiver(message: $persistedMessage, userId:$userId);
            }

        }

        // Changing the message date is only allowed for the sender
        if ($persistedMessage->getMessageDate() !== $object->getMessageDate()) {
            $this->assertSender(message: $persistedMessage, userId: $userId);
        }

        // Only the receiver can change the read status
        if ($persistedMessage->getMessageRead() !== $object->getMessageRead()) {
            $this->assertReceiver(message: $persistedMessage, userId:$userId);
        }

        return true;
    }

    /**
     * @param Message $object
     * @return bool
     * @throws MessageSenderMismatchException
     */
    public function preDelete($object): bool {

        if ($this->securityService->isSuperUserLoggedIn() || $this->disabled) {
            return true;
        }

        // Only allow the sender to delete their message
        $persistedMessage = Message::fetch($object->getId());
        $this->assertSender(message: $persistedMessage);

        return true;
    }

}