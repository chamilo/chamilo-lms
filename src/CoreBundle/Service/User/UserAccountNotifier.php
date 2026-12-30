<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use ExtraFieldValue;
use MailTemplateManager;
use Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use const ENT_QUOTES;

/**
 * E-mails and messages about the accounts: login data, confirmation of the e-mail address...
 */
final class UserAccountNotifier
{
    private const string TEMPLATES = '@ChamiloCore/Mailer/Legacy/';
    private const string APPROVAL_TEMPLATE = 'new_user_mail_to_admin_approval.html.twig';
    private const string DEFAULT_ADMIN_LOCALE = 'en_US';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly MailHelper $mailHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly RequestStack $requestStack,
        private readonly Environment $twig,
        // Each administrator is written to in his language.
        #[Autowire(service: 'translator')]
        private readonly LocaleAwareInterface&TranslatorInterface $translator,
        private readonly MessageHelper $messageHelper,
    ) {}

    /**
     * Sends his login data to a new user, in one or in two e-mails.
     *
     * @param array<string, string> $templates ids of the templates to use in place of the default ones, by type
     */
    public function notifyCreation(User $user, string $password, int $creatorId, array $templates = []): void
    {
        $url = $this->getPlatformUrl();
        $searchLink = $url;
        if ($this->isEnabled('session.allow_search_diagnostic')) {
            $searchUrl = $this->accessUrlHelper->getCurrentBaseUrl().'main/search/search.php';
            $searchLink = $this->link($searchUrl);
        }
        $variables = [
            'complete_name' => $this->nameConventionHelper->getCompleteName($user),
            'login_name' => $user->getUsername(),
            'original_password' => $password,
            'mailWebPath' => $url,
            'new_user' => $user,
            'search_link' => $searchLink,
            'locale' => $user->getLocale(),
        ];
        $subject = $this->twig->render(self::TEMPLATES.'subject_registration_platform.html.twig', $variables);

        $types = $this->isEnabled('mail.send_two_inscription_confirmation_mail')
            ? ['new_user_first_email_confirmation', 'new_user_second_email_confirmation']
            : ['content_registration_platform'];
        foreach ($types as $type) {
            $this->send($user, $subject, $this->render($type, $variables, $user, $templates), $creatorId);
        }

        // The messages stay in the platform: they never have the password.
        $message = $this->twig->render(
            self::TEMPLATES.'content_registration_platform.html.twig',
            $variables + ['show_password' => false]
        );
        if ($this->isEnabled('registration.send_inscription_msg_to_inbox')) {
            $this->messageHelper->send(new OutgoingMessage(
                (int) $user->getId(),
                $subject,
                $message,
                $this->userRepository->getAdministratorIds(true)[0] ?? 1,
                byEmail: false
            ));
        }

        $recipients = $this->settingsManager->getDecodedSetting('profile.send_notification_when_user_added');
        foreach (\is_array($recipients) ? (array) ($recipients['admins'] ?? []) : [] as $adminId) {
            $this->messageHelper->send(new OutgoingMessage(
                (int) $adminId,
                $this->translator->trans('The user has been added').': '.$this->nameConventionHelper->getCompleteName($user),
                $message,
                (int) $user->getId()
            ));
        }
    }

    /**
     * Tells all the administrators, each one in his language, that somebody has registered.
     *
     * @param array<string, mixed> $extraFields submitted values of the extra fields, by "extra_" and their variable
     */
    public function notifyAdministrators(User $user, array $extraFields = []): void
    {
        $name = $this->nameConventionHelper->getCompleteName($user);
        $link = $this->link($this->accessUrlHelper->getCurrentBaseUrl().'admin/user-information/'.$user->getId());
        $currentLocale = $this->translator->getLocale();

        foreach ($this->userRepository->getAdministratorIds(true) as $adminId) {
            $locale = $this->userRepository->find($adminId)?->getLocale() ?: self::DEFAULT_ADMIN_LOCALE;
            $this->translator->setLocale($locale);

            try {
                $content = $this->twig->render(self::TEMPLATES.'content_registration_platform_to_admin.html.twig', [
                    'complete_name' => $name,
                    'user_added' => $user,
                    'link' => $link,
                    'form' => $this->describe($user, $extraFields),
                    'user_language' => $this->getLanguageName($user),
                ]);
                $this->messageHelper->send(new OutgoingMessage(
                    $adminId,
                    $this->translator->trans('The user has been added'),
                    $content,
                    (int) $user->getId()
                ));
            } finally {
                $this->translator->setLocale($currentLocale);
            }
        }
    }

    /**
     * Sends his login data to a user whose account has been edited.
     *
     * @param string                $password  empty when it has not changed
     * @param array<string, string> $templates ids of the templates to use in place of the default ones, by type
     */
    public function notifyUpdate(User $user, string $password, int $senderId = 0, array $templates = []): void
    {
        $platform = (string) $this->settingsManager->getSetting('platform.site_name', true);
        $body = $this->render('user_edit_content', [
            'complete_name' => $this->nameConventionHelper->getCompleteName($user),
            'login_name' => $user->getUsername(),
            'original_password' => $password,
            'portal_url' => $this->getPlatformUrl(),
        ], $user, $templates);
        $subject = '['.$platform.'] '.\sprintf($this->translator->trans('Your registration on %s'), $platform);

        $this->send($user, $subject, $body, $senderId);
    }

    /**
     * Asks the administrators, or only the general one, to approve the account of somebody who has registered.
     */
    public function askApproval(User $user): void
    {
        $userId = (int) $user->getId();
        $extra = [];
        foreach ((new ExtraFieldValue('user'))->getAllValuesByItem($userId) ?: [] as $value) {
            $extra[$value['variable']] = $value['value'];
        }
        $variables = [
            'user' => $user,
            'is_western_name_order' => $this->nameConventionHelper->isFirstNameFirst(),
            'is_teacher' => COURSEMANAGER === $user->getStatus(),
            'manageUrl' => $this->accessUrlHelper->getCurrentBaseUrl().'admin/user-edit/'.$userId,
            'extra' => $extra,
        ];
        // See render(): the templates of the administrators are rendered in a sandbox.
        $content = MailTemplateManager::renderSandboxedTemplate(
            (string) (new MailTemplateManager())->getTemplateByType(self::APPROVAL_TEMPLATE),
            $variables
        );
        if ('' === $content) {
            $content = $this->twig->render(self::TEMPLATES.self::APPROVAL_TEMPLATE, $variables);
        }
        $subject = '['.$this->translator->trans('Approval for new account').'] '.$user->getUsername();

        if (!$this->isEnabled('admin.send_inscription_notification_to_general_admin_only')) {
            $this->messageHelper->sendToAdministrators($subject, $content, $userId);

            return;
        }

        $this->mailHelper->send(
            trim(
                $this->settingsManager->getSetting('admin.administrator_name', true)
                .' '.$this->settingsManager->getSetting('admin.administrator_surname', true)
            ),
            (string) $this->settingsManager->getSetting('admin.administrator_email', true),
            $subject,
            $content
        );
    }

    /**
     * Tells a user, in his language, that an administrator has enabled his account.
     */
    public function notifyApproval(User $user): void
    {
        $locale = $user->getLocale() ?: null;
        $t = fn (string $id): string => $this->translator->trans($id, [], null, $locale);
        $setting = fn (string $name): string => (string) $this->settingsManager->getSetting($name, true);
        $platform = $setting('platform.site_name');

        $body = $t('Dear').' '.NameConventionHelper::cleanPersonName($user->getFirstname().' '.$user->getLastname()).",\n\n"
            .\sprintf($t('Your account on %s has just been approved by one of our administrators.'), $platform)."\n"
            .\sprintf($t('You can now login at %s using the login and the password you have provided.'), $this->getPlatformUrl())."\n\n"
            .$t('Have fun,')."\n\n"
            .NameConventionHelper::formatName($setting('admin.administrator_name'), $setting('admin.administrator_surname'))."\n"
            .$t('Administrator').' '.$platform."\nT. ".$setting('admin.administrator_phone')."\n"
            .$t('E-mail').' : '.$setting('admin.administrator_email');

        $this->messageHelper->send(new OutgoingMessage(
            (int) $user->getId(),
            '['.$platform.'] '.\sprintf($t('Your registration on %s'), $platform),
            nl2br(htmlspecialchars($body, ENT_QUOTES))
        ));
    }

    /**
     * Asks a new user to confirm his e-mail address with a link, that also remembers the course he came for.
     */
    public function askConfirmation(User $user): void
    {
        $token = 'emailconfirm'.bin2hex(random_bytes(32));
        $user->setConfirmationToken($token);
        $this->entityManager->flush();

        $session = $this->requestStack->getSession();
        $url = $this->accessUrlHelper->getCurrentBaseUrl().'main/auth/user_mail_confirmation.php?'.http_build_query(array_filter([
            'token' => $token,
            'c' => $session->get('course_redirect'),
            's' => $session->get('session_redirect'),
        ]));
        $platform = (string) $this->settingsManager->getSetting('platform.site_name', true);

        $this->mailHelper->send(
            $this->nameConventionHelper->getCompleteName($user),
            $user->getEmail(),
            \sprintf($this->translator->trans('[%s] Confirm your e-mail'), $platform),
            $this->twig->render(self::TEMPLATES.'user_email_confirmation.html.twig', [
                'greeting' => \sprintf($this->translator->trans('Dear %s,'), $user->getFirstname()),
                'intro' => \sprintf(
                    $this->translator->trans('To verify your e-mail and enable your account on %s, please click the link below.'),
                    $platform
                ),
                'outro' => $this->translator->trans('If you did not register this account, you can ignore this e-mail. No action will be taken.'),
                'url' => $url,
            ]),
            '',
            ''
        );
    }

    private function send(User $user, string $subject, string $body, int $senderId): void
    {
        $this->mailHelper->send(
            $user->getFirstname().' '.$user->getLastname(),
            $user->getEmail(),
            $subject,
            $body,
            '',
            '',
            sendErrorTo: 0 === $senderId ? '' : (string) $this->userRepository->find($senderId)?->getEmail()
        );
    }

    /**
     * Renders the template chosen for this type or, without one, the default one.
     *
     * @param array<string, mixed>  $variables
     * @param array<string, string> $templates
     */
    private function render(string $type, array $variables, User $user, array $templates): string
    {
        $templateId = (int) ($templates[$type.'.tpl'] ?? 0);
        $custom = 0 === $templateId ? [] : (new MailTemplateManager())->get($templateId);
        // Anybody who edits the mail templates could run code with the Twig environment of the platform: these are
        // rendered in a sandbox.
        $content = empty($custom['template'])
            ? ''
            : MailTemplateManager::renderSandboxedTemplate(
                $custom['template'],
                $variables + ['user' => api_get_user_info($user->getId())]
            );

        return '' !== $content ? $content : $this->twig->render(self::TEMPLATES.$type.'.html.twig', $variables);
    }

    private function getPlatformUrl(): string
    {
        return $this->accessUrlHelper->getCurrentBaseUrl();
    }

    private function link(string $url): string
    {
        return '<a href="'.$url.'">'.$url.'</a>';
    }

    private function getLanguageName(User $user): string
    {
        $locale = $user->getLocale();

        return $this->languageRepository->findByIsoCode($locale)?->getOriginalName() ?? $locale;
    }

    /**
     * HTML list with the profile of the user, in the current language.
     *
     * @param array<string, mixed> $submitted
     */
    private function describe(User $user, array $submitted): string
    {
        $lines = [
            'E-mail' => $user->getEmail(),
            'First name' => $user->getFirstname(),
            'Last name' => $user->getLastname(),
            'Username' => $user->getUsername(),
            'Official code' => $user->getOfficialCode(),
            'Phone' => $user->getPhone(),
            'User address' => $user->getAddress(),
            'Language' => $this->getLanguageName($user),
            'What do you want to do?' => $this->translator->trans(
                COURSEMANAGER === $user->getStatus() ? 'Teach courses' : 'Follow courses'
            ),
            'Date of birth' => $user->getDateOfBirth()?->format('Y-m-d'),
        ];
        $html = '';
        foreach ($lines as $label => $value) {
            $html .= $this->describeLine($this->translator->trans($label), (string) $value);
        }
        foreach ($this->getExtraFieldValues($user, $submitted) as $label => $value) {
            $html .= $this->describeLine($label, $value);
        }

        return '<div class="form-horizontal">'.$html.'</div>';
    }

    private function describeLine(string $label, string $value): string
    {
        return '' === $value ? '' : '<div>'.$label.': '.Security::remove_XSS($value).'</div>';
    }

    /**
     * The saved values, and those submitted for the fields that have not been saved.
     *
     * @param array<string, mixed> $submitted
     *
     * @return array<string, string> values by the translated name of their field
     */
    private function getExtraFieldValues(User $user, array $submitted): array
    {
        $userId = (int) $user->getId();
        $fieldValue = new ExtraFieldValue('user');
        $values = [];
        $saved = [];
        foreach ($fieldValue->getAllValuesByItem($userId) ?: [] as $field) {
            $saved[] = $field['variable'];
            $displayed = $fieldValue->get_values_by_handler_and_field_id($userId, (int) $field['id'], true);
            $value = \is_array($displayed) && \array_key_exists('value', $displayed) ? $displayed['value'] : $field['value'];
            if (ExtraField::FIELD_TYPE_CHECKBOX === (int) $field['value_type']) {
                $value = $this->translator->trans('1' === (string) $value ? 'Yes' : 'No');
            }
            $values[$this->getLabel($field['variable'], (string) ($field['display_text'] ?? ''))] = str_replace(
                ['<br />', '<br>', '<br/>'],
                ', ',
                $this->flatten($value)
            );
        }

        $extraField = new ExtraField('user');
        foreach ($submitted as $name => $value) {
            $variable = substr($name, \strlen('extra_'));
            if (!str_starts_with($name, 'extra_') || \in_array($variable, $saved, true)) {
                continue;
            }
            $field = $extraField->get_handler_field_info_by_field_variable($variable);
            $values[$this->getLabel($variable, (string) ($field['display_text'] ?? ''))] = match ($value) {
                '1' => $this->translator->trans('Yes'),
                '0' => $this->translator->trans('No'),
                default => $this->flatten($value),
            };
        }

        return $values;
    }

    private function getLabel(string $variable, string $displayText): string
    {
        return $this->translator->trans('' !== $displayText ? $displayText : ucwords(str_replace('_', ' ', $variable)));
    }

    private function flatten(mixed $value): string
    {
        if (!\is_array($value)) {
            return (string) $value;
        }

        // The tags have more than their name.
        return implode(', ', array_map(
            static fn (mixed $item): string => (string) (\is_array($item) ? $item['value'] ?? '' : $item),
            $value
        ));
    }

    private function isEnabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }
}
