<?php

declare(strict_types=1);

namespace Plugin\Imperium\Tmdb;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de service TMDB : client PHP (Service\Tmdb), API REST /api/ext/imperium.tmdb et proxy d'images.
 * Limiteurs de débit : appels sortants vers TMDB (sous son quota) et appels par utilisateur.
 */
final class TmdbPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'imperium_tmdb_outbound' => ['policy' => 'token_bucket', 'limit' => 40, 'rate' => ['interval' => '1 second', 'amount' => 40]],
                'imperium_tmdb_user' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            ],
        ]);
    }
}
