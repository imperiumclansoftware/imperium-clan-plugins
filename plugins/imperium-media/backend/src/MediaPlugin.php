<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media;

use App\Plugin\Sdk\AbstractPlugin;
use Plugin\Imperium\Media\Message\CopyMediaImages;
use Plugin\Imperium\Media\Message\RelocateMediaFiles;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin « Médias » : fiches locales de films et de séries (entité MediaItem), importées depuis le plugin requis
 * imperium.tmdb. Les autres plugins s'y rattachent par Api\MediaCatalog (dépendance facultative).
 */
final class MediaPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            // Copie des images TMDB : file des tâches de fond des plugins (cœur ≥ 0.1.4).
            'messenger' => ['routing' => [CopyMediaImages::class => 'plugin_jobs', RelocateMediaFiles::class => 'plugin_jobs']],
            'rate_limiter' => [
                'imperium_media_user' => ['policy' => 'sliding_window', 'limit' => 240, 'interval' => '1 minute'],
            ],
        ]);
    }
}
