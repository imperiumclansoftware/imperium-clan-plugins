<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Symfony\Component\Validator\Constraints as Assert;

/** Images à copier dans la galerie : source et références (chemins TMDB, fichiers Commons, assets Immich, médias, images Openverse). */
final class ImageImportInput
{
    #[Assert\Choice(choices: [CelebrityImage::TMDB, CelebrityImage::WIKIMEDIA, CelebrityImage::IMMICH, CelebrityImage::DOWNLOADER, CelebrityImage::OPENVERSE])]
    public string $source = '';

    /** @var list<string> */
    #[Assert\Count(min: 1, max: 50)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 300)])]
    public array $refs = [];

    #[Assert\Length(max: 500)]
    public ?string $caption = null;
}
