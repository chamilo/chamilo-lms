<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * The user and course lists of admin/subscribe_user2course.php (W5): letter filter, extra-field id filter,
 * official-code order, selected rows first, access URL scope, deleted courses.
 */
final class W5SubscribePickerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function user(string $name, string $last, string $official = ''): int
    {
        $id = (int) $this->createUser($name)->getId();
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE user SET lastname = ?, firstname = ?, official_code = ? WHERE id = ?',
            [$last, 'F'.$name, $official, $id]
        );

        return $id;
    }

    /**
     * @return int[]
     */
    private function ids(array $rows): array
    {
        return array_map(static fn ($r) => (int) $r['user_id'], $rows);
    }

    public function testTheLetterFiltersOnLastNameAndWildcardsAreLiteral(): void
    {
        $a = $this->user('w5pa', 'Zq5alpha');
        $b = $this->user('w5pb', 'Zq5beta');

        $ids = $this->ids(UserManager::getSubscribePickerUsers('Zq5a', null, [], false));
        $this->assertContains($a, $ids);
        $this->assertNotContains($b, $ids);

        $this->assertSame([], UserManager::getSubscribePickerUsers('%q5a', null, [], false));
        $this->assertSame([], UserManager::getSubscribePickerUsers("x' OR '1'='1", null, [], false));
    }

    public function testTheIdFilterAndTheEmptyFilter(): void
    {
        $a = $this->user('w5pc', 'Zq6one');
        $b = $this->user('w5pd', 'Zq6two');

        $this->assertSame([$b], $this->ids(UserManager::getSubscribePickerUsers('Zq6', [$b], [], false)));
        $this->assertSame([], UserManager::getSubscribePickerUsers('Zq6', [], [], false));
        $this->assertSame([$a, $b], $this->ids(UserManager::getSubscribePickerUsers('Zq6', null, [], false)));
    }

    public function testOrderByOfficialCodeAndSelectedFirst(): void
    {
        $a = $this->user('w5pe', 'Zq7aa', 'B2');
        $b = $this->user('w5pf', 'Zq7bb', 'A1');
        $c = $this->user('w5pg', 'Zq7cc', 'C3');

        $this->assertSame([$a, $b, $c], $this->ids(UserManager::getSubscribePickerUsers('Zq7', null, [], false)));
        $this->assertSame([$b, $a, $c], $this->ids(UserManager::getSubscribePickerUsers('Zq7', null, [], true)));
        $this->assertSame([$c, $a, $b], $this->ids(UserManager::getSubscribePickerUsers('Zq7', null, [$c], false)));
    }

    public function testSoftDeletedUsersAreNotOffered(): void
    {
        $a = $this->user('w5pi', 'Zq10aa');
        $b = $this->user('w5pj', 'Zq10bb');
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$b]);

        $this->assertSame([$a], $this->ids(UserManager::getSubscribePickerUsers('Zq10', null, [], false)));
        $this->assertSame([], UserManager::getSubscribePickerUsers('Zq10', [$b], [], false));
    }

    public function testTheAccessUrlScopeKeepsOnlyItsUsers(): void
    {
        $a = $this->user('w5ph', 'Zq8aa');
        $conn = $this->getEntityManager()->getConnection();
        $urlId = (int) $this->getAccessUrl()->getId();
        $conn->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$a]);

        $this->assertSame([$a], $this->ids(UserManager::getSubscribePickerUsers('Zq8', null, [], false)));
        $this->assertSame([], UserManager::getSubscribePickerUsers('Zq8', null, [], false, $urlId));

        $conn->executeStatement('INSERT INTO access_url_rel_user (user_id, access_url_id) VALUES (?, ?)', [$a, $urlId]);
        $this->assertSame([$a], $this->ids(UserManager::getSubscribePickerUsers('Zq8', null, [], false, $urlId)));
    }

    public function testCoursesByVisualCodeLetterDeletedOnesLeftOutSelectedFirst(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $codes = [];
        foreach (['b' => 'Zq9bb', 'a' => 'Zq9aa', 'd' => 'Zq9dd', 'o' => 'Zq0oo'] as $k => $visual) {
            $course = $this->createCourse('w5c-'.$k);
            $conn->executeStatement('UPDATE course SET visual_code = ? WHERE id = ?', [$visual, $course->getId()]);
            $codes[$k] = $course->getCode();
        }
        $conn->executeStatement('UPDATE course SET deleted_at = NOW() WHERE code = ?', [$codes['d']]);
        $urlId = (int) $this->getAccessUrl()->getId();

        $list = static fn (array $rows) => array_column($rows, 'code');
        $this->assertSame([$codes['a'], $codes['b']], $list(CourseManager::getSubscribePickerCourses('Zq9', [])));
        $this->assertSame([$codes['b'], $codes['a']], $list(CourseManager::getSubscribePickerCourses('Zq9', [$codes['b']])));
        $this->assertSame([$codes['a'], $codes['b']], $list(CourseManager::getSubscribePickerCourses('Zq9', [], $urlId)));
        $this->assertSame([], CourseManager::getSubscribePickerCourses('Zq9%', []));

        $conn->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = (SELECT id FROM course WHERE code = ?)', [$codes['a']]);
        $this->assertSame([$codes['b']], $list(CourseManager::getSubscribePickerCourses('Zq9', [], $urlId)));
        $this->assertSame([$codes['a'], $codes['b']], $list(CourseManager::getSubscribePickerCourses('Zq9', [])));
    }

    public function testCourseInformationListsTheSubscribedUsersWithoutHrManagersAndOfTheUrl(): void
    {
        $course = $this->createCourse('W5 info course');
        $student = $this->createUser('w5info-student');
        $teacher = $this->createUser('w5info-teacher');
        $hr = $this->createUser('w5info-hr');
        $foreign = $this->createUser('w5info-foreign');
        $conn = $this->getEntityManager()->getConnection();
        $courseId = (int) $course->getId();
        foreach ([[$student, 0, 5], [$teacher, 0, 1], [$hr, COURSE_RELATION_TYPE_RRHH, 1], [$foreign, 0, 5]] as [$user, $relation, $status]) {
            $conn->executeStatement(
                'INSERT INTO course_rel_user (c_id, user_id, relation_type, status, is_tutor, sort, user_course_cat, legal_agreement, progress) VALUES (?, ?, ?, ?, 0, 0, 0, 0, 0)',
                [$courseId, $user->getId(), $relation, $status]
            );
        }
        $conn->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
        $urlId = (int) $this->getAccessUrl()->getId();

        $ids = static fn (array $rows): array => array_column($rows, 'user_id');
        $this->assertSame([(int) $student->getId(), (int) $teacher->getId(), (int) $foreign->getId()], $ids(CourseManager::getUsersForCourseInformation($courseId)));
        $this->assertSame([(int) $student->getId(), (int) $teacher->getId()], $ids(CourseManager::getUsersForCourseInformation($courseId, $urlId)));
        $first = CourseManager::getUsersForCourseInformation($courseId, $urlId)[0];
        $this->assertSame(5, (int) $first['course_status']);
        $this->assertSame([], CourseManager::getUsersForCourseInformation($courseId + 9999));
    }
}
