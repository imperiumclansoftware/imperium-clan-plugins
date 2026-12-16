<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

use App\Entity\User;
use App\I18n\Translator;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityImage;
use Plugin\Imperium\Downloader\Api\MediaLibrary;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Immich\Service\ImmichException;
use Plugin\Imperium\Openverse\Service\Openverse;
use Plugin\Imperium\Openverse\Service\OpenverseException;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Plugin\Imperium\Tmdb\Service\TmdbImages;
use Plugin\Imperium\Wikipedia\Service\Wikipedia;
use Plugin\Imperium\Wikipedia\Service\WikipediaException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Galeries des fiches. Les images des sources distantes (TMDB, Wikimedia Commons, album Immich, médias du
 * téléchargeur) sont copiées par une tâche de fond (file plugin_jobs) ; les envois du membre sont copiés tout de
 * suite. Immich, Wikipédia et le téléchargeur sont des plugins facultatifs : leurs services valent null s'ils ne
 * sont pas actifs, et leurs classes ne sont alors jamais chargées.
 */
final readonly class Gallery
{
    public const int MAX_IMAGES = 1000;
    /** Pages de 200 photos lues au plus dans un album Immich (« Importer tout l'album »). */
    private const int MAX_ALBUM_PAGES = 25;
    private const int MAX_ATTEMPTS = 4;
    public const string TMDB_PATTERN = '/^\/[A-Za-z0-9]{6,64}\.(?:jpg|png)$/';
    /** Identifiant d'image Openverse (pas Openverse::ID_PATTERN : classe absente si le plugin facultatif ne l'est pas). */
    public const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    public const string DOWNLOAD_PATTERN = '/^[0-9a-f-]{36}\/[0-9a-f-]{36}$/';

    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private CelebrityFiles $files,
        private CelebrityFolders $folders,
        private TmdbImages $tmdbImages,
        private LoggerInterface $logger,
        private ?Wikipedia $wikipedia = null,
        private ?Immich $immich = null,
        private ?MediaLibrary $library = null,
        private ?Openverse $openverse = null,
    ) {
    }

    /** Sources utilisables sur cette instance (plugin actif). */
    public function available(string $source): bool
    {
        return match ($source) {
            CelebrityImage::TMDB, CelebrityImage::UPLOAD => true,
            CelebrityImage::WIKIMEDIA => null !== $this->wikipedia,
            CelebrityImage::IMMICH => null !== $this->immich,
            CelebrityImage::DOWNLOADER => null !== $this->library,
            CelebrityImage::OPENVERSE => null !== $this->openverse,
            default => false,
        };
    }

    /** Référence valide pour la source ? */
    public static function validRef(string $source, string $ref): bool
    {
        return match ($source) {
            CelebrityImage::TMDB => 1 === preg_match(self::TMDB_PATTERN, $ref),
            CelebrityImage::WIKIMEDIA => '' !== trim($ref) && mb_strlen($ref) <= 240 && 1 !== preg_match('/[\x00-\x1F\x7F|#<>\[\]{}]/u', $ref),
            CelebrityImage::IMMICH => 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $ref),
            CelebrityImage::DOWNLOADER => 1 === preg_match(self::DOWNLOAD_PATTERN, $ref),
            CelebrityImage::OPENVERSE => 1 === preg_match(self::UUID_PATTERN, $ref),
            default => false,
        };
    }

    public function count(Celebrity $celebrity): int
    {
        return $this->em->getRepository(CelebrityImage::class)->count(['celebrity' => $celebrity]);
    }

    /**
     * Ajoute des images à copier (références déjà présentes ignorées). L'appelant vérifie les droits liés à la source.
     *
     * @param list<string> $refs
     *
     * @return list<CelebrityImage> images créées
     */
    public function enqueue(Celebrity $celebrity, string $source, array $refs, ?User $user, ?string $caption = null): array
    {
        $refs = array_values(array_unique(array_filter($refs, static fn (string $ref): bool => self::validRef($source, $ref))));
        if ([] === $refs) {
            return [];
        }
        $known = array_map(
            static fn (CelebrityImage $i): string => $i->getSourceRef(),
            $this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity, 'source' => $source, 'sourceRef' => $refs]),
        );
        $room = self::MAX_IMAGES - $this->count($celebrity);
        $created = [];
        foreach (array_diff($refs, $known) as $ref) {
            if (\count($created) >= $room) {
                break;
            }
            $image = new CelebrityImage($celebrity, $source, $ref, $user);
            $image->setCaption($caption);
            $this->em->persist($image);
            $created[] = $image;
        }
        $this->em->flush();
        foreach ($created as $image) {
            $this->bus->dispatch(new ImportCelebrityImage($image->getId()->toRfc4122()));
        }

        return $created;
    }

    /**
     * Importe tout l'album Immich rattaché à la fiche : les photos absentes de la galerie sont ajoutées (dans la limite
     * de la galerie), celles dont la révision a changé dans Immich (fichier remplacé, modifié, pivoté) et celles en
     * échec sont recopiées ; légende et portrait sont conservés. Une photo retirée de l'album reste dans la galerie.
     *
     * @return array{created: list<CelebrityImage>, updated: int, unchanged: int, full: int}
     */
    public function syncImmichAlbum(Celebrity $celebrity, ?User $user): array
    {
        $immich = $this->immich ?? throw new GalleryException(Translator::mark('Le plugin Immich n’est pas actif.'));
        $album = $celebrity->getImmichAlbumId() ?? throw new GalleryException(Translator::mark('Aucun album Immich n’est rattaché à cette fiche.'));

        /** @var array<string, ?string> $revisions révision Immich par photo de l'album */
        $revisions = [];
        $next = null;
        for ($page = 0; $page < self::MAX_ALBUM_PAGES; ++$page) {
            $result = $immich->assets('album', $album, $next, 200);
            foreach ($result['items'] as $asset) {
                $revisions[$asset['id']] ??= $asset['revision'] ?? null;
            }
            $next = $result['next'];
            if (null === $next) {
                break;
            }
        }

        $updated = 0;
        $unchanged = 0;
        $requeue = [];
        /** @var list<CelebrityImage> $known */
        $known = [] === $revisions ? [] : $this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity, 'source' => CelebrityImage::IMMICH, 'sourceRef' => array_keys($revisions)]);
        foreach ($known as $image) {
            $revision = $revisions[$image->getSourceRef()];
            if (CelebrityImage::FAILED === $image->getStatus()) {
                $requeue[] = $image;
            } elseif (CelebrityImage::READY === $image->getStatus() && null !== $revision && null !== $image->getSourceRevision() && $revision !== $image->getSourceRevision()) {
                $requeue[] = $image;
            } else {
                // Importée avant le suivi des révisions : la révision actuelle sert de référence.
                if (null === $image->getSourceRevision() && CelebrityImage::READY === $image->getStatus()) {
                    $image->setSourceRevision($revision);
                }
                ++$unchanged;
            }
        }
        foreach ($requeue as $image) {
            $image->retry();
            ++$updated;
        }
        $this->em->flush();
        foreach ($requeue as $image) {
            $this->bus->dispatch(new ImportCelebrityImage($image->getId()->toRfc4122()));
        }

        $missing = array_values(array_diff(array_keys($revisions), array_map(static fn (CelebrityImage $i): string => $i->getSourceRef(), $known)));
        $created = $this->enqueue($celebrity, CelebrityImage::IMMICH, $missing, $user);

        return ['created' => $created, 'updated' => $updated, 'unchanged' => $unchanged, 'full' => \count($missing) - \count($created)];
    }

    /** Remet en file une image en échec. */
    public function retry(CelebrityImage $image): void
    {
        $image->retry();
        $this->em->flush();
        $this->bus->dispatch(new ImportCelebrityImage($image->getId()->toRfc4122()));
    }

    /** Image envoyée par le membre (contenu déjà vérifié en taille par l'appelant) ; `$fileName` : nom d'origine. */
    public function upload(Celebrity $celebrity, string $content, User $user, ?string $caption, ?string $fileName = null): CelebrityImage
    {
        if (null === CelebrityFiles::sniff($content)) {
            throw new GalleryException(Translator::mark('Seules les images JPEG, PNG et WebP sont acceptées.'));
        }
        if ($this->count($celebrity) >= self::MAX_IMAGES) {
            throw new GalleryException(Translator::mark('La galerie est pleine.'));
        }
        $sha = hash('sha256', $content);
        if (null !== $this->duplicate($celebrity, $sha)) {
            throw new GalleryException(Translator::mark('Cette image est déjà dans la galerie.'));
        }
        $existing = $this->em->getRepository(CelebrityImage::class)->findOneBy(['celebrity' => $celebrity, 'source' => CelebrityImage::UPLOAD, 'sourceRef' => $sha]);
        $image = $existing ?? new CelebrityImage($celebrity, CelebrityImage::UPLOAD, $sha, $user);
        $image->setCaption($caption);
        $this->save($image, $content, null, $fileName);
        $this->em->persist($image);
        $this->em->flush();

        return $image;
    }

    /**
     * Copie une image depuis sa source (tâche de fond). Les erreurs sont enregistrées sur l'image ; un refus pour excès
     * de requêtes est retenté plus tard (15 s, 30 s, 1 min, 2 min) avant d'être tenu pour un échec.
     */
    public function process(CelebrityImage $image, int $attempt = 0): void
    {
        try {
            [$content, $thumb] = $this->fetch($image);
            $duplicate = $this->duplicate($image->getCelebrity(), hash('sha256', $content));
            if (null !== $duplicate && !$duplicate->getId()->equals($image->getId())) {
                $image->fail(Translator::mark('Cette image est déjà dans la galerie.'));
            } else {
                $this->save($image, $content, $thumb);
            }
        } catch (GalleryException $e) {
            $image->fail($e->getMessage());
        } catch (TmdbException|WikipediaException|OpenverseException $e) {
            if (self::rateLimited($e) && $attempt < self::MAX_ATTEMPTS) {
                $this->bus->dispatch(new ImportCelebrityImage($image->getId()->toRfc4122(), $attempt + 1), [new DelayStamp(15_000 * 2 ** $attempt)]);

                return;
            }
            $this->logger->notice('Image de célébrité non copiée.', ['source' => $image->getSource(), 'error' => $e->getMessage()]);
            $image->fail(self::rateLimited($e) ? Translator::mark('La source refuse trop de requêtes pour le moment : réessayez plus tard.') : Translator::mark('La source de l’image est indisponible ou l’image n’existe plus.'));
        } catch (ImmichException $e) {
            $this->logger->notice('Image de célébrité non copiée.', ['source' => $image->getSource(), 'error' => $e->getMessage()]);
            $image->fail(Translator::mark('La source de l’image est indisponible ou l’image n’existe plus.'));
        } catch (\RuntimeException $e) {
            $this->logger->warning('Image de célébrité non enregistrée.', ['source' => $image->getSource(), 'error' => $e->getMessage()]);
            $image->fail(Translator::mark('Image non prise en charge ou impossible à enregistrer.'));
        }
        $this->em->flush();
    }

    /** Paramètre \Throwable : WikipediaException n'existe pas quand le plugin Wikipédia est absent (ADR 0012). */
    private static function rateLimited(\Throwable $e): bool
    {
        return ($e instanceof WikipediaException && WikipediaException::RATE_LIMITED === $e->kind)
            || ($e instanceof TmdbException && TmdbException::RATE_LIMITED === $e->kind)
            || ($e instanceof OpenverseException && OpenverseException::RATE_LIMITED === $e->kind);
    }

    /** Supprime une image et ses fichiers ; le portrait est retiré s'il s'agissait de celle-ci. */
    public function remove(CelebrityImage $image): void
    {
        $celebrity = $image->getCelebrity();
        if (null !== $celebrity->getPortraitId() && $celebrity->getPortraitId()->equals($image->getId())) {
            $celebrity->setPortrait(null);
        }
        $folder = $celebrity->getFolder();
        $this->files->remove($folder, $image->getFile());
        $this->files->remove($folder, $image->getThumb());
        $this->em->remove($image);
        $this->em->flush();
    }

    /** Supprime tous les fichiers d'une fiche (avant sa suppression). */
    public function removeAll(Celebrity $celebrity): void
    {
        foreach ($this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity]) as $image) {
            $this->files->remove($celebrity->getFolder(), $image->getFile()); // anciens fichiers (images/)
            $this->files->remove($celebrity->getFolder(), $image->getThumb());
        }
        $this->files->removeFolder($celebrity->getFolder());
    }

    private function duplicate(Celebrity $celebrity, string $sha): ?CelebrityImage
    {
        return $this->em->getRepository(CelebrityImage::class)->findOneBy(['celebrity' => $celebrity, 'sha256' => $sha, 'status' => CelebrityImage::READY]);
    }

    private function save(CelebrityImage $image, string $content, ?string $thumb, ?string $fileName = null): void
    {
        $celebrity = $image->getCelebrity();
        $previous = $celebrity->getFolder();
        $folder = $this->folders->ensure($celebrity);
        $stored = $this->files->store($content, $folder, $image->getSource(), self::baseName($image, $fileName));
        $thumbName = null;
        if (null !== $thumb && null !== CelebrityFiles::sniff($thumb)) {
            try {
                $thumbName = $this->files->storeThumb($thumb, $folder);
            } catch (\RuntimeException) {
                $thumbName = null; // la vignette est facultative : l'image entière sera servie
            }
        }
        $this->files->remove($previous ?? $folder, $image->getFile());
        $this->files->remove($previous ?? $folder, $image->getThumb());
        $image->ready($stored['name'], $thumbName, $stored['mime'], $stored['width'], $stored['height'], \strlen($content), hash('sha256', $content));
        $image->setFingerprint((null !== $thumbName ? Duplicates::fingerprint((string) $thumb) : null) ?? Duplicates::fingerprint($content));
        if (null === $celebrity->getPortraitId()) {
            $celebrity->setPortrait($image->getId());
        }
    }

    /** Nom lisible du fichier d'après sa source (extension ajoutée à l'enregistrement). */
    public static function baseName(CelebrityImage $image, ?string $fileName = null): string
    {
        $ref = $image->getSourceRef();
        $name = match ($image->getSource()) {
            CelebrityImage::UPLOAD => null !== $fileName ? pathinfo($fileName, \PATHINFO_FILENAME) : $image->getCaption(),
            CelebrityImage::TMDB => pathinfo($ref, \PATHINFO_FILENAME),
            CelebrityImage::WIKIMEDIA => pathinfo((string) preg_replace('/^(File|Fichier):/i', '', $ref), \PATHINFO_FILENAME),
            default => $image->getCaption() ?? ucfirst($image->getSource()).' '.substr(str_replace(['-', '/'], '', $ref), 0, 8),
        };

        return null === $name || '' === trim($name) ? 'Image' : $name;
    }

    /**
     * Contenu de l'image et, si la source en fournit une, sa vignette.
     *
     * @return array{0: string, 1: ?string}
     */
    private function fetch(CelebrityImage $image): array
    {
        $ref = $image->getSourceRef();
        if (!self::validRef($image->getSource(), $ref)) {
            throw new GalleryException(Translator::mark('Référence d’image invalide.'));
        }

        switch ($image->getSource()) {
            case CelebrityImage::TMDB:
                $full = $this->tmdbImages->get('original', ltrim($ref, '/'));
                $thumb = $this->tmdbImages->get('w342', ltrim($ref, '/'));
                $image->describe(null, null, null, 'https://www.themoviedb.org/');

                return [self::read($full['file']), self::read($thumb['file'])];

            case CelebrityImage::WIKIMEDIA:
                $wikipedia = $this->wikipedia ?? throw new GalleryException(Translator::mark('Le plugin Wikipédia n’est pas actif.'));
                $full = $wikipedia->download($ref, 1920, CelebrityFiles::MAX_BYTES);
                $info = $full['info'];
                $image->describe(
                    Clean::text($info['author'] ?? $info['credit'] ?? null, 300),
                    Clean::text($info['license'] ?? null, 80),
                    Clean::url($info['licenseUrl'] ?? null),
                    Clean::url($info['pageUrl'] ?? null),
                    Clean::text($info['description'] ?? null, 500),
                );
                try {
                    $thumb = $wikipedia->download($ref, 500, CelebrityFiles::MAX_BYTES)['content'];
                } catch (WikipediaException) {
                    $thumb = null;
                }

                return [$full['content'], $thumb];

            case CelebrityImage::OPENVERSE:
                $openverse = $this->openverse ?? throw new GalleryException(Translator::mark('Le plugin Openverse n’est pas actif.'));
                $full = $openverse->download($ref, CelebrityFiles::MAX_BYTES);
                $info = $full['info'];
                $image->describe(
                    Clean::text($info['creator'] ?? null, 300),
                    Clean::text($info['license'] ?? null, 80),
                    Clean::url($info['licenseUrl'] ?? null),
                    Clean::url($info['pageUrl'] ?? null),
                    Clean::text($info['title'] ?? null, 500),
                );
                try {
                    $thumb = $openverse->thumbnail($ref)['content'];
                } catch (OpenverseException) {
                    $thumb = null;
                }

                return [$full['content'], $thumb];

            case CelebrityImage::IMMICH:
                $immich = $this->immich ?? throw new GalleryException(Translator::mark('Le plugin Immich n’est pas actif.'));
                $full = $immich->download($ref, CelebrityFiles::MAX_BYTES);
                $image->describe(null, null, null, null, Clean::text($full['asset']['fileName'], 200));
                $image->setSourceRevision($full['asset']['revision'] ?? null);
                try {
                    $thumb = $immich->thumbnail($ref, 'preview')['content'];
                } catch (ImmichException) {
                    $thumb = null;
                }

                return [$full['content'], $thumb];

            case CelebrityImage::DOWNLOADER:
                $library = $this->library ?? throw new GalleryException(Translator::mark('Le plugin Téléchargements n’est pas actif.'));
                $owner = $image->getAddedBy() ?? throw new GalleryException(Translator::mark('Le média n’est plus disponible.'));
                [$downloadId, $fileId] = explode('/', $ref, 2);
                $file = $library->open($owner, $downloadId, $fileId) ?? throw new GalleryException(Translator::mark('Le média n’est plus disponible.'));
                if ($file['size'] > CelebrityFiles::MAX_BYTES) {
                    throw new GalleryException(Translator::mark('Image trop volumineuse (25 Mo au plus).'));
                }
                $image->describe(Clean::text($file['author'], 300), null, null, Clean::url($file['sourceUrl']), Clean::text($file['title'], 500));

                return [self::read($file['path']), null];

            default:
                throw new GalleryException(Translator::mark('Référence d’image invalide.'));
        }
    }

    private static function read(string $path): string
    {
        $size = @filesize($path);
        if (false === $size || $size > CelebrityFiles::MAX_BYTES) {
            throw new GalleryException(Translator::mark('Image trop volumineuse (25 Mo au plus).'));
        }
        $content = @file_get_contents($path);

        return false === $content ? throw new \RuntimeException('Lecture impossible.') : $content;
    }
}
