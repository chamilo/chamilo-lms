<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CourseGroupToolAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentRelUser;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CTool;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Keeps in a list of resource nodes only the ones the user may read, whatever the course of the request.
 *
 * It is the query form of ResourceNodeVoter::VIEW, and never wider: a node is listed when
 *  - the user created it, or one of its links is published to them alone;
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
        // The title of a private chat holds the ids of its two users.
        'conversations',
        'dropbox',
        'message_attachments',
        'notebooks',
        'portfolio_comments',
        'portfolio_items',
        'ticket_message_attachments',
    ];

    /**
     * Resources whose own link tells which learners may read them. The others need a rule that only their tool
     * knows (the test of a question, the recipients of an attached file, the invitation to a survey, the
     * subscription to a learning path, the visibility of a wiki page), so learners list them there. A new type
     * stays out until it is added here.
     */
    private const array LEARNER_TYPES = [
        'announcements',
        'assignments',
        'assignments_comments',
        'assignments_corrections',
        'attendances',
        'blog',
        'course_descriptions',
        'events',
        'exercises',
        'files',
        'forum_attachments',
        'forum_categories',
        'forum_posts',
        'forum_threads',
        'forums',
        'glossaries',
        'glossary_categories',
        'group_categories',
        'groups',
        'introductions',
        'link_categories',
        'links',
        'thematics',
        'tool_intro',
    ];

    /**
     * Resources that can be deleted while their node, with its links and its file, stays.
     */
    private const array OWNERS = [
        'files' => [CDocument::class, PersonalFile::class, GradebookCertificate::class],
        'glossaries' => [CGlossary::class],
        'links' => [CLink::class, CTool::class],
    ];

    public function __construct(
        private CourseStudentAccessChecker $studentAccessChecker,
        private CourseGroupToolAccessHelper $groupToolAccess,
        private SessionVisibilityHelper $sessionVisibility,
        private EntityManagerInterface $entityManager,
    ) {}

    public function restrict(QueryBuilder $queryBuilder, string $node, User $user): void
    {
        $sharedLink = 'SELECT nla_link.id FROM '.ResourceLink::class.' nla_link INNER JOIN nla_link.course nla_course'
            ." WHERE nla_link.resourceNode = $node AND nla_link.user IS NULL AND nla_link.userGroup IS NULL"
            .' AND nla_course.visibility <> :nla_hidden'
            .' AND ('.$this->isTeacherOfLink().' OR ('.$this->isPublishedToUser($queryBuilder, $node, $user)
            .' AND '.$this->isNotKeptFromLearner($node).'))';

        $queryBuilder
            ->andWhere(
                "$node.creator = :nla_user"
                .' OR EXISTS (SELECT nla_own.id FROM '.ResourceLink::class.' nla_own LEFT JOIN nla_own.course nla_own_course'
                ." WHERE nla_own.resourceNode = $node AND nla_own.user = :nla_user AND nla_own.visibility = :nla_published"
                .' AND (nla_own.course IS NULL OR nla_own_course.visibility <> :nla_hidden))'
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
            ->setParameter('nla_learner_types', self::LEARNER_TYPES)
            // Never empty: NOT IN () matches nothing.
            ->setParameter('nla_closed_sessions', [0, ...$this->getClosedSessionIds($user)])
            ->setParameter('nla_hidden', Course::HIDDEN)
            ->setParameter('nla_closed', Course::CLOSED)
            ->setParameter('nla_open_world', Course::OPEN_WORLD)
            ->setParameter('nla_published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('nla_teacher', CourseRelUser::TEACHER)
            ->setParameter('nla_course_coach', Session::COURSE_COACH)
            ->setParameter('nla_general_coach', Session::GENERAL_COACH)
        ;

        $index = 0;
        foreach (self::OWNERS as $type => $owners) {
            $exists = ["IDENTITY($node.resourceType) NOT IN (SELECT nla_type_of_$type.id FROM ".ResourceType::class." nla_type_of_$type WHERE nla_type_of_$type.title = '$type')"];
            foreach ($owners as $owner) {
                $alias = 'nla_owner_'.$index++;
                $exists[] = "EXISTS (SELECT IDENTITY($alias.resourceNode) FROM $owner $alias WHERE $alias.resourceNode = $node)";
            }
            $queryBuilder->andWhere(implode(' OR ', $exists));
        }
    }

    /**
     * The sessions of the user that SessionVoter closes to them: not open yet, or invisible after their end.
     *
     * @return array<int, int>
     */
    private function getClosedSessionIds(User $user): array
    {
        /** @var array<int, Session> $sessions */
        $sessions = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(Session::class, 's')
            ->where(
                'EXISTS (SELECT scu.id FROM '.SessionRelCourseRelUser::class.' scu WHERE scu.session = s AND scu.user = :user)'
                .' OR EXISTS (SELECT su.id FROM '.SessionRelUser::class.' su WHERE su.session = s AND su.user = :user)'
            )
            // The other sessions have no limit that the helper could apply.
            ->andWhere(
                's.accessStartDate > :now OR (s.visibility IN (:closed)'
                .' AND (s.accessEndDate < :now OR s.coachAccessEndDate < :now OR s.duration > 0))'
            )
            ->setParameter('user', $user->getId())
            ->setParameter('now', new DateTime(), Types::DATETIME_MUTABLE)
            ->setParameter('closed', [Session::INVISIBLE, Session::LIST_ONLY])
            ->getQuery()
            ->getResult()
        ;

        $closed = array_filter($sessions, fn (Session $session): bool => \in_array(
            $this->sessionVisibility->getSessionVisibility($session, $user),
            [Session::INVISIBLE, Session::LIST_ONLY],
            true
        ));

        return array_values(array_map(static fn (Session $session): int => (int) $session->getId(), $closed));
    }

    private function isTeacherOfLink(): string
    {
        return '(EXISTS (SELECT nla_t.id FROM '.CourseRelUser::class.' nla_t'
            .' WHERE nla_t.course = nla_link.course AND nla_t.user = :nla_user AND nla_t.status = :nla_teacher)'
            .' OR EXISTS (SELECT nla_c.id FROM '.SessionRelCourseRelUser::class.' nla_c'
            .' WHERE nla_c.session = nla_link.session AND nla_c.course = nla_link.course'
            .' AND nla_c.user = :nla_user AND nla_c.status = :nla_course_coach'
            .' AND IDENTITY(nla_c.session) NOT IN (:nla_closed_sessions))'
            .' OR EXISTS (SELECT nla_g.id FROM '.SessionRelUser::class.' nla_g, '.SessionRelCourse::class.' nla_gc'
            .' WHERE nla_g.session = nla_link.session AND nla_g.user = :nla_user AND nla_g.relationType = :nla_general_coach'
            .' AND IDENTITY(nla_g.session) NOT IN (:nla_closed_sessions)'
            .' AND nla_gc.session = nla_g.session AND nla_gc.course = nla_link.course))';
    }

    /**
     * Only the teachers enter a closed course, so nothing is published to its learners.
     */
    private function isPublishedToUser(QueryBuilder $queryBuilder, string $node, User $user): string
    {
        $notSuspended = '';
        $visitorNotSuspended = '';
        if ($this->studentAccessChecker->isEnabled()) {
            $notSuspended = ' AND (nla_s.status <> :nla_student OR nla_s.visibility <> 0)';
            // A suspended learner does not read the course as a visitor either.
            $visitorNotSuspended = ' AND NOT EXISTS (SELECT nla_v.id FROM '.CourseRelUser::class.' nla_v'
                .' WHERE nla_v.course = nla_link.course AND nla_v.user = :nla_user AND nla_v.status = :nla_student AND nla_v.visibility = 0)';
            $queryBuilder->setParameter('nla_student', CourseRelUser::STUDENT);
        }

        $isMember = 'EXISTS (SELECT nla_s.id FROM '.CourseRelUser::class.' nla_s'
            ." WHERE nla_s.course = nla_link.course AND nla_s.user = :nla_user$notSuspended)";
        // The base content of a course is shared with every session that holds it.
        $isInSession = 'EXISTS (SELECT nla_u.id FROM '.SessionRelCourseRelUser::class.' nla_u'
            .' WHERE nla_u.course = nla_link.course AND nla_u.user = :nla_user'
            .' AND IDENTITY(nla_u.session) NOT IN (:nla_closed_sessions)'
            .' AND (nla_link.session IS NULL OR nla_u.session = nla_link.session))';
        $isGeneralCoach = 'EXISTS (SELECT nla_h.id FROM '.SessionRelUser::class.' nla_h, '.SessionRelCourse::class.' nla_hc'
            .' WHERE nla_h.user = :nla_user AND nla_h.relationType = :nla_general_coach'
            .' AND IDENTITY(nla_h.session) NOT IN (:nla_closed_sessions)'
            .' AND nla_hc.session = nla_h.session AND nla_hc.course = nla_link.course)';
        $isOpenToWorld = "(nla_link.group IS NULL AND nla_course.visibility = :nla_open_world AND COALESCE(nla_course.registrationCode, '') = ''$visitorNotSuspended)";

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
     * What the link does not tell of the types above: a learner reads neither the submissions of the others, with
     * their corrections and comments, nor an assignment given to other learners or shared with a group category,
     * which its own endpoint opens to the members of those groups, nor the content of a hidden forum.
     */
    private function isNotKeptFromLearner(string $node): string
    {
        return "IDENTITY($node.resourceType) IN (SELECT nla_open_type.id FROM ".ResourceType::class.' nla_open_type WHERE nla_open_type.title IN (:nla_learner_types))'
            .' AND NOT EXISTS (SELECT nla_work.iid FROM '.CAssignment::class.' nla_work'
            ." WHERE (IDENTITY(nla_work.resourceNode) = $node.id OR IDENTITY(nla_work.resourceNode) = IDENTITY($node.parent))"
            ." AND ((nla_work.filetype = 'file' AND nla_work.user <> :nla_user) OR (nla_work.filetype = 'folder' AND nla_work.groupCategoryWorkId <> 0)))"
            .' AND NOT EXISTS (SELECT nla_comment.iid FROM '.CAssignmentComment::class.' nla_comment INNER JOIN nla_comment.publication nla_submission'
            ." WHERE nla_comment.resourceNode = $node AND nla_submission.filetype = 'file' AND nla_submission.user <> :nla_user)"
            .' AND NOT EXISTS (SELECT nla_given.iid FROM '.CAssignmentRelUser::class.' nla_given INNER JOIN nla_given.publication nla_task'
            ." WHERE nla_task.resourceNode = $node AND NOT EXISTS (SELECT nla_mine.iid FROM ".CAssignmentRelUser::class.' nla_mine'
            .' WHERE nla_mine.publication = nla_task AND nla_mine.user = :nla_user))'
            .$this->isNotInHiddenForum($node);
    }

    /**
     * Hiding a forum category, a forum or a thread does not change the links of what it holds.
     */
    private function isNotInHiddenForum(string $node): string
    {
        // From each kind of content to the category, the forum and the thread that hold it.
        $contents = [
            'f' => [CForum::class, '', '%s.forumCategory', null, null],
            't' => [CForumThread::class, ' INNER JOIN nla_in_t.forum nla_forum_t', 'nla_forum_t.forumCategory', 'nla_forum_t', null],
            'p' => [CForumPost::class, ' INNER JOIN nla_in_p.forum nla_forum_p INNER JOIN nla_in_p.thread nla_thread_p', 'nla_forum_p.forumCategory', 'nla_forum_p', 'nla_thread_p'],
            'a' => [
                CForumAttachment::class,
                ' INNER JOIN nla_in_a.post nla_post_a INNER JOIN nla_post_a.forum nla_forum_a INNER JOIN nla_post_a.thread nla_thread_a',
                'nla_forum_a.forumCategory', 'nla_forum_a', 'nla_thread_a',
            ],
        ];

        $dql = '';
        foreach ($contents as $key => [$class, $joins, $category, $forum, $thread]) {
            $holders = array_filter(["nla_category_$key", $forum, $thread]);
            $isHolder = implode(' OR ', array_map(static fn (string $holder): string => "nla_hold_$key.resourceNode = $holder.resourceNode", $holders));
            $dql .= " AND NOT EXISTS (SELECT nla_in_$key.iid FROM $class nla_in_$key$joins LEFT JOIN ".\sprintf($category, "nla_in_$key")." nla_category_$key"
                .', '.ResourceLink::class." nla_hold_$key WHERE nla_in_$key.resourceNode = $node AND ($isHolder)"
                ." AND nla_hold_$key.course = nla_link.course AND nla_hold_$key.visibility <> :nla_published"
                ." AND (nla_hold_$key.session IS NULL OR nla_hold_$key.session = nla_link.session))";
        }

        return $dql;
    }
}
