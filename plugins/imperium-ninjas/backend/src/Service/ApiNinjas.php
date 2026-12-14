<?php

declare(strict_types=1);

namespace Plugin\Imperium\Ninjas\Service;

use App\Plugin\Settings\PluginSettingsReader;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client API Ninjas (https://api-ninjas.com) à injecter dans le backend des autres plugins :
 *
 *   public function __construct(private ApiNinjas $ninjas) {}
 *   $quote = $this->ninjas->quoteOfTheDay();
 *
 * Sélection « divertissement et lieux » utilisable avec l'offre gratuite (aucun paramètre réservé aux offres
 * payantes). Réponses : JSON d'API Ninjas décodé, en anglais ; un élément seul pour les API « du jour » ou au hasard.
 * Rien n'est mis en cache : l'offre gratuite interdit la conservation des réponses. Chaque appel consomme le quota
 * du compte (Quota). Erreurs : NinjasException. Ce plugin peut être désactivé : un plugin qui en dépend doit le
 * tolérer (class_exists / service optionnel).
 */
final readonly class ApiNinjas
{
    public const string PLUGIN = 'imperium.ninjas';
    public const string API = 'https://api.api-ninjas.com';
    private const int MAX_RESPONSE_BYTES = 1024 * 1024;

    public function __construct(
        private HttpClientInterface $client,
        private PluginSettingsReader $settings,
        private Quota $quota,
        private LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        $key = $this->settings->get(self::PLUGIN, 'apiKey');

        return \is_string($key) && '' !== $key;
    }

    /** @return array<string, mixed> champs : quote: string, author: string, work?: string, categories?: list<string> */
    public function quoteOfTheDay(): array
    {
        return $this->one('/v2/quoteoftheday');
    }

    /**
     * Citation au hasard, éventuellement de catégories données (toutes requises), ex. « wisdom,inspirational ».
     *
     * @return array<string, mixed> champs : quote: string, author: string, work?: string, categories?: list<string>
     */
    public function randomQuote(?string $categories = null): array
    {
        $params = [];
        if (null !== $categories && '' !== $categories) {
            $params['categories'] = self::match(strtolower($categories), '/^[a-z-]{2,30}(,[a-z-]{2,30}){0,4}$/');
        }

        return $this->one('/v2/randomquotes', $params);
    }

    /** @return array<string, mixed> champs : fact: string */
    public function factOfTheDay(): array
    {
        return $this->one('/v1/factoftheday');
    }

    /** @return array<string, mixed> champs : fact: string */
    public function fact(): array
    {
        return $this->one('/v1/facts');
    }

    /** @return array<string, mixed> champs : joke: string */
    public function jokeOfTheDay(): array
    {
        return $this->one('/v1/jokeoftheday');
    }

    /** @return array<string, mixed> champs : joke: string */
    public function joke(): array
    {
        return $this->one('/v1/jokes');
    }

    /** @return array<string, mixed> champs : title: string, question: string, answer: string */
    public function riddle(): array
    {
        return $this->one('/v1/riddles');
    }

    /** @return array<string, mixed> champs : advice: string */
    public function advice(): array
    {
        return $this->object('/v1/advice', []);
    }

    /** @return array<string, mixed> champs : category: string, question: string, answer: string */
    public function triviaOfTheDay(): array
    {
        return $this->one('/v1/triviaoftheday');
    }

    /** @return array<string, mixed> champs : category: string, question: string, answer: string */
    public function trivia(): array
    {
        return $this->one('/v1/trivia');
    }

    /**
     * Un événement survenu un jour comme aujourd'hui (offre gratuite : date du jour seulement).
     *
     * @return array<string, mixed> champs : year: int, month: int, day: int, event: string
     */
    public function dayInHistory(): array
    {
        return $this->one('/v1/dayinhistory');
    }

    /**
     * Jusqu'à 10 événements historiques : mots-clés et/ou date (année négative = av. J.-C.).
     *
     * @return list<array<string, mixed>> champs : year: string, month: string, day: string, event: string
     */
    public function historicalEvents(?string $text = null, ?int $year = null, ?int $month = null, ?int $day = null): array
    {
        $params = array_filter([
            'text' => null === $text ? null : self::text($text, 100),
            'year' => null === $year ? null : self::int($year, -5000, 2100),
            'month' => null === $month ? null : self::int($month, 1, 12),
            'day' => null === $day ? null : self::int($day, 1, 31),
        ], static fn (string|int|null $v): bool => null !== $v);
        if ([] === $params) {
            throw NinjasException::of(NinjasException::INVALID);
        }

        return self::listOf($this->request('/v1/historicalevents', $params));
    }

    /**
     * Célébrités dont le nom correspond (30 au plus, sans distinction de casse) : valeur nette (USD), taille (m),
     * date de naissance, nationalité (code ISO), métiers. Usage commercial réservé aux offres payantes d'API Ninjas.
     *
     * @return list<array<string, mixed>> champs : name, net_worth, gender, nationality, occupation (liste), height,
     *                                    birthday (AAAA-MM-JJ), age, is_alive
     */
    public function celebrity(string $name): array
    {
        return self::listOf($this->request('/v1/celebrity', ['name' => self::text($name, 100)]));
    }

    /**
     * Lieux correspondant à une ville (pays facultatif : nom ou code ISO), avec coordonnées et fuseau horaire.
     *
     * @return list<array<string, mixed>>
     */
    public function geocode(string $city, ?string $country = null): array
    {
        $params = ['city' => self::text($city, 100)];
        if (null !== $country && '' !== trim($country)) {
            $params['country'] = self::country($country);
        }

        return self::listOf($this->request('/v1/geocoding', $params));
    }

    /** @return list<array<string, mixed>> */
    public function reverseGeocode(float $lat, float $lon): array
    {
        return self::listOf($this->request('/v1/reversegeocoding', self::coordinates($lat, $lon)));
    }

    /**
     * Météo actuelle (°C, m/s, heures Unix) aux coordonnées données.
     *
     * @return array<string, mixed>
     */
    public function weather(float $lat, float $lon): array
    {
        return $this->object('/v1/weather', self::coordinates($lat, $lon));
    }

    /**
     * Prévisions sur 5 jours par pas de 3 heures (mêmes champs que weather(), plus timestamp).
     *
     * @return list<array<string, mixed>>
     */
    public function forecast(float $lat, float $lon): array
    {
        return self::listOf($this->request('/v1/weatherforecast', self::coordinates($lat, $lon)));
    }

    /**
     * Qualité de l'air : indice global (overall_aqi) et polluants (CO, NO2, O3, SO2, PM2.5, PM10).
     *
     * @return array<string, mixed>
     */
    public function airQuality(float $lat, float $lon): array
    {
        return $this->object('/v1/airquality', self::coordinates($lat, $lon));
    }

    /**
     * Taux de change (offre gratuite : taux quotidien).
     *
     * @return array<string, mixed> champs : currency_pair: string, exchange_rate: float, timestamp: int
     */
    public function exchangeRate(string $from, string $to): array
    {
        return $this->object('/v1/exchangerate', ['pair' => self::currency($from).'_'.self::currency($to)]);
    }

    /** @return array<string, mixed> champs : old_amount: float, old_currency: string, new_amount: float, new_currency: string, timestamp: int */
    public function convert(string $from, string $to, float $amount): array
    {
        if (!is_finite($amount) || $amount <= 0 || $amount > 1e12) {
            throw NinjasException::of(NinjasException::INVALID);
        }

        return $this->object('/v1/convertcurrency', ['have' => self::currency($from), 'want' => self::currency($to), 'amount' => (string) $amount]);
    }

    /**
     * Heure locale d'un fuseau IANA (ex. Europe/Paris), de coordonnées ou d'une ville.
     *
     * @return array<string, mixed>
     */
    public function worldTime(?string $timezone = null, ?float $lat = null, ?float $lon = null, ?string $city = null): array
    {
        $params = match (true) {
            null !== $timezone && '' !== $timezone => ['timezone' => self::match($timezone, '~^[A-Za-z]+(?:/[A-Za-z0-9_+-]+){0,2}$~')],
            null !== $lat && null !== $lon => self::coordinates($lat, $lon),
            null !== $city && '' !== trim($city) => ['city' => self::text($city, 100)],
            default => throw NinjasException::of(NinjasException::INVALID),
        };

        return $this->object('/v1/worldtime', $params);
    }

    /**
     * Jours fériés de l'année en cours d'un pays (code ISO ou nom anglais), éventuellement d'une subdivision (US-TX).
     *
     * @return list<array<string, mixed>>
     */
    public function publicHolidays(string $country, ?string $subdivision = null): array
    {
        $params = ['country' => self::country($country)];
        if (null !== $subdivision && '' !== $subdivision) {
            $params['subdivision'] = self::match(strtoupper($subdivision), '/^(?:[A-Z]{2}-)?[A-Z0-9]{1,3}$/');
        }

        return self::listOf($this->request('/v1/publicholidays', $params));
    }

    /**
     * Premier élément d'une réponse en liste (API « du jour » et au hasard).
     *
     * @param array<string, string|int> $params
     *
     * @return array<string, mixed>
     */
    private function one(string $path, array $params = []): array
    {
        $first = self::listOf($this->request($path, $params))[0] ?? null;

        return $first ?? throw NinjasException::of(NinjasException::NOT_FOUND);
    }

    /**
     * @param array<string, string|int> $params
     *
     * @return array<string, mixed>
     */
    private function object(string $path, array $params): array
    {
        $data = $this->request($path, $params);
        if (array_is_list($data)) {
            throw NinjasException::of(NinjasException::UNAVAILABLE);
        }

        return self::fields($data);
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function listOf(array $data): array
    {
        if (!array_is_list($data)) {
            throw NinjasException::of(NinjasException::UNAVAILABLE);
        }
        $items = [];
        foreach ($data as $item) {
            if (\is_array($item) && !array_is_list($item)) {
                $items[] = self::fields($item);
            }
        }

        return $items;
    }

    /**
     * Objet JSON décodé : clés texte seulement.
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function fields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            if (\is_string($key)) {
                $fields[$key] = $value;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, string|int> $params
     *
     * @return array<mixed>
     */
    private function request(string $path, array $params): array
    {
        $key = $this->settings->get(self::PLUGIN, 'apiKey');
        if (!\is_string($key) || '' === $key) {
            throw NinjasException::of(NinjasException::NOT_CONFIGURED);
        }
        if (!$this->quota->consume()) {
            throw NinjasException::of(NinjasException::QUOTA);
        }
        try {
            $response = $this->client->request('GET', self::API.$path, [
                'query' => $params,
                'headers' => ['X-Api-Key' => $key, 'Accept' => 'application/json'],
                'timeout' => 10,
                'max_duration' => 20,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                // Message d'API Ninjas (anglais) gardé dans le journal seulement, jamais la clé.
                $this->logger->warning('API Ninjas : réponse en erreur.', ['path' => $path, 'status' => $status, 'error' => mb_substr($response->getContent(false), 0, 300)]);
                throw NinjasException::of(match (true) {
                    401 === $status, 403 === $status => NinjasException::UNAUTHORIZED, 429 === $status => NinjasException::QUOTA, 400 === $status => NinjasException::INVALID, 404 === $status => NinjasException::NOT_FOUND, default => NinjasException::UNAVAILABLE,
                });
            }
            $body = $response->getContent();
            if (\strlen($body) > self::MAX_RESPONSE_BYTES) {
                throw NinjasException::of(NinjasException::UNAVAILABLE);
            }
            $data = json_decode($body, true, 32, \JSON_THROW_ON_ERROR);

            return \is_array($data) ? $data : throw NinjasException::of(NinjasException::UNAVAILABLE);
        } catch (HttpException|\JsonException $e) {
            $this->logger->warning('API Ninjas injoignable.', ['path' => $path, 'error' => $e->getMessage()]);
            throw NinjasException::of(NinjasException::UNAVAILABLE, $e);
        }
    }

    /** @return array{lat: string, lon: string} */
    private static function coordinates(float $lat, float $lon): array
    {
        if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            throw NinjasException::of(NinjasException::INVALID);
        }

        return ['lat' => (string) round($lat, 4), 'lon' => (string) round($lon, 4)];
    }

    private static function currency(string $code): string
    {
        return self::match(strtoupper(trim($code)), '/^[A-Z]{3}$/');
    }

    /** Code ISO (2 ou 3 lettres) ou nom anglais du pays. */
    private static function country(string $country): string
    {
        return self::match(trim($country), "/^[A-Za-z][A-Za-z .'-]{1,59}$/");
    }

    /** Texte libre court (lettres, chiffres, ponctuation simple). */
    private static function text(string $value, int $max): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return self::match($value, "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,'’()-]{0,".($max - 1).'}$/u');
    }

    private static function int(int $value, int $min, int $max): int
    {
        return $value >= $min && $value <= $max ? $value : throw NinjasException::of(NinjasException::INVALID);
    }

    private static function match(string $value, string $pattern): string
    {
        return 1 === preg_match($pattern, $value) ? $value : throw NinjasException::of(NinjasException::INVALID);
    }
}
