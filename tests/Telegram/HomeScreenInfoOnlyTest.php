<?php

namespace App\Tests\Telegram;

use App\Command\BotMenuUpdateCommand;
use PHPUnit\Framework\TestCase;

/**
 * «Головна» shows the info block and no copy of the menu under it (Иван, 07.12.2026):
 * residents read the buttons and skipped the flat, the debt and the contacts above them.
 * Every section that left the home screen must still be reachable from the slash menu.
 */
class HomeScreenInfoOnlyTest extends TestCase
{
    public function testEverySectionThatLeftTheHomeScreenIsInTheSlashMenu(): void
    {
        $slash = array_column(
            (new \ReflectionClassConstant(BotMenuUpdateCommand::class, 'MENU'))->getValue(),
            0,
        );

        foreach (['phone', 'rent', 'services', 'chat', 'problem', 'schedule', 'qr', 'pass', 'info', 'vote', 'debts', 'car', 'route'] as $command) {
            $this->assertContains($command, $slash, "/$command left «Головна» and must be in the menu");
        }
    }

    public function testRouteIsAnsweredAsACommand(): void
    {
        $config = (string)file_get_contents(dirname(__DIR__, 2) . '/config/telegram.php');

        $this->assertStringContainsString("onCommand('route', \\App\\Telegram\\Location\\Command\\RouteCommand::class)", $config);
        $this->assertStringContainsString("onCommand('car', ", $config);
    }

    public function testTheHomeScreenSaysWhereTheSectionsWent(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Telegram/Start/Command/StartCommand.php');

        $this->assertStringContainsString('Усі розділи — у кнопці «Меню»', $source);
        $this->assertStringContainsString('. self::menuPointer($bot, $account);', $source, 'the line must actually be rendered');
    }
}
