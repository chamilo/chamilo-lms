<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\Exercise;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Teachers are told, in the list of the questions of a test, which delineation questions cannot validate attempts
 * yet because their thresholds are not set. Only teachers get this list, so learners never see the warning.
 */
final class ExerciseQuestionDelineationWarningTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const HOT_SPOT_DELINEATION = 8;
    private const UNIQUE_ANSWER = 1;

    public function testADelineationQuestionWithoutThresholdsIsFlaggedAndOtherTypesNever(): void
    {
        $ctx = $this->bootstrapScenario('flag');
        $delineation = $this->addQuestion($ctx['quiz'], self::HOT_SPOT_DELINEATION, null);
        $unique = $this->addQuestion($ctx['quiz'], self::UNIQUE_ANSWER, null);

        $flags = $this->flags($ctx);

        $this->assertTrue($flags[$delineation]);
        $this->assertFalse($flags[$unique]);
    }

    public function testAScenarioWithoutThresholdsStillWarns(): void
    {
        $ctx = $this->bootstrapScenario('scenario');
        $q = $this->addQuestion($ctx['quiz'], self::HOT_SPOT_DELINEATION, '{"failure":{"type":"repeat","url":""}}');

        $this->assertTrue($this->flags($ctx)[$q]);
    }

    public function testTheWarningDisappearsOnceThresholdsAreSet(): void
    {
        $ctx = $this->bootstrapScenario('set');
        $q = $this->addQuestion(
            $ctx['quiz'],
            self::HOT_SPOT_DELINEATION,
            '{"thresholds":{"1":{"minOverlap":60,"maxExcess":20,"maxMissing":30}}}'
        );

        $this->assertFalse($this->flags($ctx)[$q]);
    }

    public function testThresholdsBelongToTheQuizSoAReusedQuestionWarnsInTheOtherQuiz(): void
    {
        $first = $this->bootstrapScenario('reuse_a');
        $q = $this->addQuestion(
            $first['quiz'],
            self::HOT_SPOT_DELINEATION,
            '{"thresholds":{"1":{"minOverlap":60,"maxExcess":20,"maxMissing":30}}}'
        );
        $second = $this->bootstrapScenario('reuse_b');
        $this->link($second['quiz'], $q, null);

        $this->assertFalse($this->flags($first)[$q]);
        $this->assertTrue($this->flags($second)[$q]);
    }

    public function testLearnersCannotReadTheList(): void
    {
        $ctx = $this->bootstrapScenario('learner');
        $this->addQuestion($ctx['quiz'], self::HOT_SPOT_DELINEATION, null);

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['learner']));
        $client->request('GET', $this->url($ctx));

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * @param array{course: Course, quiz: CQuiz, learner: User} $ctx
     *
     * @return array<int, bool> the "thresholds missing" flag of each question id
     */
    private function flags(array $ctx): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($this->getAdmin()));
        $questions = $client->request('GET', $this->url($ctx))->toArray()['questions'];

        $flags = [];
        foreach ($questions as $question) {
            $flags[(int) $question['id']] = $question['delineationThresholdsMissing'];
        }

        return $flags;
    }

    /**
     * @param array{course: Course, quiz: CQuiz, learner: User} $ctx
     */
    private function url(array $ctx): string
    {
        return '/api/exercise/questions/'.$ctx['quiz']->getIid().'?cid='.$ctx['course']->getId().'&sid=0';
    }

    private function addQuestion(CQuiz $quiz, int $type, ?string $destination): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('c_quiz_question', [
            'question' => 'dw_question_'.$type,
            'ponderation' => 10.0,
            'position' => 0,
            'type' => $type,
            'level' => 0,
            'mandatory' => 0,
            'extra' => '',
        ]);
        $id = (int) $conn->lastInsertId();
        $this->link($quiz, $id, $destination);

        return $id;
    }

    private function link(CQuiz $quiz, int $questionId, ?string $destination): void
    {
        $this->getEntityManager()->getConnection()->insert('c_quiz_rel_question', [
            'quiz_id' => $quiz->getIid(),
            'question_id' => $questionId,
            'question_order' => 1,
            'destination' => $destination,
        ]);
    }

    /**
     * @return array{course: Course, quiz: CQuiz, learner: User}
     */
    private function bootstrapScenario(string $suffix): array
    {
        $course = $this->createCourse('Delineation warning '.$suffix);
        $learner = $this->createUser('delineation_warning_learner_'.$suffix);
        $course->addUserAsStudent($learner);
        $this->getEntityManager()->flush();

        $quiz = (new CQuiz())
            ->setTitle('Delineation warning '.$suffix)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return ['course' => $course, 'quiz' => $quiz, 'learner' => $learner];
    }
}
