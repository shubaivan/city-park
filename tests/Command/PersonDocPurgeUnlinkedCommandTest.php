<?php

namespace App\Tests\Command;

use App\Command\PersonDocPurgeUnlinkedCommand;
use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\PersonDocumentRepository;
use App\Service\PersonDocumentService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** The nightly sweep deletes the documents of unlinked people; a dry run only counts them. */
class PersonDocPurgeUnlinkedCommandTest extends TestCase
{
    private function repository(TelegramUser $person): PersonDocumentRepository
    {
        $repository = $this->createMock(PersonDocumentRepository::class);
        $repository->method('unlinkedHolders')->willReturn([$person]);
        $repository->method('forPerson')->willReturn([new PersonDocument($person, PersonDocument::TYPE_PASSPORT)]);

        return $repository;
    }

    public function testADryRunDeletesNothing(): void
    {
        $person = (new TelegramUser())->setFirstName('Поліна');
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->never())->method('purgeFor');

        $tester = new CommandTester(new PersonDocPurgeUnlinkedCommand($this->repository($person), $documents));
        $tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('людей: 1, документів: 1', $tester->getDisplay());
        $this->assertStringNotContainsString('Поліна', $tester->getDisplay());
    }

    public function testTheRunDeletesTheirDocuments(): void
    {
        $person = new TelegramUser();
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->once())->method('purgeFor')->with($person)->willReturn(1);

        $tester = new CommandTester(new PersonDocPurgeUnlinkedCommand($this->repository($person), $documents));
        $tester->execute([]);

        $this->assertStringContainsString('видалено — людей: 1, документів: 1', $tester->getDisplay());
    }
}
