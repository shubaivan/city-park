<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The «🛠 Послуги» button must actually be drawn — and only for a confirmed resident.
 *
 * This is the failure that has already happened once: both guard buttons shipped on
 * 07.09.2026 and simply did not appear. Nothing errored, nothing reached a log, and from
 * the outside it was indistinguishable from «ще не задеплоїли». MenuContainerLookupsTest
 * pins the usual cause (a private service inlined away); this pins the symptom, which is
 * the thing anybody would actually notice.
 *
 * Deliberately database-free: every helper the menu calls is wrapped in
 * `catch (\Throwable) { … }`, so the label degrades to its countless form without a
 * connection and the row is still there. That is the same degradation prod would show if
 * the query failed, which makes it worth asserting rather than working around.
 */
class ServiceMenuButtonTest extends KernelTestCase
{
    /** @return string[] "text -> callback" for every button on the menu */
    private function menu(?Account $account): array
    {
        self::bootKernel();

        $bot = self::getContainer()->get(Nutgram::class);

        $markup = new \ReflectionMethod(StartCommand::class, 'mainMenuMarkup');
        $markup->setAccessible(true);

        $buttons = [];

        foreach ($markup->invoke(null, $bot, $account)->inline_keyboard as $row) {
            foreach ($row as $button) {
                $buttons[] = $button->text . ' -> ' . ($button->callback_data ?? '?');
            }
        }

        return $buttons;
    }

    private function account(): Account
    {
        $account = (new Account())
            ->setAccountNumber('8-8-0-002')
            ->setApartmentNumber('2')
            ->setHouseNumber('21')
            ->setStreet('Козацька');
        $account->setIsActive(true);

        return $account;
    }

    /**
     * «Головна» is the info block only since 07.12.2026: the section is opened from the
     * slash menu, and the home screen must not grow the button back.
     */
    public function testAConfirmedResidentFindsItInTheSlashMenuNotOnTheHomeScreen(): void
    {
        $this->assertSame([], array_filter(
            $this->menu($this->account()),
            static fn (string $b): bool => str_ends_with($b, '-> services-menu'),
        ));

        $slash = (new \ReflectionClassConstant(\App\Command\BotMenuUpdateCommand::class, 'MENU'))->getValue();
        $this->assertContains('services', array_column($slash, 0));
    }

    /**
     * Every offer names the flat its author lives in, which is most of why a neighbour
     * trusts it — and exactly why somebody the ОСББ has not confirmed is not shown the
     * list. The opposite call to the rental board, and on purpose.
     */
    public function testAnUnlinkedVisitorDoesNotGetIt(): void
    {
        $this->assertSame(
            [],
            array_filter(
                $this->menu(null),
                static fn (string $b): bool => str_ends_with($b, '-> services-menu'),
            ),
        );
    }
}
