<?php

declare(strict_types=1);

namespace Plugin\Imperium\Openverse\Service;

use App\I18n\TranslatableException;
use App\I18n\TranslatableExceptionTrait;

/**
 * Erreur du service Openverse (message source français, domaine « imperium.openverse »).
 * Depuis un autre plugin : $translator->exception($e, 'imperium.openverse') pour l'afficher traduit.
 */
final class OpenverseException extends \RuntimeException implements TranslatableException
{
    use TranslatableExceptionTrait;

    public const int NOT_FOUND = 1;
    public const int RATE_LIMITED = 2;
    public const int UNAVAILABLE = 3;
    public const int INVALID = 4;

    public int $kind = self::UNAVAILABLE;

    public static function of(int $kind, ?\Throwable $previous = null): self
    {
        $exception = match ($kind) {
            self::NOT_FOUND => new OpenverseException('Image introuvable sur Openverse.'),
            self::RATE_LIMITED => new OpenverseException('Trop de requêtes vers Openverse : réessayez plus tard.'),
            self::INVALID => new OpenverseException('Requête Openverse invalide.'),
            default => new OpenverseException('Openverse est injoignable pour le moment.', [], $previous),
        };
        $exception->kind = $kind;

        return $exception;
    }
}
