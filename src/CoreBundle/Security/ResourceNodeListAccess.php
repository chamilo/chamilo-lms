<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CourseGroupToolAccessHelper;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CGroup;
use Doctrine\ORM\QueryBuilder;

/**
 * Keeps in a list of resource nodes only the ones the user may read, whatever the course of the request.
 *
 * It is the query form of ResourceNodeVoter::VIEW, and never wider: a node is listed when
 *  - the user created it, or one of its links is addressed to them;
 *  - they teach the course or coach the session of one of its links;
 *  - one of its links is published to a course, session or group they take part in;
 *  - one of its links is published to the whole of a course open to the world, without a password.
 */
final readonly class ResourceNodeListAccess
{
    /**
     * Resources of one person, listed only to their creator and to the user they are addressed to.
     */
    private const array PERSONAL_TYPES = [
        'attempt_feedback',
        'attempt_file',
        'dropbox',
        'message_attachments',
        'notebooks',
        'portfolio_comments',
        'portfolio_items',
        'ticket_message_attachments',
    ];

    public function __construct(
        private CourseStudentAccessChecker $studentAccessChecker,
        private CourseGroupToolAccessHelper $groupToolAccess,
    ) {}

    public function restrict(QueryBuilder $queryBuilder, string $node, User $user): void
    {
        $sharedLink = 'SELECT nla_link.id FROM '.ResourceLink::class.' nla_link INNER JOIN nla_link.course nla_course'
            ." WHERE nla_link.resourceNode = $node AND nla_link.user IS NULL AND nla_link.userGroup IS NULL"
            .' AND nla_course.visibility <> :nla_hidden'
            .' AND ('.$this->isTeacherOfLink().' OR ('.$this->isPublishedToUser($queryBuilder, $node, $user)
            .' AND '.$this->isNotWorkOfOthers($node).'))';

        $queryBuilder
            ->andWhere(
                "$node.creator = :nla_user"
                .' OR EXISTS (SELECT nla_own.id FROM '.ResourceLink::class." nla_own WHERE nla_own.resourceNode = $node AND nla_own.user = :nla_user)"
                ." OR (IDENTITY($node.resourceType) NOT IN (SELECT nla_type.id FROM ".ResourceType::class.' nla_type WHERE nla_type.title IN (:nla_personal))'
                ." AND EXISTS ($sharedLink))"
            )
            // A teacher-only assignment comment is shared with the course through its links but must not be
            // listed to the course learners. Teachers read it through its own endpoint.
            ->andWhere(
                "$node.creator = :nla_user OR NOT EXISTS (SELECT nla_private.iid FROM ".CAssignmentComment::class.' nla_private'
                ." WHERE nla_private.resourceNode = $node AND nla_private.teacherOnly = true)"
            )
            ->setParameter('nla_user', $user->getId())
            ->setParameter('nla_personal', self::PERSONAL_TYPES)
            ->setParameter('nla_hidden', Course::HIDDEN)
            ->setParameter('nla_closed', Course::CLOSED)
            ->setParameter('nla_open_world', Course::OPEN_WORLD)
            ->setParameter('nla_published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('nla_teacher', CourseRelUser::TEACHER)
            ->setParameter('nla_course_coach', Session::COURSE_COACH)
            ->setParameter('nla_general_coach', Session::GENERAL_COACH)
        ;
    }

    private function isTeacherOfLink(): string
    {
        return '(EXISTS (SELECT nla_t.id FROM '.CourseRelUser::class.' nla_t'
            .' WHERE nla_t.course = nla_link.course AND nla_t.user = :nla_user AND nla_t.status = :nla_teacher)'
            .' OR EXISTS (SELECT nla_c.id FROM '.SessionRelCourseRelUser::class.' nla_c'
            .' WHERE nla_c.session = nla_link.session AND nla_c.course = nla_link.course'
            .' AND nla_c.user = :nla_user AND nla_c.status = :nla_course_coach)'
            .' OR EXISTS (SELECT nla_g.id FROM '.SessionRelUser::class.' nla_g, '.SessionRelCourse::class.' nla_gc'
            .' WHERE nla_g.session = nla_link.session AND nla_g.user = :nla_user AND nla_g.relationType = :nla_general_coach'
            .' AND nla_gc.session = nla_g.session AND nla_gc.course = nla_link.course))';
    }

    /**
     * Only the teachers enter a closed course, so nothing is published to its learners.
     */
    private function isPublishedToUser(QueryBuilder $queryBuilder, string $node, User $user): string
    {
        $notSuspended = '';
        if ($this->studentAccessChecker->isEnabled()) {
            $notSuspended = ' AND (nla_s.status <> :nla_student OR nla_s.visibility <> 0)';
            $queryBuilder->setParameter('nla_student', CourseRelUser::STUDENT);
        }

        $isMember = 'EXISTS (SELECT nla_s.id FROM '.CourseRelUser::class.' nla_s'
            ." WHERE nla_s.course = nla_link.course AND nla_s.user = :nla_user$notSuspended)";
        // The base content of a course is shared with every session that holds it.
        $isInSession = 'EXISTS (SELECT nla_u.id FROM '.SessionRelCourseRelUser::class.' nla_u'
            .' WHERE nla_u.course = nla_link.course AND nla_u.user = :nla_user'
            .' AND (nla_link.session IS NULL OR nla_u.session = nla_link.session))';
        $isGeneralCoach = 'EXISTS (SELECT nla_h.id FROM '.SessionRelUser::class.' nla_h, '.SessionRelCourse::class.' nla_hc'
            .' WHERE nla_h.user = :nla_user AND nla_h.relationType = :nla_general_coach'
            .' AND nla_hc.session = nla_h.session AND nla_hc.course = nla_link.course)';
        $isOpenToWorld = "(nla_link.group IS NULL AND nla_course.visibility = :nla_open_world AND COALESCE(nla_course.registrationCode, '') = '')";

        return 'nla_link.visibility = :nla_published AND nla_course.visibility <> :nla_closed'
            .' AND ('.$this->isInOpenGroup($queryBuilder, $node, $user).')'
            ." AND ((nla_link.session IS NULL AND ($isMember OR $isGeneralCoach OR $isOpenToWorld)) OR $isInSession)";
    }

    /**
     * A link to a group needs a group of the user whose state opens the tool of the resource to them.
     */
    private function isInOpenGroup(QueryBuilder $queryBuilder, string $node, User $user): string
    {
        /** @var array<int, CGroup> $groups */
        $groups = [];
        foreach ([$user->getCourseGroupsAsMember(), $user->getCourseGroupsAsTutor()] as $relations) {
            foreach ($relations as $relation) {
                $groups[(int) $relation->getGroup()->getIid()] = $relation->getGroup();
            }
        }

        $conditions = ['nla_link.group IS NULL'];
        foreach (CourseGroupTool::cases() as $tool) {
            $open = array_filter($groups, fn (CGroup $group): bool => $this->groupToolAccess->isToolOpenTo($user, $group, $tool));
            if ([] === $open) {
                continue;
            }

            $name = $tool->value;
            $conditions[] = "(IDENTITY(nla_link.group) IN (:nla_groups_$name) AND IDENTITY($node.resourceType) IN"
                ." (SELECT nla_type_$name.id FROM ".ResourceType::class." nla_type_$name"
                ." INNER JOIN nla_type_$name.tool nla_tool_$name WHERE nla_tool_$name.title = :nla_tool_title_$name))";
            $queryBuilder->setParameter("nla_groups_$name", array_keys($open))->setParameter("nla_tool_title_$name", $name);
        }

        return implode(' OR ', $conditions);
    }

    /**
     * A learner reads neither the submissions of the others, with their corrections and comments, nor an
     * assignment shared with a group category, which its own endpoint opens to the members of those groups.
     */
    private function isNotWorkOfOthers(string $node): string
    {
        return 'NOT EXISTS (SELECT nla_work.iid FROM '.CAssignment::class.' nla_work'
            ." WHERE (IDENTITY(nla_work.resourceNode) = $node.id OR IDENTITY(nla_work.resourceNode) = IDENTITY($node.parent))"
            ." AND ((nla_work.filetype = 'file' AND nla_work.user <> :nla_user) OR (nla_work.filetype = 'folder' AND nla_work.groupCategoryWorkId <> 0)))"
            .' AND NOT EXISTS (SELECT nla_comment.iid FROM '.CAssignmentComment::class.' nla_comment INNER JOIN nla_comment.publication nla_submission'
            ." WHERE nla_comment.resourceNode = $node AND nla_submission.filetype = 'file' AND nla_submission.user <> :nla_user)";
    }
}
