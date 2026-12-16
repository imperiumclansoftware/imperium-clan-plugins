<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Entity;

use App\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Image de la galerie d'une célébrité, copiée dans le stockage du plugin (tâche de fond pour les sources distantes).
 * Source, auteur et licence sont gardés pour l'attribution.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_celebrities_image')]
#[ORM\Index(name: 'plugin_imperium_celebrities_image_celebrity', columns: ['celebrity_id', 'created_at'])]
#[ORM\Index(name: 'plugin_imperium_celebrities_image_added_by', columns: ['added_by_id'])]
#[ORM\UniqueConstraint(name: 'plugin_imperium_celebrities_image_source', columns: ['celebrity_id', 'source', 'source_ref'])]
class CelebrityImage
{
    public const string PENDING = 'pending';
    public const string READY = 'ready';
    public const string FAILED = 'failed';

    public const string TMDB = 'tmdb';
    public const string WIKIMEDIA = 'wikimedia';
    public const string IMMICH = 'immich';
    public const string DOWNLOADER = 'downloader';
    public const string UPLOAD = 'upload';
    public const string OPENVERSE = 'openverse';
    public const array SOURCES = [self::TMDB, self::WIKIMEDIA, self::IMMICH, self::DOWNLOADER, self::UPLOAD, self::OPENVERSE];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 10)]
    private string $status = self::PENDING;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $sourceUrl = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $author = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $license = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $licenseUrl = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $caption = null;

    /** Chemin relatif au dossier de la fiche (« Galerie/TMDB/abc.jpg ») ; ancien format : nom seul dans images/. */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $file = null;

    /** Vignette, relative au dossier de la fiche (« .vignettes/{uuid}.jpg ») ; ancien format : nom seul. */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $thumb = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $mime = null;

    #[ORM\Column(nullable: true)]
    private ?int $width = null;

    #[ORM\Column(nullable: true)]
    private ?int $height = null;

    #[ORM\Column(nullable: true)]
    private ?int $size = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sha256 = null;

    /** Révision de l'image à la source quand elle en fournit une (Immich) : une autre valeur → image à réimporter. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sourceRevision = null;

    /** Empreinte visuelle (dHash 64 bits en hexadécimal) : repère les doublons d'une même photo venue d'ailleurs. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $fingerprint = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $addedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Celebrity $celebrity,
        #[ORM\Column(length: 20)]
        private string $source,
        /** Référence dans la source : chemin TMDB, fichier Commons, asset Immich, « téléchargement/fichier », empreinte d'un envoi. */
        #[ORM\Column(length: 300)]
        private string $sourceRef,
        ?User $addedBy,
    ) {
        $this->id = Uuid::v7();
        $this->addedBy = $addedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function describe(?string $author, ?string $license, ?string $licenseUrl, ?string $sourceUrl, ?string $caption = null): void
    {
        $this->author = $author;
        $this->license = $license;
        $this->licenseUrl = $licenseUrl;
        $this->sourceUrl = $sourceUrl;
        $this->caption ??= $caption;
    }

    public function setCaption(?string $caption): void
    {
        $this->caption = $caption;
    }

    public function ready(string $file, ?string $thumb, string $mime, ?int $width, ?int $height, int $size, string $sha256): void
    {
        $this->status = self::READY;
        $this->file = $file;
        $this->thumb = $thumb;
        $this->mime = $mime;
        $this->width = $width;
        $this->height = $height;
        $this->size = $size;
        $this->sha256 = $sha256;
        $this->error = null;
    }

    /** Fichiers déplacés (réorganisation du stockage). */
    public function relocate(?string $file, ?string $thumb): void
    {
        $this->file = $file;
        $this->thumb = $thumb;
    }

    public function fail(string $error): void
    {
        $this->status = self::FAILED;
        $this->error = mb_substr($error, 0, 200);
    }

    public function retry(): void
    {
        $this->status = self::PENDING;
        $this->error = null;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCelebrity(): Celebrity
    {
        return $this->celebrity;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getSourceRef(): string
    {
        return $this->sourceRef;
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function getAuthor(): ?string
    {
        return $this->author;
    }

    public function getLicense(): ?string
    {
        return $this->license;
    }

    public function getLicenseUrl(): ?string
    {
        return $this->licenseUrl;
    }

    public function getCaption(): ?string
    {
        return $this->caption;
    }

    public function getFile(): ?string
    {
        return $this->file;
    }

    public function getThumb(): ?string
    {
        return $this->thumb;
    }

    public function getMime(): ?string
    {
        return $this->mime;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function getSha256(): ?string
    {
        return $this->sha256;
    }

    public function getSourceRevision(): ?string
    {
        return $this->sourceRevision;
    }

    public function setSourceRevision(?string $revision): void
    {
        $this->sourceRevision = $revision;
    }

    public function getFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function setFingerprint(?string $fingerprint): void
    {
        $this->fingerprint = $fingerprint;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getAddedBy(): ?User
    {
        return $this->addedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
