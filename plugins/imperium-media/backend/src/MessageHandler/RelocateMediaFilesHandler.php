<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\MessageHandler;

use Plugin\Imperium\Media\Message\RelocateMediaFiles;
use Plugin\Imperium\Media\Service\MediaLayout;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RelocateMediaFilesHandler
{
    public function __construct(
        private MediaLayout $layout,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(RelocateMediaFiles $message): void
    {
        if (!$this->layout->relocate()) {
            $this->bus->dispatch(new RelocateMediaFiles());
        }
    }
}
