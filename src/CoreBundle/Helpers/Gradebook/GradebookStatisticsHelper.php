<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookScoreCalculator;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The scores, best score and average stored on evaluations and tests of the Gradebook (gradebook.allow_gradebook_stats).
 *
 * With that setting on, the Gradebook reads these stored figures instead of the results. Nothing is flushed here.
 */
final readonly class GradebookStatisticsHelper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GradebookContextResolver $contextResolver,
        private GradebookScoreCalculator $scoreCalculator,
    ) {}

    public function isEnabled(): bool
    {
        return $this->contextResolver->isSettingEnabled('gradebook.allow_gradebook_stats');
    }

    public function updateEvaluation(GradebookEvaluation $evaluation): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $results = $this->entityManager->getRepository(GradebookResult::class)->findBy(['evaluation' => $evaluation]);
        $scoreList = [];
        $sum = 0.0;
        $best = 0.0;
        $count = 0;

        foreach ($results as $result) {
            if (!$result instanceof GradebookResult
                || !$result->getUser() instanceof User
                || null === $result->getUser()->getId()
            ) {
                continue;
            }

            $score = $result->getScore();
            $scoreList[(string) $result->getUser()->getId()] = $score;
            $numericScore = null !== $score ? (float) $score : 0.0;
            $sum += $numericScore;
            $best = max($best, $numericScore);
            ++$count;
        }

        $evaluation
            ->setBestScore($best)
            ->setAverageScore($count > 0 ? $sum / $count : 0.0)
            ->setUserScoreList($scoreList)
        ;
    }

    /**
     * The same test can be in several categories of the Gradebook: all its links get the same figures.
     */
    public function updateExerciseLinks(GradebookLink $link, CQuiz $quiz, Course $course, ?Session $session): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $students = $this->contextResolver->getStudents($course, $session);
        $latestScores = $this->scoreCalculator->getLatestExerciseScores($quiz, $course, $session);
        // The learners may get a random part of the questions, so what a real attempt is worth is more reliable.
        $maxScore = [] !== $latestScores ? (float) reset($latestScores)['maxScore'] : $quiz->getMaxScore();

        $scoreList = [];
        foreach ($students as $student) {
            $userId = (int) $student->getId();
            if (isset($latestScores[$userId])) {
                $scoreList[$userId] = $latestScores[$userId]['score'];
            }
        }

        $best = [] !== $scoreList ? max(0.0, ...array_values($scoreList)) : 0.0;
        $average = [] !== $students ? array_sum($scoreList) / \count($students) : 0.0;

        $links = $this->entityManager->getRepository(GradebookLink::class)->findBy([
            'type' => $link->getType(),
            'resourceNode' => $link->getResourceNode(),
            'course' => $course,
        ]);
        foreach ($links as $sameTest) {
            if ($sameTest->getCategory()->getSession() !== $session) {
                continue;
            }

            $sameTest
                ->setUserScoreList($scoreList)
                ->setBestScore($best)
                ->setAverageScore($average)
                ->setScoreWeight($maxScore)
            ;
        }
    }
}
