<?php

declare(strict_types=1);

namespace Plugin\Imperium\Files;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de fonctionnalité « Fichiers » (cœur ≥ 0.1.9, ADR 0013) : gestionnaire de fichiers (ui-file-manager) sur
 * l'espace partagé du plugin et sur les fichiers publiés par les autres plugins (`App\Plugin\Sdk\Files\FileProvider`).
 */
final class FilesPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'imperium_files_user' => ['policy' => 'sliding_window', 'limit' => 300, 'interval' => '1 minute'],
            ],
        ]);
    }
}
