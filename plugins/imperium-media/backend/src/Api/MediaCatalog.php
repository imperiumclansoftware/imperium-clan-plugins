<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Api;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Service\MediaImporter;
use Symfony\Component\Uid\Uuid;

/**
 * Fiches Médias vues par les autres plugins (dépendance facultative « imperium.media ») :
 *
 *   public function __construct(private ?MediaCatalog $media = null) {}   // null si Médias n'est pas actif
 *   $known = $this->media?->lookup([['movie', 603], ['tv', 1399]]) ?? [];
 *
 * Résumés : {id, kind, title, year, originalTitle, tmdbId, posterUrl, url}. `url` : page de la fiche dans l'interface
 * (/p/imperium.media/{id}). Vérifier le droit `imperium.media.view` (lecture) ou `imperium.media.edit` (import).
 */
final readonly class MediaCatalog
{
    public const string PERMISSION_VIEW = 'imperium.media.view';
    public const string PERMISSION_EDIT = 'imperium.media.edit';

    public function __construct(
        private EntityManagerInterface $em,
        private MediaImporter $importer,
    ) {
    }

    /**
     * Fiches existantes pour des œuvres TMDB, par clé « kind:tmdbId ».
     *
     * @param list<array{0: string, 1: int}> $works
     *
     * @return array<string, array{id: string, kind: string, title: string, year: ?int, originalTitle: ?string, tmdbId: ?int, posterUrl: ?string, url: string}>
     */
    public function lookup(array $works): array
    {
        $byKind = [];
        foreach (\array_slice($works, 0, 500) as [$kind, $tmdbId]) {
            if (\in_array($kind, MediaItem::KINDS, true) && $tmdbId > 0) {
                $byKind[$kind][] = $tmdbId;
            }
        }
        $result = [];
        foreach ($byKind as $kind => $ids) {
            $items = $this->em->getRepository(MediaItem::class)->findBy(['kind' => $kind, 'tmdbId' => array_values(array_unique($ids))]);
            foreach ($items as $item) {
                $result[$kind.':'.$item->getTmdbId()] = self::summary($item);
            }
        }

        return $result;
    }

    /** @return array{id: string, kind: string, title: string, year: ?int, originalTitle: ?string, tmdbId: ?int, posterUrl: ?string, url: string}|null */
    public function get(string $id): ?array
    {
        $item = Uuid::isValid($id) ? $this->em->find(MediaItem::class, Uuid::fromString($id)) : null;

        return $item instanceof MediaItem ? self::summary($item) : null;
    }

    /**
     * Fiche de l'œuvre TMDB, créée si besoin (TmdbException si TMDB échoue).
     *
     * @return array{id: string, kind: string, title: string, year: ?int, originalTitle: ?string, tmdbId: ?int, posterUrl: ?string, url: string}
     */
    public function import(string $kind, int $tmdbId, ?User $user): array
    {
        if (!\in_array($kind, MediaItem::KINDS, true) || $tmdbId < 1) {
            throw new \InvalidArgumentException('Œuvre invalide.');
        }

        return self::summary($this->importer->import($kind, $tmdbId, $user));
    }

    /** @return array{id: string, kind: string, title: string, year: ?int, originalTitle: ?string, tmdbId: ?int, posterUrl: ?string, url: string} */
    public static function summary(MediaItem $item): array
    {
        $id = $item->getId()->toRfc4122();

        return [
            'id' => $id,
            'kind' => $item->getKind(),
            'title' => $item->getTitle(),
            'year' => $item->getYear(),
            'originalTitle' => $item->getOriginalTitle(),
            'tmdbId' => $item->getTmdbId(),
            'posterUrl' => null === $item->getPoster() ? null : '/api/ext/imperium.media/items/'.$id.'/poster',
            'url' => '/p/imperium.media/'.$id,
        ];
    }
}
