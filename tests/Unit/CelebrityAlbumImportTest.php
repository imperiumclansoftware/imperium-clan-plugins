<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Entity\User;
use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Settings\PluginSettingsReader;
use App\Plugin\Storage\PluginStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Celebrities\Dto\AlbumImportInput;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityFromImmichAlbum;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Plugin\Imperium\Celebrities\MessageHandler\ImportCelebrityFromImmichAlbumHandler;
use Plugin\Imperium\Celebrities\Service\AlbumNames;
use Plugin\Imperium\Celebrities\Service\CelebrityCatalog;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\CelebrityFolders;
use Plugin\Imperium\Celebrities\Service\CelebrityImporter;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class CelebrityAlbumImportTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function albums(): iterable
    {
        yield 'nom simple' => ['Emma Watson', 'Emma Watson'];
        yield 'espaces' => ['  Emma   Watson ', 'Emma Watson'];
        yield 'parenthèses' => ['Emma Watson (2019)', 'Emma Watson'];
        yield 'crochets' => ['[Actrices] Emma Watson', 'Emma Watson'];
        yield 'année en fin' => ['Emma Watson - 2019', 'Emma Watson'];
        yield 'date en fin' => ['Emma Watson 2019-06', 'Emma Watson'];
        yield 'soulignés et minuscules' => ['emma_watson', 'Emma Watson'];
        yield 'majuscules' => ['PENÉLOPE CRUZ', 'Penélope Cruz'];
        yield 'emoji' => ['Emma Watson 📸', 'Emma Watson'];
        yield 'apostrophe et tiret' => ["Lupita Nyong'o", "Lupita Nyong'o"];
        yield 'composé' => ['Jean-Paul Belmondo', 'Jean-Paul Belmondo'];
        yield 'initiale' => ['Samuel L. Jackson', 'Samuel L. Jackson'];
        yield 'un mot' => ['Zendaya', 'Zendaya'];
        yield 'année seule' => ['2024', null];
        yield 'vacances' => ['Vacances 2019 Bretagne', null];
        yield 'trop de mots' => ['Photos de famille et amis du week-end', null];
        yield 'vide' => ['  ', null];
        yield 'trop court' => ['AB', null];
    }

    #[DataProvider('albums')]
    public function testPersonNameFromAlbum(string $album, ?string $expected): void
    {
        self::assertSame($expected, AlbumNames::personName($album));
    }

    public function testKeyIgnoresCaseAccentsAndPunctuation(): void
    {
        self::assertSame('penelope cruz', AlbumNames::key('Penélope  Cruz'));
        self::assertTrue(AlbumNames::same('Jean-Paul Belmondo', 'jean paul belmondo'));
        self::assertTrue(AlbumNames::same('Zoë Kravitz', 'Zoe Kravitz'));
        self::assertFalse(AlbumNames::same('Emma Watson', 'Emma Stone'));
        self::assertFalse(AlbumNames::same('', ''));
    }

    public function testPickTakesTheMostPopularExactHomonym(): void
    {
        $results = [
            ['id' => 10, 'name' => 'Chris Evans Jr'],
            ['id' => 11, 'name' => 'Chris Evans'],
            ['id' => 12, 'name' => 'Chris Évans'],
        ];
        self::assertSame(['match' => 11, 'ambiguous' => true], AlbumNames::pick('chris evans', $results));
        self::assertSame(['match' => null, 'ambiguous' => false], AlbumNames::pick('Chris Pratt', $results));
        self::assertSame(['match' => 10, 'ambiguous' => false], AlbumNames::pick('Chris Evans Jr', $results));
    }

    public function testImportInputNeedsOneTargetPerAlbumAndUniqueAlbums(): void
    {
        $album = '0190a1b2-c3d4-4e5f-8a9b-0c1d2e3f4a5b';
        $input = new AlbumImportInput();
        $input->items = [['albumId' => $album, 'tmdbId' => 3]];
        self::assertTrue($input->hasTargets());
        self::assertTrue($input->hasUniqueAlbums());

        $input->items = [['albumId' => $album, 'tmdbId' => 3, 'celebrityId' => '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b']];
        self::assertFalse($input->hasTargets());

        $input->items = [['albumId' => $album]];
        self::assertFalse($input->hasTargets());

        $input->items = [['albumId' => $album, 'tmdbId' => 3], ['albumId' => $album, 'tmdbId' => 4]];
        self::assertFalse($input->hasUniqueAlbums());
    }

    public function testAlbumIsLinkedToAnExistingSheetThenItsPhotosAreQueued(): void
    {
        $sheet = new Celebrity('Emma Watson', null);
        $album = '0190a1b2-c3d4-4e5f-8a9b-0c1d2e3f4a5b';
        [$handler, $bus] = $this->handler($sheet, linked: null, tmdbStatus: 200);

        $handler(new ImportCelebrityFromImmichAlbum($album, null, $sheet->getId()->toRfc4122(), $this->user->getId()->toRfc4122(), true));

        self::assertSame($album, $sheet->getImmichAlbumId());
        self::assertCount(1, $bus->sent, 'fiche existante : pas de fiches Médias, seulement l’import des photos');
        self::assertInstanceOf(SyncCelebrityImmichAlbum::class, $bus->sent[0][0]);
        self::assertSame($sheet->getId()->toRfc4122(), $bus->sent[0][0]->celebrityId);
    }

    public function testAlbumAlreadyLinkedOrSheetWithAnotherAlbumIsLeftAlone(): void
    {
        $album = '0190a1b2-c3d4-4e5f-8a9b-0c1d2e3f4a5b';
        $sheet = new Celebrity('Emma Watson', null);
        [$handler, $bus] = $this->handler($sheet, linked: new Celebrity('Autre', null), tmdbStatus: 200);
        $handler(new ImportCelebrityFromImmichAlbum($album, null, $sheet->getId()->toRfc4122(), $this->user->getId()->toRfc4122()));
        self::assertNull($sheet->getImmichAlbumId());
        self::assertSame([], $bus->sent);

        $sheet->setImmichAlbumId('0190a1b2-c3d4-4e5f-8a9b-000000000000');
        [$handler, $bus] = $this->handler($sheet, linked: null, tmdbStatus: 200);
        $handler(new ImportCelebrityFromImmichAlbum($album, null, $sheet->getId()->toRfc4122(), $this->user->getId()->toRfc4122()));
        self::assertSame('0190a1b2-c3d4-4e5f-8a9b-000000000000', $sheet->getImmichAlbumId(), 'l’album déjà rattaché est conservé');
        self::assertSame([], $bus->sent);
    }

    public function testTmdbQuotaReachedRetriesLater(): void
    {
        $album = '0190a1b2-c3d4-4e5f-8a9b-0c1d2e3f4a5b';
        [$handler, $bus] = $this->handler(null, linked: null, tmdbStatus: 429);

        $handler(new ImportCelebrityFromImmichAlbum($album, 10990, null, $this->user->getId()->toRfc4122(), false, 2));

        self::assertCount(1, $bus->sent);
        [$retry, $stamps] = $bus->sent[0];
        self::assertInstanceOf(ImportCelebrityFromImmichAlbum::class, $retry);
        self::assertSame(3, $retry->attempt);
        self::assertSame(10990, $retry->tmdbId);
        self::assertInstanceOf(DelayStamp::class, $stamps[0]);

        $bus->sent = [];
        $handler(new ImportCelebrityFromImmichAlbum($album, 10990, null, $this->user->getId()->toRfc4122(), false, 5));
        self::assertSame([], $bus->sent, 'dernier essai : abandon journalisé');
    }

    private User $user;

    /**
     * @return array{ImportCelebrityFromImmichAlbumHandler, RecordingBus}
     */
    private function handler(?Celebrity $sheet, ?Celebrity $linked, int $tmdbStatus): array
    {
        $this->user = new User('membre@example.test');
        $user = $this->user;
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Celebrity => isset($criteria['immichAlbumId']) ? $linked : null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('find')->willReturnCallback(static fn (string $class): ?object => match ($class) {
            User::class => $user,
            Celebrity::class => $sheet,
            default => null,
        });
        $bus = new RecordingBus();
        $reader = new class implements PluginSettingsReader {
            public function get(string $pluginId, string $code): ?string
            {
                return 'apiToken' === $code ? 'jeton' : null;
            }
        };
        $translator = new Translator(new TranslationProviders([]), new RequestStack());
        $limiter = new RateLimiterFactory(['id' => 'tmdb', 'policy' => 'token_bucket', 'limit' => 40, 'rate' => ['interval' => '1 second', 'amount' => 40]], new InMemoryStorage());
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => $tmdbStatus]));
        $tmdb = new Tmdb($client, $reader, $translator, new ArrayAdapter(), $limiter, new NullLogger());
        $dir = sys_get_temp_dir();
        $files = new CelebrityFiles(new PluginStorage($dir, $dir));
        $gallery = new Gallery($em, $bus, $files, new CelebrityFolders($em, $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger());
        $importer = new CelebrityImporter($em, $tmdb, new CelebrityCatalog($tmdb), $gallery, $translator, new NullLogger());

        return [new ImportCelebrityFromImmichAlbumHandler($em, $importer, $bus, new NullLogger()), $bus];
    }
}

/** Bus de messages qui garde les messages envoyés et leurs tampons. */
final class RecordingBus implements MessageBusInterface
{
    /** @var list<array{object, list<object>}> */
    public array $sent = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->sent[] = [$message, array_values($stamps)];

        return new Envelope($message, $stamps);
    }
}
