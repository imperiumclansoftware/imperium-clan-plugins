<?php

declare(strict_types=1);

namespace Plugin\Imperium\Tmdb\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * API REST du service TMDB, montée sous /api/ext/imperium.tmdb, pour les interfaces des plugins
 * (client Angular TmdbClient du SDK). Réservée aux membres connectés (règle par défaut de /api), limitée à
 * 120 appels par minute et par membre ; le jeton TMDB reste sur le serveur.
 */
final class TmdbController extends AbstractController
{
    use ApiErrors;

    private const string ID = '[1-9]\d{0,8}';
    private const string NUMBER = '\d{1,4}';

    public function __construct(
        private readonly Tmdb $tmdb,
        private readonly TmdbImages $images,
        #[Autowire(service: 'limiter.imperium_tmdb_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return Tmdb::PLUGIN;
    }

    /** Service configuré ? (n'interroge pas TMDB) + mention obligatoire d'attribution. */
    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->json([
            'configured' => $this->tmdb->isConfigured(),
            'attribution' => $this->trans('Ce produit utilise l’API de TMDB sans être approuvé ni certifié par TMDB.'),
        ]);
    }

    #[Route('/configuration', name: 'configuration', methods: ['GET'])]
    public function configuration(#[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->configuration());
    }

    #[Route('/genres/{media}', name: 'genres', requirements: ['media' => 'movie|tv'], methods: ['GET'])]
    public function genres(string $media, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->genres($media));
    }

    #[Route('/search/{media}', name: 'search', requirements: ['media' => 'movie|tv|person'], methods: ['GET'])]
    public function search(string $media, #[CurrentUser] User $user, #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1, #[MapQueryParameter] ?int $year = null): JsonResponse
    {
        if ('' === trim($q)) {
            return $this->error('Texte à rechercher manquant.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->call($user, fn (): array => $this->tmdb->search($media, $q, $page, $year));
    }

    #[Route('/trending/{media}/{window}', name: 'trending', requirements: ['media' => 'all|movie|tv|person', 'window' => 'day|week'], methods: ['GET'])]
    public function trending(string $media, string $window, #[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->trending($media, $window, $page));
    }

    #[Route('/movies/{list}', name: 'movies', requirements: ['list' => 'popular|now_playing|upcoming|top_rated'], methods: ['GET'])]
    public function movies(string $list, #[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->movies($list, $page));
    }

    #[Route('/tv-shows/{list}', name: 'tv_shows', requirements: ['list' => 'popular|airing_today|on_the_air|top_rated'], methods: ['GET'])]
    public function tvShows(string $list, #[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->tvShows($list, $page));
    }

    #[Route('/people/popular', name: 'popular_people', methods: ['GET'])]
    public function popularPeople(#[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->popularPeople($page));
    }

    #[Route('/movie/{id}', name: 'movie', requirements: ['id' => self::ID], methods: ['GET'])]
    public function movie(int $id, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->movie($id));
    }

    #[Route('/tv/{id}', name: 'tv', requirements: ['id' => self::ID], methods: ['GET'])]
    public function tv(int $id, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->tv($id));
    }

    #[Route('/tv/{id}/season/{season}', name: 'season', requirements: ['id' => self::ID, 'season' => self::NUMBER], methods: ['GET'])]
    public function season(int $id, int $season, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->season($id, $season));
    }

    #[Route('/tv/{id}/season/{season}/episode/{episode}', name: 'episode', requirements: ['id' => self::ID, 'season' => self::NUMBER, 'episode' => self::NUMBER], methods: ['GET'])]
    public function episode(int $id, int $season, int $episode, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->episode($id, $season, $episode));
    }

    #[Route('/person/{id}', name: 'person', requirements: ['id' => self::ID], methods: ['GET'])]
    public function person(int $id, #[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->tmdb->person($id));
    }

    /** Image TMDB servie par l'instance : /images/w342/abc123.jpg (chemin `poster_path` des réponses). */
    #[Route('/images/{size}/{file}', name: 'image', requirements: ['size' => '[a-z0-9]{2,8}', 'file' => '[A-Za-z0-9]{6,64}\.(?:jpg|png)'], methods: ['GET'])]
    public function image(string $size, string $file): Response
    {
        try {
            $image = $this->images->get($size, $file);
        } catch (TmdbException $e) {
            return $this->error($e, TmdbException::NOT_FOUND === $e->kind ? Response::HTTP_NOT_FOUND : Response::HTTP_BAD_GATEWAY);
        }
        $response = new BinaryFileResponse($image['file'], headers: ['Content-Type' => $image['type'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate(); // derrière l'authentification de l'instance
        $response->setMaxAge(604800);
        $response->setImmutable();

        return $response;
    }

    /** @param \Closure(): array<mixed> $call */
    private function call(User $user, \Closure $call): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes vers TMDB : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            return $this->json($call());
        } catch (TmdbException $e) {
            return $this->error($e, match ($e->kind) {
                TmdbException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
                TmdbException::NOT_FOUND => Response::HTTP_NOT_FOUND,
                TmdbException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        }
    }
}
