<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Platform;

/** Outils externes (Python) cherchés dans le PATH du serveur. */
enum Tool: string
{
    case YtDlp = 'yt-dlp';
    case GalleryDl = 'gallery-dl';
    case Ffmpeg = 'ffmpeg';
}
