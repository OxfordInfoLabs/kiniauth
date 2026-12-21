<?php


namespace Kiniauth\Objects\Communication\Messaging;

use Kinikit\Persistence\ORM\ActiveRecord;


/**
 * Summary class for listing of messages
 *
 * @table ka_message_thread
 */
class MessageThreadSummary extends ActiveRecord {


    /**
     * Unique primary key
     *
     * @var int
     * @primaryKey
     * @autoIncrement
     */
    protected $id;

    /**
     * Message thread user id (first user)
     *
     * @var int
     */
    protected $messageThreadUserId1;

    /**
     * Message thread user id (second user)
     *
     * @var int
     */
    protected $messageThreadUserId2;

    /**
     * Message thread account id
     *
     * @var int
     */
    protected $messageThreadAccountId;

    /**
     * Message thread group id
     *
     * @var int
     */
    protected $messageThreadGroupId;

    /**
     * MessageSummary constructor.
     *
     * @param int|null $messageThreadUserId1
     * @param int|null $messageThreadUserId2
     * @param int|null $messageThreadAccountId
     * @param int|null $messageThreadGroupId
     * @param int|null $id
     */
    public function __construct(
        ?int $messageThreadUserId1 = null,
        ?int $messageThreadUserId2 = null,
        ?int $messageThreadAccountId = null,
        ?int $messageThreadGroupId = null,
        ?int $id = null
    ) {
        $this->messageThreadUserId1 = $messageThreadUserId1;
        $this->messageThreadUserId2 = $messageThreadUserId2;
        $this->messageThreadAccountId = $messageThreadAccountId;
        $this->messageThreadGroupId = $messageThreadGroupId;
        $this->id = $id;
    }


    public function getId(): ?int {
        return $this->id;
    }

    public function getMessageThreadUserId1(): ?int {
        return $this->messageThreadUserId1;
    }

    public function getMessageThreadUserId2(): ?int {
        return $this->messageThreadUserId2;
    }

    public function setMessageThreadUserId1(?int $messageThreadUserId1): void {
        $this->messageThreadUserId1 = $messageThreadUserId1;
    }

    public function setMessageThreadUserId2(?int $messageThreadUserId2): void {
        $this->messageThreadUserId2 = $messageThreadUserId2;
    }

    public function getMessageThreadAccountId(): ?int {
        return $this->messageThreadAccountId;
    }

    public function setMessageThreadAccountId(?int $messageThreadAccountId): void {
        $this->messageThreadAccountId = $messageThreadAccountId;
    }

    public function getMessageThreadGroupId(): ?int {
        return $this->messageThreadGroupId;
    }

    public function setMessageThreadGroupId(?int $messageThreadGroupId): void {
        $this->messageThreadGroupId = $messageThreadGroupId;
    }

}


