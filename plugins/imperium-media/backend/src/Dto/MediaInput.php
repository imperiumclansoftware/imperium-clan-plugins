<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Fiche saisie ou modifiée à la main (PUT /items/{id}, POST /items). */
final class MediaInput
{
    #[Assert\Choice(choices: ['movie', 'tv'])]
    public string $kind = 'movie';

    #[Assert\NotBlank]
    #[Assert\Length(max: 300)]
    public string $title = '';

    #[Assert\Length(max: 300)]
    public ?string $originalTitle = null;

    #[Assert\Length(max: 300)]
    public ?string $tagline = null;

    #[Assert\Length(max: 8000)]
    public ?string $overview = null;

    #[Assert\Regex('/^\d{4}-\d{2}-\d{2}$/')]
    public ?string $releaseDate = null;

    #[Assert\Regex('/^\d{4}-\d{2}-\d{2}$/')]
    public ?string $endDate = null;

    #[Assert\Range(min: 1, max: 2000)]
    public ?int $runtime = null;

    #[Assert\Range(min: 0, max: 500)]
    public ?int $seasons = null;

    #[Assert\Range(min: 0, max: 100000)]
    public ?int $episodes = null;

    #[Assert\Length(max: 40)]
    public ?string $status = null;

    /** @var list<string> */
    #[Assert\Count(max: 10)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 60)])]
    public array $genres = [];

    /** @return array<string, mixed> champs modifiables, nettoyés */
    public function values(): array
    {
        $clean = static fn (?string $v, bool $multiline = false): ?string => null === $v ? null : (trim((string) preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $v)) ?: null);

        return [
            'title' => $clean($this->title) ?? '',
            'originalTitle' => $clean($this->originalTitle),
            'tagline' => $clean($this->tagline),
            'overview' => $clean($this->overview, true),
            'releaseDate' => $this->releaseDate,
            'endDate' => 'tv' === $this->kind ? $this->endDate : null,
            'runtime' => $this->runtime,
            'seasons' => 'tv' === $this->kind ? $this->seasons : null,
            'episodes' => 'tv' === $this->kind ? $this->episodes : null,
            'status' => $clean($this->status),
            'genres' => array_values(array_unique(array_filter(array_map(static fn (string $g): ?string => $clean($g), $this->genres)))),
        ];
    }
}
