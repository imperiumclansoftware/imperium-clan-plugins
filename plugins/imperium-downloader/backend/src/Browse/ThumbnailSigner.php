<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Browse;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Jetons signés (HMAC-SHA256) des vignettes : le navigateur ne peut faire relayer par le serveur que les images
 * citées par un parcours de compte, jamais une URL de son choix (pas de SSRF), et seulement pendant quelques heures.
 * Format : {expiration}.{url en base64url}.{signature en base64url}.
 */
final readonly class ThumbnailSigner
{
    public const int TTL = 6 * 3600;

    /** Domaines des CDN d'images des plateformes (suffixes : sous-domaines variables). */
    private const array HOST_SUFFIXES = ['.cdninstagram.com', '.fbcdn.net', '.tiktokcdn.com', '.tiktokcdn-eu.com', '.tiktokcdn-us.com', '.ytimg.com'];

    private string $key;

    public function __construct(
        #[Autowire('%kernel.secret%')] string $secret,
    ) {
        // Clé dérivée : le secret de l'application ne sert pas tel quel à un usage de plugin.
        $this->key = hash_hmac('sha256', 'imperium.downloader.thumbnail', $secret, true);
    }

    /** https, sans port ni identifiants, sur un CDN connu. */
    public static function allowed(string $url): bool
    {
        if (\strlen($url) > 4096) {
            return false;
        }
        $parts = parse_url($url);
        if (!\is_array($parts) || 'https' !== ($parts['scheme'] ?? null) || !isset($parts['host']) || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach (self::HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix) && 1 === preg_match('/^[a-z0-9.\-]+$/', $host)) {
                return true;
            }
        }

        return false;
    }

    public function sign(string $url, ?int $now = null): string
    {
        $expires = ($now ?? time()) + self::TTL;
        $payload = $expires.'.'.self::encode($url);

        return $payload.'.'.self::encode(hash_hmac('sha256', $payload, $this->key, true));
    }

    /** URL d'origine si le jeton est intact, non expiré et vise un CDN autorisé ; null sinon. */
    public function verify(string $token, ?int $now = null): ?string
    {
        $parts = explode('.', $token);
        if (3 !== \count($parts) || 1 !== preg_match('/^\d{1,12}$/', $parts[0])) {
            return null;
        }
        [$expires, $encoded, $signature] = $parts;
        if (!hash_equals(self::encode(hash_hmac('sha256', $expires.'.'.$encoded, $this->key, true)), $signature)) {
            return null;
        }
        if ((int) $expires < ($now ?? time())) {
            return null;
        }
        $url = self::decode($encoded);

        return null !== $url && self::allowed($url) ? $url : null;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return false === $decoded ? null : $decoded;
    }
}
