<?php

declare(strict_types=1);

namespace Plugin\Imperium\Immich\Service;

use App\I18n\TranslatableException;
use App\I18n\TranslatableExceptionTrait;

/**
 * Erreur du service Immich (message source français, domaine « imperium.immich »).
 * Depuis un autre plugin : $translator->exception($e, 'imperium.immich') pour l'afficher traduit.
 */
final class ImmichException extends \RuntimeException implements TranslatableException
{
    use TranslatableExceptionTrait;

    public const int NOT_CONFIGURED = 1;
    public const int UNAUTHORIZED = 2;
    public const int NOT_FOUND = 3;
    public const int UNAVAILABLE = 4;
    public const int INVALID = 5;
    public const int UNSUPPORTED = 6;

    public int $kind = self::UNAVAILABLE;

    public static function of(int $kind, ?\Throwable $previous = null): self
    {
        $exception = match ($kind) {
            self::NOT_CONFIGURED => new ImmichException('Le service Immich n’est pas configuré : renseignez l’adresse et la clé d’API dans Administration › Plugins › Immich › Réglages.'),
            self::UNAUTHORIZED => new ImmichException('Clé d’API Immich refusée ou droits insuffisants : vérifiez-la dans les réglages du plugin Immich.'),
            self::NOT_FOUND => new ImmichException('Introuvable sur le serveur Immich.'),
            self::INVALID => new ImmichException('Requête Immich invalide.'),
            self::UNSUPPORTED => new ImmichException('Format d’image non pris en charge.'),
            default => new ImmichException('Le serveur Immich est injoignable pour le moment.', [], $previous),
        };
        $exception->kind = $kind;

        return $exception;
    }
}
