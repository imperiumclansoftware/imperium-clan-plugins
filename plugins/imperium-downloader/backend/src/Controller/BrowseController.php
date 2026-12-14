<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Controller;

use App\Controller\ApiErrors;
use App\Entity\User;
use Plugin\Imperium\Downloader\Browse\AccountBrowser;
use Plugin\Imperium\Downloader\Browse\BrowseException;
use Plugin\Imperium\Downloader\Browse\ThumbnailFetcher;
use Plugin\Imperium\Downloader\Browse\ThumbnailSigner;
use Plugin\Imperium\Downloader\Download\DownloaderSettings;
use Plugin\Imperium\Downloader\Platform\AccountUrl;
use Plugin\Imperium\Downloader\Platform\Platform;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Parcours des publications d'un compte public (aperçu sans téléchargement) et relais de leurs vignettes. */
final class BrowseController extends AbstractController
{
    use ApiErrors;

    private const string PERMISSION_DOWNLOAD = 'imperium.downloader.download';
    private const string PERMISSION_MANAGE = 'imperium.downloader.manage';

    public function __construct(
        private readonly AccountBrowser $browser,
        private readonly ThumbnailSigner $signer,
        private readonly ThumbnailFetcher $fetcher,
        private readonly DownloaderSettings $settings,
        #[Autowire(service: 'limiter.imperium_downloader_browse')] private readonly RateLimiterFactoryInterface $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    protected function translationDomain(): string
    {
        return DownloaderSettings::PLUGIN;
    }

    #[Route('/accounts', name: 'browse', methods: ['GET'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function browse(
        #[CurrentUser] User $user,
        #[MapQueryParameter] string $account = '',
        #[MapQueryParameter] string $platform = '',
        #[MapQueryParameter] int $page = 1,
    ): JsonResponse {
        try {
            $url = AccountUrl::parse($account, Platform::tryFrom($platform));
        } catch (\InvalidArgumentException $e) {
            // Messages sources marqués dans AccountUrl (Translator::mark).
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->settings->isEnabled($url->platform)) {
            return $this->error('Les téléchargements depuis {platform} sont désactivés sur ce site.', Response::HTTP_UNPROCESSABLE_ENTITY, ['platform' => $url->platform->label()]);
        }
        // Chaque page non mise en cache lance un outil externe : le nombre de parcours est limité par membre.
        if (!$this->limiter->create($user->getId()->toRfc4122())->consume()->isAccepted()) {
            return $this->error('Trop de comptes parcourus : réessayez dans quelques minutes.', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $page = max(1, min($page, AccountBrowser::MAX_PAGE));

        try {
            $listing = $this->browser->page($url, $page);
        } catch (BrowseException $e) {
            $this->logger->info('Parcours de compte impossible.', ['plugin' => DownloaderSettings::PLUGIN, 'platform' => $url->platform->value, 'reason' => $e->getMessage()]);
            $body = ['error' => $this->trans($e->getMessage())];
            if ($this->isGranted(self::PERMISSION_MANAGE) && null !== $e->detail) {
                $body['detail'] = $e->detail;
            }

            return $this->json($body, Response::HTTP_BAD_GATEWAY);
        }

        return $this->json([
            'account' => ['platform' => $url->platform->value, 'name' => $url->name, 'title' => $listing['title'], 'url' => $url->profileUrl],
            'page' => $page,
            'hasMore' => $listing['hasMore'],
            'posts' => array_map(fn (array $post): array => [
                ...$post,
                'thumbnail' => null === $post['thumbnail'] ? null : '/api/ext/'.DownloaderSettings::PLUGIN.'/thumbnail?t='.$this->signer->sign($post['thumbnail']),
            ], $listing['posts']),
        ]);
    }

    #[Route('/thumbnail', name: 'thumbnail', methods: ['GET'])]
    #[IsGranted(self::PERMISSION_DOWNLOAD)]
    public function thumbnail(#[MapQueryParameter] string $t = ''): Response
    {
        $url = \strlen($t) <= 8192 ? $this->signer->verify($t) : null;
        $image = null === $url ? null : $this->fetcher->fetch($url);
        if (null === $image) {
            throw $this->createNotFoundException();
        }

        return new Response($image['body'], Response::HTTP_OK, [
            'Content-Type' => $image['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age='.ThumbnailSigner::TTL,
        ]);
    }
}
