<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Tool\ToolChain;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CTool;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The rules that the exercise list and the course home apply before they show or hide a test or a tool, for the
 * features that change the visibility of any resource of a course.
 */
final readonly class ResourceVisibilityLockHelper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private Security $security,
        private ToolChain $toolChain,
    ) {}

    /**
     * Why the current user may not change the visibility of the resource, or null when nothing prevents it.
     */
    public function getLockReason(ResourceNode $node, Course $course, ?Session $session): ?string
    {
        $criteria = ['resourceNode' => (int) $node->getId()];

        $quiz = $this->entityManager->getRepository(CQuiz::class)->findOneBy($criteria);
        if ($quiz instanceof CQuiz) {
            return $this->getTestLockReason($quiz);
        }

        $tool = $this->entityManager->getRepository(CTool::class)->findOneBy($criteria);
        if ($tool instanceof CTool && $this->isToolLocked($tool, $course, $session)) {
            return 'The visibility of this tool is locked on this platform.';
        }

        return null;
    }

    public function getTestLockReason(CQuiz $quiz): ?string
    {
        if ($this->isEnabled('exercise.limit_exercise_teacher_access') && !$this->security->isGranted('ROLE_ADMIN')) {
            return 'You are not allowed to change this exercise visibility.';
        }

        if (!$this->isEnabled('lp.force_edit_exercise_in_lp') && $this->isInLearningPath($quiz)) {
            return 'This exercise visibility is managed from the learning path.';
        }

        return null;
    }

    private function isInLearningPath(CQuiz $quiz): bool
    {
        return null !== $this->entityManager->createQueryBuilder()
            ->select('item.iid')
            ->from(CLpItem::class, 'item')
            ->andWhere('item.itemType = :itemType')
            ->andWhere('item.path = :quizId OR item.ref = :quizId')
            ->setParameter('itemType', 'quiz')
            ->setParameter('quizId', (string) $quiz->getIid())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    private function isToolLocked(CTool $tool, Course $course, ?Session $session): bool
    {
        if (null !== $session && !$this->isEnabled('session.allow_edit_tool_visibility_in_session')) {
            return true;
        }

        return $course->isPublic()
            && 'member' === strtolower($this->toolChain->normalizeCourseToolName($tool->getTool()->getTitle()))
            && $this->isEnabled('privacy.disable_change_user_visibility_for_public_courses');
    }

    private function isEnabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }
}
