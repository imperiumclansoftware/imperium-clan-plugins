<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Platform;

/** Plateformes prises en charge : hôtes acceptés, domaine des cookies, outils dans l'ordre d'essai. */
enum Platform: string
{
    case Instagram = 'instagram';
    case Facebook = 'facebook';
    case TikTok = 'tiktok';
    case YouTube = 'youtube';

    /** @return list<string> hôtes exacts acceptés (jamais de sous-domaine arbitraire) */
    public function hosts(): array
    {
        return match ($this) {
            self::Instagram => ['instagram.com', 'www.instagram.com', 'm.instagram.com'],
            self::Facebook => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'web.facebook.com', 'fb.watch'],
            self::TikTok => ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com', 'vm.tiktok.com', 'vt.tiktok.com'],
            self::YouTube => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'],
        };
    }

    public static function fromHost(string $host): ?self
    {
        foreach (self::cases() as $platform) {
            if (\in_array($host, $platform->hosts(), true)) {
                return $platform;
            }
        }

        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::Facebook => 'Facebook',
            self::TikTok => 'TikTok',
            self::YouTube => 'YouTube',
        };
    }

    /** Domaine des cookies de session (fichier Netscape). */
    public function cookieDomain(): string
    {
        return match ($this) {
            self::Instagram => '.instagram.com',
            self::Facebook => '.facebook.com',
            self::TikTok => '.tiktok.com',
            self::YouTube => '.youtube.com',
        };
    }

    /** Cookie de session déduit quand l'administrateur colle une valeur seule (sans « nom= »). */
    public function sessionCookie(): ?string
    {
        return match ($this) {
            self::Instagram, self::TikTok => 'sessionid',
            self::Facebook, self::YouTube => null,
        };
    }

    /** Code du réglage « autoriser » et du réglage des cookies dans plugin.json. */
    public function enableSetting(): string
    {
        return 'enable'.$this->label();
    }

    public function cookieSetting(): string
    {
        return $this->value.'Cookies';
    }

    /**
     * Outils à essayer, dans l'ordre : gallery-dl gère mieux les photos et carrousels, yt-dlp les vidéos.
     * L'audio seul passe toujours par yt-dlp (extraction ffmpeg).
     *
     * @return list<Tool>
     */
    public function tools(Mode $mode): array
    {
        if (Mode::Audio === $mode) {
            return [Tool::YtDlp];
        }

        return match ($this) {
            self::Instagram => [Tool::GalleryDl, Tool::YtDlp],
            self::Facebook, self::TikTok => [Tool::YtDlp, Tool::GalleryDl],
            self::YouTube => [Tool::YtDlp],
        };
    }
}
