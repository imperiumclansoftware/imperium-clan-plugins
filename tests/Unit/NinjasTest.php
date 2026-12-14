<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Plugin\Settings\PluginSettingsReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Ninjas\Service\ApiNinjas;
use Plugin\Imperium\Ninjas\Service\NinjasException;
use Plugin\Imperium\Ninjas\Service\Quota;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Plugin de service imperium.ninjas (code du paquet plugins/imperium-ninjas, chargé pour le test). */
final class NinjasTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Plugin\\Imperium\\Ninjas\\';
            if (str_starts_with($class, $prefix)) {
                require_once \dirname(__DIR__, 2).'/plugins/imperium-ninjas/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
            }
        });
    }

    public function testRequestsSendTheKeyAndAreNeverCached(): void
    {
        /** @var list<array{url: string, headers: list<string>}> $requests */
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $headers = \is_array($options['headers'] ?? null) ? array_values(array_filter($options['headers'], \is_string(...))) : [];
            $requests[] = ['url' => $url, 'headers' => $headers];

            return new MockResponse('[{"quote":"Q","author":"A","work":"","categories":["wisdom"]}]', ['http_code' => 200]);
        });
        $ninjas = $this->ninjas($client, ['apiKey' => 'cle-secrete']);

        self::assertSame(['quote' => 'Q', 'author' => 'A', 'work' => '', 'categories' => ['wisdom']], $ninjas->quoteOfTheDay());
        $ninjas->quoteOfTheDay();

        self::assertCount(2, $requests, 'Offre gratuite : aucune réponse conservée.');
        self::assertSame('https://api.api-ninjas.com/v2/quoteoftheday', $requests[0]['url']);
        self::assertContains('X-Api-Key: cle-secrete', $requests[0]['headers']);
    }

    public function testParametersAreValidatedAndNormalized(): void
    {
        /** @var list<string> $urls */
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse(match (true) {
                str_contains($url, 'geocoding') => '[{"name":"Paris","latitude":48.85,"longitude":2.35},"x"]',
                str_contains($url, 'holidays') => '[{"name":"Noël","date":"2026-12-25"}]',
                default => '{"temp":8}',
            }, ['http_code' => 200]);
        });
        $ninjas = $this->ninjas($client, ['apiKey' => 'k']);

        self::assertSame(['temp' => 8], $ninjas->weather(48.856613, 2.352222));
        self::assertSame([['name' => 'Paris', 'latitude' => 48.85, 'longitude' => 2.35]], $ninjas->geocode(' Paris ', 'fr'));
        $ninjas->exchangeRate('eur', 'usd');
        $ninjas->publicHolidays('FR', 'fr-75');

        self::assertSame('https://api.api-ninjas.com/v1/weather?lat=48.8566&lon=2.3522', $urls[0]);
        self::assertSame('https://api.api-ninjas.com/v1/geocoding?city=Paris&country=fr', $urls[1]);
        self::assertSame('https://api.api-ninjas.com/v1/exchangerate?pair=EUR_USD', $urls[2]);
        self::assertSame('https://api.api-ninjas.com/v1/publicholidays?country=FR&subdivision=FR-75', $urls[3]);
    }

    /** @return iterable<string, array{\Closure(ApiNinjas): mixed}> */
    public static function invalidCalls(): iterable
    {
        yield 'latitude' => [static fn (ApiNinjas $n): mixed => $n->weather(91.0, 0.0)];
        yield 'NaN' => [static fn (ApiNinjas $n): mixed => $n->forecast(\NAN, 0.0)];
        yield 'devise' => [static fn (ApiNinjas $n): mixed => $n->exchangeRate('EURO', 'USD')];
        yield 'montant' => [static fn (ApiNinjas $n): mixed => $n->convert('EUR', 'USD', -1.0)];
        yield 'ville' => [static fn (ApiNinjas $n): mixed => $n->geocode('Paris&key=x')];
        yield 'pays' => [static fn (ApiNinjas $n): mixed => $n->publicHolidays('F')];
        yield 'fuseau' => [static fn (ApiNinjas $n): mixed => $n->worldTime('../etc')];
        yield 'catégories' => [static fn (ApiNinjas $n): mixed => $n->randomQuote('wisdom;drop')];
        yield 'histoire vide' => [static fn (ApiNinjas $n): mixed => $n->historicalEvents()];
        yield 'mois' => [static fn (ApiNinjas $n): mixed => $n->historicalEvents(null, null, 13)];
    }

    public function testCelebritiesAreSearchedByName(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('[{"name":"marion cotillard","net_worth":20000000,"nationality":"fr","occupation":["actor"],"height":1.69},"x"]', ['http_code' => 200]);
        });

        $result = $this->ninjas($client, ['apiKey' => 'k'])->celebrity("  Marion \t Cotillard ");

        self::assertSame('https://api.api-ninjas.com/v1/celebrity?name=Marion%20Cotillard', $urls[0]);
        self::assertSame([['name' => 'marion cotillard', 'net_worth' => 20000000, 'nationality' => 'fr', 'occupation' => ['actor'], 'height' => 1.69]], $result);
    }

    /** @param \Closure(ApiNinjas): mixed $call */
    #[DataProvider('invalidCalls')]
    public function testInvalidParametersNeverReachTheApi(\Closure $call): void
    {
        $ninjas = $this->ninjas(new MockHttpClient(static fn (): never => throw new \LogicException('Aucun appel attendu.')), ['apiKey' => 'k']);

        try {
            $call($ninjas);
            self::fail('Exception attendue.');
        } catch (NinjasException $e) {
            self::assertSame(NinjasException::INVALID, $e->kind);
        }
    }

    public function testErrorsAndQuotasAreReported(): void
    {
        $this->assertKind(NinjasException::NOT_CONFIGURED, fn () => $this->ninjas(new MockHttpClient([]), [])->advice());
        $this->assertKind(NinjasException::UNAUTHORIZED, fn () => $this->ninjas(new MockHttpClient([new MockResponse('{"error":"Invalid API Key."}', ['http_code' => 401])]), ['apiKey' => 'k'])->advice());
        $this->assertKind(NinjasException::QUOTA, fn () => $this->ninjas(new MockHttpClient([new MockResponse('{}', ['http_code' => 429])]), ['apiKey' => 'k'])->advice());
        $this->assertKind(NinjasException::NOT_FOUND, fn () => $this->ninjas(new MockHttpClient([new MockResponse('[]', ['http_code' => 200])]), ['apiKey' => 'k'])->joke());
        $this->assertKind(NinjasException::UNAVAILABLE, fn () => $this->ninjas(new MockHttpClient([new MockResponse('pas du JSON', ['http_code' => 200])]), ['apiKey' => 'k'])->fact());

        // Quota horaire réglé à 2 : le troisième appel est refusé sans joindre API Ninjas.
        $ninjas = $this->ninjas(new MockHttpClient(static fn (): MockResponse => new MockResponse('{"advice":"A"}')), ['apiKey' => 'k', 'hourlyLimit' => 2]);
        $ninjas->advice();
        $ninjas->advice();
        $this->assertKind(NinjasException::QUOTA, fn () => $ninjas->advice());
    }

    public function testMonthlyUsageIsCounted(): void
    {
        $quota = $this->quota(['monthlyLimit' => 5]);
        self::assertTrue($quota->consume());
        self::assertTrue($quota->consume());
        $usage = $quota->usage();
        self::assertSame(['month' => gmdate('Y-m'), 'used' => 2, 'limit' => 5, 'hourLimit' => 100], $usage);
    }

    /** @param \Closure(): mixed $call */
    private function assertKind(int $kind, \Closure $call): void
    {
        try {
            $call();
            self::fail('Exception attendue.');
        } catch (NinjasException $e) {
            self::assertSame($kind, $e->kind);
        }
    }

    /** @param array<string, string|int|bool> $settings */
    private function ninjas(MockHttpClient $client, array $settings): ApiNinjas
    {
        return new ApiNinjas($client, $this->reader($settings), $this->quota($settings), new NullLogger());
    }

    /** @param array<string, string|int|bool> $settings */
    private function quota(array $settings): Quota
    {
        return new Quota($this->reader($settings), new ArrayAdapter(), new LockFactory(new InMemoryStore()));
    }

    /** @param array<string, string|int|bool> $settings */
    private function reader(array $settings): PluginSettingsReader
    {
        return new class($settings) implements PluginSettingsReader {
            /** @param array<string, string|int|bool> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $pluginId, string $code): string|int|bool|null
            {
                return $this->values[$code] ?? null;
            }
        };
    }
}
