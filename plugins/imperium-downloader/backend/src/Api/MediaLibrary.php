<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Api;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Downloader\Download\Library;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Plugin\Imperium\Downloader\Platform\Platform;
use Symfony\Component\Uid\Uuid;

/**
 * Bibliothèque du téléchargeur vue par les autres plugins (version 1.5 et suivantes) : images téléchargées par un
 * membre, filtrées par réseau et par compte, et accès à leur fichier pour les copier.
 *
 *   public function __construct(private ?MediaLibrary $library = null) {}   // null si le téléchargeur n'est pas actif
 *
 * Seuls les téléchargements terminés du membre sont visibles. Vérifier qu'il a le droit
 * `imperium.downloader.download` avant d'exposer sa bibliothèque.
 */
final readonly class MediaLibrary
{
    public const string PERMISSION = 'imperium.downloader.download';
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private EntityManagerInterface $em,
        private Library $library,
    ) {
    }

    /** @return list<string> réseaux pris en charge (instagram, facebook, tiktok, youtube) */
    public static function platforms(): array
    {
        return array_map(static fn (Platform $p): string => $p->value, Platform::cases());
    }

    /**
     * Images des téléchargements terminés du membre, les plus récentes d'abord, par pages d'environ $limit images
     * (toutes celles d'un même téléchargement restent ensemble). `author` : compte exact (sans « @ », casse ignorée).
     * `url` : adresse du fichier servi par le téléchargeur (même origine, droits vérifiés). Page suivante :
     * images(…, offset: $page['nextOffset']).
     *
     * @return array{items: list<array{downloadId: string, fileId: string, name: string, mime: string, size: int, platform: string, author: ?string, title: ?string, sourceUrl: string, createdAt: string, url: string}>, nextOffset: ?int}
     */
    public function images(User $owner, ?string $platform = null, ?string $author = null, int $limit = 60, int $offset = 0): array
    {
        $limit = max(1, min($limit, 200));
        $offset = max(0, min($offset, 100_000));
        $qb = $this->em->getRepository(MediaDownload::class)->createQueryBuilder('d')
            ->where('d.owner = :owner')->andWhere('d.status = :done')
            ->setParameter('owner', $owner)->setParameter('done', MediaDownload::DONE)
            ->orderBy('d.createdAt', 'DESC')->addOrderBy('d.id', 'DESC')
            ->setFirstResult($offset)->setMaxResults($limit + 1); // au moins une image par téléchargement retenu
        if (null !== $platform) {
            $qb->andWhere('d.platform = :platform')->setParameter('platform', Platform::tryFrom($platform) ?? throw new \InvalidArgumentException('Réseau inconnu.'));
        }
        if (null !== $author && '' !== trim($author)) {
            $qb->andWhere('LOWER(d.author) = :author')->setParameter('author', mb_strtolower(ltrim(trim($author), '@')));
        }

        $items = [];
        /** @var list<MediaDownload> $downloads */
        $downloads = $qb->getQuery()->getResult();
        foreach ($downloads as $index => $download) {
            if (\count($items) >= $limit) {
                return ['items' => $items, 'nextOffset' => $offset + $index];
            }
            $id = $download->getId()->toRfc4122();
            foreach ($download->getFiles() as $file) {
                if (\in_array($file['mime'], self::IMAGE_TYPES, true)) {
                    $items[] = [
                        'downloadId' => $id,
                        'fileId' => $file['id'],
                        'name' => $file['name'],
                        'mime' => $file['mime'],
                        'size' => $file['size'],
                        'platform' => $download->getPlatform()->value,
                        'author' => $download->getAuthor(),
                        'title' => $download->getTitle(),
                        'sourceUrl' => $download->getUrl(),
                        'createdAt' => $download->getCreatedAt()->format(\DATE_ATOM),
                        'url' => '/api/ext/imperium.downloader/downloads/'.$id.'/files/'.$file['id'].'?inline=1',
                    ];
                }
            }
        }

        return ['items' => $items, 'nextOffset' => \count($downloads) > $limit ? $offset + \count($downloads) : null];
    }

    /**
     * Fichier d'une image téléchargée par le membre, pour la copier.
     *
     * @return array{path: string, mime: string, name: string, size: int, platform: string, author: ?string, title: ?string, sourceUrl: string}|null
     */
    public function open(User $owner, string $downloadId, string $fileId): ?array
    {
        if (!Uuid::isValid($downloadId) || !Uuid::isValid($fileId)) {
            return null;
        }
        $download = $this->em->find(MediaDownload::class, Uuid::fromString($downloadId));
        if (!$download instanceof MediaDownload || MediaDownload::DONE !== $download->getStatus() || !$download->getOwner()->getId()->equals($owner->getId())) {
            return null;
        }
        $file = $download->findFile($fileId);
        $path = null === $file ? null : $this->library->filePath($download, $fileId);
        if (null === $file || null === $path || !\in_array($file['mime'], self::IMAGE_TYPES, true)) {
            return null;
        }

        return [
            'path' => $path, 'mime' => $file['mime'], 'name' => $file['name'], 'size' => $file['size'],
            'platform' => $download->getPlatform()->value, 'author' => $download->getAuthor(), 'title' => $download->getTitle(), 'sourceUrl' => $download->getUrl(),
        ];
    }
}
