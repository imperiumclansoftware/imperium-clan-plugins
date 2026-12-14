<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Security;

use App\Entity\User;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Accès à un téléchargement : son propriétaire (s'il a encore le droit « download »), ou un gestionnaire.
 * Attributs en majuscules : ils ne sont pas pris pour des codes de droits par le PermissionVoter du cœur.
 *
 * @extends Voter<string, MediaDownload>
 */
final class DownloadVoter extends Voter
{
    public const string VIEW = 'IMPERIUM_DOWNLOADER_VIEW';
    public const string EDIT = 'IMPERIUM_DOWNLOADER_EDIT';

    public function __construct(
        private readonly AccessDecisionManagerInterface $access,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::EDIT], true) && $subject instanceof MediaDownload;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        if ($this->access->decide($token, ['imperium.downloader.manage'])) {
            return true;
        }

        return $subject->getOwner()->getId()->equals($user->getId()) && $this->access->decide($token, ['imperium.downloader.download']);
    }
}
