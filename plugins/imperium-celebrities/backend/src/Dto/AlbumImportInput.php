<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Albums Immich à transformer en fiches : chaque élément donne l'album et soit la personne TMDB à importer
 * (`tmdbId`), soit une fiche existante à laquelle rattacher l'album (`celebrityId`).
 */
final class AlbumImportInput
{
    public const int MAX_ITEMS = 100;

    /** @var array<mixed> éléments {albumId, tmdbId?, celebrityId?} ; lire targets() une fois la validation passée */
    #[Assert\Count(min: 1, max: self::MAX_ITEMS)]
    #[Assert\All([
        new Assert\Collection(
            fields: [
                'albumId' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Uuid(strict: false)],
                'tmdbId' => new Assert\Optional([new Assert\Type('int'), new Assert\Range(min: 1, max: 999_999_999)]),
                'celebrityId' => new Assert\Optional([new Assert\Type('string'), new Assert\Uuid()]),
            ],
        ),
    ])]
    public array $items = [];

    #[Assert\IsTrue(message: 'Indiquez pour chaque album une personne TMDB ou une fiche.')]
    public function hasTargets(): bool
    {
        foreach ($this->items as $item) {
            if (!\is_array($item) || (null === ($item['tmdbId'] ?? null)) === (null === ($item['celebrityId'] ?? null))) {
                return false;
            }
        }

        return true;
    }

    #[Assert\IsTrue(message: 'Un même album ne peut être importé qu’une fois.')]
    public function hasUniqueAlbums(): bool
    {
        $ids = array_map(static fn (array $t): string => $t['albumId'], $this->targets());

        return \count($ids) === \count($this->items) && \count($ids) === \count(array_unique($ids));
    }

    /**
     * Éléments valides, identifiants d'albums en minuscules (format d'Immich).
     *
     * @return list<array{albumId: string, tmdbId: ?int, celebrityId: ?string}>
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->items as $item) {
            if (!\is_array($item) || !\is_string($item['albumId'] ?? null)) {
                continue;
            }
            $tmdbId = $item['tmdbId'] ?? null;
            $celebrityId = $item['celebrityId'] ?? null;
            $targets[] = [
                'albumId' => strtolower($item['albumId']),
                'tmdbId' => \is_int($tmdbId) ? $tmdbId : null,
                'celebrityId' => \is_string($celebrityId) ? $celebrityId : null,
            ];
        }

        return $targets;
    }
}
