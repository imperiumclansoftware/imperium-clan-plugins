<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\MessageHandler;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Message\CreateCelebrityMedia;
use Plugin\Imperium\Celebrities\Message\ImportCelebrityFromImmichAlbum;
use Plugin\Imperium\Celebrities\Message\SyncCelebrityImmichAlbum;
use Plugin\Imperium\Celebrities\Service\CelebrityImporter;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Crée la fiche d'une personne TMDB (ou reprend une fiche existante) pour un album Immich, rattache l'album puis met
 * en file l'import de ses photos. Un album déjà rattaché à une autre fiche, ou une fiche qui a déjà un autre album,
 * n'est pas modifié. Quota TMDB atteint : nouvel essai différé (MAX_ATTEMPTS fois).
 */
#[AsMessageHandler]
final readonly class ImportCelebrityFromImmichAlbumHandler
{
    private const int MAX_ATTEMPTS = 5;

    public function __construct(
        private EntityManagerInterface $em,
        private CelebrityImporter $importer,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImportCelebrityFromImmichAlbum $message): void
    {
        if (!Uuid::isValid($message->userId) || (null === $message->tmdbId) === (null === $message->celebrityId)) {
            return;
        }
        $this->em->clear();
        $user = $this->em->find(User::class, Uuid::fromString($message->userId));
        if (!$user instanceof User) {
            return;
        }
        $repository = $this->em->getRepository(Celebrity::class);
        $linked = $repository->findOneBy(['immichAlbumId' => $message->albumId]);
        if ($linked instanceof Celebrity) {
            $this->logger->info('Album Immich {album} déjà rattaché à la fiche {celebrity} : ignoré.', ['album' => $message->albumId, 'celebrity' => $linked->getId()->toRfc4122()]);

            return;
        }

        if (null !== $message->celebrityId) {
            $celebrity = Uuid::isValid($message->celebrityId) ? $this->em->find(Celebrity::class, Uuid::fromString($message->celebrityId)) : null;
            if (!$celebrity instanceof Celebrity) {
                return;
            }
        } else {
            try {
                $celebrity = $this->importer->importTmdb((int) $message->tmdbId, $user);
            } catch (TmdbException $e) {
                if (TmdbException::RATE_LIMITED === $e->kind && $message->attempt < self::MAX_ATTEMPTS) {
                    $this->bus->dispatch(
                        new ImportCelebrityFromImmichAlbum($message->albumId, $message->tmdbId, null, $message->userId, $message->media, $message->attempt + 1),
                        [new DelayStamp(15_000 * 2 ** $message->attempt)],
                    );

                    return;
                }
                $this->logger->warning('Fiche de la personne TMDB {tmdb} (album Immich {album}) impossible à créer : {error}', ['tmdb' => $message->tmdbId, 'album' => $message->albumId, 'error' => $e->getMessage()]);

                return;
            }
        }

        if (null !== $celebrity->getImmichAlbumId()) {
            $this->logger->info('La fiche {celebrity} a déjà un album Immich : album {album} non rattaché.', ['celebrity' => $celebrity->getId()->toRfc4122(), 'album' => $message->albumId]);

            return;
        }
        $celebrity->setImmichAlbumId($message->albumId);
        $this->em->flush();
        $id = $celebrity->getId()->toRfc4122();
        $this->bus->dispatch(new SyncCelebrityImmichAlbum($id, $message->userId));
        if ($message->media && null !== $message->tmdbId) {
            $this->bus->dispatch(new CreateCelebrityMedia($id, $message->userId));
        }
        $this->logger->info('Fiche {celebrity} rattachée à l’album Immich {album} : import des photos en file.', ['celebrity' => $id, 'album' => $message->albumId]);
    }
}
