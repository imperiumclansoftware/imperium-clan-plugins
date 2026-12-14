<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Message;

/** Téléchargement à exécuter, routé vers la file plugin_jobs du cœur (voir DownloaderPlugin). */
final readonly class DownloadMediaMessage
{
    public function __construct(
        public string $downloadId,
    ) {
    }
}
