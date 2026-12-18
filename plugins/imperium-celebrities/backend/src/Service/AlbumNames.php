<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

/**
 * Rapprochement entre les noms d'albums Immich et des personnes (calculs purs, sans appel réseau).
 *
 * Un album « Emma Watson », « Emma Watson (2019) » ou « emma_watson 📸 » donne le nom « Emma Watson » ; un album
 * « Vacances 2019 », « Photos de famille et amis » ou « 2024-06 » ne donne rien. Deux noms correspondent quand leurs
 * clés (minuscules, sans accents ni ponctuation) sont égales : « Penélope Cruz » = « penelope cruz ».
 */
final class AlbumNames
{
    public const int MAX_WORDS = 5;

    /** Nom de personne plausible tiré d'un nom d'album, ou null. */
    public static function personName(string $album): ?string
    {
        // Précisions entre parenthèses ou crochets, puis séparateurs usuels des noms de dossiers.
        $name = preg_replace('/[(\[{][^)\]}]*[)\]}]/u', ' ', $album) ?? '';
        $name = str_replace(['_', '+'], ' ', $name);
        // Année ou date en fin de nom : « Emma Watson - 2019 », « Emma Watson 2019-06 ».
        $name = preg_replace('/[\s\-–—,:|]+\d{2,4}(?:[\-\/.]\d{1,2}){0,2}\s*$/u', '', $name) ?? '';
        // Emojis et symboles, puis tirets ou points isolés en bordure.
        $name = preg_replace('/[^\p{L}\p{M}\p{N}\s\'’.\-]/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '', " \t\n\r\0\x0B-.'’");
        if ('' === $name || preg_match('/\p{N}/u', $name) || mb_strlen($name) > 100) {
            return null;
        }
        $words = explode(' ', $name);
        if (\count($words) > self::MAX_WORDS || preg_match_all('/\p{L}/u', $name) < 3) {
            return null;
        }
        // Un album entièrement en minuscules ou en majuscules est remis en forme (« emma watson » → « Emma Watson »).
        if ($name === mb_strtolower($name) || $name === mb_strtoupper($name)) {
            $name = mb_convert_case($name, \MB_CASE_TITLE);
        }

        return $name;
    }

    /** Clé de comparaison : minuscules, sans accents, lettres et chiffres séparés par une espace. */
    public static function key(string $name): string
    {
        $name = \Normalizer::normalize($name, \Normalizer::FORM_KD);
        $name = preg_replace('/\p{M}+/u', '', \is_string($name) ? $name : '') ?? '';
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name)) ?? '';

        return trim($name);
    }

    public static function same(string $a, string $b): bool
    {
        $a = self::key($a);

        return '' !== $a && $a === self::key($b);
    }

    /**
     * Personne retenue parmi les résultats d'une recherche TMDB (triés par popularité) : la première dont le nom
     * correspond exactement. `ambiguous` signale d'autres homonymes exacts, à faire vérifier par le membre.
     *
     * @param list<array{id: int, name: string}> $results
     *
     * @return array{match: ?int, ambiguous: bool}
     */
    public static function pick(string $name, array $results): array
    {
        $exact = array_values(array_filter($results, static fn (array $r): bool => self::same($name, $r['name'])));

        return ['match' => $exact[0]['id'] ?? null, 'ambiguous' => \count($exact) > 1];
    }
}
