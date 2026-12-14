<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Service\CelebrityImporter;
use Plugin\Imperium\Celebrities\Service\Clean;
use Symfony\Component\Validator\Constraints as Assert;

/** Fiche saisie ou modifiée à la main (POST /celebrities, PUT /celebrities/{id}). */
final class CelebrityInput
{
    public const array PLATFORMS = ['instagram', 'x', 'facebook', 'tiktok', 'youtube', 'threads', 'bluesky', 'linkedin', 'twitch', 'snapchat', 'other'];

    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    public string $name = '';

    #[Assert\Length(max: 200)]
    public ?string $birthName = null;

    /** @var list<string> */
    #[Assert\Count(max: 10)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 120)])]
    public array $alsoKnownAs = [];

    #[Assert\Length(max: 8000)]
    public ?string $biography = null;

    #[Assert\Regex(Clean::DATE_PATTERN)]
    public ?string $birthDate = null;

    #[Assert\Regex(Clean::DATE_PATTERN)]
    public ?string $deathDate = null;

    #[Assert\Length(max: 200)]
    public ?string $birthPlace = null;

    #[Assert\Choice(choices: Celebrity::GENDERS)]
    public ?string $gender = null;

    /** @var list<string> */
    #[Assert\Count(max: 6)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 100)])]
    public array $nationalities = [];

    /** @var list<string> */
    #[Assert\Count(max: 12)]
    #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 100)])]
    public array $occupations = [];

    #[Assert\Range(min: 30, max: 280)]
    public ?int $heightCm = null;

    #[Assert\Range(min: 0, max: 1_000_000_000_000)]
    public ?int $netWorthUsd = null;

    #[Assert\Url(protocols: ['https', 'http'], requireTld: true)]
    #[Assert\Length(max: 300)]
    public ?string $website = null;

    /** @var list<array{platform: string, handle: string, url: string, source?: string}> */
    #[Assert\Count(max: 20)]
    #[Assert\All([new Assert\Collection(fields: [
        'platform' => [new Assert\Choice(choices: self::PLATFORMS)],
        'handle' => [new Assert\NotBlank(), new Assert\Regex(Clean::HANDLE_PATTERN)],
        'url' => [new Assert\NotBlank(), new Assert\Url(protocols: ['https', 'http'], requireTld: true), new Assert\Length(max: 300)],
    ], allowExtraFields: true)])]
    public array $socials = [];

    #[Assert\Range(min: 1, max: 999_999_999)]
    public ?int $tmdbId = null;

    #[Assert\Regex('/^Q[1-9]\d{0,11}$/')]
    public ?string $wikidataId = null;

    #[Assert\Regex('/^nm\d{1,10}$/')]
    public ?string $imdbId = null;

    /** @return array<string, mixed> champs modifiables, nettoyés */
    public function values(): array
    {
        return [
            'name' => Clean::text($this->name, 200) ?? '',
            'birthName' => Clean::text($this->birthName, 200),
            'alsoKnownAs' => Clean::list($this->alsoKnownAs, 10, 120),
            'biography' => Clean::text($this->biography, 8000, multiline: true),
            'birthDate' => Clean::date($this->birthDate),
            'deathDate' => Clean::date($this->deathDate),
            'birthPlace' => Clean::text($this->birthPlace, 200),
            'gender' => $this->gender,
            'nationalities' => Clean::list($this->nationalities, 6, 100),
            'occupations' => Clean::list($this->occupations, 12, 100),
            'heightCm' => $this->heightCm,
            'netWorthUsd' => $this->netWorthUsd,
            'website' => Clean::url($this->website),
            'socials' => CelebrityImporter::socials(array_map(static fn (array $s): array => [
                'platform' => (string) $s['platform'],
                'handle' => ltrim((string) $s['handle'], '@'),
                'url' => (string) $s['url'],
                'source' => \is_string($s['source'] ?? null) && \in_array($s['source'], ['tmdb', 'wikidata'], true) ? $s['source'] : 'manual',
            ], $this->socials)),
        ];
    }
}
