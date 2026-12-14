<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Platform;

use App\I18n\Translator;

/**
 * Lien de publication validé puis reconstruit (https, hôte de la liste blanche, chemin et paramètres connus) :
 * jamais d'URL arbitraire transmise aux outils (pas de SSRF, pas d'injection d'option), jamais de playlist entière.
 */
final readonly class MediaUrl
{
    private const int MAX_LENGTH = 2048;

    private function __construct(
        public Platform $platform,
        public string $url,
    ) {
    }

    /** @throws \InvalidArgumentException message source (français) destiné à l'utilisateur */
    public static function parse(string $input): self
    {
        $input = trim($input);
        if ('' === $input || \strlen($input) > self::MAX_LENGTH || 1 === preg_match('/[\s\x00-\x1F\x7F]/', $input)) {
            throw new \InvalidArgumentException(Translator::mark('Lien invalide.'));
        }
        if (!str_contains($input, '://')) {
            $input = 'https://'.$input;
        }
        $parts = parse_url($input);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new \InvalidArgumentException(Translator::mark('Lien invalide.'));
        }
        $host = strtolower($parts['host']);
        $platform = Platform::fromHost($host) ?? throw new \InvalidArgumentException(Translator::mark('Seuls les liens Instagram, Facebook, TikTok et YouTube sont acceptés.'));
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);

        $url = match ($platform) {
            Platform::Instagram => self::instagram($host, $path),
            Platform::Facebook => self::facebook($host, $path, $query),
            Platform::TikTok => self::tiktok($host, $path),
            Platform::YouTube => self::youtube($host, $path, $query),
        };

        return new self($platform, $url ?? throw new \InvalidArgumentException(Translator::mark('Ce lien ne désigne pas une publication.')));
    }

    private static function instagram(string $host, string $path): ?string
    {
        if (1 === preg_match('#^/(?:[A-Za-z0-9_.]{1,30}/)?(p|reels?|tv)/([A-Za-z0-9_-]{5,64})/?$#', $path, $m)) {
            return 'https://www.instagram.com/'.('reels' === $m[1] ? 'reel' : $m[1]).'/'.$m[2].'/';
        }
        if (1 === preg_match('#^/stories/([A-Za-z0-9_.]{1,30})/(\d{1,25})/?$#', $path, $m)) {
            return 'https://www.instagram.com/stories/'.$m[1].'/'.$m[2].'/';
        }

        return null;
    }

    /** @param array<mixed> $query */
    private static function facebook(string $host, string $path, array $query): ?string
    {
        if ('fb.watch' === $host) {
            return 1 === preg_match('#^/([A-Za-z0-9_-]{4,32})/?$#', $path, $m) ? 'https://fb.watch/'.$m[1].'/' : null;
        }
        $base = 'https://www.facebook.com';
        if ('/watch' === rtrim($path, '/') || '/watch/live' === rtrim($path, '/')) {
            $v = self::digits($query['v'] ?? null);

            return null === $v ? null : $base.'/watch/?v='.$v;
        }
        if (\in_array(rtrim($path, '/'), ['/photo', '/photo.php'], true)) {
            $fbid = self::digits($query['fbid'] ?? null);

            return null === $fbid ? null : $base.'/photo/?fbid='.$fbid;
        }
        if ('/story.php' === $path) {
            $story = self::digits($query['story_fbid'] ?? null);
            $owner = self::digits($query['id'] ?? null);

            return null === $story || null === $owner ? null : $base.'/story.php?story_fbid='.$story.'&id='.$owner;
        }
        $patterns = [
            '#^/reel/\d{1,25}/?$#',
            '#^/share/(?:v|r|p)/[A-Za-z0-9_-]{4,32}/?$#',
            '#^/[A-Za-z0-9.\-]{1,80}/(?:videos|posts)/(?:[A-Za-z0-9_.\-]{1,120}/)?[A-Za-z0-9]{1,64}/?$#',
            '#^/groups/[A-Za-z0-9.\-]{1,80}/(?:posts|permalink)/\d{1,25}/?$#',
        ];
        foreach ($patterns as $pattern) {
            if (1 === preg_match($pattern, $path)) {
                return $base.$path;
            }
        }

        return null;
    }

    private static function tiktok(string $host, string $path): ?string
    {
        if (\in_array($host, ['vm.tiktok.com', 'vt.tiktok.com'], true)) {
            return 1 === preg_match('#^/([A-Za-z0-9]{5,16})/?$#', $path, $m) ? 'https://'.$host.'/'.$m[1].'/' : null;
        }
        if (1 === preg_match('#^/@([A-Za-z0-9_.]{1,30})/(video|photo)/(\d{1,25})/?$#', $path, $m)) {
            return 'https://www.tiktok.com/@'.$m[1].'/'.$m[2].'/'.$m[3];
        }
        if (1 === preg_match('#^/t/([A-Za-z0-9]{5,16})/?$#', $path, $m)) {
            return 'https://www.tiktok.com/t/'.$m[1].'/';
        }

        return null;
    }

    /** @param array<mixed> $query */
    private static function youtube(string $host, string $path, array $query): ?string
    {
        $id = null;
        if ('youtu.be' === $host) {
            $id = 1 === preg_match('#^/([A-Za-z0-9_-]{11})/?$#', $path, $m) ? $m[1] : null;
        } elseif ('/watch' === $path) {
            $v = $query['v'] ?? null;
            $id = \is_string($v) && 1 === preg_match('/^[A-Za-z0-9_-]{11}$/', $v) ? $v : null;
        } elseif (1 === preg_match('#^/(shorts|live|embed)/([A-Za-z0-9_-]{11})/?$#', $path, $m)) {
            $id = $m[2];
        }

        // Toujours une seule vidéo : le paramètre « list » (playlist) est abandonné.
        return null === $id ? null : 'https://www.youtube.com/watch?v='.$id;
    }

    private static function digits(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\d{1,25}$/', $value) ? $value : null;
    }
}
