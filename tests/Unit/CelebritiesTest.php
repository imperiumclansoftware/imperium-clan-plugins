<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Settings\PluginSettingsReader;
use App\Plugin\Storage\PluginStorage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Celebrities\Controller\SheetController;
use Plugin\Imperium\Celebrities\Dto\CelebrityInput;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityImage;
use Plugin\Imperium\Celebrities\Service\CelebrityCatalog;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\CelebrityFolders;
use Plugin\Imperium\Celebrities\Service\CelebrityImporter;
use Plugin\Imperium\Celebrities\Service\Clean;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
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

/** Plugin de fonctionnalité imperium.celebrities, qui dépend du plugin de service imperium.tmdb. */
final class CelebritiesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (['Plugin\\Imperium\\Tmdb\\' => 'imperium-tmdb', 'Plugin\\Imperium\\Celebrities\\' => 'imperium-celebrities', 'Plugin\\Imperium\\Wikipedia\\' => 'imperium-wikipedia'] as $prefix => $dir) {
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

        self::assertSame(['imperium.downloader', 'imperium.immich', 'imperium.media', 'imperium.ninjas', 'imperium.wikipedia'], array_keys($celebrities->optionalDependencies));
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
}
