<?php

declare(strict_types=1);

namespace Plugin\Imperium\Tmdb\Service;

use App\I18n\TranslatableException;
use App\I18n\TranslatableExceptionTrait;

/**
 * Erreur du service TMDB (message source français, domaine « imperium.tmdb »).
 * Depuis un autre plugin : $translator->exception($e, 'imperium.tmdb') pour l'afficher traduit.
 */
final class TmdbException extends \RuntimeException implements TranslatableException
{
    use TranslatableExceptionTrait;

    public const int NOT_CONFIGURED = 1;
    public const int UNAUTHORIZED = 2;
    public const int NOT_FOUND = 3;
    public const int RATE_LIMITED = 4;
    public const int UNAVAILABLE = 5;

    public static function of(int $kind, ?\Throwable $previous = null): self
    {
        $exception = match ($kind) {
            self::NOT_CONFIGURED => new TmdbException('Le service TMDB n’est pas configuré : renseignez le jeton d’accès dans Administration › Plugins › TMDB › Réglages.'),
            self::UNAUTHORIZED => new TmdbException('Jeton TMDB refusé : vérifiez-le dans les réglages du plugin TMDB.'),
            self::NOT_FOUND => new TmdbException('Introuvable sur TMDB.'),
            self::RATE_LIMITED => new TmdbException('Trop de requêtes vers TMDB : réessayez dans quelques secondes.'),
            default => new TmdbException('TMDB est injoignable pour le moment.', [], $previous),
        };
        $exception->kind = $kind;

        return $exception;
    }

    public int $kind = self::UNAVAILABLE;
}
