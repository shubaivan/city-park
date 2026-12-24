<?php

namespace App\Tests\Telegram;

use App\Entity\TelegramUser;
use App\Telegram\Start\Command\StartCommand;
use PHPUnit\Framework\TestCase;

/** «Головна» opens with who the reader is, in the panel's words. */
class HomeRoleLineTest extends TestCase
{
    public function testEachRoleIsNamedInBold(): void
    {
        $this->assertStringContainsString('Ви — <b>власник</b>', StartCommand::renderWho(true, TelegramUser::ROLE_OWNER));
        $this->assertStringContainsString('Ви — <b>член сім&#039;ї</b>', StartCommand::renderWho(true, TelegramUser::ROLE_FAMILY));
        $this->assertStringContainsString('Ви — <b>орендар</b>', StartCommand::renderWho(true, TelegramUser::ROLE_TENANT));
    }

    public function testALinkedResidentWithoutARoleIsToldWhoDecides(): void
    {
        $line = StartCommand::renderWho(true, null);

        $this->assertStringContainsString('Ви — <b>мешканець</b>', $line);
        $this->assertStringContainsString('бухгалтер Аліна', $line);
    }

    public function testSomebodyUnlinkedIsNotConfirmedWhateverTheRole(): void
    {
        $this->assertStringContainsString('Ви — <b>не підтверджений мешканець</b>', StartCommand::renderWho(false, TelegramUser::ROLE_OWNER));
    }
}
