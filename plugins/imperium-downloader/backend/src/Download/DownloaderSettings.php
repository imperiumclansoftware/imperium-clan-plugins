<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use App\Plugin\Settings\PluginSettingsReader;
use Plugin\Imperium\Downloader\Platform\Platform;

/** Réglages typés du plugin (plugin.json › settings), avec les défauts du manifeste. */
final readonly class DownloaderSettings
{
    public const string PLUGIN = 'imperium.downloader';

    public function __construct(
        private PluginSettingsReader $settings,
    ) {
    }

    public function isEnabled(Platform $platform): bool
    {
        return false !== $this->settings->get(self::PLUGIN, $platform->enableSetting());
    }

    /** @return list<Platform> */
    public function enabledPlatforms(): array
    {
        return array_values(array_filter(Platform::cases(), $this->isEnabled(...)));
    }

    /** En-tête Cookie saisi par l'administrateur (secret) ; ne jamais le journaliser. */
    public function cookies(Platform $platform): ?string
    {
        $value = $this->settings->get(self::PLUGIN, $platform->cookieSetting());

        return \is_string($value) && '' !== trim($value) ? $value : null;
    }

    public function maxHeight(): int
    {
        return $this->int('maxHeight', 1080, 144, 4320);
    }

    /** H.264 de préférence (lisible par tous les navigateurs), quitte à prendre une définition plus basse. */
    public function preferCompatible(): bool
    {
        return false !== $this->settings->get(self::PLUGIN, 'preferCompatible');
    }

    public function maxFileSizeBytes(): int
    {
        return $this->int('maxFileSizeMb', 1024, 10, 20480) * 1024 * 1024;
    }

    public function maxDurationSeconds(): int
    {
        return $this->int('maxDurationMinutes', 180, 1, 1440) * 60;
    }

    public function jobTimeoutSeconds(): int
    {
        return $this->int('jobTimeoutMinutes', 30, 1, 240) * 60;
    }

    public function retentionDays(): int
    {
        return $this->int('retentionDays', 30, 1, 365);
    }

    public function userQuotaBytes(): int
    {
        return $this->int('userQuotaMb', 5120, 10, 1048576) * 1024 * 1024;
    }

    public function dailyLimit(): int
    {
        return $this->int('dailyLimit', 50, 1, 1000);
    }

    public function maxActive(): int
    {
        return $this->int('maxActive', 3, 1, 20);
    }

    private function int(string $code, int $default, int $min, int $max): int
    {
        $value = $this->settings->get(self::PLUGIN, $code);
        $value = \is_int($value) || (\is_string($value) && ctype_digit($value)) ? (int) $value : $default;

        return max($min, min($max, $value));
    }
}
