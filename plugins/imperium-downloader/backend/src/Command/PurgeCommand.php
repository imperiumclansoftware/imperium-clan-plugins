<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Command;

use Plugin\Imperium\Downloader\Download\Library;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Purge planifiable (cron) ; elle a aussi lieu après chaque téléchargement et au plus une fois par heure à la consultation. */
#[AsCommand(name: 'imperium-downloader:purge', description: 'Efface les téléchargements de médias expirés et les fichiers orphelins.')]
final class PurgeCommand
{
    public function __construct(
        private readonly Library $library,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(\sprintf('%d téléchargement(s) expiré(s) effacé(s).', $this->library->purge()));

        return Command::SUCCESS;
    }
}
