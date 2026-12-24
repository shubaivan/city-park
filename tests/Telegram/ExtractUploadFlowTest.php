<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Service\PhotoUploadFlow;
use App\Service\PropertyExtractRules;
use App\Service\PropertyExtractService;
use App\Service\TelegramUserService;
use App\Telegram\Extract\Command\ExtractCommand;
use App\Telegram\Extract\Command\ExtractUpload;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Media\File;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/**
 * The resident's side of «📄 Витяг», driven through the real handlers with Telegram and
 * the database replaced.
 */
class ExtractUploadFlowTest extends TestCase
{
    private const OBJECT = 41;

    /** @var array<string, list<array<string, mixed>>> */
    private array $calls = [];

    private bool $downloaded = false;

    private bool $pavilionContext = false;

    private bool $intercepted = false;

    /** @var list<array{0: string}> */
    private array $uploads = [];

    private ?PropertyExtract $existing = null;

    private bool $mayUpload = true;

    private string $uploadResult = PropertyExtractService::SAVED;

    private bool $linked = true;

    private ?string $role = TelegramUser::ROLE_OWNER;

    private function bot(?array $message = null, ?string $callback = null): Nutgram
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->method('isCallbackQuery')->willReturn($callback !== null);
        $bot->method('chatId')->willReturn(1);

        if ($message !== null) {
            $bot->method('message')->willReturn(Message::fromArray([
                'message_id' => 10,
                'date' => 1756800000,
                'chat' => ['id' => 1, 'type' => 'private'],
                ...$message,
            ]));
        }

        if ($callback !== null) {
            $bot->method('callbackQuery')->willReturn(Update::fromArray([
                'update_id' => 1,
                'callback_query' => ['id' => '1', 'from' => ['id' => 1, 'is_bot' => false, 'first_name' => 'R'], 'chat_instance' => 'x', 'data' => $callback],
            ])->callback_query);
        }

        foreach (['sendMessage', 'answerCallbackQuery'] as $method) {
            $names = array_map(static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Nutgram::class, $method))->getParameters());
            $bot->method($method)->willReturnCallback(function (...$values) use ($method, $names) {
                $this->calls[$method][] = array_combine(array_slice($names, 0, count($values)), $values);

                return null;
            });
        }

        $bot->method('getFile')->willReturnCallback(fn () => File::fromArray(['file_id' => 'F', 'file_unique_id' => 'U', 'file_path' => 'documents/x.pdf']));
        $bot->method('downloadFile')->willReturnCallback(function ($file, $path) {
            $this->downloaded = true;
            file_put_contents($path, '%PDF-1.4');

            return true;
        });

        return $bot;
    }

    private function object(): Account
    {
        $account = (new Account())->setAccountNumber('410012')->setApartmentNumber('12')->setHouseNumber('21')->setStreet('Козацька');
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, self::OBJECT);

        return $account;
    }

    private function conversation(string $step = 'receive'): ExtractUpload
    {
        $object = $this->object();

        $users = $this->createMock(TelegramUserService::class);
        $users->method('getCurrentUser')->willReturnCallback(fn () => (new TelegramUser())->setRole($this->role));
        $users->method('resolveAccount')->willReturnCallback(fn () => $this->linked ? $object : null);

        $extracts = $this->createMock(PropertyExtractService::class);
        $extracts->method('mayUpload')->willReturnCallback(fn () => $this->mayUpload);
        $extracts->method('forAccount')->willReturnCallback(fn () => $this->existing);
        $extracts->method('objectsFor')->willReturn([$object]);
        $extracts->method('forAccounts')->willReturn([]);
        $extracts->method('uploadFromBot')->willReturnCallback(function ($own, $user, $obj, $tmp, $name) {
            $this->uploads[] = [$name];

            return $this->uploadResult;
        });

        $flow = $this->createMock(PhotoUploadFlow::class);
        $flow->method('hasPavilionContext')->willReturnCallback(fn () => $this->pavilionContext);
        $flow->method('interceptConversationPhoto')->willReturnCallback(function (): void {
            $this->intercepted = true;
        });

        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('find')->willReturn($object);

        $conversation = new ExtractUpload($users, $extracts, new ExtractCommand($users, $extracts), $flow, $accounts);
        $conversation->accountId = self::OBJECT;
        (new \ReflectionProperty(Conversation::class, 'step'))->setValue($conversation, $step);

        return $conversation;
    }

    private function step(ExtractUpload $conversation, Nutgram $bot, string $step = 'receive'): void
    {
        // What parent::__invoke() would do once the photo guard has let the update through.
        (new \ReflectionProperty(Conversation::class, 'bot'))->setValue($conversation, $bot);
        $conversation->{$step}($bot);
    }

    /** @return string[] */
    private function texts(): array
    {
        return array_map(static fn (array $call): string => (string)$call['text'], $this->calls['sendMessage'] ?? []);
    }

    private function document(string $mime, string $name, int $size): array
    {
        return ['document' => ['file_id' => 'DOC', 'file_unique_id' => 'u', 'file_name' => $name, 'mime_type' => $mime, 'file_size' => $size]];
    }

    public function testAPdfDocumentIsDownloadedAndBecomesTheExtract(): void
    {
        $bot = $this->bot($this->document('application/pdf', 'Витяг кв12.pdf', 120_000));
        $this->step($this->conversation(), $bot);

        $this->assertTrue($this->downloaded);
        $this->assertSame([['Витяг кв12.pdf']], $this->uploads);
        $this->assertStringContainsString('✅ Витяг для', implode("\n", $this->texts()));
    }

    /** A Word file is refused by its declared type, before anything is fetched from Telegram. */
    public function testAWordFileIsRefusedWithoutDownloading(): void
    {
        $bot = $this->bot($this->document('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'v.docx', 30_000));
        $this->step($this->conversation(), $bot);

        $this->assertFalse($this->downloaded);
        $this->assertSame([], $this->uploads);
        $this->assertSame([PropertyExtractRules::BAD_TYPE], $this->texts());
    }

    public function testAFileOverTheLimitIsRefusedWithoutDownloading(): void
    {
        $bot = $this->bot($this->document('application/pdf', 'scan.pdf', PropertyExtractRules::MAX_BYTES + 1));
        $this->step($this->conversation(), $bot);

        $this->assertFalse($this->downloaded);
        $this->assertSame([PropertyExtractRules::TOO_BIG], $this->texts());
    }

    /** Most residents have no booking behind them: their photo is the extract. */
    public function testAPhotoFromSomebodyWithNoBookingIsTheExtract(): void
    {
        $conversation = $this->conversation();
        $bot = $this->bot(['photo' => [
            ['file_id' => 'small', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 90, 'file_size' => 2000],
            ['file_id' => 'large', 'file_unique_id' => 'u2', 'width' => 1280, 'height' => 960, 'file_size' => 200_000],
        ]]);

        // The guard lets it through to the step.
        $this->pavilionContext = false;
        $this->step($conversation, $bot);

        $this->assertFalse($this->intercepted);
        $this->assertTrue($this->downloaded);
        $this->assertSame([['vytyah-foto.jpg']], $this->uploads);
    }

    /** @return array<string, array{string}> */
    public static function pavilionContexts(): array
    {
        return [
            'an open pavilion photo obligation' => ['obligation'],
            'a booking in the next days' => ['upcoming'],
            'a booking that ended within 26 h' => ['recent'],
        ];
    }

    /**
     * The conflict found on 24.12.2026: with any pavilion context the photo used to go to the
     * pavilion flow — an extract picture could close an obligation, or be lost. Inside the
     * upload step it is the extract, whatever the bookings; the pavilion flow is not asked.
     *
     * @dataProvider pavilionContexts
     */
    public function testInsideTheUploadStepAPhotoIsTheExtractWhateverTheBookings(string $context): void
    {
        $this->pavilionContext = true;
        $conversation = $this->conversation();
        $bot = $this->bot(['photo' => [['file_id' => 'large', 'file_unique_id' => 'u2', 'width' => 1280, 'height' => 960, 'file_size' => 200_000]]]);

        $this->step($conversation, $bot);

        $this->assertFalse($this->intercepted, $context);
        $this->assertTrue($this->downloaded, $context);
        $this->assertCount(1, $this->uploads, $context);
    }

    /** The same through the conversation's own entry point — nothing in front of the step takes the photo. */
    public function testTheConversationEntryPointDoesNotHandThePhotoToThePavilionFlow(): void
    {
        $this->pavilionContext = true;
        $conversation = $this->conversation();
        (new \ReflectionProperty(Conversation::class, 'step'))->setValue($conversation, 'receive');
        $bot = $this->bot(['photo' => [['file_id' => 'large', 'file_unique_id' => 'u2', 'width' => 1280, 'height' => 960, 'file_size' => 200_000]]]);

        $conversation($bot);

        $this->assertFalse($this->intercepted);
        $this->assertCount(1, $this->uploads);
    }

    public function testTextIsAnsweredWithWhatIsExpected(): void
    {
        $bot = $this->bot(['text' => 'ось']);
        $this->step($this->conversation(), $bot);

        $this->assertFalse($this->downloaded);
        $this->assertStringContainsString('Чекаю на витяг', $this->texts()[0]);
    }

    /** Somebody else uploaded first, between the button and the file: say so, change nothing. */
    public function testAnAlreadyUploadedAnswerSaysOnlyTheAdministrationCanReplaceIt(): void
    {
        $this->uploadResult = PropertyExtractService::ALREADY;
        $bot = $this->bot($this->document('application/pdf', 'v.pdf', 1000));
        $this->step($this->conversation(), $bot);

        $this->assertStringContainsString('уже завантажено', implode("\n", $this->texts()));
        $this->assertStringContainsString('адміністрація ОСББ', implode("\n", $this->texts()));
    }

    /** Upload once: the button for an object that already has one leads to the status, not a prompt. */
    public function testStartingOnAnObjectWithAnExtractShowsTheStatusOnly(): void
    {
        $this->existing = new PropertyExtract($this->object());
        $bot = $this->bot(callback: ExtractUpload::START_PREFIX . self::OBJECT);
        $this->step($this->conversation('start'), $bot, 'start');

        $text = implode("\n", $this->texts());
        $this->assertStringContainsString('уже завантажено', $text);
        $this->assertStringNotContainsString(ExtractUpload::PROMPT, $text);
    }

    /** A replayed or forged button for somebody else's object is refused. */
    public function testStartingOnSomebodyElsesObjectIsRefused(): void
    {
        $this->mayUpload = false;
        $bot = $this->bot(callback: ExtractUpload::START_PREFIX . self::OBJECT);
        $this->step($this->conversation('start'), $bot, 'start');

        $text = implode("\n", $this->texts());
        $this->assertStringContainsString("лише для свого об'єкта", $text);
        $this->assertStringNotContainsString(ExtractUpload::PROMPT, $text);
    }

    public function testStartingOnOwnObjectAsksForTheFile(): void
    {
        $bot = $this->bot(callback: ExtractUpload::START_PREFIX . self::OBJECT);
        $this->step($this->conversation('start'), $bot, 'start');

        $this->assertSame(ExtractUpload::PROMPT, $this->texts()[0]);
    }

    /** Only a linked resident gets anywhere — the menu says /phone to everybody else. */
    public function testAnUnlinkedReaderIsSentToPhone(): void
    {
        $this->linked = false;
        $conversation = $this->conversation();
        $menu = (new \ReflectionProperty(ExtractUpload::class, 'menu'))->getValue($conversation);

        $menu($this->bot(callback: ExtractCommand::MENU_CALLBACK));

        $this->assertStringContainsString('/phone', $this->texts()[0]);
        $this->assertStringNotContainsString('Завантажити', json_encode($this->calls['sendMessage'][0]['reply_markup'] ?? null, JSON_UNESCAPED_UNICODE));
    }

    /** An extract proves ownership: the tenant sees the status, no upload button, and who uploads it. */
    public function testANonOwnerSeesTheStatusButNoUploadButton(): void
    {
        $this->role = TelegramUser::ROLE_TENANT;
        $conversation = $this->conversation();
        $menu = (new \ReflectionProperty(ExtractUpload::class, 'menu'))->getValue($conversation);

        $menu($this->bot(callback: ExtractCommand::MENU_CALLBACK));

        $this->assertStringContainsString('❌ Витяг не завантажено', $this->texts()[0]);
        $this->assertStringContainsString(ExtractCommand::OWNER_UPLOADS, $this->texts()[0]);
        $this->assertStringNotContainsString('Завантажити:', json_encode($this->calls['sendMessage'][0]['reply_markup'] ?? null, JSON_UNESCAPED_UNICODE));
    }

    /** The rest of an album whose first page was kept does not reach the pavilion photo handler. */
    public function testTheRestOfAnAlbumIsPassedOver(): void
    {
        $conversation = $this->conversation();
        $first = $this->bot(['media_group_id' => 'G1', 'photo' => [['file_id' => 'p1', 'file_unique_id' => 'a', 'width' => 1, 'height' => 1, 'file_size' => 1000]]]);
        $this->step($conversation, $first);

        $this->assertSame('G1', $conversation->albumId);
        $this->assertStringContainsString('збережено перший', implode("\n", $this->texts()));

        $this->calls = [];
        $second = $this->bot(['media_group_id' => 'G1', 'photo' => [['file_id' => 'p2', 'file_unique_id' => 'b', 'width' => 1, 'height' => 1]]]);
        $this->step($conversation, $second, 'albumTail');

        $this->assertSame([], $this->texts());
        $this->assertCount(1, $this->uploads);
    }
}
