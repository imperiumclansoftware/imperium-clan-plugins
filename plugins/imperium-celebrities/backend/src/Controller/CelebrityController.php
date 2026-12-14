<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\FollowedCelebrity;
use Plugin\Imperium\Celebrities\Service\CelebrityCatalog;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * API du plugin, montée sous /api/ext/imperium.celebrities : réservée aux membres connectés (règle par défaut de
 * /api), 120 appels par minute et par membre. Chaque membre ne voit et ne modifie que ses propres suivis.
 */
final class CelebrityController extends AbstractController
{
    use ApiErrors;

    public const string PLUGIN = 'imperium.celebrities';
    private const string ID = '[1-9]\d{0,8}';
    private const int MAX_FOLLOWS = 500;

    public function __construct(
        private readonly CelebrityCatalog $catalog,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'limiter.imperium_celebrities_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return self::PLUGIN;
    }

    #[Route('/people/popular', name: 'popular', methods: ['GET'])]
    public function popular(#[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->withFollowed($user, $this->catalog->popular($page)));
    }

    #[Route('/people/search', name: 'search', methods: ['GET'])]
    public function search(#[CurrentUser] User $user, #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1): JsonResponse
    {
        if (mb_strlen(trim($q)) < 2) {
            return $this->error('Saisissez au moins deux caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->call($user, fn (): array => $this->withFollowed($user, $this->catalog->search($q, $page)));
    }

    #[Route('/people/{id}', name: 'person', requirements: ['id' => self::ID], methods: ['GET'])]
    public function person(int $id, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, function () use ($id, $user): array {
            $person = $this->catalog->person($id);
            $follow = $this->follow($user, $id);
            if (null !== $follow && '' !== $person['name']) {
                $follow->refresh($person['name'], $person['profilePath'], $person['department']);
                $this->em->flush();
            }

            return [...$person, 'followed' => null !== $follow];
        });
    }

    /** Célébrités suivies par le membre connecté (sans appel à TMDB). */
    #[Route('/follows', name: 'follows', methods: ['GET'])]
    public function follows(#[CurrentUser] User $user): JsonResponse
    {
        $follows = $this->em->getRepository(FollowedCelebrity::class)->findBy(['user' => $user], ['name' => 'ASC'], self::MAX_FOLLOWS);

        return $this->json(array_map(static fn (FollowedCelebrity $f): array => [
            'id' => $f->getTmdbId(),
            'name' => $f->getName(),
            'profilePath' => CelebrityCatalog::image($f->getProfilePath()),
            'department' => $f->getDepartment(),
            'knownFor' => [],
            'followed' => true,
            'followedAt' => $f->getCreatedAt()->format(\DATE_ATOM),
        ], $follows));
    }

    /** Suivre : la personnalité est vérifiée sur TMDB (nom et photo enregistrés). Idempotent. */
    #[Route('/follows/{id}', name: 'follow', requirements: ['id' => self::ID], methods: ['PUT'])]
    public function add(int $id, #[CurrentUser] User $user): JsonResponse
    {
        if (null !== $this->follow($user, $id)) {
            return $this->json(['id' => $id, 'followed' => true]);
        }
        if ($this->em->getRepository(FollowedCelebrity::class)->count(['user' => $user]) >= self::MAX_FOLLOWS) {
            return $this->error('Vous suivez déjà {max} célébrités : retirez-en avant d’en ajouter.', Response::HTTP_UNPROCESSABLE_ENTITY, ['max' => self::MAX_FOLLOWS]);
        }

        return $this->call($user, function () use ($id, $user): array {
            $card = CelebrityCatalog::card($this->catalog->person($id));
            if ('' === $card['name']) {
                throw TmdbException::of(TmdbException::NOT_FOUND);
            }
            $this->em->persist(new FollowedCelebrity($user, $id, $card['name'], $card['profilePath'], $card['department']));
            $this->em->flush();

            return ['id' => $id, 'followed' => true];
        }, Response::HTTP_CREATED);
    }

    #[Route('/follows/{id}', name: 'unfollow', requirements: ['id' => self::ID], methods: ['DELETE'])]
    public function unfollow(int $id, #[CurrentUser] User $user): Response
    {
        $follow = $this->follow($user, $id);
        if (null !== $follow) {
            $this->em->remove($follow);
            $this->em->flush();
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function follow(User $user, int $tmdbId): ?FollowedCelebrity
    {
        return $this->em->getRepository(FollowedCelebrity::class)->findOneBy(['user' => $user, 'tmdbId' => $tmdbId]);
    }

    /**
     * @param array{page: int, totalPages: int, results: list<array{id: int, name: string, profilePath: ?string, department: string, knownFor: list<string>}>} $page
     *
     * @return array{page: int, totalPages: int, results: list<array<string, mixed>>}
     */
    private function withFollowed(User $user, array $page): array
    {
        $ids = array_column($page['results'], 'id');
        $followed = [] === $ids ? [] : array_flip(array_map(
            static fn (FollowedCelebrity $f): int => $f->getTmdbId(),
            $this->em->getRepository(FollowedCelebrity::class)->findBy(['user' => $user, 'tmdbId' => $ids]),
        ));
        $page['results'] = array_map(static fn (array $card): array => [...$card, 'followed' => isset($followed[$card['id']])], $page['results']);

        return $page;
    }

    /** @param \Closure(): array<mixed> $call */
    private function call(User $user, \Closure $call, int $status = Response::HTTP_OK): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            return $this->json($call(), $status);
        } catch (TmdbException $e) {
            // Message du plugin TMDB, traduit dans son propre domaine.
            return new JsonResponse(['error' => $this->translator->exception($e, Tmdb::PLUGIN)], match ($e->kind) {
                TmdbException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
                TmdbException::NOT_FOUND => Response::HTTP_NOT_FOUND,
                TmdbException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        }
    }
}
