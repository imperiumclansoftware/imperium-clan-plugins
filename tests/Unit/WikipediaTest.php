<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Settings\PluginSettingsReader;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
use Plugin\Imperium\Wikipedia\Service\WikipediaException;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/** Plugin de service imperium.wikipedia (code du paquet plugins/imperium-wikipedia, chargé pour le test). */
final class WikipediaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Plugin\\Imperium\\Wikipedia\\';
            if (str_starts_with($class, $prefix)) {
                require_once \dirname(__DIR__, 2).'/plugins/imperium-wikipedia/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
            }
        });
    }

    public function testThumbnailWidthsFollowWikimediaSteps(): void
    {
        self::assertSame(330, Wikipedia::step(320));
        self::assertSame(500, Wikipedia::step(480));
        self::assertSame(1920, Wikipedia::step(1920));
        self::assertSame(3840, Wikipedia::step(2560));
        self::assertSame(3840, Wikipedia::step(10000));
        self::assertSame(20, Wikipedia::step(1));
    }

    public function testPersonIsNormalizedFromWikidata(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;
            if (str_contains($url, 'ids=Q8927&')) {
                return self::json(['entities' => ['Q8927' => [
                    'labels' => ['fr' => ['value' => 'Marion Cotillard']],
                    'descriptions' => ['en' => ['value' => 'French actress']],
                    'sitelinks' => ['frwiki' => ['title' => 'Marion Cotillard', 'url' => 'https://fr.wikipedia.org/wiki/Marion_Cotillard']],
                    'claims' => [
                        'P569' => [self::claim(['time' => '+1975-09-30T00:00:00Z', 'precision' => 11])],
                        'P570' => [self::claim(['time' => '+1980-00-00T00:00:00Z', 'precision' => 9])],
                        'P21' => [self::claim(['id' => 'Q6581072'])],
                        'P19' => [self::claim(['id' => 'Q90'])],
                        'P27' => [self::claim(['id' => 'Q142'])],
                        'P106' => [self::claim(['id' => 'Q33999']), self::claim(['id' => 'Q177220'], 'deprecated')],
                        'P2048' => [self::claim(['amount' => '+1.69', 'unit' => 'http://www.wikidata.org/entity/Q11573'])],
                        'P2003' => [self::claim('marioncotillard')],
                        'P2002' => [self::claim('bad handle with spaces')],
                        'P7085' => [self::claim('old'), self::claim('@current', 'preferred')],
                        'P4985' => [self::claim('8293')],
                        'P345' => [self::claim('nm0182839')],
                        'P856' => [self::claim('javascript:alert(1)')],
                        'P18' => [self::claim('Marion Cotillard.jpg')],
                        'P373' => [self::claim('Marion Cotillard')],
                    ],
                ]]]);
            }

            return self::json(['entities' => [
                'Q90' => ['labels' => ['fr' => ['value' => 'Paris']]],
                'Q142' => ['labels' => ['en' => ['value' => 'France']]],
                'Q33999' => ['labels' => ['fr' => ['value' => 'acteur ou actrice']]],
                'Q6581072' => ['labels' => ['fr' => ['value' => 'féminin']]],
            ]]);
        });

        $person = $this->wikipedia($client, ['language' => 'fr', 'contact' => 'admin@example.org'])->person('Q8927');

        self::assertSame('Marion Cotillard', $person['label']);
        self::assertSame('French actress', $person['description'], 'repli sur l’anglais');
        self::assertSame('1975-09-30', $person['birthDate']);
        self::assertSame('1980', $person['deathDate'], 'précision à l’année');
        self::assertSame('female', $person['gender']);
        self::assertSame('Paris', $person['birthPlace']);
        self::assertSame(['France'], $person['citizenship']);
        self::assertSame(['acteur ou actrice'], $person['occupations'], 'rang déprécié ignoré');
        self::assertSame(169, $person['heightCm']);
        self::assertSame(['imdb' => 'nm0182839', 'tmdb' => '8293'], $person['identifiers']);
        self::assertNull($person['website'], 'seuls les liens http(s)');
        self::assertSame([
            ['platform' => 'instagram', 'handle' => 'marioncotillard', 'url' => 'https://www.instagram.com/marioncotillard/'],
            ['platform' => 'tiktok', 'handle' => 'current', 'url' => 'https://www.tiktok.com/@current'],
        ], $person['socials'], 'valeur préférée d’abord, identifiants invalides écartés');
        self::assertSame(['language' => 'fr', 'title' => 'Marion Cotillard', 'url' => 'https://fr.wikipedia.org/wiki/Marion_Cotillard'], $person['wikipedia']);
        self::assertStringStartsWith('https://www.wikidata.org/w/api.php?', $requests[0]);
        self::assertStringContainsString('maxlag=5', $requests[0]);
    }

    public function testUserAgentCarriesTheContactAndResponsesAreCached(): void
    {
        $agents = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$agents): MockResponse {
            $agents[] = self::headers($options);

            return self::json(['title' => 'Marion Cotillard', 'extract' => 'Actrice.', 'wikibase_item' => 'Q8927', 'content_urls' => ['desktop' => ['page' => 'https://fr.wikipedia.org/wiki/Marion_Cotillard']],
                'originalimage' => ['source' => 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Marion_Cotillard_(cropped).jpg']], 'https://fr.wikipedia.org/api/rest_v1/page/summary/Marion_Cotillard');
        });
        $wikipedia = $this->wikipedia($client, ['language' => 'fr', 'contact' => 'admin@example.org']);

        $summary = $wikipedia->summary('Marion Cotillard');
        $wikipedia->summary('Marion Cotillard');

        self::assertCount(1, $agents, 'réponse gardée en cache');
        self::assertStringContainsString('(imperium.wikipedia; admin@example.org)', $agents[0]);
        self::assertSame('Q8927', $summary['wikidataId']);
        self::assertSame('Marion Cotillard (cropped).jpg', $summary['image']);
    }

    public function testCommonsKeepsBitmapsAndCleansAttribution(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::json([
            'continue' => ['gcmcontinue' => 'file|abc', 'continue' => 'gcmcontinue||'],
            'query' => ['pages' => [
                ['index' => 2, 'title' => 'File:Logo.svg', 'imageinfo' => [['mime' => 'image/svg+xml']]],
                ['index' => 1, 'title' => 'File:Portrait.jpg', 'imageinfo' => [[
                    'mime' => 'image/jpeg', 'width' => 600, 'height' => 800, 'size' => 1000,
                    'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Portrait.jpg',
                    'extmetadata' => [
                        'Artist' => ['value' => '<a href="//commons.wikimedia.org/wiki/User:X">Jane &amp; John</a>'],
                        'LicenseShortName' => ['value' => 'CC BY-SA 4.0'],
                        'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by-sa/4.0'],
                    ],
                ]]],
            ]],
        ]));

        $page = $this->wikipedia($client, [])->commons('category', 'Marion Cotillard');

        self::assertCount(1, $page['items'], 'SVG écarté');
        self::assertSame('Portrait.jpg', $page['items'][0]['file']);
        self::assertSame('Jane & John', $page['items'][0]['author']);
        self::assertSame('CC BY-SA 4.0', $page['items'][0]['license']);
        self::assertNotNull($page['next']);

        // Jeton de continuation : seulement des clés de l'API, sinon refus.
        $forged = rtrim(strtr(base64_encode((string) json_encode(['action' => 'delete'])), '+/', '-_'), '=');
        $this->expectException(WikipediaException::class);
        $this->wikipedia($client, [])->commons('category', 'Marion Cotillard', 24, $forged);
    }

    public function testFileNamesAndImageUrlsAreRestricted(): void
    {
        self::assertSame('Marion Cotillard.jpg', Wikipedia::fileName('File:Marion_Cotillard.jpg'));
        foreach (['../../etc/passwd.jpg', 'Logo.svg', 'a/b.jpg', '', 'x.jpg#frag'] as $invalid) {
            try {
                Wikipedia::fileName($invalid);
                self::fail('Nom accepté : '.$invalid);
            } catch (WikipediaException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame('image/png', Wikipedia::sniff("\x89PNG\r\n\x1A\n...."));
        self::assertNull(Wikipedia::sniff('<svg xmlns="http://www.w3.org/2000/svg"/>'));

        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('x'));
        $this->expectException(WikipediaException::class);
        $this->wikipedia($client, [])->fetchImage('https://evil.example.org/a.jpg');
    }

    public function testThumbnailsAreDownloadedFromTheThumbHost(): void
    {
        $thumb = 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/Portrait.jpg/960px-Portrait.jpg?utm_source=commons.wikimedia.org';
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use ($thumb, &$requested): MockResponse {
            $requested[] = $url;

            return str_starts_with($url, 'https://commons.wikimedia.org/') ? self::json(['query' => ['pages' => [['title' => 'File:Portrait.jpg', 'imageinfo' => [[
                'mime' => 'image/jpeg', 'width' => 3000, 'height' => 4000, 'url' => 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Portrait.jpg', 'thumburl' => $thumb,
            ]]]]]]) : new MockResponse("\xFF\xD8\xFF\xE0jpeg");
        });

        $image = $this->wikipedia($client, [])->download('Portrait.jpg', 900);

        self::assertSame('image/jpeg', $image['mime']);
        self::assertSame($thumb, $requested[1]);
        self::assertStringContainsString('iiurlwidth=960', $requested[0], 'largeur arrondie à la marche standard');
    }

    public function testRefusedOriginalsFallBackToTheLargestSmallerThumbnail(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;
            if (str_starts_with($url, 'https://commons.wikimedia.org/')) {
                $thumb = str_contains($url, 'iiurlwidth=1280') ? ['thumburl' => 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/Chart.png/1280px-Chart.png'] : [];

                return self::json(['query' => ['pages' => [['title' => 'File:Chart.png', 'imageinfo' => [[
                    'mime' => 'image/png', 'width' => 1454, 'height' => 900, 'url' => 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Chart.png', ...$thumb,
                ]]]]]]);
            }

            return str_starts_with($url, 'https://upload.') ? new MockResponse('', ['http_code' => 429]) : new MockResponse("\x89PNG\r\n\x1A\n....");
        });

        $image = $this->wikipedia($client, [])->download('Chart.png');

        self::assertSame('image/png', $image['mime']);
        self::assertSame('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/Chart.png/1280px-Chart.png', end($requested));
    }

    public function testRateLimitIsReported(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('Too many requests', ['http_code' => 429]));
        try {
            $this->wikipedia($client, [])->search('Marion Cotillard');
            self::fail('Pas d’exception');
        } catch (WikipediaException $e) {
            self::assertSame(WikipediaException::RATE_LIMITED, $e->kind);
        }
    }

    /** @param array<mixed> $data */
    private static function json(array $data, string $url = 'https://www.wikidata.org/w/api.php'): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => 200, 'url' => $url]);
    }

    /** @return array<string, mixed> */
    private static function claim(mixed $value, string $rank = 'normal'): array
    {
        return ['rank' => $rank, 'mainsnak' => ['datavalue' => ['value' => $value]]];
    }

    /** @param array<string, string|int|bool> $settings */
    private function wikipedia(MockHttpClient $client, array $settings): Wikipedia
    {
        $reader = new class($settings) implements PluginSettingsReader {
            /** @param array<string, string|int|bool> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $pluginId, string $code): string|int|bool|null
            {
                return $this->values[$code] ?? null;
            }
        };
        $limiter = new RateLimiterFactory(['id' => 'wikimedia', 'policy' => 'token_bucket', 'limit' => 20, 'rate' => ['interval' => '1 second', 'amount' => 10]], new InMemoryStorage());

        return new Wikipedia($client, $reader, new Translator(new TranslationProviders([]), new RequestStack()), new ArrayAdapter(), $limiter, new NullLogger());
    }

    /**
     * En-têtes d'une requête simulée, une ligne par en-tête.
     *
     * @param array<mixed> $options
     */
    private static function headers(array $options): string
    {
        $headers = $options['headers'] ?? [];

        return implode("\n", array_filter(\is_array($headers) ? $headers : [], \is_string(...)));
    }
}
