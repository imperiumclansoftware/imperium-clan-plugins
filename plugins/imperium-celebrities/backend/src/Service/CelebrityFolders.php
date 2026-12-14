<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use App\Plugin\Sdk\Files\FileNames;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;

/**
 * Dossier lisible de chaque fiche (« Marion Cotillard », « Marion Cotillard (2) » en cas d'homonyme) : attribué à la
 * première image, renommé quand le nom change. L'appelant enregistre (flush) la fiche ensuite.
 */
final readonly class CelebrityFolders
{
    public function __construct(
        private EntityManagerInterface $em,
        private CelebrityFiles $files,
    ) {
    }

    public function ensure(Celebrity $celebrity): string
    {
        $wanted = FileNames::sanitize($celebrity->getName(), 'Sans nom');
        $current = $celebrity->getFolder();
        if (null !== $current && self::matches($current, $wanted)) {
            return $current;
        }
        $folder = FileNames::unique($wanted, fn (string $name): bool => $this->taken($name, $celebrity));
        if (null !== $current) {
            $this->files->renameFolder($current, $folder);
        }
        $celebrity->setFolder($folder);

        return $folder;
    }

    /** Le dossier actuel correspond déjà au nom (« Nom » ou « Nom (n) »). */
    private static function matches(string $current, string $wanted): bool
    {
        return $current === $wanted || 1 === preg_match('/^'.preg_quote($wanted, '/').' \(\d+\)$/u', $current);
    }

    private function taken(string $name, Celebrity $celebrity): bool
    {
        if (!CelebrityFiles::validFolder($name)) {
            return true;
        }
        // Comparaison sans la casse : un partage réseau (NAS, Windows) ne distingue pas « Nom » de « nom ».
        $other = $this->em->createQueryBuilder()
            ->select('COUNT(c.id)')->from(Celebrity::class, 'c')
            ->where('LOWER(c.folder) = :name')->andWhere('c.id != :id')
            ->setParameter('name', mb_strtolower($name))->setParameter('id', $celebrity->getId(), 'uuid')
            ->getQuery()->getSingleScalarResult();

        return (int) $other > 0 || (mb_strtolower($name) !== mb_strtolower((string) $celebrity->getFolder()) && $this->files->folderExists($name));
    }
}
