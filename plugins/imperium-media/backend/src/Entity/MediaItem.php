<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Entity;

use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Fiche locale d'un film ou d'une série TV. Importée depuis TMDB puis modifiable : un champ modifié à la main est
 * « verrouillé » et n'est plus écrasé par les actualisations.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_media_item')]
#[ORM\UniqueConstraint(name: 'plugin_imperium_media_item_tmdb', columns: ['kind', 'tmdb_id'])]
#[ORM\UniqueConstraint(name: 'plugin_imperium_media_item_folder', columns: ['folder'])]
#[ORM\Index(name: 'plugin_imperium_media_item_title', columns: ['kind', 'sort_title'])]
class MediaItem
{
    public const string MOVIE = 'movie';
    public const string TV = 'tv';
    public const array KINDS = [self::MOVIE, self::TV];
    /** Champs modifiables à la main (et donc verrouillables). */
    public const array EDITABLE = ['title', 'originalTitle', 'tagline', 'overview', 'releaseDate', 'endDate', 'runtime', 'seasons', 'episodes', 'status', 'genres'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(nullable: true)]
    private ?int $tmdbId = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $imdbId = null;

    #[ORM\Column(length: 300)]
    private string $sortTitle = '';

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $originalTitle = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $tagline = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $overview = null;

    /** Sortie (film) ou première diffusion (série) : AAAA-MM-JJ. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $releaseDate = null;

    /** Dernière diffusion (série). */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $endDate = null;

    /** Durée en minutes (série : durée d'un épisode). */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $runtime = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $seasons = null;

    #[ORM\Column(nullable: true)]
    private ?int $episodes = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $status = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $genres = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $countries = [];

    /** @var list<string> sociétés de production (film) ou chaînes (série) */
    #[ORM\Column(type: Types::JSON)]
    private array $companies = [];

    /** @var list<array{name: string, tmdbId: ?int, job: string, department: string, profilePath: ?string, episodes: ?int}> équipe technique (poste et département TMDB, en anglais ; episodes : séries) */
    #[ORM\Column(type: Types::JSON)]
    private array $crew = [];

    /** @var list<array{name: string, tmdbId: ?int, character: string, profilePath: ?string, episodes: ?int}> */
    #[ORM\Column(name: 'cast_members', type: Types::JSON)] // « cast » est un mot réservé de PostgreSQL
    private array $cast = [];

    /** @var list<array{key: string, site: string, name: string, type: string, official: bool, language: ?string, publishedAt: ?string}> bandes-annonces et extraits (YouTube, Vimeo) */
    #[ORM\Column(type: Types::JSON)]
    private array $videos = [];

    #[ORM\Column(nullable: true)]
    private ?float $vote = null;

    /** Affiche et fond, relatifs au dossier de l'œuvre (« Affiche.jpg ») ; ancien format : nom UUID dans images/. */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $poster = null;

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $backdrop = null;

    /** Dossier de l'œuvre dans le stockage du plugin (« Films/Inception (2010) »), lisible ; suit le titre. */
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $folder = null;

    /** @var list<string> champs modifiés à la main, conservés lors des actualisations */
    #[ORM\Column(type: Types::JSON)]
    private array $lockedFields = [];

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $syncedAt = null;

    public function __construct(
        #[ORM\Column(length: 8)]
        private string $kind,
        #[ORM\Column(length: 300)]
        private string $title,
        ?User $createdBy,
    ) {
        if (!\in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Type de média inconnu.');
        }
        $this->id = Uuid::v7();
        $this->createdBy = $createdBy;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->setTitle($title);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getTmdbId(): ?int
    {
        return $this->tmdbId;
    }

    public function setTmdbId(?int $tmdbId): void
    {
        $this->tmdbId = $tmdbId;
    }

    public function getImdbId(): ?string
    {
        return $this->imdbId;
    }

    public function setImdbId(?string $imdbId): void
    {
        $this->imdbId = $imdbId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
        $this->sortTitle = mb_strtolower($title);
    }

    public function getOriginalTitle(): ?string
    {
        return $this->originalTitle;
    }

    public function getTagline(): ?string
    {
        return $this->tagline;
    }

    public function getOverview(): ?string
    {
        return $this->overview;
    }

    public function getReleaseDate(): ?string
    {
        return $this->releaseDate;
    }

    public function getYear(): ?int
    {
        return null === $this->releaseDate ? null : (int) substr($this->releaseDate, 0, 4);
    }

    public function getEndDate(): ?string
    {
        return $this->endDate;
    }

    public function getRuntime(): ?int
    {
        return $this->runtime;
    }

    public function getSeasons(): ?int
    {
        return $this->seasons;
    }

    public function getEpisodes(): ?int
    {
        return $this->episodes;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    /** @return list<string> */
    public function getGenres(): array
    {
        return $this->genres;
    }

    /** @return list<string> */
    public function getCountries(): array
    {
        return $this->countries;
    }

    /** @return list<string> */
    public function getCompanies(): array
    {
        return $this->companies;
    }

    /** @return list<array{name: string, tmdbId: ?int, job: string, department: string, profilePath: ?string, episodes: ?int}> */
    public function getCrew(): array
    {
        return $this->crew;
    }

    /** @return list<array{name: string, tmdbId: ?int, character: string, profilePath: ?string, episodes: ?int}> */
    public function getCast(): array
    {
        return $this->cast;
    }

    /** @return list<array{key: string, site: string, name: string, type: string, official: bool, language: ?string, publishedAt: ?string}> */
    public function getVideos(): array
    {
        return $this->videos;
    }

    public function getVote(): ?float
    {
        return $this->vote;
    }

    public function getPoster(): ?string
    {
        return $this->poster;
    }

    public function getBackdrop(): ?string
    {
        return $this->backdrop;
    }

    public function getFolder(): ?string
    {
        return $this->folder;
    }

    public function setFolder(?string $folder): void
    {
        $this->folder = $folder;
    }

    public function setImages(?string $poster, ?string $backdrop): void
    {
        $this->poster = $poster;
        $this->backdrop = $backdrop;
    }

    /** @return list<string> */
    public function getLockedFields(): array
    {
        return $this->lockedFields;
    }

    public function isLocked(string $field): bool
    {
        return \in_array($field, $this->lockedFields, true);
    }

    /** @param list<string> $fields */
    public function unlock(array $fields): void
    {
        $this->lockedFields = array_values(array_diff($this->lockedFields, $fields));
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getSyncedAt(): ?\DateTimeImmutable
    {
        return $this->syncedAt;
    }

    /**
     * Valeurs d'une source externe : seuls les champs non verrouillés changent.
     *
     * @param array<string, mixed> $values champs de EDITABLE + countries, companies, crew, cast, videos, vote, imdbId
     */
    public function sync(array $values): void
    {
        foreach ($values as $field => $value) {
            if (!$this->isLocked($field)) {
                $this->assign($field, $value);
            }
        }
        $this->syncedAt = $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * Modification manuelle : les champs qui changent réellement sont verrouillés.
     *
     * @param array<string, mixed> $values champs de EDITABLE
     */
    public function edit(array $values): void
    {
        foreach ($values as $field => $value) {
            if (!\in_array($field, self::EDITABLE, true)) {
                continue;
            }
            $before = $this->{$field};
            $this->assign($field, $value);
            if ($before !== $this->{$field} && !$this->isLocked($field)) {
                $this->lockedFields[] = $field;
            }
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    private function assign(string $field, mixed $value): void
    {
        match ($field) {
            'title' => \is_string($value) && '' !== $value ? $this->setTitle($value) : null,
            'originalTitle' => $this->originalTitle = \is_string($value) && '' !== $value ? $value : null,
            'tagline' => $this->tagline = \is_string($value) && '' !== $value ? $value : null,
            'overview' => $this->overview = \is_string($value) && '' !== $value ? $value : null,
            'releaseDate' => $this->releaseDate = \is_string($value) && '' !== $value ? $value : null,
            'endDate' => $this->endDate = \is_string($value) && '' !== $value ? $value : null,
            'runtime' => $this->runtime = \is_int($value) ? $value : null,
            'seasons' => $this->seasons = \is_int($value) ? $value : null,
            'episodes' => $this->episodes = \is_int($value) ? $value : null,
            'status' => $this->status = \is_string($value) && '' !== $value ? $value : null,
            'genres' => $this->genres = \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [],
            'countries' => $this->countries = \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [],
            'companies' => $this->companies = \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [],
            'crew' => $this->crew = self::crewOf($value),
            'cast' => $this->cast = self::castOf($value),
            'videos' => $this->videos = self::videosOf($value),
            'vote' => $this->vote = \is_float($value) || \is_int($value) ? (float) $value : null,
            'imdbId' => $this->imdbId = \is_string($value) && '' !== $value ? $value : null,
            default => throw new \InvalidArgumentException('Champ inconnu : '.$field),
        };
    }

    public function getSortTitle(): string
    {
        return $this->sortTitle;
    }

    /** @return list<array{name: string, tmdbId: ?int, job: string, department: string, profilePath: ?string, episodes: ?int}> */
    private static function crewOf(mixed $value): array
    {
        $crew = [];
        foreach (\is_array($value) ? $value : [] as $member) {
            if (\is_array($member) && \is_string($member['name'] ?? null) && \is_string($member['job'] ?? null)) {
                $crew[] = [
                    'name' => $member['name'],
                    'tmdbId' => \is_int($member['tmdbId'] ?? null) ? $member['tmdbId'] : null,
                    'job' => $member['job'],
                    'department' => \is_string($member['department'] ?? null) ? $member['department'] : '',
                    'profilePath' => \is_string($member['profilePath'] ?? null) ? $member['profilePath'] : null,
                    'episodes' => \is_int($member['episodes'] ?? null) ? $member['episodes'] : null,
                ];
            }
        }

        return $crew;
    }

    /** @return list<array{name: string, tmdbId: ?int, character: string, profilePath: ?string, episodes: ?int}> */
    private static function castOf(mixed $value): array
    {
        $cast = [];
        foreach (\is_array($value) ? $value : [] as $member) {
            if (\is_array($member) && \is_string($member['name'] ?? null)) {
                $cast[] = [
                    'name' => $member['name'],
                    'tmdbId' => \is_int($member['tmdbId'] ?? null) ? $member['tmdbId'] : null,
                    'character' => \is_string($member['character'] ?? null) ? $member['character'] : '',
                    'profilePath' => \is_string($member['profilePath'] ?? null) ? $member['profilePath'] : null,
                    'episodes' => \is_int($member['episodes'] ?? null) ? $member['episodes'] : null,
                ];
            }
        }

        return $cast;
    }

    /** @return list<array{key: string, site: string, name: string, type: string, official: bool, language: ?string, publishedAt: ?string}> */
    private static function videosOf(mixed $value): array
    {
        $videos = [];
        foreach (\is_array($value) ? $value : [] as $video) {
            if (\is_array($video) && \is_string($video['key'] ?? null) && \in_array($video['site'] ?? null, ['YouTube', 'Vimeo'], true) && \is_string($video['name'] ?? null) && \is_string($video['type'] ?? null)) {
                $videos[] = [
                    'key' => $video['key'],
                    'site' => $video['site'],
                    'name' => $video['name'],
                    'type' => $video['type'],
                    'official' => true === ($video['official'] ?? false),
                    'language' => \is_string($video['language'] ?? null) ? $video['language'] : null,
                    'publishedAt' => \is_string($video['publishedAt'] ?? null) ? $video['publishedAt'] : null,
                ];
            }
        }

        return $videos;
    }
}
