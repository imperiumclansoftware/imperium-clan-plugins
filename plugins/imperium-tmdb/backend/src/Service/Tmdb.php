<?php

declare(strict_types=1);

namespace Plugin\Imperium\Tmdb\Service;

use App\I18n\Translator;
use App\Plugin\Settings\PluginSettingsReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client TMDB (API v3, jeton v4 en lecture) à injecter dans le backend des autres plugins :
 *
 *   public function __construct(private Tmdb $tmdb) {}
 *   $page = $this->tmdb->search('movie', 'Dune');
 *
 * Réponses : JSON de TMDB décodé (tableaux), dans la langue de la requête en cours (plugin Traductions),
 * mises en cache. Erreurs : TmdbException (non configuré, jeton refusé, introuvable, quota, indisponible).
 * Ce plugin peut être désactivé : un plugin qui en dépend doit le tolérer (class_exists / service optionnel).
 */
final readonly class Tmdb
{
    public const string PLUGIN = 'imperium.tmdb';
    public const string API = 'https://api.themoviedb.org/3';
    public const array MEDIA = ['movie', 'tv', 'person'];
    private const int MAX_RESPONSE_BYTES = 2 * 1024 * 1024;
    private const int LIST_TTL = 1800;
    private const int REFERENCE_TTL = 86400;

    public function __construct(
        private HttpClientInterface $client,
        private PluginSettingsReader $settings,
        private Translator $translator,
        private CacheInterface $cache,
        #[Autowire(service: 'limiter.imperium_tmdb_outbound')] private RateLimiterFactoryInterface $outbound,
        private LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        return \is_string($this->settings->get(self::PLUGIN, 'apiToken')) && '' !== $this->settings->get(self::PLUGIN, 'apiToken');
    }

    /**
     * Configuration des images (tailles disponibles) — 24 h.
     *
     * @return array<mixed>
     */
    public function configuration(): array
    {
        return $this->get('/configuration', [], self::REFERENCE_TTL, localized: false);
    }

    /**
     * Genres des films ou des séries (libellés traduits par TMDB) — 24 h.
     *
     * @return array<mixed>
     */
    public function genres(string $media): array
    {
        return $this->get('/genre/'.self::media($media, ['movie', 'tv']).'/list', [], self::REFERENCE_TTL);
    }

    /**
     * Recherche paginée (20 résultats par page) de films, séries ou personnes.
     *
     * @return array<mixed>
     */
    public function search(string $media, string $query, int $page = 1, ?int $year = null): array
    {
        $media = self::media($media, self::MEDIA);
        $params = ['query' => mb_substr(trim($query), 0, 200), 'page' => self::page($page), 'include_adult' => $this->adult()];
        if (null !== $year && $year >= 1870 && $year <= 2100) {
            $params['movie' === $media ? 'primary_release_year' : 'first_air_date_year'] = $year;
        }

        return $this->get('/search/'.$media, $params, self::LIST_TTL);
    }

    /**
     * Tendances du jour ou de la semaine (all, movie, tv, person).
     *
     * @return array<mixed>
     */
    public function trending(string $media = 'all', string $window = 'week', int $page = 1): array
    {
        return $this->get('/trending/'.self::media($media, ['all', ...self::MEDIA]).'/'.('day' === $window ? 'day' : 'week'), ['page' => self::page($page)], self::LIST_TTL);
    }

    /**
     * Films populaires, à l'affiche, à venir ou les mieux notés (région des réglages).
     *
     * @return array<mixed>
     */
    public function movies(string $list = 'popular', int $page = 1): array
    {
        $list = \in_array($list, ['popular', 'now_playing', 'upcoming', 'top_rated'], true) ? $list : 'popular';

        return $this->get('/movie/'.$list, ['page' => self::page($page), 'region' => $this->region()], self::LIST_TTL);
    }

    /**
     * Séries populaires, diffusées aujourd'hui, en cours ou les mieux notées.
     *
     * @return array<mixed>
     */
    public function tvShows(string $list = 'popular', int $page = 1): array
    {
        $list = \in_array($list, ['popular', 'airing_today', 'on_the_air', 'top_rated'], true) ? $list : 'popular';

        return $this->get('/tv/'.$list, ['page' => self::page($page)], self::LIST_TTL);
    }

    /**
     * Personnalités populaires du moment (acteurs, réalisateurs…), avec leurs titres les plus connus (« known_for »).
     *
     * @return array<mixed>
     */
    public function popularPeople(int $page = 1): array
    {
        return $this->get('/person/popular', ['page' => self::page($page)], self::LIST_TTL);
    }

    /**
     * Fiche d'un film avec distribution, vidéos, recommandations et dates de sortie.
     *
     * @return array<mixed>
     */
    public function movie(int $id): array
    {
        return $this->get('/movie/'.self::id($id), ['append_to_response' => 'credits,videos,recommendations,release_dates'], $this->detailTtl());
    }

    /**
     * Fiche d'une série avec distribution, vidéos, recommandations et classifications.
     *
     * @return array<mixed>
     */
    public function tv(int $id): array
    {
        return $this->get('/tv/'.self::id($id), ['append_to_response' => 'credits,videos,recommendations,content_ratings'], $this->detailTtl());
    }

    /**
     * Distribution et équipe complètes (1.3) : film → /credits ; série → /aggregate_credits (toutes les saisons,
     * rôles et postes avec leur nombre d'épisodes).
     *
     * @return array<mixed>
     */
    public function credits(string $media, int $id): array
    {
        $media = self::media($media, ['movie', 'tv']);

        return $this->get('/'.$media.'/'.self::id($id).('tv' === $media ? '/aggregate_credits' : '/credits'), [], $this->detailTtl());
    }

    /**
     * Images d'un film ou d'une série (affiches, images de fond, logos) dans la langue du membre, en anglais et sans
     * texte (1.3).
     *
     * @return array<mixed>
     */
    public function images(string $media, int $id): array
    {
        return $this->get('/'.self::media($media, ['movie', 'tv']).'/'.self::id($id).'/images', ['include_image_language' => $this->language().',en,null'], $this->detailTtl(), localized: false);
    }

    /**
     * Vidéos (bandes-annonces, extraits…) dans la langue du membre et en anglais (1.3).
     *
     * @return array<mixed>
     */
    public function videos(string $media, int $id): array
    {
        return $this->get('/'.self::media($media, ['movie', 'tv']).'/'.self::id($id).'/videos', ['include_video_language' => $this->language().',en'], $this->detailTtl(), localized: false);
    }

    /** @return array<mixed> */
    public function season(int $tvId, int $season): array
    {
        return $this->get('/tv/'.self::id($tvId).'/season/'.max(0, min($season, 500)), [], $this->detailTtl());
    }

    /** @return array<mixed> */
    public function episode(int $tvId, int $season, int $episode): array
    {
        return $this->get('/tv/'.self::id($tvId).'/season/'.max(0, min($season, 500)).'/episode/'.max(0, min($episode, 5000)), [], $this->detailTtl());
    }

    /**
     * Fiche d'une personne avec sa filmographie (films et séries), ses liens externes et ses photos.
     *
     * @return array<mixed>
     */
    public function person(int $id): array
    {
        return $this->get('/person/'.self::id($id), ['append_to_response' => 'combined_credits,external_ids,images'], $this->detailTtl());
    }

    /**
     * Appel GET mis en cache. Seules des réponses réussies sont gardées.
     *
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function get(string $path, array $params, int $ttl, bool $localized = true): array
    {
        $token = $this->settings->get(self::PLUGIN, 'apiToken');
        if (!\is_string($token) || '' === $token) {
            throw TmdbException::of(TmdbException::NOT_CONFIGURED);
        }
        if ($localized) {
            $params['language'] = $this->translator->locale();
        }
        ksort($params);
        // Clé : chemin, paramètres et empreinte du jeton (un changement de jeton n'utilise pas les réponses d'un autre compte).
        $key = 'imperium_tmdb.'.hash('xxh3', $path.'?'.http_build_query($params).'#'.hash('xxh3', $token));

        return $this->cache->get($key, function (ItemInterface $item) use ($path, $params, $ttl, $token): array {
            $item->expiresAfter($ttl);

            return $this->fetch($path, $params, $token);
        });
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function fetch(string $path, array $params, string $token): array
    {
        if (!$this->outbound->create('tmdb')->consume()->isAccepted()) {
            throw TmdbException::of(TmdbException::RATE_LIMITED);
        }
        try {
            $response = $this->client->request('GET', self::API.$path, [
                'query' => $params,
                'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
                'timeout' => 10,
                'max_duration' => 20,
            ]);
            $status = $response->getStatusCode();
            if (401 === $status) {
                throw TmdbException::of(TmdbException::UNAUTHORIZED);
            }
            if (404 === $status) {
                throw TmdbException::of(TmdbException::NOT_FOUND);
            }
            if (429 === $status) {
                throw TmdbException::of(TmdbException::RATE_LIMITED);
            }
            if (200 !== $status) {
                $this->logger->warning('TMDB : réponse inattendue.', ['path' => $path, 'status' => $status]);
                throw TmdbException::of(TmdbException::UNAVAILABLE);
            }
            $body = $response->getContent();
            if (\strlen($body) > self::MAX_RESPONSE_BYTES) {
                throw TmdbException::of(TmdbException::UNAVAILABLE);
            }
            $data = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);

            return \is_array($data) ? $data : throw TmdbException::of(TmdbException::UNAVAILABLE);
        } catch (HttpException|\JsonException $e) {
            $this->logger->warning('TMDB injoignable.', ['path' => $path, 'error' => $e->getMessage()]);
            throw TmdbException::of(TmdbException::UNAVAILABLE, $e);
        }
    }

    /** Code de langue ISO 639-1 du membre (fr, en…). */
    private function language(): string
    {
        $language = strtolower(substr($this->translator->locale(), 0, 2));

        return 1 === preg_match('/^[a-z]{2}$/', $language) ? $language : 'en';
    }

    private function adult(): bool
    {
        return true === $this->settings->get(self::PLUGIN, 'includeAdult');
    }

    private function region(): string
    {
        $region = $this->settings->get(self::PLUGIN, 'region');

        return \is_string($region) && 1 === preg_match('/^[A-Z]{2}$/', strtoupper($region)) ? strtoupper($region) : 'FR';
    }

    private function detailTtl(): int
    {
        $hours = $this->settings->get(self::PLUGIN, 'cacheHours');

        return 3600 * (\is_int($hours) ? max(1, min($hours, 168)) : 24);
    }

    /** @param list<string> $allowed */
    private static function media(string $media, array $allowed): string
    {
        return \in_array($media, $allowed, true) ? $media : throw TmdbException::of(TmdbException::NOT_FOUND);
    }

    private static function id(int $id): int
    {
        return $id > 0 && $id < 100_000_000 ? $id : throw TmdbException::of(TmdbException::NOT_FOUND);
    }

    private static function page(int $page): int
    {
        return max(1, min($page, 500)); // TMDB : 500 pages au plus
    }
}
