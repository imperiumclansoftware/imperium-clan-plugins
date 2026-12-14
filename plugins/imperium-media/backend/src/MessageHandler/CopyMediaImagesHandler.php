<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Message\CopyMediaImages;
use Plugin\Imperium\Media\Service\MediaGallery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class CopyMediaImagesHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaGallery $gallery,
    ) {
    }

    public function __invoke(CopyMediaImages $message): void
    {
        if (!Uuid::isValid($message->itemId)) {
            return;
        }
        $this->em->clear();
        $item = $this->em->find(MediaItem::class, Uuid::fromString($message->itemId));
        if ($item instanceof MediaItem) { // supprimée entre-temps : rien à faire
            $this->gallery->process($item, $message->attempt);
        }
    }
}
