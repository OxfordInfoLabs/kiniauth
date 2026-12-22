<?php

namespace Kiniauth\Exception\Communication\Messaging;

use Exception;

class MessageSenderNotInRecipientScopeException extends Exception {

    public function __construct(int $senderUserId, ?int $receiverAccountId = null, ?int $receiverGroupId = null) {

        if ($receiverAccountId)
            parent::__construct(
                "Sender user (ID: $senderUserId) is not a member of the account (ID: $receiverAccountId)."
            );

        else if ($receiverGroupId)
            parent::__construct(
                "Sender user (ID: $senderUserId) is not a member of the group (ID: $receiverGroupId)."
            );
    }

}
