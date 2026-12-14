<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class PortraitInput
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    public string $imageId = '';
}
