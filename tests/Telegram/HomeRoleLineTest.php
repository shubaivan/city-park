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

        $this->assertStringContainsString('Ваш статус ще не визначено', $line);
        $this->assertStringNotContainsString('380936583202', $line);
        $this->assertStringContainsString('(<b>власник</b>, <b>орендар</b> чи <b>член сім\'ї</b>)', $line);
        $this->assertStringContainsString('<a href="https://t.me/shubaivan">@shubaivan</a>', $line);
    }

    public function testSomebodyUnlinkedIsNotConfirmedWhateverTheRole(): void
    {
        $this->assertStringContainsString('Ви — <b>не підтверджений мешканець</b>', StartCommand::renderWho(false, TelegramUser::ROLE_OWNER));
    }

    public function testAPendingTenantIsToldTheyWaitForTheOwner(): void
    {
        $line = StartCommand::renderWho(false, null, 'буд. 19, кв. 17');

        $this->assertStringContainsString('Очікує підтвердження власника', $line);
        $this->assertStringContainsString('буд. 19, кв. 17', $line);
    }

    public function testAPendingFamilyMemberIsToldTheyWaitForTheOwner(): void
    {
        $line = StartCommand::renderWho(false, null, 'буд. 19, кв. 17', true);

        $this->assertStringContainsString('Очікує підтвердження власника', $line);
        $this->assertStringContainsString('член родини власника', $line);
        $this->assertStringNotContainsString('орендуєте', $line);
    }
}
