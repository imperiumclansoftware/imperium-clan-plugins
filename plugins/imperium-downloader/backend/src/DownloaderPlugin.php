<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader;

use App\Plugin\Sdk\AbstractPlugin;
use Plugin\Imperium\Downloader\Message\DownloadMediaMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Téléchargeur de médias (Instagram, Facebook, TikTok, YouTube) : les téléchargements passent par la file
 * plugin_jobs du cœur (worker des tâches de fond, ADR 0011) ; un limiteur freine les ajouts de liens par membre.
 */
final class DownloaderPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'messenger' => ['routing' => [DownloadMediaMessage::class => 'plugin_jobs']],
            'rate_limiter' => [
                'imperium_downloader_submit' => ['policy' => 'sliding_window', 'limit' => 20, 'interval' => '10 minutes'],
                // Parcours de comptes : chaque page lance yt-dlp ou gallery-dl (les pages déjà vues viennent du cache).
                'imperium_downloader_browse' => ['policy' => 'sliding_window', 'limit' => 40, 'interval' => '10 minutes'],
            ],
        ]);
    }
}
