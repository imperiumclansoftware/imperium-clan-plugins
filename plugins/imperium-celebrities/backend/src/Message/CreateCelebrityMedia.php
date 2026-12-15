<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Message;

/**
 * Fiches Médias de la filmographie d'une célébrité ajoutée, créées par lots dans la file plugin_jobs du cœur
 * (voir CelebritiesPlugin). Chaque lot relance le suivant à partir de la dernière ligne traitée.
 */
final readonly class CreateCelebrityMedia
{
    public function __construct(
        public string $celebrityId,
        public string $userId,
        /** Dernière ligne de filmographie traitée (identifiant UUID v7, ordre croissant) ; null : depuis le début. */
        public ?string $after = null,
        /** Nouvelles tentatives déjà faites après un refus de TMDB pour excès de requêtes. */
        public int $attempt = 0,
    ) {
    }
}
