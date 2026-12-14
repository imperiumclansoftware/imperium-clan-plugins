<?php

declare(strict_types=1);

namespace Plugin\Imperium\Files\Service;

use App\I18n\Translator;
use App\Plugin\Sdk\Files\FileEntry;
use App\Plugin\Sdk\Files\FileException;
use App\Plugin\Sdk\Files\FileListing;
use App\Plugin\Sdk\Files\FileNames;
use App\Plugin\Sdk\Files\FileProvider;
use App\Plugin\Storage\PluginStorage;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Espace partagé du plugin : vrais dossiers sous ICC_PLUGIN_DATA_DIR/imperium.files, lisibles sur le disque.
 * Identifiants : chemin relatif encodé en base64url, toujours revalidé (segments sûrs, aucun `..`, aucun lien
 * symbolique, rien hors de la racine). Lecture : droit `view` ; modifications : droit `manage`.
 */
final readonly class SharedSpace implements FileProvider
{
    public const string PLUGIN = 'imperium.files';
    public const string KEY = 'shared';
    public const string PERMISSION_VIEW = 'imperium.files.view';
    public const string PERMISSION_MANAGE = 'imperium.files.manage';
    public const int MAX_BYTES = 25 * 1024 * 1024;
    public const int MAX_ITEMS = 2000;
    /** Types affichés dans le navigateur ; tous les autres sont téléchargés (pièce jointe, CSP sandbox). */
    public const array INLINE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'video/mp4', 'video/webm', 'audio/mpeg', 'audio/ogg', 'application/pdf', 'text/plain'];

    public function __construct(
        private PluginStorage $storage,
        private Security $security,
        private Translator $translator,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return $this->trans('Espace partagé');
    }

    public function canView(): bool
    {
        return $this->security->isGranted(self::PERMISSION_VIEW);
    }

    public function canManage(): bool
    {
        return $this->security->isGranted(self::PERMISSION_MANAGE);
    }

    public function list(?string $folder): FileListing
    {
        $this->assertView();
        $relative = $this->relativeOf($folder);
        $dir = $this->absolute($relative, true);
        $items = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (str_starts_with($name, '.') || \count($items) >= self::MAX_ITEMS) {
                continue;
            }
            $path = $dir.'/'.$name;
            if (is_link($path) || (!is_dir($path) && !is_file($path)) || null === FileNames::relative($name)) {
                continue;
            }
            $items[] = $this->entry(ltrim($relative.'/'.$name, '/'), $path);
        }
        $path = [];
        $walked = '';
        foreach ('' === $relative ? [] : explode('/', $relative) as $segment) {
            $walked = ltrim($walked.'/'.$segment, '/');
            $path[] = ['id' => self::encode($walked), 'name' => $segment];
        }
        $manage = $this->canManage();

        return new FileListing($items, $path, $manage, $manage);
    }

    public function upload(?string $folder, UploadedFile $file): FileEntry
    {
        $this->assertManage();
        if (!$file->isValid()) {
            throw new FileException($this->trans('Le fichier n’a pas pu être reçu (25 Mo au plus).'));
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new FileException($this->trans('Fichier trop volumineux (25 Mo au plus).'), 413);
        }
        $relative = $this->relativeOf($folder);
        $dir = $this->absolute($relative, true);
        $original = FileNames::sanitize(pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME), 'Fichier');
        $extension = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', pathinfo($file->getClientOriginalName(), \PATHINFO_EXTENSION)));
        $name = FileNames::unique($original, static fn (string $n): bool => file_exists($dir.'/'.$n), substr($extension, 0, 10));
        $file->move($dir, $name);
        chmod($dir.'/'.$name, 0o640);

        return $this->entry(ltrim($relative.'/'.$name, '/'), $dir.'/'.$name);
    }

    public function remove(array $ids): void
    {
        $this->assertManage();
        $paths = array_map(fn (string $id): string => $this->absolute($this->relativeOf($id), false), $ids);
        foreach ($paths as $path) {
            if ($path === $this->root()) {
                throw new FileException($this->trans('La racine ne peut pas être supprimée.'));
            }
        }
        foreach ($paths as $path) {
            is_dir($path) ? self::removeTree($path) : @unlink($path);
        }
    }

    public function createFolder(?string $parent, string $name): FileEntry
    {
        $this->assertManage();
        $name = $this->checkedName($name);
        $relative = $this->relativeOf($parent);
        $dir = $this->absolute($relative, true);
        if (file_exists($dir.'/'.$name)) {
            throw new FileException($this->trans('Un élément porte déjà ce nom.'), 409);
        }
        if (!mkdir($dir.'/'.$name, 0o750)) {
            throw new FileException($this->trans('Dossier impossible à créer.'), 500);
        }

        return $this->entry(ltrim($relative.'/'.$name, '/'), $dir.'/'.$name);
    }

    public function rename(string $id, string $name): FileEntry
    {
        $this->assertManage();
        $name = $this->checkedName($name);
        $relative = $this->relativeOf($id);
        $path = $this->absolute($relative, false);
        if ($path === $this->root()) {
            throw new FileException($this->trans('La racine ne peut pas être renommée.'));
        }
        $target = \dirname($path).'/'.$name;
        if ($target !== $path && file_exists($target)) {
            throw new FileException($this->trans('Un élément porte déjà ce nom.'), 409);
        }
        rename($path, $target);
        $parent = \dirname($relative);

        return $this->entry(ltrim(('.' === $parent ? '' : $parent).'/'.$name, '/'), $target);
    }

    /** @param list<string> $ids */
    public function move(array $ids, ?string $target): void
    {
        $this->assertManage();
        $targetDir = $this->absolute($this->relativeOf($target), true);
        $moves = [];
        foreach ($ids as $id) {
            $path = $this->absolute($this->relativeOf($id), false);
            if ($path === $this->root() || $targetDir === $path || str_starts_with($targetDir.'/', $path.'/')) {
                throw new FileException($this->trans('Un dossier ne peut pas être déplacé dans lui-même.'));
            }
            if (\dirname($path) === $targetDir) {
                continue;
            }
            if (file_exists($targetDir.'/'.basename($path))) {
                throw new FileException($this->trans('« {name} » existe déjà dans le dossier de destination.', ['name' => basename($path)]), 409);
            }
            $moves[] = $path;
        }
        foreach ($moves as $path) {
            rename($path, $targetDir.'/'.basename($path));
        }
    }

    /**
     * Fichier à servir : chemin, type réel, affichage dans le navigateur permis.
     *
     * @return array{path: string, type: string, name: string, inline: bool}
     */
    public function content(string $id): array
    {
        $this->assertView();
        $path = $this->absolute($this->relativeOf($id), false);
        if (!is_file($path)) {
            throw new FileException($this->trans('Fichier introuvable.'), 404);
        }
        $type = self::mimeOf($path);

        return ['path' => $path, 'type' => $type, 'name' => basename($path), 'inline' => \in_array($type, self::INLINE_TYPES, true)];
    }

    public static function encode(string $relative): string
    {
        return rtrim(strtr(base64_encode($relative), '+/', '-_'), '=');
    }

    private function entry(string $relative, string $path): FileEntry
    {
        $modified = (new \DateTimeImmutable())->setTimestamp((int) filemtime($path));
        if (is_dir($path)) {
            return FileEntry::folder(self::encode($relative), basename($path), $modified);
        }
        $type = self::mimeOf($path);
        $url = '/api/ext/'.self::PLUGIN.'/content/'.self::KEY.':'.self::encode($relative);
        $image = str_starts_with($type, 'image/') && \in_array($type, self::INLINE_TYPES, true);
        $size = $image ? @getimagesize($path) : false;

        return new FileEntry(self::encode($relative), basename($path), false, $type, (int) filesize($path), $modified, $url, $image ? $url : null, \is_array($size) ? $size[0] : null, \is_array($size) ? $size[1] : null);
    }

    /** Chemin relatif d'un identifiant ('' pour la racine) ; FileException s'il est invalide. */
    private function relativeOf(?string $id): string
    {
        if (null === $id || '' === $id) {
            return '';
        }
        $decoded = 1 === preg_match('/^[A-Za-z0-9_-]{1,1400}$/', $id) ? base64_decode(strtr($id, '-_', '+/'), true) : false;
        $relative = false === $decoded ? null : FileNames::relative($decoded);
        if (null === $relative || str_contains('/'.$relative, '/.')) {
            throw new FileException($this->trans('Élément introuvable.'), 404);
        }

        return $relative;
    }

    /** Chemin absolu existant sous la racine (sans lien symbolique) ; `$folder` exige un dossier. */
    private function absolute(string $relative, bool $folder): string
    {
        $root = $this->root();
        $path = '' === $relative ? $root : $root.'/'.$relative;
        $real = realpath($path);
        if (false === $real || ($real !== $root && !str_starts_with($real, $root.'/')) || $real !== $path || ($folder && !is_dir($real))) {
            throw new FileException($this->trans('Élément introuvable.'), 404);
        }

        return $real;
    }

    private function root(): string
    {
        $root = realpath($this->storage->directory(self::PLUGIN));

        return false === $root ? throw new FileException($this->trans('Espace partagé indisponible.'), 500) : $root;
    }

    private function checkedName(string $name): string
    {
        $name = trim($name);
        if (null === FileNames::relative($name) || str_starts_with($name, '.') || mb_strlen($name) > 120) {
            throw new FileException($this->trans('Nom invalide : 120 caractères au plus, sans barre oblique ni : * ? " < > |, ne commençant pas par un point.'));
        }

        return $name;
    }

    private function assertView(): void
    {
        if (!$this->canView()) {
            throw new FileException($this->trans('Accès refusé.'), 403);
        }
    }

    private function assertManage(): void
    {
        if (!$this->canManage()) {
            throw new FileException($this->trans('Accès refusé.'), 403);
        }
    }

    /** @param array<string, string|int|float> $parameters */
    private function trans(string $source, array $parameters = []): string
    {
        return $this->translator->trans($source, $parameters, self::PLUGIN);
    }

    private static function mimeOf(string $path): string
    {
        $type = (new \finfo(\FILEINFO_MIME_TYPE))->file($path);

        return \is_string($type) && '' !== $type ? $type : 'application/octet-stream';
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $path = $dir.'/'.$name;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
