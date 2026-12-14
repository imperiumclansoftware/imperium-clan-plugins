<?php

declare(strict_types=1);

namespace Plugin\Imperium\Wikipedia\Service;

use App\I18n\Translator;
use App\Plugin\CoreVersion;
use App\Plugin\Settings\PluginSettingsReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client Wikipedia / Wikidata / Wikimedia Commons à injecter dans le backend des autres plugins :
 *
 *   public function __construct(private ?Wikipedia $wikipedia = null) {}   // null si le plugin n'est pas actif
 *   $person = $this->wikipedia->person('Q42');
 *
 * Réponses normalisées (tableaux), mises en cache, dans la langue réglée ou celle du membre (repli : anglais).
 * Erreurs : WikipediaException (introuvable, quota, indisponible, requête invalide).
 */
final readonly class Wikipedia
{
    /** Largeurs de vignettes standard de Wikimedia (https://w.wiki/GHai). */
    public const array THUMBNAIL_STEPS = [20, 40, 60, 120, 250, 330, 500, 960, 1280, 1920, 3840];
    public const string PLUGIN = 'imperium.wikipedia';
    private const string WIKIDATA = 'https://www.wikidata.org/w/api.php';
    private const string COMMONS = 'https://commons.wikimedia.org/w/api.php';
    private const int MAX_RESPONSE_BYTES = 4 * 1024 * 1024;
    private const int SEARCH_TTL = 1800;
    public const string QID_PATTERN = '/^Q[1-9]\d{0,11}$/';
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Réseaux sociaux : propriété Wikidata → [plateforme, modèle d'URL]. */
    public const array SOCIAL_PROPERTIES = [
        'P2003' => ['instagram', 'https://www.instagram.com/%s/'],
        'P2002' => ['x', 'https://x.com/%s'],
        'P2013' => ['facebook', 'https://www.facebook.com/%s'],
        'P7085' => ['tiktok', 'https://www.tiktok.com/@%s'],
        'P2397' => ['youtube', 'https://www.youtube.com/channel/%s'],
        'P11892' => ['threads', 'https://www.threads.net/@%s'],
        'P12361' => ['bluesky', 'https://bsky.app/profile/%s'],
        'P6634' => ['linkedin', 'https://www.linkedin.com/in/%s/'],
    ];

    /** Identifiants externes : propriété Wikidata → nom. */
    public const array IDENTIFIER_PROPERTIES = [
        'P345' => 'imdb', 'P4985' => 'tmdb', 'P1902' => 'spotify', 'P434' => 'musicbrainz', 'P2850' => 'appleMusic',
    ];

    public function __construct(
        private HttpClientInterface $client,
        private PluginSettingsReader $settings,
        private Translator $translator,
        private CacheInterface $cache,
        #[Autowire(service: 'limiter.imperium_wikipedia_outbound')] private RateLimiterFactoryInterface $outbound,
        private LoggerInterface $logger,
    ) {
    }

    /** Langue utilisée : réglage du plugin, sinon langue du membre (code de langue Wikipedia). */
    public function language(): string
    {
        $setting = $this->settings->get(self::PLUGIN, 'language');
        $language = \is_string($setting) && '' !== trim($setting) ? $setting : $this->translator->locale();
        $language = strtolower(explode('-', str_replace('_', '-', trim($language)))[0]);

        return 1 === preg_match('/^[a-z]{2,3}$/', $language) ? $language : 'en';
    }

    /**
     * Recherche d'articles.
     *
     * @return list<array{title: string, description: ?string, wikidataId: ?string, image: ?string}>
     */
    public function search(string $query, int $limit = 10, ?string $language = null): array
    {
        $query = self::text($query, 200);
        $language = $this->lang($language);
        $data = $this->get('https://'.$language.'.wikipedia.org/w/api.php', [
            'action' => 'query', 'generator' => 'search', 'gsrsearch' => $query, 'gsrnamespace' => 0, 'gsrlimit' => max(1, min($limit, 20)),
            'prop' => 'pageprops|description|pageimages', 'ppprop' => 'wikibase_item', 'piprop' => 'name',
        ], self::SEARCH_TTL);
        $pages = self::at($data, 'query', 'pages') ?? [];
        if (!\is_array($pages)) {
            return [];
        }
        usort($pages, static fn (mixed $a, mixed $b): int => self::index($a) <=> self::index($b));
        $results = [];
        foreach ($pages as $page) {
            if (!\is_array($page) || !\is_string($page['title'] ?? null)) {
                continue;
            }
            $qid = self::at($page, 'pageprops', 'wikibase_item');
            $results[] = [
                'title' => $page['title'],
                'description' => \is_string($page['description'] ?? null) ? $page['description'] : null,
                'wikidataId' => \is_string($qid) && 1 === preg_match(self::QID_PATTERN, $qid) ? $qid : null,
                'image' => \is_string($page['pageimage'] ?? null) ? $page['pageimage'] : null,
            ];
        }

        return $results;
    }

    /**
     * Résumé d'un article (introduction en texte brut).
     *
     * @return array{title: string, description: ?string, extract: string, wikidataId: ?string, url: ?string, image: ?string, language: string}
     */
    public function summary(string $title, ?string $language = null): array
    {
        $language = $this->lang($language);
        $title = str_replace(' ', '_', self::text($title, 300));
        $data = $this->get('https://'.$language.'.wikipedia.org/api/rest_v1/page/summary/'.rawurlencode($title), [], $this->ttl());
        if (!\is_string($data['title'] ?? null) || 'disambiguation' === ($data['type'] ?? null) && !\is_string($data['extract'] ?? null)) {
            throw WikipediaException::of(WikipediaException::NOT_FOUND);
        }
        $qid = $data['wikibase_item'] ?? null;
        $url = self::at($data, 'content_urls', 'desktop', 'page');
        $image = self::at($data, 'originalimage', 'source');

        return [
            'title' => $data['title'],
            'description' => \is_string($data['description'] ?? null) ? $data['description'] : null,
            'extract' => \is_string($data['extract'] ?? null) ? $data['extract'] : '',
            'wikidataId' => \is_string($qid) && 1 === preg_match(self::QID_PATTERN, $qid) ? $qid : null,
            'url' => \is_string($url) && str_starts_with($url, 'https://'.$language.'.wikipedia.org/') ? $url : null,
            'image' => \is_string($image) ? self::fileFromUrl($image) : null,
            'language' => $language,
        ];
    }

    /**
     * Fiche Wikidata d'une personne, normalisée : dates, lieux, métiers, taille, identifiants, réseaux sociaux,
     * image et catégorie Commons, article Wikipedia (langue demandée, sinon anglais).
     *
     * @return array{id: string, label: ?string, description: ?string, birthName: ?string, birthDate: ?string, deathDate: ?string, gender: ?string, birthPlace: ?string, citizenship: list<string>, occupations: list<string>, heightCm: ?int, website: ?string, image: ?string, commonsCategory: ?string, identifiers: array<string, string>, socials: list<array{platform: string, handle: string, url: string}>, wikipedia: ?array{language: string, title: string, url: string}}
     */
    public function person(string $qid, ?string $language = null): array
    {
        if (1 !== preg_match(self::QID_PATTERN, $qid)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }
        $language = $this->lang($language);
        $data = $this->get(self::WIKIDATA, [
            'action' => 'wbgetentities', 'ids' => $qid, 'props' => 'labels|descriptions|claims|sitelinks/urls',
            'languages' => $language.'|en', 'sitefilter' => $language.'wiki|enwiki',
        ], $this->ttl());
        $entity = self::at($data, 'entities', $qid);
        if (!\is_array($entity) || isset($entity['missing'])) {
            throw WikipediaException::of(WikipediaException::NOT_FOUND);
        }
        $claims = \is_array($entity['claims'] ?? null) ? $entity['claims'] : [];

        $items = [];
        foreach (['P19', 'P27', 'P106', 'P21'] as $property) {
            foreach (self::values($claims, $property) as $value) {
                if (\is_array($value) && \is_string($value['id'] ?? null) && 1 === preg_match(self::QID_PATTERN, $value['id'])) {
                    $items[$value['id']] = true;
                }
            }
        }
        $labels = $this->labels(\array_slice(array_keys($items), 0, 50), $language);
        $labelsOf = static function (string $property) use ($claims, $labels): array {
            $result = [];
            foreach (self::values($claims, $property) as $value) {
                $id = \is_array($value) ? ($value['id'] ?? null) : null;
                if (\is_string($id) && isset($labels[$id]) && !\in_array($labels[$id], $result, true)) {
                    $result[] = $labels[$id];
                }
            }

            return $result;
        };

        $socials = [];
        foreach (self::SOCIAL_PROPERTIES as $property => [$platform, $pattern]) {
            foreach (self::values($claims, $property) as $handle) {
                if (\is_string($handle) && 1 === preg_match('/^[A-Za-z0-9._@:-]{1,100}$/', $handle)) {
                    $handle = ltrim($handle, '@');
                    $socials[] = ['platform' => $platform, 'handle' => $handle, 'url' => \sprintf($pattern, rawurlencode($handle))];
                    break; // valeur préférée seulement
                }
            }
        }
        $identifiers = [];
        foreach (self::IDENTIFIER_PROPERTIES as $property => $name) {
            $value = self::values($claims, $property)[0] ?? null;
            if (\is_string($value) && 1 === preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $value)) {
                $identifiers[$name] = $value;
            }
        }

        $gender = self::at(self::values($claims, 'P21'), 0, 'id');
        $website = self::values($claims, 'P856')[0] ?? null;
        $image = self::values($claims, 'P18')[0] ?? null;
        $category = self::values($claims, 'P373')[0] ?? null;
        $birthName = self::at(self::values($claims, 'P1477'), 0, 'text');
        $sitelinks = \is_array($entity['sitelinks'] ?? null) ? $entity['sitelinks'] : [];
        $wikipedia = null;
        foreach ([$language, 'en'] as $lang) {
            $link = $sitelinks[$lang.'wiki'] ?? null;
            if (\is_array($link) && \is_string($link['title'] ?? null) && \is_string($link['url'] ?? null) && str_starts_with($link['url'], 'https://'.$lang.'.wikipedia.org/')) {
                $wikipedia = ['language' => $lang, 'title' => $link['title'], 'url' => $link['url']];
                break;
            }
        }

        return [
            'id' => $qid,
            'label' => self::localized($entity['labels'] ?? null, $language),
            'description' => self::localized($entity['descriptions'] ?? null, $language),
            'birthName' => \is_string($birthName) ? mb_substr($birthName, 0, 200) : null,
            'birthDate' => self::date(self::values($claims, 'P569')[0] ?? null),
            'deathDate' => self::date(self::values($claims, 'P570')[0] ?? null),
            'gender' => match ($gender) {
                'Q6581097', 'Q2449503' => 'male', 'Q6581072', 'Q1052281' => 'female', null => null, default => 'other',
            },
            'birthPlace' => $labelsOf('P19')[0] ?? null,
            'citizenship' => $labelsOf('P27'),
            'occupations' => \array_slice($labelsOf('P106'), 0, 12),
            'heightCm' => self::height(self::values($claims, 'P2048')[0] ?? null),
            'website' => \is_string($website) && 1 === preg_match('~^https?://[^\s<>"]{3,500}$~', $website) ? $website : null,
            'image' => \is_string($image) ? $image : null,
            'commonsCategory' => \is_string($category) ? $category : null,
            'identifiers' => $identifiers,
            'socials' => $socials,
            'wikipedia' => $wikipedia,
        ];
    }

    /**
     * Élément Wikidata portant un identifiant externe (ex. P4985 = identifiant de personne TMDB, P345 = IMDb).
     */
    public function findByIdentifier(string $property, string $value): ?string
    {
        if (!\in_array($property, array_keys(self::IDENTIFIER_PROPERTIES), true) || 1 !== preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $value)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }
        $data = $this->get(self::WIKIDATA, ['action' => 'query', 'list' => 'search', 'srsearch' => 'haswbstatement:'.$property.'='.$value, 'srlimit' => 1], $this->ttl());
        $title = self::at($data, 'query', 'search', 0, 'title');

        return \is_string($title) && 1 === preg_match(self::QID_PATTERN, $title) ? $title : null;
    }

    /**
     * Images de Commons : fichiers d'une catégorie (`category`) ou recherche plein texte (`search`), page par page.
     * Seuls les JPEG, PNG et WebP sont gardés.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function commons(string $mode, string $value, int $limit = 24, ?string $next = null): array
    {
        $value = self::text($value, 250);
        $limit = max(1, min($limit, 50));
        $continue = self::decodeNext($next);
        $params = match ($mode) {
            'category' => ['generator' => 'categorymembers', 'gcmtitle' => 'Category:'.preg_replace('/^Category:/i', '', $value), 'gcmtype' => 'file', 'gcmlimit' => $limit],
            'search' => ['generator' => 'search', 'gsrsearch' => $value.' filetype:bitmap', 'gsrnamespace' => 6, 'gsrlimit' => $limit],
            default => throw WikipediaException::of(WikipediaException::INVALID),
        };
        $data = $this->get(self::COMMONS, [
            'action' => 'query', ...$params, ...$continue,
            'prop' => 'imageinfo', 'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => 330,
            'iiextmetadatafilter' => 'Artist|LicenseShortName|LicenseUrl|Credit|ImageDescription|DateTimeOriginal',
        ], self::SEARCH_TTL);

        $pages = self::at($data, 'query', 'pages');
        $pages = \is_array($pages) ? $pages : [];
        usort($pages, static fn (mixed $a, mixed $b): int => self::index($a) <=> self::index($b));
        $items = [];
        foreach ($pages as $page) {
            $item = \is_array($page) ? self::imageItem($page) : null;
            if (null !== $item) {
                $items[] = $item;
            }
        }
        $more = $data['continue'] ?? null;

        return ['items' => $items, 'next' => \is_array($more) ? self::encodeNext($more) : null];
    }

    /**
     * Informations d'un fichier de Commons (auteur, licence, tailles) et URL d'une version de $width pixels au plus.
     *
     * @return array<string, mixed> champs de commons() + `downloadUrl`
     */
    public function file(string $file, int $width = 1920): array
    {
        $title = 'File:'.self::fileName($file);
        $data = $this->get(self::COMMONS, [
            'action' => 'query', 'titles' => $title, 'prop' => 'imageinfo', 'iiprop' => 'url|size|mime|extmetadata',
            'iiurlwidth' => self::step($width),
            'iiextmetadatafilter' => 'Artist|LicenseShortName|LicenseUrl|Credit|ImageDescription|DateTimeOriginal',
        ], $this->ttl());
        $page = self::at($data, 'query', 'pages', 0);
        $item = \is_array($page) ? self::imageItem($page) : null;
        $info = self::at($page, 'imageinfo', 0);
        if (null === $item || !\is_array($info)) {
            $this->logger->info('Commons : fichier introuvable ou type non pris en charge.', ['file' => $title, 'mime' => \is_array($info) ? ($info['mime'] ?? null) : null]);

            throw WikipediaException::of(WikipediaException::NOT_FOUND);
        }
        // Version réduite si l'original est plus large que demandé (thumburl), sinon l'original.
        $url = (\is_int($info['width'] ?? null) && $info['width'] > $width && \is_string($info['thumburl'] ?? null)) ? $info['thumburl'] : ($info['url'] ?? null);
        if (!\is_string($url) || !self::isUploadUrl($url)) {
            $this->logger->notice('Commons : adresse de fichier inattendue.', ['file' => $title, 'url' => \is_string($url) ? mb_substr($url, 0, 300) : null]);

            throw WikipediaException::of(WikipediaException::NOT_FOUND);
        }

        return [...$item, 'downloadUrl' => $url];
    }

    /**
     * Télécharge une image de Commons (version de $width pixels au plus) pour la copier dans un autre plugin.
     *
     * @return array{content: string, mime: string, info: array<string, mixed>}
     */
    public function download(string $file, int $width = 1920, int $maxBytes = 25 * 1024 * 1024): array
    {
        $info = $this->file($file, $width);
        $url = $info['downloadUrl'];
        \assert(\is_string($url));
        try {
            $content = $this->fetchImage($url, $maxBytes);
        } catch (WikipediaException $e) {
            // Original plus petit que demandé et refusé (Wikimedia limite fortement les originaux aux clients automatisés) :
            // la plus grande vignette standard en dessous de sa largeur, servie par thumb.wikimedia.org.
            $original = $info['width'] ?? null;
            $smaller = \is_int($original) ? array_filter(self::THUMBNAIL_STEPS, static fn (int $s): bool => $s < $original) : [];
            $step = [] === $smaller ? 0 : max($smaller);
            if (WikipediaException::RATE_LIMITED !== $e->kind || $step < 250) {
                throw $e;
            }
            $info = $this->file($file, $step);
            $url = $info['downloadUrl'];
            \assert(\is_string($url));
            $content = $this->fetchImage($url, $maxBytes);
        }

        return ['content' => $content['content'], 'mime' => $content['mime'], 'info' => $info];
    }

    /**
     * Image d'upload.wikimedia.org ou de thumb.wikimedia.org (original ou vignette), vérifiée : type réel JPEG / PNG / WebP, taille plafonnée.
     *
     * @return array{content: string, mime: string}
     */
    public function fetchImage(string $url, int $maxBytes = 25 * 1024 * 1024): array
    {
        if (!self::isUploadUrl($url)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }
        $this->throttle();
        try {
            $response = $this->client->request('GET', $url, ['headers' => ['User-Agent' => $this->userAgent()], 'timeout' => 15, 'max_duration' => 60, 'max_redirects' => 0]);
            if (200 !== $response->getStatusCode()) {
                $this->logger->notice('Image Wikimedia refusée.', ['url' => $url, 'status' => $response->getStatusCode()]);
            }
            if (404 === $response->getStatusCode()) {
                throw WikipediaException::of(WikipediaException::NOT_FOUND);
            }
            if (429 === $response->getStatusCode()) {
                throw WikipediaException::of(WikipediaException::RATE_LIMITED);
            }
            if (200 !== $response->getStatusCode()) {
                throw WikipediaException::of(WikipediaException::UNAVAILABLE);
            }
            $length = (int) ($response->getHeaders()['content-length'][0] ?? 0);
            if ($length > $maxBytes) {
                throw WikipediaException::of(WikipediaException::INVALID);
            }
            $content = $response->getContent();
        } catch (HttpException $e) {
            $this->logger->warning('Image Wikimedia injoignable.', ['url' => $url, 'error' => $e->getMessage()]);
            throw WikipediaException::of(WikipediaException::UNAVAILABLE, $e);
        }
        $mime = self::sniff($content);
        if (\strlen($content) > $maxBytes || null === $mime) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }

        return ['content' => $content, 'mime' => $mime];
    }

    /**
     * Largeur de vignette admise par Wikimedia : la marche standard égale ou supérieure (au plus 3840). Les autres
     * largeurs sont refusées (400 / 429) aux clients qui ne sont pas des navigateurs.
     */
    public static function step(int $width): int
    {
        foreach (self::THUMBNAIL_STEPS as $step) {
            if ($width <= $step) {
                return $step;
            }
        }

        return self::THUMBNAIL_STEPS[\count(self::THUMBNAIL_STEPS) - 1];
    }

    /** Type réel d'une image d'après ses premiers octets (JPEG, PNG, WebP), null sinon. */
    public static function sniff(string $content): ?string
    {
        return match (true) {
            str_starts_with($content, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($content, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($content, 'RIFF') && 'WEBP' === substr($content, 8, 4) => 'image/webp',
            default => null,
        };
    }

    /** Nom de fichier Commons valide (sans « File: »), sinon exception. */
    public static function fileName(string $file): string
    {
        $file = trim(str_replace('_', ' ', preg_replace('/^(?:File|Fichier|Image):/i', '', $file) ?? ''));
        if ('' === $file || mb_strlen($file) > 240 || 1 === preg_match('~[/\\\\#<>\[\]|{}\x00-\x1F]~', $file) || 1 !== preg_match('/\.(jpe?g|png|webp)$/i', $file)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }

        return $file;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> libellés des éléments, dans la langue demandée ou en anglais
     */
    private function labels(array $ids, string $language): array
    {
        if ([] === $ids) {
            return [];
        }
        $data = $this->get(self::WIKIDATA, ['action' => 'wbgetentities', 'ids' => implode('|', $ids), 'props' => 'labels', 'languages' => $language.'|en'], $this->ttl());
        $labels = [];
        foreach (\is_array($data['entities'] ?? null) ? $data['entities'] : [] as $id => $entity) {
            $label = \is_array($entity) ? self::localized($entity['labels'] ?? null, $language) : null;
            if (null !== $label) {
                $labels[(string) $id] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param array<mixed> $page
     *
     * @return array<string, mixed>|null fichier image de Commons, champs utiles et nettoyés
     */
    private static function imageItem(array $page): ?array
    {
        $info = self::at($page, 'imageinfo', 0);
        $title = $page['title'] ?? null;
        if (!\is_array($info) || !\is_string($title) || !\in_array($info['mime'] ?? null, self::IMAGE_TYPES, true)) {
            return null;
        }
        $meta = \is_array($info['extmetadata'] ?? null) ? $info['extmetadata'] : [];
        $field = static function (string $name, int $max) use ($meta): ?string {
            $value = self::at($meta, $name, 'value');
            if (!\is_string($value)) {
                return null;
            }
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')) ?? '');

            return '' === $text ? null : mb_substr($text, 0, $max);
        };
        $licenseUrl = $field('LicenseUrl', 300);
        $page = \is_string($info['descriptionurl'] ?? null) && str_starts_with($info['descriptionurl'], 'https://commons.wikimedia.org/') ? $info['descriptionurl'] : null;

        return [
            'file' => (string) preg_replace('/^File:/', '', $title),
            'width' => \is_int($info['width'] ?? null) ? $info['width'] : null,
            'height' => \is_int($info['height'] ?? null) ? $info['height'] : null,
            'size' => \is_int($info['size'] ?? null) ? $info['size'] : null,
            'mime' => $info['mime'],
            'author' => $field('Artist', 200),
            'credit' => $field('Credit', 300),
            'license' => $field('LicenseShortName', 80),
            'licenseUrl' => null !== $licenseUrl && 1 === preg_match('~^https?://~', $licenseUrl) ? $licenseUrl : null,
            'description' => $field('ImageDescription', 500),
            'date' => $field('DateTimeOriginal', 40),
            'pageUrl' => $page,
        ];
    }

    /**
     * @param array<mixed> $claims
     *
     * @return list<mixed> valeurs d'une propriété Wikidata (rang « déprécié » exclu, « préféré » d'abord)
     */
    private static function values(array $claims, string $property): array
    {
        $statements = \is_array($claims[$property] ?? null) ? $claims[$property] : [];
        usort($statements, static fn (mixed $a, mixed $b): int => (\is_array($b) && 'preferred' === ($b['rank'] ?? null) ? 1 : 0) <=> (\is_array($a) && 'preferred' === ($a['rank'] ?? null) ? 1 : 0));
        $values = [];
        foreach ($statements as $statement) {
            if (!\is_array($statement) || 'deprecated' === ($statement['rank'] ?? null)) {
                continue;
            }
            $value = self::at($statement, 'mainsnak', 'datavalue', 'value');
            if (null !== $value) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /** Valeur imbriquée d'une réponse JSON (null si un niveau manque ou n'est pas un tableau). */
    private static function at(mixed $data, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** Rang d'une page dans les résultats d'un générateur (clé « index »). */
    private static function index(mixed $page): int
    {
        $index = \is_array($page) ? ($page['index'] ?? 0) : 0;

        return \is_int($index) ? $index : 0;
    }

    private static function localized(mixed $values, string $language): ?string
    {
        if (!\is_array($values)) {
            return null;
        }
        foreach ([$language, 'en'] as $lang) {
            $value = self::at($values, $lang, 'value');
            if (\is_string($value) && '' !== $value) {
                return mb_substr($value, 0, 300);
            }
        }

        return null;
    }

    /** Date Wikidata (« +1964-09-02T00:00:00Z », précision 9 = année, 10 = mois, 11 = jour) → AAAA, AAAA-MM ou AAAA-MM-JJ. */
    private static function date(mixed $value): ?string
    {
        if (!\is_array($value) || !\is_string($value['time'] ?? null) || 1 !== preg_match('/^\+(\d{4})-(\d{2})-(\d{2})T/', $value['time'], $m)) {
            return null;
        }
        $precision = \is_int($value['precision'] ?? null) ? $value['precision'] : 11;

        return match (true) {
            $precision >= 11 && '00' !== $m[3] => $m[1].'-'.$m[2].'-'.$m[3],
            $precision >= 10 && '00' !== $m[2] => $m[1].'-'.$m[2],
            $precision >= 9 => $m[1],
            default => null,
        };
    }

    /** Taille Wikidata (mètres Q11573 ou centimètres Q174728) → centimètres. */
    private static function height(mixed $value): ?int
    {
        if (!\is_array($value) || !\is_string($value['amount'] ?? null) || !\is_string($value['unit'] ?? null)) {
            return null;
        }
        $amount = (float) $value['amount'];
        $cm = match (true) {
            str_ends_with($value['unit'], '/Q11573') => $amount * 100,
            str_ends_with($value['unit'], '/Q174728') => $amount,
            default => null,
        };

        return null !== $cm && $cm > 40 && $cm < 280 ? (int) round($cm) : null;
    }

    private static function fileFromUrl(string $url): ?string
    {
        if (!self::isUploadUrl($url)) {
            return null;
        }
        $path = explode('/', (string) parse_url($url, \PHP_URL_PATH));
        // …/commons/a/ab/Nom.jpg ou …/commons/thumb/a/ab/Nom.jpg/320px-Nom.jpg
        $index = array_search('thumb', $path, true);
        $name = false !== $index ? ($path[$index + 3] ?? null) : end($path);
        if (!\is_string($name) || !str_contains($url, '/wikipedia/commons/')) {
            return null; // fichier local à une Wikipedia (non libre) : pas sur Commons
        }
        try {
            return self::fileName(rawurldecode($name));
        } catch (WikipediaException) {
            return null;
        }
    }

    private static function isUploadUrl(string $url): bool
    {
        // Originaux sur upload.wikimedia.org ; vignettes sur thumb.wikimedia.org (anciennement upload.).
        return (str_starts_with($url, 'https://upload.wikimedia.org/') || str_starts_with($url, 'https://thumb.wikimedia.org/'))
            && 1 !== preg_match('~[\s<>"\\\\]|/\.\./~', $url);
    }

    /** @param array<mixed> $continue */
    private static function encodeNext(array $continue): ?string
    {
        $json = json_encode($continue);

        return false === $json || \strlen($json) > 400 ? null : rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array<string, string> paramètres de continuation de l'API, revalidés */
    private static function decodeNext(?string $next): array
    {
        if (null === $next || '' === $next) {
            return [];
        }
        $json = base64_decode(strtr($next, '-_', '+/'), true);
        $data = false === $json || \strlen($json) > 400 ? null : json_decode($json, true);
        if (!\is_array($data)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }
        $result = [];
        foreach ($data as $key => $value) {
            if (!\in_array($key, ['continue', 'gcmcontinue', 'gsroffset'], true) || !(\is_string($value) || \is_int($value)) || \strlen((string) $value) > 300) {
                throw WikipediaException::of(WikipediaException::INVALID);
            }
            $result[$key] = (string) $value;
        }

        return $result;
    }

    private function lang(?string $language): string
    {
        return null !== $language && 1 === preg_match('/^[a-z]{2,3}$/', $language) ? $language : $this->language();
    }

    private static function text(string $value, int $max): string
    {
        $value = trim($value);
        if ('' === $value || mb_strlen($value) > $max || 1 === preg_match('/[\x00-\x1F]/', $value)) {
            throw WikipediaException::of(WikipediaException::INVALID);
        }

        return $value;
    }

    private function ttl(): int
    {
        $hours = $this->settings->get(self::PLUGIN, 'cacheHours');

        return 3600 * (\is_int($hours) ? max(1, min($hours, 168)) : 24);
    }

    private function userAgent(): string
    {
        $contact = $this->settings->get(self::PLUGIN, 'contact');
        $contact = \is_string($contact) ? trim((string) preg_replace('/[^\w@.:\/+~-]/u', '', $contact)) : '';

        // La politique de Wikimedia demande un contact (réglage « contact ») : sans lui, le débit accordé est bien plus faible.
        return 'ImperiumClanCentral/'.CoreVersion::VERSION.' (imperium.wikipedia'.('' !== $contact ? '; '.mb_substr($contact, 0, 120) : '').')';
    }

    private function throttle(): void
    {
        if (!$this->outbound->create('wikimedia')->consume()->isAccepted()) {
            throw WikipediaException::of(WikipediaException::RATE_LIMITED);
        }
    }

    /**
     * GET JSON mis en cache (réponses réussies seulement).
     *
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function get(string $url, array $params, int $ttl): array
    {
        if (str_ends_with($url, '/api.php')) {
            $params += ['format' => 'json', 'formatversion' => 2, 'maxlag' => 5];
        }
        ksort($params);
        $key = 'imperium_wikipedia.'.hash('xxh3', $url.'?'.http_build_query($params));

        return $this->cache->get($key, function (ItemInterface $item) use ($url, $params, $ttl): array {
            $item->expiresAfter($ttl);

            return $this->fetch($url, $params);
        });
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function fetch(string $url, array $params): array
    {
        $this->throttle();
        try {
            $response = $this->client->request('GET', $url, [
                'query' => $params,
                'headers' => ['User-Agent' => $this->userAgent(), 'Accept' => 'application/json'],
                'timeout' => 10,
                'max_duration' => 20,
                'max_redirects' => 2, // REST : titre redirigé vers l'article canonique (même wiki)
            ]);
            $status = $response->getStatusCode();
            if (404 === $status) {
                throw WikipediaException::of(WikipediaException::NOT_FOUND);
            }
            if (429 === $status) {
                throw WikipediaException::of(WikipediaException::RATE_LIMITED);
            }
            // Après une éventuelle redirection : toujours un wiki de Wikimedia.
            $finalUrl = $response->getInfo('url');
            $host = \is_string($finalUrl) ? (string) parse_url($finalUrl, \PHP_URL_HOST) : '';
            if (200 !== $status || 1 !== preg_match('/(^|\.)(wikipedia|wikimedia|wikidata)\.org$/', $host)) {
                $this->logger->warning('Wikipedia : réponse inattendue.', ['url' => $url, 'status' => $status]);
                throw WikipediaException::of(WikipediaException::UNAVAILABLE);
            }
            $body = $response->getContent();
            if (\strlen($body) > self::MAX_RESPONSE_BYTES) {
                throw WikipediaException::of(WikipediaException::UNAVAILABLE);
            }
            $data = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
        } catch (HttpException|\JsonException $e) {
            $this->logger->warning('Wikipedia injoignable.', ['url' => $url, 'error' => $e->getMessage()]);
            throw WikipediaException::of(WikipediaException::UNAVAILABLE, $e);
        }
        if (!\is_array($data)) {
            throw WikipediaException::of(WikipediaException::UNAVAILABLE);
        }
        if (\is_array($data['error'] ?? null)) {
            $code = $data['error']['code'] ?? '';
            if ('maxlag' === $code || 'ratelimited' === $code) {
                throw WikipediaException::of(WikipediaException::RATE_LIMITED);
            }
            throw WikipediaException::of(\in_array($code, ['no-such-entity', 'missingtitle'], true) ? WikipediaException::NOT_FOUND : WikipediaException::INVALID);
        }

        return $data;
    }
}
