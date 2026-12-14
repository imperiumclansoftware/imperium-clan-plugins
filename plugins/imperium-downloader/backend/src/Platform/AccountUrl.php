<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Platform;

use App\I18n\Translator;

/**
 * Compte public (profil Instagram / TikTok, chaîne YouTube, page Facebook) validé puis reconstruit, comme MediaUrl :
 * https, hôte de la liste blanche, nom de compte au format de la plateforme. Accepte un lien ou « @nom » + plateforme.
 */
final readonly class AccountUrl
{
    private const int MAX_LENGTH = 512;

    /** Premiers segments de chemin qui ne sont pas des comptes. */
    private const array INSTAGRAM_RESERVED = ['p', 'reel', 'reels', 'tv', 'stories', 'explore', 'accounts', 'direct', 'about', 'legal', 'developer', 'web', 'api', 'challenge'];
    private const array FACEBOOK_RESERVED = ['watch', 'reel', 'reels', 'share', 'groups', 'photo', 'photo.php', 'story.php', 'profile.php', 'pages', 'events', 'marketplace', 'gaming', 'login', 'login.php', 'help', 'privacy', 'policies', 'settings', 'friends', 'notifications', 'messages', 'search', 'hashtag', 'stories', 'permalink.php', 'video.php', 'plugins', 'dialog', 'sharer', 'sharer.php', 'home.php', 'bookmarks', 'saved', 'memories', 'fundraisers', 'business', 'ads'];

    private function __construct(
        public Platform $platform,
        /** Nom affiché (« @nom » ou identifiant). */
        public string $name,
        /** Lien transmis à l'outil (onglet des publications). */
        public string $url,
        /** Lien public du compte, pour l'interface. */
        public string $profileUrl,
    ) {
    }

    /** @throws \InvalidArgumentException message source (français) destiné à l'utilisateur */
    public static function parse(string $input, ?Platform $platform = null): self
    {
        $input = trim($input);
        if ('' === $input || \strlen($input) > self::MAX_LENGTH || 1 === preg_match('/[\s\x00-\x1F\x7F]/', $input)) {
            throw new \InvalidArgumentException(Translator::mark('Compte invalide.'));
        }

        // « @nom » ou « nom » : la plateforme choisie dans l'interface décide du lien.
        if (1 === preg_match('/^@?[A-Za-z0-9_.\-]{1,100}$/', $input) && !str_contains($input, '.com')) {
            if (null === $platform) {
                throw new \InvalidArgumentException(Translator::mark('Choisissez la plateforme du compte, ou collez le lien de son profil.'));
            }
            $name = ltrim($input, '@');
            $input = match ($platform) {
                Platform::Instagram => 'https://www.instagram.com/'.$name.'/',
                Platform::TikTok => 'https://www.tiktok.com/@'.$name,
                Platform::YouTube => 'https://www.youtube.com/@'.$name,
                Platform::Facebook => 'https://www.facebook.com/'.$name,
            };
        }

        if (!str_contains($input, '://')) {
            $input = 'https://'.$input;
        }
        $parts = parse_url($input);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new \InvalidArgumentException(Translator::mark('Compte invalide.'));
        }
        $detected = Platform::fromHost(strtolower($parts['host'])) ?? throw new \InvalidArgumentException(Translator::mark('Seuls les comptes Instagram, Facebook, TikTok et YouTube sont acceptés.'));
        $path = $parts['path'] ?? '/';

        $account = match ($detected) {
            Platform::Instagram => self::instagram($path),
            Platform::TikTok => self::tiktok($path),
            Platform::YouTube => self::youtube($path),
            Platform::Facebook => self::facebook($path),
        };

        return $account ?? throw new \InvalidArgumentException(Translator::mark('Ce lien ne désigne pas un compte : collez le lien du profil ou de la chaîne.'));
    }

    private static function instagram(string $path): ?self
    {
        if (1 !== preg_match('#^/([A-Za-z0-9_.]{1,30})(?:/(?:posts|reels|tagged))?/?$#', $path, $m) || \in_array(strtolower($m[1]), self::INSTAGRAM_RESERVED, true)) {
            return null;
        }
        $profile = 'https://www.instagram.com/'.$m[1].'/';

        return new self(Platform::Instagram, '@'.$m[1], $profile.'posts/', $profile);
    }

    private static function tiktok(string $path): ?self
    {
        if (1 !== preg_match('#^/@([A-Za-z0-9_.]{1,30})/?$#', $path, $m)) {
            return null;
        }
        $profile = 'https://www.tiktok.com/@'.$m[1];

        return new self(Platform::TikTok, '@'.$m[1], $profile, $profile);
    }

    private static function youtube(string $path): ?self
    {
        if (1 === preg_match('#^/@([A-Za-z0-9_.\-]{3,100})(?:/(videos|shorts|streams|featured))?/?$#', $path, $m)) {
            $profile = 'https://www.youtube.com/@'.$m[1];
            $name = '@'.$m[1];
        } elseif (1 === preg_match('#^/channel/(UC[A-Za-z0-9_-]{22})(?:/(videos|shorts|streams|featured))?/?$#', $path, $m)) {
            $profile = 'https://www.youtube.com/channel/'.$m[1];
            $name = $m[1];
        } else {
            return null;
        }
        $tab = \in_array($m[2] ?? '', ['shorts', 'streams'], true) ? $m[2] : 'videos';

        return new self(Platform::YouTube, $name, $profile.'/'.$tab, $profile);
    }

    private static function facebook(string $path): ?self
    {
        if (1 !== preg_match('#^/([A-Za-z0-9.\-]{2,80})(?:/(?:photos|photos_by|posts|videos))?/?$#', $path, $m) || \in_array(strtolower($m[1]), self::FACEBOOK_RESERVED, true)) {
            return null;
        }
        $profile = 'https://www.facebook.com/'.$m[1];

        // gallery-dl parcourt les photos d'une page ou d'un profil public.
        return new self(Platform::Facebook, $m[1], $profile.'/photos', $profile);
    }
}
