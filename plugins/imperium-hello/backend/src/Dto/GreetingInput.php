<?php

declare(strict_types=1);

namespace Plugin\Imperium\Hello\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class GreetingInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 140)]
        public string $message = '',
    ) {
    }
}
