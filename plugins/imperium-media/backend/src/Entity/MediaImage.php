<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Image TMDB d'une fiche (affiche, image de fond, logo) copiée dans le stockage du plugin par une tâche de fond :
 * en attente, prête (fichier + vignette) ou en échec.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_media_image')]
#[ORM\UniqueConstraint(name: 'plugin_imperium_media_image_path', columns: ['item_id', 'tmdb_path'])]
#[ORM\Index(name: 'plugin_imperium_media_image_order', columns: ['item_id', 'type', 'position'])]
class MediaImage
{
    public const string POSTER = 'poster';
    public const string BACKDROP = 'backdrop';
    public const string LOGO = 'logo';
    public const array TYPES = [self::BACKDROP, self::POSTER, self::LOGO];
    /** Images gardées par type (les mieux notées sur TMDB). */
    public const array LIMITS = [self::BACKDROP => 30, self::POSTER => 20, self::LOGO => 10];
    /** Tailles TMDB copiées : image affichée en grand, vignette de la grille. */
    public const array SIZES = [self::BACKDROP => ['w1280', 'w300'], self::POSTER => ['w780', 'w342'], self::LOGO => ['w500', 'w300']];

    public const string PENDING = 'pending';
    public const string READY = 'ready';
    public const string FAILED = 'failed';
    /** Supprimée par un membre : conservée sans fichier pour ne pas être recopiée à l'actualisation suivante. */
    public const string REMOVED = 'removed';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 10)]
    private string $status = self::PENDING;

    /** Chemins relatifs au dossier de l'œuvre (« Affiches/abc.jpg », « .vignettes/{uuid}.jpg ») ; ancien format : nom seul. */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $file = null;

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $thumb = null;

    #[ORM\Column(nullable: true)]
    private ?int $width = null;

    #[ORM\Column(nullable: true)]
    private ?int $height = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MediaItem $item,
        #[ORM\Column(length: 10)]
        private string $type,
        /** Chemin TMDB (/abc.jpg). */
        #[ORM\Column(length: 80)]
        private string $tmdbPath,
        #[ORM\Column(length: 8, nullable: true)]
        private ?string $language,
        #[ORM\Column(type: 'smallint')]
        private int $position,
    ) {
        if (!\in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Type d’image inconnu.');
        }
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function ready(string $file, string $thumb, ?int $width, ?int $height): void
    {
        $this->status = self::READY;
        $this->file = $file;
        $this->thumb = $thumb;
        $this->width = $width;
        $this->height = $height;
    }

    public function fail(): void
    {
        $this->status = self::FAILED;
    }

    /** Retirée par un membre : fichiers supprimés par l'appelant. */
    public function discard(): void
    {
        $this->status = self::REMOVED;
        $this->file = null;
        $this->thumb = null;
    }

    /** Fichiers déplacés (réorganisation du stockage). */
    public function relocate(?string $file, ?string $thumb): void
    {
        $this->file = $file;
        $this->thumb = $thumb;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getItem(): MediaItem
    {
        return $this->item;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTmdbPath(): string
    {
        return $this->tmdbPath;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getFile(): ?string
    {
        return $this->file;
    }

    public function getThumb(): ?string
    {
        return $this->thumb;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
