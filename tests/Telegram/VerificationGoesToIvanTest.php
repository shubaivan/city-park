<?php

namespace App\Tests\Telegram;

use App\Service\OsbbContacts;
use App\Service\ResidentChatSweep;
use App\Service\ResidentUnlink;
use App\Telegram\ApprovePhone\Command\EventApprovePhoneCommand;
use PHPUnit\Framework\TestCase;

/** Linking, chat access and removals point to Ivan only (24.12.2026), never to the accountant or the head of the ОСББ. */
class VerificationGoesToIvanTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'number not in the registry' => [EventApprovePhoneCommand::notFoundText()],
            'removed from the chat by the sweep' => [ResidentChatSweep::GOODBYE],
            'taken off by the owner' => [ResidentUnlink::OWNER_NOTICE],
        ];
    }

    /** @dataProvider texts */
    public function testItPointsToIvan(string $text): void
    {
        $this->assertStringContainsString('https://t.me/' . OsbbContacts::DEV_USERNAME, $text);
        $this->assertStringNotContainsString('380936583202', $text);
        $this->assertStringNotContainsString('380674704624', $text);
        $this->assertStringNotContainsString('бухгалтер', $text);
    }
}
