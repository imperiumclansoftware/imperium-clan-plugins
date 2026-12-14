<?php

declare(strict_types=1);

namespace Plugin\Imperium\Wikipedia\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Wikipedia\Service\CommonsThumbnails;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
use Plugin\Imperium\Wikipedia\Service\WikipediaException;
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
 * API REST du service, montée sous /api/ext/imperium.wikipedia, pour les interfaces des plugins. Réservée aux
 * membres connectés (règle par défaut de /api), limitée à 120 appels par minute et par membre.
 */
final class WikipediaController extends AbstractController
{
    use ApiErrors;

    public function __construct(
        private readonly Wikipedia $wikipedia,
        private readonly CommonsThumbnails $thumbnails,
        #[Autowire(service: 'limiter.imperium_wikipedia_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return Wikipedia::PLUGIN;
    }

    /** Langue utilisée et mention des licences (à afficher avec les contenus). */
    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->json([
            'language' => $this->wikipedia->language(),
            'attribution' => $this->trans('Textes de Wikipedia sous licence CC BY-SA ; données de Wikidata sous licence CC0 ; images de Wikimedia Commons sous la licence indiquée pour chacune.'),
        ]);
    }

    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(#[CurrentUser] User $user, #[MapQueryParameter] string $q = '', #[MapQueryParameter] ?string $lang = null): JsonResponse
    {
        return $this->call($user, fn (): array => $this->wikipedia->search($q, 10, $lang));
    }

    #[Route('/summary', name: 'summary', methods: ['GET'])]
    public function summary(#[CurrentUser] User $user, #[MapQueryParameter] string $title = '', #[MapQueryParameter] ?string $lang = null): JsonResponse
    {
        return $this->call($user, fn (): array => $this->wikipedia->summary($title, $lang));
    }

    #[Route('/person/{id}', name: 'person', requirements: ['id' => 'Q[1-9]\d{0,11}'], methods: ['GET'])]
    public function person(string $id, #[CurrentUser] User $user, #[MapQueryParameter] ?string $lang = null): JsonResponse
    {
        return $this->call($user, fn (): array => $this->wikipedia->person($id, $lang));
    }

    /** Images de Commons : ?category=Nom ou ?q=recherche, page suivante avec ?next=… */
    #[Route('/commons', name: 'commons', methods: ['GET'])]
    public function commons(#[CurrentUser] User $user, #[MapQueryParameter] ?string $category = null, #[MapQueryParameter] ?string $q = null, #[MapQueryParameter] ?string $next = null): JsonResponse
    {
        return $this->call($user, fn (): array => null !== $category ? $this->wikipedia->commons('category', $category, 24, $next) : $this->wikipedia->commons('search', (string) $q, 24, $next));
    }

    /** Vignette d'un fichier de Commons servie par l'instance : /thumbnail/330?file=Nom.jpg */
    #[Route('/thumbnail/{width}', name: 'thumbnail', requirements: ['width' => '120|330|500|960|1280'], methods: ['GET'])]
    public function thumbnail(int $width, #[CurrentUser] User $user, #[MapQueryParameter] string $file = ''): Response
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes vers Wikipedia : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $image = $this->thumbnails->get($file, $width);
        } catch (WikipediaException $e) {
            return $this->error($e, self::httpStatus($e));
        }
        $response = new BinaryFileResponse($image['file'], headers: ['Content-Type' => $image['type'], 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(604800);
        $response->setImmutable();

        return $response;
    }

    /** @param \Closure(): array<mixed> $call */
    private function call(User $user, \Closure $call): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            return $this->error('Trop de requêtes vers Wikipedia : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            return $this->json($call());
        } catch (WikipediaException $e) {
            return $this->error($e, self::httpStatus($e));
        }
    }

    private static function httpStatus(WikipediaException $e): int
    {
        return match ($e->kind) {
            WikipediaException::NOT_FOUND => Response::HTTP_NOT_FOUND,
            WikipediaException::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
            WikipediaException::INVALID => Response::HTTP_BAD_REQUEST,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }
}
