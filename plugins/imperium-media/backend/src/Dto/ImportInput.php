<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Import d'une œuvre TMDB (POST /items/import). */
final class ImportInput
{
    #[Assert\Choice(choices: ['movie', 'tv'])]
    public string $kind = 'movie';

    #[Assert\Range(min: 1, max: 99999999)]
    public int $tmdbId = 0;
}
