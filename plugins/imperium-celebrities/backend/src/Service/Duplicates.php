<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;

/**
 * Doublons d'une galerie : même photo arrivée par plusieurs sources ou dans plusieurs tailles (TMDB, Immich, médias
 * téléchargés…), repérée par une empreinte visuelle (dHash 64 bits) proche ; plus les copies refusées parce que
 * l'image était déjà dans la galerie. Dans un groupe, l'image conservée est le portrait, sinon la plus grande, sinon
 * celle qui a une légende, sinon la plus ancienne. Demande l'extension GD (sinon : fonction indisponible).
 */
final readonly class Duplicates
{
    /** Bits d'écart au plus entre deux empreintes pour parler de la même photo (sur 64). */
    public const int MAX_DISTANCE = 5;
    /** Taille maximale (pixels) d'une image décodée pour son empreinte : au-delà, mémoire trop sollicitée. */
    private const int MAX_PIXELS = 16_000_000;
    private const string FAILED_DUPLICATE = 'Cette image est déjà dans la galerie.';

    public function __construct(
        private EntityManagerInterface $em,
        private CelebrityFiles $files,
        private Gallery $gallery,
    ) {
    }

    public static function available(): bool
    {
        return \function_exists('imagecreatefromstring') && \function_exists('imagecopyresampled');
    }

    /** Empreinte dHash (16 caractères hexadécimaux) d'une image JPEG / PNG / WebP ; null si illisible ou trop grande. */
    public static function fingerprint(string $content): ?string
    {
        if (!self::available()) {
            return null;
        }
        $size = @getimagesizefromstring($content);
        if (false === $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $source = @imagecreatefromstring($content);
        if (false === $source) {
            return null;
        }
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $source, 0, 0, 0, 0, 9, 8, imagesx($source), imagesy($source));
        $bits = '';
        for ($y = 0; $y < 8; ++$y) {
            $previous = null;
            for ($x = 0; $x < 9; ++$x) {
                $rgb = imagecolorat($small, $x, $y);
                $gray = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                if (null !== $previous) {
                    $bits .= $previous < $gray ? '1' : '0';
                }
                $previous = $gray;
            }
        }

        return implode('', array_map(static fn (string $nibble): string => dechex((int) bindec($nibble)), str_split($bits, 4)));
    }

    /** Bits différents entre deux empreintes. */
    public static function distance(string $a, string $b): int
    {
        $count = 0;
        foreach ([0, 8] as $offset) {
            $count += substr_count(decbin(hexdec(substr($a, $offset, 8)) ^ hexdec(substr($b, $offset, 8))), '1');
        }

        return $count;
    }

    /**
     * Groupes de doublons de la galerie (empreintes calculées au besoin pour les images qui n'en ont pas encore).
     *
     * @return array{groups: list<array{keep: CelebrityImage, remove: list<CelebrityImage>}>, failed: list<CelebrityImage>}
     */
    public function scan(Celebrity $celebrity): array
    {
        /** @var list<CelebrityImage> $images */
        $images = $this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity], ['createdAt' => 'ASC', 'id' => 'ASC'], Gallery::MAX_IMAGES);
        $failed = [];
        $ready = [];
        $computed = false;
        foreach ($images as $image) {
            if (CelebrityImage::FAILED === $image->getStatus() && self::FAILED_DUPLICATE === $image->getError()) {
                $failed[] = $image;
            } elseif (CelebrityImage::READY === $image->getStatus()) {
                if (null === $image->getFingerprint()) {
                    $image->setFingerprint($this->compute($celebrity, $image));
                    $computed = true;
                }
                if (null !== $image->getFingerprint()) {
                    $ready[] = $image;
                }
            }
        }
        if ($computed) {
            $this->em->flush();
        }

        // Regroupement transitif (union-find) des images dont les empreintes sont proches.
        $parent = array_keys($ready);
        $root = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $i = $parent[$i] = $parent[$parent[$i]];
            }

            return $i;
        };
        $count = \count($ready);
        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count; ++$j) {
                if (self::distance((string) $ready[$i]->getFingerprint(), (string) $ready[$j]->getFingerprint()) <= self::MAX_DISTANCE) {
                    $parent[$root($j)] = $root($i);
                }
            }
        }
        $members = [];
        for ($i = 0; $i < $count; ++$i) {
            $members[$root($i)][] = $ready[$i];
        }

        $portrait = $celebrity->getPortraitId();
        $groups = [];
        foreach ($members as $group) {
            if (\count($group) < 2) {
                continue;
            }
            usort($group, static fn (CelebrityImage $a, CelebrityImage $b): int => [
                null !== $portrait && $b->getId()->equals($portrait), ($b->getWidth() ?? 0) * ($b->getHeight() ?? 0), null !== $b->getCaption(), $a->getCreatedAt(),
            ] <=> [
                null !== $portrait && $a->getId()->equals($portrait), ($a->getWidth() ?? 0) * ($a->getHeight() ?? 0), null !== $a->getCaption(), $b->getCreatedAt(),
            ]);
            $groups[] = ['keep' => $group[0], 'remove' => \array_slice($group, 1)];
        }

        return ['groups' => $groups, 'failed' => $failed];
    }

    /**
     * Supprime les doublons demandés : seuls ceux que l'analyse désigne comme tels (jamais l'image conservée d'un
     * groupe). La légende d'un doublon passe à l'image conservée qui n'en a pas.
     *
     * @param list<string> $ids
     *
     * @return array{removed: int, skipped: int}
     */
    public function remove(Celebrity $celebrity, array $ids): array
    {
        $scan = $this->scan($celebrity);
        /** @var array<string, array{0: CelebrityImage, 1: ?CelebrityImage}> $removable doublon → image conservée */
        $removable = [];
        foreach ($scan['groups'] as $group) {
            foreach ($group['remove'] as $image) {
                $removable[$image->getId()->toRfc4122()] = [$image, $group['keep']];
            }
        }
        foreach ($scan['failed'] as $image) {
            $removable[$image->getId()->toRfc4122()] = [$image, null];
        }
        $removed = 0;
        foreach (array_unique($ids) as $id) {
            [$image, $keep] = $removable[$id] ?? [null, null];
            if (null === $image) {
                continue;
            }
            if (null !== $keep && null === $keep->getCaption() && null !== $image->getCaption()) {
                $keep->setCaption($image->getCaption());
            }
            $this->gallery->remove($image);
            ++$removed;
        }
        $this->em->flush();

        return ['removed' => $removed, 'skipped' => \count(array_unique($ids)) - $removed];
    }

    private function compute(Celebrity $celebrity, CelebrityImage $image): ?string
    {
        foreach ([$image->getThumb(), $image->getFile()] as $name) {
            $file = null === $name ? null : $this->files->find($celebrity->getFolder(), $name);
            $size = null === $file ? false : @filesize($file['path']);
            if (null === $file || false === $size || $size > CelebrityFiles::MAX_BYTES) {
                continue;
            }
            $content = @file_get_contents($file['path']);
            $fingerprint = false === $content ? null : self::fingerprint($content);
            if (null !== $fingerprint) {
                return $fingerprint;
            }
        }

        return null;
    }
}
