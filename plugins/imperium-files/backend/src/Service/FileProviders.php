<?php

declare(strict_types=1);

namespace Plugin\Imperium\Files\Service;

use App\Plugin\Sdk\Files\FileProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Fournisseurs de fichiers des plugins actifs (étiquette `icc.file_provider`), l'espace partagé en premier. */
final readonly class FileProviders
{
    public const string KEY_PATTERN = '/^[a-z][a-z0-9-]{1,30}$/';

    /** @var array<string, FileProvider> */
    private array $providers;

    /** @param iterable<FileProvider> $providers */
    public function __construct(
        SharedSpace $shared,
        #[AutowireIterator(FileProvider::TAG)] iterable $providers,
        LoggerInterface $logger,
    ) {
        $all = [$shared->key() => $shared];
        foreach ($providers as $provider) {
            $key = $provider->key();
            if (isset($all[$key]) || 1 !== preg_match(self::KEY_PATTERN, $key)) {
                if ($provider !== $shared) {
                    $logger->warning('Fournisseur de fichiers ignoré : clé invalide ou déjà prise.', ['key' => $key, 'class' => $provider::class]);
                }
                continue;
            }
            $all[$key] = $provider;
        }
        $this->providers = $all;
    }

    public function get(string $key): ?FileProvider
    {
        return $this->providers[$key] ?? null;
    }

    /** @return list<FileProvider> fournisseurs que le membre connecté peut parcourir */
    public function visible(): array
    {
        return array_values(array_filter($this->providers, static fn (FileProvider $p): bool => $p->canView()));
    }
}
