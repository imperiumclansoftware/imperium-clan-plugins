<?php

declare(strict_types=1);

namespace Plugin\Imperium\Files\Controller;

use App\Controller\ApiErrors;
use App\Plugin\Sdk\Files\FileEntry;
use App\Plugin\Sdk\Files\FileException;
use App\Plugin\Sdk\Files\FileListing;
use App\Plugin\Sdk\Files\FileProvider;
use Plugin\Imperium\Files\Service\FileProviders;
use Plugin\Imperium\Files\Service\SharedSpace;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API du gestionnaire de fichiers (contrat `uiHttpFileSource` d'ic-angular-uikit), montée sous /api/ext/imperium.files.
 * Identifiants : `{fournisseur}:{identifiant local}` (`shared:` = racine de l'espace partagé) ; racine générale = aucun.
 * Droit `view` pour tout appel ; chaque fournisseur revérifie ses propres droits.
 */
#[IsGranted(SharedSpace::PERMISSION_VIEW)]
final class FilesController extends AbstractController
{
    use ApiErrors;

    private const string ID = '[a-z][a-z0-9-]{1,30}:[A-Za-z0-9._~-]{0,1400}';
    private const int MAX_IDS = 500;

    public function __construct(
        private readonly FileProviders $providers,
        private readonly SharedSpace $shared,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'limiter.imperium_files_user')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    protected function translationDomain(): string
    {
        return SharedSpace::PLUGIN;
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(#[MapQueryParameter] ?string $folder = null): Response
    {
        $root = ['id' => null, 'name' => $this->trans('Fichiers')];
        if (null === $folder || '' === $folder) {
            $items = array_map(static fn (FileProvider $p): array => [
                'id' => $p->key().':', 'name' => $p->label(), 'kind' => 'folder',
            ], $this->providers->visible());

            return $this->json(['items' => $items, 'path' => [$root], 'can' => self::can(false), 'accept' => null]);
        }

        return $this->guard(function () use ($folder, $root): JsonResponse {
            [$provider, $local] = $this->parse($folder);
            $listing = $provider->list($local);
            $key = $provider->key();
            $path = [$root, ['id' => $key.':', 'name' => $provider->label()]];
            foreach ($listing->path as $step) {
                $path[] = ['id' => $key.':'.$step['id'], 'name' => $step['name']];
            }

            return $this->json([
                'items' => array_map(static fn (FileEntry $e): array => self::entry($key, $e), $listing->items),
                'path' => $path,
                'can' => self::can($provider instanceof SharedSpace && $listing->canUpload, $listing),
                'accept' => $listing->accept,
            ]);
        });
    }

    #[Route('/folders', name: 'create_folder', methods: ['POST'])]
    public function createFolder(Request $request): Response
    {
        return $this->guard(function () use ($request): JsonResponse {
            $this->throttle();
            $body = $this->body($request);
            $local = $this->sharedLocal(self::optionalText($body['parentId'] ?? null) ?? 'shared:');

            return $this->json(self::entry(SharedSpace::KEY, $this->shared->createFolder($local, self::text($body['name'] ?? null))), Response::HTTP_CREATED);
        });
    }

    #[Route('/move', name: 'move', methods: ['POST'])]
    public function move(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $this->throttle();
            $body = $this->body($request);
            $locals = [];
            foreach (self::ids($body['ids'] ?? null) as $id) {
                $locals[] = $this->sharedLocal($id) ?? throw new FileException($this->trans('La racine ne peut pas être déplacée.'));
            }
            $this->shared->move($locals, $this->sharedLocal(self::optionalText($body['targetId'] ?? null) ?? 'shared:'));

            return new Response(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $this->throttle();
            $groups = [];
            foreach (self::ids($this->body($request)['ids'] ?? null) as $id) {
                [$provider, $local] = $this->parse($id);
                if (null === $local) {
                    throw new FileException($this->trans('Ce dossier ne peut pas être supprimé.'));
                }
                $groups[$provider->key()][] = $local;
            }
            foreach ($groups as $key => $locals) {
                $this->providers->get($key)?->remove($locals);
            }

            return new Response(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/upload', name: 'upload', methods: ['POST'])]
    public function upload(Request $request): Response
    {
        return $this->guard(function () use ($request): JsonResponse {
            $this->throttle();
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                throw new FileException($this->trans('Aucun fichier reçu.'));
            }
            $folder = $request->request->get('folder');
            [$provider, $local] = $this->parse(\is_string($folder) && '' !== $folder ? $folder : 'shared:');

            return $this->json(self::entry($provider->key(), $provider->upload($local, $file)), Response::HTTP_CREATED);
        });
    }

    #[Route('/content/{id}', name: 'content', requirements: ['id' => 'shared:[A-Za-z0-9_-]{1,1400}'], methods: ['GET'])]
    public function content(string $id, #[MapQueryParameter] bool $download = false): Response
    {
        return $this->guard(function () use ($id, $download): Response {
            $file = $this->shared->content(substr($id, \strlen(SharedSpace::KEY) + 1));
            $response = new BinaryFileResponse($file['path'], headers: [
                'Content-Type' => $file['inline'] ? $file['type'] : 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'",
            ]);
            $response->setContentDisposition($download || !$file['inline'] ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE, $file['name'], self::asciiName($file['name']));
            $response->setPrivate();

            return $response;
        });
    }

    /** Renommage : en dernier (route générique `/{id}`). */
    #[Route('/{id}', name: 'rename', requirements: ['id' => self::ID], methods: ['PATCH'])]
    public function rename(string $id, Request $request): Response
    {
        return $this->guard(function () use ($id, $request): JsonResponse {
            $this->throttle();
            $local = $this->sharedLocal($id) ?? throw new FileException($this->trans('La racine ne peut pas être renommée.'));

            return $this->json(self::entry(SharedSpace::KEY, $this->shared->rename($local, self::text($this->body($request)['name'] ?? null))));
        });
    }

    /** @param callable(): Response $action */
    private function guard(callable $action): Response
    {
        try {
            return $action();
        } catch (FileException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->status);
        } catch (\JsonException|\TypeError|\ValueError) {
            return $this->error('Requête invalide.', Response::HTTP_BAD_REQUEST);
        } catch (\RuntimeException $e) {
            $this->logger->warning('Gestionnaire de fichiers : opération impossible.', ['error' => $e->getMessage()]);

            return $this->error('Opération impossible pour le moment.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** @return array{0: FileProvider, 1: ?string} */
    private function parse(string $id): array
    {
        if (1 !== preg_match('/^'.self::ID.'$/', $id)) {
            throw new FileException($this->trans('Élément introuvable.'), 404);
        }
        [$key, $local] = explode(':', $id, 2);
        $provider = $this->providers->get($key);
        if (null === $provider || !$provider->canView()) {
            throw new FileException($this->trans('Élément introuvable.'), 404);
        }

        return [$provider, '' === $local ? null : $local];
    }

    /** Création, renommage, déplacement : espace partagé seulement ; identifiant local (null : sa racine). */
    private function sharedLocal(string $id): ?string
    {
        [$provider, $local] = $this->parse('' === $id ? 'shared:' : $id);
        if (!$provider instanceof SharedSpace) {
            throw new FileException($this->trans('Action impossible dans ce dossier : seuls les fichiers de l’espace partagé se créent, se renomment et se déplacent librement.'));
        }

        return $local;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($body)) {
            throw new \JsonException();
        }
        $values = [];
        foreach ($body as $key => $value) {
            if (\is_string($key)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    private function throttle(): void
    {
        $limit = $this->limiter->create($this->getUser()?->getUserIdentifier() ?? 'anonymous')->consume();
        if (!$limit->isAccepted()) {
            throw new FileException($this->trans('Trop de requêtes : réessayez dans un instant.'), Response::HTTP_TOO_MANY_REQUESTS);
        }
    }

    /** @return list<string> */
    private static function ids(mixed $ids): array
    {
        if (!\is_array($ids) || [] === $ids || \count($ids) > self::MAX_IDS) {
            throw new \ValueError('ids');
        }
        $list = [];
        foreach ($ids as $id) {
            $list[] = \is_string($id) ? $id : throw new \ValueError('ids');
        }

        return $list;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \ValueError('name');
    }

    private static function optionalText(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : self::text($value);
    }

    /** @return array{create: bool, rename: bool, move: bool, remove: bool, upload: bool} */
    private static function can(bool $shared, ?FileListing $listing = null): array
    {
        return [
            'create' => $shared,
            'rename' => $shared,
            'move' => $shared,
            'remove' => null !== $listing && $listing->canRemove,
            'upload' => null !== $listing && $listing->canUpload,
        ];
    }

    /** @return array<string, mixed> */
    private static function entry(string $key, FileEntry $e): array
    {
        return array_filter([
            'id' => $key.':'.$e->id,
            'name' => $e->name,
            'kind' => $e->folder ? 'folder' : 'file',
            'mimeType' => $e->mimeType,
            'size' => $e->size,
            'modifiedAt' => $e->modifiedAt?->format(\DATE_ATOM),
            'url' => $e->url,
            'thumbnailUrl' => $e->thumbnailUrl,
            'width' => $e->width,
            'height' => $e->height,
        ], static fn (mixed $v): bool => null !== $v);
    }

    private static function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ ()-]/', '_', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));

        return '' === trim($ascii, '_. ') ? 'fichier' : $ascii;
    }
}
