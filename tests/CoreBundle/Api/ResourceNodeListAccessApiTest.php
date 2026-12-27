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
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CNotebook;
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
     * @return array{prefix: string, users: array<string, User>}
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

        return ['prefix' => $prefix, 'users' => $users];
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
