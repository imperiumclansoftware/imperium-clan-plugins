<?php

declare(strict_types=1);

namespace Plugin\Imperium\Openverse\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Openverse\Service\Openverse;
use Plugin\Imperium\Openverse\Service\OpenverseException;
use Plugin\Imperium\Openverse\Service\OpenverseThumbnails;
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
 * API REST du service, montée sous /api/ext/imperium.openverse, pour les interfaces des plugins. Réservée aux
 * membres connectés (règle par défaut de /api), limitée à 120 appels par minute et par membre.
 */
final class OpenverseController extends AbstractController
{
    use ApiErrors;

    public function __construct(
        private readonly Openverse $openverse,
        private readonly OpenverseThumbnails $thumbnails,
        #[Autowire(service: 'limiter.imperium_openverse_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return Openverse::PLUGIN;
    }

    /** Mention à afficher avec les résultats (conditions d'utilisation d'Openverse). */
    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->json([
            'attribution' => $this->trans('Images trouvées avec Openverse, qui ne les cautionne ni ne vérifie leurs licences : chaque image garde son auteur et sa licence.'),
        ]);
    }

    /** Photos : ?q=recherche&page=1 (20 par page, 12 pages au plus). */
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(#[CurrentUser] User $user, #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1): JsonResponse
    {
        if (!$this->consume($user)) {
            return $this->error('Trop de requêtes vers Openverse : réessayez plus tard.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            return $this->json($this->openverse->search($q, $page));
        } catch (OpenverseException $e) {
            return $this->error($e, self::httpStatus($e));
        }
    }

    /** Vignette d'une image servie par l'instance. */
    #[Route('/images/{id}/thumb', name: 'thumbnail', requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], methods: ['GET'])]
    public function thumbnail(string $id, #[CurrentUser] User $user): Response
    {
        if (!$this->consume($user)) {
            return $this->error('Trop de requêtes vers Openverse : réessayez plus tard.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $image = $this->thumbnails->get($id);
        } catch (OpenverseException $e) {
            return $this->error($e, self::httpStatus($e));
        }
        $response = new BinaryFileResponse($image['file'], headers: ['Content-Type' => $image['type'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(604800);
        $response->setImmutable();

        return $response;
    }

    private function consume(User $user): bool
    {
        return $this->limiter->create((string) $user->getId())->consume()->isAccepted();
    }

    private static function httpStatus(OpenverseException $e): int
    {
        return match ($e->kind) {
            OpenverseException::NOT_FOUND => Response::HTTP_NOT_FOUND,
            OpenverseException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
            OpenverseException::INVALID => Response::HTTP_BAD_REQUEST,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }
}
