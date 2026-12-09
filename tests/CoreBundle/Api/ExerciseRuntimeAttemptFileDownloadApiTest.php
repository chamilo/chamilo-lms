<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The exercise runtime serves the files of an attempt to the users who may read the attempt
 * (TrackEExerciseVoter), as the legacy result pages do: the course tutor reads them too.
 *
 * The tracking rows are written straight through DBAL, as in TrackEAttemptApiSecurityTest.
 */
final class ExerciseRuntimeAttemptFileDownloadApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheLearnerDownloadsTheirAnswerFile(): void
    {
        $ctx = $this->bootstrapScenario('own');

        $this->download($ctx, $ctx['learner']);

        $this->assertResponseStatusCodeSame(200);
    }

    public function testTheCourseTeacherDownloadsTheAnswerFile(): void
    {
        $ctx = $this->bootstrapScenario('tea');

        $this->download($ctx, $ctx['teacher']);

        $this->assertResponseStatusCodeSame(200);
    }

    public function testTheCourseTutorDownloadsTheAnswerFile(): void
    {
        $ctx = $this->bootstrapScenario('tut');

        $this->download($ctx, $ctx['tutor']);

        $this->assertResponseStatusCodeSame(200);
    }

    public function testAnotherLearnerOfTheCourseIsDenied(): void
    {
        $ctx = $this->bootstrapScenario('oth');

        $this->download($ctx, $ctx['otherLearner']);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * @param array{course: Course, quizId: int, trackExerciseId: int, resourceNodeId: int, ...} $ctx
     */
    private function download(array $ctx, User $user): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            \sprintf(
                '/api/exercise/runtime/%d/attempt/%d/file/%d/download?cid=%d',
                $ctx['quizId'],
                $ctx['trackExerciseId'],
                $ctx['resourceNodeId'],
                $ctx['course']->getId(),
            ),
        );
    }

    /**
     * @return array{
     *     course: Course,
     *     learner: User,
     *     teacher: User,
     *     tutor: User,
     *     otherLearner: User,
     *     quizId: int,
     *     trackExerciseId: int,
     *     resourceNodeId: int
     * }
     */
    private function bootstrapScenario(string $suffix): array
    {
        $em = $this->getEntityManager();
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('ERAFD'.$suffix);
        $learner = $this->createUser('erafd_learner_'.$suffix);
        $teacher = $this->createUser('erafd_teacher_'.$suffix);
        $tutor = $this->createUser('erafd_tutor_'.$suffix);
        $otherLearner = $this->createUser('erafd_other_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($otherLearner);
        $course->addSubscription(
            (new CourseRelUser())
                ->setUser($tutor)
                ->setRelationType(0)
                ->setStatus(CourseRelUser::STUDENT)
                ->setTutor(true)
        );
        $courseRepo->update($course);

        $quiz = (new CQuiz())
            ->setTitle('Attempt file download '.$suffix)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $connection = $em->getConnection();
        $connection->insert('track_e_exercises', [
            'exe_user_id' => (int) $learner->getId(),
            'c_id' => (int) $course->getId(),
            'session_id' => null,
            'exe_exo_id' => (int) $quiz->getIid(),
            'exe_date' => '2026-01-01 10:00:00',
            'score' => 0.0,
            'max_score' => 10.0,
            'user_ip' => '127.0.0.1',
            'status' => '',
            'data_tracking' => '',
            'start_date' => '2026-01-01 09:00:00',
            'steps_counter' => 0,
            'orig_lp_id' => 0,
            'orig_lp_item_id' => 0,
            'exe_duration' => 60,
            'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);
        $trackExerciseId = (int) $connection->lastInsertId();

        $connection->insert('track_e_attempt', [
            'exe_id' => $trackExerciseId,
            'user_id' => (int) $learner->getId(),
            'question_id' => 1,
            'answer' => '',
            'teacher_comment' => '',
            'marks' => 0.0,
            'tms' => '2026-01-01 10:00:00',
            'seconds_spent' => 30,
        ]);
        $attemptRow = $em->find(TrackEAttempt::class, (int) $connection->lastInsertId());

        $node = (new ResourceNode())
            ->setTitle('answer.txt')
            ->setResourceType($em->getRepository(ResourceType::class)->findOneBy(['title' => 'attempt_file']))
            ->setCreator($learner)
        ;
        $em->persist($node);
        $resourceFile = (new ResourceFile())
            ->setResourceNode($node)
            ->setFile(CreateUploadedFileHelper::fromString('answer.txt', 'text/plain', 'the answer under test'))
        ;
        $em->persist($resourceFile);
        $node->addResourceFile($resourceFile);

        $attemptFile = (new AttemptFile())->setResourceNode($node);
        $attemptRow->addAttemptFile($attemptFile);
        $em->persist($attemptFile);
        $em->flush();

        return [
            'course' => $course,
            'learner' => $learner,
            'teacher' => $teacher,
            'tutor' => $tutor,
            'otherLearner' => $otherLearner,
            'quizId' => (int) $quiz->getIid(),
            'trackExerciseId' => $trackExerciseId,
            'resourceNodeId' => (int) $node->getId(),
        ];
    }
}
