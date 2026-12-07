<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Repository\ComplaintRepository;
use App\Service\BlockVoteService;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The counts that rode on the old «Головна» buttons, as one line (Иван, 07.12.2026):
 * only non-zero items, nothing for somebody without a flat.
 */
class HomeCountersLineTest extends KernelTestCase
{
    private function line(int $votes, int $complaints, ?Account $account): string
    {
        self::bootKernel();
        $container = self::getContainer();

        $voteService = $this->createMock(BlockVoteService::class);
        $voteService->method('openVoteCount')->willReturn($votes);
        $container->set(BlockVoteService::class, $voteService);

        $repo = $this->createMock(ComplaintRepository::class);
        $repo->method('countOpen')->willReturn($complaints);
        $container->set(ComplaintRepository::class, $repo);

        return (new \ReflectionMethod(StartCommand::class, 'countersLine'))
            ->invoke(null, $container->get(Nutgram::class), $account);
    }

    private function account(): Account
    {
        return (new Account())->setAccountNumber('8-8-0-002')->setApartmentNumber('2');
    }

    public function testBothCountsAreOneLine(): void
    {
        $this->assertSame(
            "🗳 Відкрите голосування: <b>1</b> · 📝 Ваші заявки: <b>2</b>\n\n",
            $this->line(1, 2, $this->account()),
        );
    }

    public function testAZeroItemIsLeftOut(): void
    {
        $this->assertSame("📝 Ваші заявки: <b>3</b>\n\n", $this->line(0, 3, $this->account()));
        $this->assertSame("🗳 Відкрите голосування: <b>2</b>\n\n", $this->line(2, 0, $this->account()));
    }

    public function testNothingToSayIsNoLine(): void
    {
        $this->assertSame('', $this->line(0, 0, $this->account()));
        $this->assertSame('', $this->line(5, 5, null));
    }
}
