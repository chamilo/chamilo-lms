<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseRuntimeAnswer;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptLog;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ExerciseHotspotGeometryHelper;
use Chamilo\CoreBundle\Helpers\ExerciseLearnpathVisibilityHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptLogService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Exercise\ExerciseRuntimeAnswerProcessor;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * With the "direct feedback as pop-up" mode, the result of an answer is shown as soon as it is saved (also with the
 * "Save draft" button). The learner used to close the pop-up, pick the right answer and get full marks, because every
 * save replaced the previous answer. Once a question was revealed, that answer must be kept, question by question:
 * the other questions of the attempt stay editable, whatever the order they are answered in.
 */
final class ExerciseRuntimeAnswerRevealLockTest extends TestCase
{
    private const FEEDBACK_TYPE_POPUP = 3;
    private const FEEDBACK_TYPE_DIRECT = 1;
    private const TYPE_UNIQUE = 1;
    private const TYPE_MULTIPLE = 2;
    private const TYPE_MATCHING = 4;
    private const TYPE_DRAGGABLE = 18;
    private const QUESTION_A = 20;
    private const QUESTION_B = 21;
    private const QUESTION_C = 22;

    public function testChangingTheAnswerOfARevealedQuestionIsRefusedBeforeAnyWrite(): void
    {
        $scenario = $this->scenario(self::TYPE_UNIQUE, self::QUESTION_A, savedRows: $this->oneRow());
        $scenario['entityManager']->expects($this->never())->method('remove');
        $scenario['entityManager']->expects($this->never())->method('persist');
        $scenario['entityManager']->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedHttpException::class);

        $this->process($scenario, ['choice' => 12]);
    }

    public function testClearingTheAnswerOfARevealedQuestionIsRefusedBeforeAnyWrite(): void
    {
        $scenario = $this->scenario(self::TYPE_UNIQUE, self::QUESTION_A, savedRows: $this->oneRow());
        $scenario['entityManager']->expects($this->never())->method('remove');
        $scenario['entityManager']->expects($this->never())->method('persist');
        $scenario['entityManager']->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedHttpException::class);

        $this->process($scenario, []);
    }

    public function testAnswerAfterAnEmptyRevealedSaveIsRefusedBeforeAnyWrite(): void
    {
        // An empty save shows "Incorrect" in the pop-up but writes no answer row, only a "cleared" log entry.
        $scenario = $this->scenario(self::TYPE_UNIQUE, self::QUESTION_A, logEvents: ['cleared']);
        $scenario['entityManager']->expects($this->never())->method('remove');
        $scenario['entityManager']->expects($this->never())->method('persist');
        $scenario['entityManager']->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedHttpException::class);

        $this->process($scenario, ['choice' => 11]);
    }

    public function testSavingTheSameEmptyAnswerAgainIsAccepted(): void
    {
        $scenario = $this->scenario(self::TYPE_UNIQUE, self::QUESTION_A, logEvents: ['cleared']);
        $scenario['entityManager']->expects($this->atLeastOnce())->method('flush');

        $this->process($scenario, []);
    }

    public function testSameBoxesInAnotherOrderAreAcceptedForAMultipleChoice(): void
    {
        $scenario = $this->scenario(
            self::TYPE_MULTIPLE,
            self::QUESTION_A,
            savedRows: [['answer' => '11', 'position' => 0], ['answer' => '12', 'position' => 1]],
        );
        $scenario['entityManager']->expects($this->atLeastOnce())->method('flush');

        $response = $this->process($scenario, ['choices' => [12, 11]]);

        $this->assertTrue($response->success);
    }

    public function testAnotherBoxOnAMultipleChoiceIsRefused(): void
    {
        $scenario = $this->scenario(
            self::TYPE_MULTIPLE,
            self::QUESTION_A,
            savedRows: [['answer' => '11', 'position' => 0], ['answer' => '12', 'position' => 1]],
        );
        $scenario['entityManager']->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedHttpException::class);

        $this->process($scenario, ['choices' => [11, 13]]);
    }

    public function testQuestionNeverRevealedStaysEditableAfterAnotherQuestionWasRevealed(): void
    {
        // Free navigation: the learner answered the question C first, then comes back to the question B.
        $scenario = $this->scenario(self::TYPE_UNIQUE, self::QUESTION_B, otherQuestionId: self::QUESTION_C);
        $scenario['entityManager']->expects($this->atLeastOnce())->method('flush');

        $this->process($scenario, ['choice' => 21]);
    }

    public function testOtherFeedbackModesAreNotLocked(): void
    {
        foreach ([self::FEEDBACK_TYPE_DIRECT, 0, 2] as $feedbackType) {
            $scenario = $this->scenario(
                self::TYPE_UNIQUE,
                self::QUESTION_A,
                feedbackType: $feedbackType,
                savedRows: $this->oneRow(),
            );
            $scenario['entityManager']->expects($this->atLeastOnce())->method('flush');

            $this->process($scenario, ['choice' => 12]);
        }
    }

    public function testMatchingAndOrderingAnswersKeepTheirPosition(): void
    {
        $matching = $this->signature(self::TYPE_MATCHING, [['answer' => '5', 'position' => 1]]);
        $this->assertNotSame($matching, $this->signature(self::TYPE_MATCHING, [['answer' => '5', 'position' => 2]]));

        $first = ['answer' => '1', 'position' => 7];
        $second = ['answer' => '2', 'position' => 8];
        $swapped = [['answer' => '1', 'position' => 8], ['answer' => '2', 'position' => 7]];
        $order = $this->signature(self::TYPE_DRAGGABLE, [$first, $second]);
        $this->assertNotSame($order, $this->signature(self::TYPE_DRAGGABLE, $swapped));
        $this->assertSame($order, $this->signature(self::TYPE_DRAGGABLE, [$second, $first]));
    }

    /**
     * @return array<int, array{answer: string, position: int|null}>
     */
    private function oneRow(): array
    {
        return [['answer' => '11', 'position' => 0]];
    }

    /**
     * @param array<int, array{answer: string, position: int|null}> $rows
     */
    private function signature(int $type, array $rows): mixed
    {
        $processor = (new ReflectionClass(ExerciseRuntimeAnswerProcessor::class))->newInstanceWithoutConstructor();
        $withPosition = \in_array($type, [self::TYPE_MATCHING, self::TYPE_DRAGGABLE], true);

        return (new ReflectionMethod(ExerciseRuntimeAnswerProcessor::class, 'extractAnswerSignature'))
            ->invoke($processor, $rows, $withPosition)
        ;
    }

    /**
     * @param array{processor: ExerciseRuntimeAnswerProcessor, questionId: int} $scenario
     */
    private function process(array $scenario, mixed $answer): ExerciseRuntimeAnswer
    {
        $data = new ExerciseRuntimeAnswer();
        $data->exerciseId = 1;
        $data->attemptId = 5;
        $data->questionId = $scenario['questionId'];
        $data->answer = $answer;

        return $scenario['processor']->process($data, $this->createMock(Operation::class));
    }

    /**
     * Builds the real processor and the real log service on top of doubles of the entity manager and the queries.
     *
     * @param array<int, array{answer: string, position: int|null}> $savedRows  Answer rows of the tested question
     * @param array<int, string>                                    $logEvents  Log events of the tested question
     *
     * @return array{processor: ExerciseRuntimeAnswerProcessor, questionId: int, entityManager: MockObject}
     */
    private function scenario(
        int $type,
        int $questionId,
        int $feedbackType = self::FEEDBACK_TYPE_POPUP,
        array $savedRows = [],
        array $logEvents = [],
        ?int $otherQuestionId = null,
    ): array {
        $attempt = $this->createMock(TrackEExercise::class);
        $attempt->method('getExeId')->willReturn(5);

        $quiz = $this->createMock(CQuiz::class);
        $quiz->method('getIid')->willReturn(1);
        $quiz->method('getFeedbackType')->willReturn($feedbackType);

        $question = $this->createMock(CQuizQuestion::class);
        $question->method('getIid')->willReturn($questionId);
        $question->method('getType')->willReturn($type);
        $question->method('getOptions')->willReturn([]);

        $relQuestion = $this->createMock(CQuizRelQuestion::class);
        $relQuestion->method('getQuestion')->willReturn($question);

        // Rows and log entries of the question the learner is not working on must not lock the tested one.
        $dataByQuestion = [$questionId => ['rows' => $savedRows, 'logs' => $logEvents]];
        if (null !== $otherQuestionId) {
            $dataByQuestion[$otherQuestionId] = ['rows' => [['answer' => '31', 'position' => 0]], 'logs' => ['saved']];
        }

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->willReturn($quiz);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(CQuiz::class));
        $entityManager->method('getRepository')->willReturn($this->createMock(EntityRepository::class));
        $entityManager->method('createQueryBuilder')->willReturnCallback(
            fn (): QueryBuilder => $this->createBuilder($attempt, $quiz, $relQuestion, $dataByQuestion)
        );

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturn(true);
        $security->method('getUser')->willReturn($this->createMock(User::class));

        $cidReqHelper = $this->createMock(CidReqHelper::class);
        $cidReqHelper->method('requireDoctrineCourseEntity')->willReturn($this->createMock(Course::class));

        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        $processor = new ExerciseRuntimeAnswerProcessor(
            $cidReqHelper,
            $requestStack,
            $entityManager,
            new CQuizRepository($registry),
            $security,
            $this->createMock(SettingsManager::class),
            $this->createMock(ResourceNodeRepository::class),
            new UserHelper($security),
            $this->unused(ExerciseLearnpathVisibilityHelper::class),
            $this->unused(SessionVisibilityHelper::class),
            $this->createMock(ExerciseHotspotGeometryHelper::class),
            new ExerciseAttemptLogService($entityManager),
        );

        return ['processor' => $processor, 'questionId' => $questionId, 'entityManager' => $entityManager];
    }

    /**
     * Readonly classes cannot be doubled: the collaborators the saved question never reaches are left uninitialized.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function unused(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /**
     * A query builder answering by the entity it selects from and by its "questionId" parameter.
     *
     * @param array<int, array{rows: array<int, array<string, mixed>>, logs: array<int, string>}> $dataByQuestion
     */
    private function createBuilder(
        TrackEExercise $attempt,
        CQuiz $quiz,
        CQuizRelQuestion $relQuestion,
        array $dataByQuestion,
    ): QueryBuilder {
        $from = '';
        $questionId = 0;
        $eventTypes = [];

        $query = $this->createMock(Query::class);
        $query->method('getOneOrNullResult')->willReturnCallback(
            static function () use (&$from, $attempt, $quiz, $relQuestion) {
                return match ($from) {
                    TrackEExercise::class => $attempt,
                    CQuizRelQuestion::class => $relQuestion,
                    CQuiz::class => [0 => $quiz, 'linkVisibility' => 2],
                    default => null,
                };
            }
        );
        $query->method('getArrayResult')->willReturnCallback(
            static function () use (&$from, &$questionId, &$eventTypes, $dataByQuestion): array {
                if (TrackEAttempt::class === $from) {
                    return $dataByQuestion[$questionId]['rows'] ?? [];
                }

                if (TrackEAttemptLog::class === $from) {
                    $logs = $dataByQuestion[$questionId]['logs'] ?? [];

                    return [] !== array_intersect($logs, $eventTypes) ? [['id' => 1]] : [];
                }

                return [];
            }
        );
        $query->method('getResult')->willReturn([]);

        $builder = $this->createMock(QueryBuilder::class);
        $chained = ['select', 'addSelect', 'innerJoin', 'andWhere', 'orderBy', 'addOrderBy', 'setMaxResults'];
        foreach ($chained as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('expr')->willReturn(new Expr());
        $builder->method('from')->willReturnCallback(
            static function (string $class) use (&$from, $builder): QueryBuilder {
                $from = $class;

                return $builder;
            }
        );
        $builder->method('setParameter')->willReturnCallback(
            static function (string $name, mixed $value) use (&$questionId, &$eventTypes, $builder): QueryBuilder {
                if ('questionId' === $name) {
                    $questionId = (int) $value;
                }
                if ('eventTypes' === $name) {
                    $eventTypes = (array) $value;
                }

                return $builder;
            }
        );
        $builder->method('getQuery')->willReturn($query);

        return $builder;
    }
}
