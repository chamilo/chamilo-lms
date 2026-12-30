<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseGroupToolAccessHelper;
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
        private CourseGroupToolAccessHelper $groupToolAccess,
        private CidReqHelper $cidReqHelper,
    ) {}

    /**
     * @param ResourceNode|null $openedNode the thread, post or attachment that the user opens, if any
     */
    public function canAccessForum(CForum $forum, ?User $user, ?ResourceNode $openedNode = null): bool
    {
        $groupId = (int) $forum->getForumOfGroup();
        if ($groupId <= 0 || ($user instanceof User && $this->isTeacher($forum, $user, $openedNode))) {
            return true;
        }

        $group = $this->entityManager->getRepository(CGroup::class)->find($groupId);
        if (!$group instanceof CGroup) {
            return false;
        }

        if ($user instanceof User && $group->hasTutor($user)) {
            return true;
        }

        // A public tool must not disclose an individual private forum to an outsider.
        return $this->groupToolAccess->isToolOpenTo($user, $group, CourseGroupTool::FORUM)
            && ('public' === $forum->getForumGroupPublicPrivate() || ($user instanceof User && $group->hasMember($user)));
    }

    public function canAccessNode(ResourceNode $node, ?User $user): bool
    {
        if (null === $node->getId()) {
            return true;
        }

        $content = $this->findForumContent($node);
        if (null === $content) {
            return true;
        }

        $forum = $content instanceof CForum ? $content : $content->getForum();
        if (null === $forum) {
            // Deleting a group deletes its forum but not the posts, and nothing tells their group anymore.
            return $user instanceof User && $this->resourceAccessResolver->teachesResourceCourse($node, $user);
        }

        return $this->canAccessForum($forum, $user, $node);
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
     * The teachers of the course of the forum, and the coaches who read it from their session. A file is opened
     * without a course in the URL, so the session can also come from the opened node.
     */
    public function isTeacher(CForum $forum, User $user, ?ResourceNode $openedNode = null): bool
    {
        $forumNode = $forum->getResourceNode();
        $courseId = $this->cidReqHelper->getDoctrineCourseEntity()?->getId();
        foreach ($forumNode?->getResourceLinks() ?? [] as $link) {
            // Teaching the course of the request says nothing about a forum of another course.
            if (null !== $courseId && $link->getCourse()?->getId() === $courseId) {
                if ($this->teachesCurrentCourse($user)) {
                    return true;
                }

                break;
            }
        }

        foreach ([$forumNode, $openedNode] as $node) {
            if ($node instanceof ResourceNode && $this->resourceAccessResolver->teachesResourceCourse($node, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user teaches the course of the request, or coaches it in the session of the request. The context
     * roles leave out the coaches of a course that is open to the platform or to the world.
     */
    public function teachesCurrentCourse(User $user): bool
    {
        $roles = $user->getRoles();
        if (\in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, $roles, true)
            || \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER, $roles, true)
        ) {
            return true;
        }

        $course = $this->cidReqHelper->getDoctrineCourseEntity();

        return $course instanceof Course
            && $this->groupToolAccess->isCoachInSession($user, $course, $this->cidReqHelper->getDoctrineSessionEntity());
    }

    private function findForumContent(ResourceNode $node): CForum|CForumPost|CForumThread|null
    {
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $criteria = ['resourceNode' => $ancestor];

            switch ($ancestor->getResourceType()->getTitle()) {
                case 'forums':
                    return $this->entityManager->getRepository(CForum::class)->findOneBy($criteria);

                case 'forum_threads':
                    return $this->entityManager->getRepository(CForumThread::class)->findOneBy($criteria);

                case 'forum_posts':
                    return $this->entityManager->getRepository(CForumPost::class)->findOneBy($criteria);

                case 'forum_attachments':
                    return $this->entityManager->getRepository(CForumAttachment::class)->findOneBy($criteria)?->getPost();
            }
        }

        return null;
    }
}
