<?php

declare(strict_types=1);

namespace Plugin\Imperium\Immich\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Immich\Service\ImmichException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API REST du service, montée sous /api/ext/imperium.immich. Tout, sauf l'état, exige le droit
 * `imperium.immich.browse` : la clé d'API ouvre la photothèque de son propriétaire.
 */
final class ImmichController extends AbstractController
{
    use ApiErrors;

    private const string ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(
        private readonly Immich $immich,
        #[Autowire(service: 'limiter.imperium_immich_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return Immich::PLUGIN;
    }

    /** Configuré ? Le membre peut-il parcourir ? (n'interroge pas Immich) */
    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->json(['configured' => $this->immich->isConfigured(), 'canBrowse' => $this->isGranted(Immich::PERMISSION)]);
    }

    /** Test de connexion (serveur joignable, clé acceptée) et version d'Immich. */
    #[Route('/about', name: 'about', methods: ['GET'])]
    #[IsGranted(Immich::PERMISSION)]
    public function about(#[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->immich->about());
    }

    #[Route('/albums', name: 'albums', methods: ['GET'])]
    #[IsGranted(Immich::PERMISSION)]
    public function albums(#[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->immich->albums());
    }

    #[Route('/people', name: 'people', methods: ['GET'])]
    #[IsGranted(Immich::PERMISSION)]
    public function people(#[CurrentUser] User $user, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return $this->call($user, fn (): array => $this->immich->people($page));
    }

    /** Photos : ?album={id} ou ?person={id}, page suivante avec ?next=… */
    #[Route('/assets', name: 'assets', methods: ['GET'])]
    #[IsGranted(Immich::PERMISSION)]
    public function assets(#[CurrentUser] User $user, #[MapQueryParameter] ?string $album = null, #[MapQueryParameter] ?string $person = null, #[MapQueryParameter] ?string $next = null): JsonResponse
    {
        return $this->call($user, fn (): array => null !== $album ? $this->immich->assets('album', $album, $next) : $this->immich->assets('person', (string) $person, $next));
    }

    /** Vignette d'une photo (thumbnail, preview) ou d'une personne (person), relayée par l'instance. */
    #[Route('/thumbnail/{size}/{id}', name: 'thumbnail', requirements: ['size' => 'thumbnail|preview|person', 'id' => self::ID], methods: ['GET'])]
    #[IsGranted(Immich::PERMISSION)]
    public function thumbnail(string $size, string $id, #[CurrentUser] User $user): Response
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $image = $this->immich->thumbnail($id, $size);
        } catch (ImmichException $e) {
            return $this->error($e, self::httpStatus($e));
        }
        $response = new Response($image['content'], Response::HTTP_OK, ['Content-Type' => $image['mime'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    /** @param \Closure(): array<mixed> $call */
    private function call(User $user, \Closure $call): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            return $this->json($call());
        } catch (ImmichException $e) {
            return $this->error($e, self::httpStatus($e));
        }
    }

    private static function httpStatus(ImmichException $e): int
    {
        return match ($e->kind) {
            ImmichException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
            ImmichException::NOT_FOUND => Response::HTTP_NOT_FOUND,
            ImmichException::INVALID, ImmichException::UNSUPPORTED => Response::HTTP_BAD_REQUEST,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }
}
