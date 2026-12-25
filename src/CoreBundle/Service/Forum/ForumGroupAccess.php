<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Additional read restriction for the forums of a group. A group forum, and often its threads, are
 * linked to the course only, so the group comes from the forum itself: the gid of the request can be
 * missing or name another group. This does not grant access: the resource links must still apply.
 */
final readonly class ForumGroupAccess
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ResourceAccessResolver $resourceAccessResolver,
    ) {}

    public function canAccessForum(CForum $forum, ?User $user): bool
    {
        $groupId = (int) $forum->getForumOfGroup();
        if ($groupId <= 0 || ($user instanceof User && $this->isTeacher($forum, $user))) {
            return true;
        }

        $group = $this->entityManager->getRepository(CGroup::class)->find($groupId);
        if (!$group instanceof CGroup) {
            return false;
        }

        if ($user instanceof User && $group->hasTutor($user)) {
            return true;
        }

        return match ($group->getForumState()) {
            // A public tool must not disclose an individual private forum to an outsider.
            CGroup::TOOL_PUBLIC => 'public' === $forum->getForumGroupPublicPrivate()
                || ($user instanceof User && $group->hasMember($user)),
            CGroup::TOOL_PRIVATE,
            CGroup::TOOL_PRIVATE_BETWEEN_USERS => $user instanceof User && $group->hasMember($user),
            default => false,
        };
    }

    public function canAccessNode(ResourceNode $node, ?User $user): bool
    {
        if (null === $node->getId()) {
            return true;
        }

        $forum = $this->findForumOfNode($node);

        return !$forum instanceof CForum || $this->canAccessForum($forum, $user);
    }

    /**
     * @return int[] the group forums of the course that are closed to the user
     */
    public function getDeniedForumIds(Course $course, ?User $user): array
    {
        $forums = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT f')
            ->from(CForum::class, 'f')
            ->innerJoin('f.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'link')
            ->andWhere('link.course = :course')
            ->andWhere("f.forumOfGroup NOT IN ('', '0')")
            ->setParameter('course', (int) $course->getId())
            ->getQuery()
            ->getResult()
        ;

        $deniedIds = [];
        foreach ($forums as $forum) {
            if (!$this->canAccessForum($forum, $user)) {
                $deniedIds[] = (int) $forum->getIid();
            }
        }

        return $deniedIds;
    }

    /**
     * The teachers of the course of the forum, and the coaches who read it from their session.
     */
    private function isTeacher(CForum $forum, User $user): bool
    {
        $roles = $user->getRoles();
        if (\in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, $roles, true)
            || \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER, $roles, true)
        ) {
            return true;
        }

        $node = $forum->getResourceNode();

        return $node instanceof ResourceNode && $this->resourceAccessResolver->teachesResourceCourse($node, $user);
    }

    private function findForumOfNode(ResourceNode $node): ?CForum
    {
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $criteria = ['resourceNode' => $ancestor];

            switch ($ancestor->getResourceType()->getTitle()) {
                case 'forums':
                    return $this->entityManager->getRepository(CForum::class)->findOneBy($criteria);

                case 'forum_threads':
                    return $this->entityManager->getRepository(CForumThread::class)->findOneBy($criteria)?->getForum();

                case 'forum_posts':
                    return $this->entityManager->getRepository(CForumPost::class)->findOneBy($criteria)?->getForum();

                case 'forum_attachments':
                    return $this->entityManager->getRepository(CForumAttachment::class)->findOneBy($criteria)?->getPost()->getForum();
            }
        }

        return null;
    }
}
