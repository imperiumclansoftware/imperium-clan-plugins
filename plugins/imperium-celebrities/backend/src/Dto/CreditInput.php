<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Rattachement manuel d'une fiche Médias à la filmographie. */
final class CreditInput
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    public string $mediaId = '';

    /** @var list<string> */
    #[Assert\Count(max: 4)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 120)])]
    public array $roles = [];
}
