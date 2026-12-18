<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Dto\AlbumImportInput;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityFromImmichAlbum;
use Plugin\Imperium\Celebrities\Service\AlbumNames;
use Plugin\Imperium\Celebrities\Service\CelebrityCatalog;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Immich\Service\ImmichException;
use Plugin\Imperium\Media\Api\MediaCatalog;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Fiches créées depuis les noms des albums Immich, sous /celebrities/immich-albums. Droits : édition des fiches et
 * Immich (`imperium.immich.browse`, la photothèque est celle du propriétaire de la clé d'API).
 *
 * 1. GET  : albums Immich, avec la fiche déjà rattachée ou une fiche existante du même nom ;
 * 2. GET  /match?name= : personne TMDB du même nom (une recherche TMDB par album, appelée album par album par le client) ;
 * 3. POST /import : fiches créées et albums rattachés en tâche de fond, puis photos importées.
 */
#[Route('/celebrities/immich-albums', name: 'albums_')]
#[IsGranted(SheetController::PERMISSION_EDIT)]
#[IsGranted(Immich::PERMISSION)]
final class AlbumImportController extends AbstractController
{
    use ApiErrors;

    private const int MAX_SHEETS = 20_000;
    private const int CANDIDATES = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Gallery $gallery,
        private readonly CelebrityCatalog $catalog,
        private readonly Tmdb $tmdb,
        private readonly MessageBusInterface $bus,
        #[Autowire(service: 'limiter.imperium_celebrities_user')] private readonly RateLimiterFactoryInterface $limiter,
        private readonly ?Immich $immich = null,
        private readonly ?MediaCatalog $media = null,
    ) {
    }

    protected function translationDomain(): string
    {
        return SheetController::PLUGIN;
    }

    /**
     * Albums Immich triés par nom : `personName` (nom de personne tiré du nom de l'album, null s'il n'en a pas l'air),
     * `celebrity` (fiche à laquelle l'album est déjà rattaché) et `existing` (fiche sans album portant ce nom).
     */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        if (null === $this->immich || !$this->gallery->available(CelebrityImage::IMMICH)) {
            return $this->error('Cette source d’images n’est pas disponible.', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(5)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $albums = $this->immich->albums();
        } catch (ImmichException $e) {
            return $this->error($e, Response::HTTP_BAD_GATEWAY);
        }

        /** @var list<array{id: Uuid, name: string, immichAlbumId: ?string}> $rows */
        $rows = $this->em->createQueryBuilder()->select('c.id', 'c.name', 'c.immichAlbumId')->from(Celebrity::class, 'c')
            ->orderBy('c.createdAt', 'ASC')->setMaxResults(self::MAX_SHEETS)->getQuery()->getArrayResult();
        $byAlbum = [];
        $byName = [];
        foreach ($rows as $row) {
            $sheet = ['id' => $row['id']->toRfc4122(), 'name' => $row['name'], 'url' => '/p/imperium.celebrities/'.$row['id']->toRfc4122()];
            if (null !== $row['immichAlbumId']) {
                $byAlbum[$row['immichAlbumId']] = $sheet;
            } else {
                $byName[AlbumNames::key($row['name'])] ??= $sheet;
            }
        }

        $items = [];
        foreach ($albums as $album) {
            $name = AlbumNames::personName($album['name']);
            $linked = $byAlbum[$album['id']] ?? null;
            $items[] = [
                'id' => $album['id'],
                'name' => $album['name'],
                'assetCount' => $album['assetCount'],
                'thumbnailAssetId' => $album['thumbnailAssetId'],
                'personName' => $name,
                'celebrity' => $linked,
                'existing' => null === $linked && null !== $name ? ($byName[AlbumNames::key($name)] ?? null) : null,
            ];
        }

        return $this->json([
            'items' => $items,
            'tmdb' => $this->tmdb->isConfigured(),
            'media' => null !== $this->media && $this->isGranted('imperium.media.edit'),
        ]);
    }

    /**
     * Personnes TMDB pour un nom d'album : `match` = la plus populaire dont le nom correspond exactement (null sinon),
     * `ambiguous` s'il existe d'autres homonymes exacts, `candidates` = premiers résultats pour un choix manuel.
     */
    #[Route('/match', name: 'match', methods: ['GET'])]
    public function match(#[CurrentUser] User $user, #[MapQueryParameter] string $name = ''): JsonResponse
    {
        $name = trim(mb_substr($name, 0, 100));
        if (mb_strlen($name) < 2) {
            return $this->error('Saisissez au moins deux caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $results = $this->catalog->search($name)['results'];
        } catch (TmdbException $e) {
            return new JsonResponse(['error' => $this->translator->exception($e, Tmdb::PLUGIN)], match ($e->kind) {
                TmdbException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
                TmdbException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        }
        $pick = AlbumNames::pick($name, $results);
        $candidates = \array_slice($results, 0, self::CANDIDATES);
        // La personne retenue figure toujours parmi les candidats proposés.
        if (null !== $pick['match'] && !\in_array($pick['match'], array_column($candidates, 'id'), true)) {
            foreach ($results as $result) {
                if ($result['id'] === $pick['match']) {
                    $candidates[] = $result;
                }
            }
        }
        $sheets = [];
        $ids = array_column($candidates, 'id');
        if ([] !== $ids) {
            foreach ($this->em->getRepository(Celebrity::class)->findBy(['tmdbId' => $ids]) as $sheet) {
                $sheets[(int) $sheet->getTmdbId()] = ['id' => $sheet->getId()->toRfc4122(), 'name' => $sheet->getName(), 'hasAlbum' => null !== $sheet->getImmichAlbumId()];
            }
        }

        return $this->json([
            ...$pick,
            'candidates' => array_map(static fn (array $c): array => [
                ...$c,
                'exact' => AlbumNames::same($name, $c['name']),
                'sheet' => $sheets[$c['id']] ?? null,
            ], $candidates),
        ]);
    }

    /**
     * Met en file la création des fiches et le rattachement des albums (202) ; les albums inconnus d'Immich ou déjà
     * rattachés, et les fiches qui ont déjà un album, sont comptés dans `skipped`.
     */
    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(#[CurrentUser] User $user, #[MapRequestPayload] AlbumImportInput $input): JsonResponse
    {
        if (null === $this->immich || !$this->gallery->available(CelebrityImage::IMMICH)) {
            return $this->error('Cette source d’images n’est pas disponible.', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(20)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $known = array_flip(array_column($this->immich->albums(), 'id'));
        } catch (ImmichException $e) {
            return $this->error($e, Response::HTTP_BAD_GATEWAY);
        }
        $targets = $input->targets();
        /** @var list<array{immichAlbumId: string}> $rows */
        $rows = $this->em->createQueryBuilder()->select('c.immichAlbumId')->from(Celebrity::class, 'c')
            ->where('c.immichAlbumId IN (:ids)')->setParameter('ids', array_column($targets, 'albumId'))->getQuery()->getArrayResult();
        $taken = array_flip(array_column($rows, 'immichAlbumId'));
        $media = null !== $this->media && $this->isGranted('imperium.media.edit');

        $queued = 0;
        foreach ($targets as ['albumId' => $albumId, 'tmdbId' => $tmdbId, 'celebrityId' => $celebrityId]) {
            if (!isset($known[$albumId]) || isset($taken[$albumId])) {
                continue;
            }
            if (null !== $celebrityId) {
                $sheet = $this->em->find(Celebrity::class, Uuid::fromString($celebrityId));
                if (!$sheet instanceof Celebrity || null !== $sheet->getImmichAlbumId()) {
                    continue;
                }
            }
            $this->bus->dispatch(new ImportCelebrityFromImmichAlbum($albumId, $tmdbId, $celebrityId, $user->getId()->toRfc4122(), $media));
            ++$queued;
        }

        return $this->json(['queued' => $queued, 'skipped' => \count($targets) - $queued], Response::HTTP_ACCEPTED);
    }
}
