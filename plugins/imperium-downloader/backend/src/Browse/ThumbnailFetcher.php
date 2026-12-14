<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Browse;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Relaie une vignette depuis le CDN d'une plateforme (la CSP du site n'autorise que ses propres images) :
 * URL déjà vérifiée par ThumbnailSigner, aucune redirection suivie, taille plafonnée, type réel contrôlé.
 */
final readonly class ThumbnailFetcher
{
    public const int MAX_BYTES = 8 * 1024 * 1024;
    private const array TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    /** @return array{body: string, type: string}|null */
    public function fetch(string $url): ?array
    {
        if (!ThumbnailSigner::allowed($url)) {
            return null;
        }
        try {
            $response = $this->httpClient->request('GET', $url, [
                'max_redirects' => 0,
                'timeout' => 10,
                'max_duration' => 20,
                // Aucun cookie ni en-tête d'identification : les liens des CDN sont déjà signés par la plateforme.
                'headers' => ['Accept' => 'image/avif,image/webp,image/*;q=0.8', 'User-Agent' => 'Mozilla/5.0 (compatible; ImperiumClanCentral)'],
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $body = '';
            foreach ($this->httpClient->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $response->cancel();

                    return null;
                }
            }
        } catch (ExceptionInterface) {
            return null;
        }
        $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($body);

        return \is_string($type) && \in_array($type, self::TYPES, true) ? ['body' => $body, 'type' => $type] : null;
    }
}
