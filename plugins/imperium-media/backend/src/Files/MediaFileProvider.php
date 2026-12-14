<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Files;

use App\I18n\Translator;
use App\Plugin\Sdk\Files\FileEntry;
use App\Plugin\Sdk\Files\FileException;
use App\Plugin\Sdk\Files\FileListing;
use App\Plugin\Sdk\Files\FileProvider;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Api\MediaCatalog;
use Plugin\Imperium\Media\Entity\MediaImage;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Service\MediaFiles;
use Plugin\Imperium\Media\Service\MediaFolders;
use Plugin\Imperium\Media\Service\MediaGallery;
use Plugin\Imperium\Media\Service\MediaLayout;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Images des fiches Médias dans le gestionnaire de fichiers (plugin « Fichiers », cœur ≥ 0.1.9) :
 * Médias / {Films, Séries TV} / {œuvre} / {Affiche, Fond, Affiches/, Fonds/, Logos/}.
 * Lecture : droit `imperium.media.view` ; suppression d'images TMDB copiées : droit `imperium.media.edit` (elles ne
 * sont pas recopiées aux actualisations suivantes). Pas d'envoi : les images viennent de TMDB.
 *
 * Identifiants locaux : `k.{movie|tv}`, `m.{fiche}`, `t.{fiche}.{type}`, `p.{fiche}` (affiche), `b.{fiche}` (fond),
 * `i.{image}`.
 */
final readonly class MediaFileProvider implements FileProvider
{
    private const int MAX_ITEMS = 2000;

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private Translator $translator,
        private MediaGallery $gallery,
        private MediaLayout $layout,
    ) {
    }

    public function key(): string
    {
        return 'media';
    }

    public function label(): string
    {
        return $this->trans('Médias');
    }

    public function canView(): bool
    {
        return $this->security->isGranted(MediaCatalog::PERMISSION_VIEW);
    }

    public function list(?string $folder): FileListing
    {
        $this->assertView();
        $this->layout->schedule();
        if (null === $folder) {
            return new FileListing(array_map(static fn (string $kind, string $name): FileEntry => FileEntry::folder('k.'.$kind, $name), array_keys(MediaFiles::KIND_FOLDERS), array_values(MediaFiles::KIND_FOLDERS)));
        }
        if (1 === preg_match('/^k\.(movie|tv)$/', $folder, $m)) {
            /** @var list<MediaItem> $items */
            $items = $this->em->getRepository(MediaItem::class)->findBy(['kind' => $m[1]], ['sortTitle' => 'ASC'], self::MAX_ITEMS);

            return new FileListing(
                array_map(static fn (MediaItem $i): FileEntry => FileEntry::folder('m.'.$i->getId()->toRfc4122(), self::folderName($i), $i->getUpdatedAt()), $items),
                [['id' => 'k.'.$m[1], 'name' => MediaFiles::KIND_FOLDERS[$m[1]]]],
            );
        }
        if (1 !== preg_match('/^([mt])\.([0-9a-f-]{36})(?:\.(poster|backdrop|logo))?$/', $folder, $m) || ('t' === $m[1]) !== isset($m[3])) {
            throw new FileException($this->trans('Dossier introuvable.'), 404);
        }
        $item = $this->item($m[2]);
        $id = $item->getId()->toRfc4122();
        $kind = $item->getKind();
        $path = [
            ['id' => 'k.'.$kind, 'name' => MediaFiles::KIND_FOLDERS[$kind] ?? $kind],
            ['id' => 'm.'.$id, 'name' => self::folderName($item)],
        ];
        $ready = array_values(array_filter($this->gallery->of($item), static fn (MediaImage $i): bool => MediaImage::READY === $i->getStatus()));
        if ('m' === $m[1]) {
            $items = [];
            foreach (MediaFiles::TYPE_FOLDERS as $type => $name) {
                if ([] !== array_filter($ready, static fn (MediaImage $i): bool => $i->getType() === $type)) {
                    $items[] = FileEntry::folder('t.'.$id.'.'.$type, $name);
                }
            }
            foreach (['poster' => [$item->getPoster(), MediaFiles::POSTER], 'backdrop' => [$item->getBackdrop(), MediaFiles::BACKDROP]] as $role => [$file, $name]) {
                if (null !== $file) {
                    $extension = pathinfo($file, \PATHINFO_EXTENSION);
                    $url = '/api/ext/'.MediaFiles::PLUGIN.'/items/'.$id.'/'.$role;
                    $items[] = new FileEntry(('poster' === $role ? 'p.' : 'b.').$id, $name.'.'.$extension, false, 'png' === $extension ? 'image/png' : 'image/jpeg', null, $item->getSyncedAt() ?? $item->getUpdatedAt(), $url, $url);
                }
            }

            return new FileListing($items, $path);
        }
        $type = $m[3] ?? '';
        $path[] = ['id' => 't.'.$id.'.'.$type, 'name' => MediaFiles::TYPE_FOLDERS[$type] ?? $type];
        $items = [];
        foreach ($ready as $image) {
            if ($image->getType() === $type) {
                $items[] = self::entry($image);
            }
        }

        return new FileListing($items, $path, false, $this->canEdit());
    }

    public function upload(?string $folder, UploadedFile $file): FileEntry
    {
        throw new FileException($this->trans('Les images des fiches Médias viennent de TMDB : aucun envoi ici.'), 403);
    }

    public function remove(array $ids): void
    {
        if (!$this->canEdit()) {
            throw new FileException($this->trans('Accès refusé.'), 403);
        }
        $images = [];
        foreach ($ids as $id) {
            $image = str_starts_with($id, 'i.') && Uuid::isValid(substr($id, 2)) ? $this->em->find(MediaImage::class, Uuid::fromString(substr($id, 2))) : null;
            if (!$image instanceof MediaImage || MediaImage::READY !== $image->getStatus()) {
                throw new FileException($this->trans('Seules les images des dossiers Affiches, Fonds et Logos peuvent être supprimées ici.'));
            }
            $images[] = $image;
        }
        foreach ($images as $image) {
            $this->gallery->discard($image);
        }
    }

    private function item(string $id): MediaItem
    {
        $item = Uuid::isValid($id) ? $this->em->find(MediaItem::class, Uuid::fromString($id)) : null;

        return $item instanceof MediaItem ? $item : throw new FileException($this->trans('Dossier introuvable.'), 404);
    }

    private function assertView(): void
    {
        if (!$this->canView()) {
            throw new FileException($this->trans('Accès refusé.'), 403);
        }
    }

    private function canEdit(): bool
    {
        return $this->security->isGranted(MediaCatalog::PERMISSION_EDIT);
    }

    private static function folderName(MediaItem $item): string
    {
        $folder = $item->getFolder();

        return null === $folder ? MediaFolders::label($item) : basename($folder);
    }

    private static function entry(MediaImage $image): FileEntry
    {
        $id = $image->getId()->toRfc4122();
        $file = (string) $image->getFile();
        $name = MediaFiles::isLegacy($file) ? basename($image->getTmdbPath()) : basename($file);
        $base = '/api/ext/'.MediaFiles::PLUGIN.'/images/'.$id;

        return new FileEntry('i.'.$id, $name, false, str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg', null, $image->getCreatedAt(), $base.'/file', $base.'/thumb', $image->getWidth(), $image->getHeight());
    }

    /** @param array<string, string|int|float> $parameters */
    private function trans(string $source, array $parameters = []): string
    {
        return $this->translator->trans($source, $parameters, MediaFiles::PLUGIN);
    }
}
