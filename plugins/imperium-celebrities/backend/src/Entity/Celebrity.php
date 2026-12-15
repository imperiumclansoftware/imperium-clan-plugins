<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Entity;

use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Fiche locale d'une célébrité. Données fusionnées depuis TMDB, Wikidata / Wikipédia et API Ninjas (plugins
 * facultatifs) ; les champs modifiés à la main sont verrouillés et ne sont plus écrasés par les actualisations.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_celebrities_celebrity')]
#[ORM\Index(name: 'plugin_imperium_celebrities_celebrity_sort', columns: ['sort_name'])]
#[ORM\Index(name: 'plugin_imperium_celebrities_celebrity_created_by', columns: ['created_by_id'])]
#[ORM\UniqueConstraint(name: 'plugin_imperium_celebrities_celebrity_tmdb', columns: ['tmdb_id'])]
#[ORM\UniqueConstraint(name: 'plugin_imperium_celebrities_celebrity_wikidata', columns: ['wikidata_id'])]
#[ORM\UniqueConstraint(name: 'plugin_imperium_celebrities_celebrity_folder', columns: ['folder'])]
class Celebrity
{
    /** Champs modifiables (et verrouillables). */
    public const array EDITABLE = [
        'name', 'birthName', 'alsoKnownAs', 'biography', 'birthDate', 'deathDate', 'birthPlace', 'gender', 'nationalities',
        'occupations', 'heightCm', 'netWorthUsd', 'website', 'socials',
    ];
    public const array GENDERS = ['female', 'male', 'nonbinary', 'other'];
    public const array SOURCES = ['tmdb', 'wikipedia', 'ninjas'];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 200)]
    private string $sortName;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $birthName = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $alsoKnownAs = [];

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $biography = null;

    /** Source de la biographie : tmdb, wikipedia ou manual. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $biographySource = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $birthDate = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $deathDate = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $birthPlace = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $gender = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $nationalities = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $occupations = [];

    #[ORM\Column(nullable: true)]
    private ?int $heightCm = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $netWorthUsd = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $website = null;

    /** @var list<array{platform: string, handle: string, url: string, source: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $socials = [];

    /** Métier principal selon TMDB (Acting, Directing…). */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $department = null;

    #[ORM\Column(nullable: true)]
    private ?int $tmdbId = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $wikidataId = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $imdbId = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $wikipediaUrl = null;

    #[ORM\Column(length: 250, nullable: true)]
    private ?string $commonsCategory = null;

    /** Dossier de la fiche dans le stockage du plugin (« Marion Cotillard »), lisible sur le disque ; suit le nom. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $folder = null;

    /** Image de la galerie utilisée comme portrait (pas de clé étrangère : référence circulaire évitée). */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $portraitId = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $lockedFields = [];

    /** @var array<string, array{status: string, at: string, message?: string}> état de la dernière actualisation par source */
    #[ORM\Column(type: Types::JSON)]
    private array $sources = [];

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $syncedAt = null;

    /** Album Immich rattaché à la fiche (présélectionné à l'import, importé en entier par « Importer tout l'album »). */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $immichAlbumId = null;

    public function __construct(
        #[ORM\Column(length: 200)]
        private string $name,
        ?User $createdBy,
    ) {
        $this->id = Uuid::v7();
        $this->sortName = self::sortKey($name);
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getFolder(): ?string
    {
        return $this->folder;
    }

    public function setFolder(?string $folder): void
    {
        $this->folder = $folder;
    }

    public static function sortKey(string $name): string
    {
        return mb_substr(mb_strtolower(trim($name)), 0, 200);
    }

    /**
     * Données d'une source : les champs verrouillés sont ignorés.
     *
     * @param array<string, mixed> $values
     */
    public function sync(array $values): void
    {
        foreach ($values as $field => $value) {
            if (!\in_array($field, self::EDITABLE, true) || \in_array($field, $this->lockedFields, true)) {
                continue;
            }
            $this->set($field, $value);
        }
        if (\array_key_exists('biography', $values) && !\in_array('biography', $this->lockedFields, true)) {
            $this->biographySource = null === $this->biography ? null : (\is_string($values['biographySource'] ?? null) ? $values['biographySource'] : null);
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * Modification à la main : les champs dont la valeur change sont verrouillés.
     *
     * @param array<string, mixed> $values
     */
    public function edit(array $values): void
    {
        foreach ($values as $field => $value) {
            if (!\in_array($field, self::EDITABLE, true) || $this->get($field) === $this->normalize($field, $value)) {
                continue;
            }
            $this->set($field, $value);
            if ('biography' === $field) {
                $this->biographySource = null === $value ? null : 'manual';
            }
            if (!\in_array($field, $this->lockedFields, true)) {
                $this->lockedFields[] = $field;
            }
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @param list<string> $fields */
    public function unlock(array $fields): void
    {
        $this->lockedFields = array_values(array_diff($this->lockedFields, $fields));
    }

    /** @param array{status: string, message?: string} $state */
    public function recordSource(string $source, array $state): void
    {
        $this->sources[$source] = [...$state, 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM)];
    }

    public function markSynced(): void
    {
        $this->syncedAt = new \DateTimeImmutable();
    }

    /** Identifiants externes : TMDB, Wikidata, IMDb. */
    public function setIdentifiers(?int $tmdbId, ?string $wikidataId, ?string $imdbId): void
    {
        $this->tmdbId = $tmdbId;
        $this->wikidataId = $wikidataId;
        $this->imdbId = $imdbId;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setReferences(?string $department, ?string $wikipediaUrl, ?string $commonsCategory): void
    {
        $this->department = $department ?? $this->department;
        $this->wikipediaUrl = $wikipediaUrl ?? $this->wikipediaUrl;
        $this->commonsCategory = $commonsCategory ?? $this->commonsCategory;
    }

    public function setPortrait(?Uuid $imageId): void
    {
        $this->portraitId = $imageId;
        $this->updatedAt = new \DateTimeImmutable();
    }

    private function get(string $field): mixed
    {
        return $this->{$field};
    }

    private function set(string $field, mixed $value): void
    {
        $value = $this->normalize($field, $value);
        if ('name' === $field && \is_string($value)) {
            $this->rename($value);

            return;
        }
        $this->{$field} = $value;
    }

    /** Valeur telle qu'elle serait stockée : sert aussi à ne verrouiller que les champs réellement changés. */
    private function normalize(string $field, mixed $value): mixed
    {
        return match ($field) {
            'name' => \is_string($value) && '' !== trim($value) ? $value : $this->name,
            'alsoKnownAs', 'nationalities', 'occupations' => \is_array($value) ? array_values(array_filter($value, 'is_string')) : [],
            'socials' => self::socialsOf($value),
            'heightCm' => \is_int($value) ? $value : null,
            'netWorthUsd' => \is_int($value) || (\is_string($value) && ctype_digit($value)) ? (string) $value : null,
            default => \is_string($value) ? $value : null,
        };
    }

    private function rename(string $name): void
    {
        $this->name = $name;
        $this->sortName = self::sortKey($name);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getBirthName(): ?string
    {
        return $this->birthName;
    }

    /** @return list<string> */
    public function getAlsoKnownAs(): array
    {
        return $this->alsoKnownAs;
    }

    public function getBiography(): ?string
    {
        return $this->biography;
    }

    public function getBiographySource(): ?string
    {
        return $this->biographySource;
    }

    public function getBirthDate(): ?string
    {
        return $this->birthDate;
    }

    public function getDeathDate(): ?string
    {
        return $this->deathDate;
    }

    public function getBirthPlace(): ?string
    {
        return $this->birthPlace;
    }

    public function getGender(): ?string
    {
        return $this->gender;
    }

    /** @return list<string> */
    public function getNationalities(): array
    {
        return $this->nationalities;
    }

    /** @return list<string> */
    public function getOccupations(): array
    {
        return $this->occupations;
    }

    public function getHeightCm(): ?int
    {
        return $this->heightCm;
    }

    public function getNetWorthUsd(): ?int
    {
        return null === $this->netWorthUsd ? null : (int) $this->netWorthUsd;
    }

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    /** @return list<array{platform: string, handle: string, url: string, source: string}> */
    public function getSocials(): array
    {
        return $this->socials;
    }

    public function getDepartment(): ?string
    {
        return $this->department;
    }

    public function getTmdbId(): ?int
    {
        return $this->tmdbId;
    }

    public function getWikidataId(): ?string
    {
        return $this->wikidataId;
    }

    public function getImdbId(): ?string
    {
        return $this->imdbId;
    }

    public function getWikipediaUrl(): ?string
    {
        return $this->wikipediaUrl;
    }

    public function getCommonsCategory(): ?string
    {
        return $this->commonsCategory;
    }

    public function getPortraitId(): ?Uuid
    {
        return $this->portraitId;
    }

    /** @return list<string> */
    public function getLockedFields(): array
    {
        return $this->lockedFields;
    }

    /** @return array<string, array{status: string, at: string, message?: string}> */
    public function getSources(): array
    {
        return $this->sources;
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

    public function getImmichAlbumId(): ?string
    {
        return $this->immichAlbumId;
    }

    public function setImmichAlbumId(?string $albumId): void
    {
        $this->immichAlbumId = $albumId;
    }

    public function getSortName(): string
    {
        return $this->sortName;
    }

    /** @return list<array{platform: string, handle: string, url: string, source: string}> */
    private static function socialsOf(mixed $value): array
    {
        $socials = [];
        foreach (\is_array($value) ? $value : [] as $social) {
            if (\is_array($social) && \is_string($social['platform'] ?? null) && \is_string($social['handle'] ?? null) && \is_string($social['url'] ?? null)) {
                $source = $social['source'] ?? null;
                $socials[] = ['platform' => $social['platform'], 'handle' => $social['handle'], 'url' => $social['url'], 'source' => \is_string($source) ? $source : 'manual'];
            }
        }

        return $socials;
    }
}
