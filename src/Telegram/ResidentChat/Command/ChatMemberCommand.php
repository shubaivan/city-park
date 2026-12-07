<?php

namespace App\Telegram\ResidentChat\Command;

use App\Service\ResidentChatInvites;
use SergiX44\Nutgram\Nutgram;

/**
 * Somebody's membership in a chat the bot administers changed. Only a join through one of
 * the bot's personal links matters — ResidentChatInvites checks it was the right person.
 */
class ChatMemberCommand
{
    public function __construct(private ResidentChatInvites $invites) {}

    public function __invoke(Nutgram $bot): void
    {
        $update = $bot->chatMember();

        if (!$update) {
            return;
        }

        $this->invites->handleChatMember($bot, $update);
    }
}
