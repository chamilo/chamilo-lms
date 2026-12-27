<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentRelUser;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCalendarEventAttachment;
use Chamilo\CourseBundle\Entity\CChatConversation;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CNotebook;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CWiki;
use Chamilo\CourseBundle\Repository\CAnnouncementAttachmentRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The generic lists of nodes and files have no course context, so they must not show an item that the user
 * cannot open in its own tool: not even its title, author or file name.
 */
final class ResourceNodeListAccessApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testEachUserListsOnlyWhatTheyMayRead(): void
    {
        $s = $this->scenario(Course::REGISTERED);

        self::assertSame(
            [
                'learner' => ['published', 'submission'],
                'classmate' => ['notebook', 'published'],
                'group member' => ['group', 'published'],
                'session learner' => ['published', 'session', 'session submission'],
                'session coach' => ['published', 'session', 'session draft', 'session submission'],
                'general coach' => ['published', 'session', 'session draft', 'session submission'],
                'other teacher' => ['draft', 'group', 'published', 'session', 'session draft', 'session submission', 'submission'],
                'outsider' => [],
            ],
            array_map(fn (User $user): array => $this->listedNodes($user, $s['prefix']), $s['users'])
        );
    }

    #[DataProvider('courseVisibilities')]
    public function testCourseVisibilityLimitsTheList(int $visibility, string $password, array $learner, array $outsider): void
    {
        $s = $this->scenario($visibility, $password);

        self::assertSame($learner, $this->listedNodes($s['users']['learner'], $s['prefix']));
        self::assertSame($outsider, $this->listedNodes($s['users']['outsider'], $s['prefix']));
    }

    public static function courseVisibilities(): iterable
    {
        yield 'open to the world' => [Course::OPEN_WORLD, '', ['published', 'submission'], ['published']];

        yield 'open to the world with a password' => [Course::OPEN_WORLD, 'secret', ['published', 'submission'], []];

        // Their own submission stays theirs.
        yield 'closed' => [Course::CLOSED, '', ['submission'], []];

        yield 'hidden' => [Course::HIDDEN, '', ['submission'], []];
    }

    public function testFileListFollowsTheSameRule(): void
    {
        $s = $this->scenario(Course::REGISTERED);

        self::assertSame(['published'], $this->listedFiles($s['users']['learner'], $s['prefix']));
        self::assertSame(['draft', 'published'], $this->listedFiles($s['users']['other teacher'], $s['prefix']));
        self::assertSame([], $this->listedFiles($s['users']['outsider'], $s['prefix']));
    }

    /**
     * Some links are published to the whole course although the tool shows the item to a few of its members only.
     */
    public function testALearnerDoesNotListWhatTheToolKeepsFromThem(): void
    {
        $s = $this->scenario(Course::REGISTERED);
        $this->createRestrictedItems($s['prefix'], $s['course'], $s['users']['other teacher'], $s['users']['learner']);

        $teacherOnly = ['announcement file', 'event file', 'hidden thread', 'learning path', 'question', 'survey', 'wiki'];

        self::assertSame(
            ['assignment', 'open assignment', 'open forum', 'open thread', 'private announcement', 'published', 'submission'],
            $this->listedNodes($s['users']['learner'], $s['prefix'])
        );
        self::assertSame(
            ['notebook', 'open assignment', 'open forum', 'open thread', 'published'],
            $this->listedNodes($s['users']['classmate'], $s['prefix'])
        );
        self::assertSame(['published'], $this->listedFiles($s['users']['classmate'], $s['prefix']));

        // The creator of an item always lists it, so read it as another teacher of the course.
        $listed = $this->listedNodes($s['author'], $s['prefix']);
        self::assertSame($teacherOnly, array_values(array_intersect($listed, $teacherOnly)));
        self::assertNotContains('private chat', $listed);
        // Deleting a document keeps its node, its file and its link.
        self::assertNotContains('deleted document', $listed);
        self::assertNotContains('deleted document', $this->listedNodes($s['users']['other teacher'], $s['prefix']));
    }

    #[DataProvider('closedSessions')]
    public function testAClosedSessionIsNotListed(string $start, string $end, int $visibility, array $learner, array $coach): void
    {
        $s = $this->scenario(Course::REGISTERED);
        $s['session']->setAccessStartDate(new DateTime($start))->setAccessEndDate(new DateTime($end))
            ->setCoachAccessEndDate(new DateTime($end))->setVisibility($visibility)
        ;
        $this->getEntityManager()->flush();

        self::assertSame($learner, $this->listedNodes($s['users']['session learner'], $s['prefix']));
        self::assertSame($coach, $this->listedNodes($s['users']['session coach'], $s['prefix']));
        self::assertSame($coach, $this->listedNodes($s['users']['general coach'], $s['prefix']));
    }

    public static function closedSessions(): iterable
    {
        $learner = ['published', 'session', 'session submission'];
        $coach = ['published', 'session', 'session draft', 'session submission'];

        // Their own submission stays theirs, and the coaches prepare a session before it starts.
        yield 'not started' => ['+1 day', '+2 days', Session::INVISIBLE, ['session submission'], $coach];

        yield 'ended and invisible' => ['-2 days', '-1 day', Session::INVISIBLE, ['session submission'], []];

        yield 'ended and still readable' => ['-2 days', '-1 day', Session::READ_ONLY, $learner, $coach];
    }

    public function testASuspendedLearnerDoesNotListTheCourseAsAVisitor(): void
    {
        $s = $this->scenario(Course::OPEN_WORLD);
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.teacher_defined_student_access_to_course', 'true');
        $s['course']->getSubscriptionByUser($s['users']['learner'])->setVisibility(0);
        $this->getEntityManager()->flush();

        self::assertSame(['submission'], $this->listedNodes($s['users']['learner'], $s['prefix']));
        self::assertSame(['notebook', 'published'], $this->listedNodes($s['users']['classmate'], $s['prefix']));
        self::assertSame(['published'], $this->listedNodes($s['users']['outsider'], $s['prefix']));
    }

    /**
     * @return array<int, string>
     */
    private function listedNodes(User $user, string $prefix): array
    {
        return $this->listed($user, '/api/resource_nodes?itemsPerPage=100&title='.$prefix, $prefix, 'title');
    }

    /**
     * @return array<int, string>
     */
    private function listedFiles(User $user, string $prefix): array
    {
        return $this->listed($user, '/api/resource_files?itemsPerPage=1000&order%5Bid%5D=desc', $prefix, 'originalName');
    }

    /**
     * @return array<int, string>
     */
    private function listed(User $user, string $url, string $prefix, string $field): array
    {
        $rows = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url)->toArray()['hydra:member'];
        $names = [];
        foreach (array_column($rows, $field) as $name) {
            if (str_starts_with($name, $prefix.'_')) {
                $names[] = substr($name, \strlen($prefix) + 1);
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @return array{prefix: string, course: Course, session: Session, author: User, users: array<string, User>}
     */
    private function scenario(int $visibility, string $password = ''): array
    {
        $em = $this->getEntityManager();
        $prefix = 'rnla'.uniqid();
        $user = fn (string $name, string $role = ''): User => $this->createUser($prefix.'_'.str_replace(' ', '_', $name), '', '', $role);
        $author = $user('author', 'ROLE_TEACHER');
        $users = [
            'learner' => $user('learner'),
            'classmate' => $user('classmate'),
            'group member' => $user('group member'),
            'session learner' => $user('session learner'),
            'session coach' => $user('session coach', 'ROLE_TEACHER'),
            'general coach' => $user('general coach', 'ROLE_TEACHER'),
            'other teacher' => $user('other teacher', 'ROLE_TEACHER'),
            'outsider' => $user('outsider'),
        ];

        $course = $this->createCourse($prefix.' course');
        $course->setVisibility($visibility)->setRegistrationCode($password);
        $course->addUserAsTeacher($author)->addUserAsTeacher($users['other teacher'])
            ->addUserAsStudent($users['learner'])->addUserAsStudent($users['classmate'])->addUserAsStudent($users['group member'])
        ;
        self::getContainer()->get(CourseRepository::class)->update($course);

        $sessions = self::getContainer()->get(SessionRepository::class);
        $session = $this->createSession($prefix.' session')->addCourse($course)->addGeneralCoach($users['general coach']);
        $sessions->update($session);
        $sessions->addUserInCourse(Session::STUDENT, $users['session learner'], $course, $session);
        $sessions->addUserInCourse(Session::COURSE_COACH, $users['session coach'], $course, $session);
        $sessions->update($session);

        $group = (new CGroup())->setTitle('Space '.$prefix)->setParent($course)->setCreator($author)
            ->setMaxStudent(100)->setDocState(CGroup::TOOL_PRIVATE)->addCourseLink($course)
        ;
        self::getContainer()->get(CGroupRepository::class)->create($group);
        $em->persist(
            (new CGroupRelUser())->setStatus(1)->setUser($users['group member'])->setGroup($group)->setRole('member')->setCId((int) $course->getId())
        );

        $draft = ResourceLink::VISIBILITY_DRAFT;
        $published = ResourceLink::VISIBILITY_PUBLISHED;
        $files = [
            $this->document($prefix.'_published', $author)->setParent($course)->addCourseLink($course, null, null, $published),
            $this->document($prefix.'_draft', $author)->setParent($course)->addCourseLink($course, null, null, $draft),
        ];
        $resources = [
            ...$files,
            $this->document($prefix.'_group', $author)->setParent($course)->addCourseLink($course, null, $group, $published),
            $this->document($prefix.'_session', $author)->setParent($course)->addCourseLink($course, $session, null, $published),
            $this->document($prefix.'_session draft', $author)->setParent($course)->addCourseLink($course, $session, null, $draft),
            (new CNotebook())->setTitle($prefix.'_notebook')->setDescription('')->setUser($users['classmate'])->setCreator($users['classmate'])
                ->setParent($course)->addCourseLink($course, null, null, $published),
            $this->submission($prefix.'_submission', $users['learner'])->setParent($course)->addCourseLink($course, null, null, $published),
            $this->submission($prefix.'_session submission', $users['session learner'])->setParent($course)
                ->addCourseLink($course, $session, null, $published),
        ];
        array_map(static fn (AbstractResource $resource) => $em->persist($resource), $resources);
        $em->flush();

        $documents = self::getContainer()->get(CDocumentRepository::class);
        foreach ($files as $document) {
            $documents->addFileFromString($document, $document->getTitle(), 'text/html', 'content');
        }
        $em->flush();

        return ['prefix' => $prefix, 'course' => $course, 'session' => $session, 'author' => $author, 'users' => $users];
    }

    private function createRestrictedItems(string $prefix, Course $course, User $creator, User $recipient): void
    {
        $em = $this->getEntityManager();
        $add = static function (AbstractResource $resource, ?AbstractResource $parent = null) use ($em, $course, $creator): void {
            $resource->setParent($parent ?? $course)->setCreator($creator);
            $em->persist($resource->addCourseLink($course));
        };
        $announcement = fn (string $title): CAnnouncement => (new CAnnouncement())
            ->setTitle($prefix.'_'.$title)->setContent('')->setParent($course)->setCreator($creator)->addUserLink($recipient, $course)
        ;

        $private = $announcement('private announcement');
        $hidden = $announcement('hidden announcement');
        $em->persist($private);
        $em->persist($hidden);
        $file = (new CAnnouncementAttachment())->setFilename($prefix.'_announcement file')
            ->setPath(uniqid('announce_', true))->setSize(7)->setAnnouncement($private)
        ;
        $add($file, $private);

        $event = (new CCalendarEvent())->setTitle($prefix.'_draft event')->setContent('')
            ->setStartDate(new DateTime())->setEndDate(new DateTime('+1 hour'))->setParent($course)->setCreator($creator)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_DRAFT)
        ;
        $em->persist($event);
        $add((new CCalendarEventAttachment())->setFilename($prefix.'_event file')->setComment('')->setEvent($event), $event);

        $add((new CQuizQuestion())->setQuestion($prefix.'_question')->setPonderation(1)->setPosition(1)->setType(1)->setLevel(1));
        $add((new CChatConversation())->setTitle($prefix.'_private chat'));
        $add(
            (new CSurvey())->setCode($prefix.'_survey')->setTitle($prefix.'_survey')->setLang('en_US')->setSurveythanks('')
                ->setAnonymous('0')->setVisibleResults(0)->setIsShared('0')->setTemplate('template')->setSurveyType(0)->setSurveyVersion('')
        );
        $add((new CLp())->setTitle($prefix.'_learning path')->setLpType(CLp::LP_TYPE)->setSubscribeUsers(1));

        $assignment = (new CAssignment())->setTitle($prefix.'_assignment')->setFiletype('folder')->setUser($creator);
        $add($assignment);
        $em->persist((new CAssignmentRelUser())->setPublication($assignment)->setUser($recipient));
        $add((new CAssignment())->setTitle($prefix.'_open assignment')->setFiletype('folder')->setUser($creator));

        $category = (new CForumCategory())->setTitle('Category '.$prefix)->setCatComment('');
        $add($category);
        foreach (['open', 'hidden'] as $state) {
            $forum = (new CForum())->setTitle($prefix.'_'.$state.' forum')->setForumCategory($category)->setParent($course)->setCreator($creator)
                ->addCourseLink($course, null, null, 'open' === $state ? ResourceLink::VISIBILITY_PUBLISHED : ResourceLink::VISIBILITY_DRAFT)
            ;
            $em->persist($forum);
            $thread = (new CForumThread())->setTitle($prefix.'_'.$state.' thread')->setThreadDate(new DateTime())->setForum($forum)->setUser($creator);
            $add($thread);
            $add(
                (new CForumPost())->setTitle('Post')->setPostText('')->setThread($thread)->setForum($forum)->setUser($creator)
                    ->setPostDate(new DateTime())->setVisible(true)->setStatus(CForumPost::STATUS_VALIDATED),
                $thread
            );
        }

        $add(
            (new CWiki())->setCId((int) $course->getId())->setPageId(0)->setReflink('wiki')->setTitle($prefix.'_wiki')->setContent('')
                ->setUserId((int) $creator->getId())->setGroupId(0)->setSessionId(0)->setDtime(new DateTime())->setAddlock(1)->setEditlock(0)
                ->setVisibility(0)->setAddlockDisc(1)->setVisibilityDisc(1)->setRatinglockDisc(1)->setAssignment(0)->setComment('')
                ->setProgress('0')->setScore(0)->setVersion(1)->setIsEditing(0)->setTimeEdit(null)->setHits(0)->setLinksto('')->setTag('')->setUserIp('')
        );

        $deleted = $this->document($prefix.'_deleted document', $creator);
        $add($deleted);
        $em->flush();
        $em->remove($deleted);

        foreach ($hidden->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        }
        $em->flush();
        self::getContainer()->get(CAnnouncementAttachmentRepository::class)
            ->addFileFromString($file, $file->getFilename(), 'text/plain', 'content')
        ;
        $em->flush();
    }

    private function document(string $title, User $creator): CDocument
    {
        return (new CDocument())->setFiletype('file')->setTitle($title)->setTemplate(false)->setReadonly(false)->setCreator($creator);
    }

    private function submission(string $title, User $author): CAssignment
    {
        return (new CAssignment())->setTitle($title)->setFiletype('file')->setSentDate(new DateTime())->setUser($author)->setCreator($author);
    }
}
