<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities;

use App\Plugin\Sdk\AbstractPlugin;
use Plugin\Imperium\Celebrities\Message\CreateCelebrityMedia;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityFromImmichAlbum;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityImage;
use Plugin\Imperium\Celebrities\Message\RelocateCelebrityFiles;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de fonctionnalité « Célébrités ». Requiert imperium.tmdb (^1.2) ; fonctionne avec imperium.wikipedia,
 * imperium.ninjas, imperium.immich, imperium.downloader et imperium.media quand ils sont actifs (dépendances
 * facultatives, ADR 0012 : services injectés en nullable, jamais d'héritage de leurs classes). Les copies d'images
 * passent par la file plugin_jobs du cœur (ADR 0011).
 */
final class CelebritiesPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'messenger' => ['routing' => [ImportCelebrityImage::class => 'plugin_jobs', RelocateCelebrityFiles::class => 'plugin_jobs', CreateCelebrityMedia::class => 'plugin_jobs', SyncCelebrityImmichAlbum::class => 'plugin_jobs', ImportCelebrityFromImmichAlbum::class => 'plugin_jobs']],
            'rate_limiter' => [
                'imperium_celebrities_user' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            ],
        ]);
    }
}
