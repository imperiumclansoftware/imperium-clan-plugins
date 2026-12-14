<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use App\Entity\User;
use App\I18n\Translator;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityCredit;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Ninjas\Service\ApiNinjas;
use Plugin\Imperium\Ninjas\Service\NinjasException;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
use Plugin\Imperium\Wikipedia\Service\WikipediaException;
use Psr\Log\LoggerInterface;

/**
 * Crée et actualise les fiches en fusionnant les sources :
 *  - TMDB (requis) : nom, biographie, dates, lieu de naissance, genre, autres noms, réseaux sociaux, filmographie, photo ;
 *  - Wikidata / Wikipédia (plugin imperium.wikipedia, facultatif) : nom de naissance, nationalités, métiers, taille,
 *    site officiel, réseaux sociaux, résumé de l'article (préféré à la biographie TMDB), catégorie Commons, portrait ;
 *  - API Ninjas (plugin imperium.ninjas, facultatif et configuré) : fortune estimée, et à défaut taille, métiers,
 *    nationalité.
 * Une source en échec n'efface rien : seules les valeurs obtenues sont appliquées, hors champs verrouillés.
 */
final readonly class CelebrityImporter
{
    private const int MAX_CREDITS = 400;
    private const array TMDB_GENDERS = [1 => 'female', 2 => 'male', 3 => 'nonbinary'];
    /** Identifiants TMDB (external_ids) → plateforme et modèle d'URL. */
    private const array TMDB_SOCIALS = [
        'instagram_id' => ['instagram', 'https://www.instagram.com/%s/'],
        'twitter_id' => ['x', 'https://x.com/%s'],
        'facebook_id' => ['facebook', 'https://www.facebook.com/%s'],
        'tiktok_id' => ['tiktok', 'https://www.tiktok.com/@%s'],
        'youtube_id' => ['youtube', 'https://www.youtube.com/@%s'],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private Tmdb $tmdb,
        private CelebrityCatalog $catalog,
        private Gallery $gallery,
        private Translator $translator,
        private LoggerInterface $logger,
        private ?Wikipedia $wikipedia = null,
        private ?ApiNinjas $ninjas = null,
    ) {
    }

    /** @return array<string, bool> sources de données utilisables sur cette instance */
    public function sources(): array
    {
        return [
            'tmdb' => $this->tmdb->isConfigured(),
            'wikipedia' => null !== $this->wikipedia,
            'ninjas' => null !== $this->ninjas && $this->ninjas->isConfigured(),
        ];
    }

    /** Fiche d'une personne TMDB : l'existante, sinon créée et remplie. */
    public function importTmdb(int $tmdbId, ?User $user): Celebrity
    {
        $existing = $this->em->getRepository(Celebrity::class)->findOneBy(['tmdbId' => $tmdbId]);
        if ($existing instanceof Celebrity) {
            return $existing;
        }
        $person = $this->tmdb->person($tmdbId); // TmdbException si introuvable : rien n'est créé
        $name = Clean::text($person['name'] ?? null, 200) ?? throw TmdbException::of(TmdbException::NOT_FOUND);
        $external = $person['external_ids'] ?? null;
        $wikidataId = self::qid(\is_array($external) ? ($external['wikidata_id'] ?? null) : null);
        // Une fiche créée depuis Wikidata peut déjà exister : elle est complétée au lieu d'être dupliquée.
        $celebrity = null === $wikidataId ? null : $this->em->getRepository(Celebrity::class)->findOneBy(['wikidataId' => $wikidataId, 'tmdbId' => null]);
        if (!$celebrity instanceof Celebrity) {
            $celebrity = new Celebrity($name, $user);
            $this->em->persist($celebrity);
        }
        $celebrity->setIdentifiers($tmdbId, $celebrity->getWikidataId() ?? $wikidataId, $celebrity->getImdbId());
        $this->refresh($celebrity, $user, portrait: true);

        return $celebrity;
    }

    /** Fiche d'une personne Wikidata (absente de TMDB) : l'existante, sinon créée et remplie. */
    public function importWikidata(string $qid, ?User $user): Celebrity
    {
        $wikipedia = $this->wikipedia ?? throw WikipediaException::of(WikipediaException::UNAVAILABLE);
        $existing = $this->em->getRepository(Celebrity::class)->findOneBy(['wikidataId' => $qid]);
        if ($existing instanceof Celebrity) {
            return $existing;
        }
        $person = $wikipedia->person($qid);
        $tmdbId = self::tmdbId($person['identifiers']['tmdb'] ?? null);
        if (null !== $tmdbId && $this->tmdb->isConfigured()) {
            return $this->importTmdb($tmdbId, $user);
        }
        $celebrity = new Celebrity(Clean::text($person['label'] ?? null, 200) ?? $qid, $user);
        $celebrity->setIdentifiers(null, $qid, null);
        $this->em->persist($celebrity);
        $this->refresh($celebrity, $user, portrait: true);

        return $celebrity;
    }

    /** Actualise depuis toutes les sources disponibles ; enregistre l'état de chacune. */
    public function refresh(Celebrity $celebrity, ?User $user = null, bool $portrait = false): void
    {
        $values = [];
        $socials = [];
        $images = [];
        $credits = null;
        $tmdbData = null;

        if (null !== $celebrity->getTmdbId()) {
            try {
                $tmdbData = $this->fromTmdb($celebrity->getTmdbId());
                $values = $tmdbData['values'];
                $socials = $tmdbData['socials'];
                $credits = $tmdbData['credits'];
                if (null !== $tmdbData['profile']) {
                    $images[] = [CelebrityImage::TMDB, $tmdbData['profile']];
                }
                if (null === $celebrity->getWikidataId() && null !== $tmdbData['wikidataId'] && !$this->wikidataTaken($tmdbData['wikidataId'], $celebrity)) {
                    $celebrity->setIdentifiers($celebrity->getTmdbId(), $tmdbData['wikidataId'], $celebrity->getImdbId());
                }
                $celebrity->setIdentifiers($celebrity->getTmdbId(), $celebrity->getWikidataId(), $tmdbData['imdbId'] ?? $celebrity->getImdbId());
                $celebrity->setReferences($tmdbData['department'], null, null);
                $celebrity->recordSource('tmdb', ['status' => 'ok']);
            } catch (TmdbException $e) {
                $celebrity->recordSource('tmdb', ['status' => 'error', 'message' => $this->translator->exception($e, Tmdb::PLUGIN)]);
            }
        }

        if (null !== $this->wikipedia) {
            try {
                $qid = $celebrity->getWikidataId();
                if (null === $qid && null !== $celebrity->getTmdbId()) {
                    $qid = $this->wikipedia->findByIdentifier('P4985', (string) $celebrity->getTmdbId());
                    if (null !== $qid && !$this->wikidataTaken($qid, $celebrity)) {
                        $celebrity->setIdentifiers($celebrity->getTmdbId(), $qid, $celebrity->getImdbId());
                    }
                }
                if (null === $qid) {
                    $celebrity->recordSource('wikipedia', ['status' => 'missing']);
                } else {
                    $wiki = $this->fromWikipedia($qid);
                    $values = self::merge($values, $wiki['values'], ['birthDate', 'deathDate', 'birthPlace', 'gender', 'name']);
                    $socials = [...$socials, ...$wiki['socials']];
                    if (null !== $wiki['image']) {
                        $images[] = [CelebrityImage::WIKIMEDIA, $wiki['image']];
                    }
                    $celebrity->setReferences(null, $wiki['wikipediaUrl'], $wiki['commonsCategory']);
                    if (null === $celebrity->getImdbId() && null !== $wiki['imdbId']) {
                        $celebrity->setIdentifiers($celebrity->getTmdbId(), $celebrity->getWikidataId(), $wiki['imdbId']);
                    }
                    $celebrity->recordSource('wikipedia', ['status' => 'ok']);
                }
            } catch (WikipediaException $e) {
                $celebrity->recordSource('wikipedia', ['status' => 'error', 'message' => $this->translator->exception($e, Wikipedia::PLUGIN)]);
            }
        }

        if (null !== $this->ninjas && $this->ninjas->isConfigured()) {
            try {
                $ninja = $this->fromNinjas(\is_string($values['name'] ?? null) ? $values['name'] : $celebrity->getName());
                if (null === $ninja) {
                    $celebrity->recordSource('ninjas', ['status' => 'missing']);
                } else {
                    $values = self::merge($values, $ninja, ['heightCm', 'occupations', 'nationalities', 'gender', 'birthDate']);
                    $celebrity->recordSource('ninjas', ['status' => 'ok']);
                }
            } catch (NinjasException $e) {
                $celebrity->recordSource('ninjas', ['status' => 'error', 'message' => $this->translator->exception($e, ApiNinjas::PLUGIN)]);
            }
        }

        if ([] !== $socials) {
            $values['socials'] = self::socials($socials);
        }
        $celebrity->sync(array_filter($values, static fn (mixed $v): bool => null !== $v && [] !== $v && '' !== $v));
        $celebrity->markSynced();
        $this->em->flush();

        if (null !== $credits) {
            $this->replaceCredits($celebrity, $credits);
        }
        if ($portrait || null === $celebrity->getPortraitId()) {
            foreach ($images as [$source, $ref]) {
                $this->gallery->enqueue($celebrity, $source, [$ref], $user);
            }
        }
    }

    /**
     * @return array{values: array<string, mixed>, socials: list<array{platform: string, handle: string, url: string, source: string}>, credits: list<array<string, mixed>>, profile: ?string, wikidataId: ?string, imdbId: ?string, department: ?string}
     */
    private function fromTmdb(int $tmdbId): array
    {
        $raw = $this->tmdb->person($tmdbId);
        $person = $this->catalog->person($tmdbId, self::MAX_CREDITS);
        $external = \is_array($raw['external_ids'] ?? null) ? $raw['external_ids'] : [];
        $socials = [];
        foreach (self::TMDB_SOCIALS as $key => [$platform, $pattern]) {
            $handle = $external[$key] ?? null;
            if (\is_string($handle) && 1 === preg_match(Clean::HANDLE_PATTERN, $handle)) {
                $url = 'youtube' === $platform && 1 === preg_match('/^UC[\w-]{22}$/', $handle) ? 'https://www.youtube.com/channel/'.$handle : \sprintf($pattern, rawurlencode($handle));
                $socials[] = ['platform' => $platform, 'handle' => $handle, 'url' => $url, 'source' => 'tmdb'];
            }
        }
        $gender = $raw['gender'] ?? null;
        $biography = '' === $person['biography'] ? null : $person['biography'];

        return [
            'values' => [
                'name' => '' === $person['name'] ? null : $person['name'],
                'alsoKnownAs' => $person['alsoKnownAs'],
                'biography' => $biography,
                'biographySource' => null === $biography ? null : 'tmdb',
                'birthDate' => $person['birthday'],
                'deathDate' => $person['deathday'],
                'birthPlace' => '' === $person['placeOfBirth'] ? null : $person['placeOfBirth'],
                'gender' => \is_int($gender) ? (self::TMDB_GENDERS[$gender] ?? null) : null,
                'website' => Clean::url($raw['homepage'] ?? null),
            ],
            'socials' => $socials,
            'credits' => $person['credits'],
            'profile' => $person['profilePath'],
            'wikidataId' => self::qid($external['wikidata_id'] ?? null),
            'imdbId' => $person['imdbId'],
            'department' => '' === $person['department'] ? null : $person['department'],
        ];
    }

    /**
     * @return array{values: array<string, mixed>, socials: list<array{platform: string, handle: string, url: string, source: string}>, image: ?string, wikipediaUrl: ?string, commonsCategory: ?string, imdbId: ?string}
     */
    private function fromWikipedia(string $qid): array
    {
        \assert(null !== $this->wikipedia);
        $person = $this->wikipedia->person($qid);
        $biography = null;
        $article = $person['wikipedia'];
        if (null !== $article) {
            try {
                $biography = Clean::text($this->wikipedia->summary($article['title'], $article['language'])['extract'], 8000, multiline: true);
            } catch (WikipediaException $e) {
                $this->logger->info('Résumé Wikipédia indisponible.', ['qid' => $qid, 'error' => $e->getMessage()]);
            }
        }
        $imdb = $person['identifiers']['imdb'] ?? null;

        return [
            'values' => [
                'name' => Clean::text($person['label'], 200),
                'birthName' => Clean::text($person['birthName'], 200),
                'biography' => $biography,
                'biographySource' => null === $biography ? null : 'wikipedia',
                'birthDate' => Clean::date($person['birthDate']),
                'deathDate' => Clean::date($person['deathDate']),
                'birthPlace' => Clean::text($person['birthPlace'], 200),
                'gender' => \in_array($person['gender'], Celebrity::GENDERS, true) ? $person['gender'] : null,
                'nationalities' => Clean::list($person['citizenship'], 6, 100),
                'occupations' => Clean::list($person['occupations'], 12, 100),
                'heightCm' => \is_int($person['heightCm']) && $person['heightCm'] > 50 && $person['heightCm'] < 260 ? $person['heightCm'] : null,
                'website' => Clean::url($person['website']),
            ],
            'socials' => array_map(static fn (array $s): array => [...$s, 'source' => 'wikidata'], $person['socials']),
            'image' => $person['image'],
            'wikipediaUrl' => null === $article ? null : Clean::url($article['url']),
            'commonsCategory' => Clean::text($person['commonsCategory'], 250),
            'imdbId' => \is_string($imdb) && 1 === preg_match('/^nm\d{1,10}$/', $imdb) ? $imdb : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function fromNinjas(string $name): ?array
    {
        \assert(null !== $this->ninjas);
        $wanted = mb_strtolower(trim($name));
        foreach ($this->ninjas->celebrity($name) as $row) {
            if (!\is_string($row['name'] ?? null) || mb_strtolower(trim($row['name'])) !== $wanted) {
                continue;
            }
            $height = $row['height'] ?? null;
            $worth = $row['net_worth'] ?? null;
            $nationality = $row['nationality'] ?? null;
            $occupations = [];
            foreach (\is_array($row['occupation'] ?? null) ? \array_slice($row['occupation'], 0, 12) : [] as $occupation) {
                if (\is_string($occupation) && 1 === preg_match('/^[a-z_]{2,60}$/', $occupation)) {
                    $occupations[] = ucfirst(str_replace('_', ' ', $occupation));
                }
            }
            $gender = $row['gender'] ?? null;

            return [
                'netWorthUsd' => \is_int($worth) || \is_float($worth) ? max(0, (int) $worth) : null,
                'heightCm' => \is_int($height) || \is_float($height) ? ((int) round($height * 100) ?: null) : null,
                'occupations' => $occupations,
                'nationalities' => \is_string($nationality) && 1 === preg_match('/^[a-z]{2}$/', $nationality)
                    ? [\Locale::getDisplayRegion('-'.strtoupper($nationality), $this->translator->locale()) ?: strtoupper($nationality)]
                    : [],
                'gender' => \in_array($gender, ['male', 'female'], true) ? $gender : null,
                'birthDate' => Clean::date($row['birthday'] ?? null),
            ];
        }

        return null;
    }

    /** @param list<array<string, mixed>> $credits */
    private function replaceCredits(Celebrity $celebrity, array $credits): void
    {
        $this->em->createQueryBuilder()->delete(CelebrityCredit::class, 'c')
            ->where('c.celebrity = :celebrity')->andWhere('c.source = :source')
            ->setParameter('celebrity', $celebrity->getId(), 'uuid')->setParameter('source', CelebrityCredit::TMDB)
            ->getQuery()->execute();
        foreach ($credits as $credit) {
            $title = Clean::text($credit['title'] ?? null, 300);
            if (null === $title || !\is_int($credit['id'] ?? null) || !\in_array($credit['mediaType'] ?? null, ['movie', 'tv'], true)) {
                continue;
            }
            $this->em->persist(new CelebrityCredit(
                $celebrity, CelebrityCredit::TMDB, $credit['mediaType'], $title, $credit['id'], null,
                Clean::date($credit['date'] ?? null),
                Clean::list($credit['roles'] ?? [], 4, 120),
                CelebrityCatalog::image($credit['posterPath'] ?? null),
                \is_float($credit['vote'] ?? null) ? $credit['vote'] : null,
                \is_int($credit['votes'] ?? null) ? $credit['votes'] : 0,
            ));
        }
        $this->em->flush();
    }

    /**
     * Complète $base avec $extra : les champs de $keepBase restent ceux de $base quand ils y sont renseignés ;
     * les autres prennent la valeur de $extra quand elle est renseignée.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $extra
     * @param list<string>         $keepBase
     *
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $extra, array $keepBase): array
    {
        foreach ($extra as $field => $value) {
            if (null === $value || [] === $value || '' === $value) {
                continue;
            }
            if (\in_array($field, $keepBase, true) && null !== ($base[$field] ?? null) && [] !== $base[$field]) {
                continue;
            }
            if ('biographySource' === $field && null === ($extra['biography'] ?? null)) {
                continue;
            }
            $base[$field] = $value;
        }

        return $base;
    }

    /**
     * Réseaux dédoublonnés (plateforme + identifiant sans casse), 20 au plus.
     *
     * @param list<array{platform: string, handle: string, url: string, source: string}> $socials
     *
     * @return list<array{platform: string, handle: string, url: string, source: string}>
     */
    public static function socials(array $socials): array
    {
        $out = [];
        foreach ($socials as $social) {
            $key = $social['platform'].':'.mb_strtolower(ltrim($social['handle'], '@'));
            if (!isset($out[$key]) && null !== Clean::url($social['url'])) {
                $out[$key] = $social;
            }
        }

        return \array_slice(array_values($out), 0, 20);
    }

    private function wikidataTaken(string $qid, Celebrity $celebrity): bool
    {
        $other = $this->em->getRepository(Celebrity::class)->findOneBy(['wikidataId' => $qid]);

        return $other instanceof Celebrity && !$other->getId()->equals($celebrity->getId());
    }

    private static function qid(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^Q[1-9]\d{0,11}$/', $value) ? $value : null;
    }

    private static function tmdbId(mixed $value): ?int
    {
        return \is_string($value) && 1 === preg_match('/^[1-9]\d{0,8}$/', $value) ? (int) $value : null;
    }
}
