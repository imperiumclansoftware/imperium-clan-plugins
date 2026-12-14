<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Api\MediaCatalog;
use Plugin\Imperium\Media\Dto\ImportInput;
use Plugin\Imperium\Media\Dto\MediaInput;
use Plugin\Imperium\Media\Entity\MediaImage;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Service\MediaFiles;
use Plugin\Imperium\Media\Service\MediaFolders;
use Plugin\Imperium\Media\Service\MediaGallery;
use Plugin\Imperium\Media\Service\MediaImporter;
use Plugin\Imperium\Media\Service\MediaLayout;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API du plugin Médias, montée sous /api/ext/imperium.media. Lecture : droit `view` ; création, modification,
 * actualisation et suppression : droit `edit`.
 */
final class MediaController extends AbstractController
{
    use ApiErrors;

    public const string PLUGIN = 'imperium.media';
    private const int PAGE_SIZE = 48;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MediaImporter $importer,
        private readonly MediaFiles $files,
        private readonly MediaGallery $gallery,
        private readonly MediaFolders $folders,
        private readonly MediaLayout $layout,
        private readonly Tmdb $tmdb,
        #[Autowire(service: 'limiter.imperium_media_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return self::PLUGIN;
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function status(): JsonResponse
    {
        return $this->json(['tmdbConfigured' => $this->tmdb->isConfigured(), 'canEdit' => $this->isGranted(MediaCatalog::PERMISSION_EDIT)]);
    }

    /** Fiches, triées par titre : ?kind=movie|tv, ?q=recherche dans les titres, ?page=1. */
    #[Route('/items', name: 'list', methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function list(#[MapQueryParameter] string $kind = 'movie', #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1): JsonResponse
    {
        $this->layout->schedule();
        if (!\in_array($kind, MediaItem::KINDS, true)) {
            return $this->error('Type de média inconnu.', Response::HTTP_BAD_REQUEST);
        }
        $page = max(1, min($page, 1000));
        $qb = $this->em->getRepository(MediaItem::class)->createQueryBuilder('m')->where('m.kind = :kind')->setParameter('kind', $kind);
        $q = mb_strtolower(trim(mb_substr($q, 0, 100)));
        if ('' !== $q) {
            $qb->andWhere('m.sortTitle LIKE :q OR LOWER(m.originalTitle) LIKE :q')->setParameter('q', '%'.addcslashes($q, '%_\\').'%');
        }
        $total = (int) (clone $qb)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        /** @var list<MediaItem> $items */
        $items = $qb->orderBy('m.sortTitle', 'ASC')->addOrderBy('m.id', 'ASC')->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE)->getQuery()->getResult();

        return $this->json([
            'items' => array_map(static fn (MediaItem $m): array => [...MediaCatalog::summary($m), 'genres' => $m->getGenres(), 'vote' => $m->getVote()], $items),
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
        ]);
    }

    /**
     * Widget « Médias » du tableau de bord (20 fiches) : ?kind=all|movie|tv, ?order=added (dernières fiches),
     * release (dernières sorties, jusqu'à aujourd'hui) ou vote (mieux notées).
     */
    #[Route('/widget', name: 'widget', methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function widget(#[MapQueryParameter] string $kind = 'all', #[MapQueryParameter] string $order = 'added'): JsonResponse
    {
        if (('all' !== $kind && !\in_array($kind, MediaItem::KINDS, true)) || !\in_array($order, ['added', 'release', 'vote'], true)) {
            return $this->error('Requête invalide.', Response::HTTP_BAD_REQUEST);
        }
        $qb = $this->em->getRepository(MediaItem::class)->createQueryBuilder('m');
        if ('all' !== $kind) {
            $qb->andWhere('m.kind = :kind')->setParameter('kind', $kind);
        }
        match ($order) {
            'release' => $qb->andWhere('m.releaseDate IS NOT NULL')->andWhere('m.releaseDate <= :today')
                ->setParameter('today', (new \DateTimeImmutable('today'))->format('Y-m-d'))->orderBy('m.releaseDate', 'DESC'),
            'vote' => $qb->andWhere('m.vote IS NOT NULL')->orderBy('m.vote', 'DESC')->addOrderBy('m.sortTitle', 'ASC'),
            default => $qb->orderBy('m.createdAt', 'DESC'),
        };
        /** @var list<MediaItem> $items */
        $items = $qb->addOrderBy('m.id', 'DESC')->setMaxResults(20)->getQuery()->getResult();

        return $this->json(['items' => array_map(static fn (MediaItem $m): array => [
            ...MediaCatalog::summary($m), 'vote' => $m->getVote(), 'releaseDate' => $m->getReleaseDate(),
        ], $items)]);
    }

    #[Route('/items/{id}', name: 'show', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function show(string $id): JsonResponse
    {
        return $this->json($this->detail($this->find($id)));
    }

    /** Fiches existantes pour des œuvres TMDB : ?works=movie:603,tv:1399 (filmographies des autres plugins). */
    #[Route('/lookup', name: 'lookup', methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function lookup(MediaCatalog $catalog, #[MapQueryParameter] string $works = ''): JsonResponse
    {
        $list = [];
        foreach (\array_slice(explode(',', $works), 0, 200) as $work) {
            if (1 === preg_match('/^(movie|tv):([1-9]\d{0,8})$/', $work, $m)) {
                $list[] = [$m[1], (int) $m[2]];
            }
        }

        return $this->json((object) $catalog->lookup($list));
    }

    /** Import depuis TMDB : {kind, tmdbId}. Fiche existante renvoyée telle quelle (200), sinon créée (201). */
    #[Route('/items/import', name: 'import', methods: ['POST'])]
    #[IsGranted(MediaCatalog::PERMISSION_EDIT)]
    public function import(#[CurrentUser] User $user, #[MapRequestPayload] ImportInput $input): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume(10)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $existing = $this->em->getRepository(MediaItem::class)->findOneBy(['kind' => $input->kind, 'tmdbId' => $input->tmdbId]);
        if ($existing instanceof MediaItem) {
            return $this->json($this->detail($existing));
        }
        try {
            $item = $this->importer->import($input->kind, $input->tmdbId, $user);
        } catch (TmdbException $e) {
            return $this->tmdbError($e);
        }

        return $this->json($this->detail($item), Response::HTTP_CREATED);
    }

    /** Fiche saisie à la main (œuvre absente de TMDB). */
    #[Route('/items', name: 'create', methods: ['POST'])]
    #[IsGranted(MediaCatalog::PERMISSION_EDIT)]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] MediaInput $input): JsonResponse
    {
        $item = new MediaItem($input->kind, trim($input->title), $user);
        $item->edit($input->values());
        $this->em->persist($item);
        $this->em->flush();

        return $this->json($this->detail($item), Response::HTTP_CREATED);
    }

    /** Modification : les champs changés sont verrouillés (conservés lors des actualisations depuis TMDB). */
    #[Route('/items/{id}', name: 'update', requirements: ['id' => Requirement::UUID_V7], methods: ['PUT'])]
    #[IsGranted(MediaCatalog::PERMISSION_EDIT)]
    public function update(string $id, #[MapRequestPayload] MediaInput $input): JsonResponse
    {
        $item = $this->find($id);
        $input->kind = $item->getKind();
        $item->edit($input->values());
        if (null !== $item->getFolder()) {
            $this->folders->ensure($item); // le dossier suit le titre et l'année
        }
        $this->em->flush();

        return $this->json($this->detail($item));
    }

    /** Actualisation depuis TMDB ; ?reset=1 déverrouille d'abord tous les champs (retour aux données de TMDB). */
    #[Route('/items/{id}/refresh', name: 'refresh', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(MediaCatalog::PERMISSION_EDIT)]
    public function refresh(string $id, #[CurrentUser] User $user, #[MapQueryParameter] bool $reset = false): JsonResponse
    {
        $item = $this->find($id);
        if (null === $item->getTmdbId()) {
            return $this->error('Cette fiche n’est pas liée à TMDB.', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(10)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        if ($reset) {
            $item->unlock(MediaItem::EDITABLE);
        }
        try {
            $this->importer->refresh($item);
        } catch (TmdbException $e) {
            return $this->tmdbError($e);
        }

        return $this->json($this->detail($item));
    }

    #[Route('/items/{id}', name: 'delete', requirements: ['id' => Requirement::UUID_V7], methods: ['DELETE'])]
    #[IsGranted(MediaCatalog::PERMISSION_EDIT)]
    public function delete(string $id): Response
    {
        $item = $this->find($id);
        $this->gallery->removeAll($item);
        $this->em->remove($item);
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/items/{id}/{image}', name: 'image', requirements: ['id' => Requirement::UUID_V7, 'image' => 'poster|backdrop'], methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function image(string $id, string $image): Response
    {
        $item = $this->find($id);
        $file = $this->files->find($item->getFolder(), 'poster' === $image ? $item->getPoster() : $item->getBackdrop());
        if (null === $file) {
            return $this->error('Image introuvable.', Response::HTTP_NOT_FOUND);
        }
        $response = new BinaryFileResponse($file['path'], headers: ['Content-Type' => $file['type'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    /** Médias de la fiche : images TMDB copiées localement (avec leur état de copie) et vidéos (liens externes). */
    #[Route('/items/{id}/media', name: 'media', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function media(string $id): JsonResponse
    {
        $item = $this->find($id);
        $images = array_map(static fn (MediaImage $i): array => [
            'id' => $i->getId()->toRfc4122(),
            'type' => $i->getType(),
            'status' => $i->getStatus(),
            'language' => $i->getLanguage(),
            'width' => $i->getWidth(),
            'height' => $i->getHeight(),
            'thumbUrl' => MediaImage::READY === $i->getStatus() ? '/api/ext/'.self::PLUGIN.'/images/'.$i->getId()->toRfc4122().'/thumb' : null,
            'fileUrl' => MediaImage::READY === $i->getStatus() ? '/api/ext/'.self::PLUGIN.'/images/'.$i->getId()->toRfc4122().'/file' : null,
        ], array_values(array_filter($this->gallery->of($item), static fn (MediaImage $i): bool => MediaImage::REMOVED !== $i->getStatus())));

        return $this->json([
            'images' => $images,
            'pending' => \count(array_filter($images, static fn (array $i): bool => MediaImage::PENDING === $i['status'])),
            'videos' => $item->getVideos(),
        ]);
    }

    #[Route('/images/{id}/{variant}', name: 'gallery_image', requirements: ['id' => Requirement::UUID_V7, 'variant' => 'file|thumb'], methods: ['GET'])]
    #[IsGranted(MediaCatalog::PERMISSION_VIEW)]
    public function galleryImage(string $id, string $variant): Response
    {
        $image = $this->em->find(MediaImage::class, $id);
        $file = $image instanceof MediaImage ? $this->files->find($image->getItem()->getFolder(), 'file' === $variant ? $image->getFile() : $image->getThumb()) : null;
        if (null === $file) {
            return $this->error('Image introuvable.', Response::HTTP_NOT_FOUND);
        }
        $response = new BinaryFileResponse($file['path'], headers: ['Content-Type' => $file['type'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    private function find(string $id): MediaItem
    {
        $item = $this->em->find(MediaItem::class, $id);

        return $item instanceof MediaItem ? $item : throw $this->createNotFoundException();
    }

    /** @return array<string, mixed> */
    private function detail(MediaItem $item): array
    {
        $id = $item->getId()->toRfc4122();

        return [
            ...MediaCatalog::summary($item),
            'imdbId' => $item->getImdbId(),
            'tagline' => $item->getTagline(),
            'overview' => $item->getOverview(),
            'releaseDate' => $item->getReleaseDate(),
            'endDate' => $item->getEndDate(),
            'runtime' => $item->getRuntime(),
            'seasons' => $item->getSeasons(),
            'episodes' => $item->getEpisodes(),
            'status' => $item->getStatus(),
            'genres' => $item->getGenres(),
            'countries' => $item->getCountries(),
            'companies' => $item->getCompanies(),
            'crew' => $item->getCrew(),
            'cast' => $item->getCast(),
            'vote' => $item->getVote(),
            'backdropUrl' => null === $item->getBackdrop() ? null : '/api/ext/imperium.media/items/'.$id.'/backdrop',
            'lockedFields' => $item->getLockedFields(),
            'createdAt' => $item->getCreatedAt()->format(\DATE_ATOM),
            'updatedAt' => $item->getUpdatedAt()->format(\DATE_ATOM),
            'syncedAt' => $item->getSyncedAt()?->format(\DATE_ATOM),
        ];
    }

    private function tmdbError(TmdbException $e): JsonResponse
    {
        return $this->json(['error' => $this->translator->exception($e, Tmdb::PLUGIN)], match ($e->kind) {
            TmdbException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
            TmdbException::NOT_FOUND => Response::HTTP_NOT_FOUND,
            TmdbException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
            default => Response::HTTP_BAD_GATEWAY,
        });
    }
}
