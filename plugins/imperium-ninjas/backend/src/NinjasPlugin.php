<?php

declare(strict_types=1);

namespace Plugin\Imperium\Ninjas;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de service API Ninjas : client PHP (Service\ApiNinjas) et API REST /api/ext/imperium.ninjas.
 * Les quotas du compte API Ninjas (par heure, par mois) sont tenus par Service\Quota d'après les réglages ;
 * ce limiteur-ci répartit l'usage entre les membres.
 */
final class NinjasPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'imperium_ninjas_user' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '10 minutes'],
            ],
        ]);
    }
}
