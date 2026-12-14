<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Downloader\Download\DownloaderSettings;
use Plugin\Imperium\Downloader\Download\Library;
use Plugin\Imperium\Downloader\Download\Toolbox;
use Plugin\Imperium\Downloader\Dto\DownloadInput;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Plugin\Imperium\Downloader\Message\DownloadMediaMessage;
use Plugin\Imperium\Downloader\Platform\MediaUrl;
use Plugin\Imperium\Downloader\Platform\Mode;
use Plugin\Imperium\Downloader\Platform\Platform;
use Plugin\Imperium\Downloader\Platform\Tool;
use Plugin\Imperium\Downloader\Security\DownloadVoter;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** API du plugin, montée par le cœur sous /api/ext/imperium.downloader. */
final class DownloadController extends AbstractController
{
    use ApiErrors;

    private const int MAX_PAGE_SIZE = 50;
    private const int WIDGET_ACCOUNTS = 10;
    private const int MAX_ACCOUNTS = 100;
    private const string PERMISSION_DOWNLOAD = 'imperium.downloader.download';
    private const string PERMISSION_MANAGE = 'imperium.downloader.manage';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly Library $library,
        private readonly Toolbox $toolbox,
        private readonly DownloaderSettings $settings,
        private readonly CacheInterface $cache,
        #[Autowire(service: 'limiter.imperium_downloader_submit')] private readonly RateLimiterFactoryInterface $limiter,
        #[Autowire(service: 'monolog.logger.security')] private readonly LoggerInterface $audit,
    ) {
    }

    protected function translationDomain(): string
    {
        return DownloaderSettings::PLUGIN;
    }

    /** Plateformes ouvertes, limites et utilisation de l'espace ; état des outils pour les gestionnaires. */
    #[Route('/status', name: 'status', methods: ['GET'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function status(#[CurrentUser] User $user): JsonResponse
    {
        $tools = $this->toolbox->status();
        $output = [
            'ready' => $tools[Tool::YtDlp->value]['available'] || $tools[Tool::GalleryDl->value]['available'],
            'audio' => $tools[Tool::YtDlp->value]['available'] && $tools[Tool::Ffmpeg->value]['available'],
            'platforms' => array_map(fn (Platform $p): array => ['id' => $p->value, 'label' => $p->label(), 'cookies' => null !== $this->settings->cookies($p)], $this->settings->enabledPlatforms()),
            'usedBytes' => $this->library->usedBytes($user),
            'quotaBytes' => $this->settings->userQuotaBytes(),
            'maxFileSizeBytes' => $this->settings->maxFileSizeBytes(),
            'retentionDays' => $this->settings->retentionDays(),
            'dailyLimit' => $this->settings->dailyLimit(),
        ];
        if ($this->isGranted(self::PERMISSION_MANAGE)) {
            $output['tools'] = $tools;
        }

        return $this->json($output);
    }

    #[Route('/downloads', name: 'list', methods: ['GET'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryParameter] string $scope = 'mine',
        #[MapQueryParameter] string $status = '',
        #[MapQueryParameter] string $platform = '',
        #[MapQueryParameter] string $author = '',
        #[MapQueryParameter] bool $unknownAuthor = false,
        #[MapQueryParameter] int $page = 1,
        #[MapQueryParameter] int $size = 20,
    ): JsonResponse {
        $this->purgeIfDue();
        $size = max(1, min($size, self::MAX_PAGE_SIZE));
        $page = max(1, min($page, 10000));
        $all = 'all' === $scope;
        if ($all && !$this->isGranted(self::PERMISSION_MANAGE)) {
            throw $this->createAccessDeniedException();
        }

        $qb = $this->em->getRepository(MediaDownload::class)->createQueryBuilder('d')->join('d.owner', 'o')->addSelect('o');
        if (!$all) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $user);
        }
        // Nombre de téléchargements par réseau social (onglets), avant le filtre de plateforme.
        $counts = array_fill_keys(array_map(static fn (Platform $p): string => $p->value, Platform::cases()), 0);
        foreach ((clone $qb)->select('d.platform AS platform', 'COUNT(d.id) AS n')->resetDQLPart('join')->groupBy('d.platform')->getQuery()->getArrayResult() as $row) {
            $platformValue = \is_array($row) ? ($row['platform'] ?? null) : null;
            $key = $platformValue instanceof Platform ? $platformValue->value : (\is_string($platformValue) ? $platformValue : null);
            $count = \is_array($row) ? ($row['n'] ?? null) : null;
            if (null !== $key && isset($counts[$key]) && is_numeric($count)) {
                $counts[$key] = (int) $count;
            }
        }
        $filter = Platform::tryFrom($platform);
        if (null !== $filter) {
            $qb->andWhere('d.platform = :platform')->setParameter('platform', $filter);
        }
        // Comptes (auteurs) du réseau affiché, les plus fournis d'abord : regroupement de la bibliothèque par compte.
        $accounts = [];
        $rows = (clone $qb)->select('d.author AS author', 'COUNT(d.id) AS n')->resetDQLPart('join')
            ->andWhere('d.status = :done')->setParameter('done', MediaDownload::DONE)
            ->groupBy('d.author')->orderBy('n', 'DESC')->addOrderBy('d.author', 'ASC')->setMaxResults(self::MAX_ACCOUNTS)->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $name = \is_array($row) ? ($row['author'] ?? null) : null;
            $count = \is_array($row) ? ($row['n'] ?? null) : null;
            if ((null === $name || \is_string($name)) && is_numeric($count)) {
                $accounts[] = ['author' => $name, 'count' => (int) $count];
            }
        }
        if ($unknownAuthor) {
            $qb->andWhere('d.author IS NULL');
        } elseif ('' !== $author) {
            $qb->andWhere('d.author = :author')->setParameter('author', mb_substr($author, 0, 200));
        }
        if (\in_array($status, [MediaDownload::QUEUED, MediaDownload::RUNNING, MediaDownload::DONE, MediaDownload::FAILED, MediaDownload::CANCELLED], true)) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        } elseif ('active' === $status) {
            $qb->andWhere('d.status IN (:active)')->setParameter('active', MediaDownload::ACTIVE);
        }
        $total = (int) (clone $qb)->select('COUNT(d.id)')->resetDQLPart('join')->getQuery()->getSingleScalarResult();
        /** @var list<MediaDownload> $items */
        $items = $qb->orderBy('d.createdAt', 'DESC')->addOrderBy('d.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)->setMaxResults($size)->getQuery()->getResult();

        return $this->json(['items' => array_map($this->output(...), $items), 'total' => $total, 'page' => $page, 'counts' => $counts, 'accounts' => $accounts]);
    }

    /**
     * Widget « Derniers comptes » : le dernier téléchargement terminé de chacun des comptes (auteurs) les plus
     * récemment téléchargés d'un réseau, avec le nombre de publications du compte. Même portée que la bibliothèque.
     */
    #[Route('/widget/latest-accounts', name: 'widget_latest', methods: ['GET'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function latestAccounts(
        #[CurrentUser] User $user,
        #[MapQueryParameter] string $scope = 'mine',
        #[MapQueryParameter] string $platform = '',
        #[MapQueryParameter] int $limit = self::WIDGET_ACCOUNTS,
    ): JsonResponse {
        $limit = max(1, min($limit, self::WIDGET_ACCOUNTS));
        $all = 'all' === $scope;
        if ($all && !$this->isGranted(self::PERMISSION_MANAGE)) {
            throw $this->createAccessDeniedException();
        }
        $repository = $this->em->getRepository(MediaDownload::class);
        $base = $repository->createQueryBuilder('d')
            ->andWhere('d.status = :done')->setParameter('done', MediaDownload::DONE)
            ->andWhere('d.author IS NOT NULL');
        if (!$all) {
            $base->andWhere('d.owner = :owner')->setParameter('owner', $user);
        }
        $filter = Platform::tryFrom($platform);
        if (null !== $filter) {
            $base->andWhere('d.platform = :platform')->setParameter('platform', $filter);
        }

        $accounts = [];
        $rows = (clone $base)->select('d.author AS author', 'MAX(d.createdAt) AS latest', 'COUNT(d.id) AS n')
            ->groupBy('d.author')->orderBy('latest', 'DESC')->addOrderBy('d.author', 'ASC')
            ->setMaxResults($limit)->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $author = \is_array($row) ? ($row['author'] ?? null) : null;
            $count = \is_array($row) ? ($row['n'] ?? null) : null;
            if (!\is_string($author) || !is_numeric($count)) {
                continue;
            }
            /** @var MediaDownload|null $latest */
            $latest = (clone $base)->join('d.owner', 'o')->addSelect('o')
                ->andWhere('d.author = :author')->setParameter('author', $author)
                ->orderBy('d.createdAt', 'DESC')->addOrderBy('d.id', 'DESC')
                ->setMaxResults(1)->getQuery()->getOneOrNullResult();
            if (null !== $latest) {
                $accounts[] = ['author' => $author, 'count' => (int) $count, 'download' => $this->output($latest)];
            }
        }

        return $this->json(['accounts' => $accounts]);
    }

    #[Route('/downloads', name: 'create', methods: ['POST'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] DownloadInput $input): JsonResponse
    {
        if (!$this->limiter->create($user->getId()->toRfc4122())->consume()->isAccepted()) {
            return $this->error('Trop de liens ajoutés : réessayez dans quelques minutes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $url = MediaUrl::parse($input->url);
        } catch (\InvalidArgumentException $e) {
            // Messages sources marqués dans MediaUrl (Translator::mark).
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->settings->isEnabled($url->platform)) {
            return $this->error('Les téléchargements depuis {platform} sont désactivés sur ce site.', Response::HTTP_UNPROCESSABLE_ENTITY, ['platform' => $url->platform->label()]);
        }
        $mode = Mode::from($input->mode);

        $repository = $this->em->getRepository(MediaDownload::class);
        $active = (int) $repository->createQueryBuilder('d')->select('COUNT(d.id)')
            ->where('d.owner = :owner')->andWhere('d.status IN (:active)')
            ->setParameter('owner', $user)->setParameter('active', MediaDownload::ACTIVE)
            ->getQuery()->getSingleScalarResult();
        if ($active >= $this->settings->maxActive()) {
            return $this->error('Vous avez déjà {count} téléchargements en attente : patientez qu’ils se terminent.', Response::HTTP_CONFLICT, ['count' => $active]);
        }
        $today = (int) $repository->createQueryBuilder('d')->select('COUNT(d.id)')
            ->where('d.owner = :owner')->andWhere('d.createdAt >= :since')
            ->setParameter('owner', $user)->setParameter('since', new \DateTimeImmutable('-24 hours'))
            ->getQuery()->getSingleScalarResult();
        if ($today >= $this->settings->dailyLimit()) {
            return $this->error('Limite de {count} téléchargements par 24 heures atteinte.', Response::HTTP_TOO_MANY_REQUESTS, ['count' => $this->settings->dailyLimit()]);
        }
        if ($this->library->usedBytes($user) >= $this->settings->userQuotaBytes()) {
            return $this->error('Espace de stockage épuisé : supprimez d’anciens téléchargements.', Response::HTTP_CONFLICT);
        }

        $download = new MediaDownload($user, $url->url, $url->platform, $mode);
        $this->em->persist($download);
        $this->em->flush();
        $this->bus->dispatch(new DownloadMediaMessage($download->getId()->toRfc4122()));

        return $this->json($this->output($download), Response::HTTP_CREATED);
    }

    #[Route('/downloads/{id}', name: 'show', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $download = $this->find($id, DownloadVoter::VIEW);

        return $this->json($this->output($download));
    }

    #[Route('/downloads/{id}/cancel', name: 'cancel', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function cancel(string $id): JsonResponse
    {
        $download = $this->find($id, DownloadVoter::EDIT);
        if (!$download->isActive()) {
            return $this->error('Ce téléchargement est déjà terminé.', Response::HTTP_CONFLICT);
        }
        // Le worker relit l'état toutes les deux secondes et arrête l'outil.
        $download->cancel();
        $this->em->flush();

        return $this->json($this->output($download));
    }

    #[Route('/downloads/{id}/retry', name: 'retry', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function retry(string $id): JsonResponse
    {
        $download = $this->find($id, DownloadVoter::EDIT);
        if (!\in_array($download->getStatus(), [MediaDownload::FAILED, MediaDownload::CANCELLED], true)) {
            return $this->error('Seul un téléchargement échoué ou annulé peut être relancé.', Response::HTTP_CONFLICT);
        }
        if (!$this->settings->isEnabled($download->getPlatform())) {
            return $this->error('Les téléchargements depuis {platform} sont désactivés sur ce site.', Response::HTTP_UNPROCESSABLE_ENTITY, ['platform' => $download->getPlatform()->label()]);
        }
        $this->library->remove($download);
        $download->requeue();
        $this->em->flush();
        $this->bus->dispatch(new DownloadMediaMessage($download->getId()->toRfc4122()));

        return $this->json($this->output($download));
    }

    #[Route('/downloads/{id}', name: 'delete', requirements: ['id' => Requirement::UUID_V7], methods: ['DELETE'])]
    public function delete(string $id, #[CurrentUser] User $user): Response
    {
        $download = $this->find($id, DownloadVoter::EDIT);
        if (MediaDownload::RUNNING === $download->getStatus()) {
            return $this->error('Annulez d’abord ce téléchargement en cours.', Response::HTTP_CONFLICT);
        }
        if (!$download->getOwner()->getId()->equals($user->getId())) {
            $this->audit->notice('Téléchargement de média d’un autre membre supprimé.', ['plugin' => DownloaderSettings::PLUGIN, 'by' => $user->getUserIdentifier(), 'download' => $id]);
        }
        $this->library->remove($download);
        $this->em->remove($download);
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Fichier de la bibliothèque : en pièce jointe, ou affiché dans la page (?inline=1) pour l'aperçu. */
    /** Retire un média d'une publication qui en compte plusieurs (le dernier : supprimer le téléchargement). */
    #[Route('/downloads/{id}/files/{file}', name: 'file_delete', requirements: ['id' => Requirement::UUID_V7, 'file' => Requirement::UUID_V4], methods: ['DELETE'])]
    public function deleteFile(string $id, string $file, #[CurrentUser] User $user): JsonResponse
    {
        $download = $this->find($id, DownloadVoter::EDIT);
        if (MediaDownload::DONE !== $download->getStatus() || null === $download->findFile($file)) {
            throw $this->createNotFoundException();
        }
        $removed = $download->removeFile($file);
        if (null === $removed) {
            return $this->error('C’est le dernier média de cette publication : supprimez le téléchargement.', Response::HTTP_CONFLICT);
        }
        if (!$download->getOwner()->getId()->equals($user->getId())) {
            $this->audit->notice('Média du téléchargement d’un autre membre supprimé.', ['plugin' => DownloaderSettings::PLUGIN, 'by' => $user->getUserIdentifier(), 'download' => $id]);
        }
        $this->em->flush();
        $this->library->removeFile($download, $removed);

        return $this->json($this->output($download));
    }

    #[Route('/downloads/{id}/files/{file}', name: 'file', requirements: ['id' => Requirement::UUID_V7, 'file' => Requirement::UUID_V4], methods: ['GET'])]
    public function serveFile(string $id, string $file, #[MapQueryParameter] bool $inline = false): Response
    {
        $download = $this->find($id, DownloadVoter::VIEW);
        $meta = $download->findFile($file);
        $path = $this->library->filePath($download, $file);
        if (null === $meta || null === $path) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path, Response::HTTP_OK, [
            'Content-Type' => $meta['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ], false, null, false, false);
        $response->setContentDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $meta['name'],
            self::asciiFallback($meta['name']),
        );

        return $response;
    }

    private function find(string $id, string $attribute): MediaDownload
    {
        $download = $this->em->find(MediaDownload::class, Uuid::fromString($id)) ?? throw $this->createNotFoundException();
        // 404 plutôt que 403 : on ne révèle pas l'existence du téléchargement d'un autre membre.
        if (!$this->isGranted($attribute, $download)) {
            throw $this->createNotFoundException();
        }

        return $download;
    }

    private function purgeIfDue(): void
    {
        $this->cache->get('imperium_downloader.purge', function (ItemInterface $item): bool {
            $item->expiresAfter(3600);
            $this->library->purge();

            return true;
        });
    }

    /** @return array<string, mixed> */
    private function output(MediaDownload $download): array
    {
        $manager = $this->isGranted(self::PERMISSION_MANAGE);
        $id = $download->getId()->toRfc4122();

        return [
            'id' => $id,
            'url' => $download->getUrl(),
            'platform' => $download->getPlatform()->value,
            'mode' => $download->getMode()->value,
            'status' => $download->getStatus(),
            'progress' => $download->getProgress(),
            'title' => $download->getTitle(),
            'author' => $download->getAuthor(),
            'error' => null === $download->getError() ? null : $this->trans($download->getError()),
            'errorDetail' => $manager ? $download->getErrorDetail() : null,
            'files' => array_map(static fn (array $f): array => [
                'id' => $f['id'],
                'name' => $f['name'],
                'mime' => $f['mime'],
                'size' => $f['size'],
                'kind' => explode('/', $f['mime'])[0],
                'href' => '/api/ext/'.DownloaderSettings::PLUGIN.'/downloads/'.$id.'/files/'.$f['id'],
            ], $download->getFiles()),
            'totalSize' => $download->getTotalSize(),
            'owner' => $manager ? $download->getOwner()->getDisplayName() : null,
            'createdAt' => $download->getCreatedAt()->format(\DATE_ATOM),
            'finishedAt' => $download->getFinishedAt()?->format(\DATE_ATOM),
            'expiresAt' => $download->getFinishedAt()?->modify('+'.$this->settings->retentionDays().' days')->format(\DATE_ATOM),
        ];
    }

    private static function asciiFallback(string $name): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._\-]+/', '_', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)) ?? 'media';

        return '' === trim($ascii, '_.') ? 'media.'.pathinfo($name, \PATHINFO_EXTENSION) : $ascii;
    }
}
