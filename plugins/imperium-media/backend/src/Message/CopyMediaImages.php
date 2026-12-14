<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Message;

/** Tâche de fond (file plugin_jobs) : copie les images TMDB en attente d'une fiche, par lots. */
final readonly class CopyMediaImages
{
    public function __construct(
        public string $itemId,
        /** Nouvelles tentatives déjà faites après un refus pour excès de requêtes. */
        public int $attempt = 0,
    ) {
    }
}
