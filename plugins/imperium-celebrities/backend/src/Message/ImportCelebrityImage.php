<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Message;

/** Image de galerie à copier depuis sa source, routée vers la file plugin_jobs du cœur (voir CelebritiesPlugin). */
final readonly class ImportCelebrityImage
{
    public function __construct(
        public string $imageId,
        /** Nouvelles tentatives déjà faites après un refus pour excès de requêtes (Wikimedia, TMDB). */
        public int $attempt = 0,
    ) {
    }
}
