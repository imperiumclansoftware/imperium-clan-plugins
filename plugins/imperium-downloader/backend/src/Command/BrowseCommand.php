<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Command;

use Plugin\Imperium\Downloader\Browse\AccountBrowser;
use Plugin\Imperium\Downloader\Browse\BrowseException;
use Plugin\Imperium\Downloader\Platform\AccountUrl;
use Plugin\Imperium\Downloader\Platform\Platform;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Diagnostic des réglages (outils, cookies) : liste les publications d'un compte comme la page « Parcourir un compte ». */
#[AsCommand(name: 'imperium-downloader:browse', description: 'Liste les publications récentes d’un compte public (diagnostic).')]
final class BrowseCommand
{
    public function __construct(
        private readonly AccountBrowser $browser,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Lien du profil, ou nom avec --platform')] string $account,
        #[Option('instagram, facebook, tiktok ou youtube')] string $platform = '',
        #[Option('Page (12 publications par page)')] int $page = 1,
    ): int {
        try {
            $url = AccountUrl::parse($account, Platform::tryFrom($platform));
            $listing = $this->browser->page($url, $page);
        } catch (\InvalidArgumentException|BrowseException $e) {
            $io->error($e->getMessage().($e instanceof BrowseException && null !== $e->detail ? "\n".$e->detail : ''));

            return Command::FAILURE;
        }

        $io->title(\sprintf('%s %s — %s', $url->platform->label(), $url->name, $listing['title'] ?? ''));
        $io->table(['Date', 'Type', 'Titre', 'Lien'], array_map(static fn (array $p): array => [
            $p['date'] ?? '',
            $p['kind'].($p['count'] > 1 ? ' ×'.$p['count'] : ''),
            mb_strimwidth($p['title'] ?? '', 0, 50, '…'),
            $p['url'],
        ], $listing['posts']));
        $io->writeln($listing['hasMore'] ? 'Page suivante disponible.' : 'Dernière page.');

        return Command::SUCCESS;
    }
}
