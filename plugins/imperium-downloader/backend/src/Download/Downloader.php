<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use App\I18n\Translator;
use App\Plugin\Package\SafeZipExtractor;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Plugin\Imperium\Downloader\Platform\MediaUrl;
use Plugin\Imperium\Downloader\Platform\Tool;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Exécute un téléchargement dans le worker des tâches de fond (file plugin_jobs) : essaie les outils de la
 * plateforme dans l'ordre, suit l'avancement, s'arrête si le membre annule, range les fichiers et applique le quota.
 */
final class Downloader
{
    private const float POLL_SECONDS = 2.0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Library $library,
        private readonly Toolbox $toolbox,
        private readonly DownloaderSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function run(MediaDownload $download): void
    {
        $context = ['plugin' => DownloaderSettings::PLUGIN, 'download' => $download->getId()->toRfc4122(), 'platform' => $download->getPlatform()->value];
        if (!$this->settings->isEnabled($download->getPlatform())) {
            $download->fail(Translator::mark('Cette plateforme a été désactivée par l’administrateur.'));
            $this->em->flush();

            return;
        }

        $url = MediaUrl::parse($download->getUrl());
        $download->start();
        $this->em->flush();

        $work = $this->library->workDirectory($download);
        try {
            $outcome = $this->attempt($download, $url, $work);
            if ($outcome instanceof ToolFailure) {
                if (MediaDownload::CANCELLED !== $this->currentStatus($download)) {
                    $download->fail($outcome->message, $outcome->detail);
                    $this->logger->warning('Téléchargement de média échoué.', $context + ['reason' => $outcome->message]);
                }

                return;
            }

            $files = $this->library->store($download, $work.'/out');
            if ([] === $files) {
                $download->fail(Translator::mark('Aucun média trouvé dans cette publication.'));

                return;
            }
            $size = array_sum(array_column($files, 'size'));
            if ($this->library->usedBytes($download->getOwner()) + $size > $this->settings->userQuotaBytes()) {
                $this->library->remove($download);
                $download->fail(Translator::mark('Espace de stockage épuisé : supprimez d’anciens téléchargements.'));

                return;
            }
            $download->complete($files, $outcome['title'] ?? null, $outcome['author'] ?? null);
            $this->logger->info('Média téléchargé.', $context + ['files' => \count($files), 'bytes' => $size]);
        } catch (\Throwable $e) {
            $download->fail(Translator::mark('Téléchargement impossible.'), $e->getMessage());
            $this->logger->error('Erreur pendant un téléchargement de média.', $context + ['exception' => $e]);
        } finally {
            $this->library->removeWorkDirectory($download);
            if (MediaDownload::CANCELLED === $this->currentStatus($download)) {
                // Annulé pendant l'exécution : l'état en base l'emporte, les fichiers éventuels partent.
                $this->em->refresh($download);
                $this->library->remove($download);
            } else {
                $this->em->flush();
            }
        }
    }

    /** @return array{title?: string, author?: string}|ToolFailure */
    private function attempt(MediaDownload $download, MediaUrl $url, string $work): array|ToolFailure
    {
        $failure = new ToolFailure(Translator::mark('Aucun outil de téléchargement n’est installé sur le serveur.'));
        $tried = false;
        $cookies = $this->settings->cookies($download->getPlatform());
        $cookieFile = null === $cookies ? null : CookieJar::write($download->getPlatform(), $cookies, $work);
        $limits = ['maxHeight' => $this->settings->maxHeight(), 'maxFileSize' => $this->settings->maxFileSizeBytes(), 'maxDuration' => $this->settings->maxDurationSeconds(), 'compatible' => $this->settings->preferCompatible()];

        foreach ($download->getPlatform()->tools($download->getMode()) as $tool) {
            $executable = $this->toolbox->path($tool);
            if (null === $executable) {
                continue;
            }
            $out = $work.'/out';
            foreach (glob($out.'/*') ?: [] as $leftover) {
                SafeZipExtractor::removeTree($leftover);
            }
            $result = $this->execute($download, CommandBuilder::build($tool, $executable, $url, $download->getMode(), $out, $cookieFile, $limits), $work, $tool);
            if (!$result instanceof ToolFailure) {
                return $result;
            }
            // Le premier outil dit souvent « connexion requise », le second « aucune vidéo » : on garde le plus utile.
            $failure = $tried ? $failure->mostUseful($result) : $result;
            $tried = true;
            if ($result->final) {
                break;
            }
        }

        return $failure;
    }

    /**
     * @param list<string> $command
     *
     * @return array{title?: string, author?: string}|ToolFailure
     */
    private function execute(MediaDownload $download, array $command, string $work, Tool $tool): array|ToolFailure
    {
        $process = new Process($command, $work, ToolEnvironment::variables($work));
        $process->setTimeout($this->settings->jobTimeoutSeconds());
        $process->setIdleTimeout(300);
        $info = [];
        $lastProgress = null;
        $lastCheck = 0.0;
        $buffer = '';

        try {
            $process->start();
            while ($process->isRunning()) {
                usleep(250_000);
                $process->checkTimeout();
                $buffer = $this->readLines($buffer.$process->getIncrementalOutput(), $info, $lastProgress);
                if (microtime(true) - $lastCheck >= self::POLL_SECONDS) {
                    $lastCheck = microtime(true);
                    if (MediaDownload::CANCELLED === $this->currentStatus($download)) {
                        $process->stop(5);

                        return new ToolFailure(Translator::mark('Téléchargement annulé.'), final: true);
                    }
                    $this->saveProgress($download, $lastProgress);
                }
            }
            $this->readLines($buffer.$process->getIncrementalOutput()."\n", $info, $lastProgress);
        } catch (ProcessTimedOutException) {
            $process->stop(5);

            return new ToolFailure(Translator::mark('Délai dépassé : le téléchargement a pris trop de temps.'), final: true);
        }

        $errors = $process->getErrorOutput();
        $hasFiles = [] !== array_filter(glob($work.'/out/*') ?: [], is_file(...));
        if ($process->isSuccessful() && $hasFiles) {
            return Tool::GalleryDl === $tool ? GalleryMetadata::read($work.'/out') : $info;
        }
        // yt-dlp sort en 101 quand --max-downloads est atteint : les fichiers sont là.
        if (Tool::YtDlp === $tool && 101 === $process->getExitCode() && $hasFiles) {
            return $info;
        }

        return ToolFailure::fromOutput($errors."\n".$process->getOutput(), $hasFiles);
    }

    /**
     * Lit les lignes complètes ; renvoie le reste (ligne en cours d'écriture).
     *
     * @param array{title?: string, author?: string} $info
     */
    private function readLines(string $output, array &$info, ?int &$progress): string
    {
        $lines = explode("\n", $output);
        $rest = array_pop($lines);
        foreach ($lines as $line) {
            $this->readLine(trim($line), $info, $progress);
        }

        return mb_strlen($rest) > 65536 ? '' : $rest;
    }

    /** @param array{title?: string, author?: string} $info */
    private function readLine(string $line, array &$info, ?int &$progress): void
    {
        if (str_starts_with($line, CommandBuilder::PROGRESS_PREFIX)) {
            [$done, $total] = array_pad(explode('/', substr($line, \strlen(CommandBuilder::PROGRESS_PREFIX)), 2), 2, '');
            if (is_numeric($done) && is_numeric($total) && (float) $total > 0) {
                $progress = (int) max(0, min(99, floor((float) $done * 100 / (float) $total)));
            }
        } elseif (str_starts_with($line, CommandBuilder::INFO_PREFIX)) {
            $data = json_decode(substr($line, \strlen(CommandBuilder::INFO_PREFIX)), true);
            if (\is_array($data)) {
                $title = $data['title'] ?? null;
                $author = $data['uploader'] ?? $data['channel'] ?? null;
                if (\is_string($title) && '' !== $title && !isset($info['title'])) {
                    $info['title'] = $title;
                }
                if (\is_string($author) && '' !== $author && !isset($info['author'])) {
                    $info['author'] = $author;
                }
            }
        }
    }

    private function currentStatus(MediaDownload $download): ?string
    {
        $status = $this->connection()->fetchOne('SELECT status FROM plugin_imperium_downloader_download WHERE id = ?', [$download->getId()->toRfc4122()]);

        return \is_string($status) ? $status : null;
    }

    private function saveProgress(MediaDownload $download, ?int $progress): void
    {
        if (null !== $progress) {
            $this->connection()->executeStatement('UPDATE plugin_imperium_downloader_download SET progress = ? WHERE id = ? AND status = ?', [$progress, $download->getId()->toRfc4122(), MediaDownload::RUNNING]);
        }
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
