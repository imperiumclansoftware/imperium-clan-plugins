<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Album Immich rattaché à une fiche (null : aucun). */
final class ImmichAlbumInput
{
    #[Assert\Regex('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')]
    public ?string $albumId = null;
}
