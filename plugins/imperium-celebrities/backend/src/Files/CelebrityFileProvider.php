<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Files;

use App\Entity\User;
use App\I18n\Translator;
use App\Plugin\Sdk\Files\FileEntry;
use App\Plugin\Sdk\Files\FileException;
use App\Plugin\Sdk\Files\FileListing;
use App\Plugin\Sdk\Files\FileNames;
use App\Plugin\Sdk\Files\FileProvider;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Controller\SheetController;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\CelebrityLayout;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Celebrities\Service\GalleryException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Galeries des célébrités dans le gestionnaire de fichiers (plugin « Fichiers », cœur ≥ 0.1.9) :
 * Célébrités / {fiche} / Galerie / {Envoyées, Téléchargements, Immich, TMDB, Wikimedia} / images.
 * Lecture : tout membre connecté ; envoi (dans « Envoyées ») et suppression : droit `imperium.celebrities.edit`.
 *
 * Identifiants locaux : `c.{fiche}`, `g.{fiche}` (galerie), `s.{fiche}.{source}`, `i.{image}`.
 */
final readonly class CelebrityFileProvider implements FileProvider
{
    private const int MAX_SHEETS = 2000;
    private const string ACCEPT = 'image/jpeg,image/png,image/webp';

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private Translator $translator,
        private Gallery $gallery,
        private CelebrityLayout $layout,
    ) {
    }

    public function key(): string
    {
        return 'celebrities';
    }

    public function label(): string
    {
        return $this->trans('Célébrités');
    }

    public function canView(): bool
    {
        return $this->security->getUser() instanceof User;
    }

    public function list(?string $folder): FileListing
    {
        $this->layout->schedule();
        if (null === $folder) {
            /** @var list<Celebrity> $sheets */
            $sheets = $this->em->getRepository(Celebrity::class)->findBy([], ['sortName' => 'ASC'], self::MAX_SHEETS);

            return new FileListing(array_map(fn (Celebrity $c): FileEntry => FileEntry::folder('c.'.$c->getId()->toRfc4122(), self::folderName($c), $c->getUpdatedAt()), $sheets));
        }
        [$kind, $celebrity, $source] = $this->parse($folder);
        $id = $celebrity->getId()->toRfc4122();
        $path = [['id' => 'c.'.$id, 'name' => self::folderName($celebrity)]];
        if ('c' === $kind) {
            return new FileListing([FileEntry::folder('g.'.$id, CelebrityFiles::GALLERY)], $path);
        }
        $path[] = ['id' => 'g.'.$id, 'name' => CelebrityFiles::GALLERY];
        $images = $this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity, 'status' => CelebrityImage::READY], ['createdAt' => 'ASC']);
        if ('g' === $kind) {
            $sources = array_unique(array_map(static fn (CelebrityImage $i): string => $i->getSource(), $images));
            if ($this->canEdit()) {
                $sources[] = CelebrityImage::UPLOAD;
            }
            $items = [];
            foreach (CelebrityFiles::SOURCE_FOLDERS as $code => $name) {
                if (\in_array($code, $sources, true)) {
                    $items[] = FileEntry::folder('s.'.$id.'.'.$code, $name);
                }
            }

            return new FileListing($items, $path);
        }
        if (null === $source) {
            throw new FileException($this->trans('Dossier introuvable.'), 404);
        }
        $path[] = ['id' => 's.'.$id.'.'.$source, 'name' => CelebrityFiles::SOURCE_FOLDERS[$source]];
        $items = [];
        foreach ($images as $image) {
            if ($image->getSource() === $source) {
                $items[] = self::entry($image);
            }
        }
        $upload = CelebrityImage::UPLOAD === $source && $this->canEdit();

        return new FileListing($items, $path, $upload, $this->canEdit(), $upload ? self::ACCEPT : null);
    }

    public function upload(?string $folder, UploadedFile $file): FileEntry
    {
        [$kind, $celebrity, $source] = null === $folder ? ['', null, null] : $this->parse($folder);
        $user = $this->security->getUser();
        if ('s' !== $kind || CelebrityImage::UPLOAD !== $source || null === $celebrity || !$user instanceof User || !$this->canEdit()) {
            throw new FileException($this->trans('Les images s’envoient dans le dossier « Envoyées » d’une galerie (droit de gestion des fiches).'), 403);
        }
        if (!$file->isValid() || $file->getSize() > CelebrityFiles::MAX_BYTES) {
            throw new FileException($this->trans('Image trop volumineuse (25 Mo au plus).'), 413);
        }
        try {
            $image = $this->gallery->upload($celebrity, (string) file_get_contents($file->getPathname()), $user, null, $file->getClientOriginalName());
        } catch (GalleryException $e) {
            throw new FileException($this->trans($e->getMessage()), 422);
        }

        return self::entry($image);
    }

    public function remove(array $ids): void
    {
        if (!$this->canEdit()) {
            throw new FileException($this->trans('Accès refusé.'), 403);
        }
        $images = [];
        foreach ($ids as $id) {
            $image = str_starts_with($id, 'i.') && Uuid::isValid(substr($id, 2)) ? $this->em->find(CelebrityImage::class, Uuid::fromString(substr($id, 2))) : null;
            if (!$image instanceof CelebrityImage) {
                throw new FileException($this->trans('Seules les images des galeries peuvent être supprimées ici.'));
            }
            $images[] = $image;
        }
        foreach ($images as $image) {
            $this->gallery->remove($image);
        }
    }

    /** @return array{0: string, 1: Celebrity, 2: ?string} */
    private function parse(string $folder): array
    {
        if (1 !== preg_match('/^([cgs])\.([0-9a-f-]{36})(?:\.([a-z]+))?$/', $folder, $m) || !Uuid::isValid($m[2])) {
            throw new FileException($this->trans('Dossier introuvable.'), 404);
        }
        $source = $m[3] ?? null;
        $celebrity = $this->em->find(Celebrity::class, Uuid::fromString($m[2]));
        if (!$celebrity instanceof Celebrity || ('s' === $m[1]) !== (null !== $source) || (null !== $source && !isset(CelebrityFiles::SOURCE_FOLDERS[$source]))) {
            throw new FileException($this->trans('Dossier introuvable.'), 404);
        }

        return [$m[1], $celebrity, $source];
    }

    private function canEdit(): bool
    {
        return $this->security->isGranted(SheetController::PERMISSION_EDIT);
    }

    private static function folderName(Celebrity $celebrity): string
    {
        return $celebrity->getFolder() ?? FileNames::sanitize($celebrity->getName(), 'Sans nom');
    }

    private static function entry(CelebrityImage $image): FileEntry
    {
        $id = $image->getId()->toRfc4122();
        $file = (string) $image->getFile();
        $name = CelebrityFiles::isLegacy($file)
            ? FileNames::sanitize(Gallery::baseName($image), 'Image', 80).'.'.pathinfo($file, \PATHINFO_EXTENSION)
            : basename($file);
        $base = '/api/ext/'.CelebrityFiles::PLUGIN.'/images/'.$id;

        return new FileEntry('i.'.$id, $name, false, $image->getMime(), $image->getSize(), $image->getCreatedAt(), $base.'/file', $base.'/thumb', $image->getWidth(), $image->getHeight());
    }

    /** @param array<string, string|int|float> $parameters */
    private function trans(string $source, array $parameters = []): string
    {
        return $this->translator->trans($source, $parameters, CelebrityFiles::PLUGIN);
    }
}
