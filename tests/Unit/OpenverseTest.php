<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Plugin\Settings\PluginSettingsReader;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Openverse\Service\Openverse;
use Plugin\Imperium\Openverse\Service\OpenverseException;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/** Plugin de service imperium.openverse (code du paquet plugins/imperium-openverse, chargé pour le test). */
final class OpenverseTest extends TestCase
{
    private const string ID = '8711b855-adab-43c8-9a69-ad4ddd9e1516';
    private const string ID2 = '1c2d3e4f-0000-4000-8000-0123456789ab';

    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (['Plugin\\Imperium\\Openverse\\' => 'imperium-openverse', 'Plugin\\Imperium\\Celebrities\\' => 'imperium-celebrities'] as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    require_once \dirname(__DIR__, 2).'/plugins/'.$dir.'/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
                }
            }
        });
    }

    public function testSearchFiltersByTheChosenLicensesAndNormalizesResults(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse((string) json_encode(['result_count' => 240, 'page_count' => 40, 'page_size' => 20, 'page' => 2, 'results' => [
                ['id' => self::ID, 'title' => "Portrait\u{0007} au festival", 'creator' => 'Gage Skidmore', 'creator_url' => 'https://www.flickr.com/photos/gageskidmore', 'license' => 'by-sa', 'license_version' => '2.0',
                    'license_url' => 'https://creativecommons.org/licenses/by-sa/2.0/', 'foreign_landing_url' => 'javascript:alert(1)', 'provider' => 'flickr', 'source' => 'flickr', 'width' => 1024, 'height' => 819, 'mature' => false],
                ['id' => self::ID2, 'title' => null, 'license' => 'pdm', 'license_version' => '1.0'],
                ['id' => 'pas-un-uuid', 'license' => 'by'],
                ['id' => self::ID2, 'license' => '<script>'],
            ]]), ['http_code' => 200]);
        });

        $page = $this->openverse($client, ['licenses' => 'commercial'])->search('  Cate Blanchett ', 2);

        self::assertCount(2, $page['items'], 'identifiants et licences invalides écartés');
        self::assertSame(12, $page['pageCount'], 'au plus 12 pages sans compte');
        self::assertSame(240, $page['total']);
        $first = $page['items'][0];
        self::assertSame('CC BY-SA 2.0', $first['license']);
        self::assertSame('Portrait au festival', $first['title'], 'caractères de contrôle retirés');
        self::assertNull($first['pageUrl'], 'lien non https écarté');
        self::assertSame('https://www.flickr.com/photos/gageskidmore', $first['creatorUrl']);
        self::assertSame('Domaine public', $page['items'][1]['license']);

        self::assertCount(1, $urls);
        self::assertStringStartsWith('https://api.openverse.org/v1/images/?', $urls[0]);
        parse_str((string) parse_url($urls[0], \PHP_URL_QUERY), $query);
        self::assertSame(['category' => 'photograph', 'license_type' => 'commercial', 'mature' => 'false', 'page' => '2', 'page_size' => '20', 'q' => 'Cate Blanchett'], $query);
    }

    public function testDownloadUsesTheFullSizeProxyOfOpenverseAndChecksTheContent(): void
    {
        $urls = [];
        $accept = '';
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$urls, &$accept): MockResponse {
            $urls[] = $url;
            if (str_contains($url, '/thumb/')) {
                $accept = (string) json_encode($options['headers'] ?? [], JSON_UNESCAPED_SLASHES);
            }

            return str_contains($url, '/thumb/')
                ? new MockResponse("\xFF\xD8\xFF\xE0jpeg", ['http_code' => 200])
                : new MockResponse((string) json_encode(['id' => self::ID, 'license' => 'cc0', 'license_version' => '1.0', 'creator' => 'Musée', 'mature' => false]), ['http_code' => 200]);
        });

        $image = $this->openverse($client)->download(self::ID);

        self::assertSame('image/jpeg', $image['mime']);
        self::assertSame('CC0 1.0', $image['info']['license']);
        self::assertSame('Musée', $image['info']['creator']);
        self::assertSame('https://api.openverse.org/v1/images/'.self::ID.'/', $urls[0]);
        self::assertSame('https://api.openverse.org/v1/images/'.self::ID.'/thumb/?full_size=true&compressed=false', $urls[1], 'image servie par Openverse, jamais par l’hébergeur d’origine');
        self::assertStringContainsString('*/*', $accept, '« image/* » seul : 406 chez Openverse');
    }

    public function testErrorsAreTyped(): void
    {
        $kind = function (MockHttpClient $client, \Closure $call): int {
            try {
                $call($this->openverse($client));
            } catch (OpenverseException $e) {
                return $e->kind;
            }
            self::fail('Pas d’exception');
        };
        $any = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 200]));

        self::assertSame(OpenverseException::INVALID, $kind($any, static fn (Openverse $o) => $o->search('')));
        self::assertSame(OpenverseException::INVALID, $kind($any, static fn (Openverse $o) => $o->search('x', 13)), 'au-delà de 240 résultats : refusé par Openverse sans compte');
        self::assertSame(OpenverseException::INVALID, $kind($any, static fn (Openverse $o) => $o->thumbnail('../admin')));
        self::assertSame(OpenverseException::RATE_LIMITED, $kind(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 429])), static fn (Openverse $o) => $o->search('x')));
        self::assertSame(OpenverseException::NOT_FOUND, $kind(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 404])), static fn (Openverse $o) => $o->image(self::ID)));
        self::assertSame(OpenverseException::UNAVAILABLE, $kind(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://169.254.169.254/']])), static fn (Openverse $o) => $o->search('x')), 'aucune redirection suivie');
        // Une « image » qui n'en est pas une (SVG, HTML…) est refusée.
        self::assertSame(OpenverseException::INVALID, $kind(new MockHttpClient(static fn (): MockResponse => new MockResponse('<svg onload="alert(1)"/>', ['http_code' => 200])), static fn (Openverse $o) => $o->thumbnail(self::ID)));
    }

    public function testTheGalleryAcceptsOpenverseReferencesOnlyWhenThePluginIsActive(): void
    {
        self::assertTrue(Gallery::validRef(CelebrityImage::OPENVERSE, self::ID));
        self::assertFalse(Gallery::validRef(CelebrityImage::OPENVERSE, 'https://example.org/photo.jpg'));
        self::assertFalse(Gallery::validRef(CelebrityImage::OPENVERSE, strtoupper(self::ID)));
    }

    /** @param array<string, string|bool> $settings */
    private function openverse(MockHttpClient $client, array $settings = []): Openverse
    {
        $reader = new class($settings) implements PluginSettingsReader {
            /** @param array<string, string|bool> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $pluginId, string $code): string|bool|null
            {
                return $this->values[$code] ?? null;
            }
        };

        return new Openverse(
            $client,
            $reader,
            new ArrayAdapter(),
            new RateLimiterFactory(['id' => 'openverse', 'policy' => 'token_bucket', 'limit' => 30, 'rate' => ['interval' => '1 second', 'amount' => 1]], new InMemoryStorage()),
            new NullLogger(),
        );
    }
}
