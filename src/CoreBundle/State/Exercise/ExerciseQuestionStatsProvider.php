<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionStats;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only question statistics for the migrated exercise report.
 *
 * This provider exposes teacher-side stats through modern API/PDF endpoints:
 * attempts per question, lowest/average/highest score and wrong/total counts.
 *
 * @implements ProviderInterface<ExerciseQuestionStats>
 */
final readonly class ExerciseQuestionStatsProvider implements ProviderInterface
{
    private const VISIBILITY_PUBLISHED = 2;
    private const STATUS_COMPLETED = '';

    private const TYPE_NAMES = [
        1 => 'Unique answer',
        2 => 'Multiple answer',
        3 => 'Fill in blanks',
        4 => 'Matching',
        5 => 'Free answer',
        6 => 'Hotspot',
        9 => 'Multiple answer combination',
        10 => 'Unique answer with unknown',
        11 => 'Multiple answer true/false',
        12 => 'Multiple answer combination true/false',
        13 => 'Oral expression',
        14 => 'Global multiple answer',
        15 => 'Media question',
        16 => 'Calculated answer',
        17 => 'Unique answer with images',
        18 => 'Sequence ordering',
        19 => 'Matching draggable',
        20 => 'Annotation',
        21 => 'Reading comprehension',
        22 => 'Multiple answer true/false with degree of certainty',
        23 => 'Upload answer',
        24 => 'Matching combination',
        25 => 'Matching draggable combination',
        26 => 'Hotspot combination',
        27 => 'Fill in blanks combination',
        28 => 'Multiple answer dropdown combination',
        29 => 'Multiple answer dropdown',
        31 => 'Page break',
    ];

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private CGroupRepository $groupRepository,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseQuestionStats
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to view these exercise statistics.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : 0;
        if ($exerciseId <= 0) {
            throw new BadRequestHttpException('A valid exercise id is required.');
        }

        $quiz = $this->getExerciseFromCurrentContext($exerciseId, $course, $session);
        $questions = $this->getExerciseQuestions($quiz);
        $attemptMarks = $this->getQuestionAttemptMarks($quiz, $course, $session, array_keys($questions), $this->getFilteredUserIds($request, $course));
        $rows = $this->buildRows($questions, $attemptMarks);

        $response = new ExerciseQuestionStats();
        $response->exerciseId = $exerciseId;
        $response->title = $quiz->getTitle();
        $response->description = (string) $quiz->getDescription();
        $response->questions = $rows;
        $response->summary = $this->buildSummary($rows);
        $response->userOptions = $this->getUserOptions($course, $session);
        $response->groupOptions = $this->getGroupOptions($course, $session);
        $response->actionUrls = $this->getActionUrls($operation, $quiz, $request);

        return $response;
    }

    private function getExerciseFromCurrentContext(int $exerciseId, Course $course, ?Session $session): CQuiz
    {
        $quiz = $this->quizRepository->find($exerciseId);
        if (!$quiz instanceof CQuiz) {
            throw new NotFoundHttpException('The requested exercise was not found.');
        }

        $context = $this->quizRepository->findInCourseContextWithVisibility($exerciseId, $course, $session);
        if (null === $context) {
            throw new AccessDeniedHttpException('The requested exercise does not belong to the current course context.');
        }

        $visibility = $context['visibility'];
        if (0 !== $visibility && self::VISIBILITY_PUBLISHED !== $visibility && !$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('The requested exercise is not visible.');
        }

        return $quiz;
    }

    /**
     * @return array<int, array<string, mixed>> keyed by question id
     */
    private function getExerciseQuestions(CQuiz $quiz): array
    {
        $relations = $this->entityManager->createQueryBuilder()
            ->select('relation', 'question')
            ->from(CQuizRelQuestion::class, 'relation')
            ->innerJoin('relation.question', 'question')
            ->andWhere('IDENTITY(relation.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->orderBy('relation.questionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $questions = [];
        foreach ($relations as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $question = $relation->getQuestion();
            $questionId = (int) $question->getIid();
            if (isset($questions[$questionId])) {
                continue;
            }

            $type = (int) $question->getType();
            $questions[$questionId] = [
                'id' => $questionId,
                'title' => $question->getQuestion(),
                'type' => $type,
                'typeLabel' => self::TYPE_NAMES[$type] ?? \sprintf('Type %d', $type),
                'maxScore' => (float) $question->getPonderation(),
                'position' => (int) $relation->getQuestionOrder(),
            ];
        }

        return $questions;
    }

    /**
     * The chosen users and the members of the chosen groups.
     *
     * @return list<int>|null null without any filter; an empty list when the chosen groups have no members
     */
    private function getFilteredUserIds(Request $request, Course $course): ?array
    {
        $userIds = $this->getIds($request, 'users');
        $groupIds = $this->getIds($request, 'groups');
        if ([] === $userIds && [] === $groupIds) {
            return null;
        }

        if ([] !== $groupIds) {
            $members = $this->entityManager->createQueryBuilder()
                ->select('IDENTITY(groupUser.user)')
                ->from(CGroupRelUser::class, 'groupUser')
                ->andWhere('groupUser.cId = :courseId')
                ->andWhere('IDENTITY(groupUser.group) IN (:groupIds)')
                ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
                ->setParameter('groupIds', $groupIds)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            $userIds = [...$userIds, ...array_map('intval', $members)];
        }

        return array_values(array_unique($userIds));
    }

    /**
     * @return list<int> from a list separated by commas
     */
    private function getIds(Request $request, string $name): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $request->query->getString($name)))));
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function getUserOptions(Course $course, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT user.id AS id, user.firstname AS firstname, user.lastname AS lastname')
            ->from(null === $session ? CourseRelUser::class : SessionRelCourseRelUser::class, 'subscription')
            ->innerJoin('subscription.user', 'user')
            ->andWhere('IDENTITY(subscription.course) = :courseId')
            ->andWhere('user.active <> :deleted')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('deleted', User::SOFT_DELETED, Types::INTEGER)
            ->orderBy('user.lastname', 'ASC')
            ->addOrderBy('user.firstname', 'ASC')
            ->addOrderBy('user.id', 'ASC')
        ;
        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(subscription.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        }

        return array_map(
            static fn (array $user): array => [
                'value' => (int) $user['id'],
                'label' => trim($user['firstname'].' '.$user['lastname']),
            ],
            $queryBuilder->getQuery()->getArrayResult()
        );
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function getGroupOptions(Course $course, ?Session $session): array
    {
        return array_map(
            static fn (CGroup $group): array => ['value' => (int) $group->getIid(), 'label' => $group->getTitle()],
            array_values($this->groupRepository->findAllByCourse($course, $session)->addOrderBy('resource.title')->getQuery()->getResult())
        );
    }

    /**
     * @param array<int, int> $questionIds
     * @param list<int>|null  $userIds     null for everybody
     *
     * @return array<int, array<int, float>> question id => attempt id => marks
     */
    private function getQuestionAttemptMarks(CQuiz $quiz, Course $course, ?Session $session, array $questionIds, ?array $userIds): array
    {
        if ([] === $questionIds || [] === $userIds) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('attempt.questionId AS questionId')
            ->addSelect('IDENTITY(attempt.trackExercise) AS attemptId')
            ->addSelect('attempt.marks AS marks')
            ->from(TrackEAttempt::class, 'attempt')
            ->innerJoin('attempt.trackExercise', 'trackedExercise')
            ->andWhere('IDENTITY(trackedExercise.quiz) = :exerciseId')
            ->andWhere('IDENTITY(trackedExercise.course) = :courseId')
            ->andWhere('trackedExercise.status = :completedStatus')
            ->andWhere('attempt.questionId IN (:questionIds)')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setParameter('completedStatus', self::STATUS_COMPLETED, Types::STRING)
            ->setParameter('questionIds', array_values($questionIds))
        ;

        if (null !== $session) {
            $queryBuilder
                ->andWhere('IDENTITY(trackedExercise.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('trackedExercise.session IS NULL');
        }

        if (null !== $userIds) {
            $queryBuilder->andWhere('IDENTITY(trackedExercise.user) IN (:userIds)')->setParameter('userIds', $userIds);
        }

        $marks = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            $questionId = (int) ($row['questionId'] ?? 0);
            $attemptId = (int) ($row['attemptId'] ?? 0);
            if ($questionId <= 0 || $attemptId <= 0) {
                continue;
            }

            $marks[$questionId][$attemptId] = ($marks[$questionId][$attemptId] ?? 0.0) + (float) ($row['marks'] ?? 0);
        }

        return $marks;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     * @param array<int, array<int, float>>    $attemptMarks
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildRows(array $questions, array $attemptMarks): array
    {
        $rows = [];
        foreach ($questions as $questionId => $question) {
            $marks = array_values($attemptMarks[$questionId] ?? []);
            $answeredAttempts = \count($marks);
            $maxScore = (float) ($question['maxScore'] ?? 0.0);
            $lowestScore = $answeredAttempts > 0 ? min($marks) : 0.0;
            $highestScore = $answeredAttempts > 0 ? max($marks) : 0.0;
            $averageScore = $answeredAttempts > 0 ? array_sum($marks) / $answeredAttempts : 0.0;
            $wrongAttempts = 0;

            foreach ($marks as $mark) {
                if ($mark < $maxScore) {
                    $wrongAttempts++;
                }
            }

            $wrongPercentage = $answeredAttempts > 0 ? round(($wrongAttempts * 100) / $answeredAttempts, 2) : 0.0;

            $rows[] = [
                'id' => $questionId,
                'questionId' => $questionId,
                'title' => (string) ($question['title'] ?? ''),
                'type' => (int) ($question['type'] ?? 0),
                'typeLabel' => (string) ($question['typeLabel'] ?? ''),
                'position' => (int) ($question['position'] ?? 0),
                'answeredAttempts' => $answeredAttempts,
                'wrongAttempts' => $wrongAttempts,
                'wrongPercentage' => $wrongPercentage,
                'lowestScore' => round($lowestScore, 2),
                'averageScore' => round($averageScore, 2),
                'highestScore' => round($highestScore, 2),
                'maxScore' => round($maxScore, 2),
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, int|float>
     */
    private function buildSummary(array $rows): array
    {
        $totalAnswered = 0;
        $totalWrong = 0;
        foreach ($rows as $row) {
            $totalAnswered += (int) ($row['answeredAttempts'] ?? 0);
            $totalWrong += (int) ($row['wrongAttempts'] ?? 0);
        }

        return [
            'totalQuestions' => \count($rows),
            'totalAnswered' => $totalAnswered,
            'totalWrong' => $totalWrong,
            'wrongPercentage' => $totalAnswered > 0 ? round(($totalWrong * 100) / $totalAnswered, 2) : 0.0,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function getActionUrls(Operation $operation, CQuiz $quiz, Request $request): array
    {
        $exerciseId = (int) $quiz->getIid();
        $params = $this->getBaseParams($operation, $exerciseId, $request);
        foreach (['users', 'groups'] as $filter) {
            $ids = $this->getIds($request, $filter);
            if ([] !== $ids) {
                $params[$filter] = implode(',', $ids);
            }
        }

        return [
            'questionStatsPdf' => '/api/exercise/runtime/'.$exerciseId.'/question-stats.pdf?'.http_build_query($params),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function getBaseParams(Operation $operation, int $exerciseId, Request $request): array
    {
        return ['exerciseId' => $exerciseId] + $this->getContextParams($operation);
    }

    /**
     * @return array<string, int|string>
     */
    private function getContextParams(Operation $operation): array
    {
        $params = [
            'cid' => (int) $this->cidReqHelper->getCourseId(),
            'gid' => (int) $this->cidReqHelper->getGroupId(),
        ];

        $sessionId = (int) $this->cidReqHelper->getSessionId();
        if ($sessionId > 0) {
            $params['sid'] = $sessionId;
        }

        return $params;
    }
}
