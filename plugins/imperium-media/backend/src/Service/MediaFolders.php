<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Service;

use App\Plugin\Sdk\Files\FileNames;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaItem;

/**
 * Dossier lisible de chaque œuvre (« Films/Inception (2010) », « Films/Inception (2010) (2) » en cas d'homonyme) :
 * attribué à la première image, renommé quand le titre ou l'année change. L'appelant enregistre (flush) ensuite.
 */
final readonly class MediaFolders
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaFiles $files,
    ) {
    }

    public static function label(MediaItem $item): string
    {
        $year = substr((string) $item->getReleaseDate(), 0, 4);
        $title = FileNames::sanitize($item->getTitle(), 'Sans titre', 90);

        return 1 === preg_match('/^\d{4}$/', $year) ? $title.' ('.$year.')' : $title;
    }

    public function ensure(MediaItem $item): string
    {
        $parent = MediaFiles::KIND_FOLDERS[$item->getKind()] ?? MediaFiles::KIND_FOLDERS['movie'];
        $wanted = self::label($item);
        $current = $item->getFolder();
        if (null !== $current && str_starts_with($current, $parent.'/') && self::matches(substr($current, \strlen($parent) + 1), $wanted)) {
            return $current;
        }
        $folder = $parent.'/'.FileNames::unique($wanted, fn (string $name): bool => $this->taken($parent.'/'.$name, $item));
        if (null !== $current) {
            $this->files->renameFolder($current, $folder);
        }
        $item->setFolder($folder);

        return $folder;
    }

    private static function matches(string $current, string $wanted): bool
    {
        return $current === $wanted || 1 === preg_match('/^'.preg_quote($wanted, '/').' \(\d+\)$/u', $current);
    }

    private function taken(string $folder, MediaItem $item): bool
    {
        if (!MediaFiles::validFolder($folder)) {
            return true;
        }
        $other = $this->em->createQueryBuilder()
            ->select('COUNT(m.id)')->from(MediaItem::class, 'm')
            ->where('LOWER(m.folder) = :folder')->andWhere('m.id != :id')
            ->setParameter('folder', mb_strtolower($folder))->setParameter('id', $item->getId(), 'uuid')
            ->getQuery()->getSingleScalarResult();

        return (int) $other > 0 || (mb_strtolower($folder) !== mb_strtolower((string) $item->getFolder()) && $this->files->folderExists($folder));
    }
}
