<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Œuvre de la filmographie d'une célébrité. Source « tmdb » : copiée de TMDB à chaque actualisation (remplacée) ;
 * source « manual » : rattachement à la main à une fiche Médias. Le lien vers la fiche Médias d'une œuvre TMDB est
 * retrouvé à l'affichage (kind + tmdbId) ; mediaId n'est renseigné que pour les rattachements manuels. Pas de clé
 * étrangère vers Médias : ce plugin est facultatif.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_celebrities_credit')]
#[ORM\Index(name: 'plugin_imperium_celebrities_credit_celebrity', columns: ['celebrity_id'])]
#[ORM\Index(name: 'plugin_imperium_celebrities_credit_work', columns: ['kind', 'tmdb_id'])]
#[ORM\Index(name: 'plugin_imperium_celebrities_credit_media', columns: ['media_id'])]
class CelebrityCredit
{
    public const string TMDB = 'tmdb';
    public const string MANUAL = 'manual';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Celebrity $celebrity,
        #[ORM\Column(length: 10)]
        private string $source,
        #[ORM\Column(length: 10)]
        private string $kind,
        #[ORM\Column(length: 300)]
        private string $title,
        #[ORM\Column(nullable: true)]
        private ?int $tmdbId = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $mediaId = null,
        #[ORM\Column(length: 10, nullable: true)]
        private ?string $date = null,
        #[ORM\Column(type: Types::JSON)]
        private array $roles = [],
        #[ORM\Column(length: 80, nullable: true)]
        private ?string $posterPath = null,
        #[ORM\Column(nullable: true)]
        private ?float $vote = null,
        #[ORM\Column]
        private int $votes = 0,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCelebrity(): Celebrity
    {
        return $this->celebrity;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getTmdbId(): ?int
    {
        return $this->tmdbId;
    }

    public function getMediaId(): ?Uuid
    {
        return $this->mediaId;
    }

    public function getDate(): ?string
    {
        return $this->date;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPosterPath(): ?string
    {
        return $this->posterPath;
    }

    public function getVote(): ?float
    {
        return $this->vote;
    }

    public function getVotes(): int
    {
        return $this->votes;
    }
}
