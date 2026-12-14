<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use Plugin\Imperium\Downloader\Platform\Tool;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Outils externes : cherchés dans le PATH puis dans /opt/media-tools/bin (image Docker construite avec
 * ICC_MEDIA_TOOLS=1). Jamais un chemin saisi dans l'interface : l'administrateur ne choisit pas l'exécutable lancé.
 */
final class Toolbox
{
    private const array EXTRA_DIRS = ['/opt/media-tools/bin', '/usr/local/bin', '/usr/bin'];

    /** @var array<string, string|null> */
    private array $paths = [];

    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    public function path(Tool $tool): ?string
    {
        if (!\array_key_exists($tool->value, $this->paths)) {
            $this->paths[$tool->value] = (new ExecutableFinder())->find($tool->value, null, self::EXTRA_DIRS);
        }

        return $this->paths[$tool->value];
    }

    /**
     * Interpréteur Python d'un outil installé par pip (lu sur la ligne « #! » de son script), pour utiliser sa
     * bibliothèque directement. Null pour un binaire autonome ou une ligne inattendue : on s'en tient alors à l'outil.
     */
    public function python(Tool $tool): ?string
    {
        $path = $this->path($tool);
        $handle = null === $path ? false : @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }
        $line = fgets($handle, 256);
        fclose($handle);
        if (false === $line || 1 !== preg_match('~^#!(/[\w./-]+/python3?(?:\.\d+)?)\s*$~', $line, $match)) {
            return null;
        }

        return is_file($match[1]) && is_executable($match[1]) ? $match[1] : null;
    }

    /** @return array<string, array{available: bool, version: string|null}> */
    public function status(): array
    {
        $status = [];
        foreach (Tool::cases() as $tool) {
            $path = $this->path($tool);
            $status[$tool->value] = ['available' => null !== $path, 'version' => null === $path ? null : $this->version($tool, $path)];
        }

        return $status;
    }

    private function version(Tool $tool, string $path): ?string
    {
        return $this->cache->get('imperium_downloader.version.'.str_replace('-', '_', $tool->value).'.'.hash('xxh128', $path), static function (ItemInterface $item) use ($tool, $path): ?string {
            $item->expiresAfter(600);
            $process = new Process([$path, Tool::Ffmpeg === $tool ? '-version' : '--version'], null, ToolEnvironment::variables(sys_get_temp_dir()));
            $process->setTimeout(15);
            try {
                $process->run();
            } catch (\Throwable) {
                return null;
            }
            $line = strtok(trim($process->getOutput()), "\n");

            return $process->isSuccessful() && false !== $line ? mb_substr(trim($line), 0, 80) : null;
        });
    }
}
