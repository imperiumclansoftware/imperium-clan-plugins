<?php

declare(strict_types=1);

namespace Plugin\Imperium\Wikipedia;

use App\Plugin\Sdk\AbstractPlugin;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Plugin de service Wikipedia / Wikidata / Wikimedia Commons : client PHP (Service\Wikipedia), API REST
 * /api/ext/imperium.wikipedia et proxy des vignettes de Commons. Débit sortant modéré (règles de Wikimedia).
 */
final class WikipediaPlugin extends AbstractPlugin
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'imperium_wikipedia_outbound' => ['policy' => 'token_bucket', 'limit' => 20, 'rate' => ['interval' => '1 second', 'amount' => 10]],
                'imperium_wikipedia_user' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            ],
        ]);
    }
}
