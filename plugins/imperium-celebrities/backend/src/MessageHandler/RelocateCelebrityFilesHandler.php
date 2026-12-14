<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\MessageHandler;

use Plugin\Imperium\Celebrities\Message\RelocateCelebrityFiles;
use Plugin\Imperium\Celebrities\Service\CelebrityLayout;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RelocateCelebrityFilesHandler
{
    public function __construct(
        private CelebrityLayout $layout,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(RelocateCelebrityFiles $message): void
    {
        if (!$this->layout->relocate()) {
            $this->bus->dispatch(new RelocateCelebrityFiles());
        }
    }
}
