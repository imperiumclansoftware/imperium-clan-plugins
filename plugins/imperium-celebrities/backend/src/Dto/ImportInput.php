<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Création d'une fiche depuis TMDB ({tmdbId}) ou Wikidata ({wikidataId}). */
final class ImportInput
{
    #[Assert\Range(min: 1, max: 999_999_999)]
    public ?int $tmdbId = null;

    #[Assert\Regex('/^Q[1-9]\d{0,11}$/')]
    public ?string $wikidataId = null;

    #[Assert\IsTrue(message: 'Indiquez un identifiant TMDB ou Wikidata.')]
    public function hasIdentifier(): bool
    {
        return null !== $this->tmdbId || null !== $this->wikidataId;
    }
}
