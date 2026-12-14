<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use App\I18n\Translator;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\RelocateCelebrityFiles;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Passage des images de l'ancien format (2.0, 2.1 : images/<uuid>.jpg) aux dossiers lisibles des fiches (2.2), en
 * tâche de fond. Les deux formats restent lisibles pendant la réorganisation.
 */
final readonly class CelebrityLayout
{
    public const int BATCH = 200;

    public function __construct(
        private EntityManagerInterface $em,
        private CelebrityFiles $files,
        private CelebrityFolders $folders,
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
        if ($this->locks->createLock('imperium_celebrities_layout', 600, false)->acquire()) {
            $this->bus->dispatch(new RelocateCelebrityFiles());
        }
    }

    /** Range un lot d'images ; true quand il ne reste plus rien à ranger. */
    public function relocate(): bool
    {
        $this->em->clear();
        /** @var list<CelebrityImage> $images */
        $images = $this->em->createQueryBuilder()
            ->select('i', 'c')->from(CelebrityImage::class, 'i')->join('i.celebrity', 'c')
            ->where("i.file NOT LIKE '%/%' OR i.thumb NOT LIKE '%/%'")
            ->setMaxResults(self::BATCH)->getQuery()->getResult();
        foreach ($images as $image) {
            $celebrity = $image->getCelebrity();
            try {
                $folder = $this->folders->ensure($celebrity);
                $this->em->flush(); // dossier attribué avant d'y déplacer les fichiers
                $file = $image->getFile();
                $thumb = $image->getThumb();
                $newFile = CelebrityFiles::isLegacy($file)
                    ? $this->files->relocateLegacy((string) $file, $folder, CelebrityFiles::sourceFolder($image->getSource()).'/'.Gallery::baseName($image).'.x')
                    : $file;
                $newThumb = CelebrityFiles::isLegacy($thumb)
                    ? $this->files->relocateLegacy((string) $thumb, $folder, CelebrityFiles::THUMBS.'/'.pathinfo((string) $thumb, \PATHINFO_FILENAME).'.x')
                    : $thumb;
                $image->relocate($newFile, $newThumb);
                if (null === $newFile && CelebrityImage::READY === $image->getStatus()) {
                    $image->fail(Translator::mark('Fichier introuvable.'));
                }
            } catch (\RuntimeException $e) {
                $this->logger->warning('Célébrités : image non réorganisée.', ['image' => $image->getId()->toRfc4122(), 'error' => $e->getMessage()]);
                $image->relocate(null, null);
                $image->fail(Translator::mark('Fichier introuvable.'));
            }
        }
        $this->em->flush();
        if (\count($images) < self::BATCH) {
            $this->files->markLayoutDone();
            $this->logger->info('Célébrités : images rangées dans les dossiers des fiches.');

            return true;
        }

        return false;
    }
}
