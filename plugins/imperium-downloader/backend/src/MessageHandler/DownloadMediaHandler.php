<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Downloader\Download\Downloader;
use Plugin\Imperium\Downloader\Download\Library;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Plugin\Imperium\Downloader\Message\DownloadMediaMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class DownloadMediaHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private Downloader $downloader,
        private Library $library,
    ) {
    }

    public function __invoke(DownloadMediaMessage $message): void
    {
        if (!Uuid::isValid($message->downloadId)) {
            return;
        }
        $this->em->clear();
        $download = $this->em->find(MediaDownload::class, Uuid::fromString($message->downloadId));
        // Supprimé, annulé ou déjà traité entre-temps : rien à faire.
        if ($download instanceof MediaDownload && MediaDownload::QUEUED === $download->getStatus()) {
            $this->downloader->run($download);
        }
        $this->library->purge();
    }
}
