<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Platform;

/** Ce que l'on garde d'une publication. */
enum Mode: string
{
    /** Vidéo (son compris) ou photos, selon la publication. */
    case Media = 'media';
    /** Piste audio seule, convertie en MP3. */
    case Audio = 'audio';
}
