<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use BlockDaily;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\DBAL\Connection;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The "Gradebook & Attendances" block of the Dashboard plugin lists, for each course followed by a HR manager, its
 * title, its number of learners, the evaluations of its gradebook and the print link of its first attendance.
 * It read columns that no longer exist (c_attendance.c_id/session_id, gradebook_category.course_code) and used
 * variables nobody defined.
 */
final class DashboardBlockDailyTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private BlockDaily $block;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/dashboard/index.php');
        $request->setSession($session);
        Container::setRequest($request);

        require_once api_get_path(SYS_CODE_PATH).'dashboard/block.class.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'Dashboard/block_daily/block_daily.class.php';
        $this->block = (new ReflectionClass(BlockDaily::class))->newInstanceWithoutConstructor();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function attendance(Course $course, string $title, int $active = 1, int $max = 1, ?SessionEntity $session = null): CAttendance
    {
        $attendance = (new CAttendance())
            ->setTitle($title)
            ->setLocked(0)
            ->setActive($active)
            ->setAttendanceQualifyMax($max)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course, $session)
        ;
        $this->getEntityManager()->persist($attendance);
        $this->getEntityManager()->flush();

        return $attendance;
    }

    private function category(Course $course, string $title, ?GradebookCategory $parent = null, ?SessionEntity $session = null): GradebookCategory
    {
        $category = (new GradebookCategory())
            ->setTitle($title)
            ->setCourse($course)
            ->setParent($parent)
            ->setSession($session)
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();

        return $category;
    }

    private function evaluation(Course $course, GradebookCategory $category, string $title): int
    {
        $this->conn()->insert('gradebook_evaluation', [
            'c_id' => $course->getId(),
            'category_id' => $category->getId(),
            'title' => $title,
            'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
            'weight' => 1,
            'max' => 10,
            'visible' => 1,
            'type' => 'evaluation',
            'locked' => 0,
        ]);

        return (int) $this->conn()->lastInsertId();
    }

    private function student(Course $course, string $username): User
    {
        $user = $this->createUser($username);
        $course->addUserAsStudent($user);
        $this->getEntityManager()->persist($course);
        $this->getEntityManager()->flush();

        return $user;
    }

    public function testStudentsOfTheCourseAreCountedAndNobodyElse(): void
    {
        $course = $this->createCourse('bd_count');
        $other = $this->createCourse('bd_count_other');

        self::assertSame(0, $this->block->getStudentCount((int) $course->getId()), 'no learner reads 0, not an undefined variable');

        $this->student($course, 'bd_count_a');
        $this->student($course, 'bd_count_b');
        $this->student($other, 'bd_count_c');
        $teacher = $this->createUser('bd_count_teacher');
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->persist($course);
        $this->getEntityManager()->flush();

        self::assertSame(2, $this->block->getStudentCount((int) $course->getId()));
        self::assertSame(1, $this->block->getStudentCount((int) $other->getId()));
    }

    public function testTheFirstActiveAttendanceOfTheBaseCourseIsTheOneReported(): void
    {
        $course = $this->createCourse('bd_att');
        $other = $this->createCourse('bd_att_other');
        $session = $this->createSession('bd_att_session');

        self::assertNull($this->block->getFirstAttendance((int) $course->getId()));

        $this->attendance($course, 'inactive', 0);
        $this->attendance($course, 'in a session', 1, 1, $session);
        $this->attendance($other, 'of another course');
        self::assertNull($this->block->getFirstAttendance((int) $course->getId()), 'inactive, session and foreign attendances do not count');

        $deleted = $this->attendance($course, 'deleted');
        $this->conn()->executeStatement(
            'UPDATE resource_link SET deleted_at = NOW() WHERE resource_node_id = ?',
            [$deleted->getResourceNode()->getId()]
        );
        self::assertNull($this->block->getFirstAttendance((int) $course->getId()), 'a deleted attendance does not count');

        $first = $this->attendance($course, 'first', 1, 5);
        $this->attendance($course, 'second');

        self::assertSame(
            ['id' => (int) $first->getIid(), 'qualifyMax' => 5],
            $this->block->getFirstAttendance((int) $course->getId())
        );
    }

    public function testTheGradebookEvaluationsAreThoseOfTheLastRootCategoryOfTheBaseCourse(): void
    {
        $course = $this->createCourse('bd_gb');
        $other = $this->createCourse('bd_gb_other');
        $session = $this->createSession('bd_gb_session');

        self::assertSame([], $this->block->getGradebookEvaluations((int) $course->getId()));

        $old = $this->category($course, 'old root');
        $this->evaluation($course, $old, 'Old exam');
        $root = $this->category($course, 'root');
        $child = $this->category($course, 'child', $root);
        $this->category($course, 'session root', null, $session);
        $foreign = $this->category($other, 'foreign root');
        $this->evaluation($other, $foreign, 'Foreign exam');
        $this->evaluation($course, $child, 'Child exam');
        $second = $this->evaluation($course, $root, 'Second');
        // inserted in the reverse order of their ids on purpose
        $first = $this->evaluation($course, $root, 'First');

        $rows = $this->block->getGradebookEvaluations((int) $course->getId());

        self::assertSame(
            [
                ['id' => $second, 'title' => 'Second', 'categoryId' => (int) $root->getId()],
                ['id' => $first, 'title' => 'First', 'categoryId' => (int) $root->getId()],
            ],
            $rows,
            'only the evaluations of the last root category, by id'
        );
    }

    public function testTheRowOfACourseCarriesTheTitleTheLearnersTheEvaluationsAndTheAttendanceLink(): void
    {
        $course = $this->createCourse('bd_row');
        $this->student($course, 'bd_row_a');
        $attendance = $this->attendance($course, 'sheet', 1, 3);
        $category = $this->category($course, 'root');
        $evaluationId = $this->evaluation($course, $category, 'Mid <b>term</b>');

        $this->setCourses([['real_id' => $course->getId(), 'title' => 'A & B']]);
        $rows = $this->block->get_course_information_data();

        self::assertCount(1, $rows);
        [$title, $learners, $score, $attendanceCell] = $rows[0];
        self::assertSame('A &amp; B', $title);
        self::assertSame(1, $learners);
        self::assertStringContainsString('gradebook/redirect?', $score);
        self::assertStringContainsString('evaluationId='.$evaluationId, $score);
        self::assertStringContainsString('categoryId='.$category->getId(), $score);
        self::assertStringContainsString('cid='.$course->getId(), $score);
        self::assertStringContainsString('Mid &lt;b&gt;term&lt;/b&gt;', $score, 'the title of an evaluation is text');
        self::assertStringNotContainsString('<b>', $score);
        self::assertStringContainsString('attendance_id='.$attendance->getIid(), $attendanceCell);
        self::assertStringContainsString('action=attendance_sheet_print', $attendanceCell);
        self::assertStringContainsString('cidReq='.$course->getCode(), $attendanceCell);
    }

    public function testACourseWithoutGradebookNorAttendanceReadsNotAvailable(): void
    {
        $course = $this->createCourse('bd_empty');
        $this->attendance($course, 'without score', 1, 0);

        $this->setCourses([['real_id' => $course->getId(), 'title' => 'Empty']]);
        $rows = $this->block->get_course_information_data();

        self::assertSame(['Empty', 0, get_lang('Not available'), get_lang('Not available')], $rows[0]);
    }

    public function testAnUnknownCourseIsSkipped(): void
    {
        $this->setCourses([['real_id' => 99999999, 'title' => 'Gone']]);

        self::assertSame([], $this->block->get_course_information_data());
    }

    public function testTheCoursesFollowedByTheHrManagerAreTheOnesListed(): void
    {
        $course = $this->createCourse('bd_hrm');
        $hrm = $this->createUser('bd_hrm_user');
        $this->conn()->executeStatement('UPDATE user SET status = ? WHERE id = ?', [DRH, $hrm->getId()]);
        $this->conn()->insert('course_rel_user', [
            'user_id' => $hrm->getId(),
            'c_id' => $course->getId(),
            'relation_type' => COURSE_RELATION_TYPE_RRHH,
            'status' => DRH,
            'is_tutor' => 0,
            'sort' => 0,
            'user_course_cat' => 0,
            'progress' => 0,
        ]);

        $block = new BlockDaily((int) $hrm->getId());
        $titles = array_column($block->get_course_information_data(), 0);

        self::assertSame(['bd_hrm'], array_map(static fn (string $title): string => $title, $titles));
        self::assertSame(1, $block->get_number_of_courses());
    }

    /**
     * @param list<array<string, mixed>> $courses
     */
    private function setCourses(array $courses): void
    {
        $property = (new ReflectionClass(BlockDaily::class))->getProperty('courses');
        $property->setAccessible(true);
        $property->setValue($this->block, $courses);
    }
}
