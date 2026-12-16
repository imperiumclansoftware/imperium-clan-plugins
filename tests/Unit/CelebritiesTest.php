<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Settings\PluginSettingsReader;
use App\Plugin\Storage\PluginStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Celebrities\Controller\SheetController;
use Plugin\Imperium\Celebrities\Dto\CelebrityInput;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityImage;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Plugin\Imperium\Celebrities\MessageHandler\SyncCelebrityImmichAlbumHandler;
use Plugin\Imperium\Celebrities\Service\CelebrityCatalog;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\CelebrityFolders;
use Plugin\Imperium\Celebrities\Service\CelebrityImporter;
use Plugin\Imperium\Celebrities\Service\Clean;
use Plugin\Imperium\Celebrities\Service\Duplicates;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Celebrities\Service\Statistics;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
use Psr\Log\AbstractLogger;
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
use Symfony\Component\Uid\Uuid;

/** Plugin de fonctionnalité imperium.celebrities, qui dépend du plugin de service imperium.tmdb. */
final class CelebritiesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (['Plugin\\Imperium\\Tmdb\\' => 'imperium-tmdb', 'Plugin\\Imperium\\Celebrities\\' => 'imperium-celebrities', 'Plugin\\Imperium\\Wikipedia\\' => 'imperium-wikipedia', 'Plugin\\Imperium\\Immich\\' => 'imperium-immich'] as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    require_once \dirname(__DIR__, 2).'/plugins/'.$dir.'/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
                }
            }
        });
    }

    public function testManifestDeclaresTheTmdbDependency(): void
    {
        $root = \dirname(__DIR__, 2).'/plugins';
        $celebrities = PluginManifest::fromFile($root.'/imperium-celebrities/plugin.json');
        $tmdb = PluginManifest::fromFile($root.'/imperium-tmdb/plugin.json');

        self::assertSame(['imperium.tmdb' => '^1.2'], $celebrities->dependencies);
        self::assertTrue(\Composer\Semver\Semver::satisfies($tmdb->version, $celebrities->dependencies['imperium.tmdb']), 'la version livrée de TMDB satisfait la contrainte');
    }

    public function testOptionalDependenciesAreSatisfiedByTheShippedPlugins(): void
    {
        $root = \dirname(__DIR__, 2).'/plugins';
        $celebrities = PluginManifest::fromFile($root.'/imperium-celebrities/plugin.json');

        self::assertSame(['imperium.downloader', 'imperium.immich', 'imperium.media', 'imperium.ninjas', 'imperium.openverse', 'imperium.wikipedia'], array_keys($celebrities->optionalDependencies));
        foreach ($celebrities->optionalDependencies as $id => $constraint) {
            $shipped = PluginManifest::fromFile($root.'/'.str_replace('.', '-', $id).'/plugin.json');
            self::assertTrue(\Composer\Semver\Semver::satisfies($shipped->version, $constraint), $id.' '.$shipped->version.' satisfait '.$constraint);
        }
    }

    public function testEditedFieldsAreLockedAgainstSourceUpdates(): void
    {
        $celebrity = new Celebrity('Marion Cotillard', null);
        $celebrity->sync(['biography' => 'TMDB', 'biographySource' => 'tmdb', 'heightCm' => 169, 'tmdbId' => 8293]);
        self::assertSame('TMDB', $celebrity->getBiography());
        self::assertSame('tmdb', $celebrity->getBiographySource());
        self::assertNull($celebrity->getTmdbId(), 'les identifiants ne passent pas par sync()');

        $celebrity->edit(['biography' => 'Écrite à la main', 'heightCm' => 169, 'name' => 'Marion Cotillard']);
        self::assertSame(['biography'], $celebrity->getLockedFields(), 'seuls les champs changés sont verrouillés');
        self::assertSame('manual', $celebrity->getBiographySource());

        $celebrity->sync(['biography' => 'Wikipédia', 'biographySource' => 'wikipedia', 'heightCm' => 170, 'name' => 'MARION COTILLARD']);
        self::assertSame('Écrite à la main', $celebrity->getBiography());
        self::assertSame(170, $celebrity->getHeightCm());
        self::assertSame('marion cotillard', $celebrity->getSortName());

        $celebrity->unlock(Celebrity::EDITABLE);
        $celebrity->sync(['biography' => 'Wikipédia', 'biographySource' => 'wikipedia']);
        self::assertSame('wikipedia', $celebrity->getBiographySource());
    }

    public function testUnchangedValuesAreNotLocked(): void
    {
        // Fortune stockée en bigint (chaîne) : la même valeur renvoyée par le formulaire ne verrouille rien.
        $celebrity = new Celebrity('Cate Blanchett', null);
        $socials = [['platform' => 'instagram', 'handle' => 'exemple', 'url' => 'https://www.instagram.com/exemple/', 'source' => 'tmdb']];
        $celebrity->sync(['netWorthUsd' => 95000000, 'occupations' => ['actrice'], 'socials' => $socials]);

        $celebrity->edit(['netWorthUsd' => 95000000, 'occupations' => ['actrice'], 'socials' => $socials, 'birthPlace' => 'Melbourne']);

        self::assertSame(['birthPlace'], $celebrity->getLockedFields());
        self::assertSame(95000000, $celebrity->getNetWorthUsd());
    }

    public function testRateLimitedCopiesAreRetriedLater(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<Envelope> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->sent[] = new Envelope($message, $stamps);
            }
        };
        $wikipedia = new Wikipedia(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 429])),
            new class implements PluginSettingsReader {
                public function get(string $pluginId, string $code): string|int|bool|null
                {
                    return null;
                }
            },
            new Translator(new TranslationProviders([]), new RequestStack()),
            new ArrayAdapter(),
            new RateLimiterFactory(['id' => 'wikimedia', 'policy' => 'token_bucket', 'limit' => 20, 'rate' => ['interval' => '1 second', 'amount' => 10]], new InMemoryStorage()),
            new NullLogger(),
        );
        $dir = sys_get_temp_dir();
        $gallery = new Gallery($this->createStub(EntityManagerInterface::class), $bus, $files = new CelebrityFiles(new PluginStorage($dir, $dir)), new CelebrityFolders($this->createStub(EntityManagerInterface::class), $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger(), $wikipedia);
        $image = new CelebrityImage(new Celebrity('Cate Blanchett', null), CelebrityImage::WIKIMEDIA, 'Cate Blanchett.jpg', null);

        $gallery->process($image);
        self::assertSame(CelebrityImage::PENDING, $image->getStatus(), 'refus pour excès de requêtes : nouvelle tentative');
        self::assertCount(1, $bus->sent);
        $message = $bus->sent[0]->getMessage();
        self::assertInstanceOf(ImportCelebrityImage::class, $message);
        self::assertSame(1, $message->attempt);
        self::assertSame(15000, $bus->sent[0]->last(DelayStamp::class)?->getDelay());

        $gallery->process($image, 4);
        self::assertSame(CelebrityImage::FAILED, $image->getStatus(), 'au-delà de 4 tentatives : échec');
        self::assertCount(1, $bus->sent);
    }

    public function testWholeImmichAlbumIsImportedAndUpdatedPhotosAreCopiedAgain(): void
    {
        $id = static fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
        $asset = static fn (int $n, string $checksum): array => ['id' => $id($n), 'type' => 'IMAGE', 'originalFileName' => 'IMG_'.$n.'.jpg', 'checksum' => $checksum, 'fileModifiedAt' => '2024-05-02T08:00:00Z'];
        $revision = static fn (string $checksum): string => hash('xxh128', $checksum.'|2024-05-02T08:00:00Z|');
        $immich = new Immich(
            new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode(['assets' => ['items' => [
                $asset(1, 'modifiee'), $asset(2, 'identique'), $asset(3, 'nouvelle'), $asset(4, 'en-echec'), $asset(5, 'ancienne'),
            ], 'nextPage' => null]]), ['http_code' => 200])),
            new class implements PluginSettingsReader {
                public function get(string $pluginId, string $code): ?string
                {
                    return ['url' => 'https://photos.example.org', 'apiKey' => 'cle'][$code] ?? null;
                }
            },
            new NullLogger(),
        );
        $celebrity = new Celebrity('Emily Ratajkowski', null);
        $celebrity->setImmichAlbumId($id(99));
        $image = static function (int $n, ?string $stored, bool $failed = false) use ($celebrity, $id): CelebrityImage {
            $image = new CelebrityImage($celebrity, CelebrityImage::IMMICH, $id($n), null);
            $failed ? $image->fail('indisponible') : $image->ready('f'.$n.'.jpg', null, 'image/jpeg', 10, 10, 100, str_repeat('a', 64));
            $image->setSourceRevision($stored);

            return $image;
        };
        $known = [$image(1, $revision('avant')), $image(2, $revision('identique')), $image(4, null, true), $image(5, null)];
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => array_values(array_filter(
            $known, static fn (CelebrityImage $i): bool => \in_array($i->getSourceRef(), (array) $criteria['sourceRef'], true),
        )));
        $repository->method('count')->willReturn(\count($known));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $bus = new class implements MessageBusInterface {
            /** @var list<Envelope> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->sent[] = new Envelope($message, $stamps);
            }
        };
        $dir = sys_get_temp_dir();
        $gallery = new Gallery($em, $bus, $files = new CelebrityFiles(new PluginStorage($dir, $dir)), new CelebrityFolders($em, $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger(), null, $immich);

        $result = $gallery->syncImmichAlbum($celebrity, null);

        self::assertCount(1, $result['created'], 'photo absente de la galerie : ajoutée');
        self::assertSame($id(3), $result['created'][0]->getSourceRef());
        self::assertSame(2, $result['updated'], 'révision changée dans Immich et copie en échec : recopiées');
        self::assertSame(2, $result['unchanged']);
        self::assertSame(0, $result['full']);
        self::assertSame(CelebrityImage::PENDING, $known[0]->getStatus());
        self::assertSame(CelebrityImage::READY, $known[1]->getStatus());
        self::assertSame($revision('ancienne'), $known[3]->getSourceRevision(), 'importée avant le suivi des révisions : référence posée sans recopie');
        self::assertSame(CelebrityImage::READY, $known[3]->getStatus());
        self::assertCount(3, $bus->sent);
    }

    public function testSamePhotoInAnotherSizeHasANearFingerprint(): void
    {
        $png = static function (int $width, int $height, bool $mirror): string {
            $image = imagecreatetruecolor(max(1, $width), max(1, $height));
            for ($x = 0; $x < $width; ++$x) {
                $level = max(0, min(255, (int) (255 * ($mirror ? $width - 1 - $x : $x) / ($width - 1))));
                $color = imagecolorallocate($image, $level, max(0, min(255, (int) (127 + 120 * sin($x / $width * 6)))), 255 - $level);
                imageline($image, $x, 0, $x, $height - 1, (int) $color);
            }
            imagefilledellipse($image, (int) ($width * 0.3), (int) ($height * 0.6), (int) ($width / 3), (int) ($height / 3), (int) imagecolorallocate($image, 250, 250, 250));
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        };
        $big = Duplicates::fingerprint($png(800, 600, false));
        $small = Duplicates::fingerprint($png(200, 150, false));
        $other = Duplicates::fingerprint($png(800, 600, true));

        self::assertNotNull($big);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $big);
        self::assertLessThanOrEqual(Duplicates::MAX_DISTANCE, Duplicates::distance($big, (string) $small), 'même photo, autre taille');
        self::assertGreaterThan(Duplicates::MAX_DISTANCE, Duplicates::distance($big, (string) $other), 'autre photo');
        self::assertNull(Duplicates::fingerprint('pas une image'));
    }

    public function testDuplicatesKeepThePortraitThenTheLargestImage(): void
    {
        $celebrity = new Celebrity('Cate Blanchett', null);
        $image = static function (string $fingerprint, int $width, ?string $caption = null) use ($celebrity): CelebrityImage {
            $image = new CelebrityImage($celebrity, CelebrityImage::TMDB, '/'.bin2hex(random_bytes(4)).'.jpg', null);
            $image->ready('f.jpg', null, 'image/jpeg', $width, $width, 100, str_repeat('a', 64));
            $image->setFingerprint($fingerprint);
            $image->setCaption($caption);

            return $image;
        };
        $small = $image('f0f0f0f0f0f0f0f0', 300, 'Festival de Cannes');
        $large = $image('f0f0f0f0f0f0f0f1', 1200);
        $alone = $image('0f0f0f0f0f0f0f0f', 800);
        $portrait = $image('aaaaaaaaaaaaaaaa', 200);
        $copy = $image('aaaaaaaaaaaaaaab', 2000);
        $celebrity->setPortrait($portrait->getId());
        $refused = new CelebrityImage($celebrity, CelebrityImage::IMMICH, '00000000-0000-4000-8000-000000000001', null);
        $refused->fail('Cette image est déjà dans la galerie.');
        $images = [$small, $large, $alone, $portrait, $copy, $refused];
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($images);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $dir = sys_get_temp_dir();
        $files = new CelebrityFiles(new PluginStorage($dir, $dir));
        $gallery = new Gallery($em, $this->createStub(MessageBusInterface::class), $files, new CelebrityFolders($em, $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger());

        $scan = (new Duplicates($em, $files, $gallery))->scan($celebrity);

        self::assertCount(2, $scan['groups']);
        self::assertSame($large, $scan['groups'][0]['keep'], 'la plus grande');
        self::assertSame([$small], $scan['groups'][0]['remove']);
        self::assertSame($portrait, $scan['groups'][1]['keep'], 'le portrait, même plus petit');
        self::assertSame([$copy], $scan['groups'][1]['remove']);
        self::assertSame([$refused], $scan['failed']);
        self::assertSame(0, $scan['pending']);

        $result = (new Duplicates($em, $files, $gallery))->remove($celebrity, [$small->getId()->toRfc4122(), $large->getId()->toRfc4122(), $alone->getId()->toRfc4122()]);
        self::assertSame(['removed' => 1, 'skipped' => 2], $result, 'seuls les doublons désignés par l’analyse');
        self::assertSame('Festival de Cannes', $large->getCaption(), 'légende reprise par l’image conservée');
    }

    public function testDuplicateScanIsSlicedAndSkipsUnreadableImages(): void
    {
        $celebrity = new Celebrity('Cate Blanchett', null);
        $images = [];
        foreach ([1, 2, 3] as $n) {
            $image = new CelebrityImage($celebrity, CelebrityImage::TMDB, '/missing'.$n.'.jpg', null);
            $image->ready('absent'.$n.'.jpg', null, 'image/jpeg', 100, 100, 100, str_repeat('a', 64));
            $images[] = $image;
        }
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($images);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $dir = sys_get_temp_dir();
        $files = new CelebrityFiles(new PluginStorage($dir, $dir));
        $gallery = new Gallery($em, $this->createStub(MessageBusInterface::class), $files, new CelebrityFolders($em, $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger());
        $duplicates = new Duplicates($em, $files, $gallery);

        self::assertSame(3, $duplicates->scan($celebrity, 0.0)['pending'], 'budget écoulé : rien n’est calculé, tout reste à analyser');
        self::assertNull($images[0]->getFingerprint());

        $scan = $duplicates->scan($celebrity);
        self::assertSame(0, $scan['pending']);
        self::assertSame([], $scan['groups'], 'les images illisibles ne sont jamais rapprochées');
        self::assertSame(Duplicates::UNREADABLE, $images[0]->getFingerprint(), 'marquée : pas recalculée à chaque analyse');
    }

    public function testAlbumImportJobStopsQuietlyWhenItCannotRun(): void
    {
        $celebrity = new Celebrity('Cate Blanchett', null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(static fn (string $class): ?object => Celebrity::class === $class ? $celebrity : null);
        $dir = sys_get_temp_dir();
        $files = new CelebrityFiles(new PluginStorage($dir, $dir));
        $gallery = new Gallery($em, $this->createStub(MessageBusInterface::class), $files, new CelebrityFolders($em, $files), new TmdbImages(new MockHttpClient(), new NullLogger(), $dir), new NullLogger());
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $handler = new SyncCelebrityImmichAlbumHandler($em, $gallery, $logger);

        $handler(new SyncCelebrityImmichAlbum('pas-un-uuid', 'pas-un-uuid'));
        self::assertSame([], $logger->warnings, 'message invalide ignoré');

        // Fiche trouvée, mais plugin Immich absent : l'import s'arrête, journalisé, sans exception (pas de nouvelle tentative).
        $handler(new SyncCelebrityImmichAlbum($celebrity->getId()->toRfc4122(), Uuid::v7()->toRfc4122()));
        self::assertCount(1, $logger->warnings);
    }

    public function testSocialNetworksAreDeduplicatedAndChecked(): void
    {
        $socials = CelebrityImporter::socials([
            ['platform' => 'instagram', 'handle' => 'marioncotillard', 'url' => 'https://www.instagram.com/marioncotillard/', 'source' => 'tmdb'],
            ['platform' => 'instagram', 'handle' => '@MarionCotillard', 'url' => 'https://www.instagram.com/MarionCotillard/', 'source' => 'wikidata'],
            ['platform' => 'x', 'handle' => 'x', 'url' => 'javascript:alert(1)', 'source' => 'manual'],
        ]);

        self::assertSame([['platform' => 'instagram', 'handle' => 'marioncotillard', 'url' => 'https://www.instagram.com/marioncotillard/', 'source' => 'tmdb']], $socials);
    }

    public function testManualInputIsCleaned(): void
    {
        $input = new CelebrityInput();
        $input->name = "  Marion\x07 Cotillard ";
        $input->biography = "Ligne 1\nLigne 2\x00";
        $input->occupations = ['Actrice', ' Actrice ', 'Chanteuse'];
        $input->website = 'javascript:alert(1)';
        $input->socials = [['platform' => 'instagram', 'handle' => '@marioncotillard', 'url' => 'https://www.instagram.com/marioncotillard/']];

        $values = $input->values();

        self::assertSame('Marion Cotillard', $values['name']);
        self::assertSame("Ligne 1\nLigne 2", $values['biography']);
        self::assertSame(['Actrice', 'Chanteuse'], $values['occupations']);
        self::assertNull($values['website']);
        self::assertSame([['platform' => 'instagram', 'handle' => 'marioncotillard', 'url' => 'https://www.instagram.com/marioncotillard/', 'source' => 'manual']], $values['socials']);
        self::assertSame('1975-09', Clean::date('1975-09'));
        self::assertNull(Clean::date('30/09/1975'));
    }

    public function testGalleryReferencesAndFilesAreChecked(): void
    {
        self::assertTrue(Gallery::validRef(CelebrityImage::TMDB, '/4D0PpNI0kmP58hgrwGC3wCjxhnm.jpg'));
        self::assertFalse(Gallery::validRef(CelebrityImage::TMDB, '../../etc/passwd.jpg'));
        self::assertTrue(Gallery::validRef(CelebrityImage::WIKIMEDIA, 'Marion Cotillard Cannes 2017.jpg'));
        self::assertFalse(Gallery::validRef(CelebrityImage::WIKIMEDIA, "a|b\n"));
        self::assertTrue(Gallery::validRef(CelebrityImage::IMMICH, '0b3e9a7c-1d2e-4f5a-8b6c-7d8e9f0a1b2c'));
        self::assertFalse(Gallery::validRef(CelebrityImage::IMMICH, '../albums'));
        self::assertTrue(Gallery::validRef(CelebrityImage::DOWNLOADER, '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b/0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'));
        self::assertFalse(Gallery::validRef(CelebrityImage::DOWNLOADER, '../../x/y'));
        self::assertFalse(Gallery::validRef(CelebrityImage::UPLOAD, 'anything'), 'les envois ne passent pas par la file');

        self::assertSame('image/jpeg', CelebrityFiles::sniff("\xFF\xD8\xFF\xE0rest"));
        self::assertSame('image/png', CelebrityFiles::sniff("\x89PNG\r\n\x1A\nrest"));
        self::assertSame('image/webp', CelebrityFiles::sniff('RIFF1234WEBPVP8 '));
        self::assertNull(CelebrityFiles::sniff('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        self::assertNull(CelebrityFiles::sniff('GIF89a'));
    }

    public function testPersonIsReducedAndValidated(): void
    {
        $person = [
            'id' => 6384, 'name' => 'Keanu Reeves', 'known_for_department' => 'Acting', 'profile_path' => '/4D0PpNI0kmP58hgrwGC3wCjxhnm.jpg',
            'biography' => "Ligne 1\nLigne 2\x07", 'birthday' => '1964-09-02', 'deathday' => null, 'place_of_birth' => 'Beirut, Lebanon',
            'also_known_as' => ['Киану Ривз', 42], 'external_ids' => ['imdb_id' => 'nm0000206'],
            'images' => ['profiles' => [['file_path' => '/4D0PpNI0kmP58hgrwGC3wCjxhnm.jpg'], ['file_path' => '../../etc/passwd.jpg']]],
            'combined_credits' => [
                'cast' => [
                    ['id' => 603, 'media_type' => 'movie', 'title' => 'The Matrix', 'character' => 'Neo', 'release_date' => '1999-03-31', 'poster_path' => '/f89U3ADr1oiB1s9GkdPOEpXUk5H.jpg', 'vote_average' => 8.2, 'vote_count' => 25000],
                    ['id' => 1, 'media_type' => 'movie', 'title' => 'Projet annoncé', 'character' => 'X', 'release_date' => ''],
                    ['id' => 245891, 'media_type' => 'movie', 'title' => 'John Wick', 'character' => 'John Wick', 'release_date' => '2014-10-22', 'poster_path' => 'javascript:alert(1)'],
                    ['id' => 9, 'media_type' => 'person', 'name' => 'Ignoré'],
                ],
                'crew' => [['id' => 603, 'media_type' => 'movie', 'title' => 'The Matrix', 'job' => 'Stunts', 'release_date' => '1999-03-31']],
            ],
        ];
        $catalog = new CelebrityCatalog($this->tmdb(new MockHttpClient(new MockResponse((string) json_encode($person), ['http_code' => 200]))));

        $detail = $catalog->person(6384);

        self::assertSame('Keanu Reeves', $detail['name']);
        self::assertSame("Ligne 1\nLigne 2", $detail['biography']);
        self::assertSame('nm0000206', $detail['imdbId']);
        self::assertSame(['Киану Ривз'], $detail['alsoKnownAs']);
        self::assertSame(['/4D0PpNI0kmP58hgrwGC3wCjxhnm.jpg'], $detail['photos']);
        self::assertSame(['Projet annoncé', 'John Wick', 'The Matrix'], array_column($detail['credits'], 'title'));
        self::assertSame(['Neo', 'Stunts'], $detail['credits'][2]['roles'], 'rôle et poste fusionnés pour une même œuvre');
        self::assertNull($detail['credits'][1]['posterPath'], 'chemin d’image non conforme écarté');
    }

    public function testPopularPeopleComeFromTheTmdbService(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse((string) json_encode(['page' => 1, 'total_pages' => 9000, 'results' => [
                ['id' => 6384, 'name' => 'Keanu Reeves', 'known_for_department' => 'Acting', 'known_for' => [['title' => 'The Matrix'], ['name' => 'Swedish Dicks']]],
                ['id' => 0, 'name' => 'Sans identifiant'],
            ]]), ['http_code' => 200]);
        });

        $page = (new CelebrityCatalog($this->tmdb($client)))->popular(2);

        self::assertStringContainsString('/3/person/popular?', $urls[0]);
        self::assertSame(500, $page['totalPages']);
        self::assertSame([['id' => 6384, 'name' => 'Keanu Reeves', 'profilePath' => null, 'department' => 'Acting', 'knownFor' => ['The Matrix', 'Swedish Dicks']]], $page['results']);
    }

    private function tmdb(MockHttpClient $client): Tmdb
    {
        $reader = new class(['apiToken' => 'jeton', 'includeAdult' => false]) implements PluginSettingsReader {
            /** @param array<string, string|int|bool> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $pluginId, string $code): string|int|bool|null
            {
                return $this->values[$code] ?? null;
            }
        };
        $limiter = new RateLimiterFactory(['id' => 'tmdb', 'policy' => 'token_bucket', 'limit' => 40, 'rate' => ['interval' => '1 second', 'amount' => 40]], new InMemoryStorage());

        return new Tmdb($client, $reader, new Translator(new TranslationProviders([]), new RequestStack()), new ArrayAdapter(), $limiter, new NullLogger());
    }

    public function testNextBirthdayForTheDashboardWidget(): void
    {
        $today = new \DateTimeImmutable('2026-12-14');
        self::assertSame(['date' => '2026-12-14', 'age' => 30, 'days' => 0], SheetController::nextBirthday('1996-12-14', $today));
        self::assertSame(['date' => '2027-01-03', 'age' => 31, 'days' => 20], SheetController::nextBirthday('1996-01-03', $today));
        self::assertSame(['date' => '2027-02-28', 'age' => 31, 'days' => 76], SheetController::nextBirthday('1996-02-29', $today), 'Un 29 février est fêté le 28 les années non bissextiles.');
        self::assertSame(['date' => '2028-02-29', 'age' => 32, 'days' => 77], SheetController::nextBirthday('1996-02-29', new \DateTimeImmutable('2027-12-14')));
        self::assertNull(SheetController::nextBirthday('1996', $today), 'Date incomplète : pas d\'anniversaire.');
        self::assertNull(SheetController::nextBirthday('1996-02-30', $today));
        self::assertNull(SheetController::nextBirthday('2030-05-01', $today), 'Naissance dans le futur.');
    }

    public function testBirthdayInTheCurrentWeek(): void
    {
        $thursday = new \DateTimeImmutable('2026-12-17'); // semaine du lundi 14 au dimanche 20 décembre 2026
        self::assertSame(['date' => '2026-12-14', 'age' => 30, 'days' => -3], SheetController::birthdayInWeek('1996-12-14', $thursday), 'Jour déjà passé de la semaine.');
        self::assertSame(['date' => '2026-12-20', 'age' => 46, 'days' => 3], SheetController::birthdayInWeek('1980-12-20', $thursday));
        self::assertNull(SheetController::birthdayInWeek('1980-12-21', $thursday), 'Lundi suivant : hors semaine.');
        self::assertNull(SheetController::birthdayInWeek('1980-12', $thursday));
        $wednesday = new \DateTimeImmutable('2026-12-30'); // semaine du 28 décembre 2026 au 3 janvier 2027
        self::assertSame(['date' => '2027-01-02', 'age' => 37, 'days' => 3], SheetController::birthdayInWeek('1990-01-02', $wednesday), 'Semaine à cheval sur deux années.');
        self::assertSame(['date' => '2026-12-28', 'age' => 36, 'days' => -2], SheetController::birthdayInWeek('1990-12-28', $wednesday));
        self::assertSame(['date' => '2027-02-28', 'age' => 31, 'days' => 0], SheetController::birthdayInWeek('1996-02-29', new \DateTimeImmutable('2027-02-28')), '29 février fêté le 28.');
        self::assertSame(['date' => '2028-02-29', 'age' => 32, 'days' => 0], SheetController::birthdayInWeek('1996-02-29', new \DateTimeImmutable('2028-02-29')));
        self::assertSame(['date' => '2028-02-29', 'age' => 32, 'days' => -5], SheetController::birthdayInWeek('1996-02-29', new \DateTimeImmutable('2028-03-05')), 'Année bissextile : fêté le 29, pas le 28.');
    }

    /**
     * @param list<string> $nationalities
     *
     * @return array{name: string, gender: ?string, birthDate: ?string, deathDate: ?string, heightCm: ?int, nationalities: list<string>, occupations: list<string>, department: ?string, netWorthUsd: ?string, portraitId: mixed, biography: ?string, socials: array<mixed>}
     */
    private static function person(string $name, ?string $gender = null, ?string $birthDate = null, ?string $deathDate = null, ?int $heightCm = null, array $nationalities = [], ?string $netWorth = null): array
    {
        return ['name' => $name, 'gender' => $gender, 'birthDate' => $birthDate, 'deathDate' => $deathDate, 'heightCm' => $heightCm, 'nationalities' => $nationalities, 'occupations' => [], 'department' => null, 'netWorthUsd' => $netWorth, 'portraitId' => null, 'biography' => null, 'socials' => []];
    }

    public function testAgePyramidCountsTheLivingByTenYearBracketAndGender(): void
    {
        $today = new \DateTimeImmutable('2026-12-16');
        $people = [
            self::person('A', 'female', '1990-12-17'), // 35 ans (anniversaire demain)
            self::person('B', 'female', '1990-12-16'), // 36 ans
            self::person('C', 'male', '1930-01-01'),   // 96 ans → 90+
            self::person('D', 'male', '1950-01-01', '2020-01-01'), // décédé : ignoré
            self::person('E', 'male', '1990'),         // date incomplète : ignorée
        ];
        $chart = Statistics::compute('ages', $people, $today);

        self::assertSame(3, $chart['total']);
        self::assertSame('90+', $chart['labels'][0]);
        self::assertSame('0–9', $chart['labels'][9]);
        self::assertSame(['male', 'female'], array_column($chart['series'], 'key'), 'Série « other » omise quand elle est vide.');
        self::assertSame(1, $chart['series'][0]['values'][0]);
        self::assertSame(2, $chart['series'][1]['values'][6], 'Tranche 30–39.');
        self::assertSame(35, Statistics::age('1990-12-17', null, $today));
        self::assertSame(70, Statistics::age('1950-01-01', '2020-01-01', $today), 'Âge au décès.');
    }

    public function testHeightsNationalitiesAndNetWorthRankings(): void
    {
        $today = new \DateTimeImmutable('2026-12-16');
        $people = [
            self::person('A', 'female', null, null, 163, ['France', 'États-Unis'], '5000000'),
            self::person('B', 'female', null, null, 169, ['États-Unis', 'États-Unis'], '9000000'),
            self::person('C', 'nonbinary', null, null, 181, ['Canada']),
        ];

        $heights = Statistics::compute('heights', $people, $today);
        self::assertSame(['160–164', '165–169', '170–174', '175–179', '180–184'], $heights['labels']);
        self::assertSame(['male', 'female', 'other'], array_column($heights['series'], 'key'), 'Mêmes couleurs que la pyramide.');
        self::assertSame([1, 1, 0, 0, 0], $heights['series'][1]['values']);
        self::assertSame(['female', 'nonbinary'], Statistics::compute('genders', $people, $today)['labels'], 'Ordre fixe des genres.');
        self::assertSame(3, $heights['total']);

        $nationalities = Statistics::compute('nationalities', $people, $today);
        self::assertSame(['États-Unis', 'Canada', 'France'], $nationalities['labels'], 'Décroissant, puis alphabétique ; une personne compte une fois.');
        self::assertSame([2, 1, 1], $nationalities['series'][0]['values']);

        $worth = Statistics::compute('net-worth', $people, $today);
        self::assertSame(['B', 'A'], $worth['labels']);
        self::assertSame([9000000, 5000000], $worth['series'][0]['values']);

        $summary = Statistics::summary($people, $today, 7);
        self::assertSame(['female' => 166.0, 'male' => null], $summary['averageHeight']);
        self::assertSame(3, $summary['nationalities']);
        self::assertSame(['female' => 2, 'male' => 0, 'other' => 1], $summary['genders']);
    }
}
