<?php

declare(strict_types=1);

namespace Plugin\Imperium\Immich\Service;

use App\Plugin\Settings\PluginSettingsReader;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Client du serveur Immich configuré (API REST, en-tête x-api-key), à injecter dans le backend des autres plugins :
 *
 *   public function __construct(private ?Immich $immich = null) {}   // null si le plugin n'est pas actif
 *   $albums = $this->immich->albums();
 *
 * Vérifier que le membre a le droit `imperium.immich.browse` avant d'exposer la photothèque : la clé d'API donne
 * accès aux photos de son propriétaire. Compatible Immich 1.13x à 2.x (et 4.x : recherche paginée par curseur).
 * Erreurs : ImmichException (non configuré, clé refusée, introuvable, indisponible, format non pris en charge).
 */
final readonly class Immich
{
    public const string PLUGIN = 'imperium.immich';
    public const string PERMISSION = 'imperium.immich.browse';
    public const string ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const int MAX_JSON_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private HttpClientInterface $client,
        private PluginSettingsReader $settings,
        private LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        return null !== $this->baseUrl() && \is_string($this->settings->get(self::PLUGIN, 'apiKey')) && '' !== $this->settings->get(self::PLUGIN, 'apiKey');
    }

    /**
     * Teste la connexion : serveur joignable et clé acceptée.
     *
     * @return array{version: ?string}
     */
    public function about(): array
    {
        $data = $this->json('GET', '/api/server/about');

        return ['version' => \is_string($data['version'] ?? null) ? mb_substr($data['version'], 0, 40) : null];
    }

    /** @return list<array{id: string, name: string, assetCount: int, thumbnailAssetId: ?string, updatedAt: ?string, shared: bool}> */
    public function albums(): array
    {
        $albums = [];
        foreach ($this->json('GET', '/api/albums') as $album) {
            $id = \is_array($album) ? ($album['id'] ?? null) : null;
            if (!\is_array($album) || !\is_string($id) || !self::isId($id)) {
                continue;
            }
            $thumbnail = $album['albumThumbnailAssetId'] ?? null;
            $albums[] = [
                'id' => $id,
                'name' => \is_string($album['albumName'] ?? null) ? mb_substr($album['albumName'], 0, 200) : '',
                'assetCount' => \is_int($album['assetCount'] ?? null) ? $album['assetCount'] : 0,
                'thumbnailAssetId' => \is_string($thumbnail) && self::isId($thumbnail) ? $thumbnail : null,
                'updatedAt' => \is_string($album['updatedAt'] ?? null) ? $album['updatedAt'] : null,
                'shared' => true === ($album['shared'] ?? false),
            ];
        }
        usort($albums, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $albums;
    }

    /**
     * Personnes reconnues (nommées d'abord), page par page.
     *
     * @return array{items: list<array{id: string, name: ?string, birthDate: ?string}>, hasNextPage: bool}
     */
    public function people(int $page = 1): array
    {
        $data = $this->json('GET', '/api/people', ['query' => ['page' => max(1, min($page, 1000)), 'size' => 100, 'withHidden' => 'false']]);
        $items = [];
        foreach (\is_array($data['people'] ?? null) ? $data['people'] : [] as $person) {
            $id = \is_array($person) ? ($person['id'] ?? null) : null;
            if (!\is_array($person) || !\is_string($id) || !self::isId($id) || true === ($person['isHidden'] ?? false)) {
                continue;
            }
            $name = \is_string($person['name'] ?? null) && '' !== trim($person['name']) ? mb_substr($person['name'], 0, 200) : null;
            $items[] = ['id' => $id, 'name' => $name, 'birthDate' => \is_string($person['birthDate'] ?? null) ? $person['birthDate'] : null];
        }

        return ['items' => $items, 'hasNextPage' => true === ($data['hasNextPage'] ?? false)];
    }

    /**
     * Photos d'un album (`album`) ou d'une personne (`person`), les plus récentes d'abord.
     *
     * @return array{items: list<array{id: string, fileName: string, mime: ?string, width: ?int, height: ?int, takenAt: ?string, size: ?int, revision: ?string}>, next: ?string}
     */
    public function assets(string $filter, string $id, ?string $next = null, int $size = 60): array
    {
        if (!self::isId($id)) {
            throw ImmichException::of(ImmichException::INVALID);
        }
        $body = [
            match ($filter) {
                'album' => 'albumIds',
                'person' => 'personIds',
                default => throw ImmichException::of(ImmichException::INVALID),
            } => [$id],
            'type' => 'IMAGE', 'size' => max(1, min($size, 200)), 'withExif' => true,
        ];
        // Jeton de page : « p:2 » (Immich ≤ 2.x) ou « c:… » (curseur, Immich 4.x).
        if (null !== $next && '' !== $next) {
            if (1 === preg_match('/^p:([1-9]\d{0,4})$/', $next, $m)) {
                $body['page'] = (int) $m[1];
            } elseif (1 === preg_match('/^c:([A-Za-z0-9+\/=_-]{1,500})$/', $next, $m)) {
                $body['cursor'] = $m[1];
            } else {
                throw ImmichException::of(ImmichException::INVALID);
            }
        }
        $data = $this->json('POST', '/api/search/metadata', ['json' => $body]);
        $assets = \is_array($data['assets'] ?? null) ? $data['assets'] : [];
        $items = [];
        foreach (\is_array($assets['items'] ?? null) ? $assets['items'] : [] as $asset) {
            $item = \is_array($asset) ? self::normalize($asset) : null;
            if (null !== $item) {
                $items[] = $item;
            }
        }
        $cursor = $assets['nextCursor'] ?? null;
        $page = $assets['nextPage'] ?? null;
        $next = match (true) {
            \is_string($cursor) && 1 === preg_match('/^[A-Za-z0-9+\/=_-]{1,500}$/', $cursor) => 'c:'.$cursor,
            \is_string($page) && ctype_digit($page) || \is_int($page) => 'p:'.(int) $page,
            default => null,
        };

        return ['items' => $items, 'next' => $next];
    }

    /** @return array{id: string, fileName: string, mime: ?string, width: ?int, height: ?int, takenAt: ?string, size: ?int, revision: ?string} */
    public function asset(string $id): array
    {
        if (!self::isId($id)) {
            throw ImmichException::of(ImmichException::INVALID);
        }

        return self::normalize($this->json('GET', '/api/assets/'.$id)) ?? throw ImmichException::of(ImmichException::NOT_FOUND);
    }

    /**
     * Vignette d'une photo (`thumbnail` ≈ 250 px, `preview` ≈ 1440 px) ou d'une personne (`person`).
     *
     * @return array{content: string, mime: string}
     */
    public function thumbnail(string $id, string $size = 'thumbnail'): array
    {
        if (!self::isId($id) || !\in_array($size, ['thumbnail', 'preview', 'person'], true)) {
            throw ImmichException::of(ImmichException::INVALID);
        }
        $path = 'person' === $size ? '/api/people/'.$id.'/thumbnail' : '/api/assets/'.$id.'/thumbnail';

        return $this->image($path, 'person' === $size ? [] : ['size' => $size], 8 * 1024 * 1024);
    }

    /**
     * Image d'une photo à copier dans un autre plugin : l'original s'il est en JPEG / PNG / WebP, sinon la version
     * convertie par Immich (HEIC, RAW… → JPEG pleine taille, ou aperçu sur les anciennes versions).
     *
     * @return array{content: string, mime: string, asset: array{id: string, fileName: string, mime: ?string, width: ?int, height: ?int, takenAt: ?string, size: ?int, revision: ?string}}
     */
    public function download(string $id, int $maxBytes = 25 * 1024 * 1024): array
    {
        $asset = $this->asset($id);
        if (\in_array($asset['mime'], self::IMAGE_TYPES, true)) {
            try {
                return [...$this->image('/api/assets/'.$id.'/original', [], $maxBytes), 'asset' => $asset];
            } catch (ImmichException $e) {
                if (ImmichException::UNSUPPORTED !== $e->kind) {
                    throw $e;
                }
            }
        }
        foreach (['fullsize', 'preview'] as $size) {
            try {
                return [...$this->image('/api/assets/'.$id.'/thumbnail', ['size' => $size], $maxBytes), 'asset' => $asset];
            } catch (ImmichException $e) {
                if (!\in_array($e->kind, [ImmichException::INVALID, ImmichException::NOT_FOUND], true) || 'preview' === $size) {
                    throw $e;
                }
            }
        }
        throw ImmichException::of(ImmichException::UNSUPPORTED);
    }

    /** Type réel d'une image d'après ses premiers octets (JPEG, PNG, WebP), null sinon. */
    public static function sniff(string $content): ?string
    {
        return match (true) {
            str_starts_with($content, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($content, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($content, 'RIFF') && 'WEBP' === substr($content, 8, 4) => 'image/webp',
            default => null,
        };
    }

    public static function isId(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(self::ID_PATTERN, $value);
    }

    /** Adresse réglée, validée : http(s), sans identifiants ni chemin exotique ; null si absente ou invalide. */
    public function baseUrl(): ?string
    {
        $url = $this->settings->get(self::PLUGIN, 'url');
        if (!\is_string($url) || false === filter_var($url = rtrim(trim($url), '/'), \FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!\is_array($parts) || !\in_array($parts['scheme'] ?? null, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        // Une adresse saisie avec /api (ou /api/) vise la même racine.
        return (string) preg_replace('~/api$~', '', $url);
    }

    /**
     * Révision du fichier (empreinte non sécuritaire) : change si l'original est remplacé (checksum Immich), modifié
     * (fileModifiedAt) ou pivoté (orientation EXIF). Null si Immich ne fournit rien de tout cela.
     *
     * @param array<mixed> $asset
     * @param array<mixed> $exif
     */
    private static function revision(array $asset, array $exif): ?string
    {
        $parts = [$asset['checksum'] ?? null, $asset['fileModifiedAt'] ?? null, $exif['orientation'] ?? null];
        $parts = array_map(static fn (mixed $v): string => \is_string($v) || \is_int($v) ? (string) $v : '', $parts);

        return '' === implode('', $parts) ? null : hash('xxh128', implode('|', $parts));
    }

    /**
     * @param array<mixed> $asset
     *
     * @return array{id: string, fileName: string, mime: ?string, width: ?int, height: ?int, takenAt: ?string, size: ?int, revision: ?string}|null
     */
    private static function normalize(array $asset): ?array
    {
        $id = $asset['id'] ?? null;
        if (!\is_string($id) || !self::isId($id) || 'IMAGE' !== ($asset['type'] ?? null) || true === ($asset['isTrashed'] ?? false)) {
            return null;
        }
        $exif = \is_array($asset['exifInfo'] ?? null) ? $asset['exifInfo'] : [];
        $width = $asset['width'] ?? $exif['exifImageWidth'] ?? null;
        $height = $asset['height'] ?? $exif['exifImageHeight'] ?? null;
        $mime = $asset['originalMimeType'] ?? null;
        $taken = $exif['dateTimeOriginal'] ?? $asset['fileCreatedAt'] ?? null;

        return [
            'id' => $id,
            'fileName' => \is_string($asset['originalFileName'] ?? null) ? mb_substr(basename($asset['originalFileName']), 0, 200) : $id,
            'mime' => \is_string($mime) && 1 === preg_match('~^image/[a-z0-9.+-]{1,40}$~', $mime) ? $mime : null,
            'width' => \is_int($width) ? $width : null,
            'height' => \is_int($height) ? $height : null,
            'takenAt' => \is_string($taken) ? $taken : null,
            'size' => \is_int($exif['fileSizeInByte'] ?? null) ? $exif['fileSizeInByte'] : null,
            'revision' => self::revision($asset, $exif),
        ];
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array{content: string, mime: string}
     */
    private function image(string $path, array $query, int $maxBytes): array
    {
        $response = $this->request('GET', $path, ['query' => $query, 'headers' => ['Accept' => 'image/*'], 'max_duration' => 60]);
        try {
            $length = (int) ($response->getHeaders(false)['content-length'][0] ?? 0);
            if ($length > $maxBytes) {
                throw ImmichException::of(ImmichException::UNSUPPORTED);
            }
            $content = $response->getContent();
        } catch (HttpException $e) {
            throw $this->unavailable($path, $e);
        }
        $mime = self::sniff($content);
        if (null === $mime || \strlen($content) > $maxBytes) {
            throw ImmichException::of(ImmichException::UNSUPPORTED);
        }

        return ['content' => $content, 'mime' => $mime];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function json(string $method, string $path, array $options = []): array
    {
        $response = $this->request($method, $path, [...$options, 'headers' => ['Accept' => 'application/json']]);
        try {
            $body = $response->getContent();
            if (\strlen($body) > self::MAX_JSON_BYTES) {
                throw ImmichException::of(ImmichException::UNAVAILABLE);
            }
            $data = json_decode($body, true, 32, \JSON_THROW_ON_ERROR);
        } catch (HttpException|\JsonException $e) {
            throw $this->unavailable($path, $e);
        }

        return \is_array($data) ? $data : throw ImmichException::of(ImmichException::UNAVAILABLE);
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, array $options): ResponseInterface
    {
        $base = $this->baseUrl();
        $key = $this->settings->get(self::PLUGIN, 'apiKey');
        if (null === $base || !\is_string($key) || '' === $key) {
            throw ImmichException::of(ImmichException::NOT_CONFIGURED);
        }
        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
        try {
            $response = $this->client->request($method, $base.$path, [
                ...$options,
                'headers' => [...$headers, 'x-api-key' => $key],
                'timeout' => 10,
                'max_duration' => $options['max_duration'] ?? 20,
                'max_redirects' => 0, // la clé ne part jamais vers une autre adresse
            ]);
            $status = $response->getStatusCode();
        } catch (HttpException $e) {
            throw $this->unavailable($path, $e);
        }

        return match (true) {
            200 === $status => $response,
            401 === $status, 403 === $status => throw ImmichException::of(ImmichException::UNAUTHORIZED),
            404 === $status => throw ImmichException::of(ImmichException::NOT_FOUND),
            400 === $status => throw ImmichException::of(ImmichException::INVALID),
            default => throw $this->unavailable($path, null, $status),
        };
    }

    private function unavailable(string $path, ?\Throwable $e, ?int $status = null): ImmichException
    {
        $this->logger->warning('Immich injoignable.', ['path' => $path, 'status' => $status, 'error' => $e?->getMessage()]);

        return ImmichException::of(ImmichException::UNAVAILABLE, $e);
    }
}
