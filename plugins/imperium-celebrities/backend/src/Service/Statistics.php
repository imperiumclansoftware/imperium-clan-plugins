<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityCredit;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;

/**
 * Statistiques des fiches pour les widgets du tableau de bord. Chaque statistique renvoie des catégories (`labels`,
 * codes ou textes bruts que le front met en forme) et des séries de valeurs alignées sur elles ; `total` = nombre de
 * fiches prises en compte. Les calculs sur les personnes sont des fonctions pures (testables sans base).
 *
 * @phpstan-type Person array{name: string, gender: ?string, birthDate: ?string, deathDate: ?string, heightCm: ?int, nationalities: list<string>, occupations: list<string>, department: ?string, netWorthUsd: ?string, portraitId: mixed, biography: ?string, socials: array<mixed>}
 * @phpstan-type Chart array{labels: list<string>, series: list<array{key: string, values: list<int|float>}>, total: int}
 */
final readonly class Statistics
{
    public const array STATS = ['ages', 'genders', 'nationalities', 'heights', 'decades', 'months', 'occupations', 'departments', 'net-worth', 'credits', 'gallery', 'completeness'];

    /** Fiches lues au plus (statistiques d'un tableau de bord, pas d'un export). */
    public const int MAX_PEOPLE = 20000;
    public const int TOP = 10;
    private const int MAX_CATEGORIES = 60;
    private const array GENDERS = ['female', 'male'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return Chart|array<string, mixed> */
    public function get(string $stat, \DateTimeImmutable $today): array
    {
        return match ($stat) {
            'summary' => self::summary($this->people(), $today, $this->imageCount()),
            'credits' => $this->credits(),
            'gallery' => $this->gallery(),
            default => self::compute($stat, $this->people(), $today),
        };
    }

    /**
     * @param list<Person> $people
     *
     * @return Chart
     */
    public static function compute(string $stat, array $people, \DateTimeImmutable $today): array
    {
        return match ($stat) {
            'ages' => self::ages($people, $today),
            'genders' => self::genders($people),
            'nationalities' => self::ranking($people, static fn (array $p): array => $p['nationalities'], self::MAX_CATEGORIES),
            'heights' => self::heights($people),
            'decades' => self::decades($people),
            'months' => self::months($people),
            'occupations' => self::ranking($people, static fn (array $p): array => $p['occupations'], self::TOP),
            'departments' => self::ranking($people, static fn (array $p): array => null === $p['department'] ? [] : [$p['department']], self::MAX_CATEGORIES),
            'net-worth' => self::netWorth($people),
            'completeness' => self::completeness($people),
            default => throw new \InvalidArgumentException('Statistique inconnue.'),
        };
    }

    /** Âge révolu à `today`, ou null sans date de naissance complète (ou à la date de décès si elle est connue). */
    public static function age(?string $birthDate, ?string $until, \DateTimeImmutable $today): ?int
    {
        $birth = self::date($birthDate);
        if (null === $birth) {
            return null;
        }
        $end = null === $until ? $today : self::date($until);
        if (null === $end || $end < $birth) {
            return null;
        }

        return $birth->diff($end)->y;
    }

    /**
     * Pyramide des âges des personnes en vie : tranches de 10 ans (« 90+ » en haut), une série par genre ; les autres
     * genres et les genres inconnus forment la série `other`, omise si elle est vide.
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function ages(array $people, \DateTimeImmutable $today): array
    {
        $buckets = [];
        $total = 0;
        foreach ($people as $p) {
            if (null !== $p['deathDate']) {
                continue;
            }
            $age = self::age($p['birthDate'], null, $today);
            if (null === $age) {
                continue;
            }
            $bucket = min(9, intdiv($age, 10));
            $buckets[$bucket][self::genderKey($p['gender'])] = ($buckets[$bucket][self::genderKey($p['gender'])] ?? 0) + 1;
            ++$total;
        }
        $labels = [];
        $values = ['male' => [], 'female' => [], 'other' => []];
        for ($b = 9; $b >= 0; --$b) {
            $labels[] = 9 === $b ? '90+' : ($b * 10).'–'.($b * 10 + 9);
            foreach ($values as $key => $_) {
                $values[$key][] = $buckets[$b][$key] ?? 0;
            }
        }

        return ['labels' => $labels, 'series' => self::series($values), 'total' => $total];
    }

    /**
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function genders(array $people): array
    {
        $counts = [];
        foreach ($people as $p) {
            $key = $p['gender'] ?? 'unknown';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        // Ordre fixe (couleurs identiques d'un graphique à l'autre : hommes, femmes, puis les autres).
        $order = array_flip(['male', 'female', 'nonbinary', 'other', 'unknown']);
        uksort($counts, static fn (string|int $a, string|int $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return ['labels' => array_map('strval', array_keys($counts)), 'series' => [['key' => 'count', 'values' => array_values($counts)]], 'total' => \count($people)];
    }

    /**
     * Classement des valeurs d'une liste (une personne compte une fois par valeur distincte), décroissant puis
     * alphabétique, `max` catégories au plus.
     *
     * @param list<Person>                   $people
     * @param callable(Person): list<string> $values
     *
     * @return Chart
     */
    private static function ranking(array $people, callable $values, int $max): array
    {
        $counts = [];
        $total = 0;
        foreach ($people as $p) {
            $list = array_unique(array_filter(array_map(static fn (string $v): string => trim($v), $values($p)), static fn (string $v): bool => '' !== $v));
            if ([] === $list) {
                continue;
            }
            ++$total;
            foreach ($list as $v) {
                $counts[$v] = ($counts[$v] ?? 0) + 1;
            }
        }
        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);
        $counts = \array_slice($counts, 0, $max, true);

        return ['labels' => array_map('strval', array_keys($counts)), 'series' => [['key' => 'count', 'values' => array_values($counts)]], 'total' => $total];
    }

    /**
     * Tailles par tranches de 5 cm, une série par genre, hommes puis femmes (`other` omise si vide).
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function heights(array $people): array
    {
        $bins = [];
        foreach ($people as $p) {
            $h = $p['heightCm'];
            if (null === $h || $h < 50 || $h > 260) {
                continue;
            }
            $bin = intdiv($h, 5) * 5;
            $bins[$bin][self::genderKey($p['gender'])] = ($bins[$bin][self::genderKey($p['gender'])] ?? 0) + 1;
        }
        if ([] === $bins) {
            return ['labels' => [], 'series' => [], 'total' => 0];
        }
        $labels = [];
        $values = ['male' => [], 'female' => [], 'other' => []];
        $total = 0;
        for ($bin = min(array_keys($bins)); $bin <= max(array_keys($bins)); $bin += 5) {
            $labels[] = $bin.'–'.($bin + 4);
            foreach ($values as $key => $_) {
                $values[$key][] = $bins[$bin][$key] ?? 0;
                $total += $bins[$bin][$key] ?? 0;
            }
        }

        return ['labels' => $labels, 'series' => self::series($values), 'total' => $total];
    }

    /**
     * Décennies de naissance (sans trou entre la première et la dernière).
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function decades(array $people): array
    {
        $counts = [];
        foreach ($people as $p) {
            if (null !== $p['birthDate'] && preg_match('/^(\d{4})/', $p['birthDate'], $m)) {
                $decade = intdiv((int) $m[1], 10) * 10;
                $counts[$decade] = ($counts[$decade] ?? 0) + 1;
            }
        }
        if ([] === $counts) {
            return ['labels' => [], 'series' => [], 'total' => 0];
        }
        $labels = [];
        $values = [];
        for ($d = min(array_keys($counts)); $d <= max(array_keys($counts)); $d += 10) {
            $labels[] = (string) $d;
            $values[] = $counts[$d] ?? 0;
        }

        return ['labels' => $labels, 'series' => [['key' => 'count', 'values' => $values]], 'total' => array_sum($counts)];
    }

    /**
     * Mois de naissance, de 1 (janvier) à 12.
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function months(array $people): array
    {
        $values = array_fill(0, 12, 0);
        foreach ($people as $p) {
            if (null !== self::date($p['birthDate'])) {
                ++$values[(int) substr((string) $p['birthDate'], 5, 2) - 1];
            }
        }

        return ['labels' => array_map('strval', range(1, 12)), 'series' => [['key' => 'count', 'values' => array_values($values)]], 'total' => array_sum($values)];
    }

    /**
     * Plus grandes fortunes (en dollars), TOP au plus.
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function netWorth(array $people): array
    {
        $rows = [];
        foreach ($people as $p) {
            if (null !== $p['netWorthUsd'] && (int) $p['netWorthUsd'] > 0) {
                $rows[] = [$p['name'], (int) $p['netWorthUsd']];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
        $top = \array_slice($rows, 0, self::TOP);

        return ['labels' => array_column($top, 0), 'series' => [['key' => 'usd', 'values' => array_column($top, 1)]], 'total' => \count($rows)];
    }

    /**
     * Part des fiches (en %) où chaque information est renseignée.
     *
     * @param list<Person> $people
     *
     * @return Chart
     */
    private static function completeness(array $people): array
    {
        $fields = ['portrait', 'biography', 'birthDate', 'gender', 'nationalities', 'heightCm', 'occupations', 'socials', 'netWorthUsd'];
        $filled = array_fill_keys($fields, 0);
        foreach ($people as $p) {
            $present = [
                'portrait' => null !== $p['portraitId'],
                'biography' => null !== $p['biography'] && '' !== trim($p['biography']),
                'birthDate' => null !== self::date($p['birthDate']),
                'gender' => null !== $p['gender'],
                'nationalities' => [] !== $p['nationalities'],
                'heightCm' => null !== $p['heightCm'],
                'occupations' => [] !== $p['occupations'],
                'socials' => [] !== $p['socials'],
                'netWorthUsd' => null !== $p['netWorthUsd'],
            ];
            foreach ($present as $field => $yes) {
                $filled[$field] += $yes ? 1 : 0;
            }
        }
        $n = \count($people);
        $values = array_map(static fn (int $count): float => 0 === $n ? 0.0 : round(100 * $count / $n, 1), array_values($filled));

        return ['labels' => $fields, 'series' => [['key' => 'percent', 'values' => $values]], 'total' => $n];
    }

    /**
     * Chiffres clés : effectifs, âges (en vie), tailles moyennes par genre, nationalités distinctes, images.
     *
     * @param list<Person> $people
     *
     * @return array<string, mixed>
     */
    public static function summary(array $people, \DateTimeImmutable $today, int $images): array
    {
        $ages = [];
        $heights = ['female' => [], 'male' => []];
        $genders = ['female' => 0, 'male' => 0, 'other' => 0];
        $nationalities = [];
        $deceased = 0;
        foreach ($people as $p) {
            ++$genders[self::genderKey($p['gender'])];
            if (null !== $p['deathDate']) {
                ++$deceased;
            } elseif (null !== ($age = self::age($p['birthDate'], null, $today))) {
                $ages[] = $age;
            }
            if (null !== $p['heightCm'] && \in_array($p['gender'], self::GENDERS, true)) {
                $heights[$p['gender']][] = $p['heightCm'];
            }
            foreach ($p['nationalities'] as $n) {
                $nationalities[$n] = true;
            }
        }
        sort($ages);
        $count = \count($ages);
        $median = 0 === $count ? null : ($count % 2 ? (float) $ages[intdiv($count, 2)] : ($ages[$count / 2 - 1] + $ages[$count / 2]) / 2);

        return [
            'total' => \count($people),
            'living' => \count($people) - $deceased,
            'deceased' => $deceased,
            'genders' => $genders,
            'averageAge' => 0 === $count ? null : round(array_sum($ages) / $count, 1),
            'medianAge' => $median,
            'youngest' => $ages[0] ?? null,
            'oldest' => 0 === $count ? null : $ages[$count - 1],
            'averageHeight' => array_map(static fn (array $h): ?float => [] === $h ? null : round(array_sum($h) / \count($h), 1), $heights),
            'nationalities' => \count($nationalities),
            'images' => $images,
        ];
    }

    /** @return list<Person> */
    private function people(): array
    {
        /** @var list<Person> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('c.name', 'c.gender', 'c.birthDate', 'c.deathDate', 'c.heightCm', 'c.nationalities', 'c.occupations', 'c.department', 'c.netWorthUsd', 'c.portraitId', 'c.biography', 'c.socials')
            ->from(Celebrity::class, 'c')->orderBy('c.sortName', 'ASC')
            ->setMaxResults(self::MAX_PEOPLE)->getQuery()->getArrayResult();

        return $rows;
    }

    private function imageCount(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(i.id)')->from(CelebrityImage::class, 'i')
            ->where('i.status = :ready')->setParameter('ready', CelebrityImage::READY)->getQuery()->getSingleScalarResult();
    }

    /**
     * Filmographies les plus longues (œuvres TMDB et rattachements manuels).
     *
     * @return Chart
     */
    private function credits(): array
    {
        /** @var list<array{name: string, n: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()->select('c.name', 'COUNT(cr.id) AS n')
            ->from(CelebrityCredit::class, 'cr')->join('cr.celebrity', 'c')
            ->groupBy('c.id', 'c.name')->orderBy('n', 'DESC')->addOrderBy('c.name', 'ASC')
            ->setMaxResults(self::TOP)->getQuery()->getArrayResult();
        $total = (int) $this->em->createQueryBuilder()->select('COUNT(DISTINCT IDENTITY(cr.celebrity))')
            ->from(CelebrityCredit::class, 'cr')->getQuery()->getSingleScalarResult();

        return ['labels' => array_column($rows, 'name'), 'series' => [['key' => 'count', 'values' => array_map('intval', array_column($rows, 'n'))]], 'total' => $total];
    }

    /**
     * Images de la galerie par source.
     *
     * @return Chart
     */
    private function gallery(): array
    {
        /** @var list<array{source: string, n: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()->select('i.source', 'COUNT(i.id) AS n')
            ->from(CelebrityImage::class, 'i')->where('i.status = :ready')->setParameter('ready', CelebrityImage::READY)
            ->groupBy('i.source')->orderBy('n', 'DESC')->getQuery()->getArrayResult();
        $values = array_map('intval', array_column($rows, 'n'));

        return ['labels' => array_column($rows, 'source'), 'series' => [['key' => 'count', 'values' => $values]], 'total' => array_sum($values)];
    }

    /**
     * @param array<string, list<int>> $values
     *
     * @return list<array{key: string, values: list<int|float>}>
     */
    private static function series(array $values): array
    {
        $series = [];
        foreach ($values as $key => $list) {
            if ('other' !== $key || array_sum($list) > 0) {
                $series[] = ['key' => $key, 'values' => $list];
            }
        }

        return $series;
    }

    /** @return 'female'|'male'|'other' */
    private static function genderKey(?string $gender): string
    {
        return match ($gender) {
            'female' => 'female',
            'male' => 'male',
            default => 'other',
        };
    }

    private static function date(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return new \DateTimeImmutable($value);
    }
}
