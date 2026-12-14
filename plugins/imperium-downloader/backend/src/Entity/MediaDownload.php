<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Entity;

use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Plugin\Imperium\Downloader\Platform\Mode;
use Plugin\Imperium\Downloader\Platform\Platform;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un lien soumis par un membre et le résultat de son téléchargement.
 * Fichiers rangés dans {données du plugin}/library/{id}/{fichier}.{ext}, jamais sous public/.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_downloader_download')]
#[ORM\Index(name: 'plugin_imperium_downloader_download_owner', columns: ['owner_id', 'created_at'])]
#[ORM\Index(name: 'plugin_imperium_downloader_download_status', columns: ['status', 'finished_at'])]
class MediaDownload
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string DONE = 'done';
    public const string FAILED = 'failed';
    public const string CANCELLED = 'cancelled';
    public const array ACTIVE = [self::QUEUED, self::RUNNING];

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 16)]
    private string $status = self::QUEUED;

    /** Avancement 0–100, ou null s'il est inconnu (photos, taille non annoncée). */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $progress = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $author = null;

    /** Message source (français) montré au membre, traduit à l'affichage. */
    #[ORM\Column(length: 300, nullable: true)]
    private ?string $error = null;

    /** Dernières lignes d'erreur de l'outil : réservées aux gestionnaires. */
    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $errorDetail = null;

    /** @var list<array{id: string, name: string, ext: string, mime: string, size: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $files = [];

    #[ORM\Column(type: Types::BIGINT)]
    private string $totalSize = '0';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $owner,
        #[ORM\Column(length: 2048)]
        private string $url,
        #[ORM\Column(length: 16, enumType: Platform::class)]
        private Platform $platform,
        #[ORM\Column(length: 16, enumType: Mode::class)]
        private Mode $mode,
    ) {
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getPlatform(): Platform
    {
        return $this->platform;
    }

    public function getMode(): Mode
    {
        return $this->mode;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return \in_array($this->status, self::ACTIVE, true);
    }

    public function getProgress(): ?int
    {
        return $this->progress;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getAuthor(): ?string
    {
        return $this->author;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getErrorDetail(): ?string
    {
        return $this->errorDetail;
    }

    /** @return list<array{id: string, name: string, ext: string, mime: string, size: int}> */
    public function getFiles(): array
    {
        return $this->files;
    }

    /** @return array{id: string, name: string, ext: string, mime: string, size: int}|null */
    public function findFile(string $fileId): ?array
    {
        foreach ($this->files as $file) {
            if (hash_equals($file['id'], $fileId)) {
                return $file;
            }
        }

        return null;
    }

    public function getTotalSize(): int
    {
        return (int) $this->totalSize;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function start(): void
    {
        $this->status = self::RUNNING;
        $this->startedAt = new \DateTimeImmutable();
        $this->progress = null;
    }

    /** @param list<array{id: string, name: string, ext: string, mime: string, size: int}> $files */
    public function complete(array $files, ?string $title, ?string $author): void
    {
        $this->status = self::DONE;
        $this->files = $files;
        $this->totalSize = (string) array_sum(array_column($files, 'size'));
        $this->title = null === $title ? null : mb_substr($title, 0, 300);
        $this->author = null === $author ? null : mb_substr($author, 0, 200);
        $this->progress = 100;
        $this->error = null;
        $this->errorDetail = null;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /**
     * Retire un média d'une publication qui en compte plusieurs (carrousel) ; jamais le dernier.
     *
     * @return array{id: string, name: string, ext: string, mime: string, size: int}|null le média retiré
     */
    public function removeFile(string $fileId): ?array
    {
        $file = $this->findFile($fileId);
        if (null === $file || \count($this->files) < 2) {
            return null;
        }
        $this->files = array_values(array_filter($this->files, static fn (array $f): bool => $f['id'] !== $file['id']));
        $this->totalSize = (string) array_sum(array_column($this->files, 'size'));

        return $file;
    }

    public function fail(string $error, ?string $detail = null): void
    {
        $this->status = self::FAILED;
        $this->error = mb_substr($error, 0, 300);
        $this->errorDetail = null === $detail ? null : mb_substr($detail, 0, 1000);
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function cancel(): void
    {
        $this->status = self::CANCELLED;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /** Nouvel essai d'un téléchargement échoué ou annulé. */
    public function requeue(): void
    {
        $this->status = self::QUEUED;
        $this->progress = null;
        $this->error = null;
        $this->errorDetail = null;
        $this->files = [];
        $this->totalSize = '0';
        $this->startedAt = null;
        $this->finishedAt = null;
        $this->createdAt = new \DateTimeImmutable();
    }
}
