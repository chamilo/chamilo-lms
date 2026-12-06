<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;

/** @implements ProcessorInterface<mixed, void> */
final readonly class LearningPathCompletionNotificationProcessor implements ProcessorInterface
{
    public function __construct(
        private LearningPathCompletionNotificationProvider $provider,
        private CidReqHelper $cidReqHelper,
        private UserHelper $userHelper,
        private EntityManagerInterface $entityManager,
        private MessageHelper $messageHelper,
        private AccessUrlHelper $accessUrlHelper,
        private TranslatorInterface $translator,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $state = $this->provider->provide($operation);
        $learner = $this->userHelper->getCurrent();
        if (!$state->visible || !$learner instanceof User) {
            throw new AccessDeniedHttpException('Learning path completion notification is not available.');
        }
        if (!$state->canSend) {
            throw new ConflictHttpException($this->translator->trans('Complete all learning paths before notifying the teacher.'));
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $recipients = $this->getRecipients($course, $session, $learner);
        if ([] === $recipients) {
            throw new UnprocessableEntityHttpException($this->translator->trans('No teacher is available to receive the notification.'));
        }

        $url = $this->accessUrlHelper->getCurrentBaseUrl().'resources/lp/'.$course->getResourceNode()->getId().'/?'.http_build_query([
            'cid' => $course->getId(),
            'sid' => $session?->getId() ?? 0,
            'gid' => 0,
        ]);
        $courseName = $course->getTitle();
        if ($session instanceof Session) {
            $courseName .= ' — '.$session->getTitle();
        }

        $sent = 0;
        foreach ($recipients as $recipient) {
            $locale = $recipient->getLocale();
            $subject = \sprintf(
                $this->translator->trans('Student %s has completed his/her learning paths.', [], null, $locale),
                $learner->getFullName(),
            );
            $body = '<p>'.\sprintf(
                $this->translator->trans('Dear %s,', [], null, $locale),
                htmlspecialchars($recipient->getFullName(), ENT_QUOTES, 'UTF-8'),
            ).'</p><p>'.\sprintf(
                $this->translator->trans('The student <b>%s</b> has finished the learning paths from the course <b>%s</b>', [], null, $locale),
                htmlspecialchars($learner->getFullName(), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($courseName, ENT_QUOTES, 'UTF-8'),
            ).'</p><p><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'">'
                .htmlspecialchars($this->translator->trans('Go to the course', [], null, $locale), ENT_QUOTES, 'UTF-8').'</a></p>';

            if (null !== $this->messageHelper->sendMessage(
                (int) $recipient->getId(),
                $subject,
                $body,
                senderId: (int) $learner->getId(),
                forceTitleWhenSendingEmail: true,
            )) {
                ++$sent;
            }
        }

        if (0 === $sent) {
            throw new UnprocessableEntityHttpException($this->translator->trans('No teacher is available to receive the notification.'));
        }
    }

    /**
     * @return array<int, User>
     */
    private function getRecipients(Course $course, ?Session $session, User $learner): array
    {
        $subscriptions = null === $session
            ? $course->getTeachersSubscriptions()
            : $this->entityManager->getRepository(SessionRelCourseRelUser::class)->findBy([
                'course' => $course,
                'session' => $session,
                'status' => Session::COURSE_COACH,
            ]);

        $recipients = [];
        foreach ($subscriptions as $subscription) {
            $recipient = $subscription->getUser();
            if ($recipient->isActive() && $recipient->getId() !== $learner->getId()) {
                $recipients[(int) $recipient->getId()] = $recipient;
            }
        }

        return $recipients;
    }
}
