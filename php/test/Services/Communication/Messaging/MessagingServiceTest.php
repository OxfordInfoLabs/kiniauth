<?php

namespace Kiniauth\Test\Services\Communication\Messaging;


use Exception;
use Kiniauth\Exception\Communication\Messaging\EmptyMessageException;
use Kiniauth\Exception\Communication\Messaging\EmptyMessageReactionException;
use Kiniauth\Exception\Communication\Messaging\InvalidEncryptedMessageException;
use Kiniauth\Exception\Communication\Messaging\InvalidMessagePaginationException;
use Kiniauth\Exception\Communication\Messaging\InvalidMessageThreadException;
use Kiniauth\Exception\Communication\Messaging\MessageNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderMismatchException;
use Kiniauth\Exception\Communication\Messaging\MessageSenderNotInRecipientScopeException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadConsistencyException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadIdRequiredException;
use Kiniauth\Exception\Communication\Messaging\MessageThreadNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MessagingUserNotFoundException;
use Kiniauth\Exception\Communication\Messaging\MissingPersonalEncryptionKeyException;
use Kiniauth\Exception\Communication\Messaging\NoValidMessageRecipientsException;
use Kiniauth\Exception\Communication\Messaging\UserHasNotReactedToMessageException;
use Kiniauth\Exception\Communication\Messaging\UserNotMessageRecipientException;
use Kiniauth\Objects\Account\Account;
use Kiniauth\Objects\Account\AccountGroupMember;
use Kiniauth\Objects\Account\AccountSummary;
use Kiniauth\Objects\Communication\Messaging\Message;
use Kiniauth\Objects\Communication\Messaging\MessageReaction;
use Kiniauth\Objects\Communication\Messaging\MessageReactionSummary;
use Kiniauth\Objects\Communication\Messaging\MessageSummary;
use Kiniauth\Objects\Communication\Messaging\MessageThread;
use Kiniauth\Objects\Communication\Messaging\MessageThreadSummary;
use Kiniauth\Objects\Security\Role;
use Kiniauth\Objects\Security\User;
use Kiniauth\Objects\Security\UserRole;
use Kiniauth\Services\Account\UserService;
use Kiniauth\Services\Communication\Messaging\MessagingService;
use Kiniauth\Services\Security\SecurityService;
use Kiniauth\Test\Services\Security\AuthenticationHelper;
use Kiniauth\Test\TestBase;
use Kinikit\Core\Configuration\Configuration;
use Kinikit\Core\DependencyInjection\Container;
use Throwable;

include_once __DIR__ . "/../../../autoloader.php";

class MessagingServiceTest extends TestBase {


    private MessagingService $messagingService;
    private array $users;
    private string $testPassword = "newpassword1";
    private Account $account;
    private array $userGroups;
    private array $messageThreadIds;
    private UserService $userService;

    /**
     * @throws Exception
     */
    public function setUp(): void {
        $securityService = Container::instance()->get(SecurityService::class);
        $this->userService = Container::instance()->get(UserService::class);
        $this->messagingService = new MessagingService($securityService);

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->account = new Account(
            name: "Messaging test account",
            parentAccountId: 0,
            status: AccountSummary::STATUS_ACTIVE,
            id: 99
        );
        $this->account->save();

        // create a test group with test users
        $userId1 = $this->userService->createUser(
            emailAddress:"hello@myworld.com",
            hashedPassword: AuthenticationHelper::hashNewPassword(
                password: $this->testPassword . "hello@myworld.com"
            ),
            name: "Hello World",
            roles: [new UserRole(scope: Role::SCOPE_ACCOUNT, scopeId: 99, roleId: 1, accountId: 99)]
        );

        $userId2 = $this->userService->createUser(
            emailAddress: "happy@myworld.com",
            hashedPassword: AuthenticationHelper::hashNewPassword(password:
                $this->testPassword . "happy@myworld.com"
            ),
            name: "Happy World",
            roles: [new UserRole(scope: Role::SCOPE_ACCOUNT, scopeId: 99, roleId: 1, accountId: 99)]
        );

        // save the created users for later
        $this->users = [
            User::fetch($userId1),
            User::fetch($userId2)
        ];


        // link the account to a group
        $accountGroupMember = new AccountGroupMember(accountGroupId: 99, memberAccountId: 99);
        $accountGroupMember->save();

        $this->userGroups = [
            $accountGroupMember
        ];

        // create message threads for different contexts
        // user based
        $messageThreadId1 = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $userId1,
                messageThreadUserId2: $userId2,
                messageThreadAccountId: null,
                messageThreadGroupId: null
            ),
        );

        // user based
        $messageThreadId2 = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $userId1,
                messageThreadUserId2: $userId2,
                messageThreadAccountId: null,
                messageThreadGroupId: null
            ),
        );

        // account based
        $messageThreadId3 = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: null,
                messageThreadUserId2: null,
                messageThreadAccountId: 99,
                messageThreadGroupId: null
            ),
        );

        // group based
        $messageThreadId4 = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: null,
                messageThreadUserId2: null,
                messageThreadAccountId: null,
                messageThreadGroupId: 99
            ),
        );

        $this->messageThreadIds = [
            $messageThreadId1,
            $messageThreadId2,
            $messageThreadId3,
            $messageThreadId4,
        ];

        AuthenticationHelper::logout();
    }

    public function tearDown(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // remove all created message threads/messages/reactions
        foreach ($this->messageThreadIds as $threadId) {
            foreach (MessageReaction::filter("WHERE message_thread_id = ?", $threadId) as $reaction) {
                $reaction->remove();
            }
            foreach (Message::filter("WHERE message_thread_id = ?", $threadId) as $message) {
                $message->remove();
            }
            MessageThread::fetch($threadId)->remove();
        }

        // remove all created users/accounts/groups
        foreach ($this->users as $user) {
            foreach (UserRole::filter("WHERE user_id = ?", $user->getId()) as $role) {
                $role->remove();
            }
            $user->remove();
        }
        foreach ($this->userGroups as $userGroup) {
            $userGroup->remove();
        }
        $this->account->remove();

        AuthenticationHelper::logout();
    }

    private function assertNoMessagesForThread(int $threadId): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // check that no message was saved
        $this->assertCount(0,
            Message::filter(
                "WHERE messageThreadId = ?",
                [$threadId]
            )
        );

        AuthenticationHelper::logout();
    }

    private function assertNoMessageReactionsForThread(int $threadId): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // check that no message was saved
        $this->assertCount(0,
            MessageReaction::filter(
                "WHERE messageThreadId = ?",
                [$threadId]
            )
        );

        AuthenticationHelper::logout();
    }

    //
    // Saving and Retrieval of messages
    //

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeSavedAndRetrievedAtTheUserLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[0], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[0], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // assert that both messages have the same message ID:
        $this->assertEquals($senderMessages[0]->getMessageId(), $receiverMessages[0]->getMessageId());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeSavedAndRetrievedAtTheAccountLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[2],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: 99,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to all the users of the account
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[2], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $senderMessages[0]->getReceiverAccountId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[2], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $receiverMessages[0]->getReceiverAccountId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // assert that both messages have the same message ID:
        $this->assertEquals($senderMessages[0]->getMessageId(), $receiverMessages[0]->getMessageId());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeSavedAndRetrievedAtTheGroupLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[3],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: null,
                receiverGroupId: 99,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[3], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $senderMessages[0]->getReceiverGroupId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[3], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $receiverMessages[0]->getReceiverGroupId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // assert that both messages have the same message ID:
        $this->assertEquals($senderMessages[0]->getMessageId(), $receiverMessages[0]->getMessageId());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedAtTheGroupLevelIfSenderIsNotAGroupMember() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // create an empty group
        $accountGroupMember = new AccountGroupMember(100, 100);
        $accountGroupMember->save();

        $this->userGroups[] = $accountGroupMember;

        // create a new thread for this group
        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadGroupId: 100
            )
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $testMessageThreadId,
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: null,
                    receiverGroupId: 100,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageSenderNotInRecipientScopeException $e) {
            $this->assertEquals(
                "Sender user (ID: {$this->users[0]->getId()}) is not a member of the group (ID: 100).",
                $e->getMessage()
            );
        }

        $this->assertNoMessagesForThread(threadId: $testMessageThreadId);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMessageWhenSenderIsNotInUserThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // user level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: 99,
                    senderUserName: null,
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e){
            $this->assertEquals("Sender user id does not match thread user ids.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMessageWhenRecipientIsNotInUserThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // user level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: null,
                    senderAccountId: null,
                    receiverUserId: 100,
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver user id does not match thread user ids.", $e->getMessage());
        }

        // check that no message was saved
        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveUserMessageToGroupThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // user level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[3],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver group id does not match thread group id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[3]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveUserMessageToAccountThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // user level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[2],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver account id does not match thread account id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[2]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMalformedUserMessageToUserThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // user level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: 99,
                    receiverGroupId: 99,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals(
                "Incoming user message contains unnecessary account or group data.",
                $e->getMessage()
            );
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMessageWhenAccountDoesNotMatchThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // account level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[2],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: 101,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver account id does not match thread account id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[2]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveAccountMessageToGroupThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // account level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[3],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: 99,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver group id does not match thread group id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[3]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveAccountMessageToUserThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // account level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: 99,
                    receiverGroupId: null,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver user id does not match thread user ids.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMalformedAccountMessageToAccountThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // account level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[2],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: 99,
                    receiverGroupId: 99,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals(
                "Incoming account message contains unnecessary user or group data.",
                $e->getMessage()
            );
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[2]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMessageWhenGroupDoesNotMatchThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // group level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[3],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: null,
                    receiverGroupId: 101,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver group id does not match thread group id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[3]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveGroupMessageToUserThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // group level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: null,
                    receiverGroupId: 99,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver user id does not match thread user ids.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveGroupMessageToAccountThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // group level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[2],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: null,
                    receiverGroupId: 99,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("Receiver account id does not match thread account id.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[2]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveMalformedGroupMessageToGroupThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // group level
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[3],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: 99,
                    receiverGroupId: 99,
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals(
                "Incoming group message contains unnecessary account or user data.",
                $e->getMessage()
            );
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[3]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEmptyMessageCannotBeSaved() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (EmptyMessageException) {
            $this->assertTrue(true);
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedWithoutAValidThreadId() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: null,
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (MessageThreadIdRequiredException) {
            $this->assertTrue(true);
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedToNonExistingThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: 99,
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: $this->users[1]->getId(),
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (MessageThreadNotFoundException) {
            $this->assertTrue(true);
        }

        $this->assertNoMessagesForThread(threadId: 99);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedWithoutAnyRecipientData() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $this->messageThreadIds[0],
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                    senderAccountId: null,
                    receiverUserId: null,
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (MessageThreadConsistencyException $e) {
            $this->assertEquals("At least one recipient parameter must be provided.", $e->getMessage());
        }

        $this->assertNoMessagesForThread(threadId: $this->messageThreadIds[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedWithoutAnyActiveRecipientData() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // create message thread for this test
        // both users aren't active
        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: 99,
                messageThreadUserId2: 100,
                messageThreadAccountId: null,
                messageThreadGroupId: null
            ),
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $testMessageThreadId,
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: 99,
                    senderUserName: null,
                    senderAccountId: null,
                    receiverUserId: 100,
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (NoValidMessageRecipientsException) {
            $this->assertTrue(true);
        }

        $this->assertNoMessagesForThread(threadId: $testMessageThreadId);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeSavedWhenAUserLacksAPersonalEncryptionKey() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // create new test user
        $userId = $this->userService->createUser(
            emailAddress:"bad@myworld.com",
            hashedPassword: AuthenticationHelper::hashNewPassword(
                password: $this->testPassword . "bad@myworld.com"
            ),
            name: "Bad World",
        );

        // set the personal encryption key to null
        $this->userService->updateUserPersonalEncryptionKey(
            userId: $userId
        );

        // save the created user, so it will be removed later
        $newUser = User::fetch($userId);
        $this->users[] = $newUser;

        // create message thread for this test
        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $userId,
                messageThreadUserId2: $userId,
            ),
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        AuthenticationHelper::login(emailAddress: "bad@myworld.com", password: $this->testPassword);

        try {
            $this->messagingService->saveMessage(
                new MessageSummary(
                    messageThreadId: $testMessageThreadId,
                    encryptedMessage: "hello world!",
                    messageType: "general", //MessageType::General,
                    senderUserId: $userId,
                    senderUserName: null,
                    senderAccountId: null,
                    receiverUserId: $userId,
                    receiverAccountId: null,
                    receiverGroupId: null,
                )
            );
            $this->fail("Exception should have been thrown");
        }
        catch (MissingPersonalEncryptionKeyException $e) {
            $this->assertEquals(
                "User (ID: $userId) does not have a personal encryption key.",
                $e->getMessage()
            );
        }

        $this->assertNoMessagesForThread(threadId: $testMessageThreadId);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCanGetAllMessagesFromAGivenThread(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $messages = [
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello back!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[1]->getId(),
                senderUserName: $this->users[1]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[0]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "this is exciting!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "ignore this message!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        ];

        // save all the messages
        $this->messagingService->saveMessage($messages[0]);
        $this->messagingService->saveMessage($messages[1]);
        $this->messagingService->saveMessage($messages[2]);
        $this->messagingService->saveMessage($messages[3]);

        // retrieve all the messages from thread 1
        $messagesGet1User1 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );
        $messagesGet1User2 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(3, $messagesGet1User1);
        $this->assertCount(3, $messagesGet1User2);

        // assert the messages arrived in reverse order of when they were saved
        $this->assertEquals("this is exciting!", $messagesGet1User1[0]->getEncryptedMessage());
        $this->assertEquals("this is exciting!", $messagesGet1User2[0]->getEncryptedMessage());

        $this->assertEquals("hello back!", $messagesGet1User1[1]->getEncryptedMessage());
        $this->assertEquals("hello back!", $messagesGet1User2[1]->getEncryptedMessage());

        $this->assertEquals("hello world!", $messagesGet1User1[2]->getEncryptedMessage());
        $this->assertEquals("hello world!", $messagesGet1User2[2]->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCanGetAllMessagesFromAGivenThreadWithLimitAndOffset(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $messages = [
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello back!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[1]->getId(),
                senderUserName: $this->users[1]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[0]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "this is exciting!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        ];

        // save all the messages
        $this->messagingService->saveMessage($messages[0]);
        $this->messagingService->saveMessage($messages[1]);
        $this->messagingService->saveMessage($messages[2]);

        // retrieve the messages from thread 1, limit to 1 and offset by 1
        $messagesGet1User1 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId(),
            limit: 1,
            offset: 1,
        );
        $messagesGet1User2 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId(),
            limit: 1,
            offset: 1,
        );

        $this->assertCount(1, $messagesGet1User1);
        $this->assertCount(1, $messagesGet1User2);

        $this->assertEquals("hello back!", $messagesGet1User1[0]->getEncryptedMessage());
        $this->assertEquals("hello back!", $messagesGet1User2[0]->getEncryptedMessage());
    }

    /**
     * @throws Exception
     */
    public function testCanGetAllMessagesFromAGivenThreadThrowsExceptionsForInvalidLimitAndOffset(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->getAllMessagesAndReactionsFromThread(
                threadId: $this->messageThreadIds[0],
                userId: $this->users[0]->getId(),
                limit: 0
            );
            $this->fail("Exception should have been thrown");
        }
        catch (InvalidMessagePaginationException $e) {
            $this->assertEquals("Limit must be greater than zero.", $e->getMessage());
        }

        try {
            $this->messagingService->getAllMessagesAndReactionsFromThread(
                threadId: $this->messageThreadIds[0],
                userId: $this->users[1]->getId(),
                offset: -1,
            );
            $this->fail("Exception should have been thrown");
        }
        catch (InvalidMessagePaginationException $e) {
            $this->assertEquals("Offset cannot be negative.", $e->getMessage());
        }
    }

    /**
     * @throws Exception
     */
    public function testCannotGetAllMessagesFromAGivenThreadIfUserDoesNotExist(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // retrieve all the messages from thread 1
            $this->messagingService->getAllMessagesAndReactionsFromThread(
                threadId: $this->messageThreadIds[0],
                userId: 99
            );
            $this->fail("Expected exception to be thrown here");
        }
        catch (MessagingUserNotFoundException $e) {
            $this->assertEquals(
                "User (ID: 99) not found.",
                $e->getMessage()
            );
        }
    }

    /**
     * @throws Exception
     */
    public function testCannotGetAllMessagesFromAGivenThreadIfUserLacksAPersonalEncryptionKey(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // create new test user
        $userId = $this->userService->createUser(
            emailAddress:"bad@myworld.com",
            hashedPassword: AuthenticationHelper::hashNewPassword(
                password: $this->testPassword . "bad@myworld.com"
            ),
            name: "Bad World",
        );

        // set the personal encryption key to null
        $this->userService->updateUserPersonalEncryptionKey(
            userId: $userId
        );

        // save the created user, so it will be removed later
        $newUser = User::fetch($userId);
        $this->users[] = $newUser;

        // create message thread for this test
        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $userId,
                messageThreadUserId2: $userId,
            ),
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        // save a new message directly
        $message = new Message(
            new MessageSummary(
                messageThreadId: $testMessageThreadId,
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $userId,
                senderAccountId: null,
                receiverUserId: $userId,
                receiverAccountId: null,
                receiverGroupId: null,
            ),
        );
        $message->save();

        AuthenticationHelper::login(emailAddress: "bad@myworld.com", password: $this->testPassword);

        try {
            // retrieve all the messages from the thread
            $this->messagingService->getAllMessagesAndReactionsFromThread(
                threadId: $testMessageThreadId,
                userId: $userId
            );
            $this->fail();
        }
        catch (MissingPersonalEncryptionKeyException $e) {
            $this->assertEquals(
                "User (ID: $userId) does not have a personal encryption key.",
                $e->getMessage()
            );
        }
    }

    /**
     * @throws Exception
     */
    public function testGettingAllMessagesFromAnEmptyThreadReturnsBlankArray(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $this->users[0]->getId(),
                messageThreadUserId2: $this->users[1]->getId(),
            )
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        // retrieve all the messages from thread 1
        $messagesGetUser1 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $testMessageThreadId,
            userId: $this->users[0]->getId()
        );
        $messagesGetUser2 = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $testMessageThreadId,
            userId: $this->users[1]->getId()
        );

        $this->assertCount(0, $messagesGetUser1);
        $this->assertCount(0, $messagesGetUser2);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCanGetLatestMessageFromAThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $messages = [
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello back!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[1]->getId(),
                senderUserName: $this->users[1]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[0]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "this is exciting!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            ),
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "ignore this message!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        ];

        // save all the messages
        $this->messagingService->saveMessage($messages[0]);
        $this->messagingService->saveMessage($messages[1]);
        $this->messagingService->saveMessage($messages[2]);
        $this->messagingService->saveMessage($messages[3]);

        // retrieve all the messages from threads 1 and 2
        $messagesGet1User1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );
        $messagesGet1User2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );
        $messagesGet2User1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );
        $messagesGet2User2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals("this is exciting!", $messagesGet1User1->getEncryptedMessage());
        $this->assertEquals("this is exciting!", $messagesGet1User2->getEncryptedMessage());
        $this->assertEquals("ignore this message!", $messagesGet2User1->getEncryptedMessage());
        $this->assertEquals("ignore this message!", $messagesGet2User2->getEncryptedMessage());
    }

    /**
     * @throws Exception
     */
    public function testCannotGetLatestMessageFromAGivenThreadIfUserDoesNotExist(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // retrieve all the messages from thread 1
            $this->messagingService->getLatestMessageFromThread(
                threadId: $this->messageThreadIds[0],
                userId: 99
            );
            $this->fail("Exception should have been thrown");
        }
        catch (MessagingUserNotFoundException $e) {
            $this->assertEquals(
                "User (ID: 99) not found.",
                $e->getMessage()
            );
        }
    }

    /**
     * @throws Exception
     */
    public function testCannotGetLatestMessageFromAGivenThreadIfUserLacksAPersonalEncryptionKey(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // create new test user
        $userId = $this->userService->createUser(
            emailAddress:"bad@myworld.com",
            hashedPassword: AuthenticationHelper::hashNewPassword(
                password: $this->testPassword . "bad@myworld.com"
            ),
            name: "Bad World",
        );

        // set the personal encryption key to null
        $this->userService->updateUserPersonalEncryptionKey(
            userId: $userId
        );

        // save the created user, so it will be removed later
        $this->users[] = User::fetch($userId);

        // create message thread for this test
        $testMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $userId,
                messageThreadUserId2: $userId,
            ),
        );

        $this->messageThreadIds[] = $testMessageThreadId;

        // save a new message directly
        $message = new Message(
            new MessageSummary(
                messageThreadId: $testMessageThreadId,
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $userId,
                senderAccountId: null,
                receiverUserId: $userId,
                receiverAccountId: null,
                receiverGroupId: null,
            ),
        );
        $message->save();

        AuthenticationHelper::login(emailAddress: "bad@myworld.com", password: $this->testPassword);

        try {
            // retrieve all the messages from the thread
            $this->messagingService->getLatestMessageFromThread(
                threadId: $testMessageThreadId,
                userId: $userId
            );
            $this->fail();
        }
        catch (MissingPersonalEncryptionKeyException $e) {
            $this->assertEquals(
                "User (ID: $userId) does not have a personal encryption key.",
                $e->getMessage()
            );
        }
    }

    /**
     * @throws Exception
     */
    public function testGettingLatestMessagesFromAnEmptyThreadReturnsNull(): void {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $newMessageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $this->users[0]->getId(),
                messageThreadUserId2: $this->users[1]->getId(),
            )
        );

        $this->messageThreadIds[] = $newMessageThreadId;

        // retrieve all the messages from thread 1
        $messagesGetUser1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $newMessageThreadId,
            userId: $this->users[0]->getId()
        );
        $messagesGetUser2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $newMessageThreadId,
            userId: $this->users[1]->getId()
        );

        $this->assertNull($messagesGetUser1);
        $this->assertNull($messagesGetUser2);
    }

    //
    // encryption and decryption
    //

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesAreStoredEncrypted() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $lastMessageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        )->getMessageId();

        // get the encrypted message for the sender user
        $storedMessage = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$this->messageThreadIds[0], $lastMessageId, $this->users[0]->getId()]
        );

        $this->assertCount(1, $storedMessage);
        $this->assertNotEquals("hello world!", $storedMessage[0]->getEncryptedMessage());

        // get the encrypted message for the receiver user
        $storedMessage = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$this->messageThreadIds[0], $lastMessageId, $this->users[1]->getId()]
        );

        $this->assertCount(1, $storedMessage);
        $this->assertNotEquals("hello world!", $storedMessage[0]->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testUnicodeMessageCanByEncryptedAndDecrypted() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $originalMessage = "Hello 👋 — こんにちは — café — مرحباً";

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: $originalMessage,
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $decryptedMessageUser1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        )->getEncryptedMessage();

        $decryptedMessageUser2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        )->getEncryptedMessage();

        $this->assertEquals($originalMessage, $decryptedMessageUser1);
        $this->assertEquals($originalMessage, $decryptedMessageUser2);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessageWithMalformedCiphertextThrowsExceptionOnRetrieval() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $createdMessage = Message::filter(
            "WHERE messageThreadId = ? AND senderUserId = ? AND receiverUserId = ?",
            [$this->messageThreadIds[0], $this->users[0]->getId(), $this->users[0]->getId()]
        );

        // manually change the ciphertext to be malformed
        $createdMessage[0]->setEncryptedMessage("%%%not-valid-base64%%%");
        $createdMessage[0]->save();

        $this->expectException(InvalidEncryptedMessageException::class);
        $this->expectExceptionMessage("Invalid encrypted message format.");

        // attempt to decrypt the message
        $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        )->getEncryptedMessage();
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanOnlyBeDecryptedWithTheCorrectKey() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the latest message ID for the message we created
        $lastMessageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        )->getMessageId();

        // get the encrypted message for the sender user
        $storedMessage1 = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$this->messageThreadIds[0], $lastMessageId, $this->users[0]->getId()]
        );

        $encryptedMessage1 = $storedMessage1[0]->getEncryptedMessage();

        // get the encrypted message for the receiver user
        $storedMessage2 = Message::filter(
            "WHERE messageThreadId = ? AND messageId = ? AND receiverUserId = ?",
            [$this->messageThreadIds[0], $lastMessageId, $this->users[1]->getId()]
        );

        $encryptedMessage2 = $storedMessage2[0]->getEncryptedMessage();

        $applicationSecret = Configuration::readParameter("message.encryption.key");
        $personalEncryptionKey1 = $this->users[0]->getPersonalEncryptionKey();
        $personalEncryptionKey2 = $this->users[1]->getPersonalEncryptionKey();

        $decodedMessage1 = base64_decode($encryptedMessage1, true);
        $decodedMessage2 = base64_decode($encryptedMessage2, true);

        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        $nonce1 = substr($decodedMessage1, 0, $nonceLength);
        $nonce2 = substr($decodedMessage2, 0, $nonceLength);
        $ciphertext1 = substr($decodedMessage1, $nonceLength);
        $ciphertext2 = substr($decodedMessage2, $nonceLength);

        $derivedKey1 = hash_hkdf(
            'sha256',
            $personalEncryptionKey1,
            32,
            'kiniauth-message-encryption',
            $applicationSecret
        );

        $derivedKey2 = hash_hkdf(
            'sha256',
            $personalEncryptionKey2,
            32,
            'kiniauth-message-encryption',
            $applicationSecret
        );

        $decryptedMessage1Sender = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext1,
            '',
            $nonce1,
            $derivedKey1
        );
        $decryptedMessage1Receiver = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext1,
            '',
            $nonce2,
            $derivedKey2
        );

        $decryptedMessage2Sender = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext2,
            '',
            $nonce1,
            $derivedKey1
        );

        $decryptedMessage2Receiver = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext2,
            '',
            $nonce2,
            $derivedKey2
        );

        $this->assertEquals("hello world!", $decryptedMessage1Sender);
        $this->assertNotEquals("hello world!", $decryptedMessage1Receiver);
        $this->assertNotEquals("hello world!", $decryptedMessage2Sender);
        $this->assertEquals("hello world!", $decryptedMessage2Receiver);
    }

    //
    // Message Reactions
    //

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesAndReactionsCanBeSavedAndRetrievedAtTheUserLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[1], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[1], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // save a reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages[0]->getMessageId(),
                messageThreadId: $senderMessages[0]->getMessageThreadId(),
                reaction: "👍",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $receiverMessages[0]->getMessageReactions()[0]->getReaction());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesAndReactionsCanBeSavedAndRetrievedAtTheAccountLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[2],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: 99,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[2], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $senderMessages[0]->getReceiverAccountId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[2], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $receiverMessages[0]->getReceiverAccountId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // save a reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages[0]->getMessageId(),
                messageThreadId: $senderMessages[0]->getMessageThreadId(),
                reaction: "👍",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $receiverMessages[0]->getMessageReactions()[0]->getReaction());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesAndReactionsCanBeSavedAndRetrievedAtTheGroupLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[3],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: null,
                receiverGroupId: 99,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);

        $this->assertEquals($this->messageThreadIds[3], $senderMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $senderMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $senderMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[0]->getId(), $senderMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $senderMessages[0]->getReceiverGroupId());
        $this->assertNotNull($senderMessages[0]->getMessageDate());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);

        $this->assertEquals($this->messageThreadIds[3], $receiverMessages[0]->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages[0]->getEncryptedMessage());
        $this->assertEquals("general", $receiverMessages[0]->getMessageType());
        $this->assertEquals($this->users[0]->getId(), $receiverMessages[0]->getSenderUserId());
        $this->assertEquals($this->users[0]->getName(), $receiverMessages[0]->getSenderUserName());
        $this->assertEquals($this->users[1]->getId(), $receiverMessages[0]->getReceiverUserId());
        $this->assertEquals(99, $receiverMessages[0]->getReceiverGroupId());
        $this->assertNotNull($receiverMessages[0]->getMessageDate());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // save a reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages[0]->getMessageId(),
                messageThreadId: $senderMessages[0]->getMessageThreadId(),
                reaction: "👍",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $receiverMessages[0]->getMessageReactions()[0]->getReaction());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testReactionsCanBeSavedAndDeleted() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message we created
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        // save a reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages->getMessageId(),
                messageThreadId: $senderMessages->getMessageThreadId(),
                reaction: "👍",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $receiverMessages[0]->getMessageReactions()[0]->getReaction());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // delete the reaction
        $this->messagingService->deleteMessageReaction(
            threadId: $senderMessages[0]->getMessageThreadId(),
            messageId: $senderMessages[0]->getMessageId(),
            userId: $this->users[0]->getId(),
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertEmpty($senderMessages[0]->getMessageReactions());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertEmpty($receiverMessages[0]->getMessageReactions());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testSavingAnotherReactionUpdatesExistingReaction() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message we created
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        // save a reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages->getMessageId(),
                messageThreadId: $senderMessages->getMessageThreadId(),
                reaction: "👍",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("👍", $receiverMessages[0]->getMessageReactions()[0]->getReaction());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // save another reaction to this message
        $this->messagingService->saveMessageReaction(
            new MessageReactionSummary(
                messageId: $senderMessages[0]->getMessageId(),
                messageThreadId: $senderMessages[0]->getMessageThreadId(),
                reaction: "❤️",
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
            )
        );

        // retrieve the message and reaction for the sender user
        $senderMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertCount(1, $senderMessages);
        $this->assertCount(1, $senderMessages[0]->getMessageReactions());
        $this->assertEquals("❤️", $senderMessages[0]->getMessageReactions()[0]->getReaction());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // retrieve the message and reaction for the receiver user
        $receiverMessages = $this->messagingService->getAllMessagesAndReactionsFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertCount(1, $receiverMessages);
        $this->assertCount(1, $receiverMessages[0]->getMessageReactions());
        $this->assertEquals("❤️", $receiverMessages[0]->getMessageReactions()[0]->getReaction());
    }

    /**
     * @throws Exception
     */
    public function testReactionsCannotBeSavedForANonExistentMessage() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            // save a reaction to a non-existent message
            $this->messagingService->saveMessageReaction(
                new MessageReactionSummary(
                    messageId: 99, // non-existent message id
                    messageThreadId: $this->messageThreadIds[1],
                    reaction: "👍",
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                )
            );
            $this->fail("Expected exception not thrown");
        }
        catch (MessageNotFoundException $e) {
            $this->assertEquals(
                "Message (ID: 99) not found in thread (ID: {$this->messageThreadIds[1]}).",
                $e->getMessage()
            );
        }


        $this->assertNoMessageReactionsForThread(threadId: $this->messageThreadIds[1]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEmptyReactionsCannotBeSaved() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message we created
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        try {
            // save a reaction to this message
            $this->messagingService->saveMessageReaction(
                new MessageReactionSummary(
                    messageId: $senderMessages->getMessageId(),
                    messageThreadId: $senderMessages->getMessageThreadId(),
                    reaction: null,
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                )
            );
            $this->fail("Expected exception not thrown");
        }
        catch (EmptyMessageReactionException) {
            $this->assertTrue(true);
        }

        try {
            // save a reaction to this message
            $this->messagingService->saveMessageReaction(
                new MessageReactionSummary(
                    messageId: $senderMessages->getMessageId(),
                    messageThreadId: $senderMessages->getMessageThreadId(),
                    reaction: "",
                    senderUserId: $this->users[0]->getId(),
                    senderUserName: $this->users[0]->getName(),
                )
            );
            $this->fail("Expected exception not thrown");
        }
        catch (EmptyMessageReactionException) {
            $this->assertTrue(true);
        }

        $this->assertNoMessageReactionsForThread(threadId: $this->messageThreadIds[1]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotSaveReactionsFromNonRecipient() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message we created
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        try {
            // save a reaction to this message
            $this->messagingService->saveMessageReaction(
                new MessageReactionSummary(
                    messageId: $senderMessages->getMessageId(),
                    messageThreadId: $senderMessages->getMessageThreadId(),
                    reaction: "👍",
                    senderUserId: 99,
                )
            );
            $this->fail("Expected exception not thrown");
        }
        catch (UserNotMessageRecipientException $e) {
            $this->assertEquals(
                "User (ID: 99) is not a recipient of message " .
                "(ID: {$senderMessages->getMessageId()}) in thread (ID: {$senderMessages->getMessageThreadId()}).",
                $e->getMessage()
            );
        }

        // make sure no message reactions were created
        $this->assertNoMessageReactionsForThread(threadId: $senderMessages->getMessageThreadId());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotDeleteReactionsThatDoNotExist() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message we created
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        try {
            // delete the reaction
            $this->messagingService->deleteMessageReaction(
                threadId: $senderMessages->getMessageThreadId(),
                messageId: $senderMessages->getMessageId(),
                userId: $this->users[0]->getId(),
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (UserHasNotReactedToMessageException $e) {
            $this->assertEquals(
                "User (ID: {$this->users[0]->getId()}) has not reacted to message " .
                "(ID: {$senderMessages->getMessageId()}) in thread (ID: {$senderMessages->getMessageThreadId()}).",
                $e->getMessage()
            );
        }

        $this->assertNoMessageReactionsForThread(threadId: $senderMessages->getMessageThreadId());
    }

    //
    // Editing messages
    //

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeEditedAtTheUserLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $senderMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $receiverMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages->getEncryptedMessage());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // edit the message to something new
        $this->messagingService->editMessage(
            threadId: $this->messageThreadIds[1],
            messageId: $senderMessages->getMessageId(),
            newMessage: "goodbye world!",
            userId: $this->users[0]->getId()
        );

        // check again to see if the change persists for all recipients
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $senderMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $senderMessages->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $receiverMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $receiverMessages->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeEditedAtTheAccountLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[2],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: 99,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[2], $senderMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages->getEncryptedMessage());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[2], $receiverMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages->getEncryptedMessage());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // edit the message to something new
        $this->messagingService->editMessage(
            threadId: $this->messageThreadIds[2],
            messageId: $senderMessages->getMessageId(),
            newMessage: "goodbye world!",
            userId: $this->users[0]->getId()
        );

        // check again to see if the change persists
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[2], $senderMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $senderMessages->getEncryptedMessage());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[2], $receiverMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $receiverMessages->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeEditedAtTheGroupLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[3],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: null,
                receiverGroupId: 99,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[3], $senderMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[3], $receiverMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages->getEncryptedMessage());

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // edit the message to something new
        $this->messagingService->editMessage(
            threadId: $this->messageThreadIds[3],
            messageId: $senderMessages->getMessageId(),
            newMessage: "goodbye world!",
            userId: $this->users[0]->getId()
        );

        // check again to see if the change persists
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[3], $senderMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $senderMessages->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[3], $receiverMessages->getMessageThreadId());
        $this->assertEquals("goodbye world!", $receiverMessages->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeEditedWithEmptyMessage() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $messageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getMessageId();

        try {
            // edit the message to something new
            $this->messagingService->editMessage(
                threadId: $this->messageThreadIds[1],
                messageId: $messageId,
                newMessage: "",
                userId: $this->users[0]->getId()
            );
            $this->fail("Exception not thrown when editing message");
        }
        catch (EmptyMessageException) {
            $this->assertTrue(true);
        }

        // check to see that the message was unedited
        $senderMessage = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getEncryptedMessage();

        $receiverMessage = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        )->getEncryptedMessage();

        $this->assertEquals("hello world!", $senderMessage);
        $this->assertEquals("hello world!", $receiverMessage);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeEditedByNonSender() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $messageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getMessageId();

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        try {
            // edit the message to something new
            // using the receiver's user id
            $this->messagingService->editMessage(
                threadId: $this->messageThreadIds[1],
                messageId: $messageId,
                newMessage: "goodbye world!",
                userId: $this->users[1]->getId()
            );
            $this->fail("Exception not thrown when editing message");
        }
        catch (MessageSenderMismatchException $e) {
            $this->assertEquals(
                "Access denied: User (ID: {$this->users[1]->getId()}) is not the sender of the message (ID: $messageId)."
                ,$e->getMessage()
            );
        }

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // check to see that the message was unedited
        $senderMessage = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getEncryptedMessage();

        $receiverMessage = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        )->getEncryptedMessage();

        $this->assertEquals("hello world!", $senderMessage);
        $this->assertEquals("hello world!", $receiverMessage);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testNonExistentMessagesCannotBeEdited() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->expectException(MessageNotFoundException::class);
        $this->expectExceptionMessage("Message (ID: 99) not found in thread (ID: {$this->messageThreadIds[1]}).");

        // edit the message to something new
        // using the receiver's user id
        $this->messagingService->editMessage(
            threadId: $this->messageThreadIds[1],
            messageId: 99,
            newMessage: "goodbye world!",
            userId: $this->users[1]->getId()
        );
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeEditedIfRecipientIsNotActive() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message id of the message sent by the sender
        $senderMessageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getMessageId();

        // remove one of the users
        $this->users[1]->remove();

        try {
            // edit the message to something new
            $this->messagingService->editMessage(
                threadId: $this->messageThreadIds[1],
                messageId: $senderMessageId,
                newMessage: "goodbye world!",
                userId: $this->users[0]->getId()
            );
            $this->fail("Expected exception not thrown ");
        }
        catch (MessagingUserNotFoundException $e) {
            $this->assertEquals(
                "User (ID: {$this->users[1]->getId()}) not found.",
                $e->getMessage()
            );
        }

        // reset the user
        $this->users[1]->save();

        // check to see if the message was unchanged for all recipients
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $senderMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages->getEncryptedMessage());

        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $receiverMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages->getEncryptedMessage());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCannotBeEditedIfRecipientLacksAPersonalEncryptionKey() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[1],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // get the message id of the message sent by the sender
        $senderMessageId = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        )->getMessageId();

        // set the receiver users encryption key to null
        $encryptionKey = $this->users[1]->getPersonalEncryptionKey();
        $this->users[1]->setPersonalEncryptionKey(null);
        $this->users[1]->save();

        try {
            // edit the message to something new
            $this->messagingService->editMessage(
                threadId: $this->messageThreadIds[1],
                messageId: $senderMessageId,
                newMessage: "goodbye world!",
                userId: $this->users[0]->getId()
            );
            $this->fail("Expected exception not thrown ");
        }
        catch (MissingPersonalEncryptionKeyException $e) {
            $this->assertEquals(
                "User (ID: {$this->users[1]->getId()}) does not have a personal encryption key.",
                $e->getMessage()
            );
        }

        // reset the encryption key
        $this->users[1]->setPersonalEncryptionKey($encryptionKey);
        $this->users[1]->save();

        // check to see if the message was unchanged for all recipients
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[0]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $senderMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $senderMessages->getEncryptedMessage());

        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[1],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals($this->messageThreadIds[1], $receiverMessages->getMessageThreadId());
        $this->assertEquals("hello world!", $receiverMessages->getEncryptedMessage());
    }

    //
    // Message Read/Unread
    //

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeMarkedReadAtTheUserLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );

        $this->assertTrue($senderMessages->getMessageRead());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );

        $this->assertFalse($receiverMessages->getMessageRead());

        // mark the message as read for the receiver user
        $this->messagingService->markMessageRead(
            threadId: $this->messageThreadIds[0],
            messageId: $receiverMessages->getMessageId(),
            userId: $this->users[1]->getId()
        );

        // check that this has updated for the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );

        $this->assertTrue($receiverMessages->getMessageRead());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeMarkedReadAtTheAccountLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[2],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: 99,
                receiverGroupId: null,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[0]->getId()
        );

        $this->assertTrue($senderMessages->getMessageRead());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertFalse($receiverMessages->getMessageRead());

        // mark the message as read for the receiver user
        $this->messagingService->markMessageRead(
            threadId: $this->messageThreadIds[2],
            messageId: $receiverMessages->getMessageId(),
            userId: $this->users[1]->getId()
        );

        // check that this has updated for the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[2],
            userId: $this->users[1]->getId()
        );

        $this->assertTrue($receiverMessages->getMessageRead());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMessagesCanBeMarkedReadAtTheGroupLevel() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[3],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: null,
                receiverAccountId: null,
                receiverGroupId: 99,
            )
        );

        // check that the message was saved to the sender user
        $senderMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[0]->getId()
        );

        $this->assertTrue($senderMessages->getMessageRead());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check that the message was saved to the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertFalse($receiverMessages->getMessageRead());

        // mark the message as read for the receiver user
        $this->messagingService->markMessageRead(
            threadId: $this->messageThreadIds[3],
            messageId: $receiverMessages->getMessageId(),
            userId: $this->users[1]->getId()
        );

        // check that this has updated for the receiver user
        $receiverMessages = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[3],
            userId: $this->users[1]->getId()
        );

        $this->assertTrue($receiverMessages->getMessageRead());
    }

    /**
     * @throws Exception
     */
    public function testCannotMarkNonExistentMessageRead() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->expectException(MessageNotFoundException::class);
        $this->expectExceptionMessage("Message (ID: 99) not found in thread (ID: {$this->messageThreadIds[0]}) ".
            "for user (ID: {$this->users[1]->getId()}).");

        // mark the message as read for the receiver user
        $this->messagingService->markMessageRead(
            threadId: $this->messageThreadIds[0],
            messageId: 99,
            userId: $this->users[1]->getId()
        );
    }

    //
    // Message deletion
    //

    /**
     * @throws Exception|Throwable
     */
    public function testCanDeleteAMessageFromTheMessageTableForAUser() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // create a new message
        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $messageRow = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );

        // delete the message we just created
        $this->messagingService->deleteMessageForUser(
            threadId: $this->messageThreadIds[0],
            messageId: $messageRow->getMessageId(),
            userId: $this->users[0]->getId()
        );

        // check to see that the message was deleted for the first user
        $removedMessageUser1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );
        $this->assertNull($removedMessageUser1->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check to see that the message was not deleted for the second user
        $removedMessageUser2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );

        $this->assertEquals("hello world!", $removedMessageUser2->getEncryptedMessage());
    }

    /**
     * @throws Exception
     */
    public function testCannotDeleteANonExistentMessageFromTheMessageTableForAUser() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->expectException(MessageNotFoundException::class);
        $this->expectExceptionMessage("Message (ID: 99) not found in thread (ID: {$this->messageThreadIds[0]})" .
            " for user (ID: {$this->users[0]->getId()})");

        // delete a non-existent message
        $this->messagingService->deleteMessageForUser(
            threadId: $this->messageThreadIds[0],
            messageId: 99,
            userId: $this->users[0]->getId()
        );
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCanDeleteAMessageFromTheMessageTableForAllUsers() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // create a new message
        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $messageRow = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );

        // delete the message we just created
        $this->messagingService->deleteMessageForAllUsers(
            threadId: $this->messageThreadIds[0],
            messageId: $messageRow->getMessageId(),
            userId: $this->users[0]->getId()
        );

        // check to see that the message was deleted for the first user
        $removedMessageUser1 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );
        $this->assertNull($removedMessageUser1->getEncryptedMessage());

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // check to see that the message was deleted for the second user
        $removedMessageUser2 = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[1]->getId()
        );
        $this->assertNull($removedMessageUser2->getEncryptedMessage());
    }

    /**
     * @throws Exception
     */
    public function testCannotDeleteANonExistentMessageFromTheMessageTableForAllUsers() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->expectException(MessageNotFoundException::class);
        $this->expectExceptionMessage("Message (ID: 99) not found in thread (ID: {$this->messageThreadIds[0]})");

        // delete the non-existent message
        $this->messagingService->deleteMessageForAllUsers(
            threadId: $this->messageThreadIds[0],
            messageId: 99,
            userId: $this->users[0]->getId()
        );
    }

    /**
     * @throws Exception|Throwable
     */
    public function testCannotDeleteAMessageFromTheMessageTableForAllUsersByANonSenderUser() {

        // login as sender user
        AuthenticationHelper::login(emailAddress: $this->users[0]->getEmailAddress(), password: $this->testPassword);

        // create a new message
        $this->messagingService->saveMessage(
            new MessageSummary(
                messageThreadId: $this->messageThreadIds[0],
                encryptedMessage: "hello world!",
                messageType: "general", //MessageType::General,
                senderUserId: $this->users[0]->getId(),
                senderUserName: $this->users[0]->getName(),
                senderAccountId: null,
                receiverUserId: $this->users[1]->getId(),
                receiverAccountId: null,
                receiverGroupId: null,
            )
        );

        $messageRow = $this->messagingService->getLatestMessageFromThread(
            threadId: $this->messageThreadIds[0],
            userId: $this->users[0]->getId()
        );

        $this->expectException(MessageSenderMismatchException::class);
        $this->expectExceptionMessage(
            "Access denied: User (ID: {$this->users[1]->getId()}) is not the sender of the message (ID: {$messageRow->getMessageId()})"
        );

        // login as receiver user
        AuthenticationHelper::login(emailAddress: $this->users[1]->getEmailAddress(), password: $this->testPassword);

        // try to delete the message by the receiver user
        $this->messagingService->deleteMessageForAllUsers(
            threadId: $this->messageThreadIds[0],
            messageId: $messageRow->getMessageId(),
            userId: $this->users[1]->getId()
        );
    }

    //
    // Saving and retrieving message threads
    //

    /**
     * @throws Exception
     */
    public function testCanCreateNewMessageThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $threadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $this->users[0]->getId(),
                messageThreadUserId2: $this->users[1]->getId(),
                messageThreadAccountId: null,
                messageThreadGroupId: null
            )
        );

        $this->messageThreadIds[] = $threadId;

        // get the message thread summary we just created
        $messageThreadGet = $this->messagingService->getMessageThreadSummaryById($threadId);

        // check it looks correct
        $this->assertEquals($this->users[0]->getId(), $messageThreadGet->getMessageThreadUserId1());
        $this->assertEquals($this->users[1]->getId(), $messageThreadGet->getMessageThreadUserId2());
        $this->assertEquals(null, $messageThreadGet->getMessageThreadAccountId());
        $this->assertEquals(null, $messageThreadGet->getMessageThreadGroupId());
    }

    /**
     * @throws Exception
     */
    public function testCannotSaveInvalidMessageThreadWithNoTargets() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: null,
                    messageThreadUserId2: null,
                    messageThreadAccountId: null,
                    messageThreadGroupId: null
                )
            );
            $this->fail("Expected exception was not thrown");
        }
        catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 IS NULL AND ".
                " messageThreadUserId2 IS NULL AND " .
                " messageThreadAccountId IS NULL AND ".
                " messageThreadGroupId IS NULL"
            )
        );
    }

    /**
     * @throws Exception
     */
    public function testCannotSaveInvalidMessageThreadWithOnlyOneUser() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: 1,
                    messageThreadUserId2: null,
                    messageThreadAccountId: null,
                    messageThreadGroupId: null
                )
            );
        }
        catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 = 1 AND ".
                " messageThreadUserId2 IS NULL AND " .
                " messageThreadAccountId IS NULL AND ".
                " messageThreadGroupId IS NULL"
            )
        );
    }

    /**
     * @throws Exception
     */
    public function testCannotSaveInvalidMessageThreadWithMixtureOfTargets() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // account and users
        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: 1,
                    messageThreadUserId2: 2,
                    messageThreadAccountId: 10,
                    messageThreadGroupId: null
                )
            );
        } catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 = 1 AND ".
                " messageThreadUserId2 = 2 AND " .
                " messageThreadAccountId = 10 AND ".
                " messageThreadGroupId IS NULL"
            )
        );

        // group and users
        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: 1,
                    messageThreadUserId2: 2,
                    messageThreadAccountId: null,
                    messageThreadGroupId: 20
                )
            );
        } catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 = 1 AND ".
                " messageThreadUserId2 = 2 AND " .
                " messageThreadAccountId IS NULL AND ".
                " messageThreadGroupId = 20"
            )
        );

        // group and account
        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: null,
                    messageThreadUserId2: null,
                    messageThreadAccountId: 10,
                    messageThreadGroupId: 20
                )
            );
        } catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 IS NULL AND ".
                " messageThreadUserId2 IS NULL AND " .
                " messageThreadAccountId = 10 AND ".
                " messageThreadGroupId = 20"
            )
        );
    }

    /**
     * @throws Exception
     */
    public function testCannotSaveInvalidMessageThreadWithAllTargets() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        try {
            $this->messagingService->saveMessageThread(
                new MessageThreadSummary(
                    messageThreadUserId1: 1,
                    messageThreadUserId2: 2,
                    messageThreadAccountId: 10,
                    messageThreadGroupId: 20
                )
            );
        } catch (InvalidMessageThreadException) {
            $this->assertTrue(true);
        }

        $this->assertCount(
            0,
            MessageThread::filter(
                "WHERE messageThreadUserId1 = 1 AND ".
                " messageThreadUserId2 = 2 AND " .
                " messageThreadAccountId = 10 AND ".
                " messageThreadGroupId = 20"
            )
        );
    }

    /**
     * @throws Exception
     */
    public function testCanGetAllMessageThreadsAtTheUserLevel() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // user level
        $messageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: 99,
                messageThreadUserId2: 100,
                messageThreadAccountId: null,
                messageThreadGroupId: null
            )
        );

        $this->messageThreadIds[] = $messageThreadId;

        // get all the threads at the user level
        $userThreadsUser1 = $this->messagingService->getAllMessageThreadsByUserId(99);
        $userThreadsUser2 = $this->messagingService->getAllMessageThreadsByUserId(100);
        $this->assertCount(1, $userThreadsUser1);
        $this->assertCount(1, $userThreadsUser2);
        $this->assertEquals($messageThreadId, $userThreadsUser1[0]->getId());
        $this->assertEquals($messageThreadId, $userThreadsUser2[0]->getId());
    }

    /**
     * @throws Exception
     */
    public function testCanGetAllMessageThreadsAtTheAccountLevel() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        // account level
        $messageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: null,
                messageThreadUserId2: null,
                messageThreadAccountId: 100,
                messageThreadGroupId: null
            )
        );

        $this->messageThreadIds[] = $messageThreadId;

        // get the account level thread
        $accountThreads = $this->messagingService->getAllMessageThreadsByAccountId(100);
        $this->assertCount(1, $accountThreads);
        $this->assertEquals($messageThreadId, $accountThreads[0]->getId());
    }

    /**
     * @throws Exception
     */
    public function testCanGetAllMessageThreadsAtTheGroupLevel() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $messageThreadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: null,
                messageThreadUserId2: null,
                messageThreadAccountId: null,
                messageThreadGroupId: 100
            )
        );

        $this->messageThreadIds[] = $messageThreadId;

        // get the group level thread
        $groupThreads = $this->messagingService->getAllMessageThreadsByGroupId(100);
        $this->assertCount(1, $groupThreads);
        $this->assertEquals($messageThreadId, $groupThreads[0]->getId());
    }


    //
    // Deleting message threads
    //

    /**
     * @throws Exception
     */
    public function testCanDeleteAMessageThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $threadId = $this->messagingService->saveMessageThread(
            new MessageThreadSummary(
                messageThreadUserId1: $this->users[0]->getId(),
                messageThreadUserId2: $this->users[1]->getId(),
                messageThreadAccountId: null,
                messageThreadGroupId: null
            )
        );

        // delete the thread
        $this->messagingService->deleteMessageThread($threadId);

        $this->expectException(MessageThreadNotFoundException::class);
        $this->messagingService->getMessageThreadSummaryById($threadId);
    }

    public function testCannotDeleteANonExistentMessageThread() {

        // Super-user
        AuthenticationHelper::login(emailAddress: "admin@kinicart.com", password: "password");

        $this->expectException(MessageThreadNotFoundException::class);

        // delete the thread
        $this->messagingService->deleteMessageThread(99);
    }

}
