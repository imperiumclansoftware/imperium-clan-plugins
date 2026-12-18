<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaImage;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Message\CopyMediaImages;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Images TMDB d'une fiche (affiches, images de fond, logos) copiées dans le stockage du plugin : la sélection est
 * enregistrée à l'import / l'actualisation, la copie se fait en tâche de fond par lots (file plugin_jobs).
 */
final readonly class MediaGallery
{
    private const int BATCH = 10;
    private const int MAX_ATTEMPTS = 4;

    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private TmdbImages $images,
        private MediaFiles $files,
        private MediaFolders $folders,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Aligne les images de la fiche sur la sélection TMDB : nouvelles images en attente, images retirées supprimées
     * (fichiers compris), ordre mis à jour ; lance la copie s'il reste des images en attente.
     *
     * @param list<array{type: string, path: string, language: ?string}> $selection
     */
    public function sync(MediaItem $item, array $selection): void
    {
        $existing = [];
        foreach ($this->of($item) as $image) {
            $existing[$image->getTmdbPath()] = $image;
        }
        $positions = [];
        $kept = [];
        foreach ($selection as $wanted) {
            // Chemin unique par fiche (contrainte plugin_imperium_media_image_path) : un doublon de la sélection est ignoré.
            if (isset($kept[$wanted['path']])) {
                continue;
            }
            $kept[$wanted['path']] = true;
            $position = $positions[$wanted['type']] = ($positions[$wanted['type']] ?? -1) + 1;
            $image = $existing[$wanted['path']] ?? null;
            unset($existing[$wanted['path']]);
            if (null === $image) {
                $this->em->persist(new MediaImage($item, $wanted['type'], $wanted['path'], $wanted['language'], $position));
            } else {
                $image->setPosition($position);
            }
        }
        foreach ($existing as $image) {
            $this->delete($image);
        }
        $this->em->flush();
        $this->dispatch($item);
    }

    /** Copie un lot d'images en attente, puis relance la tâche s'il en reste. */
    public function process(MediaItem $item, int $attempt = 0): void
    {
        /** @var list<MediaImage> $pending */
        $pending = $this->em->getRepository(MediaImage::class)->findBy(['item' => $item, 'status' => MediaImage::PENDING], ['type' => 'ASC', 'position' => 'ASC'], self::BATCH);
        foreach ($pending as $image) {
            try {
                $this->copy($image);
            } catch (TmdbException $e) {
                if (TmdbException::RATE_LIMITED === $e->kind && $attempt < self::MAX_ATTEMPTS) {
                    $this->em->flush();
                    $this->bus->dispatch(new CopyMediaImages($item->getId()->toRfc4122(), $attempt + 1), [new DelayStamp(15_000 * 2 ** $attempt)]);

                    return;
                }
                $this->logger->notice('Médias : image TMDB non copiée.', ['path' => $image->getTmdbPath(), 'error' => $e->getMessage()]);
                $image->fail();
            } catch (\RuntimeException $e) {
                $this->logger->warning('Médias : image TMDB non enregistrée.', ['path' => $image->getTmdbPath(), 'error' => $e->getMessage()]);
                $image->fail();
            }
            $this->em->flush(); // progression visible dans l'interface
        }
        if (self::BATCH === \count($pending)) {
            $this->dispatch($item);
        }
    }

    /**
     * Images de la fiche, par type puis ordre TMDB.
     *
     * @return list<MediaImage>
     */
    public function of(MediaItem $item): array
    {
        /** @var list<MediaImage> $images */
        $images = $this->em->getRepository(MediaImage::class)->findBy(['item' => $item], ['type' => 'ASC', 'position' => 'ASC']);

        return $images;
    }

    /** Supprime toutes les images de la fiche et son dossier (avant sa suppression). */
    public function removeAll(MediaItem $item): void
    {
        foreach ($this->of($item) as $image) {
            $this->delete($image);
        }
        $this->files->remove($item->getFolder(), $item->getPoster()); // ancien format (images/)
        $this->files->remove($item->getFolder(), $item->getBackdrop());
        $this->files->removeFolder($item->getFolder());
    }

    /** Image retirée par un membre : fichiers supprimés, image gardée hors de la fiche (non recopiée ensuite). */
    public function discard(MediaImage $image): void
    {
        $folder = $image->getItem()->getFolder();
        $this->files->remove($folder, $image->getFile());
        $this->files->remove($folder, $image->getThumb());
        $image->discard();
        $this->em->flush();
    }

    private function copy(MediaImage $image): void
    {
        [$large, $small] = MediaImage::SIZES[$image->getType()];
        $file = ltrim($image->getTmdbPath(), '/');
        $full = $this->images->content($large, $file)['content'];
        $thumb = $this->images->content($small, $file)['content'];
        $size = @getimagesizefromstring($full);
        $folder = $this->folders->ensure($image->getItem());
        $fullName = $this->files->store($full, $folder, MediaFiles::TYPE_FOLDERS[$image->getType()], pathinfo($file, \PATHINFO_FILENAME));
        try {
            $thumbName = $this->files->storeThumb($thumb, $folder);
        } catch (\RuntimeException $e) {
            $this->files->remove($folder, $fullName);

            throw $e;
        }
        $image->ready($fullName, $thumbName, false === $size ? null : $size[0], false === $size ? null : $size[1]);
    }

    private function delete(MediaImage $image): void
    {
        $folder = $image->getItem()->getFolder();
        $this->files->remove($folder, $image->getFile());
        $this->files->remove($folder, $image->getThumb());
        $this->em->remove($image);
    }

    private function dispatch(MediaItem $item): void
    {
        $pending = $this->em->getRepository(MediaImage::class)->count(['item' => $item, 'status' => MediaImage::PENDING]);
        if ($pending > 0) {
            $this->bus->dispatch(new CopyMediaImages($item->getId()->toRfc4122()));
        }
    }
}
