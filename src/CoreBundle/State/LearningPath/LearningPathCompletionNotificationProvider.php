<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathCompletionNotification;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

use const FILTER_VALIDATE_BOOLEAN;

/** @implements ProviderInterface<LearningPathCompletionNotification> */
final readonly class LearningPathCompletionNotificationProvider implements ProviderInterface
{
    public function __construct(
        private CidReqHelper $cidReqHelper,
        private UserHelper $userHelper,
        private Security $security,
        private SettingsManager $settingsManager,
        private ExtraFieldValuesRepository $extraFieldValuesRepository,
        private LearningPathCollectionProvider $collectionProvider,
        private EntityManagerInterface $entityManager,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LearningPathCompletionNotification
    {
        $result = new LearningPathCompletionNotification();
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $learner = $this->userHelper->getCurrent();

        // Contextual student roles also include teachers and visitors to open courses.
        // Only an actual learner subscription may initiate this course-wide notification.
        if (!$learner instanceof User
            || !$learner->isActive()
            || $learner->isInvitee()
            || $this->security->isGranted('ROLE_ADMIN')
            || $this->userHelper->isTeacherOfCurrentCourse()
            || 0 !== (int) $this->cidReqHelper->getGroupId()
        ) {
            return $result;
        }

        if ($session instanceof Session) {
            if (!$session->hasCourse($course) || !$session->hasUserInCourse($learner, $course, Session::STUDENT)) {
                return $result;
            }
        } elseif (!$course->hasUserAsStudent($learner)) {
            return $result;
        }

        if (!filter_var($this->settingsManager->getSetting('lp.lp_minimum_time', true), FILTER_VALIDATE_BOOLEAN)) {
            return $result;
        }

        $tracking = $this->extraFieldValuesRepository->getValueByVariableAndItem(
            'new_tracking_system',
            (int) ($session?->getId() ?? $course->getId()),
            null !== $session ? ExtraField::SESSION_FIELD_TYPE : ExtraField::COURSE_FIELD_TYPE,
        );
        if (!$tracking instanceof ExtraFieldValues || 1 !== (int) $tracking->getFieldValue()) {
            return $result;
        }

        $learningPaths = $this->collectionProvider->getForCompletion($course, $session, $learner);
        if ([] === $learningPaths) {
            return $result;
        }

        $result->visible = true;
        foreach ($learningPaths as $learningPath) {
            // Use the same latest-attempt ordering as the Vue learning-path runtime.
            $view = $this->entityManager->getRepository(CLpView::class)->findOneBy([
                'lp' => $learningPath,
                'course' => $course,
                'session' => $session,
                'user' => $learner,
            ], ['viewCount' => 'DESC', 'iid' => 'DESC']);

            if (!$view instanceof CLpView || (int) $view->getProgress() < 100) {
                return $result;
            }

            $minimumTime = max(0, $learningPath->getAccumulateWorkTime() * 60);
            if ($minimumTime > 0 && $this->getPersistedTime($view) < $minimumTime) {
                return $result;
            }
        }

        $result->canSend = true;

        return $result;
    }

    private function getPersistedTime(CLpView $view): int
    {
        // The Vue runtime persists elapsed seconds in item views. Do not count an
        // open browser timer or trust any progress/time supplied by the client.
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(CASE WHEN itemView.totalTime > 0 THEN itemView.totalTime ELSE 0 END), 0)')
            ->from(CLpItemView::class, 'itemView')
            ->where('itemView.view = :view')
            ->setParameter('view', (int) $view->getIid())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
