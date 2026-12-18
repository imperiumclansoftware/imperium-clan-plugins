<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Message;

/**
 * Fiche créée (ou retrouvée) pour un album Immich, fait par le worker (file plugin_jobs) : l'import TMDB, Wikidata et
 * API Ninjas d'une personne dépasse la durée d'une requête HTTP quand les albums sont nombreux. L'album est ensuite
 * rattaché à la fiche et ses photos importées (SyncCelebrityImmichAlbum).
 */
final readonly class ImportCelebrityFromImmichAlbum
{
    public function __construct(
        public string $albumId,
        /** Personne TMDB à importer, ou null si $celebrityId désigne une fiche existante. */
        public ?int $tmdbId,
        public ?string $celebrityId,
        /** Membre qui a lancé l'import (auteur des fiches et des images). */
        public string $userId,
        /** Créer aussi les fiches Médias de la filmographie (droit vérifié au lancement). */
        public bool $media = false,
        public int $attempt = 1,
    ) {
    }
}
