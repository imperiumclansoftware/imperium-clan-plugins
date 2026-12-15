<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Doublons à supprimer (identifiants d'images de la fiche). */
final class DuplicatesInput
{
    /** @var list<string> */
    #[Assert\Count(min: 1, max: 1000)]
    #[Assert\All([new Assert\Type('string'), new Assert\Uuid()])]
    public array $ids = [];
}
