<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use Plugin\Imperium\Downloader\Platform\MediaUrl;
use Plugin\Imperium\Downloader\Platform\Mode;
use Plugin\Imperium\Downloader\Platform\Tool;

/**
 * Lignes de commande (tableaux d'arguments, jamais de shell) des outils externes.
 * Le lien vient toujours de MediaUrl (reconstruit) et suit « -- » : il ne peut pas être lu comme une option.
 */
final class CommandBuilder
{
    public const string PROGRESS_PREFIX = 'ICCPROGRESS ';
    public const string INFO_PREFIX = 'ICCINFO ';
    /** Nombre maximal de fichiers d'une publication (carrousel, diaporama). */
    public const int MAX_FILES = 60;

    /**
     * @param array{maxHeight: int, maxFileSize: int, maxDuration: int, compatible: bool} $limits
     *
     * @return list<string>
     */
    public static function build(Tool $tool, string $executable, MediaUrl $url, Mode $mode, string $outputDir, ?string $cookieFile, array $limits): array
    {
        return match ($tool) {
            Tool::YtDlp => self::ytDlp($executable, $url, $mode, $outputDir, $cookieFile, $limits),
            Tool::GalleryDl => self::galleryDl($executable, $url, $outputDir, $cookieFile, $limits),
            Tool::Ffmpeg => throw new \LogicException('ffmpeg n’est pas un outil de téléchargement.'),
        };
    }

    /**
     * @param array{maxHeight: int, maxFileSize: int, maxDuration: int, compatible: bool} $limits
     *
     * @return list<string>
     */
    private static function ytDlp(string $executable, MediaUrl $url, Mode $mode, string $outputDir, ?string $cookieFile, array $limits): array
    {
        $height = $limits['maxHeight'];
        $args = [
            $executable,
            '--ignore-config',
            '--no-playlist',
            // Jamais l'extracteur générique : seules les plateformes connues sont interrogées (pas de SSRF).
            '--use-extractors', 'all,-generic',
            '--no-cache-dir',
            '--no-mtime',
            '--restrict-filenames',
            '--color', 'never',
            '--newline',
            '--progress',
            '--progress-template', 'download:'.self::PROGRESS_PREFIX.'%(progress.downloaded_bytes)s/%(progress.total_bytes,progress.total_bytes_estimate)s',
            '--no-simulate',
            '--print', 'after_move:'.self::INFO_PREFIX.'%(.{title,uploader,channel,id})j',
            '--socket-timeout', '30',
            '--retries', '3',
            '--max-filesize', self::size($limits['maxFileSize']),
            '--match-filters', 'duration<=?'.$limits['maxDuration'],
            '--max-downloads', (string) self::MAX_FILES,
            '--paths', $outputDir,
            '--paths', 'temp:'.$outputDir.'/.tmp',
            '--output', '%(title).80B [%(id)s].%(ext)s',
        ];
        if (Mode::Audio === $mode) {
            array_push($args, '--format', 'ba/b', '--extract-audio', '--audio-format', 'mp3', '--audio-quality', '0');
        } else {
            // Lisible par les navigateurs : MP4 H.264/AAC de préférence, définition plafonnée.
            // Compatibilité : H.264 avant la définition (TikTok propose sinon du H.265, que Chrome et Firefox ne lisent
            // pas : le membre n'entendrait que le son). Sinon : meilleure définition, H.264 seulement à égalité.
            $sort = $limits['compatible'] ? 'vcodec:h264,res:'.$height.',acodec:m4a' : 'res:'.$height.',vcodec:h264,acodec:m4a';
            array_push($args, '--format', 'bv*+ba/b', '--format-sort', $sort, '--merge-output-format', 'mp4');
        }
        if (null !== $cookieFile) {
            array_push($args, '--cookies', $cookieFile);
        }
        array_push($args, '--', $url->url);

        return $args;
    }

    /**
     * @param array{maxHeight: int, maxFileSize: int, maxDuration: int, compatible: bool} $limits
     *
     * @return list<string>
     */
    private static function galleryDl(string $executable, MediaUrl $url, string $outputDir, ?string $cookieFile, array $limits): array
    {
        $args = [
            $executable,
            '--config-ignore',
            '--no-mtime',
            '--write-info-json',
            '--directory', $outputDir,
            '--filesize-max', self::size($limits['maxFileSize']),
            '--range', '1-'.self::MAX_FILES,
            '--option', 'extractor.instagram.videos=true',
            '--option', 'extractor.tiktok.videos=true',
            '--option', 'output.progress=false',
        ];
        if (null !== $cookieFile) {
            array_push($args, '--cookies', $cookieFile);
        }
        array_push($args, '--', $url->url);

        return $args;
    }

    /** Taille avec suffixe explicite (les deux outils documentent « 500k », « 2.5M »). */
    private static function size(int $bytes): string
    {
        return max(1, intdiv($bytes, 1024)).'K';
    }
}
