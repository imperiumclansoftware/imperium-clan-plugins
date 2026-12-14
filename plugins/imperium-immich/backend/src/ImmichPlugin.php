<?php

declare(strict_types=1);

namespace Plugin\Imperium\Immich;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Plugin de service Immich : client PHP (Service\Immich), API REST /api/ext/imperium.immich et vignettes. */
final class ImmichPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                // Les vignettes d'une grille partent par dizaines : limite large, mais bornée.
                'imperium_immich_user' => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute'],
            ],
        ]);
    }
}
