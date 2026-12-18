<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Service;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaImage;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Psr\Log\LoggerInterface;

/**
 * Crée ou actualise une fiche depuis TMDB (plugin requis imperium.tmdb). Les champs verrouillés (modifiés à la main)
 * sont conservés ; l'affiche et l'image de fond sont copiées dans le stockage du plugin, les autres images TMDB par
 * une tâche de fond (MediaGallery). Distribution et équipe complètes, vidéos (liens YouTube / Vimeo).
 * Exceptions : TmdbException (non configuré, introuvable, quota, indisponible).
 */
final readonly class MediaImporter
{
    private const int MAX_CAST = 200;
    private const int MAX_CREW = 400;
    private const int MAX_VIDEOS = 30;
    private const array VIDEO_TYPES = ['Trailer', 'Teaser', 'Clip', 'Featurette', 'Behind the Scenes', 'Bloopers', 'Opening Credits'];

    public function __construct(
        private Tmdb $tmdb,
        private TmdbImages $images,
        private MediaFiles $files,
        private EntityManagerInterface $em,
        private MediaGallery $gallery,
        private MediaFolders $folders,
        private LoggerInterface $logger,
    ) {
    }

    /** Fiche existante pour cet identifiant TMDB, sinon nouvelle fiche importée (et enregistrée). */
    public function import(string $kind, int $tmdbId, ?User $user): MediaItem
    {
        $existing = $this->em->getRepository(MediaItem::class)->findOneBy(['kind' => $kind, 'tmdbId' => $tmdbId]);
        if ($existing instanceof MediaItem) {
            return $existing;
        }
        $data = MediaItem::MOVIE === $kind ? $this->tmdb->movie($tmdbId) : $this->tmdb->tv($tmdbId);
        $values = self::values($kind, $data, $this->optional(fn (): array => $this->tmdb->credits($kind, $tmdbId)), $this->optional(fn (): array => $this->tmdb->videos($kind, $tmdbId)));
        $item = new MediaItem($kind, \is_string($values['title']) && '' !== $values['title'] ? $values['title'] : '#'.$tmdbId, $user);
        $item->setTmdbId($tmdbId);
        $item->sync($values);
        $this->replaceImages($item, $data);
        $this->em->persist($item);
        $this->em->flush();
        $this->syncGallery($item);

        return $item;
    }

    public function refresh(MediaItem $item): void
    {
        $tmdbId = $item->getTmdbId() ?? throw TmdbException::of(TmdbException::NOT_FOUND);
        $kind = $item->getKind();
        $data = MediaItem::MOVIE === $kind ? $this->tmdb->movie($tmdbId) : $this->tmdb->tv($tmdbId);
        $item->sync(self::values($kind, $data, $this->optional(fn (): array => $this->tmdb->credits($kind, $tmdbId)), $this->optional(fn (): array => $this->tmdb->videos($kind, $tmdbId))));
        $this->replaceImages($item, $data);
        $this->em->flush();
        $this->syncGallery($item);
    }

    /** Images TMDB de la fiche : sélection enregistrée, copie en tâche de fond. Un échec n'empêche pas l'import. */
    private function syncGallery(MediaItem $item): void
    {
        $tmdbId = $item->getTmdbId();
        $images = null === $tmdbId ? null : $this->optional(fn (): array => $this->tmdb->images($item->getKind(), $tmdbId));
        if (null !== $images) {
            $this->gallery->sync($item, self::imageList($images));
        }
    }

    /**
     * Appel TMDB complémentaire : null s'il échoue (la fiche reste importée avec les données principales).
     *
     * @param \Closure(): array<mixed> $call
     *
     * @return array<mixed>|null
     */
    private function optional(\Closure $call): ?array
    {
        try {
            return $call();
        } catch (TmdbException $e) {
            $this->logger->notice('Médias : données TMDB complémentaires indisponibles.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Images à copier, par type, dans l'ordre de TMDB (les mieux notées d'abord), bornées par MediaImage::LIMITS.
     *
     * @param array<mixed> $images réponse de /images
     *
     * @return list<array{type: string, path: string, language: ?string}>
     */
    public static function imageList(array $images): array
    {
        $list = [];
        $seen = [];
        foreach ([MediaImage::BACKDROP => 'backdrops', MediaImage::POSTER => 'posters', MediaImage::LOGO => 'logos'] as $type => $key) {
            $count = 0;
            foreach (\is_array($images[$key] ?? null) ? $images[$key] : [] as $image) {
                $path = \is_array($image) ? self::path($image['file_path'] ?? null) : null;
                // Un même fichier peut figurer deux fois chez TMDB (même liste ou deux types) : une image par chemin.
                if (null === $path || isset($seen[$path]) || $count >= MediaImage::LIMITS[$type]) {
                    continue;
                }
                $seen[$path] = true;
                $language = $image['iso_639_1'] ?? null;
                $list[] = ['type' => $type, 'path' => $path, 'language' => \is_string($language) && 1 === preg_match('/^[a-z]{2}$/', $language) ? $language : null];
                ++$count;
            }
        }

        return $list;
    }

    /**
     * Champs de la fiche d'après la réponse de TMDB, bornés et revalidés.
     *
     * @param array<mixed>      $data    fiche TMDB (movie / tv)
     * @param array<mixed>|null $credits /credits (film) ou /aggregate_credits (série) ; null : crédits de $data
     * @param array<mixed>|null $videos  /videos ; null : vidéos de $data
     *
     * @return array<string, mixed>
     */
    public static function values(string $kind, array $data, ?array $credits = null, ?array $videos = null): array
    {
        $movie = MediaItem::MOVIE === $kind;
        $names = static function (mixed $list, int $max): array {
            $result = [];
            foreach (\is_array($list) ? $list : [] as $entry) {
                $name = \is_array($entry) ? self::text($entry['name'] ?? null, 120) : '';
                if ('' !== $name && !\in_array($name, $result, true) && \count($result) < $max) {
                    $result[] = $name;
                }
            }

            return $result;
        };
        $credits ??= \is_array($data['credits'] ?? null) ? $data['credits'] : [];
        $firstCast = \is_array($credits['cast'] ?? null) ? ($credits['cast'][0] ?? null) : null;
        $aggregate = !$movie && \is_array($firstCast) && \array_key_exists('roles', $firstCast); // série : aggregate_credits

        $cast = [];
        foreach (\is_array($credits['cast'] ?? null) ? $credits['cast'] : [] as $member) {
            if (!\is_array($member) || \count($cast) >= self::MAX_CAST) {
                continue;
            }
            $name = self::text($member['name'] ?? null, 200);
            if ('' === $name) {
                continue;
            }
            $character = $member['character'] ?? null;
            $episodes = null;
            if ($aggregate) {
                $roles = [];
                foreach (\is_array($member['roles'] ?? null) ? $member['roles'] : [] as $role) {
                    $roleName = \is_array($role) ? self::text($role['character'] ?? null, 200) : '';
                    if ('' !== $roleName && !\in_array($roleName, $roles, true)) {
                        $roles[] = $roleName;
                    }
                }
                $character = implode(' / ', \array_slice($roles, 0, 4));
                $episodes = self::count($member['total_episode_count'] ?? null);
            }
            $cast[] = ['name' => $name, 'tmdbId' => self::id($member['id'] ?? null), 'character' => self::text($character, 200), 'profilePath' => self::path($member['profile_path'] ?? null), 'episodes' => $episodes];
        }

        $crew = [];
        $seen = [];
        $add = static function (array $member, mixed $job, ?int $episodes) use (&$crew, &$seen): void {
            $name = self::text($member['name'] ?? null, 200);
            $jobName = self::text($job, 80);
            $key = (self::id($member['id'] ?? null) ?? $name).'|'.$jobName;
            if ('' === $name || '' === $jobName || isset($seen[$key]) || \count($crew) >= self::MAX_CREW) {
                return;
            }
            $seen[$key] = true;
            $crew[] = ['name' => $name, 'tmdbId' => self::id($member['id'] ?? null), 'job' => $jobName, 'department' => self::text($member['department'] ?? null, 40), 'profilePath' => self::path($member['profile_path'] ?? null), 'episodes' => $episodes];
        };
        if (!$movie) {
            foreach (\is_array($data['created_by'] ?? null) ? \array_slice($data['created_by'], 0, 6) : [] as $creator) {
                if (\is_array($creator)) {
                    $add(['department' => 'Writing', ...$creator], 'Creator', null);
                }
            }
        }
        foreach (\is_array($credits['crew'] ?? null) ? $credits['crew'] : [] as $member) {
            if (!\is_array($member)) {
                continue;
            }
            if (\is_array($member['jobs'] ?? null)) { // série : un poste par entrée de « jobs »
                foreach ($member['jobs'] as $job) {
                    if (\is_array($job)) {
                        $add($member, $job['job'] ?? null, self::count($job['episode_count'] ?? null));
                    }
                }
            } else {
                $add($member, $member['job'] ?? null, null);
            }
        }

        $runtimes = $data['episode_run_time'] ?? null;
        $runtime = $movie ? ($data['runtime'] ?? null) : (\is_array($runtimes) ? ($runtimes[0] ?? null) : null);
        $vote = $data['vote_average'] ?? null;
        $external = $data['external_ids'] ?? null;
        $imdb = $data['imdb_id'] ?? (\is_array($external) ? ($external['imdb_id'] ?? null) : null);
        $videos ??= \is_array($data['videos'] ?? null) ? $data['videos'] : [];

        return [
            'title' => self::text($movie ? ($data['title'] ?? null) : ($data['name'] ?? null), 300),
            'originalTitle' => self::text($movie ? ($data['original_title'] ?? null) : ($data['original_name'] ?? null), 300),
            'tagline' => self::text($data['tagline'] ?? null, 300),
            'overview' => self::text($data['overview'] ?? null, 8000, multiline: true),
            'releaseDate' => self::date($movie ? ($data['release_date'] ?? null) : ($data['first_air_date'] ?? null)),
            'endDate' => $movie ? null : self::date($data['last_air_date'] ?? null),
            'runtime' => \is_int($runtime) && $runtime > 0 && $runtime < 2000 ? $runtime : null,
            'seasons' => $movie ? null : (\is_int($data['number_of_seasons'] ?? null) ? min($data['number_of_seasons'], 500) : null),
            'episodes' => $movie ? null : (\is_int($data['number_of_episodes'] ?? null) ? min($data['number_of_episodes'], 100_000) : null),
            'status' => self::text($data['status'] ?? null, 40),
            'genres' => $names($data['genres'] ?? null, 10),
            'countries' => $names($data['production_countries'] ?? null, 8),
            'companies' => $movie ? $names($data['production_companies'] ?? null, 8) : $names($data['networks'] ?? null, 8),
            'crew' => $crew,
            'cast' => $cast,
            'videos' => self::videoList($videos),
            'vote' => (\is_int($vote) || \is_float($vote)) && $vote > 0 ? round((float) $vote, 1) : null,
            'imdbId' => \is_string($imdb) && 1 === preg_match('/^tt\d{1,10}$/', $imdb) ? $imdb : null,
        ];
    }

    /** @param array<mixed> $data */
    private function replaceImages(MediaItem $item, array $data): void
    {
        $folder = $this->folders->ensure($item); // suit aussi un changement de titre
        $poster = $this->copy(self::path($data['poster_path'] ?? null), 'w500', $folder, MediaFiles::POSTER, $item->getPoster()) ?? $item->getPoster();
        $backdrop = $this->copy(self::path($data['backdrop_path'] ?? null), 'w1280', $folder, MediaFiles::BACKDROP, $item->getBackdrop()) ?? $item->getBackdrop();
        foreach ([[$item->getPoster(), $poster], [$item->getBackdrop(), $backdrop]] as [$old, $new]) {
            if (null !== $old && $old !== $new) {
                $this->files->remove($folder, $old);
            }
        }
        $item->setImages($poster, $backdrop);
    }

    /** Image TMDB copiée dans le stockage du plugin ; null si absente ou injoignable (la fiche reste utilisable). */
    private function copy(?string $path, string $size, string $folder, string $name, ?string $replace): ?string
    {
        if (null === $path) {
            return null;
        }
        try {
            $content = (string) file_get_contents($this->images->get($size, ltrim($path, '/'))['file']);

            return $this->files->store($content, $folder, '', $name, MediaFiles::isLegacy($replace) ? null : $replace);
        } catch (\Throwable $e) {
            $this->logger->warning('Médias : image TMDB non copiée.', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Vidéos YouTube / Vimeo utiles (bandes-annonces, extraits…), officielles et bandes-annonces d'abord.
     *
     * @param array<mixed> $videos
     *
     * @return list<array{key: string, site: string, name: string, type: string, official: bool, language: ?string, publishedAt: ?string}>
     */
    private static function videoList(array $videos): array
    {
        $list = [];
        foreach (\is_array($videos['results'] ?? null) ? $videos['results'] : [] as $video) {
            if (!\is_array($video)) {
                continue;
            }
            $site = $video['site'] ?? null;
            $key = $video['key'] ?? null;
            $type = $video['type'] ?? null;
            if (!\in_array($site, ['YouTube', 'Vimeo'], true) || !\is_string($key) || 1 !== preg_match('YouTube' === $site ? '/^[A-Za-z0-9_-]{6,20}$/' : '/^\d{4,12}$/', $key) || !\in_array($type, self::VIDEO_TYPES, true)) {
                continue;
            }
            $language = $video['iso_639_1'] ?? null;
            $published = $video['published_at'] ?? null;
            $list[] = [
                'key' => $key,
                'site' => $site,
                'name' => self::text($video['name'] ?? null, 200) ?: $type,
                'type' => $type,
                'official' => true === ($video['official'] ?? false),
                'language' => \is_string($language) && 1 === preg_match('/^[a-z]{2}$/', $language) ? $language : null,
                'publishedAt' => \is_string($published) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}/', $published) ? substr($published, 0, 10) : null,
            ];
        }
        usort($list, static fn (array $a, array $b): int => [$b['official'], 'Trailer' === $b['type'], $b['publishedAt'] ?? ''] <=> [$a['official'], 'Trailer' === $a['type'], $a['publishedAt'] ?? '']);

        return \array_slice($list, 0, self::MAX_VIDEOS);
    }

    private static function count(mixed $value): ?int
    {
        return \is_int($value) && $value >= 0 && $value < 100_000 ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        return \is_int($value) && $value > 0 && $value < 100_000_000 ? $value : null;
    }

    private static function path(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\/[A-Za-z0-9]{6,64}\.(?:jpg|png)$/', $value) ? $value : null;
    }

    private static function date(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** Texte borné, sans caractères de contrôle (sauf sauts de ligne si $multiline). */
    public static function text(mixed $value, int $max, bool $multiline = false): string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return mb_substr(trim((string) preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $value)), 0, $max);
    }
}
