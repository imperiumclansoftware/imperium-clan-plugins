<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Browse;

use App\I18n\Translator;
use App\Plugin\Package\SafeZipExtractor;
use Plugin\Imperium\Downloader\Download\CookieJar;
use Plugin\Imperium\Downloader\Download\DownloaderSettings;
use Plugin\Imperium\Downloader\Download\Toolbox;
use Plugin\Imperium\Downloader\Download\ToolEnvironment;
use Plugin\Imperium\Downloader\Download\ToolFailure;
use Plugin\Imperium\Downloader\Platform\AccountUrl;
use Plugin\Imperium\Downloader\Platform\Platform;
use Plugin\Imperium\Downloader\Platform\Tool;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Publications récentes d'un compte public, page par page, sans rien télécharger : yt-dlp (YouTube, TikTok) ou
 * gallery-dl (Instagram, Facebook) en mode simulation, avec les cookies de la plateforme s'ils sont renseignés.
 * Les pages sont mises en cache quelques minutes (même compte, même page : un seul appel aux plateformes).
 *
 * Instagram espace ses requêtes de 6 à 12 s et pagine par curseur : relire le profil depuis le début rendrait chaque
 * page plus lente que la précédente (au-delà de 60 s, le proxy coupe). Chaque page y note donc la position de la
 * suivante (curseur de l'API + publications à sauter), et la page suivante reprend de là ; à défaut, depuis la
 * dernière position connue. Pour suivre ces positions,
 * la bibliothèque gallery-dl est appelée directement (LISTING_SCRIPT) ; sans elle, retour à l'outil en ligne de commande.
 *
 * @phpstan-import-type Post from ListingParser
 */
final readonly class AccountBrowser
{
    public const int PAGE_SIZE = 12;
    public const int MAX_PAGE = 20;
    /** Sous les 60 s des proxys usuels : le membre reçoit un message clair plutôt qu'une erreur 504. */
    private const int TIMEOUT = 55;
    private const int CACHE_SECONDS = 900;
    private const int POSITION_SECONDS = 3600;

    /**
     * Arguments : lien, fichier de cookies (ou vide), curseur (ou vide), publications de la page du curseur qui
     * précèdent le point de départ, pages entières à passer, taille d'une page. Sortie de gallery-dl -j, plus
     * [-2, {cursor, skip}] : position de la publication suivante s'il en reste. Au fil de la lecture, la position du
     * début de chaque page passée est écrite sur la sortie d'erreur (« ICC-POSITION <n> <json> », n = pages depuis le
     * départ) : même interrompue par le délai, une lecture longue fait avancer la suivante.
     */
    private const string LISTING_SCRIPT = <<<'PY'
        import json, sys
        from gallery_dl import config, exception, job
        url, cookies, cursor = sys.argv[1], sys.argv[2], sys.argv[3]
        offset, pages, size = int(sys.argv[4]), int(sys.argv[5]), int(sys.argv[6])
        if cookies:
            config.set(("extractor",), "cookies", cookies)
        config.set(("extractor", "instagram"), "videos", True)
        config.set(("extractor", "instagram"), "cursor", cursor or True)

        class Listing(job.DataJob):
            def __init__(self, url):
                super().__init__(url)
                self.seen, self.page, self.index = None, cursor or None, 0
                self.count, self.keep = -offset, False

            def handle_directory(self, kwdict):
                current = getattr(self.extractor, "_cursor", None)
                if current is not None and current != self.seen:
                    self.seen, self.page, self.index = current, current, 0
                position = {"cursor": self.page, "skip": self.index}
                self.index += 1
                n, self.count = self.count, self.count + 1
                if n > 0 and n % size == 0:
                    print("ICC-POSITION", n // size, json.dumps(position), file=sys.stderr, flush=True)
                    if n // size > pages:
                        self.data.append((-2, position))
                        raise exception.StopExtraction()
                self.keep = n >= pages * size
                if self.keep:
                    super().handle_directory(kwdict)

            def handle_url(self, url, kwdict):
                if self.keep:
                    super().handle_url(url, kwdict)

        try:
            listing = Listing(url)
        except Exception as exc:
            print(json.dumps([[-1, {"error": exc.__class__.__name__, "message": str(exc)}]]))
            sys.exit(1)
        sys.exit(listing.run())
        PY;

    public function __construct(
        private Toolbox $toolbox,
        private DownloaderSettings $settings,
        private CacheInterface $cache,
    ) {
    }

    /**
     * Le jeu de cookies fait partie de la clé de cache : en changer (nouvelle session) invalide les pages vues.
     *
     * @return array{title: string|null, posts: list<Post>, hasMore: bool}
     *
     * @throws BrowseException message source (français) pour le membre, détail pour les gestionnaires
     */
    public function page(AccountUrl $account, int $page): array
    {
        $page = max(1, min($page, self::MAX_PAGE));
        $cookies = $this->settings->cookies($account->platform);
        $key = 'imperium_downloader.browse.'.hash('xxh128', $account->url.'|'.$page.'|'.($cookies ?? ''));

        /** @var array{title: string|null, posts: list<Post>, hasMore: bool} $listing valeur de fetch(), relue du cache */
        $listing = $this->cache->get($key, function (ItemInterface $item) use ($account, $page, $cookies): array {
            $item->expiresAfter(self::CACHE_SECONDS);

            return $this->fetch($account, $page, $cookies);
        });

        return $listing;
    }

    /** Clé de la position où commence une page (Instagram) ; mêmes éléments que la clé des pages. */
    private static function positionKey(AccountUrl $account, int $page, ?string $cookies): string
    {
        return 'imperium_downloader.browse_position.'.hash('xxh128', $account->url.'|'.$page.'|'.($cookies ?? ''));
    }

    /**
     * Dernière position connue au plus tard à cette page : la lecture part de là et passe les pages manquantes
     * (page ouverte directement, positions expirées ou antérieures à la mise à jour).
     *
     * @return array{page: int, cursor: string|null, skip: int}
     */
    private function position(AccountUrl $account, int $page, ?string $cookies): array
    {
        for ($known = $page; $known > 1; --$known) {
            $position = ListingParser::position($this->cache->get(self::positionKey($account, $known, $cookies), static function (ItemInterface $item): mixed {
                $item->expiresAfter(1);

                return null;
            }));
            if (null !== $position) {
                return ['page' => $known, ...$position];
            }
        }

        return ['page' => 1, 'cursor' => null, 'skip' => 0];
    }

    /** Positions écrites par LISTING_SCRIPT au fil de la lecture, rattachées à leur numéro de page. */
    private function rememberProgress(AccountUrl $account, int $startPage, ?string $cookies, string $errorOutput): void
    {
        preg_match_all('/^ICC-POSITION (\d{1,3}) (\{.{1,2048}\})$/m', $errorOutput, $matches, \PREG_SET_ORDER);
        foreach ($matches as [, $offset, $json]) {
            $page = $startPage + (int) $offset;
            $position = ListingParser::position(json_decode($json, true, 4));
            if (null !== $position && $page > 1 && $page <= self::MAX_PAGE) {
                $this->remember($account, $page, $cookies, $position);
            }
        }
    }

    /** @param array{cursor: string|null, skip: int} $position */
    private function remember(AccountUrl $account, int $page, ?string $cookies, array $position): void
    {
        $key = self::positionKey($account, $page, $cookies);
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($position): array {
            $item->expiresAfter(self::POSITION_SECONDS);

            return $position;
        });
    }

    /** @return array{title: string|null, posts: list<Post>, hasMore: bool} */
    private function fetch(AccountUrl $account, int $page, ?string $cookies): array
    {
        $tool = \in_array($account->platform, [Platform::YouTube, Platform::TikTok], true) ? Tool::YtDlp : Tool::GalleryDl;
        $executable = $this->toolbox->path($tool) ?? throw new BrowseException(Translator::mark('L’outil nécessaire pour parcourir ce compte n’est pas installé sur le serveur.'));
        $python = Platform::Instagram === $account->platform ? $this->toolbox->python(Tool::GalleryDl) : null;

        $work = sys_get_temp_dir().'/icc-dl-browse-'.bin2hex(random_bytes(8));
        if (!mkdir($work, 0o700)) {
            throw new BrowseException(Translator::mark('Parcours du compte impossible.'));
        }
        try {
            $cookieFile = null === $cookies ? null : CookieJar::write($account->platform, $cookies, $work);
            $position = null;
            if (null !== $python) {
                $position = $this->position($account, $page, $cookies);
                $command = self::listingCommand($python, $account, $position['cursor'], $position['skip'], $page - $position['page'], $cookieFile);
            } else {
                // Une publication de plus que la page : indique s'il en reste.
                $first = ($page - 1) * self::PAGE_SIZE + 1;
                $command = self::command($tool, $executable, $account, $first, $first + self::PAGE_SIZE, $cookieFile);
            }
            $process = new Process($command, $work, ToolEnvironment::variables($work));
            $process->setTimeout(self::TIMEOUT);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                if (null !== $position) {
                    // Les pages passées avant l'arrêt sont notées : un nouvel essai repartira de plus loin.
                    $this->rememberProgress($account, $position['page'], $cookies, $process->getErrorOutput());
                    throw new BrowseException(Translator::mark('Ce profil est long à parcourir : réessayez, la lecture reprendra plus loin.'));
                }
                throw new BrowseException(Translator::mark('La plateforme met trop de temps à répondre : réessayez plus tard.'));
            }

            $listing = Tool::YtDlp === $tool ? ListingParser::ytDlp($process->getOutput()) : ListingParser::galleryDl($process->getOutput(), $account->platform);
            if ([] === $listing['posts'] && (!$process->isSuccessful() || null !== $listing['error'])) {
                $failure = ToolFailure::fromOutput($process->getErrorOutput()."\n".($listing['error'] ?? ''));
                throw new BrowseException($failure->message, $failure->detail);
            }
        } finally {
            SafeZipExtractor::removeTree($work);
        }

        $posts = $listing['posts'];
        if (null === $position) {
            $hasMore = \count($posts) > self::PAGE_SIZE;
        } else {
            $hasMore = null !== ListingParser::nextPosition($process->getOutput());
            $this->rememberProgress($account, $position['page'], $cookies, $process->getErrorOutput());
        }

        return ['title' => $listing['title'], 'posts' => \array_slice($posts, 0, self::PAGE_SIZE), 'hasMore' => $hasMore && $page < self::MAX_PAGE];
    }

    /**
     * Python isolé (-I : ni variables PYTHON*, ni dossier courant dans le chemin des modules) ; les valeurs passent
     * en arguments, jamais dans le code.
     *
     * @return list<string>
     */
    public static function listingCommand(string $python, AccountUrl $account, ?string $cursor, int $offset, int $pages, ?string $cookieFile): array
    {
        return [$python, '-I', '-c', self::LISTING_SCRIPT, $account->url, $cookieFile ?? '', $cursor ?? '', (string) $offset, (string) $pages, (string) self::PAGE_SIZE];
    }

    /** @return list<string> */
    public static function command(Tool $tool, string $executable, AccountUrl $account, int $first, int $last, ?string $cookieFile): array
    {
        $args = match ($tool) {
            Tool::YtDlp => [
                $executable, '--ignore-config', '--use-extractors', 'all,-generic', '--no-cache-dir', '--color', 'never',
                '--flat-playlist', '--dump-single-json', '--playlist-items', $first.':'.$last,
                '--socket-timeout', '30', '--retries', '2',
            ],
            Tool::GalleryDl => [
                $executable, '--config-ignore', '--dump-json', '--post-range', $first.'-'.$last,
                '--option', 'extractor.instagram.videos=true',
            ],
            Tool::Ffmpeg => throw new \LogicException('ffmpeg ne parcourt pas de compte.'),
        };
        if (null !== $cookieFile) {
            array_push($args, '--cookies', $cookieFile);
        }
        array_push($args, '--', $account->url);

        return $args;
    }
}
