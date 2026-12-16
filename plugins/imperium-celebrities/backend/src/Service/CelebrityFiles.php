<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use App\Plugin\Sdk\Files\FileNames;
use App\Plugin\Storage\PluginStorage;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Symfony\Component\Uid\Uuid;

/**
 * Images des galeries dans le stockage du plugin (ICC_PLUGIN_DATA_DIR/imperium.celebrities), hors de public/, rangées
 * dans un dossier lisible par fiche :
 *
 *   Marion Cotillard/Galerie/{Envoyées, Téléchargements, Immich, TMDB, Wikimedia}/<nom>.jpg
 *   Marion Cotillard/.vignettes/<uuid>.jpg
 *
 * Les chemins enregistrés sont relatifs au dossier de la fiche (renommer la fiche ne renomme que son dossier).
 * Ancien format (2.0, 2.1) : nom seul « <uuid>.jpg » dans images/, lu tant que la réorganisation n'est pas faite.
 * Seuls les JPEG, PNG et WebP vérifiés par leurs octets sont acceptés (jamais de SVG).
 */
final readonly class CelebrityFiles
{
    public const string PLUGIN = 'imperium.celebrities';
    public const string LEGACY_PATTERN = '/^[0-9a-f-]{36}\.(jpg|png|webp)$/';
    public const int MAX_BYTES = 25 * 1024 * 1024;
    public const string GALLERY = 'Galerie';
    public const string THUMBS = '.vignettes';
    /** Dossier de chaque source dans la galerie (noms fixes sur le disque). */
    public const array SOURCE_FOLDERS = [
        CelebrityImage::UPLOAD => 'Envoyées',
        CelebrityImage::DOWNLOADER => 'Téléchargements',
        CelebrityImage::IMMICH => 'Immich',
        CelebrityImage::TMDB => 'TMDB',
        CelebrityImage::WIKIMEDIA => 'Wikimedia',
        CelebrityImage::OPENVERSE => 'Openverse',
    ];
    private const string LEGACY_DIR = 'images';
    private const string LAYOUT_MARKER = '.disposition-2';
    private const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private PluginStorage $storage,
    ) {
    }

    /** Type réel d'une image d'après ses premiers octets ; null si ce n'est pas un JPEG, PNG ou WebP. */
    public static function sniff(string $content): ?string
    {
        return match (true) {
            str_starts_with($content, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($content, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($content, 'RIFF') && 'WEBP' === substr($content, 8, 4) => 'image/webp',
            default => null,
        };
    }

    /** Chemin d'une source dans le dossier d'une fiche (« Galerie/TMDB »). */
    public static function sourceFolder(string $source): string
    {
        return self::GALLERY.'/'.(self::SOURCE_FOLDERS[$source] ?? 'Autres');
    }

    /**
     * Enregistre une image dans le dossier de sa source ; renvoie son chemin (relatif au dossier de la fiche), son type
     * et ses dimensions.
     *
     * @return array{name: string, mime: string, width: ?int, height: ?int}
     */
    public function store(string $content, string $folder, string $source, string $baseName): array
    {
        $mime = self::sniff($content);
        if (null === $mime || \strlen($content) > self::MAX_BYTES) {
            throw new \RuntimeException('Image non prise en charge.');
        }
        $size = @getimagesizefromstring($content);
        $relativeDir = self::sourceFolder($source);
        $dir = $this->directory($folder.'/'.$relativeDir);
        $name = FileNames::unique(FileNames::sanitize($baseName, 'Image', 80), static fn (string $n): bool => file_exists($dir.'/'.$n), self::EXTENSIONS[$mime]);
        $this->write($dir.'/'.$name, $content);

        return ['name' => $relativeDir.'/'.$name, 'mime' => $mime, 'width' => \is_array($size) ? $size[0] : null, 'height' => \is_array($size) ? $size[1] : null];
    }

    /** Enregistre une vignette ; renvoie son chemin relatif au dossier de la fiche. */
    public function storeThumb(string $content, string $folder): string
    {
        $mime = self::sniff($content) ?? throw new \RuntimeException('Vignette non prise en charge.');
        $name = Uuid::v4()->toRfc4122().'.'.self::EXTENSIONS[$mime];
        $this->write($this->directory($folder.'/'.self::THUMBS).'/'.$name, $content);

        return self::THUMBS.'/'.$name;
    }

    /** @return array{path: string, type: string}|null */
    public function find(?string $folder, ?string $file): ?array
    {
        $path = $this->path($folder, $file);
        if (null === $path || !is_file($path) || is_link($path)) {
            return null;
        }
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        return ['path' => $path, 'type' => (string) (array_search($extension, self::EXTENSIONS, true) ?: 'application/octet-stream')];
    }

    /** Supprime un fichier et les dossiers vidés au-dessus de lui (jamais le dossier de la fiche). */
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

    /** Supprime le dossier d'une fiche et tout son contenu. */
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
        if (is_dir($source) && !rename($source, $this->root().'/'.$to)) {
            throw new \RuntimeException('Dossier impossible à renommer.');
        }
    }

    public function folderExists(string $folder): bool
    {
        return file_exists($this->root().'/'.$folder);
    }

    /**
     * Range une image de l'ancien format dans le dossier de la fiche ; renvoie son nouveau chemin (relatif à ce
     * dossier), ou null si le fichier n'existe plus.
     */
    public function relocateLegacy(string $name, string $folder, string $target): ?string
    {
        $from = $this->path(null, $name);
        if (null === $from || !is_file($from)) {
            return null;
        }
        $relativeDir = \dirname($target);
        $dir = $this->directory($folder.('.' === $relativeDir ? '' : '/'.$relativeDir));
        $extension = pathinfo($name, \PATHINFO_EXTENSION);
        $base = FileNames::sanitize(pathinfo($target, \PATHINFO_FILENAME), 'Image', 80);
        $final = FileNames::unique($base, static fn (string $n): bool => file_exists($dir.'/'.$n), $extension);
        if (!rename($from, $dir.'/'.$final)) {
            throw new \RuntimeException('Image impossible à déplacer.');
        }

        return ('.' === $relativeDir ? '' : $relativeDir.'/').$final;
    }

    public static function isLegacy(?string $file): bool
    {
        return null !== $file && 1 === preg_match(self::LEGACY_PATTERN, $file);
    }

    public static function validFolder(string $folder): bool
    {
        return null !== FileNames::relative($folder) && !str_contains($folder, '/') && !str_starts_with($folder, '.') && self::LEGACY_DIR !== $folder;
    }

    /** La réorganisation des anciens fichiers est terminée. */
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

    private function write(string $target, string $content): void
    {
        if (false === file_put_contents($target.'.tmp', $content) || !rename($target.'.tmp', $target)) {
            @unlink($target.'.tmp');
            throw new \RuntimeException('Image impossible à enregistrer.');
        }
        chmod($target, 0o640);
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
