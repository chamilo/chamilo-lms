<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const FILTER_VALIDATE_EMAIL;

/** Called after the controller locks the workflow and validates portal membership and state. */
final readonly class CourseRequestWorkflow
{
    public function __construct(
        private EntityManagerInterface $em,
        private CourseRepository $courses,
        private AdministrativeCourseCreator $creator,
        private LanguageRepository $languages,
        private SettingsManager $settings,
        private AccessUrlHelper $urls,
        private UrlGeneratorInterface $router,
        private TranslatorInterface $translator,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
    ) {}

    public function availableCode(string $input, CourseRequest $request): ?string
    {
        $code = substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($input)), 0, CourseHelper::MAX_COURSE_LENGTH_CODE);
        if ('' === $code || '0' === $code || $this->courses->courseCodeExists($code)
            || ($code !== $input && $this->courses->courseCodeExists($input))
        ) {
            return null;
        }
        $other = $this->em->getRepository(CourseRequest::class)->findOneBy(['code' => $code]);

        return null === $other || $other->getId() === $request->getId() ? $code : null;
    }

    /**
     * @return array{createdCode: string, notificationSent: bool}|null
     */
    public function accept(CourseRequest $request, AccessUrl $url, User $admin): ?array
    {
        $teacher = $request->getUser();
        $code = $this->availableCode($request->getCode(), $request);
        if (null === $code || null === $teacher || 1 !== $teacher->getActive()
            || CourseRequest::ACCEPTED === $request->getStatus()
            || $this->urls->getCurrent()?->getId() !== $url->getId()
            || !$teacher->getPortals()->exists(static fn ($key, $portal): bool => $url->getId() === $portal->getUrl()?->getId())
        ) {
            return null;
        }

        $language = $this->languages->findByIsoCode($request->getCourseLanguage())
            ?? $this->languages->findOneAvailableByTitleOrCode($request->getCourseLanguage());
        if (null === $language) {
            return null;
        }

        $default = $this->settings->getSetting('course.courses_default_creation_visibility', true);
        $visibility = is_numeric($default) && (int) $default >= Course::CLOSED && (int) $default <= Course::HIDDEN
            ? (int) $default : Course::OPEN_PLATFORM;
        $data = [
            'title' => $request->getTitle(),
            'code' => $code,
            'course_language' => $language->getIsocode(),
            'course_categories' => null === $request->getCategory() ? [] : [$request->getCategory()->getId()],
            'teachers' => [],
            'visibility' => $visibility,
            'subscribe' => (int) (Course::OPEN_PLATFORM === $visibility),
            'unsubscribe' => 0,
            'disk_quota' => 0,
            'department_name' => '',
            'department_url' => '',
            'video_url' => '',
            'sticky' => 0,
            'gradebook_model_id' => 0,
            'course_template' => 0,
            'exemplary_content' => (bool) $request->getExemplaryContent(),
        ];

        $previousLocale = $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : null;

        try {
            if ($this->translator instanceof LocaleAwareInterface) {
                $this->translator->setLocale($language->getIsocode());
            }
            // Keep the approving admin as creator, but enroll only the requester as tutor.
            $course = $this->em->wrapInTransaction(function () use ($admin, $teacher, $url, $data, $request): Course {
                $course = $this->creator->register($admin, $url, $data, null, $teacher);
                $this->creator->initialize($course, $admin, $data, false);
                $request->setStatus(CourseRequest::ACCEPTED);

                return $course;
            });
        } finally {
            if (null !== $previousLocale && $this->translator instanceof LocaleAwareInterface) {
                $this->translator->setLocale($previousLocale);
            }
        }

        $this->creator->notifyAdmin($course);

        return [
            'createdCode' => $course->getCode(),
            'notificationSent' => $this->notify($request, 'accept', $course),
        ];
    }

    /**
     * @return array{notificationSent: bool}|null
     */
    public function reject(CourseRequest $request): ?array
    {
        if (CourseRequest::PENDING !== $request->getStatus()) {
            return null;
        }
        $request->setStatus(CourseRequest::REJECTED);
        $this->em->flush();

        return ['notificationSent' => $this->notify($request, 'reject')];
    }

    public function requestInformation(CourseRequest $request): bool
    {
        if (CourseRequest::ACCEPTED === $request->getStatus() || 0 !== $request->getInfo()) {
            return false;
        }
        $this->em->flush();
        if (!$this->notify($request, 'info')) {
            return false;
        }
        $request->setInfo(1);
        $this->em->flush();

        return true;
    }

    private function notify(CourseRequest $request, string $action, ?Course $course = null): bool
    {
        try {
            $user = $request->getUser();
            $from = trim((string) $this->settings->getSetting('admin.administrator_email', true));
            $to = trim((string) $user?->getEmail());
            if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->logger->warning('Missing course request email address.', ['requestId' => $request->getId()]);

                return false;
            }

            $locale = $this->languages->getPlatformDefaultIso();
            $translate = fn (string $key): string => $this->translator->trans($key, [], null, $locale);
            $site = (string) $this->settings->getSetting('platform.site_name', true);
            $code = $request->getCode();
            if (null !== $course) {
                $subject = $translate('%s The course request %s has been approved');
                $url = $this->router->generate('chamilo_core_course_home', ['cid' => $course->getId(), 'sid' => 0], UrlGeneratorInterface::ABSOLUTE_URL);
                $body = \sprintf($translate('Your course request %s has been approved. A new course %s has been created and you are registered in it as a teacher.\n\nYou can access your newly created course from: %s'), $code, $course->getCode(), $url);
            } elseif ('reject' === $action) {
                $subject = $translate('%s The course request %s has been rejected');
                $body = \sprintf($translate('To our regret we have to inform you that your course request %s has been rejected due to not fulfilling the requirements of our Terms and Conditions.'), $code);
            } else {
                $subject = $translate('%s A request for additional information about the course request %s');
                $body = \sprintf($translate("We have received your request for a new course with code %s. Before we consider it for approval, we need some additional information.\n\nPlease, provide brief information about the course content (description), the objectives, the learners or the users that are to be involved in the proposed course. If it is applicable, mention the name of the institution or the unit on which behalf you made the course request."), $code);
            }

            $signature = trim($this->settings->getSetting('admin.administrator_name', true).' '.$this->settings->getSetting('admin.administrator_surname', true));
            $message = $translate('Dear').' '.$user->getFullName().",\n\n".str_replace('\n', "\n", $body)."\n\n"
                .$translate('Formula')."\n".$signature."\n".$site."\n"
                .$translate('Phone').': '.$this->settings->getSetting('admin.administrator_phone', true)."\n"
                .$translate('E-mail').': '.$from."\n\n"
                .$translate('The information about this course request is considered protected; it can be used only to open a new course within our e-learning portal; it should not be revealed to third parties.');
            $this->mailer->send((new Email())->from($from)->to($to)->subject(\sprintf($subject, '['.$site.']', $code))->text($message));

            return true;
        } catch (Throwable $error) {
            $this->logger->warning('Course request notification failed.', ['requestId' => $request->getId(), 'exception' => $error]);

            return false;
        }
    }
}
