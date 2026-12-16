<?php

declare(strict_types=1);

namespace Plugin\Imperium\Openverse;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de service Openverse : client PHP (Service\Openverse), API REST /api/ext/imperium.openverse et proxy des
 * vignettes. Débit sortant sous les quotas anonymes d'Openverse (100 requêtes par minute, 1 000 par jour).
 */
final class OpenversePlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'imperium_openverse_outbound' => ['policy' => 'token_bucket', 'limit' => 30, 'rate' => ['interval' => '1 second', 'amount' => 1]],
                'imperium_openverse_user' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            ],
        ]);
    }
}
