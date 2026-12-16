<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Celebrities\Service\Statistics;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Statistiques des fiches pour les widgets du tableau de bord (lecture : tout membre connecté, comme les fiches).
 * `summary` : chiffres clés ; les autres : catégories et séries (voir Statistics).
 */
final class StatisticsController extends AbstractController
{
    use ApiErrors;

    public function __construct(
        private readonly Statistics $statistics,
        #[Autowire(service: 'limiter.imperium_celebrities_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return SheetController::PLUGIN;
    }

    #[Route('/celebrities/widget/stats/{stat}', name: 'widget_stats', requirements: ['stat' => 'summary|ages|genders|nationalities|heights|decades|months|occupations|departments|net-worth|credits|gallery|completeness'], methods: ['GET'])]
    public function show(#[CurrentUser] User $user, string $stat): JsonResponse
    {
        if (!$this->limiter->create((string) $user->getId())->consume(1)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->json($this->statistics->get($stat, new \DateTimeImmutable('today')));
    }
}
