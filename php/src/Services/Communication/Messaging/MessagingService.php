<?php


namespace Kiniauth\Services\Communication\Messaging;


use Exception;
use Kiniauth\Exception\Communication\Messaging\EmptyMessageException;
use Kiniauth\Exception\Communication\Messaging\EmptyMessageReactionException;
use Kiniauth\Exception\Communication\Messaging\InvalidEncryptedMessageException;
use Kiniauth\Exception\Communication\Messaging\InvalidMessagePaginationException;
use Kiniauth\Exception\Communication\Messaging\InvalidMessageThreadException;
use Kiniauth\Exception\Communication\Messaging\MessageDecryptionException;
use Kiniauth\Exception\Communication\Messaging\MessageEncryptionException;
use Kiniauth\Exception\Communication\Messaging\MessageNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderMismatchException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderNotInRecipientScopeException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadConsistencyException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadIdRequiredException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MessagingUserNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MissingPersonalEncryptionKeyException;
use Kiniauth\Exception\Communication\Messaging\NoValidMessageRecipientsException;
use Kiniauth\Exception\Communication\Messaging\SodiumExtensionRequiredException;
use Kiniauth\Exception\Communication\Messaging\UserHasNotReactedToMessageException;
use Kiniauth\Exception\Communication\Messaging\UserNotMessageRecipientException;
use Kiniauth\Objects\Account\AccountGroupMember;
use Kiniauth\Objects\Communication\Messaging\Message;
use Kiniauth\Objects\Communication\Messaging\MessageReaction;
use Kiniauth\Objects\Communication\Messaging\MessageReactionSummary;
use Kiniauth\Objects\Communication\Messaging\MessageSummary;
use Kiniauth\Objects\Communication\Messaging\MessageThread;
use Kiniauth\Objects\Communication\Messaging\MessageThreadSummary;
use Kiniauth\Objects\Security\Role;
use Kiniauth\Objects\Security\User;
use Kiniauth\Services\Security\ActiveRecordInterceptor;
use Kiniauth\Services\Security\SecurityService;
use Kinikit\Core\Configuration\Configuration;
use Kinikit\Core\DependencyInjection\Container;
use Kinikit\Core\Exception\AccessDeniedException;
use Kinikit\Persistence\ORM\Exception\ObjectNotFoundException;
use Throwable;


/**
 * Service for sending, querying, modifying and deleting of messages/reactions/threads.
 *
 */
class MessagingService {

    private SecurityService $securityService;

    /**
     */
    public function __construct(SecurityService $securityService) {
        $this->securityService = $securityService;
    }

    /**
     * Get the details of the logged-in user
     *
     * @return array
     * @throws MessagingUserNotFoundException
     */
    private function getLoggedInUserDetails(): array {

        $loggedInDetails = $this->securityService->getLoggedInSecurableAndAccount();
        $loggedInUser = $loggedInDetails[0] ?? null;

        if (!$loggedInUser) {
            throw new MessagingUserNotFoundException($loggedInUser);
        }

        return [
            "userId" => $loggedInUser instanceof User ? $loggedInUser->getId() : null,
            "isSuperUser" => $this->securityService->isSuperUserLoggedIn()
        ];
    }

    //
    // Messages
    //

    /**
     * Save a new message
     *
     * @param MessageSummary $messageSummary
     *
     * @return void
     * @throws Exception|Throwable
     *
     */
    public function saveMessage(MessageSummary $messageSummary): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $messageSummary->getSenderUserId()
        ) {
            throw new AccessDeniedException(
                "User (ID: {$loggedInDetails["userId"]}) is not authorized to send messages on for user " .
                "(ID: {$messageSummary->getSenderUserId()})."
            );
        }

        // make sure the message isn't empty
        if (
            $messageSummary->getEncryptedMessage() === null ||
            trim($messageSummary->getEncryptedMessage()) === ''
        ) {
            throw new EmptyMessageException();
        }

        // verify the thread ID is valid
        $threadId = $messageSummary->getMessageThreadId();

        if (!$threadId) {
            throw new MessageThreadIdRequiredException();
        }

        $messageThread = $this->getMessageThreadSummaryById($threadId);

        $senderUserId = $messageSummary->getSenderUserId();
        $receiverUserId = $messageSummary->getReceiverUserId();
        $receiverAccountId = $messageSummary->getReceiverAccountId();
        $receiverGroupId = $messageSummary->getReceiverGroupId();

        // verify that the details in the message and the message thread are consistent
        $this->verifyThreadAndMessageConsistency(
            senderUserId: $senderUserId,
            receiverUserId: $receiverUserId,
            receiverAccountId: $receiverAccountId,
            receiverGroupId: $receiverGroupId,
            messageThread: $messageThread,
        );

        // get all the users associated with the message
        $users = $this->getAllValidUsers(
            senderUserId: $senderUserId,
            receiverUserId: $receiverUserId,
            receiverAccountId: $receiverAccountId,
            receiverGroupId: $receiverGroupId
        );

        if (empty($users)) {
            throw new NoValidMessageRecipientsException();
        }

        // we generate a random positive message ID that is not already used in this thread
        $messageId = $this->generateUniqueMessageId($threadId);

        // ensure all messages we create have the same date
        $messageDate = date("Y-m-d H:i:s");

        // save recipient messages to ensure everything is good before saving
        $recipientMessages = [];

        foreach ($users as $user) {

            $personalEncryptionKey = $user->getPersonalEncryptionKey();

            if (!$personalEncryptionKey) {
                throw new MissingPersonalEncryptionKeyException(userId: $user->getId());
            }

            $encryptedMessage = $this->encryptMessage(
                message: $messageSummary->getEncryptedMessage(),
                personalEncryptionKey: $personalEncryptionKey
            );

            $recipientMessage = new Message(
                new MessageSummary(
                    messageThreadId: $messageSummary->getMessageThreadId(),
                    encryptedMessage: $encryptedMessage,
                    messageType: $messageSummary->getMessageType(),
                    senderUserId: $messageSummary->getSenderUserId(),
                    senderUserName: $messageSummary->getSenderUserName(),
                    senderAccountId: $messageSummary->getSenderAccountId(),
                    receiverUserId: $user->getId(),
                    receiverAccountId: $messageSummary->getReceiverAccountId(),
                    receiverGroupId: $messageSummary->getReceiverGroupId(),
                    messageDate: $messageDate,
                    messageId: $messageId
                )
            );

            // mark the message as read for the sender user
            if ($user->getId() === $messageSummary->getSenderUserId()) {
                $recipientMessage->setMessageRead(true);
            }

            $recipientMessages[] = $recipientMessage;
        }

        // save all recipient messages
        foreach ($recipientMessages as $recipientMessage) {
            $recipientMessage->save();
        }
    }

    /**
     * Generate a random positive message ID that is not already used in a thread.
     *
     * @param int $threadId
     *
     * @return int
     * @throws Exception
     */
    private function generateUniqueMessageId(int $threadId): int {

        do {
            $messageId = random_int(1, 2147483647);

            $existingMessages = Message::filter(
                "WHERE messageThreadId = ? AND messageId = ?",
                [$threadId, $messageId]
            );

        } while (!empty($existingMessages));

        return $messageId;
    }

    /**
     * Retrieves a list of unique and active user based on the hierarchy of recipient parameters
     * Higher-level parameters take precedence over lower-level ones when resolving user IDs.
     *
     * @param ?int $senderUserId
     * @param ?int $receiverUserId
     * @param ?int $receiverAccountId
     * @param ?int $receiverGroupId
     *
     * @return array
     * @throws Exception|Throwable
     *
     * @objectInterceptorDisabled
     *
     */
    private function getAllValidUsers(
        ?int $senderUserId,
        ?int $receiverUserId,
        ?int $receiverAccountId,
        ?int $receiverGroupId
    ): array {

        $userIds = [];

        // If a higher-level recipient is present, lower-level recipient IDs are ignored
        if ($receiverGroupId) {

            // Get all accounts belonging to the receiver group
            $accountIds = Container::instance()->get(ActiveRecordInterceptor::class)
                ->executeInsecure(fn() => AccountGroupMember::values(
                "member_account_id",
                "WHERE account_group_id = ?",
                [$receiverGroupId]
            ));

            // Get all users belonging to those accounts.
            if ($accountIds) {

                $accountIds = array_values(array_unique($accountIds));

                // Get all account-scoped users for all member accounts
                $accountPlaceholders = implode(
                    ',',
                    array_fill(0, count($accountIds), '?')
                );

                $accountUsers = Container::instance()->get(ActiveRecordInterceptor::class)
                    ->executeInsecure(fn() => User::filter(
                    "WHERE roles.scope = ? AND roles.account_id IN ($accountPlaceholders)",
                    [Role::SCOPE_ACCOUNT, ...$accountIds]
                ));

                $userIds = array_values(array_unique(array_map(
                    fn($user) => $user->getId(),
                    $accountUsers
                )));

                // check to see if the sender is in the groups valid users list
                if (!in_array($senderUserId, $userIds)) {
                    throw new MessageSenderNotInRecipientScopeException(
                        senderUserId: $senderUserId,
                        receiverGroupId: $receiverGroupId
                    );
                }
            }
            else {
                throw new MessageSenderNotInRecipientScopeException(
                    senderUserId: $senderUserId,
                    receiverGroupId: $receiverGroupId
                );
            }
        }
        elseif ($receiverAccountId) {

            // resolve the account directly
            $accountUsers = Container::instance()->get(ActiveRecordInterceptor::class)
                ->executeInsecure(fn() => User::filter(
                "WHERE roles.scope = ? AND roles.account_id = ?",
                [Role::SCOPE_ACCOUNT, $receiverAccountId]
            ));

            $userIds = array_values(array_unique(array_map(
                fn($user) => $user->getId(),
                $accountUsers
            )));

            // check to see if the sender is in the accounts valid users list
            if (!in_array($senderUserId, $userIds)) {
                throw new MessageSenderNotInRecipientScopeException(
                    senderUserId: $senderUserId,
                    receiverAccountId: $receiverAccountId
                );
            }
        }
        elseif ($receiverUserId) {

            // resolve the individual user directly
            $userIds = [$receiverUserId];
        }

        // add the sender user ID so sender can see their own messages
        $userIds[] = $senderUserId;


        // Remove duplicate user IDs before doing the final user lookup
        $userIds = array_values(array_unique($userIds));

        // Only retain active users
        if (!empty($userIds)) {

            $userPlaceholders = implode(
                ',',
                array_fill(0, count($userIds), '?')
            );

            return Container::instance()->get(ActiveRecordInterceptor::class)
                ->executeInsecure(fn() => User::filter(
                    "WHERE status = 'ACTIVE' AND id IN ($userPlaceholders)",
                    [...$userIds]
                ));
        }

        return [];
    }

    /**
     * @throws Exception
     */
    private function verifyThreadAndMessageConsistency(
        ?int $senderUserId,
        ?int $receiverUserId,
        ?int $receiverAccountId,
        ?int $receiverGroupId,
        MessageThreadSummary $messageThread
    ): void {

        if (!$receiverUserId && !$receiverAccountId && !$receiverGroupId) {
            throw new MessageThreadConsistencyException(
                message: "At least one recipient parameter must be provided."
            );
        }

        // handling group id based consistency
        if ($messageThread->getMessageThreadGroupId() !== null) {
            if ($messageThread->getMessageThreadGroupId() !== $receiverGroupId) {
                throw new MessageThreadConsistencyException(
                    message: 'Receiver group id does not match thread group id.'
                );
            }

            if (isset($receiverAccountId) || isset($receiverUserId)) {
                throw new MessageThreadConsistencyException(
                    message: 'Incoming group message contains unnecessary account or user data.'
                );
            }
        }

        // handling account id based consistency
        else if ($messageThread->getMessageThreadAccountId() !== null) {
            if ($messageThread->getMessageThreadAccountId() !== $receiverAccountId) {
                throw new MessageThreadConsistencyException(
                    message: 'Receiver account id does not match thread account id.'
                );
            }

            if (isset($receiverUserId) || isset($receiverGroupId)) {
                throw new MessageThreadConsistencyException(
                    message: 'Incoming account message contains unnecessary user or group data.'
                );
            }
        }


        // handling user id based consistency
        else if (
            $messageThread->getMessageThreadUserId1() !== null &&
            $messageThread->getMessageThreadUserId2() !== null
        ) {
            if (
                $messageThread->getMessageThreadUserId1() !== $senderUserId &&
                $messageThread->getMessageThreadUserId2() !== $senderUserId
            ) {
                throw new MessageThreadConsistencyException(
                    message: 'Sender user id does not match thread user ids.'
                );
            }

            if (
                $messageThread->getMessageThreadUserId1() !== $receiverUserId &&
                $messageThread->getMessageThreadUserId2() !== $receiverUserId
            ) {
                throw new MessageThreadConsistencyException(
                    message: 'Receiver user id does not match thread user ids.'
                );
            }

            if (isset($receiverAccountId) || isset($receiverGroupId)) {
                throw new MessageThreadConsistencyException(
                    message: 'Incoming user message contains unnecessary account or group data.'
                );
            }
        }

        else (
            throw new InvalidMessageThreadException()
        );
    }

    /**
     * Encrypt a message for a single recipient
     *
     * @param string $message
     * @param string $personalEncryptionKey
     *
     * @return string
     * @throws Exception
     */
    private function encryptMessage(string $message, string $personalEncryptionKey): string {

        $applicationSecret = Configuration::readParameter("message.encryption.key");

        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            throw new SodiumExtensionRequiredException();
        }

        /*
         * Derive a unique 256-bit encryption key from:
         *
         * - the user's personal encryption key
         * - the config application secret key
         */
        $derivedKey = hash_hkdf(
            algo: 'sha256',
            key: $personalEncryptionKey,
            length: 32,
            info: 'kiniauth-message-encryption',
            salt: $applicationSecret
        );

        if (!$derivedKey) {
            throw new MessageEncryptionException();
        }

        // every encrypted message needs its own random nonce
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            message: $message,
            additional_data: '',
            nonce: $nonce,
            key: $derivedKey
        );

        // Store nonce + ciphertext together because the nonce is required for decryption
        return base64_encode($nonce . $ciphertext);
    }

    /**
     * Decrypt a message for a single recipient
     *
     * @param string $encryptedMessage
     * @param string $personalEncryptionKey
     *
     * @return string
     * @throws Exception
     */
    private function decryptMessage(string $encryptedMessage, string $personalEncryptionKey): string {

        $applicationSecret = Configuration::readParameter("message.encryption.key");

        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
            throw new SodiumExtensionRequiredException();
        }

        $decodedMessage = base64_decode($encryptedMessage, true);

        if ($decodedMessage === false) {
            throw new InvalidEncryptedMessageException(message: 'Invalid encrypted message format.');
        }

        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if (strlen($decodedMessage) <= $nonceLength) {
            throw new InvalidEncryptedMessageException(message: 'Invalid encrypted message: missing ciphertext.');
        }

        $nonce = substr($decodedMessage, 0, $nonceLength);
        $ciphertext = substr($decodedMessage, $nonceLength);

        $derivedKey = hash_hkdf(
            'sha256',
            $personalEncryptionKey,
            32,
            'kiniauth-message-encryption',
            $applicationSecret
        );

        $decryptedMessage = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext,
            '',
            $nonce,
            $derivedKey
        );

        if ($decryptedMessage === false) {
            throw new MessageDecryptionException();
        }

        return $decryptedMessage;
    }

    /**
     * Edit the encrypted message text of an existing message
     *
     * @param int $threadId
     * @param int $messageId
     * @param string $newMessage
     * @param int $userId
     *
     * @return void
     * @throws Exception|Throwable
     */
    public function editMessage(int $threadId, int $messageId, string $newMessage, $userId = User::LOGGED_IN_USER): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to edit $userId's messages"
            );
        }

        $loggedInUserDetails = $this->getLoggedInUserDetails();

        // make sure the message isn't empty
        if (trim($newMessage) === '') {
            throw new EmptyMessageException();
        }

        // fetch all messages we want to edit
        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ?",
            [$threadId, $messageId]
        );

        if (empty($messages)) {
            throw new MessageNotFoundException(messageId: $messageId, threadId: $threadId);
        }

        // only allow the user who sent the message to edit it
        if (
            !$loggedInUserDetails["isSuperUser"] &&
            $messages[0]->getSenderUserId() !== $userId
        ) {
            throw new MessageSenderMismatchException(userId: $userId, messageId: $messageId);
        }

        $receiverKeys = [];

        // get all the personal encryption keys for all the recipients
        foreach ($messages as $message) {

            $receiverUserId = $message->getReceiverUserId();

            $user = Container::instance()->get(ActiveRecordInterceptor::class)
                ->executeInsecure(fn() => User::filter(
                "WHERE status = 'ACTIVE' AND id = ?",
                [$receiverUserId]
            ));

            if (empty($user)) {
                throw new MessagingUserNotFoundException(userId: $receiverUserId);
            }

            $personalEncryptionKey = $user[0]->getPersonalEncryptionKey();

            if (!$personalEncryptionKey) {
                throw new MissingPersonalEncryptionKeyException(userId: $receiverUserId);
            }

            $receiverKeys[$receiverUserId] = $personalEncryptionKey;
        }

        // set a new message date for all messages
        $messageDate = date("Y-m-d H:i:s");

        foreach ($messages as $message) {
            
            // ignore deleted messages
            if ($message->getEncryptedMessage() === null) {
                continue;
            }

            // encrypt new message
            $encryptedMessage = $this->encryptMessage(
                message: $newMessage,
                personalEncryptionKey: $receiverKeys[$message->getReceiverUserId()]
            );

            // update message with new details
            $message->setEncryptedMessage($encryptedMessage);
            $message->setMessageDate($messageDate);
            $message->save();
        }
    }

    /**
     * Function to mark a message as read
     *
     * @param int $threadId
     * @param int $messageId
     * @param int $userId
     *
     * @return void
     * @throws Exception
     */
    public function markMessageRead(int $threadId, int $messageId, $userId = User::LOGGED_IN_USER): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        // Only a super-user can mark a message as read for another user
        if ($loggedInDetails["userId"] !== $userId && !$loggedInDetails["isSuperUser"]) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to mark this message as read"
            );
        }

        $message = Message::filter("WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$threadId, $messageId, $userId]
        );

        if (empty($message)) {
            throw new MessageNotFoundException(
                messageId: $messageId,
                threadId: $threadId,
                userId: $userId
            );
        }

        $message[0]->setMessageRead(true);
        $message[0]->save();
    }

    /**
     * Get all messages from a thread
     *
     * Will include reactions
     *
     * @param int $threadId
     * @param int $userId
     * @param int $limit
     * @param int $offset
     *
     * @return array
     * @throws Exception
     */
    public function getAllMessagesAndReactionsFromThread(
        int $threadId,
        $userId = User::LOGGED_IN_USER,
        int $limit = 50,
        int $offset = 0,
    ): array {

        // validate limit and offset
        if ($limit < 1) {
            throw new InvalidMessagePaginationException(message: "Limit must be greater than zero.");
        }

        if ($offset < 0) {
            throw new InvalidMessagePaginationException(message: "Offset cannot be negative.");
        }

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to get user (ID: $userId) messages"
            );
        }

        // check that the user is active
        $user = User::filter(
            "WHERE status = 'ACTIVE' AND id = ?",
            [$userId]
        );

        if (empty($user)) {
            throw new MessagingUserNotFoundException(userId: $userId);
        }

        // make sure the user has a personal encryption key
        if (!$user[0]->getPersonalEncryptionKey()) {
            throw new MissingPersonalEncryptionKeyException(userId: $userId);
        }

        // search for all messages in the thread
        // use limit and offset as necessary
        $query = "WHERE messageThreadId = ? AND receiverUserId = ? ORDER BY id DESC LIMIT ? OFFSET ?";

        $results = Message::filter($query, [$threadId, $userId, $limit, $offset]);

        if (empty($results)) {
            return [];
        }

        // collect all unique message IDs from the batch
        $messageIds = array_values(array_unique(array_map(
            fn($message) => $message->getMessageId(),
            $results
        )));

        // fetch all the reactions for the messages in a single query
        $reactionPlaceholders = implode(
            ',',
            array_fill(0, count($messageIds), '?')
        );

        $reactions = MessageReaction::filter(
            "WHERE messageThreadId = ? AND messageId IN ($reactionPlaceholders) ORDER BY id DESC",
            [$threadId, ...$messageIds]
        );

        // Group reactions by message ID for easy access
        $reactionsByMessage = [];

        foreach ($reactions as $reaction) {
            $messageId = $reaction->getMessageId();
            $reactionsByMessage[$messageId][] = $reaction->returnSummary();
        }

        // Decrypt messages and attach reactions
        $decryptedResults = [];

        foreach ($results as $result) {
            $summary = $result->returnSummary();

            $encryptedMessage = $summary->getEncryptedMessage();

            if ($encryptedMessage !== null) {
                $summary->setEncryptedMessage(
                    $this->decryptMessage(
                        encryptedMessage: $encryptedMessage,
                        personalEncryptionKey: $user[0]->getPersonalEncryptionKey()
                    )
                );
            }

            // Attach reactions already fetched for this message
            $messageId = $summary->getMessageId();

            $summary->setMessageReactions(
                $reactionsByMessage[$messageId] ?? []
            );

            $decryptedResults[] = $summary;
        }

        return $decryptedResults;
    }

    /**
     * Get the latest message from a thead
     *
     * Won't include reactions
     *
     * @param int $threadId
     * @param int $userId
     *
     * @return MessageSummary|null
     * @throws Exception
     */
    public function getLatestMessageFromThread(int $threadId, $userId = User::LOGGED_IN_USER): ?MessageSummary {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to get user (ID: $userId) messages"
            );
        }

        // check that the user is active
        $user = User::filter(
            "WHERE status = 'ACTIVE' AND id = ?",
            [$userId]
        );

        if (empty($user)) {
            throw new MessagingUserNotFoundException(userId:$userId);
        }

        // make sure the user has a personal encryption key
        if (!$user[0]->getPersonalEncryptionKey()) {
            throw new MissingPersonalEncryptionKeyException(userId: $userId);
        }

        // search for the latest message in the thread
        $query = "WHERE messageThreadId = ? AND receiverUserId = ? ORDER BY id DESC LIMIT 1";

        $results = Message::filter($query, [$threadId, $userId]);

        if (empty($results)) {
            return null;
        }

        $summary = $results[0]->returnSummary();

        $encryptedMessage = $results[0]->getEncryptedMessage();

        if ($encryptedMessage !== null) {
            $summary->setEncryptedMessage(
                $this->decryptMessage(
                    encryptedMessage: $encryptedMessage,
                    personalEncryptionKey: $user[0]->getPersonalEncryptionKey()
                )
            );
        }

        return $summary;
    }

    /**
     * Delete a message for a specific user in a message thread
     *
     * We retain the message object but remove the encrypted message content.
     *
     * @param int $threadId
     * @param int $messageId
     * @param int $userId
     *
     * @return void
     * @throws Exception
     */
    public function deleteMessageForUser(int $threadId, int $messageId, $userId = User::LOGGED_IN_USER): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to delete user (ID: $userId) messages"
            );
        }

        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$threadId, $messageId, $userId]
        );

        if (empty($messages)) {
            throw new MessageNotFoundException(
                messageId: $messageId,
                threadId: $threadId,
                userId: $userId
            );
        }

        foreach ($messages as $message) {
            $message->setEncryptedMessage(null);
            $message->save();
        }
    }

    /**
     * Delete a message for all users in a message thread
     *
     * We retain the message object but remove the encrypted message content.
     *
     * @param int $threadId
     * @param int $messageId
     * @param int $userId
     *
     * @return void
     * @throws Exception
     */
    public function deleteMessageForAllUsers(int $threadId, int $messageId, $userId = User::LOGGED_IN_USER): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to delete user (ID: $userId) messages"
            );
        }

        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ?",
            [$threadId, $messageId]
        );

        if (empty($messages)) {
            throw new MessageNotFoundException(messageId: $messageId, threadId: $threadId);
        }

        // only the sender of the message can delete the message for all users
        if ($messages[0]->getSenderUserId() !== $userId) {
            throw new MessageSenderMismatchException(userId: $userId, messageId: $messageId);
        }

        foreach ($messages as $message) {
            $message->setEncryptedMessage(null);
            $message->save();
        }
    }

    //
    // Reactions
    //

    /**
     * Function to give a reaction to a message
     *
     * @param MessageReactionSummary $messageReactionSummary
     *
     * @return void
     * @throws Exception
     */
    public function saveMessageReaction(MessageReactionSummary $messageReactionSummary): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $messageReactionSummary->getSenderUserId()
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to create reactions for user ".
                "(ID: {$messageReactionSummary->getSenderUserId()})."
            );
        }

        $reaction = $messageReactionSummary->getReaction();
        $threadId = $messageReactionSummary->getMessageThreadId();
        $messageId = $messageReactionSummary->getMessageId();
        $userId = $messageReactionSummary->getSenderUserId();
        $userName = $messageReactionSummary->getSenderUserName();

        if ( $reaction === null || trim($reaction) === "") {
            throw new EmptyMessageReactionException();
        }

        // get all the messages
        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ?",
            [$threadId, $messageId]
        );

        if (empty($messages)) {
            throw new MessageNotFoundException(messageId: $messageId, threadId: $threadId);
        }

        // verify that the user is a recipient of the message
        $userMessage = array_values(array_filter(
            $messages,
            fn($message) => $message->getReceiverUserId() === $userId
        ));

        if (empty($userMessage)) {
            throw new UserNotMessageRecipientException(
                messageId: $messageId,
                threadId: $threadId,
                userId: $userId
            );
        }

        // check to see if this user has reacted already
        $existingReaction = MessageReaction::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND senderUserId = ?",
            [$threadId, $messageId, $userId]
        );

        $reactionDate = date("Y-m-d H:i:s");

        if (!empty($existingReaction)) {

            // update the existing reaction with new data
            $existingReaction[0]->setReaction($reaction);
            $existingReaction[0]->setReactionDate($reactionDate);
            $existingReaction[0]->save();
        }
        else {
            // otherwise create a new reaction
            $reaction = new MessageReaction(
                new MessageReactionSummary(
                    messageId: $messageId,
                    messageThreadId:$threadId,
                    reaction: $reaction,
                    senderUserId: $userId,
                    senderUserName: $userName,
                    reactionDate: $reactionDate,
                )
            );
            $reaction->save();
        }
    }

    /**
     * Function to remove a reaction from a message
     *
     * @param int $threadId
     * @param int $messageId
     * @param int $userId
     *
     * @return void
     * @throws Exception
     */
    public function deleteMessageReaction(int $threadId, int $messageId, $userId = User::LOGGED_IN_USER): void {

        $loggedInDetails = $this->getLoggedInUserDetails();

        if (
            !$loggedInDetails["isSuperUser"] &&
            $loggedInDetails["userId"] !== $userId
        ) {
            throw new AccessDeniedException(
                "User (ID {$loggedInDetails['userId']}) is not authorized to delete reactions for user ".
                "(ID: $userId)."
            );
        }

        // verify that the user has access to this message
        $messages = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$threadId, $messageId, $userId]
        );

        if (empty($messages)) {
            throw new UserNotMessageRecipientException(
                messageId: $messageId,
                threadId: $threadId,
                userId: $userId
            );
        }

        // Fetch the users reaction for the message
        $reactions = MessageReaction::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND senderUserId = ?",
            [$threadId, $messageId, $userId]
        );

        if (empty($reactions)) {
            throw new UserHasNotReactedToMessageException(
                messageId: $messageId,
                threadId: $threadId,
                userId: $userId
            );
        }

        // Remove the reaction for the message from this user
        $reactions[0]->remove();
    }

    //
    // Message Threads
    //

    /**
     * Fetch an existing message thread and return a summary
     *
     * @param int $messageThreadId
     *
     * @return MessageThreadSummary
     * @throws MessageThreadNotFoundException
     */
    public function getMessageThreadSummaryById(int $messageThreadId): MessageThreadSummary {

        try{
            $messageThread = MessageThread::fetch($messageThreadId)->returnSummary();
        } catch (ObjectNotFoundException) {
            throw new MessageThreadNotFoundException($messageThreadId);
        }

        return $messageThread;
    }

    /**
     * Fetch all existing message threads at the user level
     *
     * @param int $messageThreadUserId
     *
     * @return array
     */
    public function getAllMessageThreadsByUserId(int $messageThreadUserId): array {

        $query = "WHERE messageThreadUserId1 = ? OR messageThreadUserId2 = ?";

        return MessageThread::filter($query, [$messageThreadUserId, $messageThreadUserId]);
    }

    /**
     * Fetch all existing message threads at the account level
     *
     * @param int $messageThreadAccountId
     *
     * @return array
     */
    public function getAllMessageThreadsByAccountId(int $messageThreadAccountId): array {

        $query = "WHERE messageThreadAccountId = ?";

        return MessageThread::filter($query, [$messageThreadAccountId]);
    }

    /**
     * Fetch all existing message threads at the group level
     *
     * @param int $messageThreadGroupId
     *
     * @return array
     */
    public function getAllMessageThreadsByGroupId(int $messageThreadGroupId): array {

        $query = "WHERE messageThreadGroupId = ?";

        return MessageThread::filter($query, [$messageThreadGroupId]);
    }

    /**
     * Save a new message thread
     *
     * @param MessageThreadSummary $messageThreadSummary
     *
     * @return int
     * @throws Exception
     */
    public function saveMessageThread(MessageThreadSummary $messageThreadSummary): int {

        $messageThreadUserId1 = $messageThreadSummary->getMessageThreadUserId1();
        $messageThreadUserId2 = $messageThreadSummary->getMessageThreadUserId2();
        $messageThreadAccountId = $messageThreadSummary->getMessageThreadAccountId();
        $messageThreadGroupId = $messageThreadSummary->getMessageThreadGroupId();

        // A thread can only be user-2-user, account based or group based, but not a combination of them
        $isUserToUser = $messageThreadUserId1 && $messageThreadUserId2 && !$messageThreadAccountId && !$messageThreadGroupId;
        $isAccountBased = !$messageThreadUserId1 && !$messageThreadUserId2 && $messageThreadAccountId && !$messageThreadGroupId;
        $isGroupBased = !$messageThreadUserId1 && !$messageThreadUserId2 && !$messageThreadAccountId && $messageThreadGroupId;

        if (!$isUserToUser && !$isAccountBased && !$isGroupBased) {
            throw new InvalidMessageThreadException();
        }

        $messageThread = new MessageThread($messageThreadSummary);
        $messageThread->save();

        return $messageThread->getId();
    }

    /**
     * Delete an existing message thread
     *
     * @param int $messageThreadId
     *
     * @return void
     * @throws MessageThreadNotFoundException
     */
    public function deleteMessageThread(int $messageThreadId): void {
        $messageThreadSummary = $this->getMessageThreadSummaryById($messageThreadId);
        $messageThreadSummary->remove();
    }
}
