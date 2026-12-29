<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Environment;

/**
 * Tells the people concerned by a request, by email and in their platform inbox, each in their own
 * language. A message that cannot be sent is logged and never undoes what was decided.
 */
final class SubscriptionRequestNotifier
{
    public function __construct(
        private readonly SubscriptionRequestLink $link,
        private readonly UserRepository $userRepository,
        private readonly MailHelper $mailHelper,
        private readonly MessageHelper $messageHelper,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {}

    public function requested(SessionSubscriptionRequest $request): void
    {
        $learner = $request->getUser();
        $this->send($learner, $learner, 'Your session subscription request was received', 'request_received', [
            'request' => $request,
            'url' => $this->url($request->getAccessUrl(), '/session-subscription/mine'),
        ]);

        if (SessionSubscriptionRequest::PENDING_BOSS === $request->getStatus()) {
            $this->askBosses($request);

            return;
        }

        $this->askAdmins($request);
    }

    public function bossApproved(SessionSubscriptionRequest $request): void
    {
        $this->askAdmins($request);
    }

    public function decided(SessionSubscriptionRequest $request): void
    {
        $approved = SessionSubscriptionRequest::APPROVED === $request->getStatus();
        $decider = $request->getAdminDecidedBy() ?? $request->getBossDecidedBy() ?? $request->getUser();

        $this->send(
            $request->getUser(),
            $decider,
            $approved ? 'Your session subscription request was approved' : 'Your session subscription request was rejected',
            $approved ? 'approved' : 'rejected',
            [
                'request' => $request,
                'url' => $this->url($request->getAccessUrl(), '/session-subscription/mine'),
            ],
        );
    }

    /**
     * One message listing everything a boss or an administrator still has to decide on.
     *
     * @param SessionSubscriptionRequest[] $requests requests of the same access URL
     */
    public function remind(User $recipient, array $requests, bool $asBoss): void
    {
        $accessUrl = $requests[0]->getAccessUrl();
        $items = [];
        foreach ($requests as $request) {
            $items[] = [
                'request' => $request,
                'url' => $asBoss ? $this->decisionUrl($request, $recipient) : null,
            ];
        }

        $this->send($recipient, $recipient, 'Session subscription requests are waiting for your decision', 'reminder', [
            'items' => $items,
            'url' => $this->url($accessUrl, '/session-subscription/'.($asBoss ? 'approvals' : 'queue')),
        ]);
        $this->em->flush();
    }

    /**
     * The session's own administrators, or the platform administrators when it has none.
     *
     * @return User[]
     */
    public function administrators(SessionSubscriptionRequest $request): array
    {
        $admins = array_filter(
            $request->getSession()->getSessionAdmins()->toArray(),
            static fn (User $admin): bool => $admin->isActive(),
        );
        if ([] !== $admins) {
            return array_values($admins);
        }

        return $this->userRepository->findByRoleList(['ROLE_ADMIN'], '', (int) $request->getAccessUrl()->getId(), false, 100);
    }

    private function askBosses(SessionSubscriptionRequest $request): void
    {
        foreach ($this->userRepository->getStudentBosses($request->getUser()) as $boss) {
            $this->send($boss, $request->getUser(), 'A session subscription request needs your approval', 'boss_decision_needed', [
                'request' => $request,
                'url' => $this->decisionUrl($request, $boss),
            ]);
        }
        $this->em->flush();
    }

    private function askAdmins(SessionSubscriptionRequest $request): void
    {
        foreach ($this->administrators($request) as $admin) {
            $this->send($admin, $request->getUser(), 'A session subscription request is waiting for confirmation', 'admin_decision_needed', [
                'request' => $request,
                'url' => $this->url($request->getAccessUrl(), '/session-subscription/queue?sid='.$request->getSession()->getId()),
            ]);
        }
    }

    private function decisionUrl(SessionSubscriptionRequest $request, User $boss): string
    {
        $expires = $this->link->expiry();
        $request->setLinkExpiresAt(new DateTime('@'.$expires));

        return $this->url(
            $request->getAccessUrl(),
            $this->link->path((int) $request->getId(), (int) $boss->getId(), $expires),
        );
    }

    private function url(AccessUrl $accessUrl, string $path): string
    {
        return rtrim($accessUrl->getUrl(), '/').$path;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function send(User $recipient, User $sender, string $subject, string $template, array $context): void
    {
        try {
            $this->localeSwitcher->runWithLocale($recipient->getLocale(), function () use ($recipient, $sender, $subject, $template, $context): void {
                $title = $this->translator->trans($subject);
                $body = $this->twig->render('@ChamiloCore/SessionSubscription/'.$template.'.html.twig', $context);

                $this->messageHelper->sendMessage((int) $recipient->getId(), $title, $body, [], [], 0, 0, 0, (int) $sender->getId());
                $this->mailHelper->send((string) $recipient->getFullName(), (string) $recipient->getEmail(), $title, $body);
            });
        } catch (Throwable $exception) {
            $this->logger->error('A session subscription request message could not be sent.', [
                'template' => $template,
                'recipient' => $recipient->getId(),
                'exception' => $exception,
            ]);
        }
    }
}
