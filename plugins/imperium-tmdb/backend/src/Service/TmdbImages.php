<?php

declare(strict_types=1);

namespace Plugin\Imperium\Tmdb\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Proxy des images TMDB : servies depuis l'instance (CSP img-src 'self', IP des membres non transmises à TMDB),
 * gardées sur disque. Seuls des JPEG / PNG de tailles connues sont acceptés (pas de SVG : risque de script).
 */
final readonly class TmdbImages
{
    public const array SIZES = ['w45', 'w92', 'w154', 'w185', 'w300', 'w342', 'w500', 'w780', 'w1280', 'h632', 'original'];
    public const string FILE_PATTERN = '/^[A-Za-z0-9]{6,64}\.(jpg|png)$/';
    private const string HOST = 'https://image.tmdb.org/t/p/';
    private const int MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/var/imperium-tmdb/images')] private string $dir,
    ) {
    }

    /** @return array{file: string, type: string} fichier local de l'image (téléchargée au premier appel) */
    public function get(string $size, string $file): array
    {
        if (!\in_array($size, self::SIZES, true) || 1 !== preg_match(self::FILE_PATTERN, $file)) {
            throw TmdbException::of(TmdbException::NOT_FOUND);
        }
        $type = str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg';
        $local = $this->dir.'/'.$size.'/'.$file;
        if (is_file($local)) {
            return ['file' => $local, 'type' => $type];
        }

        $content = $this->download($size, $file, $type);
        if (!is_dir(\dirname($local)) && !mkdir(\dirname($local), 0o755, true) && !is_dir(\dirname($local))) {
            throw new \RuntimeException('Dossier des images TMDB inaccessible.');
        }
        $tmp = $local.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, $content);
        rename($tmp, $local); // écriture atomique : jamais de fichier partiel servi

        return ['file' => $local, 'type' => $type];
    }

    /**
     * Image téléchargée sans passer par le cache disque du proxy (1.3) : pour un plugin qui la copie dans son stockage.
     *
     * @return array{content: string, type: string}
     */
    public function content(string $size, string $file): array
    {
        if (!\in_array($size, self::SIZES, true) || 1 !== preg_match(self::FILE_PATTERN, $file)) {
            throw TmdbException::of(TmdbException::NOT_FOUND);
        }
        $type = str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg';

        return ['content' => $this->download($size, $file, $type), 'type' => $type];
    }

    private function download(string $size, string $file, string $type): string
    {
        try {
            $response = $this->client->request('GET', self::HOST.$size.'/'.$file, ['timeout' => 10, 'max_duration' => 30, 'max_redirects' => 0]);
            if (404 === $response->getStatusCode()) {
                throw TmdbException::of(TmdbException::NOT_FOUND);
            }
            if (200 !== $response->getStatusCode()) {
                throw TmdbException::of(TmdbException::UNAVAILABLE);
            }
            $content = $response->getContent();
        } catch (HttpException $e) {
            $this->logger->warning('Image TMDB injoignable.', ['file' => $file, 'error' => $e->getMessage()]);
            throw TmdbException::of(TmdbException::UNAVAILABLE, $e);
        }
        $magic = 'image/png' === $type ? "\x89PNG" : "\xFF\xD8\xFF";
        if (\strlen($content) > self::MAX_BYTES || !str_starts_with($content, $magic)) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }

        return $content;
    }
}
