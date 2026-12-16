<?php

declare(strict_types=1);

namespace Plugin\Imperium\Openverse\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vignettes d'Openverse servies par l'instance (CSP img-src 'self', IP des membres non transmises), gardées sur
 * disque. JPEG / PNG / WebP vérifiés sur leur contenu réel.
 */
final readonly class OpenverseThumbnails
{
    public function __construct(
        private Openverse $openverse,
        #[Autowire('%kernel.project_dir%/var/imperium-openverse/thumbnails')] private string $dir,
    ) {
    }

    /** @return array{file: string, type: string} fichier local de la vignette (téléchargée au premier appel) */
    public function get(string $id): array
    {
        if (1 !== preg_match(Openverse::ID_PATTERN, $id)) {
            throw OpenverseException::of(OpenverseException::INVALID);
        }
        $base = $this->dir.'/'.substr($id, 0, 2).'/'.$id;
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'] as $extension => $type) {
            if (is_file($base.'.'.$extension)) {
                return ['file' => $base.'.'.$extension, 'type' => $type];
            }
        }

        $image = $this->openverse->thumbnail($id);
        $extension = match ($image['mime']) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        $local = $base.'.'.$extension;
        if (!is_dir(\dirname($local)) && !mkdir(\dirname($local), 0o755, true) && !is_dir(\dirname($local))) {
            throw new \RuntimeException('Dossier des vignettes Openverse inaccessible.');
        }
        $tmp = $local.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, $image['content']);
        rename($tmp, $local); // écriture atomique : jamais de fichier partiel servi

        return ['file' => $local, 'type' => $image['mime']];
    }
}
