<?php

declare(strict_types=1);

namespace Plugin\Imperium\Ninjas\Service;

use App\Plugin\Settings\PluginSettingsReader;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * Quotas du compte API Ninjas, réglables (offre gratuite : 100 appels par heure, 3 000 par mois) : chaque appel
 * sortant en consomme un. Le compteur mensuel suit le mois civil (UTC). Ces compteurs évitent de dépasser le quota
 * sans le savoir ; API Ninjas reste juge (réponse 429 au-delà).
 */
final readonly class Quota
{
    public const int DEFAULT_HOURLY = 100;
    public const int DEFAULT_MONTHLY = 3000;

    private CacheStorage $storage;

    public function __construct(
        private PluginSettingsReader $settings,
        #[Autowire(service: 'cache.rate_limiter')] CacheItemPoolInterface $pool,
        #[Autowire(service: 'lock.factory')] private LockFactory $locks,
    ) {
        $this->storage = new CacheStorage($pool);
    }

    /** Réserve un appel ; false si l'un des quotas est atteint. */
    public function consume(): bool
    {
        $hour = $this->hourly()->consume();
        if (!$hour->isAccepted()) {
            return false;
        }

        return $this->monthly()->consume()->isAccepted();
    }

    /** @return array{month: string, used: int, limit: int, hourLimit: int} */
    public function usage(): array
    {
        $limit = $this->limit('monthlyLimit', self::DEFAULT_MONTHLY, 1_000_000_000);

        return [
            'month' => gmdate('Y-m'),
            'used' => max(0, $limit - $this->monthly()->consume(0)->getRemainingTokens()),
            'limit' => $limit,
            'hourLimit' => $this->limit('hourlyLimit', self::DEFAULT_HOURLY, 1_000_000),
        ];
    }

    private function hourly(): LimiterInterface
    {
        return $this->factory('imperium_ninjas_hour', $this->limit('hourlyLimit', self::DEFAULT_HOURLY, 1_000_000), '1 hour')->create('account');
    }

    /** Une fenêtre par mois civil : la clé change le 1er du mois, la fenêtre (32 jours) couvre le mois entier. */
    private function monthly(): LimiterInterface
    {
        return $this->factory('imperium_ninjas_month', $this->limit('monthlyLimit', self::DEFAULT_MONTHLY, 1_000_000_000), '32 days')->create(gmdate('Y-m'));
    }

    private function factory(string $id, int $limit, string $interval): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => $id, 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => $interval], $this->storage, $this->locks);
    }

    private function limit(string $code, int $default, int $max): int
    {
        $value = $this->settings->get(ApiNinjas::PLUGIN, $code);

        return \is_int($value) ? max(1, min($value, $max)) : $default;
    }
}
