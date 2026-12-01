<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Component\Gradebook\CourseCompletionRuleEvaluator;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\LearningPathEndedEvent;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Security\CourseStudentAccessChecker;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CoreBundle\Service\Gradebook\LegacyGradebookCertificateBridge;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

final readonly class LearningPathCertificateSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GradebookCertificateRepository $certificateRepository,
        private GradebookCertificateGenerator $certificateGenerator,
        private LegacyGradebookCertificateBridge $legacyCertificateBridge,
        private GradebookLinkResourceResolver $linkResourceResolver,
        private CourseStudentAccessChecker $studentAccessChecker,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [Events::LP_ENDED => 'onLearningPathEnded'];
    }

    public function onLearningPathEnded(LearningPathEndedEvent $event): void
    {
        try {
            $view = $this->entityManager->find(CLpView::class, $event->getLpViewId());
            if (!$view instanceof CLpView || CLp::SCORM_TYPE !== $view->getLp()->getLpType()) {
                return;
            }

            // Legacy tracking updates progress using DQL, outside the ORM identity map.
            $this->entityManager->refresh($view);
            if (100 !== (int) $view->getProgress()) {
                return;
            }

            $course = $view->getCourse();
            $session = $view->getSession();
            $user = $view->getUser();
            if (!$user->isActive() || $user->isInvitee() || User::ANONYMOUS === $user->getStatus()) {
                return;
            }
            if ($session instanceof Session) {
                if (!$session->hasCourse($course) || !$session->hasUserInCourse($user, $course, Session::STUDENT)) {
                    return;
                }
            } elseif (!$course->hasUserAsStudent($user)) {
                return;
            }

            if ($this->studentAccessChecker->isDisabled($user, $course, $session)) {
                return;
            }

            $latest = $this->entityManager->getRepository(CLpView::class)->findOneBy([
                'lp' => $view->getLp(),
                'course' => $course,
                'session' => $session,
                'user' => $user,
            ], ['viewCount' => 'DESC', 'iid' => 'DESC']);
            if (!$latest instanceof CLpView || $latest->getIid() !== $view->getIid()) {
                return;
            }

            $category = $this->entityManager->getRepository(GradebookCategory::class)->findOneBy([
                'course' => $course,
                'session' => $session,
                'parent' => null,
            ], ['id' => 'ASC']);
            if (!$category instanceof GradebookCategory || !$this->isSoleCertifyingLearningPath($category, $view)) {
                return;
            }

            $resource = $this->linkResourceResolver->requireResourceByNodeId(
                GradebookLinkResourceResolver::LINK_LEARNING_PATH,
                (int) $view->getLp()->getResourceNode()?->getId(),
                $course,
                $session,
            );
            if (!$resource instanceof CLp || $resource->getIid() !== $view->getLp()->getIid()) {
                return;
            }

            $categoryId = (int) $category->getId();
            $userId = (int) $user->getId();
            $lock = $this->lockFactory->createLock('lp_certificate_'.$categoryId.'_'.$userId, 300.0);
            if (!$lock->acquire()) {
                return;
            }

            try {
                if ($this->certificateRepository->getCertificateByUserId($categoryId, $userId) instanceof GradebookCertificate) {
                    return;
                }

                // A configured completion rule can require more than the visible Gradebook link.
                $rule = (new CourseCompletionRuleEvaluator($this->entityManager->getConnection()))->evaluate(
                    $userId,
                    (int) $course->getId(),
                    $course->getCode(),
                    (float) ($category->getCertifMinScore() ?? 0),
                    (int) ($session?->getId() ?? 0),
                );
                if ($rule['supported'] && (!$rule['complete'] || null === $rule['score'])) {
                    return;
                }

                $eligibility = $this->certificateGenerator->getEligibility($category, $user, $course, $session);
                if (!$eligibility['eligible']) {
                    return;
                }

                if ($this->certificateGenerator->usesCustomCertificate($course)) {
                    $this->legacyCertificateBridge->generate($category, $user, $user);
                } else {
                    $this->certificateGenerator->generate($category, $user, $course, $session, $user);
                }
            } finally {
                $lock->release();
            }
        } catch (Throwable $exception) {
            // Certificate rendering must not invalidate the already-persisted SCORM progress.
            $this->logger->error('Unable to issue a certificate after SCORM completion.', [
                'lpViewId' => $event->getLpViewId(),
                'exception' => $exception,
            ]);
        }
    }

    private function isSoleCertifyingLearningPath(GradebookCategory $category, CLpView $view): bool
    {
        if (!$category->getGenerateCertificates()
            || null !== $category->getGradeModel()
            || '' !== trim((string) $category->getDepends())
            || 0 !== \count($category->getEvaluations())
            || 0 !== \count($category->getSubCategories())
            || 1 !== \count($category->getLinks())
        ) {
            return false;
        }

        $nodeId = $view->getLp()->getResourceNode()?->getId();
        foreach ($category->getLinks() as $link) {
            return $link instanceof GradebookLink
                && GradebookLinkResourceResolver::LINK_LEARNING_PATH === $link->getType()
                && null !== $nodeId
                && $nodeId === $link->getResourceNode()->getId()
                && $link->getCourse()->getId() === $view->getCourse()->getId()
                && 1 === (int) $link->getVisible()
                && $link->getWeight() > 0.0
                && (null === $link->getMinScore() || $link->getMinScore() <= 100.0);
        }

        return false;
    }
}
