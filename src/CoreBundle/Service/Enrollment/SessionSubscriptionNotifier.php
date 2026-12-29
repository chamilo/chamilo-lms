<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use MailTemplateManager;
use Symfony\Contracts\Translation\TranslatorInterface;
use Template;
use Twig\Environment;

/**
 * E-mails and messages of the subscriptions to a session.
 */
final class SessionSubscriptionNotifier
{
    public function __construct(
        private readonly MailHelper $mailHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserHelper $userHelper,
        private readonly UserRepository $userRepository,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly Environment $twig,
        private readonly MessageHelper $messageHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    /**
     * Confirms their subscription to the students, when the session asks for it.
     *
     * @param array<int> $userIds
     */
    public function notifyStudents(Session $session, array $userIds): void
    {
        if (!$session->getSendSubscriptionNotification()) {
            return;
        }

        foreach ($userIds as $userId) {
            $user = $this->userRepository->find($userId);
            if (null === $user) {
                continue;
            }

            $completeName = $this->nameConventionHelper->getCompleteName($user);
            $subject = $this->renderTemplate('subject_subscription_to_session_confirmation', []);
            $content = $this->renderTemplate('content_subscription_to_session_confirmation', [
                'complete_name' => stripslashes($completeName),
                'session_name' => $session->getTitle(),
                'session_coaches' => $session->getGeneralCoaches()->map($this->nameConventionHelper->getCompleteName(...)),
                // Only shown when the settings of the sessions say so.
                'show_username' => $this->isEnabled('session.email_template_subscription_to_session_confirmation_username'),
                'username' => $user->getUsername(),
                'username_label' => $this->translator->trans('Username'),
                'show_lost_password_link' => $this->isEnabled('session.email_template_subscription_to_session_confirmation_lost_password'),
                'lost_password_url' => $this->accessUrlHelper->getCurrentBaseUrl().'main/auth/lostPassword.php',
                'lost_password_link_label' => $this->translator->trans('Recover your password'),
            ]);

            $this->sendMailAndMessage($user, $completeName, $subject, $content);
        }
    }

    /**
     * Tells their superiors that the students have been subscribed, when the session asks for it.
     *
     * @param array<int> $userIds
     */
    public function notifyBosses(Session $session, array $userIds): void
    {
        if (!$session->getNotifyBoss()) {
            return;
        }

        foreach ($userIds as $userId) {
            $student = $this->userRepository->find($userId);
            if (null === $student) {
                continue;
            }

            foreach ($this->userRepository->getStudentBossIds((int) $userId) as $bossId) {
                $boss = $this->userRepository->find($bossId);
                if (null === $boss) {
                    continue;
                }

                $variables = [
                    'locale' => $boss->getLocale(),
                    'boss_name' => $boss->getFullName(),
                    'student_name' => $this->nameConventionHelper->getCompleteName($student),
                    'session_name' => $session->getTitle(),
                ];
                $this->sendMailAndMessage(
                    $boss,
                    $boss->getFullName(),
                    $this->twig->render('@ChamiloCore/Mailer/Legacy/subject_subscription_to_boss_notification.html.twig', $variables),
                    $this->twig->render('@ChamiloCore/Mailer/Legacy/content_subscription_to_boss_notification.html.twig', $variables)
                );
            }
        }
    }

    /**
     * Tells the student that he has been subscribed to one course of the session.
     */
    public function notifyCourseSubscription(User $user, Course $course, Session $session): void
    {
        $this->messageHelper->send(new OutgoingMessage(
            (int) $user->getId(),
            \sprintf(
                $this->translator->trans('You have been enrolled in the course %s for the session %s'),
                $course->getTitle(),
                $session->getTitle()
            ),
            \sprintf(
                $this->translator->trans('Hello %s, you have been enrolled in the course %s for the session %s.'),
                $this->nameConventionHelper->getCompleteName($user, true),
                $course->getTitle(),
                $session->getTitle()
            ),
            (int) $this->userHelper->getCurrentId(),
            isDirect: true
        ));
    }

    private function sendMailAndMessage(User $recipient, string $recipientName, string $subject, string $content): void
    {
        $this->mailHelper->send($recipientName, $recipient->getEmail(), $subject, $content, '', '');

        // Without a second e-mail.
        $this->messageHelper->send(new OutgoingMessage(
            (int) $recipient->getId(),
            $subject,
            $content,
            (int) $this->userHelper->getCurrentId(),
            isDirect: true,
            byEmail: false
        ));
    }

    /**
     * Renders the template written by the administrator or, without one, the default one.
     *
     * @param array<string, mixed> $variables
     */
    private function renderTemplate(string $name, array $variables): string
    {
        $template = new Template('', false, false, false, false, false);
        foreach ($variables as $variable => $value) {
            $template->assign($variable, $value);
        }

        // Anybody who edits the mail templates could run code with the Twig environment of the platform: these are
        // rendered in a sandbox.
        $custom = (new MailTemplateManager())->getTemplateByType($name.'.html.twig');
        $content = empty($custom) ? '' : MailTemplateManager::renderSandboxedTemplate($custom, $template->params);

        return '' !== $content ? $content : $template->fetch($template->get_template('mail/'.$name.'.tpl'));
    }

    private function isEnabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }
}
