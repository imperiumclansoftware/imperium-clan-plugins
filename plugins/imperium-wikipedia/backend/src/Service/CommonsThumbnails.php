<?php

declare(strict_types=1);

namespace Plugin\Imperium\Wikipedia\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vignettes de Wikimedia Commons servies par l'instance (CSP img-src 'self', IP des membres non transmises),
 * gardées sur disque. Largeurs fixes, JPEG / PNG / WebP vérifiés sur leur contenu réel.
 */
final readonly class CommonsThumbnails
{
    public const array WIDTHS = [120, 330, 500, 960, 1280]; // marches standard de Wikimedia
    private const int MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private Wikipedia $wikipedia,
        #[Autowire('%kernel.project_dir%/var/imperium-wikipedia/thumbnails')] private string $dir,
    ) {
    }

    /** @return array{file: string, type: string} fichier local de la vignette (téléchargée au premier appel) */
    public function get(string $file, int $width): array
    {
        if (!\in_array($width, self::WIDTHS, true)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }
        $name = Wikipedia::fileName($file);
        $base = $this->dir.'/'.$width.'/'.hash('xxh128', $name);
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'] as $extension => $type) {
            if (is_file($base.'.'.$extension)) {
                return ['file' => $base.'.'.$extension, 'type' => $type];
            }
        }

        $info = $this->wikipedia->file($name, $width);
        $url = $info['downloadUrl'];
        \assert(\is_string($url));
        $image = $this->wikipedia->fetchImage($url, self::MAX_BYTES);
        $extension = match ($image['mime']) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        $local = $base.'.'.$extension;
        if (!is_dir(\dirname($local)) && !mkdir(\dirname($local), 0o755, true) && !is_dir(\dirname($local))) {
            throw new \RuntimeException('Dossier des vignettes Wikimedia inaccessible.');
        }
        $tmp = $local.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, $image['content']);
        rename($tmp, $local); // écriture atomique : jamais de fichier partiel servi

        return ['file' => $local, 'type' => $image['mime']];
    }
}
