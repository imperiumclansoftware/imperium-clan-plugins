<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\MessageHandler;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityCredit;
use Plugin\Imperium\Celebrities\Message\CreateCelebrityMedia;
use Plugin\Imperium\Media\Api\MediaCatalog;
use Plugin\Imperium\Tmdb\Service\TmdbException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Crée les fiches Médias manquantes de la filmographie TMDB d'une célébrité, par lots de BATCH œuvres. Une œuvre
 * déjà présente dans Médias est seulement retrouvée ; une œuvre en échec est passée (elle reste créable à la main).
 */
#[AsMessageHandler]
final readonly class CreateCelebrityMediaHandler
{
    public const int BATCH = 10;
    private const int MAX_ATTEMPTS = 5;

    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ?MediaCatalog $media = null,
    ) {
    }

    public function __invoke(CreateCelebrityMedia $message): void
    {
        if (null === $this->media || !Uuid::isValid($message->celebrityId) || !Uuid::isValid($message->userId)) {
            return;
        }
        $this->em->clear();
        $celebrity = $this->em->find(Celebrity::class, Uuid::fromString($message->celebrityId));
        $user = $this->em->find(User::class, Uuid::fromString($message->userId));
        if (!$celebrity instanceof Celebrity || !$user instanceof User) {
            return;
        }

        $query = $this->em->createQueryBuilder()->select('c')->from(CelebrityCredit::class, 'c')
            ->where('c.celebrity = :celebrity')->andWhere('c.tmdbId IS NOT NULL')->andWhere('c.mediaId IS NULL')
            ->setParameter('celebrity', $celebrity->getId(), 'uuid')
            ->orderBy('c.id', 'ASC')->setMaxResults(self::BATCH + 1);
        if (null !== $message->after && Uuid::isValid($message->after)) {
            $query->andWhere('c.id > :after')->setParameter('after', Uuid::fromString($message->after), 'uuid');
        }
        /** @var list<CelebrityCredit> $credits */
        $credits = $query->getQuery()->getResult();
        $batch = \array_slice($credits, 0, self::BATCH);
        $known = $this->media->lookup(array_map(static fn (CelebrityCredit $c): array => [$c->getKind(), (int) $c->getTmdbId()], $batch));

        $after = $message->after;
        foreach ($batch as $credit) {
            if (!isset($known[$credit->getKind().':'.$credit->getTmdbId()])) {
                try {
                    $this->media->import($credit->getKind(), (int) $credit->getTmdbId(), $user);
                } catch (TmdbException $e) {
                    if (TmdbException::RATE_LIMITED === $e->kind && $message->attempt < self::MAX_ATTEMPTS) {
                        // Reprise à cette œuvre, plus tard.
                        $this->bus->dispatch(new CreateCelebrityMedia($message->celebrityId, $message->userId, $after, $message->attempt + 1), [new DelayStamp(15_000 * 2 ** $message->attempt)]);

                        return;
                    }
                    $this->logger->notice('Fiche Médias non créée depuis la filmographie.', ['tmdbId' => $credit->getTmdbId(), 'kind' => $credit->getKind(), 'error' => $e->getMessage()]);
                } catch (\InvalidArgumentException) {
                    // Type d'œuvre inconnu de Médias : ignorée.
                }
            }
            $after = $credit->getId()->toRfc4122();
        }

        if (\count($credits) > self::BATCH) {
            $this->bus->dispatch(new CreateCelebrityMedia($message->celebrityId, $message->userId, $after), [new DelayStamp(1_000)]);
        }
    }
}
