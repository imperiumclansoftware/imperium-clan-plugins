<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use Plugin\Imperium\Downloader\Platform\Platform;

/**
 * Convertit l'en-tête Cookie saisi par l'administrateur (« sessionid=…; csrftoken=… ») en fichier Netscape
 * lu par yt-dlp et gallery-dl. Le fichier est écrit en 0600 dans le dossier de travail, effacé avec lui.
 */
final class CookieJar
{
    private const int MAX_COOKIES = 40;

    /** @return array<string, string> nom → valeur ; paires invalides ignorées */
    public static function parse(string $header): array
    {
        $header = trim(preg_replace('/^cookie:\s*/i', '', trim($header)) ?? '');
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);
            $position = strpos($pair, '=');
            if (false === $position) {
                continue;
            }
            $name = trim(substr($pair, 0, $position));
            $value = trim(substr($pair, $position + 1));
            if (1 === preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $name) && 1 === preg_match('/^[\x21-\x7E]{1,4096}$/', $value) && !str_contains($value, ';')) {
                $cookies[$name] = $value;
            }
            if (\count($cookies) >= self::MAX_COOKIES) {
                break;
            }
        }

        return $cookies;
    }

    public static function netscape(Platform $platform, string $header, ?int $expires = null): ?string
    {
        $header = trim($header);
        // Valeur seule (ex. le contenu du cookie « sessionid » copié depuis le navigateur).
        $session = $platform->sessionCookie();
        if (null !== $session && '' !== $header && !str_contains($header, '=') && 1 === preg_match('/^[\x21-\x7E]{1,4096}$/', $header)) {
            $header = $session.'='.$header;
        }
        $cookies = self::parse($header);
        if ([] === $cookies) {
            return null;
        }
        $expires ??= time() + 365 * 86400;
        $lines = ['# Netscape HTTP Cookie File'];
        foreach ($cookies as $name => $value) {
            $lines[] = implode("\t", [$platform->cookieDomain(), 'TRUE', '/', 'TRUE', (string) $expires, $name, $value]);
        }

        return implode("\n", $lines)."\n";
    }

    /** Écrit le fichier dans $dir ; null si aucun cookie valide. */
    public static function write(Platform $platform, string $header, string $dir): ?string
    {
        $content = self::netscape($platform, $header);
        if (null === $content) {
            return null;
        }
        $file = $dir.'/cookies.txt';
        $previous = umask(0o077);
        try {
            if (false === file_put_contents($file, $content, \LOCK_EX)) {
                return null;
            }
        } finally {
            umask($previous);
        }
        chmod($file, 0o600);

        return $file;
    }
}
