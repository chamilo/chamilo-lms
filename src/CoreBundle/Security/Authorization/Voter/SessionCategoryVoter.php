<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A session category is readable by the users subscribed, in any role, to a session of the category.
 *
 * @extends Voter<'VIEW', SessionCategory>
 */
class SessionCategoryVoter extends Voter
{
    public const string VIEW = 'VIEW';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return self::VIEW === $attribute && $subject instanceof SessionCategory;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User || null === $user->getId() || null === $subject->getId()) {
            return false;
        }

        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Session::class, 's')
            ->where('s.category = :category')
            ->andWhere(\sprintf(
                '(EXISTS (SELECT 1 FROM %s sru WHERE sru.session = s AND sru.user = :user)
                OR EXISTS (SELECT 1 FROM %s srcu WHERE srcu.session = s AND srcu.user = :user))',
                SessionRelUser::class,
                SessionRelCourseRelUser::class,
            ))
            ->setParameter('category', (int) $subject->getId())
            ->setParameter('user', (int) $user->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }
}
