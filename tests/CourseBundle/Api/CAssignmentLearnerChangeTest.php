<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;

/**
 * The course decides whether learners may change what they already handed in, and a reviewed submission is final.
 * Every way to change a submission must follow this, whatever the learner owns.
 */
final class CAssignmentLearnerChangeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @dataProvider changes
     */
    public function testLearnerCannotChangeWhenTheCourseDoesNotAllowIt(string $method, string $path): void
    {
        $ctx = $this->bootstrapScenario(false);

        $this->change($ctx, $ctx['student'], $method, $path);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Submission', $this->reload($ctx['submission'])?->getTitle());
    }

    /**
     * @dataProvider changes
     */
    public function testLearnerCannotChangeAReviewedSubmission(string $method, string $path): void
    {
        $ctx = $this->bootstrapScenario(true);
        $ctx['submission']->setQualification(12)->setQualificatorId((int) $ctx['teacher']->getId());
        $this->getEntityManager()->flush();

        $this->change($ctx, $ctx['student'], $method, $path);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Submission', $this->reload($ctx['submission'])?->getTitle());
    }

    /**
     * @dataProvider changes
     */
    public function testLearnerCanChangeWhenTheCourseAllowsIt(string $method, string $path): void
    {
        $ctx = $this->bootstrapScenario(true);

        $this->change($ctx, $ctx['student'], $method, $path);

        $this->assertResponseIsSuccessful();
        $this->assertSame('PATCH' === $method ? 'Changed' : null, $this->reload($ctx['submission'])?->getTitle());
    }

    /**
     * @dataProvider changes
     */
    public function testTeacherCanAlwaysChangeASubmission(string $method, string $path): void
    {
        $ctx = $this->bootstrapScenario(false);

        $this->change($ctx, $ctx['teacher'], $method, $path);

        $this->assertResponseIsSuccessful();
        $this->assertSame('PATCH' === $method ? 'Changed' : null, $this->reload($ctx['submission'])?->getTitle());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function changes(): iterable
    {
        yield 'edit' => ['PATCH', '/assignments/submissions/%d/edit'];

        yield 'delete' => ['DELETE', '/assignments/submissions/%d'];

        yield 'delete with the API' => ['DELETE', '/api/c_student_publications/%d'];
    }

    /**
     * @param array{course: Course, submission: CAssignment, ...} $ctx
     */
    private function change(array $ctx, User $user, string $method, string $path): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            $method,
            \sprintf($path, $ctx['submission']->getIid()).'?cid='.$ctx['course']->getId(),
            'PATCH' === $method ? ['json' => ['title' => 'Changed']] : []
        );
    }

    /**
     * @return array{course: Course, teacher: User, student: User, submission: CStudentPublication}
     */
    private function bootstrapScenario(bool $learnersMayChange): array
    {
        $course = $this->createCourse('Submission change course');
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('submission_change_teacher');
        $student = $this->createUser('submission_change_student');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $assignment = (new CStudentPublication())
            ->setTitle('Assignment')
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->addCourseLink($course)
        ;
        $submission = (new CStudentPublication())
            ->setTitle('Submission')
            ->setParent($assignment)
            ->setPublicationParent($assignment)
            ->setFiletype('file')
            ->setWeight(0)
            ->setCreator($student)
            ->setUser($student)
            ->setActive(1)
            ->addCourseLink($course)
        ;
        $setting = (new CCourseSetting())
            ->setCId((int) $course->getId())
            ->setVariable('student_delete_own_publication')
            ->setTitle('student_delete_own_publication')
            ->setCategory('work')
            ->setValue($learnersMayChange ? '1' : '0')
        ;

        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->persist($submission);
        $em->persist($setting);
        $em->flush();

        Database::setManager($em);
        // The function keeps its answers in a static array: force the reload.
        api_get_course_setting('student_delete_own_publication', $course, true);

        return ['course' => $course, 'teacher' => $teacher, 'student' => $student, 'submission' => $submission];
    }

    private function reload(CStudentPublication $submission): ?CStudentPublication
    {
        $iid = $submission->getIid();
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(CStudentPublication::class)->find($iid);
    }
}
