<?php

declare(strict_types=1);

namespace Plugin\Imperium\Openverse\Service;

use App\Plugin\CoreVersion;
use App\Plugin\Settings\PluginSettingsReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client Openverse (https://openverse.org, API publique de la fondation WordPress) à injecter dans le backend des
 * autres plugins :
 *
 *   public function __construct(private ?Openverse $openverse = null) {}   // null si le plugin n'est pas actif
 *   $page = $this->openverse->search('Nom Prénom');
 *
 * Accès anonyme : 20 résultats par page, 240 au plus par recherche (limites d'Openverse). Toutes les requêtes vont à
 * api.openverse.org, images comprises (son proxy sert l'image en taille réelle) : aucune adresse tierce n'est
 * contactée par le serveur. Erreurs : OpenverseException (introuvable, quota, indisponible, requête invalide).
 */
final readonly class Openverse
{
    public const string PLUGIN = 'imperium.openverse';
    public const string API = 'https://api.openverse.org/v1/';
    public const string ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    public const int PAGE_SIZE = 20;
    /** Pages accessibles sans compte (240 résultats). */
    public const int MAX_PAGE = 12;
    private const int MAX_RESPONSE_BYTES = 2 * 1024 * 1024;
    private const int SEARCH_TTL = 1800;
    private const array LICENSE_TYPES = ['all', 'commercial', 'modification'];

    public function __construct(
        private HttpClientInterface $client,
        private PluginSettingsReader $settings,
        private CacheInterface $cache,
        #[Autowire(service: 'limiter.imperium_openverse_outbound')] private RateLimiterFactoryInterface $outbound,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Photos correspondant à la recherche, filtrées selon les licences acceptées (réglage).
     *
     * @return array{items: list<array<string, mixed>>, page: int, pageCount: int, total: int}
     */
    public function search(string $query, int $page = 1): array
    {
        $query = trim($query);
        if ('' === $query || mb_strlen($query) > 200 || 1 === preg_match('/[\x00-\x1F\x7F]/u', $query) || $page < 1 || $page > self::MAX_PAGE) {
            throw OpenverseException::of(OpenverseException::INVALID);
        }
        $data = $this->json('images/', [
            'q' => $query,
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'license_type' => $this->licenseType(),
            'mature' => $this->mature() ? 'true' : 'false',
            'category' => 'photograph',
        ], self::SEARCH_TTL);
        $items = [];
        foreach (\is_array($data['results'] ?? null) ? $data['results'] : [] as $result) {
            $item = \is_array($result) ? self::item($result) : null;
            if (null !== $item) {
                $items[] = $item;
            }
        }

        return [
            'items' => $items,
            'page' => $page,
            'pageCount' => min(self::MAX_PAGE, \is_int($data['page_count'] ?? null) ? $data['page_count'] : 1),
            'total' => \is_int($data['result_count'] ?? null) ? $data['result_count'] : \count($items),
        ];
    }

    /**
     * Informations d'une image (auteur, licence, page d'origine).
     *
     * @return array<string, mixed>
     */
    public function image(string $id): array
    {
        $data = $this->json('images/'.self::id($id).'/', [], $this->ttl());

        return self::item($data) ?? throw OpenverseException::of(OpenverseException::NOT_FOUND);
    }

    /**
     * Image en taille réelle (servie par Openverse), pour la copier dans un autre plugin.
     *
     * @return array{content: string, mime: string, info: array<string, mixed>}
     */
    public function download(string $id, int $maxBytes = 25 * 1024 * 1024): array
    {
        $info = $this->image($id);
        if (true === $info['mature'] && !$this->mature()) {
            throw OpenverseException::of(OpenverseException::NOT_FOUND);
        }
        $image = $this->binary('images/'.self::id($id).'/thumb/', ['full_size' => 'true', 'compressed' => 'false'], $maxBytes);

        return [...$image, 'info' => $info];
    }

    /**
     * Vignette (réduite et compressée par Openverse).
     *
     * @return array{content: string, mime: string}
     */
    public function thumbnail(string $id, int $maxBytes = 4 * 1024 * 1024): array
    {
        return $this->binary('images/'.self::id($id).'/thumb/', [], $maxBytes);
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

    /** Libellé d'une licence d'Openverse : « CC BY-SA 2.0 », « CC0 1.0 », « Domaine public ». */
    public static function licenseLabel(string $license, ?string $version): string
    {
        $license = strtolower($license);
        $version = null !== $version && 1 === preg_match('/^\d+(\.\d+)?$/', $version) ? ' '.$version : '';

        return match ($license) {
            'pdm' => 'Domaine public',
            'cc0' => 'CC0'.$version,
            default => 'CC '.strtoupper($license).$version,
        };
    }

    /**
     * Résultat d'Openverse normalisé, ou null si incomplet (identifiant ou licence manquants).
     *
     * @param array<mixed> $r
     *
     * @return array<string, mixed>|null
     */
    public static function item(array $r): ?array
    {
        $id = $r['id'] ?? null;
        $license = $r['license'] ?? null;
        if (!\is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id) || !\is_string($license) || 1 !== preg_match('/^[a-z0-9+-]{2,20}$/', $license)) {
            return null;
        }
        $version = \is_string($r['license_version'] ?? null) ? $r['license_version'] : null;

        return [
            'id' => $id,
            'title' => self::text($r['title'] ?? null, 300),
            'creator' => self::text($r['creator'] ?? null, 200),
            'creatorUrl' => self::url($r['creator_url'] ?? null),
            'license' => self::licenseLabel($license, $version),
            'licenseCode' => $license,
            'licenseUrl' => self::url($r['license_url'] ?? null),
            'pageUrl' => self::url($r['foreign_landing_url'] ?? null),
            'provider' => self::text($r['provider'] ?? null, 60),
            'source' => self::text($r['source'] ?? null, 60),
            'width' => \is_int($r['width'] ?? null) ? $r['width'] : null,
            'height' => \is_int($r['height'] ?? null) ? $r['height'] : null,
            'mature' => true === ($r['mature'] ?? false),
            'attribution' => self::text($r['attribution'] ?? null, 600),
        ];
    }

    private static function id(string $id): string
    {
        return 1 === preg_match(self::ID_PATTERN, $id) ? $id : throw OpenverseException::of(OpenverseException::INVALID);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $value));

        return '' === $value ? null : mb_substr($value, 0, $max);
    }

    /** Adresse https seulement (affichée en lien : jamais javascript: ni data:). */
    private static function url(mixed $value): ?string
    {
        return \is_string($value) && \strlen($value) <= 400 && str_starts_with($value, 'https://') && false !== filter_var($value, \FILTER_VALIDATE_URL) ? $value : null;
    }

    private function licenseType(): string
    {
        $type = $this->settings->get(self::PLUGIN, 'licenses');

        return \is_string($type) && \in_array($type, self::LICENSE_TYPES, true) ? $type : 'all';
    }

    private function mature(): bool
    {
        return true === $this->settings->get(self::PLUGIN, 'mature');
    }

    private function ttl(): int
    {
        $hours = $this->settings->get(self::PLUGIN, 'cacheHours');

        return 3600 * (\is_int($hours) ? max(1, min($hours, 168)) : 24);
    }

    private function throttle(): void
    {
        if (!$this->outbound->create('openverse')->consume()->isAccepted()) {
            throw OpenverseException::of(OpenverseException::RATE_LIMITED);
        }
    }

    /**
     * GET JSON mis en cache (réponses réussies seulement).
     *
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function json(string $path, array $params, int $ttl): array
    {
        ksort($params);
        $key = 'imperium_openverse.'.hash('xxh3', $path.'?'.http_build_query($params));

        return $this->cache->get($key, function (ItemInterface $item) use ($path, $params, $ttl): array {
            $item->expiresAfter($ttl);
            $body = $this->request($path, $params, 'application/json', self::MAX_RESPONSE_BYTES);
            try {
                $data = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw OpenverseException::of(OpenverseException::UNAVAILABLE, $e);
            }

            return \is_array($data) ? $data : throw OpenverseException::of(OpenverseException::UNAVAILABLE);
        });
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array{content: string, mime: string}
     */
    private function binary(string $path, array $params, int $maxBytes): array
    {
        // « image/* » seul est refusé (406) par l'API : le type réel est vérifié par sniff().
        $content = $this->request($path, $params, 'image/webp,image/jpeg,image/png,image/gif,*/*;q=0.5', $maxBytes);
        $mime = self::sniff($content);

        return null === $mime ? throw OpenverseException::of(OpenverseException::INVALID) : ['content' => $content, 'mime' => $mime];
    }

    /** @param array<string, scalar> $params */
    private function request(string $path, array $params, string $accept, int $maxBytes): string
    {
        $this->throttle();
        try {
            $response = $this->client->request('GET', self::API.$path, [
                'query' => $params,
                'headers' => ['User-Agent' => 'ImperiumClanCentral/'.CoreVersion::VERSION.' (imperium.openverse)', 'Accept' => $accept],
                'timeout' => 15,
                'max_duration' => 60,
                'max_redirects' => 0, // api.openverse.org seulement
            ]);
            $status = $response->getStatusCode();
            if (404 === $status) {
                throw OpenverseException::of(OpenverseException::NOT_FOUND);
            }
            if (429 === $status) {
                $this->logger->notice('Openverse : quota atteint.', ['path' => $path]);
                throw OpenverseException::of(OpenverseException::RATE_LIMITED);
            }
            if (400 === $status) {
                throw OpenverseException::of(OpenverseException::INVALID);
            }
            if (200 !== $status) {
                $this->logger->warning('Openverse : réponse inattendue.', ['path' => $path, 'status' => $status]);
                throw OpenverseException::of(OpenverseException::UNAVAILABLE);
            }
            $length = (int) ($response->getHeaders()['content-length'][0] ?? 0);
            if ($length > $maxBytes) {
                throw OpenverseException::of(OpenverseException::INVALID);
            }
            $body = $response->getContent();
        } catch (HttpException $e) {
            $this->logger->warning('Openverse injoignable.', ['path' => $path, 'error' => $e->getMessage()]);
            throw OpenverseException::of(OpenverseException::UNAVAILABLE, $e);
        }
        if (\strlen($body) > $maxBytes) {
            throw OpenverseException::of(OpenverseException::INVALID);
        }

        return $body;
    }
}
