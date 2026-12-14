<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use Plugin\Imperium\Tmdb\Service\Tmdb;

/**
 * Personnalités vues par le plugin : les réponses du service TMDB (plugin requis imperium.tmdb ^1.2) sont réduites
 * aux champs affichés, bornées et revalidées (chemins d'images, dates, identifiants IMDb) avant d'être renvoyées.
 * Exceptions : TmdbException du plugin TMDB (non configuré, introuvable, quota, indisponible).
 */
final readonly class CelebrityCatalog
{
    public const string IMAGE_PATTERN = '/^\/[A-Za-z0-9]{6,64}\.(?:jpg|png)$/';
    private const int MAX_CREDITS = 120;

    public function __construct(
        private Tmdb $tmdb,
    ) {
    }

    /** @return array{page: int, totalPages: int, results: list<array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>}>} */
    public function popular(int $page = 1): array
    {
        return self::page($this->tmdb->popularPeople($page));
    }

    /** @return array{page: int, totalPages: int, results: list<array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>}>} */
    public function search(string $query, int $page = 1): array
    {
        return self::page($this->tmdb->search('person', $query, $page));
    }

    /**
     * Fiche : biographie, dates, photos, filmographie (rôles et postes fusionnés par œuvre, plus récentes d'abord).
     *
     * @return array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>, biography: string, birthday: ?string, deathday: ?string, placeOfBirth: string, alsoKnownAs: list<string>, imdbId: ?string, photos: list<string>, credits: list<array<string, mixed>>, creditCount: int}
     */
    public function person(int $id, int $maxCredits = self::MAX_CREDITS): array
    {
        $data = $this->tmdb->person($id);
        $card = self::card($data);

        $credits = [];
        $combined = \is_array($data['combined_credits'] ?? null) ? $data['combined_credits'] : [];
        foreach (['cast' => 'character', 'crew' => 'job'] as $group => $roleKey) {
            foreach (\is_array($combined[$group] ?? null) ? \array_slice($combined[$group], 0, 500) : [] as $credit) {
                $credit = \is_array($credit) ? $credit : [];
                $media = $credit['media_type'] ?? null;
                $creditId = $credit['id'] ?? null;
                if (!\in_array($media, ['movie', 'tv'], true) || !\is_int($creditId) || $creditId < 1) {
                    continue;
                }
                $key = $media.':'.$creditId;
                $role = self::text($credit[$roleKey] ?? null, 120);
                if (isset($credits[$key])) {
                    if ('' !== $role && !\in_array($role, $credits[$key]['roles'], true) && \count($credits[$key]['roles']) < 4) {
                        $credits[$key]['roles'][] = $role;
                    }
                    continue;
                }
                $credits[$key] = [
                    'id' => $creditId,
                    'mediaType' => $media,
                    'title' => self::text($credit['title'] ?? $credit['name'] ?? null, 200),
                    'roles' => '' === $role ? [] : [$role],
                    'date' => self::date($credit['release_date'] ?? $credit['first_air_date'] ?? null),
                    'posterPath' => self::image($credit['poster_path'] ?? null),
                    'vote' => \is_int($credit['vote_average'] ?? null) || \is_float($credit['vote_average'] ?? null) ? round((float) $credit['vote_average'], 1) : null,
                    'votes' => \is_int($credit['vote_count'] ?? null) ? $credit['vote_count'] : 0,
                ];
            }
        }
        $credits = array_values(array_filter($credits, static fn (array $c): bool => '' !== $c['title']));
        // Plus récentes d'abord ; œuvres sans date (projets annoncés) en tête, comme sur TMDB.
        usort($credits, static fn (array $a, array $b): int => [null === $b['date'], $b['date'] ?? ''] <=> [null === $a['date'], $a['date'] ?? '']);

        $photos = [];
        $profiles = \is_array($data['images'] ?? null) && \is_array($data['images']['profiles'] ?? null) ? $data['images']['profiles'] : [];
        foreach (\array_slice($profiles, 0, 30) as $profile) {
            $path = \is_array($profile) ? self::image($profile['file_path'] ?? null) : null;
            if (null !== $path && !\in_array($path, $photos, true) && \count($photos) < 12) {
                $photos[] = $path;
            }
        }

        $aliases = [];
        foreach (\is_array($data['also_known_as'] ?? null) ? \array_slice($data['also_known_as'], 0, 5) : [] as $alias) {
            $alias = self::text($alias, 120);
            if ('' !== $alias) {
                $aliases[] = $alias;
            }
        }
        $externalIds = \is_array($data['external_ids'] ?? null) ? $data['external_ids'] : [];
        $imdb = $externalIds['imdb_id'] ?? $data['imdb_id'] ?? null;

        return [
            ...$card,
            'biography' => self::text($data['biography'] ?? null, 6000, multiline: true),
            'birthday' => self::date($data['birthday'] ?? null),
            'deathday' => self::date($data['deathday'] ?? null),
            'placeOfBirth' => self::text($data['place_of_birth'] ?? null, 200),
            'alsoKnownAs' => $aliases,
            // Identifiant IMDb validé : le lien est construit côté client vers imdb.com uniquement.
            'imdbId' => \is_string($imdb) && 1 === preg_match('/^nm\d{1,10}$/', $imdb) ? $imdb : null,
            'photos' => $photos,
            'credits' => \array_slice($credits, 0, max(1, $maxCredits)),
            'creditCount' => \count($credits),
        ];
    }

    /**
     * Carte d'une personnalité (listes et suivis).
     *
     * @param array<mixed> $person
     *
     * @return array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>}
     */
    public static function card(array $person): array
    {
        $knownFor = [];
        foreach (\is_array($person['known_for'] ?? null) ? \array_slice($person['known_for'], 0, 3) : [] as $work) {
            $title = \is_array($work) ? self::text($work['title'] ?? $work['name'] ?? null, 200) : '';
            if ('' !== $title) {
                $knownFor[] = $title;
            }
        }
        $id = $person['id'] ?? null;

        return [
            'id' => \is_int($id) && $id > 0 ? $id : 0,
            'name' => self::text($person['name'] ?? null, 200),
            'profilePath' => self::image($person['profile_path'] ?? null),
            'department' => self::text($person['known_for_department'] ?? null, 40),
            'knownFor' => $knownFor,
        ];
    }

    /**
     * @param array<mixed> $data
     *
     * @return array{page: int, totalPages: int, results: list<array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>}>}
     */
    private static function page(array $data): array
    {
        $results = [];
        foreach (\is_array($data['results'] ?? null) ? \array_slice($data['results'], 0, 40) : [] as $person) {
            $card = self::card(\is_array($person) ? $person : []);
            if ($card['id'] > 0 && '' !== $card['name']) {
                $results[] = $card;
            }
        }
        $page = $data['page'] ?? 1;
        $total = $data['total_pages'] ?? 1;

        return [
            'page' => \is_int($page) ? $page : 1,
            'totalPages' => \is_int($total) ? max(1, min($total, 500)) : 1, // TMDB : 500 pages au plus
            'results' => $results,
        ];
    }

    public static function image(mixed $path): ?string
    {
        return \is_string($path) && 1 === preg_match(self::IMAGE_PATTERN, $path) ? $path : null;
    }

    private static function date(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** Texte borné, sans caractères de contrôle (sauf sauts de ligne si $multiline). */
    private static function text(mixed $value, int $max, bool $multiline = false): string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $value = (string) preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $value);

        return mb_substr(trim($value), 0, $max);
    }
}
