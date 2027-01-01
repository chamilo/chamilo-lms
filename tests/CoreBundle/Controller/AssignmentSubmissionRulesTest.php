<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Repository\CStudentPublicationRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * deleteSubmission()/editSubmission() only checked DELETE/EDIT on the submission's own resource
 * node, which ResourceNodeVoter grants to the submission's creator (the student) regardless of
 * MobileAssignmentSubmissionAccess::capabilities() -- the real rules (course setting, already
 * reviewed, locked session). A student could delete or rewrite a graded submission. The AI task
 * grader routes had the same gap: a student passed the EDIT check on their own submission node and
 * reached a teacher-only feature.
 */
class AssignmentSubmissionRulesTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testStudentCannotDeleteOwnSubmissionByDefault(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_default');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/assignments/submissions/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->findSubmission($submission->getIid()), 'The submission must not have been deleted.');
    }

    /**
     * CStudentPublicationDeleteProcessor (the API Platform route's own Delete operation, a sibling to
     * the legacy deleteSubmission() route covered above) only checked DELETE on the resource
     * node, the same gap: a student is the submission's creator, so ResourceNodeVoter grants it
     * regardless of MobileAssignmentSubmissionAccess::capabilities().
     */
    public function testStudentCannotDeleteOwnSubmissionViaApiPlatformByDefault(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_api_default');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/api/c_student_publications/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->findSubmission($submission->getIid()), 'The submission must not have been deleted.');
    }

    /**
     * A third sibling path to the same gap: DELETE /api/resource_nodes/{id}, the generic
     * ResourceNode operation, never went through CStudentPublicationDeleteProcessor at all --
     * ResourceNodeVoter's own creator shortcut granted the submission's student creator DELETE
     * on the node directly, with none of the submission rules applied.
     */
    public function testStudentCannotDeleteOwnSubmissionNodeViaGenericResourceNodeRouteByDefault(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_node_default');
        $submission = $this->createSubmission($ctx);
        $nodeId = $submission->getResourceNode()->getId();

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/api/resource_nodes/'.$nodeId.'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->findSubmission($submission->getIid()), 'The submission must not have been deleted.');
    }

    /**
     * Regression: the ResourceNodeVoter gate must not over-block -- a student whose course
     * setting allows self-deletion of an unreviewed submission still gets through, same as the
     * other two routes.
     */
    public function testStudentCanDeleteOwnSubmissionNodeViaGenericResourceNodeRouteWhenAllowed(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_node_allowed');
        $this->allowStudentsToDeleteOwnPublication($ctx['course']);
        $submission = $this->createSubmission($ctx);
        $nodeId = $submission->getResourceNode()->getId();

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/api/resource_nodes/'.$nodeId.'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertNull($this->findSubmission($submission->getIid()));
    }

    /**
     * Regression: the teacher is not the submission's creator and the new gate only applies to a
     * non-teacher, so this must keep working through the generic route too.
     */
    public function testTeacherCanDeleteAStudentSubmissionNodeViaGenericResourceNodeRoute(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_node_teacher');
        $submission = $this->createSubmission($ctx);
        $nodeId = $submission->getResourceNode()->getId();

        $client->loginUser($ctx['teacher']);
        $client->request(
            'DELETE',
            '/api/resource_nodes/'.$nodeId.'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertNull($this->findSubmission($submission->getIid()));
    }

    public function testStudentCannotEditOwnSubmissionByDefault(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('edit_default');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'PATCH',
            '/assignments/submissions/'.$submission->getIid().'/edit?cid='.$ctx['course']->getId(),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode(['title' => 'Rewritten title'])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('Submission', $this->findSubmission($submission->getIid())?->getTitle());
    }

    public function testStudentCannotDeleteAGradedSubmissionEvenWhenCourseSettingAllowsDeletion(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_graded');
        $this->allowStudentsToDeleteOwnPublication($ctx['course']);
        $submission = $this->createSubmission($ctx);
        $submission->setQualificatorId((int) $ctx['teacher']->getId());
        $this->getEntityManager()->flush();

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/assignments/submissions/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->findSubmission($submission->getIid()), 'A graded submission must not be deletable by its student.');
    }

    /**
     * AssignmentController::uploadCorrectionsPackage() records a qualification date and an
     * uploaded correction but, before this fix, never set qualificatorId -- the only field
     * capabilities() checked to detect a reviewed submission. A submission corrected that way
     * must stay locked exactly like one graded through the normal qualification flow.
     */
    public function testStudentCannotDeleteASubmissionReviewedOnlyThroughACorrectionUpload(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_correction_reviewed');
        $this->allowStudentsToDeleteOwnPublication($ctx['course']);
        $submission = $this->createSubmission($ctx);
        // No qualificatorId set, matching what uploadCorrectionsPackage() wrote before this fix.
        $submission->setDateOfQualification(new DateTime());
        $this->getEntityManager()->flush();

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/assignments/submissions/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->findSubmission($submission->getIid()), 'A corrected submission must not be deletable by its student.');
    }

    public function testStudentCanDeleteOwnUnreviewedSubmissionWhenCourseSettingAllowsIt(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_allowed');
        $this->allowStudentsToDeleteOwnPublication($ctx['course']);
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'DELETE',
            '/assignments/submissions/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertNull($this->findSubmission($submission->getIid()));
    }

    /**
     * Regression: the teacher is not the submission's creator, so this must keep working exactly
     * as before regardless of the student-only course setting.
     */
    public function testTeacherCanDeleteAStudentSubmissionRegardlessOfCourseSetting(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('del_teacher');
        $submission = $this->createSubmission($ctx);
        $submission->setQualificatorId((int) $ctx['teacher']->getId());
        $this->getEntityManager()->flush();

        $client->loginUser($ctx['teacher']);
        $client->request(
            'DELETE',
            '/assignments/submissions/'.$submission->getIid().'?cid='.$ctx['course']->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertNull($this->findSubmission($submission->getIid()));
    }

    public function testStudentCannotRequestAiGradingOfOwnSubmission(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('ai_grade');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'POST',
            '/assignments/submissions/'.$submission->getIid().'/ai-task-grade?cid='.$ctx['course']->getId(),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode([])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testStudentCannotRequestAiGradeCapabilitiesOfOwnSubmission(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('ai_caps');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['student']);
        $client->request(
            'GET',
            '/assignments/submissions/'.$submission->getIid().'/ai-task-grade-capabilities?cid='.$ctx['course']->getId(),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * Regression: the teacher must still reach the feature (and see it is simply not configured
     * in this test environment, rather than being blocked by authorization).
     */
    public function testTeacherReachesAiGradeCapabilitiesOfAStudentSubmission(): void
    {
        $client = static::createClient();
        $ctx = $this->bootstrap('ai_teacher');
        $submission = $this->createSubmission($ctx);

        $client->loginUser($ctx['teacher']);
        $client->request(
            'GET',
            '/assignments/submissions/'.$submission->getIid().'/ai-task-grade-capabilities?cid='.$ctx['course']->getId(),
        );

        // The AI task grader is not configured in this test environment, so the feature-flag check
        // itself answers 403 -- what matters here is that authorization was passed first (a denial
        // at that stage would instead carry no "message" body at all).
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame('AI task grader is not enabled for this course.', $data['message'] ?? null);
    }

    /**
     * @return array{course: Course, teacher: User, student: User, assignment: CStudentPublication}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepository */
        $courseRepository = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Sub rules '.$suffix);
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('subrules_teacher_'.$suffix);
        $student = $this->createUser('subrules_student_'.$suffix, '', '', 'ROLE_STUDENT');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $courseRepository->update($course);

        $assignment = (new CStudentPublication())
            ->setTitle('Assignment '.$suffix)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->addCourseLink($course)
        ;

        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        return [
            'course' => $course,
            'teacher' => $teacher,
            'student' => $student,
            'assignment' => $assignment,
        ];
    }

    /**
     * @param array{course: Course, teacher: User, student: User, assignment: CStudentPublication} $ctx
     */
    private function createSubmission(array $ctx): CStudentPublication
    {
        $submission = (new CStudentPublication())
            ->setTitle('Submission')
            ->setDescription('')
            ->setPublicationParent($ctx['assignment'])
            ->setParent($ctx['assignment'])
            ->setFiletype('file')
            ->setWeight(100)
            ->setCreator($ctx['student'])
            ->setUser($ctx['student'])
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($ctx['course'])
        ;

        /** @var CStudentPublicationRepository $repository */
        $repository = self::getContainer()->get(CStudentPublicationRepository::class);
        $repository->create($submission);

        return $submission;
    }

    private function allowStudentsToDeleteOwnPublication(Course $course): void
    {
        $em = $this->getEntityManager();
        $setting = $em->getRepository(CCourseSetting::class)->findOneBy([
            'cId' => $course->getId(),
            'variable' => 'student_delete_own_publication',
        ]) ?? (new CCourseSetting())
            ->setCId((int) $course->getId())
            ->setVariable('student_delete_own_publication')
            ->setTitle('student_delete_own_publication')
        ;
        $setting->setValue('1');
        $em->persist($setting);
        $em->flush();
    }

    private function findSubmission(?int $iid): ?CStudentPublication
    {
        $em = $this->getEntityManager();
        $em->clear();

        return null === $iid ? null : $em->getRepository(CStudentPublication::class)->find($iid);
    }
}
