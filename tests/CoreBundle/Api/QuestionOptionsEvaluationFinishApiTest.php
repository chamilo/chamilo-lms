<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ExtraFieldValue;
use QuestionOptionsEvaluationPlugin;

/**
 * A finished Vue attempt must apply the stored QuestionOptionsEvaluation formula.
 * Two right answers and one wrong answer on a 20-point test are 13.33 without the plugin
 * and 6.67 with "Successes - Failures".
 */
final class QuestionOptionsEvaluationFinishApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const TYPE_UNIQUE = 1;

    public function testFinishAppliesSuccessesMinusFailures(): void
    {
        $this->enablePlugin();
        [$course, $learner, $quiz, $questions] = $this->createThreeQuestionQuiz();
        $this->saveFormula((int) $quiz->getIid(), QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_FAILURES);

        $attemptId = $this->finishAttempt($course, $learner, $quiz, $questions, [true, true, false]);
        $finished = $this->requestFinish($course, $learner, $quiz, $attemptId);

        $this->assertEqualsWithDelta(20.0 / 3.0, (float) $finished['score'], 0.01);
        $this->assertEqualsWithDelta(20.0, (float) $finished['maxScore'], 0.01);
    }

    public function testFinishKeepsNativeScoreWhenNoPenaltyFormulaIsSelected(): void
    {
        $this->enablePlugin();
        [$course, $learner, $quiz, $questions] = $this->createThreeQuestionQuiz();
        $this->saveFormula((int) $quiz->getIid(), QuestionOptionsEvaluationPlugin::FORMULA_NONE);

        $attemptId = $this->finishAttempt($course, $learner, $quiz, $questions, [true, true, false]);
        $finished = $this->requestFinish($course, $learner, $quiz, $attemptId);

        $this->assertEqualsWithDelta(40.0 / 3.0, (float) $finished['score'], 0.01);
        $this->assertEqualsWithDelta(20.0, (float) $finished['maxScore'], 0.01);
    }

    private function enablePlugin(): void
    {
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());

        $plugin = $em->getRepository(Plugin::class)->findOneBy(['title' => 'QuestionOptionsEvaluation'])
            ?? (new Plugin())->setTitle('QuestionOptionsEvaluation')->setSource(Plugin::SOURCE_OFFICIAL);
        $plugin->setInstalled(true)->setInstalledVersion('1.0');
        $rel = $plugin->getId()
            ? $em->getRepository(AccessUrlRelPlugin::class)->findOneBy(['plugin' => $plugin, 'url' => $this->getAccessUrl()])
            : null;
        if (null === $rel) {
            $rel = (new AccessUrlRelPlugin())->setUrl($this->getAccessUrl());
            $plugin->addConfigurationsInUrl($rel);
        }
        $rel->setActive(true);
        $em->persist($plugin);
        $em->persist($rel);
        $em->flush();

        QuestionOptionsEvaluationPlugin::create()->install();
    }

    /**
     * @return array{0: Course, 1: User, 2: CQuiz, 3: array<int, array{id: int, right: int, wrong: int}>}
     */
    private function createThreeQuestionQuiz(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $course = $this->createCourse('Question options evaluation '.$suffix);
        $learner = $this->createUser('qoe_'.$suffix);
        $course->addUserAsStudent($learner);

        $quiz = (new CQuiz())
            ->setTitle('Question options evaluation '.$suffix)
            ->setFeedbackType(0)
            ->setMaxAttempt(0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $em = $this->getEntityManager();
        $questions = [];
        $weight = 20.0 / 3.0;
        for ($position = 1; $position <= 3; ++$position) {
            $question = (new CQuizQuestion())
                ->setQuestion('Question '.$position)
                ->setType(self::TYPE_UNIQUE)
                ->setPonderation($weight)
                ->setPosition($position)
                ->setLevel(1)
                ->setCreator($this->getAdmin())
                ->setParent($course)
                ->addCourseLink($course)
            ;
            self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

            $right = $this->createAnswer($question, 1, true, $weight);
            $wrong = $this->createAnswer($question, 2, false);
            $relation = (new CQuizRelQuestion())
                ->setQuiz($quiz)
                ->setQuestion($question)
                ->setQuestionOrder($position)
            ;
            $em->persist($relation);
            $em->flush();

            $questions[] = [
                'id' => (int) $question->getIid(),
                'right' => (int) $right->getIid(),
                'wrong' => (int) $wrong->getIid(),
            ];
        }

        return [$course, $learner, $quiz, $questions];
    }

    private function createAnswer(CQuizQuestion $question, int $position, bool $isRight, float $weight = 0.0): CQuizAnswer
    {
        $answer = (new CQuizAnswer())
            ->setQuestion($question)
            ->setAnswer($isRight ? 'Right' : 'Wrong')
            ->setCorrect($isRight ? 1 : 0)
            ->setPonderation($isRight ? $weight : 0.0)
            ->setPosition($position)
        ;
        $this->getEntityManager()->persist($answer);

        return $answer;
    }

    private function saveFormula(int $exerciseId, int $formula): void
    {
        $extraFieldValue = new ExtraFieldValue('exercise');
        $extraFieldValue->saveFieldValues([
            'item_id' => $exerciseId,
            'extra_'.QuestionOptionsEvaluationPlugin::EXTRAFIELD_FORMULA => (string) $formula,
        ]);
        $this->assertSame(
            $formula,
            QuestionOptionsEvaluationPlugin::create()->getStoredFormulaForExercise($exerciseId),
        );
    }

    /**
     * @param array<int, array{id: int, right: int, wrong: int}> $questions
     * @param array<int, bool>                                   $correctness
     */
    private function finishAttempt(Course $course, User $learner, CQuiz $quiz, array $questions, array $correctness): int
    {
        $attemptId = (int) $this->send($course, $learner, $quiz, 'POST', '/attempt', [
            'exerciseId' => (int) $quiz->getIid(),
        ])['attemptId'];

        foreach ($questions as $index => $question) {
            $this->send($course, $learner, $quiz, 'POST', '/attempt/'.$attemptId.'/answer', [
                'questionId' => $question['id'],
                'answer' => ['choice' => $correctness[$index] ? $question['right'] : $question['wrong']],
                'navigationAction' => 'none',
            ]);
        }

        return $attemptId;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestFinish(Course $course, User $learner, CQuiz $quiz, int $attemptId): array
    {
        return $this->send($course, $learner, $quiz, 'POST', '/attempt/'.$attemptId.'/finish', [
            'confirmedSavedAnswers' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function send(Course $course, User $learner, CQuiz $quiz, string $method, string $path, array $json = []): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($learner))->request(
            $method,
            '/api/exercise/runtime/'.$quiz->getIid().$path.'?cid='.$course->getId().'&sid=0&gid=0',
            ['json' => $json],
        );
        $this->assertResponseIsSuccessful();

        return $response->toArray();
    }
}
