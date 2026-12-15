<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Message;

/**
 * Import de tout l'album Immich rattaché à une fiche, fait par le worker (file plugin_jobs) : lire un grand album et
 * créer ses images dépasse la durée d'exécution d'une requête HTTP.
 */
final readonly class SyncCelebrityImmichAlbum
{
    public function __construct(
        public string $celebrityId,
        /** Membre qui a lancé l'import (auteur des images créées). */
        public string $userId,
    ) {
    }
}
