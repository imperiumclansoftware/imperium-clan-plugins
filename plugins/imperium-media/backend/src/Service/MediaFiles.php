<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Service;

use App\Plugin\Sdk\Files\FileNames;
use App\Plugin\Storage\PluginStorage;
use Plugin\Imperium\Media\Entity\MediaImage;
use Symfony\Component\Uid\Uuid;

/**
 * Images des fiches dans le stockage du plugin (ICC_PLUGIN_DATA_DIR/imperium.media), hors de public/, rangées dans un
 * dossier lisible par œuvre :
 *
 *   Films/Inception (2010)/{Affiche.jpg, Fond.jpg, Affiches/, Fonds/, Logos/, .vignettes/}
 *   Séries TV/The Morning Show (2019)/…
 *
 * Les chemins enregistrés sont relatifs au dossier de l'œuvre (renommer la fiche ne renomme que son dossier).
 * Ancien format (1.0, 1.1) : nom seul « <uuid>.jpg » dans images/, lu tant que la réorganisation n'est pas faite.
 * Seuls les JPEG et PNG vérifiés par leurs octets sont acceptés.
 */
final readonly class MediaFiles
{
    public const string PLUGIN = 'imperium.media';
    public const string LEGACY_PATTERN = '/^[0-9a-f-]{36}\.(jpg|png)$/';
    public const array KIND_FOLDERS = ['movie' => 'Films', 'tv' => 'Séries TV'];
    public const array TYPE_FOLDERS = [MediaImage::POSTER => 'Affiches', MediaImage::BACKDROP => 'Fonds', MediaImage::LOGO => 'Logos'];
    public const string POSTER = 'Affiche';
    public const string BACKDROP = 'Fond';
    public const string THUMBS = '.vignettes';
    private const string LEGACY_DIR = 'images';
    private const string LAYOUT_MARKER = '.disposition-2';

    public function __construct(
        private PluginStorage $storage,
    ) {
    }

    /** Extension d'une image JPEG ou PNG d'après ses premiers octets. */
    public static function extension(string $content): string
    {
        return match (true) {
            str_starts_with($content, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($content, "\x89PNG") => 'png',
            default => throw new \RuntimeException('Image non prise en charge.'),
        };
    }

    /**
     * Enregistre une image sous un nom lisible dans un sous-dossier de l'œuvre (`$dir` vide : à sa racine). `$replace` :
     * fichier précédent du même rôle (affiche, fond), remplacé sur place. Renvoie le chemin relatif au dossier de l'œuvre.
     */
    public function store(string $content, string $folder, string $dir, string $baseName, ?string $replace = null): string
    {
        $extension = self::extension($content);
        $target = $this->directory($folder.('' === $dir ? '' : '/'.$dir));
        $base = FileNames::sanitize($baseName, 'Image', 80);
        $wanted = $base.'.'.$extension;
        $relative = ('' === $dir ? '' : $dir.'/');
        $name = $replace === $relative.$wanted ? $wanted : FileNames::unique($base, static fn (string $n): bool => file_exists($target.'/'.$n), $extension);
        if (false === file_put_contents($target.'/'.$name.'.tmp', $content) || !rename($target.'/'.$name.'.tmp', $target.'/'.$name)) {
            @unlink($target.'/'.$name.'.tmp');
            throw new \RuntimeException('Image impossible à enregistrer.');
        }
        chmod($target.'/'.$name, 0o640);

        return $relative.$name;
    }

    public function storeThumb(string $content, string $folder): string
    {
        return $this->store($content, $folder, self::THUMBS, Uuid::v4()->toRfc4122());
    }

    /** @return array{path: string, type: string}|null */
    public function find(?string $folder, ?string $file): ?array
    {
        $path = $this->path($folder, $file);
        if (null === $path || !is_file($path) || is_link($path)) {
            return null;
        }

        return ['path' => $path, 'type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'];
    }

    /** Supprime un fichier et les sous-dossiers vidés (jamais le dossier de l'œuvre). */
    public function remove(?string $folder, ?string $file): void
    {
        $path = $this->path($folder, $file);
        if (null === $path || !is_file($path)) {
            return;
        }
        @unlink($path);
        if (null !== $folder && !self::isLegacy($file)) {
            $stop = $this->root().'/'.$folder;
            for ($dir = \dirname($path); $dir !== $stop && str_starts_with($dir, $stop.'/'); $dir = \dirname($dir)) {
                if (!@rmdir($dir)) {
                    break;
                }
            }
        }
    }

    public function removeFolder(?string $folder): void
    {
        if (null !== $folder && self::validFolder($folder)) {
            self::removeTree($this->root().'/'.$folder);
        }
    }

    public function renameFolder(string $from, string $to): void
    {
        if (!self::validFolder($from) || !self::validFolder($to)) {
            throw new \InvalidArgumentException('Dossier invalide.');
        }
        $source = $this->root().'/'.$from;
        if (is_dir($source)) {
            $this->directory(\dirname($to));
            if (!rename($source, $this->root().'/'.$to)) {
                throw new \RuntimeException('Dossier impossible à renommer.');
            }
        }
    }

    public function folderExists(string $folder): bool
    {
        return file_exists($this->root().'/'.$folder);
    }

    /** Range une image de l'ancien format ; renvoie son chemin relatif au dossier de l'œuvre, ou null si elle manque. */
    public function relocateLegacy(string $name, string $folder, string $dir, string $baseName): ?string
    {
        $from = $this->path(null, $name);
        if (null === $from || !is_file($from)) {
            return null;
        }

        $relative = $this->store((string) file_get_contents($from), $folder, $dir, $baseName);
        @unlink($from);

        return $relative;
    }

    public static function isLegacy(?string $file): bool
    {
        return null !== $file && 1 === preg_match(self::LEGACY_PATTERN, $file);
    }

    /** Dossier d'une œuvre : « Films/<nom> » ou « Séries TV/<nom> ». */
    public static function validFolder(string $folder): bool
    {
        $parts = explode('/', $folder);

        return 2 === \count($parts) && \in_array($parts[0], self::KIND_FOLDERS, true)
            && null !== FileNames::relative($parts[1]) && !str_starts_with($parts[1], '.');
    }

    public function layoutDone(): bool
    {
        return is_file($this->root().'/'.self::LAYOUT_MARKER);
    }

    public function markLayoutDone(): void
    {
        file_put_contents($this->root().'/'.self::LAYOUT_MARKER, (new \DateTimeImmutable())->format(\DATE_ATOM));
        @rmdir($this->root().'/'.self::LEGACY_DIR); // seulement s'il est vide
    }

    private function path(?string $folder, ?string $file): ?string
    {
        if (null === $file) {
            return null;
        }
        if (self::isLegacy($file)) {
            return $this->root().'/'.self::LEGACY_DIR.'/'.$file;
        }
        if (null === $folder || !self::validFolder($folder) || null === FileNames::relative($file)) {
            return null;
        }

        return $this->root().'/'.$folder.'/'.$file;
    }

    private function directory(string $relative): string
    {
        $dir = $this->root().'/'.$relative;
        if (!is_dir($dir) && !mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Dossier des images impossible à créer.');
        }

        return $dir;
    }

    private function root(): string
    {
        return $this->storage->directory(self::PLUGIN);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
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
