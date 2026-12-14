<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaImage;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Message\RelocateMediaFiles;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Passage des images de l'ancien format (1.0, 1.1 : images/<uuid>.jpg) aux dossiers lisibles des œuvres (1.2), en tâche
 * de fond. Les deux formats restent lisibles pendant la réorganisation.
 */
final readonly class MediaLayout
{
    public const int BATCH = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaFiles $files,
        private MediaFolders $folders,
        private MessageBusInterface $bus,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /** Lance la réorganisation si elle reste à faire (au plus une fois toutes les 10 minutes). */
    public function schedule(): void
    {
        if ($this->files->layoutDone()) {
            return;
        }
        if ($this->locks->createLock('imperium_media_layout', 600, false)->acquire()) {
            $this->bus->dispatch(new RelocateMediaFiles());
        }
    }

    /** Range un lot d'œuvres (affiche, fond, images) ; true quand il ne reste plus rien à ranger. */
    public function relocate(): bool
    {
        $this->em->clear();
        /** @var list<MediaItem> $items */
        $items = $this->em->createQueryBuilder()
            // Sous-requête plutôt que DISTINCT : PostgreSQL ne compare pas les colonnes json (genres…).
            ->select('m')->from(MediaItem::class, 'm')
            ->where("m.poster NOT LIKE '%/%' OR m.backdrop NOT LIKE '%/%' OR m.id IN ("
                .'SELECT IDENTITY(i.item) FROM '.MediaImage::class." i WHERE i.file NOT LIKE '%/%' OR i.thumb NOT LIKE '%/%')")
            ->setMaxResults(self::BATCH)->getQuery()->getResult();
        foreach ($items as $item) {
            try {
                $folder = $this->folders->ensure($item);
                $this->em->flush();
                $item->setImages(
                    $this->move($item->getPoster(), $folder, '', MediaFiles::POSTER),
                    $this->move($item->getBackdrop(), $folder, '', MediaFiles::BACKDROP),
                );
                foreach ($this->em->getRepository(MediaImage::class)->findBy(['item' => $item]) as $image) {
                    $file = $this->move($image->getFile(), $folder, MediaFiles::TYPE_FOLDERS[$image->getType()], pathinfo($image->getTmdbPath(), \PATHINFO_FILENAME));
                    $thumb = MediaFiles::isLegacy($image->getThumb())
                        ? $this->move($image->getThumb(), $folder, MediaFiles::THUMBS, pathinfo((string) $image->getThumb(), \PATHINFO_FILENAME))
                        : $image->getThumb();
                    $image->relocate($file, $thumb);
                    if (null === $file && MediaImage::READY === $image->getStatus()) {
                        $image->fail();
                    }
                }
            } catch (\RuntimeException $e) {
                $this->logger->warning('Médias : images non réorganisées.', ['item' => $item->getId()->toRfc4122(), 'error' => $e->getMessage()]);
                $item->setImages(null, null);
                foreach ($this->em->getRepository(MediaImage::class)->findBy(['item' => $item]) as $image) {
                    if (MediaFiles::isLegacy($image->getFile()) || MediaFiles::isLegacy($image->getThumb())) {
                        $image->relocate(null, null);
                        $image->fail();
                    }
                }
            }
            $this->em->flush();
        }
        if (\count($items) < self::BATCH) {
            $this->files->markLayoutDone();
            $this->logger->info('Médias : images rangées dans les dossiers des œuvres.');

            return true;
        }

        return false;
    }

    private function move(?string $file, string $folder, string $dir, string $name): ?string
    {
        return MediaFiles::isLegacy($file) ? $this->files->relocateLegacy((string) $file, $folder, $dir, $name) : $file;
    }
}
