<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Settings\PluginSettingsReader;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/** Plugin de service imperium.tmdb (code du paquet plugins/imperium-tmdb, chargé pour le test). */
final class TmdbTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Plugin\\Imperium\\Tmdb\\';
            if (str_starts_with($class, $prefix)) {
                require_once \dirname(__DIR__, 2).'/plugins/imperium-tmdb/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
            }
        });
    }

    public function testRequestsUseBearerTokenLanguageAndCache(): void
    {
        /** @var list<array{url: string, headers: list<string>}> $requests */
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $headers = \is_array($options['headers'] ?? null) ? array_values(array_filter($options['headers'], \is_string(...))) : [];
            $requests[] = ['url' => $url, 'headers' => $headers];

            return new MockResponse('{"page":1,"results":[{"id":438631,"title":"Dune"}],"total_pages":1,"total_results":1}', ['http_code' => 200]);
        });
        $tmdb = $this->tmdb($client, ['apiToken' => 'jeton-secret', 'includeAdult' => false]);

        $page = $tmdb->search('movie', '  Dune ', 1, 2021);
        $tmdb->search('movie', 'Dune', 1, 2021); // servi par le cache

        self::assertSame([['id' => 438631, 'title' => 'Dune']], $page['results'] ?? null);
        self::assertCount(1, $requests);
        self::assertStringStartsWith('https://api.themoviedb.org/3/search/movie?', $requests[0]['url']);
        parse_str((string) parse_url($requests[0]['url'], \PHP_URL_QUERY), $query);
        self::assertSame(['include_adult' => '0', 'language' => 'fr', 'page' => '1', 'primary_release_year' => '2021', 'query' => 'Dune'], $query);
        self::assertContains('Authorization: Bearer jeton-secret', $requests[0]['headers']);
    }

    public function testMissingTokenAndRefusedTokenAreReported(): void
    {
        try {
            $this->tmdb(new MockHttpClient([]), [])->movie(438631);
            self::fail('Exception attendue.');
        } catch (TmdbException $e) {
            self::assertSame(TmdbException::NOT_CONFIGURED, $e->kind);
        }

        try {
            $this->tmdb(new MockHttpClient([new MockResponse('{"status_code":7}', ['http_code' => 401])]), ['apiToken' => 'faux'])->movie(438631);
            self::fail('Exception attendue.');
        } catch (TmdbException $e) {
            self::assertSame(TmdbException::UNAUTHORIZED, $e->kind);
            self::assertStringContainsString('Jeton TMDB refusé', $e->getMessage());
        }
    }

    public function testInvalidMediaOrIdNeverReachesTmdb(): void
    {
        $tmdb = $this->tmdb(new MockHttpClient([]), ['apiToken' => 'jeton']);

        $this->expectException(TmdbException::class);
        $tmdb->search('../account', 'x');
    }

    /** @param array<string, string|int|bool> $settings */
    private function tmdb(MockHttpClient $client, array $settings): Tmdb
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
        $limiter = new RateLimiterFactory(['id' => 'tmdb', 'policy' => 'token_bucket', 'limit' => 40, 'rate' => ['interval' => '1 second', 'amount' => 40]], new InMemoryStorage());

        return new Tmdb($client, $reader, new Translator(new TranslationProviders([]), new RequestStack()), new ArrayAdapter(), $limiter, new NullLogger());
    }
}
