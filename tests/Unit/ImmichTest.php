<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Plugin\Settings\PluginSettingsReader;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Immich\Service\ImmichException;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Plugin de service imperium.immich (code du paquet plugins/imperium-immich, chargé pour le test). */
final class ImmichTest extends TestCase
{
    private const string A1 = '0b0e6a5e-1111-4c2b-9a39-0123456789ab';
    private const string A2 = '0b0e6a5e-2222-4c2b-9a39-0123456789ab';
    private const string ALBUM = '7d3c0f2e-aaaa-4bbb-8ccc-0123456789ab';

    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Plugin\\Imperium\\Immich\\';
            if (str_starts_with($class, $prefix)) {
                require_once \dirname(__DIR__, 2).'/plugins/imperium-immich/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
            }
        });
    }

    public function testSearchSendsTheKeyAndPagesWithNumbersOrCursors(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $body = self::body($options);
            $requests[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => self::headers($options)];
            $next = isset($body['cursor']) ? ['nextCursor' => null, 'nextPage' => null] : (isset($body['page']) ? ['nextCursor' => 'abc=', 'nextPage' => null] : ['nextPage' => '2']);

            return new MockResponse((string) json_encode(['assets' => ['items' => [
                ['id' => self::A1, 'type' => 'IMAGE', 'originalFileName' => '../IMG_1.HEIC', 'originalMimeType' => 'image/heic', 'width' => 4032, 'height' => 3024, 'fileCreatedAt' => '2024-05-01T10:00:00Z', 'checksum' => 'c2hhMQ==', 'fileModifiedAt' => '2024-05-02T08:00:00Z'],
                ['id' => self::A2, 'type' => 'VIDEO', 'originalFileName' => 'clip.mp4'],
                ['id' => 'pas-un-uuid', 'type' => 'IMAGE'],
            ], ...$next]]), ['http_code' => 200]);
        });
        $immich = $this->immich($client, ['url' => 'https://photos.example.org/api/', 'apiKey' => 'cle-immich']);

        $first = $immich->assets('album', self::ALBUM);
        $second = $immich->assets('album', self::ALBUM, $first['next']);
        $third = $immich->assets('album', self::ALBUM, $second['next']);

        self::assertSame([['id' => self::A1, 'fileName' => 'IMG_1.HEIC', 'mime' => 'image/heic', 'width' => 4032, 'height' => 3024, 'takenAt' => '2024-05-01T10:00:00Z', 'size' => null, 'revision' => hash('xxh128', 'c2hhMQ==|2024-05-02T08:00:00Z|')]], $first['items'], 'vidéos et identifiants invalides écartés, nom de fichier sans chemin');
        self::assertSame('p:2', $first['next']);
        self::assertSame('c:abc=', $second['next']);
        self::assertNull($third['next']);
        self::assertSame('https://photos.example.org/api/search/metadata', $requests[0]['url'], 'adresse saisie avec /api : même racine');
        self::assertStringContainsString('x-api-key: cle-immich', strtolower($requests[0]['headers']));
        self::assertSame(['albumIds' => [self::ALBUM], 'type' => 'IMAGE', 'size' => 60, 'withExif' => true], $requests[0]['body']);
        self::assertSame(2, $requests[1]['body']['page'] ?? null);
        self::assertSame('abc=', $requests[2]['body']['cursor'] ?? null);
    }

    public function testDownloadFallsBackToAConvertedImageForUnsupportedOriginals(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return match (true) {
                str_ends_with($url, '/api/assets/'.self::A1) => new MockResponse((string) json_encode(['id' => self::A1, 'type' => 'IMAGE', 'originalFileName' => 'IMG.HEIC', 'originalMimeType' => 'image/heic']), ['http_code' => 200]),
                str_contains($url, 'size=fullsize') => new MockResponse('', ['http_code' => 400]), // Immich trop ancien
                str_contains($url, 'size=preview') => new MockResponse("\xFF\xD8\xFF\xE0jpeg", ['http_code' => 200]),
                default => new MockResponse('', ['http_code' => 500]),
            };
        });

        $image = $this->immich($client, ['url' => 'http://192.168.1.20:2283', 'apiKey' => 'k'])->download(self::A1);

        self::assertSame('image/jpeg', $image['mime']);
        self::assertSame('IMG.HEIC', $image['asset']['fileName']);
        self::assertCount(3, $urls, 'pas de téléchargement de l’original HEIC');
    }

    public function testErrorsAndConfigurationAreChecked(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"message":"Invalid API key"}', ['http_code' => 401]));

        foreach ([[], ['url' => 'ftp://photos', 'apiKey' => 'k'], ['url' => 'https://user:pass@photos.example.org', 'apiKey' => 'k']] as $settings) {
            self::assertFalse($this->immich($client, $settings)->isConfigured());
        }
        try {
            $this->immich($client, ['url' => 'https://photos.example.org', 'apiKey' => 'mauvaise'])->albums();
            self::fail('Pas d’exception');
        } catch (ImmichException $e) {
            self::assertSame(ImmichException::UNAUTHORIZED, $e->kind);
        }
        try {
            $this->immich($client, ['url' => 'https://photos.example.org', 'apiKey' => 'k'])->assets('album', '../../admin');
            self::fail('Pas d’exception');
        } catch (ImmichException $e) {
            self::assertSame(ImmichException::INVALID, $e->kind);
        }

        // Une « image » qui n'en est pas une (SVG, HTML…) est refusée.
        $svg = new MockHttpClient(static fn (): MockResponse => new MockResponse('<svg onload="alert(1)"/>', ['http_code' => 200]));
        $this->expectException(ImmichException::class);
        $this->immich($svg, ['url' => 'https://photos.example.org', 'apiKey' => 'k'])->thumbnail(self::A1);
    }

    /** @param array<string, string> $settings */
    private function immich(MockHttpClient $client, array $settings): Immich
    {
        $reader = new class($settings) implements PluginSettingsReader {
            /** @param array<string, string> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $pluginId, string $code): ?string
            {
                return $this->values[$code] ?? null;
            }
        };

        return new Immich($client, $reader, new NullLogger());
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

    /**
     * Corps JSON d'une requête simulée.
     *
     * @param array<mixed> $options
     *
     * @return array<mixed>
     */
    private static function body(array $options): array
    {
        $body = \is_string($options['body'] ?? null) ? json_decode($options['body'], true) : null;

        return \is_array($body) ? $body : [];
    }
}
