<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Entity;

use App\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** Célébrité suivie par un membre (identifiant TMDB + nom et photo gardés pour afficher la liste sans appel à TMDB). */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_imperium_celebrities_follow')]
#[ORM\UniqueConstraint(name: 'plugin_imperium_celebrities_follow_unique', columns: ['user_id', 'tmdb_id'])]
class FollowedCelebrity
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column]
        private int $tmdbId,
        #[ORM\Column(length: 200)]
        private string $name,
        #[ORM\Column(length: 80, nullable: true)]
        private ?string $profilePath,
        #[ORM\Column(length: 40)]
        private string $department,
    ) {
        $this->id = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
    }

    /** Nom et photo rafraîchis à chaque consultation de la fiche. */
    public function refresh(string $name, ?string $profilePath, string $department): void
    {
        $this->name = $name;
        $this->profilePath = $profilePath;
        $this->department = $department;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getTmdbId(): int
    {
        return $this->tmdbId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getProfilePath(): ?string
    {
        return $this->profilePath;
    }

    public function getDepartment(): string
    {
        return $this->department;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
