<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAccessChecker;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpItemViewRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether an unpublished exercise is still reachable because the request comes from a learning
 * path that legitimately contains it.
 *
 * An exercise hidden in the course tool stays playable inside a lesson, so every runtime
 * endpoint has to answer this before rejecting an unpublished quiz. The check was copied
 * verbatim into all seven of them; this is the single copy.
 *
 * Only the reading of the request and the composition of the answer live here — the two
 * questions it asks the database belong to CLpItemRepository and CLpItemViewRepository.
 */
readonly class ExerciseLearnpathVisibilityHelper
{
    public function __construct(
        private RequestStack $requestStack,
        private UserHelper $userHelper,
        private CLpItemRepository $lpItemRepository,
        private CLpItemViewRepository $lpItemViewRepository,
        private CQuizRepository $quizRepository,
        private CidReqHelper $cidReqHelper,
        private LearningPathAccessChecker $learningPathAccessChecker,
    ) {}

    /**
     * @param bool $readRequestBody also look for the learning path ids in the request body, for
     *                              the endpoints that receive them in a multipart POST rather
     *                              than in the query string
     */
    public function isVisibleThroughLearnpath(
        CQuiz $quiz,
        Course $course,
        ?Session $session,
        bool $readRequestBody = false
    ): bool {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        // The query wins over the body, which is only read where the ids arrive in a multipart
        // POST. Both spellings of every id are still emitted, by Vue and by the legacy pages
        // alike, hence the ?: pairs; anything unusable reads as 0 and the guards below reject it.
        $params = new InputBag($readRequestBody
            ? $request->query->all() + $request->request->all()
            : $request->query->all());

        $learnpathId = (int) ($params->get('learnpath_id') ?: $params->get('lp_id'));
        $learnpathItemId = (int) ($params->get('learnpath_item_id') ?: $params->get('lp_item_id'));
        $learnpathItemViewId = (int) $params->get('learnpath_item_view_id');
        $origin = strtolower(trim((string) $params->get('origin', '')));
        $hasLearnpathContext = 'learnpath' === $origin
            || $params->has('lp_init')
            || $learnpathId > 0
            || $learnpathItemId > 0
            || $learnpathItemViewId > 0;

        if (!$hasLearnpathContext || $learnpathId <= 0 || $learnpathItemId <= 0) {
            return false;
        }

        $user = $this->userHelper->getCurrent();
        if (null === $user) {
            return false;
        }

        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return false;
        }

        $courseId = (int) $course->getId();
        $sessionId = null !== $session ? (int) $session->getId() : null;

        if (!$this->lpItemRepository->hasPublishedQuizItem($learnpathItemId, $learnpathId, $exerciseId, $courseId, $sessionId)) {
            return false;
        }

        if ($learnpathItemViewId <= 0) {
            return true;
        }

        return $this->lpItemViewRepository->belongsToUserLearnpathView(
            $learnpathItemViewId,
            $learnpathItemId,
            $learnpathId,
            $courseId,
            $sessionId,
            (int) $user->getId()
        );
    }

    /**
     * Why a learner cannot start a new attempt of this exercise now, or null when its visibility allows it.
     *
     * An unpublished exercise only starts from a learning path that the learner may open at this moment, with the
     * same rule as the learning path player: dates, prerequisite, category and subscriptions. Ask it for a new
     * attempt only: a running one must be able to go on after the learning path closes.
     */
    public function getStartDenialReason(CQuiz $quiz, Course $course, ?Session $session): ?string
    {
        $context = $this->quizRepository->findInCourseContextWithVisibility((int) $quiz->getIid(), $course, $session);
        if (ResourceLink::VISIBILITY_PUBLISHED === ($context['visibility'] ?? null)) {
            return null;
        }

        $query = $this->requestStack->getCurrentRequest()?->query;
        $user = $this->userHelper->getCurrent();
        if (null === $query || null === $user || !$this->isVisibleThroughLearnpath($quiz, $course, $session)) {
            return 'The requested exercise is not visible.';
        }

        $learnpathItem = $this->lpItemRepository->find((int) ($query->get('learnpath_item_id') ?: $query->get('lp_item_id')));
        if (null === $learnpathItem) {
            return 'The requested exercise is not visible.';
        }

        return $this->learningPathAccessChecker->getLearningPathAccessDenialReason(
            $learnpathItem->getLp(),
            $course,
            $session,
            $this->cidReqHelper->getDoctrineGroupEntity(),
            $user,
            checkResourcePermission: false,
        );
    }

    /**
     * Resolve the learning-path triple an attempt must be grouped by, validated against this
     * exercise and this user.
     *
     * Attempts are counted per (origLpId, origLpItemId, origLpItemViewId). Reading those ids
     * straight from the request lets a learner forge a private, empty counter (e.g.
     * ?learnpath_item_view_id=7) and defeat the attempt limit. This returns (0, 0, 0) — the plain
     * exercise-tool context — whenever the request carries no complete learning-path context, or
     * when the triple does not belong to a published quiz item of this exercise opened by this
     * user. A legitimate in-lesson attempt always sends the three real ids, so it keeps its own
     * counter.
     *
     * @return array{lpId: int, lpItemId: int, lpItemViewId: int}
     */
    public function resolveValidatedAttemptTriple(CQuiz $quiz, Course $course, ?Session $session, User $user): array
    {
        $emptyContext = ['lpId' => 0, 'lpItemId' => 0, 'lpItemViewId' => 0];

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return $emptyContext;
        }

        $learnpathId = (int) ($request->query->get('learnpath_id') ?: $request->query->get('lp_id'));
        $learnpathItemId = (int) ($request->query->get('learnpath_item_id') ?: $request->query->get('lp_item_id'));
        $learnpathItemViewId = (int) $request->query->get('learnpath_item_view_id');

        // The full triple has to be present: a counter is grouped by all three, so a missing view
        // id has no group to join and falls back to the exercise-tool context.
        if ($learnpathId <= 0 || $learnpathItemId <= 0 || $learnpathItemViewId <= 0) {
            return $emptyContext;
        }

        $exerciseId = (int) ($quiz->getIid() ?? 0);
        if ($exerciseId <= 0) {
            return $emptyContext;
        }

        $courseId = (int) $course->getId();
        $sessionId = null !== $session ? (int) $session->getId() : null;

        if (!$this->lpItemRepository->hasPublishedQuizItem($learnpathItemId, $learnpathId, $exerciseId, $courseId, $sessionId)) {
            return $emptyContext;
        }

        if (!$this->lpItemViewRepository->belongsToUserLearnpathView(
            $learnpathItemViewId,
            $learnpathItemId,
            $learnpathId,
            $courseId,
            $sessionId,
            (int) $user->getId()
        )) {
            return $emptyContext;
        }

        return [
            'lpId' => $learnpathId,
            'lpItemId' => $learnpathItemId,
            'lpItemViewId' => $learnpathItemViewId,
        ];
    }
}
