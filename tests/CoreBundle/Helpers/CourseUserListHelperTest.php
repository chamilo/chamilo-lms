<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseUserListHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SequenceRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CourseUserListHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Course $course;
    private Session $session;

    /**
     * @var array<string, User>
     */
    private array $users = [];

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        $names = [
            'teacher' => ['Zoe', 'Alba'],
            'student' => ['Ana', 'Zurita'],
            'inactive' => ['Berta', 'Mora'],
            'deleted' => ['Carla', 'Luna'],
            'hrm' => ['Dora', 'Kent'],
            'coach' => ['Eva', 'Jara'],
        ];
        foreach ($names as $key => [$firstName, $lastName]) {
            $this->users[$key] = $this->createUser('userlist_'.$key)->setFirstname($firstName)->setLastname($lastName);
        }
        $this->users['inactive']->setActive(User::INACTIVE);
        $this->users['deleted']->setActive(User::SOFT_DELETED);

        $this->course = $this->createCourse('User list');
        $this->course->addUserAsTeacher($this->users['teacher']);
        foreach (['student', 'inactive', 'deleted'] as $key) {
            $this->course->addUserAsStudent($this->users[$key]);
        }
        $this->course->addSubscriptionForUser($this->users['hrm'], 1, '', CourseRelUser::STUDENT);
        $this->session = $this->createSession('User list');
        $this->session->addCourse($this->course);
        $this->session->addUserInCourse(Session::STUDENT, $this->users['student'], $this->course);
        $this->session->addUserInCourse(Session::COURSE_COACH, $this->users['coach'], $this->course);
        $em = $this->getEntityManager();
        $em->persist($this->course);
        $em->persist($this->session);
        $em->flush();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideLists')]
    public function testTheListIsTheSameAsTheLegacyOne(
        string $locale,
        bool $inSession,
        ?int $status,
        ?bool $active,
        array $expected
    ): void {
        $request = self::getContainer()->get('request_stack')->getCurrentRequest();
        $request->setLocale($locale);
        self::getContainer()->get('translator')->setLocale($locale);
        $session = $inSession ? $this->session : null;

        $rows = self::getContainer()->get(CourseUserListHelper::class)->getRows($this->course, $session, $status, $active);

        self::assertSame($expected, $this->keys(array_keys($rows)));
        $legacy = CourseManager::getUserListFromCourseId(
            $this->course->getId(),
            (int) $session?->getId(),
            filter_by_status: $status,
            filterByActive: $active
        );
        // The legacy list keeps the order of the names of the first test that asks for a language.
        self::assertEqualsCanonicalizing(array_keys($legacy), array_keys($rows));
        foreach ($rows as $id => $row) {
            foreach (['user_id', 'username', 'firstname', 'lastname', 'email', 'official_code', 'status'] as $column) {
                self::assertEquals($legacy[$id][$column], $row[$column], $column);
            }
            self::assertSame((bool) ($legacy[$id]['is_tutor'] ?? false), $row['is_tutor']);
        }
    }

    /**
     * @return iterable<string, array{string, bool, int|null, bool|null, list<string>}>
     */
    public static function provideLists(): iterable
    {
        yield 'course' => ['en_US', false, null, null, ['student', 'inactive', 'teacher']];

        yield 'course, last name first' => ['hu_HU', false, null, null, ['teacher', 'inactive', 'student']];

        yield 'active users' => ['en_US', false, null, true, ['student', 'teacher']];

        yield 'inactive users' => ['en_US', false, null, false, ['inactive']];

        yield 'students' => ['en_US', false, CourseRelUser::STUDENT, null, ['student', 'inactive']];

        yield 'teachers' => ['en_US', false, CourseRelUser::TEACHER, null, ['teacher']];

        yield 'session' => ['en_US', true, null, null, ['student', 'coach']];

        yield 'coaches' => ['en_US', true, Session::COURSE_COACH, null, ['coach']];
    }

    public function testWithSeveralUrlsOnlyTheUsersOfTheCurrentOneAreListed(): void
    {
        $em = $this->getEntityManager();
        $url = (new AccessUrl())
            ->setUrl('http://userlist.example/')
            ->setDescription('')
            ->setActive(1)
            ->setCreatedBy(1)
        ;
        $url->setCreator($this->getUser('admin'));
        $em->persist($url);
        $em->flush();
        $em->getConnection()->delete('access_url_rel_user', ['user_id' => $this->users['student']->getId()]);

        $rows = self::getContainer()->get(CourseUserListHelper::class)->getRows($this->course);

        self::assertSame(['inactive', 'teacher'], $this->keys(array_keys($rows)));
        self::assertSame(
            array_keys(CourseManager::getUserListFromCourseId($this->course->getId())),
            array_keys($rows)
        );
    }

    public function testTheListsOfCoursesSessionsAndUsersOfTheUrl(): void
    {
        $urlId = self::getContainer()->get(AccessUrlHelper::class)->getCurrentId();
        $courseId = (int) $this->course->getId();
        $sessionId = (int) $this->session->getId();
        $deleted = $this->createCourse('User list deleted');
        $this->getEntityManager()->getConnection()->update('course', ['deleted_at' => '2026-01-01 00:00:00'], ['id' => $deleted->getId()]);

        $titles = array_column(self::getContainer()->get(CourseRepository::class)->getTitles(), 'title', 'id');
        self::assertSame('User list', $titles[$courseId]);
        self::assertArrayNotHasKey((int) $deleted->getId(), $titles);

        $sequences = self::getContainer()->get(SequenceRepository::class);
        self::assertSame("User list ($courseId)", $sequences->getItems(SequenceResource::COURSE_TYPE)[$courseId]);
        self::assertSame("User list ($sessionId)", $sequences->getItems(SequenceResource::SESSION_TYPE)[$sessionId]);

        $sessions = self::getContainer()->get(SessionRepository::class);
        self::assertSame([$sessionId], $sessions->filterIdsByUrl([$sessionId, $sessionId + 1000], $urlId));
        self::assertSame([], $sessions->filterIdsByUrl([$sessionId], $urlId + 1000));

        $users = self::getContainer()->get(UserRepository::class);
        $boss = $this->users['coach']->setStatus(17);
        $this->getEntityManager()->flush();
        self::assertContains($boss, $users->findByStatus(17, $urlId));
        self::assertNotContains($boss, $users->findByStatus(17, $urlId + 1000));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<string>
     */
    private function keys(array $ids): array
    {
        $keys = [];
        foreach ($this->users as $key => $user) {
            $keys[(int) $user->getId()] = $key;
        }

        return array_map(static fn (int $id): string => $keys[$id] ?? (string) $id, $ids);
    }
}
