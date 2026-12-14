<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityImage;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class ImportCelebrityImageHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private Gallery $gallery,
    ) {
    }

    public function __invoke(ImportCelebrityImage $message): void
    {
        if (!Uuid::isValid($message->imageId)) {
            return;
        }
        $this->em->clear();
        $image = $this->em->find(CelebrityImage::class, Uuid::fromString($message->imageId));
        // Supprimée ou déjà traitée entre-temps : rien à faire.
        if ($image instanceof CelebrityImage && CelebrityImage::PENDING === $image->getStatus()) {
            $this->gallery->process($image, $message->attempt);
        }
    }
}
