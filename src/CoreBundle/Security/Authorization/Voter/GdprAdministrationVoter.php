<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Whether an administrator may act on the personal data or the legal consent of another user.
 *
 * @extends Voter<'GDPR_MANAGE_USER', User>
 */
final class GdprAdministrationVoter extends Voter
{
    public const MANAGE_USER = 'GDPR_MANAGE_USER';

    public function __construct(
        private readonly AccessUrlRepository $urlRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly Connection $connection,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_USER === $attribute && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || !$actor->isAdmin() || !$subject instanceof User) {
            return false;
        }

        if ($subject->isSoftDeleted() || $subject->isAdmin() || $subject->isSuperAdmin()
            || !$this->accessUrlScope->canEditUser($actor, $subject)
        ) {
            return false;
        }

        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        if ($actor->isSuperAdmin() && $this->accessUrlScope->isUnrestricted($actor)) {
            return true;
        }

        // Consent and account changes apply to the whole installation: the user must belong to this portal only.
        $url = $this->accessUrlHelper->getCurrent();

        return null !== $url
            && $this->urlRepository->isUrlActiveForUser($url, $subject)
            && false === $this->connection->fetchOne(
                'SELECT 1 FROM access_url_rel_user WHERE user_id = :user AND access_url_id <> :portal LIMIT 1',
                ['user' => $subject->getId(), 'portal' => $url->getId()],
            );
    }
}
