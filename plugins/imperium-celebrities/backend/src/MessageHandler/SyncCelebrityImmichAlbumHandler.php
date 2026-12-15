<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\MessageHandler;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Celebrities\Service\GalleryException;
use Plugin\Imperium\Immich\Service\ImmichException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Importe l'album Immich rattaché à une fiche (Gallery::syncImmichAlbum) : les copies d'images sont ensuite mises en
 * file une par une. Un album détaché, un plugin Immich inactif ou injoignable arrête l'import (journalisé, sans
 * nouvelle tentative : le membre peut le relancer).
 */
#[AsMessageHandler]
final readonly class SyncCelebrityImmichAlbumHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private Gallery $gallery,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SyncCelebrityImmichAlbum $message): void
    {
        if (!Uuid::isValid($message->celebrityId) || !Uuid::isValid($message->userId)) {
            return;
        }
        $this->em->clear();
        $celebrity = $this->em->find(Celebrity::class, Uuid::fromString($message->celebrityId));
        if (!$celebrity instanceof Celebrity) {
            return;
        }
        $user = $this->em->find(User::class, Uuid::fromString($message->userId));
        try {
            $result = $this->gallery->syncImmichAlbum($celebrity, $user instanceof User ? $user : null);
        } catch (GalleryException|ImmichException $e) {
            $this->logger->warning('Import de l’album Immich de la fiche {celebrity} impossible : {error}', ['celebrity' => $message->celebrityId, 'error' => $e->getMessage()]);

            return;
        }
        $this->logger->info('Album Immich de la fiche {celebrity} : {created} ajoutée(s), {updated} recopiée(s), {unchanged} à jour, {full} refusée(s) (galerie pleine).', [
            'celebrity' => $message->celebrityId,
            'created' => \count($result['created']),
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'full' => $result['full'],
        ]);
    }
}
