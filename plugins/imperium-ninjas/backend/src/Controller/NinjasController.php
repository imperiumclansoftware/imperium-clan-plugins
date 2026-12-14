<?php

declare(strict_types=1);

namespace Plugin\Imperium\Ninjas\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Ninjas\Service\ApiNinjas;
use Plugin\Imperium\Ninjas\Service\NinjasException;
use Plugin\Imperium\Ninjas\Service\Quota;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * API REST du service API Ninjas, montée sous /api/ext/imperium.ninjas, pour les interfaces des plugins (widgets).
 * Réservée aux membres connectés (règle par défaut de /api), 30 appels par membre et par 10 minutes, dans la limite
 * des quotas du compte. La clé d'API reste sur le serveur ; les réponses ne sont pas mises en cache (no-store).
 */
final class NinjasController extends AbstractController
{
    use ApiErrors;

    public function __construct(
        private readonly ApiNinjas $ninjas,
        private readonly Quota $quota,
        #[Autowire(service: 'limiter.imperium_ninjas_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return ApiNinjas::PLUGIN;
    }

    /** Service configuré ? Consommation du mois (n'interroge pas API Ninjas) et mention d'attribution. */
    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->noStore($this->json([
            'configured' => $this->ninjas->isConfigured(),
            'usage' => $this->quota->usage(),
            'attribution' => ['text' => $this->trans('Données fournies par API Ninjas'), 'url' => 'https://api-ninjas.com'],
        ]));
    }

    #[Route('/quotes/today', name: 'quote_today', methods: ['GET'])]
    public function quoteOfTheDay(#[CurrentUser] User $user): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->quoteOfTheDay());
    }

    #[Route('/quotes/random', name: 'quote_random', methods: ['GET'])]
    public function randomQuote(#[CurrentUser] User $user, #[MapQueryParameter] string $categories = ''): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->randomQuote($categories));
    }

    /** Fait, blague, devinette, conseil ou question de culture générale : « du jour » ou au hasard. */
    #[Route('/{kind}/{when}', name: 'daily', requirements: ['kind' => 'facts|jokes|riddles|advice|trivia|history', 'when' => 'today|random'], methods: ['GET'])]
    public function daily(string $kind, string $when, #[CurrentUser] User $user): JsonResponse
    {
        $today = 'today' === $when;

        return $this->call($user, fn (): array => match ($kind) {
            'facts' => $today ? $this->ninjas->factOfTheDay() : $this->ninjas->fact(),
            'jokes' => $today ? $this->ninjas->jokeOfTheDay() : $this->ninjas->joke(),
            'trivia' => $today ? $this->ninjas->triviaOfTheDay() : $this->ninjas->trivia(),
            // Pas de variante « du jour » côté API Ninjas : une au hasard ; l'histoire est toujours celle du jour.
            'riddles' => $this->ninjas->riddle(),
            'advice' => $this->ninjas->advice(),
            default => $this->ninjas->dayInHistory(),
        });
    }

    #[Route('/history/events', name: 'history_events', methods: ['GET'])]
    public function historicalEvents(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?string $text = null,
        #[MapQueryParameter] ?int $year = null,
        #[MapQueryParameter] ?int $month = null,
        #[MapQueryParameter] ?int $day = null,
    ): JsonResponse {
        return $this->call($user, fn (): array => $this->ninjas->historicalEvents($text, $year, $month, $day));
    }

    #[Route('/celebrities', name: 'celebrities', methods: ['GET'])]
    public function celebrities(#[CurrentUser] User $user, #[MapQueryParameter] string $name = ''): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->celebrity($name));
    }

    #[Route('/geocoding', name: 'geocoding', methods: ['GET'])]
    public function geocode(#[CurrentUser] User $user, #[MapQueryParameter] string $city = '', #[MapQueryParameter] string $country = ''): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->geocode($city, $country));
    }

    #[Route('/geocoding/reverse', name: 'reverse_geocoding', methods: ['GET'])]
    public function reverseGeocode(#[CurrentUser] User $user, #[MapQueryParameter] float $lat = \NAN, #[MapQueryParameter] float $lon = \NAN): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->reverseGeocode($lat, $lon));
    }

    #[Route('/weather', name: 'weather', methods: ['GET'])]
    public function weather(#[CurrentUser] User $user, #[MapQueryParameter] float $lat = \NAN, #[MapQueryParameter] float $lon = \NAN): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->weather($lat, $lon));
    }

    #[Route('/weather/forecast', name: 'forecast', methods: ['GET'])]
    public function forecast(#[CurrentUser] User $user, #[MapQueryParameter] float $lat = \NAN, #[MapQueryParameter] float $lon = \NAN): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->forecast($lat, $lon));
    }

    #[Route('/air-quality', name: 'air_quality', methods: ['GET'])]
    public function airQuality(#[CurrentUser] User $user, #[MapQueryParameter] float $lat = \NAN, #[MapQueryParameter] float $lon = \NAN): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->airQuality($lat, $lon));
    }

    #[Route('/exchange-rate', name: 'exchange_rate', methods: ['GET'])]
    public function exchangeRate(#[CurrentUser] User $user, #[MapQueryParameter] string $from = '', #[MapQueryParameter] string $to = ''): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->exchangeRate($from, $to));
    }

    #[Route('/convert', name: 'convert', methods: ['GET'])]
    public function convert(#[CurrentUser] User $user, #[MapQueryParameter] string $from = '', #[MapQueryParameter] string $to = '', #[MapQueryParameter] float $amount = 0.0): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->convert($from, $to, $amount));
    }

    #[Route('/world-time', name: 'world_time', methods: ['GET'])]
    public function worldTime(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?string $timezone = null,
        #[MapQueryParameter] ?float $lat = null,
        #[MapQueryParameter] ?float $lon = null,
        #[MapQueryParameter] ?string $city = null,
    ): JsonResponse {
        return $this->call($user, fn (): array => $this->ninjas->worldTime($timezone, $lat, $lon, $city));
    }

    #[Route('/public-holidays', name: 'public_holidays', methods: ['GET'])]
    public function publicHolidays(#[CurrentUser] User $user, #[MapQueryParameter] string $country = '', #[MapQueryParameter] string $subdivision = ''): JsonResponse
    {
        return $this->call($user, fn (): array => $this->ninjas->publicHolidays($country, $subdivision));
    }

    /** @param \Closure(): array<mixed> $call */
    private function call(User $user, \Closure $call): JsonResponse
    {
        if (!$this->limiter->create($user->getId()->toRfc4122())->consume()->isAccepted()) {
            return $this->noStore($this->error('Trop de requêtes vers API Ninjas : réessayez dans quelques minutes.', Response::HTTP_TOO_MANY_REQUESTS));
        }
        try {
            return $this->noStore($this->json($call()));
        } catch (NinjasException $e) {
            return $this->noStore($this->error($e, match ($e->kind) {
                NinjasException::NOT_CONFIGURED => Response::HTTP_SERVICE_UNAVAILABLE,
                NinjasException::INVALID => Response::HTTP_UNPROCESSABLE_ENTITY,
                NinjasException::NOT_FOUND => Response::HTTP_NOT_FOUND,
                NinjasException::QUOTA => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            }));
        }
    }

    /** Offre gratuite d'API Ninjas : pas de conservation des réponses, navigateur compris. */
    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
