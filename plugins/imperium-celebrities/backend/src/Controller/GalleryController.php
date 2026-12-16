<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Dto\CaptionInput;
use Plugin\Imperium\Celebrities\Dto\DuplicatesInput;
use Plugin\Imperium\Celebrities\Dto\ImageImportInput;
use Plugin\Imperium\Celebrities\Dto\ImmichAlbumInput;
use Plugin\Imperium\Celebrities\Dto\PortraitInput;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\Clean;
use Plugin\Imperium\Celebrities\Service\Duplicates;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Celebrities\Service\GalleryException;
use Plugin\Imperium\Downloader\Api\MediaLibrary;
use Plugin\Imperium\Immich\Service\Immich;
use Plugin\Imperium\Immich\Service\ImmichException;
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Galeries des fiches. Lecture : tout membre connecté. Ajout, légende, portrait et suppression : droit
 * `imperium.celebrities.edit`, plus le droit de la source (Immich : `imperium.immich.browse` ; médias téléchargés :
 * `imperium.downloader.download`, et seuls les médias du membre sont accessibles).
 */
final class GalleryController extends AbstractController
{
    use ApiErrors;

    private const array SOURCE_PERMISSIONS = [
        CelebrityImage::IMMICH => 'imperium.immich.browse',
        CelebrityImage::DOWNLOADER => 'imperium.downloader.download',
    ];
    private const array DOWNLOAD_PLATFORMS = ['instagram', 'facebook', 'tiktok', 'youtube'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Gallery $gallery,
        private readonly CelebrityFiles $files,
        private readonly Duplicates $duplicates,
        private readonly MessageBusInterface $bus,
        #[Autowire(service: 'limiter.imperium_celebrities_user')] private readonly RateLimiterFactoryInterface $limiter,
        private readonly ?MediaLibrary $library = null,
        private readonly ?Immich $immich = null,
    ) {
    }

    protected function translationDomain(): string
    {
        return SheetController::PLUGIN;
    }

    #[Route('/celebrities/{id}/images', name: 'gallery_list', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function list(string $id, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        $page = max(1, min($page, 100));
        $size = 60;
        $images = $this->em->getRepository(CelebrityImage::class)->findBy(['celebrity' => $celebrity], ['createdAt' => 'DESC', 'id' => 'DESC'], $size, ($page - 1) * $size);
        $total = $this->gallery->count($celebrity);

        return $this->json([
            'items' => array_map(fn (CelebrityImage $i): array => $this->image($i, $celebrity), $images),
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / $size)),
        ]);
    }

    /** Copie d'images depuis TMDB, Wikimedia Commons, Openverse, Immich ou les médias téléchargés (tâche de fond). */
    #[Route('/celebrities/{id}/images', name: 'gallery_import', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function import(string $id, #[CurrentUser] User $user, #[MapRequestPayload] ImageImportInput $input): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (!$this->gallery->available($input->source)) {
            return $this->error('Cette source d’images n’est pas disponible.', Response::HTTP_CONFLICT);
        }
        $permission = self::SOURCE_PERMISSIONS[$input->source] ?? null;
        if (null !== $permission && !$this->isGranted($permission)) {
            return $this->error('Vous n’avez pas accès à cette source d’images.', Response::HTTP_FORBIDDEN);
        }
        foreach ($input->refs as $ref) {
            if (!Gallery::validRef($input->source, $ref)) {
                return $this->error('Référence d’image invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        if (!$this->limiter->create((string) $user->getId())->consume(min(20, \count($input->refs)))->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        if ($this->gallery->count($celebrity) + \count($input->refs) > Gallery::MAX_IMAGES) {
            return $this->error('La galerie est pleine ({max} images au plus).', Response::HTTP_UNPROCESSABLE_ENTITY, ['max' => Gallery::MAX_IMAGES]);
        }
        $created = $this->gallery->enqueue($celebrity, $input->source, $input->refs, $user, Clean::text($input->caption, 500));

        return $this->json([
            'items' => array_map(fn (CelebrityImage $i): array => $this->image($i, $celebrity), $created),
            'skipped' => \count($input->refs) - \count($created),
        ], Response::HTTP_ACCEPTED);
    }

    /** Rattache un album Immich à la fiche (`albumId` null : le détache). Droits : édition des fiches et Immich. */
    #[Route('/celebrities/{id}/immich-album', name: 'gallery_immich_album', requirements: ['id' => Requirement::UUID_V7], methods: ['PUT'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    #[IsGranted('imperium.immich.browse')]
    public function immichAlbum(string $id, #[MapRequestPayload] ImmichAlbumInput $input): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (null !== $input->albumId) {
            if (null === $this->immich) {
                return $this->error('Le plugin Immich n’est pas actif.', Response::HTTP_CONFLICT);
            }
            try {
                $known = array_column($this->immich->albums(), 'id');
            } catch (ImmichException $e) {
                return $this->error($e, Response::HTTP_BAD_GATEWAY);
            }
            if (!\in_array($input->albumId, $known, true)) {
                return $this->error('Album Immich introuvable.', Response::HTTP_NOT_FOUND);
            }
        }
        $celebrity->setImmichAlbumId($input->albumId);
        $this->em->flush();

        return $this->json(['immichAlbumId' => $celebrity->getImmichAlbumId()]);
    }

    /**
     * Importe tout l'album Immich rattaché, en tâche de fond (worker) : nouvelles photos ajoutées, photos modifiées
     * dans Immich ou en échec recopiées. Un grand album dépasse la durée d'une requête HTTP : la route vérifie
     * seulement que l'import est possible, puis répond 202 ; les images apparaissent dans la galerie au fil des copies.
     */
    #[Route('/celebrities/{id}/immich-album/import', name: 'gallery_immich_album_import', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    #[IsGranted('imperium.immich.browse')]
    public function importImmichAlbum(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (!$this->gallery->available(CelebrityImage::IMMICH)) {
            return $this->error('Cette source d’images n’est pas disponible.', Response::HTTP_CONFLICT);
        }
        if (null === $celebrity->getImmichAlbumId()) {
            return $this->error('Aucun album Immich n’est rattaché à cette fiche.', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(20)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $this->bus->dispatch(new SyncCelebrityImmichAlbum($celebrity->getId()->toRfc4122(), $user->getId()->toRfc4122()));

        return $this->json(['queued' => true], Response::HTTP_ACCEPTED);
    }

    /**
     * Doublons de la galerie à confirmer : groupes {keep, remove} d'une même photo (empreinte visuelle proche) et copies
     * refusées car déjà présentes. Les empreintes manquantes sont calculées par tranches de Duplicates::SCAN_BUDGET
     * secondes : tant que `pending` > 0, le client rappelle la route.
     */
    #[Route('/celebrities/{id}/duplicates', name: 'gallery_duplicates', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function duplicates(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (!Duplicates::available()) {
            return $this->error('L’analyse des images n’est pas disponible sur ce serveur (extension GD absente).', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(10)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $scan = $this->duplicates->scan($celebrity);

        return $this->json([
            'groups' => array_map(fn (array $g): array => [
                'keep' => $this->image($g['keep'], $celebrity),
                'remove' => array_map(fn (CelebrityImage $i): array => $this->image($i, $celebrity), $g['remove']),
            ], $scan['groups']),
            'failed' => array_map(fn (CelebrityImage $i): array => $this->image($i, $celebrity), $scan['failed']),
            // Images pas encore analysées (galerie importée avant les empreintes) : le client rappelle la route.
            'pending' => $scan['pending'],
        ]);
    }

    /** Supprime les doublons confirmés `{ids}` (seuls ceux que l'analyse désigne ; l'image conservée reste). */
    #[Route('/celebrities/{id}/duplicates/remove', name: 'gallery_duplicates_remove', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function removeDuplicates(string $id, #[CurrentUser] User $user, #[MapRequestPayload] DuplicatesInput $input): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (!Duplicates::available()) {
            return $this->error('L’analyse des images n’est pas disponible sur ce serveur (extension GD absente).', Response::HTTP_CONFLICT);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(10)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->json($this->duplicates->remove($celebrity, $input->ids));
    }

    /** Envoi d'une image (champ « file », JPEG / PNG / WebP, 25 Mo au plus ; champ « caption » facultatif). */
    #[Route('/celebrities/{id}/images/upload', name: 'gallery_upload', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function upload(string $id, #[CurrentUser] User $user, Request $request): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->error('Fichier manquant ou trop volumineux (25 Mo au plus).', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($file->getSize() > CelebrityFiles::MAX_BYTES) {
            return $this->error('Image trop volumineuse (25 Mo au plus).', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->limiter->create((string) $user->getId())->consume(5)->isAccepted()) {
            return $this->error('Trop de requêtes : réessayez dans quelques secondes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $content = (string) file_get_contents($file->getPathname());
        try {
            $image = $this->gallery->upload($celebrity, $content, $user, Clean::text($request->request->get('caption'), 500), $file->getClientOriginalName());
        } catch (GalleryException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException) {
            return $this->error('Image non prise en charge ou impossible à enregistrer.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->image($image, $celebrity), Response::HTTP_CREATED);
    }

    #[Route('/images/{id}', name: 'gallery_caption', requirements: ['id' => Requirement::UUID_V7], methods: ['PATCH'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function caption(string $id, #[MapRequestPayload] CaptionInput $input): JsonResponse
    {
        $image = $this->find($id);
        $image->setCaption(Clean::text($input->caption, 500));
        $this->em->flush();

        return $this->json($this->image($image, $image->getCelebrity()));
    }

    #[Route('/images/{id}/retry', name: 'gallery_retry', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function retry(string $id): JsonResponse
    {
        $image = $this->find($id);
        if (CelebrityImage::FAILED !== $image->getStatus() || CelebrityImage::UPLOAD === $image->getSource()) {
            return $this->error('Seules les copies en échec peuvent être relancées.', Response::HTTP_CONFLICT);
        }
        $permission = self::SOURCE_PERMISSIONS[$image->getSource()] ?? null;
        if (null !== $permission && !$this->isGranted($permission)) {
            return $this->error('Vous n’avez pas accès à cette source d’images.', Response::HTTP_FORBIDDEN);
        }
        $this->gallery->retry($image);

        return $this->json($this->image($image, $image->getCelebrity()), Response::HTTP_ACCEPTED);
    }

    #[Route('/celebrities/{id}/portrait', name: 'gallery_portrait', requirements: ['id' => Requirement::UUID_V7], methods: ['PUT'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function portrait(string $id, #[MapRequestPayload] PortraitInput $input): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        $image = $this->find($input->imageId);
        if (!$image->getCelebrity()->getId()->equals($celebrity->getId()) || CelebrityImage::READY !== $image->getStatus()) {
            return $this->error('Image introuvable.', Response::HTTP_NOT_FOUND);
        }
        $celebrity->setPortrait($image->getId());
        $this->em->flush();

        return $this->json(['portraitUrl' => SheetController::portraitUrl($celebrity), 'portraitFullUrl' => SheetController::portraitUrl($celebrity, 'file')]);
    }

    #[Route('/images/{id}', name: 'gallery_delete', requirements: ['id' => Requirement::UUID_V7], methods: ['DELETE'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function delete(string $id): Response
    {
        $this->gallery->remove($this->find($id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Fichier d'une image : `file` (entière) ou `thumb` (vignette, l'image entière à défaut). */
    #[Route('/images/{id}/{variant}', name: 'gallery_file', requirements: ['id' => Requirement::UUID_V7, 'variant' => 'file|thumb'], methods: ['GET'])]
    public function serve(string $id, string $variant, #[MapQueryParameter] bool $download = false): Response
    {
        $image = $this->find($id);
        $file = $this->files->find($image->getCelebrity()->getFolder(), 'thumb' === $variant ? ($image->getThumb() ?? $image->getFile()) : $image->getFile());
        if (null === $file) {
            return $this->error('Image introuvable.', Response::HTTP_NOT_FOUND);
        }
        $response = new BinaryFileResponse($file['path'], headers: [
            'Content-Type' => $file['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
        if ($download) {
            $response->setContentDisposition('attachment', 'image-'.$image->getId()->toRfc4122().'.'.pathinfo($file['path'], \PATHINFO_EXTENSION));
        }
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    /** Photos de profil proposées par TMDB pour la fiche (chemins à importer). */
    #[Route('/celebrities/{id}/sources/tmdb', name: 'gallery_tmdb', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    public function tmdbImages(string $id, Tmdb $tmdb): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (null === $celebrity->getTmdbId()) {
            return $this->json(['items' => []]);
        }
        try {
            $person = $tmdb->person($celebrity->getTmdbId());
        } catch (TmdbException $e) {
            return $this->json(['error' => $this->translator->exception($e, Tmdb::PLUGIN)], TmdbException::NOT_FOUND === $e->kind ? Response::HTTP_NOT_FOUND : Response::HTTP_BAD_GATEWAY);
        }
        $items = [];
        $images = $person['images'] ?? null;
        $profiles = \is_array($images) && \is_array($images['profiles'] ?? null) ? $images['profiles'] : [];
        foreach (\array_slice($profiles, 0, 100) as $profile) {
            $path = \is_array($profile) ? ($profile['file_path'] ?? null) : null;
            if (\is_string($path) && Gallery::validRef(CelebrityImage::TMDB, $path)) {
                $items[] = ['ref' => $path, 'width' => \is_int($profile['width'] ?? null) ? $profile['width'] : null, 'height' => \is_int($profile['height'] ?? null) ? $profile['height'] : null];
            }
        }

        return $this->json(['items' => $items, 'imported' => $this->importedRefs($celebrity, CelebrityImage::TMDB)]);
    }

    /**
     * Images téléchargées par le membre (plugin Téléchargements), filtrables par réseau et par compte : ?platform=,
     * ?author= (par défaut, les comptes de la fiche sur ce réseau), ?offset=.
     */
    #[Route('/celebrities/{id}/sources/downloads', name: 'gallery_downloads', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    #[IsGranted(SheetController::PERMISSION_EDIT)]
    #[IsGranted('imperium.downloader.download')]
    public function downloads(string $id, #[CurrentUser] User $user, #[MapQueryParameter] string $platform = '', #[MapQueryParameter] string $author = '', #[MapQueryParameter] int $offset = 0): JsonResponse
    {
        $celebrity = $this->celebrity($id);
        if (null === $this->library) {
            return $this->error('Le plugin Téléchargements n’est pas actif.', Response::HTTP_CONFLICT);
        }
        $platform = \in_array($platform, self::DOWNLOAD_PLATFORMS, true) ? $platform : null;
        $author = Clean::text($author, 100);
        $page = $this->library->images($user, $platform, $author, 60, max(0, min($offset, 100000)));
        $imported = $this->importedRefs($celebrity, CelebrityImage::DOWNLOADER);

        return $this->json([
            'items' => array_map(static fn (array $i): array => [...$i, 'ref' => $i['downloadId'].'/'.$i['fileId']], $page['items']),
            'nextOffset' => $page['nextOffset'],
            'imported' => $imported,
            'accounts' => array_values(array_filter($celebrity->getSocials(), static fn (array $s): bool => \in_array($s['platform'], self::DOWNLOAD_PLATFORMS, true))),
        ]);
    }

    /** @return list<string> références déjà présentes dans la galerie pour une source */
    private function importedRefs(Celebrity $celebrity, string $source): array
    {
        /** @var list<string> $refs */
        $refs = $this->em->createQueryBuilder()->select('i.sourceRef')->from(CelebrityImage::class, 'i')
            ->where('i.celebrity = :celebrity')->andWhere('i.source = :source')
            ->setParameter('celebrity', $celebrity->getId(), 'uuid')->setParameter('source', $source)
            ->setMaxResults(Gallery::MAX_IMAGES)->getQuery()->getSingleColumnResult();

        return $refs;
    }

    private function celebrity(string $id): Celebrity
    {
        $celebrity = $this->em->find(Celebrity::class, $id);

        return $celebrity instanceof Celebrity ? $celebrity : throw $this->createNotFoundException();
    }

    private function find(string $id): CelebrityImage
    {
        $image = Uuid::isValid($id) ? $this->em->find(CelebrityImage::class, $id) : null;

        return $image instanceof CelebrityImage ? $image : throw $this->createNotFoundException();
    }

    /** @return array<string, mixed> */
    private function image(CelebrityImage $i, Celebrity $celebrity): array
    {
        $id = $i->getId()->toRfc4122();
        $ready = CelebrityImage::READY === $i->getStatus();

        return [
            'id' => $id,
            'status' => $i->getStatus(),
            'source' => $i->getSource(),
            'sourceUrl' => $i->getSourceUrl(),
            'author' => $i->getAuthor(),
            'license' => $i->getLicense(),
            'licenseUrl' => $i->getLicenseUrl(),
            'caption' => $i->getCaption(),
            'width' => $i->getWidth(),
            'height' => $i->getHeight(),
            'size' => $i->getSize(),
            'error' => null === $i->getError() ? null : $this->trans($i->getError()),
            'portrait' => null !== $celebrity->getPortraitId() && $celebrity->getPortraitId()->equals($i->getId()),
            'thumbUrl' => $ready ? '/api/ext/imperium.celebrities/images/'.$id.'/thumb' : null,
            'fileUrl' => $ready ? '/api/ext/imperium.celebrities/images/'.$id.'/file' : null,
            'createdAt' => $i->getCreatedAt()->format(\DATE_ATOM),
        ];
    }
}
