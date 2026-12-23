<?php

namespace App\Tests\Telegram;

use App\Command\BotMenuUpdateCommand;
use App\Telegram\Extract\Command\ExtractCommand;
use App\Telegram\Extract\Command\ExtractUpload;
use PHPUnit\Framework\TestCase;

/**
 * «📄 Витяг» must be reachable: every `extract:` button routed and the section on the slash
 * menu. Both failures are silent — an unrouted callback just spins, and a section missing
 * from the menu reads as «ще не задеплоїли» to the people the announcement sends there.
 */
class ExtractWiringTest extends TestCase
{
    public function testEveryExtractCallbackIsRouted(): void
    {
        $config = (string)file_get_contents(__DIR__ . '/../../config/telegram.php');

        $this->assertStringContainsString('ExtractCommand::MENU_CALLBACK, \App\Telegram\Extract\Command\ExtractCommand::class', $config);
        preg_match("/onCallbackQueryData\('(\^extract:up:[^']+)'/", $config, $m);
        $this->assertNotEmpty($m, 'the upload button is not routed');
        $this->assertMatchesRegularExpression('/' . $m[1] . '/', ExtractUpload::START_PREFIX . '41');

        foreach (glob(__DIR__ . '/../../src/Telegram/Extract/Command/*.php') ?: [] as $file) {
            preg_match_all("/'(extract:[a-z:]*)'/", (string)file_get_contents($file), $literals);

            foreach ($literals[1] as $literal) {
                $callback = str_ends_with($literal, ':') ? $literal . '1' : $literal;
                $this->assertTrue(
                    $callback === ExtractCommand::MENU_CALLBACK || preg_match('/' . $m[1] . '/', $callback) === 1,
                    $callback . ' reaches no handler',
                );
            }
        }
    }

    public function testTheSectionIsOnTheSlashMenu(): void
    {
        $menu = (new \ReflectionClassConstant(BotMenuUpdateCommand::class, 'MENU'))->getValue();

        $this->assertContains('extract', array_column($menu, 0));
        $this->assertStringContainsString("onCommand('extract'", (string)file_get_contents(__DIR__ . '/../../config/telegram.php'));
    }
}
