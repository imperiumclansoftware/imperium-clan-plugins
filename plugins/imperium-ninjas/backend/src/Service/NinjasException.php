<?php

declare(strict_types=1);

namespace Plugin\Imperium\Ninjas\Service;

use App\I18n\TranslatableException;
use App\I18n\TranslatableExceptionTrait;

/**
 * Erreur du service API Ninjas (message source français, domaine « imperium.ninjas »).
 * Depuis un autre plugin : $translator->exception($e, 'imperium.ninjas') pour l'afficher traduit.
 */
final class NinjasException extends \RuntimeException implements TranslatableException
{
    use TranslatableExceptionTrait;

    public const int NOT_CONFIGURED = 1;
    public const int UNAUTHORIZED = 2;
    public const int INVALID = 3;
    public const int QUOTA = 4;
    public const int UNAVAILABLE = 5;
    public const int NOT_FOUND = 6;

    public int $kind = self::UNAVAILABLE;

    public static function of(int $kind, ?\Throwable $previous = null): self
    {
        $exception = match ($kind) {
            self::NOT_CONFIGURED => new NinjasException('Le service API Ninjas n’est pas configuré : renseignez la clé d’API dans Administration › Plugins › API Ninjas › Réglages.'),
            self::UNAUTHORIZED => new NinjasException('Clé API Ninjas refusée : vérifiez-la dans les réglages du plugin API Ninjas.'),
            self::INVALID => new NinjasException('Paramètres invalides.'),
            self::QUOTA => new NinjasException('Quota d’appels à API Ninjas atteint : réessayez plus tard.'),
            self::NOT_FOUND => new NinjasException('Aucun résultat.'),
            default => new NinjasException('API Ninjas est injoignable pour le moment.', [], $previous),
        };
        $exception->kind = $kind;

        return $exception;
    }
}
