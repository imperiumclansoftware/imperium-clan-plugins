<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class CaptionInput
{
    #[Assert\Length(max: 500)]
    public ?string $caption = null;
}
