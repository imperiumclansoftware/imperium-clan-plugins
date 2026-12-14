<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

/**
 * Environnement des outils externes : aucune variable de l'application (APP_SECRET, DATABASE_URL, ICC_DATA_KEY…)
 * n'est transmise à du code tiers ; HOME et les répertoires XDG pointent sur le dossier de travail du téléchargement,
 * si bien qu'aucune configuration ni extension utilisateur n'est chargée.
 */
final class ToolEnvironment
{
    private const array KEPT = ['PATH', 'LANG', 'LC_ALL', 'TZ', 'SSL_CERT_FILE', 'SSL_CERT_DIR', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy'];

    /** @return array<string, string|false> false = variable retirée (Symfony Process) */
    public static function variables(string $home): array
    {
        $env = [];
        foreach (array_keys(getenv()) as $name) {
            $env[$name] = false;
        }
        foreach (array_keys($_SERVER) as $name) {
            if (\is_string($name) && 1 === preg_match('/^[A-Z_][A-Z0-9_]*$/', $name)) {
                $env[$name] = false;
            }
        }
        foreach (self::KEPT as $name) {
            $value = getenv($name);
            if (\is_string($value) && '' !== $value) {
                $env[$name] = $value;
            }
        }
        $env['PATH'] = ($env['PATH'] ?? false) ?: '/usr/local/bin:/usr/bin:/bin';
        $env['PATH'] = '/opt/media-tools/bin:'.$env['PATH'];
        $env['HOME'] = $home;
        $env['XDG_CONFIG_HOME'] = $home.'/.config';
        $env['XDG_CACHE_HOME'] = $home.'/.cache';
        $env['PYTHONDONTWRITEBYTECODE'] = '1';
        $env['PYTHONNOUSERSITE'] = '1';
        $env['LANG'] = 'C.UTF-8';

        return $env;
    }
}
