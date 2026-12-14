<?php

declare(strict_types=1);

namespace Plugin\Imperium\Wikipedia\Service;

use App\I18n\TranslatableException;
use App\I18n\TranslatableExceptionTrait;

/**
 * Erreur du service Wikipedia (message source français, domaine « imperium.wikipedia »).
 * Depuis un autre plugin : $translator->exception($e, 'imperium.wikipedia') pour l'afficher traduit.
 */
final class WikipediaException extends \RuntimeException implements TranslatableException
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
            self::NOT_FOUND => new WikipediaException('Introuvable sur Wikipedia.'),
            self::RATE_LIMITED => new WikipediaException('Trop de requêtes vers Wikipedia : réessayez dans quelques secondes.'),
            self::INVALID => new WikipediaException('Requête Wikipedia invalide.'),
            default => new WikipediaException('Wikipedia est injoignable pour le moment.', [], $previous),
        };
        $exception->kind = $kind;

        return $exception;
    }
}
