<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use BuyCoursesPlugin;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\CourseRelUserCatalogue;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\PortfolioRelTag;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\Ticket;
use Chamilo\CoreBundle\Entity\TrackEAccess;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Chamilo\CoreBundle\Entity\TrackEDownloads;
use Chamilo\CoreBundle\Entity\TrackEHotpotatoes;
use Chamilo\CoreBundle\Entity\TrackELastaccess;
use Chamilo\CoreBundle\Entity\TrackELinks;
use Chamilo\CoreBundle\Entity\TrackEOnline;
use Chamilo\CoreBundle\Entity\TrackEUploads;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\XApiCmi5Item;
use Chamilo\CoreBundle\Entity\XApiToolLaunch;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseCreatedEvent;
use Chamilo\CoreBundle\Event\CourseDeletedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;
use Chamilo\CoreBundle\Search\Xapian\XapianIndexService;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Service\AccessUrl\AccessUrlAssigner;
use Chamilo\CoreBundle\Service\Course\CourseExampleCreator;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CLpRelUser;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CGroupCategoryRepository;
use DateTime;
use Doctrine\ORM\EntityManager;
use Event;
use Exception;
use ExtraFieldValue;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

class CourseHelper
{
    public const int MAX_COURSE_LENGTH_CODE = 40;
    private bool $debug = false;

    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly CourseRepository $courseRepository,
        private readonly Security $security,
        private readonly CourseCategoryRepository $courseCategoryRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly UserRepository $userRepository,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly MailerInterface $mailer,
        private readonly EventLoggerHelper $eventLoggerHelper,
        private readonly ParameterBagInterface $parameterBag,
        private readonly RequestStack $requestStack,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly XapianIndexService $xapianIndexService,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly CDocumentRepository $documentRepository,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PluginHelper $pluginHelper,
        private readonly PermissionHelper $permissionHelper,
        private readonly CourseExampleCreator $examples,
        private readonly PluginAdministrationCatalogHelper $pluginCatalog,
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
        private readonly CGroupCategoryRepository $groupCategoryRepository,
        private readonly CourseGroupWriter $courseGroupWriter,
        private readonly AccessUrlAssigner $accessUrlAssigner,
    ) {}

    public function createCourse(array $params): ?Course
    {
        $this->debugLog('createCourse:start', [
            'title' => $params['title'] ?? null,
            'wanted_code' => $params['wanted_code'] ?? null,
            'exemplary_content' => !empty($params['exemplary_content']),
        ]);

        if (empty($params['title'])) {
            throw new InvalidArgumentException('The course title cannot be empty.');
        }

        $normalizeCategoryValues = static function (mixed $value): array {
            if (null === $value || '' === $value) {
                return [];
            }

            if (\is_scalar($value)) {
                $intValue = (int) $value;

                return $intValue > 0 ? [$intValue] : [];
            }

            if (!\is_array($value)) {
                return [];
            }

            $normalized = [];

            foreach ($value as $item) {
                if (\is_scalar($item)) {
                    $intValue = (int) $item;

                    if ($intValue > 0) {
                        $normalized[] = $intValue;
                    }

                    continue;
                }

                if (\is_array($item)) {
                    foreach (['id', 'value', 'code'] as $key) {
                        if (isset($item[$key]) && \is_scalar($item[$key])) {
                            $intValue = (int) $item[$key];

                            if ($intValue > 0) {
                                $normalized[] = $intValue;
                            }

                            break;
                        }
                    }
                }
            }

            return array_values(array_unique($normalized));
        };

        if (\array_key_exists('course_categories', $params)) {
            $params['course_categories'] = $normalizeCategoryValues($params['course_categories']);
        }

        if (\array_key_exists('categories', $params)) {
            $params['categories'] = $normalizeCategoryValues($params['categories']);
        }

        $this->assertCanCreateCourse($params);
        $this->assertCanUseSelectedTemplate((int) ($params['course_template'] ?? 0));

        // A course created with a validated BuyCourses service starts as private.
        // Explicit visibility values remain respected for administrative/custom flows.
        if (
            !empty($params['buycourses_service_sale_id'])
            && !\array_key_exists('visibility', $params)
        ) {
            $params['visibility'] = Course::REGISTERED;
        }

        $wantedCodeWasGeneratedFromTitle = false;
        if (empty($params['wanted_code'])) {
            $params['wanted_code'] = $this->generateCourseCode($params['title']);
            $wantedCodeWasGeneratedFromTitle = true;
            $this->debugLog('createCourse:generatedWantedCode', ['wanted_code' => $params['wanted_code']]);
        }

        if ($this->courseRepository->courseCodeExists($params['wanted_code'])) {
            $this->debugLog('createCourse:duplicateCode', ['wanted_code' => $params['wanted_code']]);

            throw new InvalidArgumentException($this->translator->trans($wantedCodeWasGeneratedFromTitle ? 'This course title already exists, please choose another title.' : 'This course code already exists, please choose another code.'));
        }

        $keys = $this->defineCourseKeys($params['wanted_code']);
        $params = array_merge($params, $keys);

        $courseCreationEventData = [];
        if (!empty($params['buycourses_service_sale_id'])) {
            $courseCreationEventData['buycourses_service_sale_id'] = (int) $params['buycourses_service_sale_id'];
        }

        $this->eventDispatcher->dispatch(
            new CourseCreatedEvent($courseCreationEventData, AbstractEvent::TYPE_PRE),
            Events::COURSE_CREATED
        );

        $course = $this->registerCourse($params);

        if (!$course) {
            return null;
        }

        $this->handlePostCourseCreation($course, $params);

        $courseCreationEventData['course'] = $course;

        $this->eventDispatcher->dispatch(
            new CourseCreatedEvent($courseCreationEventData, AbstractEvent::TYPE_POST),
            Events::COURSE_CREATED
        );

        return $course;
    }

    public function registerCourse(array $rawParams): ?Course
    {
        $this->debugLog('registerCourse:start', [
            'exemplary_content_raw' => !empty($rawParams['exemplary_content']),
            'has_template' => isset($rawParams['course_template']) && '' !== $rawParams['course_template'],
        ]);

        try {
            /** @var User|null $currentUser */
            $currentUser = $this->security->getUser();

            // Fallback admin user if running from CLI
            if (!$currentUser instanceof User) {
                $currentUser = $this->getFallbackAdminUser();
                $this->debugLog('registerCourse:fallbackAdmin', ['adminId' => $currentUser->getId()]);
            }

            $params = $this->prepareAndValidateCourseData($rawParams);
            $params['_exemplary_content_request'] = !empty($rawParams['exemplary_content']);

            $accessUrl = $this->accessUrlHelper->getCurrent();
            $language = $this->languageRepository->findByIsoCode((string) $params['courseLanguage']);
            if (null === $language) {
                throw new InvalidArgumentException(\sprintf('Invalid course language "%s".', $params['courseLanguage']));
            }

            $course = new Course();
            $course
                ->setTitle($params['title'])
                ->setCode($params['code'])
                ->setVisualCode($params['visualCode'])
                ->setCourseLanguageEntity($language)
                ->setDescription($this->translator->trans('Course Description'))
                ->setVisibility((int) $params['visibility'])
                ->setShowScore(1)
                ->setDiskQuota((int) $params['diskQuota'])
                ->setExpirationDate($params['expirationDate'])
                ->setDepartmentName($params['departmentName'] ?? '')
                ->setDepartmentUrl($params['departmentUrl'])
                ->setSubscribe($params['subscribe'])
                ->setSticky($params['sticky'] ?? false)
                ->setVideoUrl($params['videoUrl'] ?? '')
                ->setUnsubscribe($params['unsubscribe'])
                ->setCreator($currentUser)
            ;
            $course->addAccessUrl($accessUrl);

            // These relations were resolved and authorized by the direct creation endpoint.
            // Attach them before the first flush and before the course-created POST event.
            $room = $rawParams['creation_room'] ?? null;
            if ($room instanceof Room) {
                $course->setRoom($room);
            }
            foreach ($rawParams['creation_categories'] ?? [] as $category) {
                if ($category instanceof CourseCategory) {
                    $course->addCategory($category);
                }
            }

            if (isset($params['categories']) && !\is_array($params['categories'])) {
                $params['categories'] = [(int) $params['categories']];
            }

            $params['categories'] = array_values(
                array_filter(
                    array_map(static fn ($value): int => (int) $value, $params['categories'] ?? []),
                    static fn (int $value): bool => $value > 0
                )
            );

            $addTeacher = $params['add_user_as_teacher'] ?? true;
            $user = $currentUser ?? $this->getFallbackAdminUser();
            if (!empty($params['user_id'])) {
                $user = $this->userRepository->find((int) $params['user_id']);
                $this->debugLog('registerCourse:explicitUser', ['userId' => $user?->getId()]);
            }
            if ($addTeacher) {
                $courseRelTutor = (new CourseRelUser())
                    ->setCourse($course)
                    ->setUser($user)
                    ->setStatus(1)
                    ->setTutor(true)
                    ->setRelationType(0)
                    ->setUserCourseCat(0)
                ;
                $course->addSubscription($courseRelTutor);
            }

            if (!empty($params['teachers'])) {
                $this->debugLog('registerCourse:additionalTeachers', ['count' => \count($params['teachers'])]);
                foreach ($params['teachers'] as $teacherId) {
                    $teacher = $this->userRepository->find($teacherId);
                    if ($teacher) {
                        $courseRelTeacher = (new CourseRelUser())
                            ->setCourse($course)
                            ->setUser($teacher)
                            ->setStatus(1)
                            ->setTutor(false)
                            ->setRelationType(0)
                            ->setUserCourseCat(0)
                        ;
                        $course->addSubscription($courseRelTeacher);
                    }
                }
            }

            $this->courseRepository->create($course);
            $this->debugLog('registerCourse:persisted', ['courseId' => $course->getId()]);

            if (!empty($rawParams['illustration_path'])) {
                if (file_exists($rawParams['illustration_path'])) {
                    $mimeType = mime_content_type($rawParams['illustration_path']);
                    $uploadedFile = new UploadedFile(
                        $rawParams['illustration_path'],
                        basename($rawParams['illustration_path']),
                        $mimeType,
                        null,
                        true // test mode to allow local files
                    );

                    $this->illustrationRepository->addIllustration(
                        $course,
                        $currentUser,
                        $uploadedFile
                    );
                    $this->debugLog('registerCourse:illustrationAdded', ['path' => $rawParams['illustration_path']]);
                }
            }

            if (!empty($rawParams['exemplary_content'])) {
                $this->debugLog('registerCourse:willFillCourse', [
                    'request_demo' => true,
                ]);
                $this->fillCourse($course, $params);
            } else {
                $this->debugLog('registerCourse:skipFillCourse', [
                    'request_demo' => false,
                ]);
            }

            if (isset($rawParams['course_template'])) {
                $this->debugLog('registerCourse:maybeTemplate', ['template' => (int) $rawParams['course_template']]);
                $this->useTemplateAsBasisIfRequired(
                    $course->getCode(),
                    (int) $rawParams['course_template']
                );
            }

            $this->debugLog('registerCourse:done', ['courseId' => $course->getId()]);

            return $course;
        } catch (Exception $e) {
            $this->debugLog('registerCourse:exception', ['msg' => $e->getMessage()]);

            throw $e;
        }
    }

    public function sendEmailToAdmin(Course $course): void
    {
        $siteName = $this->getDefaultSetting('platform.site_name');
        $recipientEmail = $this->getDefaultSetting('admin.administrator_email');
        $recipientName = $this->getDefaultSetting('admin.administrator_name').' '.$this->getDefaultSetting('admin.administrator_surname');
        $institutionName = $this->getDefaultSetting('platform.institution');
        $courseName = $course->getTitle();

        $platform = $siteName.' - '.$institutionName;
        $subject = \sprintf($this->translator->trans('New course created on %s'), $platform);

        $greeting = $this->translator->trans('Dear %s,');
        $intro = $this->translator->trans('This message is to inform you that a new course has been created on %s');
        $courseNameLabel = $this->translator->trans('Course name');

        $message = \sprintf($greeting, $recipientName)."\n\n";
        $message .= \sprintf($intro, $platform)."\n";
        $message .= $courseNameLabel.': '.$courseName."\n";

        foreach ($course->getCategories() as $category) {
            $message .= $this->translator->trans('Category').': '.$category->getCode()."\n";
        }

        $message .= $this->translator->trans('Tutor').': '.$course->getTutorName()."\n";
        $message .= $this->translator->trans('Language').': '.$course->getCourseLanguage();

        $email = (new Email())
            ->from($recipientEmail)
            ->to($recipientEmail)
            ->subject($subject)
            ->text($message)
        ;

        $this->mailer->send($email);
    }

    public function defineCourseKeys(
        string $wantedCode,
        string $prefixForAll = '',
        string $prefixForPath = '',
        bool $addUniquePrefix = false,
        bool $useCodeIndependentKeys = true
    ): array {
        $wantedCode = $this->generateCourseCode($wantedCode);
        $keysCourseCode = $useCodeIndependentKeys ? $wantedCode : '';

        $uniquePrefix = $addUniquePrefix ? substr(md5(uniqid((string) rand(), true)), 0, 10) : '';

        $keys = [];
        $finalSuffix = ['CourseId' => '', 'CourseDir' => ''];
        $limitNumTry = 100;
        $tryCount = 0;

        $keysAreUnique = false;

        while (!$keysAreUnique && $tryCount < $limitNumTry) {
            $keysCourseId = $prefixForAll.$uniquePrefix.$keysCourseCode.$finalSuffix['CourseId'];
            $keysCourseRepository = $prefixForPath.$uniquePrefix.$wantedCode.$finalSuffix['CourseDir'];

            if ($this->courseRepository->courseCodeExists($keysCourseId)) {
                $finalSuffix['CourseId'] = substr(md5(uniqid((string) rand(), true)), 0, 4);
                $tryCount++;
            } else {
                $keysAreUnique = true;
            }
        }

        if ($keysAreUnique) {
            $keys = [
                'code' => $keysCourseCode,
                'visual_code' => $keysCourseId,
                'directory' => $keysCourseRepository,
            ];
        }

        return $keys;
    }

    private function fillCourse(Course $course, array $params): void
    {
        $this->debugLog('fillCourse:start', [
            'courseId' => $course->getId(),
            'exemplary_request' => !empty($params['_exemplary_content_request']),
        ]);

        $this->insertCourseSettings($course);
        $this->debugLog('fillCourse:insertCourseSettings:ok');

        $this->createGroupCategory($course);
        $this->debugLog('fillCourse:createGroupCategory:ok');

        $gradebook = $this->createRootGradebook($course);
        $this->debugLog('fillCourse:createRootGradebook:ok', ['gradebookId' => $gradebook->getId()]);

        $setting = $this->settingsManager->getSetting('course.example_material_course_creation', true);
        $this->debugLog('fillCourse:setting.example_material_course_creation', ['value' => $setting]);

        if ('true' === $setting) {
            $this->debugLog('fillCourse:insertExampleContent:willRun');
            $this->examples->create($course, $gradebook);
            $this->debugLog('fillCourse:insertExampleContent:done');
        } else {
            $this->debugLog('fillCourse:insertExampleContent:skippedBySetting');
        }

        $this->entityManager->flush();
        $this->debugLog('fillCourse:end');
    }

    /**
     * Administrative creation always initializes settings and the default group.
     */
    public function initializeAdministrativeCourse(Course $course, ?GradebookCategory $demoGradebook): void
    {
        $this->insertCourseSettings($course);
        $this->createGroupCategory($course);
        if (null !== $demoGradebook) {
            $this->examples->create($course, $demoGradebook);
        }

        $url = $this->accessUrlHelper->getCurrent();
        if (null === $url || !$course->getUrls()->exists(
            static fn ($key, $relation): bool => $relation->getUrl()->getId() === $url->getId()
        )) {
            throw new LogicException('Course plugin installation requires the course access URL.');
        }

        foreach ($this->pluginCatalog->activeCoursePlugins($url) as $plugin) {
            $plugin->get_settings(true);
            $plugin->course_install((int) $course->getId());
        }
    }

    private function insertCourseSettings(Course $course): void
    {
        $defaultEmailExerciseAlert = 0;
        if ('true' === $this->settingsManager->getSetting('exercise.email_alert_manager_on_new_quiz', true)) {
            $defaultEmailExerciseAlert = 1;
        }

        $settings = [
            'email_alert_manager_on_new_doc' => ['title' => '', 'default' => 0, 'category' => 'work'],
            'email_alert_on_new_doc_dropbox' => ['default' => 0, 'category' => 'dropbox'],
            'allow_user_edit_agenda' => ['default' => 0, 'category' => 'agenda'],
            'allow_user_edit_announcement' => ['default' => 0, 'category' => 'announcement'],
            'email_alert_manager_on_new_quiz' => ['default' => $defaultEmailExerciseAlert, 'category' => 'quiz'],
            'allow_user_image_forum' => ['default' => 1, 'category' => 'forum'],
            'hide_forum_notifications' => ['default' => 0, 'category' => 'forum'],
            'subscribe_users_to_forum_notifications' => ['default' => 0, 'category' => 'forum'],
            'course_theme' => ['default' => '', 'category' => 'theme'],
            'allow_learning_path_theme' => ['default' => 1, 'category' => 'theme'],
            'allow_open_chat_window' => ['default' => 1, 'category' => 'chat'],
            'email_alert_to_teacher_on_new_user_in_course' => ['default' => 0, 'category' => 'registration'],
            'allow_user_view_user_list' => ['default' => 1, 'category' => 'user'],
            'display_info_advance_inside_homecourse' => ['default' => 1, 'category' => 'thematic_advance'],
            'email_alert_students_on_new_homework' => ['default' => 0, 'category' => 'work'],
            'enable_lp_auto_launch' => ['default' => 0, 'category' => 'learning_path'],
            'enable_exercise_auto_launch' => ['default' => 0, 'category' => 'exercise'],
            'enable_document_auto_launch' => ['default' => 0, 'category' => 'document'],
            'pdf_export_watermark_text' => ['default' => '', 'category' => 'learning_path'],
            'allow_public_certificates' => [
                'default' => 'true' === $this->settingsManager->getSetting('certificate.allow_public_certificates', true) ? 1 : '',
                'category' => 'certificates',
            ],
            'show_course_in_user_language' => ['default' => 2, 'category' => null],
            'email_to_teachers_on_new_work_feedback' => ['default' => 1, 'category' => null],
            'introduction_position' => ['default' => 'above', 'category' => 'course_homepage'],
        ];

        foreach ($settings as $variable => $setting) {
            $courseSetting = new CCourseSetting();
            $courseSetting->setCId($course->getId());
            $courseSetting->setVariable($variable);
            $courseSetting->setTitle($setting['title'] ?? '');
            $courseSetting->setValue((string) $setting['default']);
            $courseSetting->setCategory($setting['category'] ?? '');

            $this->entityManager->persist($courseSetting);
        }

        $this->entityManager->flush();
    }

    private function createGroupCategory(Course $course): void
    {
        $groupCategory = new CGroupCategory();
        $groupCategory
            ->setTitle($this->translator->trans('Default groups'))
            ->setParent($course)
            ->addCourseLink($course)
        ;

        $this->entityManager->persist($groupCategory);
        $this->entityManager->flush();
    }

    private function createRootGradebook(Course $course): GradebookCategory
    {
        /** @var User $currentUser */
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            $currentUser = $this->getFallbackAdminUser();
        }

        if (!$currentUser) {
            throw new LogicException('There is no user currently authenticated..');
        }

        $gradebookCategory = new GradebookCategory();
        $gradebookCategory
            ->setTitle($course->getCode())
            ->setLocked(0)
            ->setGenerateCertificates(false)
            ->setDescription('')
            ->setCourse($course)
            ->setWeight(100)
            ->setVisible(false)
            ->setCertifMinScore(75)
            ->setUser($currentUser)
        ;

        $this->entityManager->persist($gradebookCategory);
        $this->entityManager->flush();

        return $gradebookCategory;
    }

    public function useTemplateAsBasisIfRequired($courseCode, $courseTemplate, bool $complete = false): void
    {
        $defaultTemplateId = $this->getDefaultTemplateId();
        $teacherCanSelectCourseTemplate = 'true' === $this->settingsManager->getSetting('workflows.teacher_can_select_course_template', true);
        $courseTemplate = isset($courseTemplate) ? (int) $courseTemplate : 0;

        $useTemplate = false;
        if ($teacherCanSelectCourseTemplate && $courseTemplate > 0) {
            $this->assertCanUseSelectedTemplate($courseTemplate);
            $useTemplate = true;
            $originCourse = $this->courseRepository->findCourseAsArray((int) $courseTemplate);
        } elseif ($defaultTemplateId > 0) {
            $useTemplate = true;
            $originCourse = $this->courseRepository->findCourseAsArray($defaultTemplateId);
        }

        if ($useTemplate && !empty($originCourse)) {
            try {
                $originCourse['official_code'] = $originCourse['code'];
                if ($complete) {
                    $originCourse['real_id'] = (int) $originCourse['id'];
                    $originCourse['language'] = $originCourse['courseLanguage'];
                }
                $cb = new CourseBuilder($complete ? 'complete' : '', $originCourse);
                $course = $complete ? $cb->build() : $cb->build(0, $originCourse['code']);
                $cr = new CourseRestorer($course);
                $cr->isCopy = true;
                $cr->set_file_option();
                $cr->setDirectCopy();
                $cr->restore($courseCode);
            } catch (Exception $e) {
                error_log('Error during course template application: '.$e->getMessage());
            } catch (Throwable $t) {
                error_log('Unexpected error during course template application: '.$t->getMessage());
            }
        }
    }

    /**
     * Id of the course that the administrator set as the template of all the new ones, 0 without it.
     */
    public function getDefaultTemplateId(): int
    {
        // The setting is read as the course itself, or as its id when it comes from the settings loaded together.
        $template = $this->settingsManager->getSetting('course.course_creation_use_template', true);
        if ($template instanceof Course) {
            return (int) $template->getId();
        }

        return is_numeric($template) ? max(0, (int) $template) : 0;
    }

    /**
     * A template picked at course creation copies the whole course into the new one, so the user must be
     * allowed to copy that course. The template set by the administrator (course.course_creation_use_template)
     * needs no check.
     *
     * @throws RuntimeException
     */
    private function assertCanUseSelectedTemplate(int $templateId): void
    {
        if ($templateId <= 0
            || 'true' !== $this->settingsManager->getSetting('workflows.teacher_can_select_course_template', true)
            || $templateId === $this->getDefaultTemplateId()
        ) {
            return;
        }

        $templateCourse = $this->courseRepository->find($templateId);
        if (null === $templateCourse || !$this->security->isGranted(CourseVoter::USE_AS_TEMPLATE, $templateCourse)) {
            throw new RuntimeException($this->translator->trans('Not allowed'));
        }
    }

    private function prepareAndValidateCourseData(array $params): array
    {
        $title = str_replace('&amp;', '&', $params['title'] ?? '');
        $code = $params['code'] ?? '';
        $visualCode = $params['visual_code'] ?? '';
        $directory = $params['directory'] ?? '';
        $tutorName = $params['tutor_name'] ?? null;
        $courseLanguage = !empty($params['course_language']) ? $params['course_language'] : $this->getDefaultSetting('language.platform_language');
        $departmentName = $params['department_name'] ?? null;
        $departmentUrl = $this->fixDepartmentUrl($params['department_url'] ?? '');
        $visibility = $params['visibility'] ?? $this->getDefaultSetting('course.courses_default_creation_visibility', Course::OPEN_PLATFORM);
        $subscribe = $params['subscribe'] ?? (Course::OPEN_PLATFORM == $visibility);
        $unsubscribe = $params['unsubscribe'] ?? false;
        $expirationDate = $params['expiration_date'] ?? $this->getFutureExpirationDate();
        $teachers = $params['teachers'] ?? [];
        $categories = $params['course_categories'] ?? [];
        $notifyAdmins = $this->getDefaultSetting('course.send_email_to_admin_when_create_course');

        /** @var User|null $ownerUser */
        $ownerUser = $this->security->getUser();
        if (!$ownerUser instanceof User) {
            $ownerUser = $this->getFallbackAdminUser();
        }

        if (!empty($params['user_id'])) {
            $explicitOwner = $this->userRepository->find((int) $params['user_id']);
            if ($explicitOwner instanceof User) {
                $ownerUser = $explicitOwner;
            }
        }

        if (\array_key_exists('disk_quota', $params)) {
            $diskQuota = $this->parseQuotaRawToMb((string) $params['disk_quota']);
        } else {
            $diskQuota = $this->resolveEffectiveDocumentQuotaMbForUser($ownerUser);
        }

        $errors = [];
        if (empty($code)) {
            $errors[] = 'courseSysCode is missing';
        }
        if (empty($visualCode)) {
            $errors[] = 'courseScreenCode is missing';
        }
        if (empty($directory)) {
            $errors[] = 'courseRepository is missing';
        }
        if (empty($title)) {
            $errors[] = 'title is missing';
        }
        if ($visibility < 0 || $visibility > 4) {
            $errors[] = 'visibility is invalid';
        }

        if (!empty($errors)) {
            throw new Exception(implode(', ', $errors));
        }

        return [
            'title' => $title,
            'code' => $code,
            'visualCode' => $visualCode,
            'directory' => $directory,
            'tutorName' => $tutorName,
            'courseLanguage' => $courseLanguage,
            'departmentName' => $departmentName,
            'departmentUrl' => $departmentUrl,
            'diskQuota' => $diskQuota,
            'visibility' => $visibility,
            'subscribe' => $subscribe,
            'unsubscribe' => $unsubscribe,
            'expirationDate' => new DateTime($expirationDate),
            'teachers' => $teachers,
            'categories' => $categories,
            'notifyAdmins' => $notifyAdmins,
        ];
    }

    private function getDefaultSetting(string $name, $default = null)
    {
        $settingValue = $this->settingsManager->getSetting($name, true);

        return null !== $settingValue ? $settingValue : $default;
    }

    private function fixDepartmentUrl(string $url): string
    {
        $url = Course::normalizeDepartmentUrl($url);
        if ('' !== $url && !preg_match('#^https?://#i', $url)) {
            return 'http://'.$url;
        }

        return $url;
    }

    private function getFutureExpirationDate(): string
    {
        return (new DateTime())->modify('+1 year')->format('Y-m-d H:i:s');
    }

    private function generateCourseCode(string $title): string
    {
        $cleanTitle = preg_replace('/[^A-Z0-9]/', '', strtoupper($this->replaceDangerousChar($title)));

        return substr($cleanTitle, 0, self::MAX_COURSE_LENGTH_CODE);
    }

    private function replaceDangerousChar(string $text): string
    {
        $encoding = mb_detect_encoding($text, mb_detect_order(), true);
        if ('UTF-8' !== $encoding) {
            $text = mb_convert_encoding($text, 'UTF-8', $encoding);
        }

        $text = str_replace(' ', '-', $text);
        $text = preg_replace('/[^-\w]+/', '', $text);

        return preg_replace('/\.+$/', '', $text);
    }

    private function handlePostCourseCreation(Course $course, array $params): void
    {
        if ($params['notifyAdmins'] ?? false) {
            $this->sendEmailToAdmin($course);
        }

        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            $currentUser = $this->getFallbackAdminUser();
        }

        $this->eventLoggerHelper->addEvent(
            'course_created',
            'course_id',
            $course->getId(),
            null,
            $currentUser->getId(),
            $course->getId()
        );
    }

    private function getFallbackAdminUser(): User
    {
        $qb = $this->entityManager->createQueryBuilder();

        $qb->select('u')
            ->from(User::class, 'u')
            ->where('u.roles LIKE :role')
            ->setParameter('role', '%ROLE_ADMIN%')
            ->setMaxResults(1)
        ;

        $user = $qb->getQuery()->getOneOrNullResult();

        if (!$user instanceof User) {
            throw new RuntimeException('No admin user found for fallback.');
        }

        return $user;
    }

    /**
     * Enforces the configured document quota for a document upload.
     *
     * The quota shown in the course configuration page is stored in course.disk_quota, in MB.
     * document.default_document_quotum is only used as the initial value when the course is created.
     * Do not apply a second live document quota here.
     */
    public function assertCanStoreDocumentBytes(Course $course, int $deltaBytes): void
    {
        if ($deltaBytes <= 0) {
            return;
        }

        $quotaMb = $this->resolveCourseStorageQuotaMbForCourse($course);
        $usedBytes = $this->getCourseDocumentUsedBytes($course);

        if ($quotaMb <= 0) {
            $this->debugLog('quota:documents:unlimited', [
                'courseId' => (int) $course->getId(),
                'deltaBytes' => $deltaBytes,
                'usedBytes' => $usedBytes,
            ]);

            return;
        }

        $quotaBytes = $quotaMb * 1024 * 1024;
        $nextUsedBytes = $usedBytes + $deltaBytes;

        $this->debugLog('quota:documents:check', [
            'courseId' => (int) $course->getId(),
            'deltaBytes' => $deltaBytes,
            'quotaMb' => $quotaMb,
            'quotaBytes' => $quotaBytes,
            'usedBytes' => $usedBytes,
            'nextUsedBytes' => $nextUsedBytes,
        ]);

        if ($nextUsedBytes > $quotaBytes) {
            throw new RuntimeException('Course documents quota exceeded.');
        }
    }

    /**
     * Course document quota in MB, as configured on the course.
     *
     * document.default_document_quotum is only used when a course is created
     * and must not be applied as a second live quota here.
     */
    public function resolveCourseStorageQuotaMbForCourse(Course $course): int
    {
        return max((int) ($course->getDiskQuota() ?? 0), 0);
    }

    /**
     * Documents tool base quota (MB) from platform settings.
     * Prefer canonical keys first; keep compatibility keys as fallback.
     */
    public function resolveDocumentsToolQuotaMb(): int
    {
        return $this->resolveDefaultDocumentQuotaMb();
    }

    private function resolveDefaultDocumentQuotaMb(): int
    {
        $preferred = [
            'document.default_document_quotum',
            'default_document_quotum',
        ];

        $compat = [
            'document.default_document_quota',
            'document.default_course_quota',
            'course.course_quota',
        ];

        foreach ([$preferred, $compat] as $candidates) {
            foreach ($candidates as $key) {
                $raw = $this->settingsManager->getSetting($key, true);
                if (null !== $raw && '' !== (string) $raw) {
                    $mb = $this->parseQuotaRawToMb((string) $raw);
                    if ($mb > 0) {
                        return $mb;
                    }
                }
            }
        }

        return 0;
    }

    private function resolveDefaultGroupDocumentQuotaMb(): int
    {
        $candidates = [
            'document.default_group_quotum',
            'default_group_quotum',
        ];

        foreach ($candidates as $key) {
            $raw = $this->settingsManager->getSetting($key, true);

            if (null !== $raw && '' !== (string) $raw) {
                $mb = $this->parseQuotaRawToMb((string) $raw);

                if ($mb > 0) {
                    return $mb;
                }
            }
        }

        return 0;
    }

    private function isGroupDocumentContext(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return (int) $this->cidReqHelper->getGroupId() > 0;
        }

        $groupId = $request->query->getInt('gid');

        if ($groupId <= 0) {
            $groupId = $request->request->getInt('gid');
        }

        return $groupId > 0 || (int) $this->cidReqHelper->getGroupId() > 0;
    }

    /**
     * Returns used bytes for Documents in a course.
     *
     * Policy requested: do NOT count group-context documents here (only course + session).
     * (The repository breakdown still returns groups, but we ignore them for the quota.)
     */
    private function getCourseDocumentUsedBytes(Course $course): int
    {
        $usage = $this->documentRepository->getDocumentUsageBreakdownByCourse($course);

        $courseBytes = (int) ($usage['course'] ?? 0);
        $sessionBytes = (int) ($usage['sessions'] ?? 0);

        return $courseBytes + $sessionBytes;
    }

    /**
     * Parses quota raw value into MB.
     * Accepts:
     *  - "500" -> 500 MB
     *  - "200M", "200MB" -> 200 MB
     *  - "1G", "1GB" -> 1024 MB
     *  - large integers that look like bytes -> converted to MB.
     */
    private function parseQuotaRawToMb(string $raw): int
    {
        $s = strtolower(trim($raw));

        if (preg_match('/^\d+$/', $s)) {
            $num = (int) $s;

            return ($num >= 1048576) ? (int) ceil($num / 1048576) : $num;
        }

        if (preg_match('/^\s*(\d+)\s*([mg])(?:b)?\s*$/i', $s, $m)) {
            $num = (int) $m[1];
            $unit = strtolower($m[2]);

            return 'g' === $unit ? $num * 1024 : $num;
        }

        if (preg_match('/(\d+)/', $s, $m)) {
            $num = (int) $m[1];

            return ($num >= 1048576) ? (int) ceil($num / 1048576) : $num;
        }

        return 0;
    }

    /**
     * Returns used bytes for the whole course storage (all tools),
     * based on ResourceFile sizes linked to the course.
     */
    private function getCourseStorageUsedBytes(Course $course): int
    {
        return $this->documentRepository->getCourseStorageUsedBytes($course);
    }

    private function debugLog(string $message, array $context = []): void
    {
        if (!$this->debug) {
            return;
        }
        $suffix = $context ? ' '.json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        error_log('[CourseHelper] '.$message.$suffix);
    }

    public function getGlobalUsersPerCourseLimit(): int
    {
        $info = $this->getGlobalUsersPerCourseLimitDebugInfo();

        return $info['limit'];
    }

    public function getGlobalUsersPerCourseLimitDebugInfo(): array
    {
        $raw = $this->settingsManager->getSetting('platform.hosting_limit_users_per_course', true);
        $limit = max(0, (int) ($raw ?? 0));

        return [
            'limit' => $limit,
            'rawSettingKey' => 'platform.hosting_limit_users_per_course',
            'rawSettingValue' => null !== $raw ? (string) $raw : null,
        ];
    }

    public function countUsersForGlobalLimit(Course $course): int
    {
        $counts = $this->getCourseSubscriptionCountsByCourseIds([(int) $course->getId()]);

        return (int) ($counts[(int) $course->getId()] ?? 0);
    }

    public function getCourseSubscriptionCountsByCourseIds(array $courseIds): array
    {
        $courseIds = array_values(array_filter(array_map('intval', $courseIds)));
        if ([] === $courseIds) {
            return [];
        }

        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('IDENTITY(cru.course) AS courseId, COUNT(DISTINCT cru.user) AS total')
            ->from(CourseRelUser::class, 'cru')
            ->where('cru.course IN (:courseIds)')
            ->andWhere('cru.relationType <> :hrmRelationType')
            ->setParameter('courseIds', $courseIds)
            ->setParameter('hrmRelationType', COURSE_RELATION_TYPE_HRM)
            ->groupBy('cru.course')
            ->getQuery()
            ->getArrayResult()
        ;

        $counts = array_fill_keys($courseIds, 0);

        foreach ($rows as $row) {
            $counts[(int) $row['courseId']] = (int) $row['total'];
        }

        return $counts;
    }

    public function getCourseSubscriptionLimitInfo(Course $course, int $nbNewUsers = 1): array
    {
        $map = $this->getCourseSubscriptionLimitInfoMap([$course], $nbNewUsers);

        return $map[(int) $course->getId()] ?? [
            'subscriptionLimitEnabled' => false,
            'subscriptionLimit' => 0,
            'subscriptionCount' => 0,
            'subscriptionLimitReached' => false,
            'canSubscribe' => true,
            'subscriptionLimitTooltip' => '',
            'rawSettingKey' => 'platform.hosting_limit_users_per_course',
            'rawSettingValue' => null,
        ];
    }

    public function getCourseSubscriptionLimitInfoMap(array $courses, int $nbNewUsers = 1): array
    {
        $courses = array_values(array_filter(
            $courses,
            static fn ($course) => $course instanceof Course
        ));

        if ([] === $courses) {
            return [];
        }

        $globalLimitInfo = $this->getGlobalUsersPerCourseLimitDebugInfo();
        $globalLimit = (int) $globalLimitInfo['limit'];
        $globalRawSettingKey = $globalLimitInfo['rawSettingKey'];
        $globalRawSettingValue = $globalLimitInfo['rawSettingValue'];

        $courseIds = array_map(
            static fn (Course $course): int => (int) $course->getId(),
            $courses
        );

        $buyCoursesLimits = $this->getBuyCoursesHostingLimitsByCourseIds($courseIds);
        $counts = $this->getCourseSubscriptionCountsByCourseIds($courseIds);
        $infoMap = [];

        foreach ($courses as $course) {
            $courseId = (int) $course->getId();
            $courseSpecificLimit = (int) ($buyCoursesLimits[$courseId] ?? 0);
            $limit = $courseSpecificLimit > 0 ? $courseSpecificLimit : $globalLimit;
            $rawSettingKey = $courseSpecificLimit > 0
                ? 'buycourses.subscription_course.hosting_limit'
                : $globalRawSettingKey;
            $rawSettingValue = $courseSpecificLimit > 0
                ? (string) $courseSpecificLimit
                : $globalRawSettingValue;
            $current = (int) ($counts[$courseId] ?? 0);

            if ($limit <= 0) {
                $infoMap[$courseId] = [
                    'subscriptionLimitEnabled' => false,
                    'subscriptionLimit' => 0,
                    'subscriptionCount' => $current,
                    'subscriptionLimitReached' => false,
                    'canSubscribe' => true,
                    'subscriptionLimitTooltip' => '',
                    'rawSettingKey' => $rawSettingKey,
                    'rawSettingValue' => $rawSettingValue,
                ];

                continue;
            }

            $reached = $current >= $limit;
            $canSubscribe = ($current + $nbNewUsers) <= $limit;

            $tooltip = $this->translator->trans(
                'The subscription limit for this course has been reached (%current%/%limit%).',
                [
                    '%current%' => $current,
                    '%limit%' => $limit,
                ]
            );

            $infoMap[$courseId] = [
                'subscriptionLimitEnabled' => true,
                'subscriptionLimit' => $limit,
                'subscriptionCount' => $current,
                'subscriptionLimitReached' => $reached,
                'canSubscribe' => $canSubscribe,
                'subscriptionLimitTooltip' => $tooltip,
                'rawSettingKey' => $rawSettingKey,
                'rawSettingValue' => $rawSettingValue,
            ];
        }

        return $infoMap;
    }

    /**
     * Returns active BuyCourses hosting limits indexed by course id.
     *
     * The plugin table is optional, so missing tables or disabled plugin state must never break
     * standard course subscription checks.
     *
     * @param int[] $courseIds
     *
     * @return array<int, int>
     */
    private function getBuyCoursesHostingLimitsByCourseIds(array $courseIds): array
    {
        $courseIds = array_values(array_filter(array_map('intval', $courseIds)));

        if ([] === $courseIds) {
            return [];
        }

        $connection = $this->entityManager->getConnection();

        try {
            $schemaManager = $connection->createSchemaManager();

            if (!$schemaManager->tablesExist([
                'plugin_buycourses_subscription_course',
                'plugin_buycourses_service_sale',
            ])) {
                return [];
            }

            $placeholders = [];
            $parameters = [
                'activeStatus' => 'active',
                'completedStatus' => 1,
                'now' => DateTimeHelper::nowUtc(),
            ];

            foreach ($courseIds as $index => $courseId) {
                $parameterName = 'courseId'.$index;
                $placeholders[] = ':'.$parameterName;
                $parameters[$parameterName] = $courseId;
            }

            $sql = 'SELECT
                    sc.course_id AS course_id,
                    sc.context_json AS context_json
                FROM plugin_buycourses_subscription_course sc
                INNER JOIN plugin_buycourses_service_sale ss
                    ON ss.id = sc.service_sale_id
                WHERE sc.course_id IN ('.implode(', ', $placeholders).')
                  AND sc.status = :activeStatus
                  AND ss.status = :completedStatus
                  AND ss.date_end IS NOT NULL
                  AND ss.date_end >= :now
                ORDER BY ss.date_end DESC, sc.id DESC';

            $rows = $connection->executeQuery($sql, $parameters)->fetchAllAssociative();
        } catch (Throwable $exception) {
            $this->debugLog('buycourses:hostingLimitLookupFailed', [
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        $limits = [];

        foreach ($rows as $row) {
            $courseId = (int) ($row['course_id'] ?? 0);
            // The JSON document is read here: JSON functions are not portable SQL.
            $context = json_decode((string) ($row['context_json'] ?? ''), true);
            $hostingLimit = \is_array($context) ? ($context['hosting_limit'] ?? 0) : 0;
            $limit = \is_scalar($hostingLimit) ? (int) $hostingLimit : 0;

            if ($courseId <= 0 || $limit <= 0 || isset($limits[$courseId])) {
                continue;
            }

            $limits[$courseId] = $limit;
        }

        return $limits;
    }

    /**
     * The course is deleted completely or, when something fails, not at all: it keeps its users and its sessions.
     *
     * @return bool false when the course is still used in other portals and was only removed from the current one
     */
    public function deleteCourse(Course $course, bool $deleteExclusiveDocuments = false): bool
    {
        $filePaths = [];
        $isDeleted = $this->entityManager->getConnection()->transactional(
            function () use ($course, $deleteExclusiveDocuments, &$filePaths): bool {
                return $this->deleteCourseData($course, $deleteExclusiveDocuments, $filePaths);
            }
        );

        // A deleted file does not come back: they wait until the rest is done.
        foreach ($filePaths as $filePath) {
            if (is_file($filePath) && is_writable($filePath)) {
                @unlink($filePath);
            }
        }

        return $isDeleted;
    }

    /**
     * @param list<string> $filePaths receives the files to delete from the disk
     */
    private function deleteCourseData(Course $course, bool $deleteExclusiveDocuments, array &$filePaths): bool
    {
        $em = $this->entityManager;

        /** @var SequenceResourceRepository $sequenceRepo */
        $sequenceRepo = $em->getRepository(SequenceResource::class);
        $sequenceResource = $sequenceRepo->findRequirementForResource($course->getId(), SequenceResource::COURSE_TYPE);

        if ($sequenceResource) {
            throw new RuntimeException($this->translator->trans('There is a sequence resource linked to this course. You must delete this link first.'));
        }

        $exclusiveFiles = [];
        if ($deleteExclusiveDocuments) {
            $exclusiveFiles = $this->getExclusiveResourceFilesForCourse($course);
        }

        $count = 0;
        if ($this->accessUrlHelper->isMultiple()) {
            $urlId = $this->accessUrlHelper->getCurrent()->getId();
            $this->accessUrlAssigner->remove(AccessUrlRelCourse::class, [(int) $course->getId()], (int) $urlId);
            $count = $this->accessUrlAssigner->countUrls(AccessUrlRelCourse::class, (int) $course->getId());
        }

        // In a multi-URL portal the course may still be linked to other URLs.
        // In that case it was only unsubscribed from the current URL, not deleted.
        if (0 !== $count) {
            return false;
        }

        foreach ($this->groupCategoryRepository->getResourcesByCourse($course)->getQuery()->getResult() as $category) {
            $this->courseGroupWriter->deleteCategory($category);
        }

        $resourceLink = $course->getFirstResourceLink();

        // Unsubscribe all users from the course
        $em->createQuery('DELETE FROM '.CourseRelUser::class.' cru WHERE cru.course = :course')
            ->setParameter('course', $course->getId())
            ->execute()
        ;

        // Delete the course from the sessions tables
        $em->createQuery('DELETE FROM '.SessionRelCourse::class.' src WHERE src.course = :course')
            ->setParameter('course', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.SessionRelCourseRelUser::class.' srcru WHERE srcru.course = :course')
            ->setParameter('course', $course->getId())
            ->execute()
        ;

        // These would refuse the deletion of the course
        foreach (['UPDATE '.XApiCmi5Item::class.' item SET item.parent = NULL, item.root = NULL', 'DELETE FROM '.XApiCmi5Item::class.' item'] as $statement) {
            $em->createQuery($statement.' WHERE item.tool IN (SELECT tool.id FROM '.XApiToolLaunch::class.' tool WHERE tool.course = :course)')
                ->setParameter('course', $course->getId())
                ->execute()
            ;
        }
        foreach ([XApiToolLaunch::class, CLpRelUser::class, PortfolioRelTag::class, CourseRelUserCatalogue::class] as $entityClass) {
            $em->createQuery('DELETE FROM '.$entityClass.' relation WHERE relation.course = :course')
                ->setParameter('course', $course->getId())
                ->execute()
            ;
        }

        // Delete the course from the stats tables
        $em->createQuery('DELETE FROM '.TrackEHotpotatoes::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.TrackEAccess::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.TrackELastaccess::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.TrackECourseAccess::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.TrackEOnline::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;

        // Do not delete rows from track_e_default as these include course
        // creation and other important things that do not take much space
        // but give information on the course history
        if ($resourceLink) {
            $em->createQuery('DELETE FROM '.TrackEDownloads::class.' t WHERE t.resourceLink = :resourceLink')
                ->setParameter('resourceLink', $resourceLink->getId())
                ->execute()
            ;
        }

        $em->createQuery('DELETE FROM '.TrackELinks::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;
        $em->createQuery('DELETE FROM '.TrackEUploads::class.' t WHERE t.cId = :courseId')
            ->setParameter('courseId', $course->getId())
            ->execute()
        ;

        // Unlink tickets from the course before deletion (preserves ticket history)
        $em->createQuery('UPDATE '.Ticket::class.' t SET t.course = NULL WHERE t.course = :course')
            ->setParameter('course', $course->getId())
            ->execute()
        ;

        $sequenceRepo->deleteSequenceResource($course->getId(), SequenceResource::COURSE_TYPE);

        // Class
        $em->createQuery('DELETE FROM '.UsergroupRelCourse::class.' urc WHERE urc.course = :course')
            ->setParameter('course', $course->getId())
            ->execute()
        ;

        // Skills
        $argumentation = \sprintf(
            $this->translator->trans('This skill was obtained through course %s which has been removed since then.'),
            $course->getCode()
        );
        $em->createQuery(
            'UPDATE '.SkillRelUser::class.' sru
             SET sru.course = NULL, sru.session = NULL, sru.argumentation = :argumentation
             WHERE sru.course = :course'
        )
            ->setParameter('course', $course->getId())
            ->setParameter('argumentation', $argumentation)
            ->execute()
        ;

        $this->eventDispatcher->dispatch(
            new CourseDeletedEvent(['course' => $course], AbstractEvent::TYPE_PRE),
            Events::COURSE_DELETED
        );

        // Purge Xapian index BEFORE deleting the course entity (resource links still exist)
        try {
            $this->xapianIndexService->purgeCourseIndex($course->getId());
        } catch (Throwable $e) {
            error_log('[Xapian] purgeCourseIndex: failed for courseId='.$course->getId().': '.$e->getMessage());
        }

        // The ORM clears the id of a removed entity: keep it for the steps below.
        $courseId = (int) $course->getId();
        $courseCode = $course->getCode();

        // Removes everything that depends on the course, but keeps the course row (marked as
        // deleted) so that its id is never reused.
        $this->courseRepository->deleteCourse($course);

        // Delete extra course fields
        $extraFieldValues = new ExtraFieldValue('course');
        $extraFieldValues->deleteValuesByItem($courseId);

        // Add event to system log
        Event::addEvent(
            LOG_COURSE_DELETE,
            LOG_COURSE_CODE,
            $courseCode,
            DateTimeHelper::nowUtc(),
            $this->userHelper->getCurrentId(),
            $courseId
        );

        // Delete documents that were exclusively used by this course,
        // if the administrator explicitly requested it.
        // Last step: removing the entities can remove their files from the disk too.
        if ($deleteExclusiveDocuments && !empty($exclusiveFiles)) {
            $filePaths = $this->deleteExclusiveResourceFiles($exclusiveFiles);
        }

        return true;
    }

    /**
     * Returns ResourceFile entries that are exclusively linked to the given course
     * (i.e. not shared with any other course via another ResourceLink).
     *
     * @return ResourceFile[]
     */
    private function getExclusiveResourceFilesForCourse(Course $course): array
    {
        // The files are found by id: a DISTINCT on the file itself would compare its columns, which Oracle refuses for text.
        $dql = 'SELECT rf
            FROM Chamilo\CoreBundle\Entity\ResourceFile rf
            WHERE rf.id IN (
                SELECT rf1.id
                FROM Chamilo\CoreBundle\Entity\ResourceFile rf1
                JOIN rf1.resourceNode rn
                JOIN rn.resourceLinks rl
                WHERE rl.course = :course
                    AND NOT EXISTS (
                        SELECT 1
                        FROM Chamilo\CoreBundle\Entity\ResourceLink rl2
                        WHERE rl2.resourceNode = rn
                        AND rl2.course != :course
                    )
            )
            ';

        // The documents of the recycle bin only have soft-deleted links.
        $filters = $this->entityManager->getFilters();
        $hidesDeleted = $filters->isEnabled('softdeleteable');
        if ($hidesDeleted) {
            $filters->disable('softdeleteable');
        }

        try {
            return $this->entityManager
                ->createQuery($dql)
                ->setParameter('course', $course)
                ->getResult()
            ;
        } finally {
            if ($hidesDeleted) {
                $filters->enable('softdeleteable');
            }
        }
    }

    /**
     * Delete the given ResourceFile entries.
     *
     * @param ResourceFile[] $files
     *
     * @return list<string> their physical files under var/upload/resource, which are still there
     */
    private function deleteExclusiveResourceFiles(array $files): array
    {
        if (empty($files)) {
            return [];
        }

        $paths = [];

        $em = $this->entityManager;

        $basePath = api_get_path(SYS_PATH).'var/upload/resource';

        foreach ($files as $file) {
            if (!$file instanceof ResourceFile) {
                continue;
            }

            $paths[] = $basePath.$this->resourceNodeRepository->getFilename($file);

            if (!$this->entityManager->contains($file)) {
                $file = $this->entityManager->getReference(ResourceFile::class, $file->getId());
            }

            $resourceNode = $file->getResourceNode();
            if ($resourceNode instanceof ResourceNode) {
                if (!$this->entityManager->contains($resourceNode)) {
                    $resourceNode = $this->entityManager->getReference(ResourceNode::class, $resourceNode->getId());
                }

                $this->entityManager->remove($resourceNode);
            }

            $this->entityManager->remove($file);
        }

        $this->entityManager->flush();

        return $paths;
    }

    public function assertCanCreateCourse(array $params = []): void
    {
        /** @var User|null $ownerUser */
        $ownerUser = $this->security->getUser();
        if (!$ownerUser instanceof User) {
            $ownerUser = $this->getFallbackAdminUser();
        }

        if (!empty($params['user_id'])) {
            $explicitOwner = $this->userRepository->find((int) $params['user_id']);
            if ($explicitOwner instanceof User) {
                $ownerUser = $explicitOwner;
            }
        }

        if ($this->security->isGranted('ROLE_ADMIN') && empty($params['user_id'])) {
            $this->debugLog('createCourse:limit:adminBypass', [
                'userId' => $ownerUser->getId(),
            ]);

            return;
        }

        // An active service extends benefits, not the right to create a course.
        $currentActor = $this->security->getUser();
        if ($currentActor instanceof User
            && !$this->security->isGranted('ROLE_ADMIN')
            && 'true' === $this->settingsManager->getSetting('course.course_validation', true)
        ) {
            throw new RuntimeException($this->translator->trans('Course creation requires administrator approval. Submit a course request instead.'));
        }
        if ($currentActor instanceof User && !$this->hasCourseCreationRole($currentActor)) {
            throw new RuntimeException($this->translator->trans('You do not have permission to create courses.'));
        }

        // A delegated role may create its own courses, not assign ownership to another user.
        if ($currentActor instanceof User
            && !$this->isCourseCreationAdmin($currentActor)
            && !$this->isCourseCreationTeacher($currentActor)
            && !empty($params['user_id'])
            && (int) $params['user_id'] !== $currentActor->getId()
        ) {
            throw new RuntimeException($this->translator->trans('You cannot create courses for another user.'));
        }

        if (!$this->isCourseCreationAdmin($ownerUser)) {
            if (!$this->hasCourseCreationRole($ownerUser)) {
                throw new RuntimeException($this->translator->trans('You do not have permission to create courses.'));
            }
            if ('true' !== $this->settingsManager->getSetting('workflows.allow_users_to_create_courses', true)) {
                throw new RuntimeException($this->translator->trans('Course creation by trainers is disabled on this platform.'));
            }
        }

        $buyCoursesServiceSaleId = isset($params['buycourses_service_sale_id']) ? (int) $params['buycourses_service_sale_id'] : 0;
        if ($buyCoursesServiceSaleId > 0) {
            $selectionStatus = $this->resolveBuyCoursesServiceSaleCourseCreationSelection(
                $ownerUser,
                $buyCoursesServiceSaleId
            );

            if (!empty($selectionStatus['valid'])) {
                return;
            }

            throw new RuntimeException((string) ($selectionStatus['message'] ?? $this->translator->trans('The selected BuyCourses service cannot be used to create this course.')));
        }

        $status = $this->resolveCourseCreationCapabilityForUser($ownerUser);

        if (true === (bool) $status['canCreate']) {
            return;
        }

        throw new RuntimeException(\sprintf($this->translator->trans('You have reached the maximum number of courses allowed (%d).'), (int) $status['effectiveLimit']));
    }

    public function resolveCourseCreationCapabilityForUser(User $user): array
    {
        $globalLimit = $this->resolveBaseMaxCoursesPerUser();
        $serviceLimit = $this->resolveValidBuyCoursesMaxCoursesForUser($user);

        if ($this->isCourseCreationAdmin($user)) {
            return [
                'canCreate' => true,
                'currentCount' => 0,
                'effectiveLimit' => 0,
                'serviceLimit' => $serviceLimit,
                'globalLimit' => $globalLimit,
                'limitSource' => 'admin',
            ];
        }

        if (!$this->hasCourseCreationRole($user)) {
            return [
                'canCreate' => false,
                'currentCount' => 0,
                'effectiveLimit' => 0,
                'serviceLimit' => $serviceLimit,
                'globalLimit' => $globalLimit,
                'limitSource' => 'role',
            ];
        }

        if ('true' !== $this->settingsManager->getSetting('workflows.allow_users_to_create_courses', true)) {
            return [
                'canCreate' => false,
                'currentCount' => 0,
                'effectiveLimit' => 0,
                'serviceLimit' => $serviceLimit,
                'globalLimit' => $globalLimit,
                'limitSource' => 'setting',
            ];
        }

        $effectiveLimit = $serviceLimit ?? $globalLimit;
        // Service-linked courses use their purchased plan slots, not standard ones.
        $currentCount = $this->countTeacherCoursesForUser($user);
        if ($this->isBuyCoursesPluginEnabled()) {
            try {
                $plugin = BuyCoursesPlugin::create();
                $currentCount = $plugin->countStandardManagedCoursesByUser((int) $user->getId());
            } catch (Throwable $exception) {
                $this->debugLog('createCourse:standardCourseCountFallback', [
                    'userId' => $user->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $limitSource = 'unlimited';
        if (null !== $serviceLimit) {
            $limitSource = 'service';
        } elseif ($globalLimit > 0) {
            $limitSource = 'global';
        }

        return [
            'canCreate' => $effectiveLimit <= 0 || $currentCount < $effectiveLimit,
            'currentCount' => $currentCount,
            'effectiveLimit' => $effectiveLimit,
            'serviceLimit' => $serviceLimit,
            'globalLimit' => $globalLimit,
            'limitSource' => $limitSource,
        ];
    }

    public function resolveMaxCoursesForUser(User $user): int
    {
        $status = $this->resolveCourseCreationCapabilityForUser($user);

        return (int) $status['effectiveLimit'];
    }

    public function countTeacherCoursesForUser(User $user): int
    {
        $qb = $this->entityManager->createQueryBuilder();

        $qb
            ->select('COUNT(cru.id)')
            ->from(CourseRelUser::class, 'cru')
            ->andWhere('IDENTITY(cru.user) = :userId')
            ->andWhere('cru.status = :status')
            ->setParameter('userId', $user->getId())
            ->setParameter('status', CourseRelUser::TEACHER)
        ;

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function isCourseCreationAdmin(User $user): bool
    {
        $roles = $user->getRoles();

        return \in_array('ROLE_ADMIN', $roles, true) || \in_array('ROLE_GLOBAL_ADMIN', $roles, true);
    }

    private function isCourseCreationTeacher(User $user): bool
    {
        return \in_array('ROLE_TEACHER', $user->getRoles(), true);
    }

    private function hasCourseCreationRole(User $user): bool
    {
        // Preserve the existing administrator and trainer behavior. Other roles
        // require an explicit course:create grant in the permissions matrix.
        return $this->isCourseCreationAdmin($user)
            || $this->isCourseCreationTeacher($user)
            || $this->permissionHelper->hasPermissionForUser('course:create', $user);
    }

    private function resolveBuyCoursesServiceSaleCourseCreationSelection(User $user, int $serviceSaleId): array
    {
        if ($serviceSaleId <= 0) {
            return [
                'valid' => false,
                'message' => $this->translator->trans('The selected BuyCourses service is invalid.'),
            ];
        }

        if (!$this->isBuyCoursesPluginEnabled()) {
            return [
                'valid' => false,
                'message' => $this->translator->trans('BuyCourses is not available right now.'),
            ];
        }

        try {
            $plugin = BuyCoursesPlugin::create();

            if (!method_exists($plugin, 'getCourseCreationServiceSaleSelectionStatus')) {
                return [
                    'valid' => false,
                    'message' => $this->translator->trans('BuyCourses cannot validate the selected service right now.'),
                ];
            }

            $status = $plugin->getCourseCreationServiceSaleSelectionStatus((int) $user->getId(), $serviceSaleId);

            return \is_array($status) ? $status : [
                'valid' => false,
                'message' => $this->translator->trans('The selected BuyCourses service cannot be used to create this course.'),
            ];
        } catch (Throwable $exception) {
            $this->debugLog('createCourse:buyCoursesServiceSelectionFailed', [
                'userId' => $user->getId(),
                'serviceSaleId' => $serviceSaleId,
                'message' => $exception->getMessage(),
            ]);

            return [
                'valid' => false,
                'message' => $this->translator->trans('Unable to validate the selected BuyCourses service right now.'),
            ];
        }
    }

    private function resolveBaseMaxCoursesPerUser(): int
    {
        $raw = $this->settingsManager->getSetting('platform.max_courses_per_user', true);

        return max(0, (int) ($raw ?? 0));
    }

    private function resolveValidBuyCoursesMaxCoursesForUser(User $user): ?int
    {
        if (!$this->isBuyCoursesPluginEnabled()) {
            return null;
        }

        $payload = $this->getUserExtraFieldJson($user, 'buycourses_max_courses');
        if (!\is_array($payload)) {
            return null;
        }

        $expiry = (string) ($payload['expiry'] ?? '');
        $limit = isset($payload['limit']) ? (int) $payload['limit'] : 0;

        if ($limit <= 0 || '' === $expiry || date('Y-m-d') > $expiry) {
            return null;
        }

        return $limit;
    }

    private function isBuyCoursesPluginEnabled(): bool
    {
        try {
            return BuyCoursesPlugin::create()->isEnabled();
        } catch (Throwable $exception) {
            $this->debugLog('createCourse:buyCoursesPluginCheckFailed', [
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function shouldOfferBuyCoursesDocumentQuotaUpgrade(Course $course): bool
    {
        $baseQuotaMb = $this->resolveDocumentsToolQuotaMb();
        if ($baseQuotaMb <= 0) {
            return false;
        }

        $plugin = $this->getBuyCoursesPluginForUpgradeCta();
        if (!$plugin instanceof BuyCoursesPlugin) {
            return false;
        }

        try {
            $effectiveQuotaMb = $plugin->getEffectiveDocumentQuotaMbForCourse(
                (int) $course->getId(),
                $baseQuotaMb,
            );
            if ($effectiveQuotaMb > $baseQuotaMb) {
                return false;
            }

            $userId = $this->resolveBuyCoursesUpgradeUserId($course);
            if ($userId > 0 && (int) ($plugin->getActiveDocumentQuotaMb($userId) ?? 0) > $baseQuotaMb) {
                return false;
            }

            return $plugin->hasActiveDisplayedCourseCreationServiceBenefit(
                BuyCoursesPlugin::EXTRA_FIELD_DOCUMENT_QUOTA,
                $baseQuotaMb,
            );
        } catch (Throwable $exception) {
            $this->debugLog('buyCourses:documentQuotaUpgradeCtaCheckFailed', [
                'courseId' => (int) $course->getId(),
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function shouldOfferBuyCoursesHostingLimitUpgrade(Course $course): bool
    {
        $baseLimit = $this->getGlobalUsersPerCourseLimit();
        if ($baseLimit <= 0) {
            return false;
        }

        $plugin = $this->getBuyCoursesPluginForUpgradeCta();
        if (!$plugin instanceof BuyCoursesPlugin) {
            return false;
        }

        try {
            $effectiveLimit = $plugin->getEffectiveUsersPerCourseLimitForCourse((int) $course->getId());
            if ($effectiveLimit > $baseLimit) {
                return false;
            }

            $userId = $this->resolveBuyCoursesUpgradeUserId($course);
            if ($userId > 0 && (int) ($plugin->getActiveHostingLimit($userId) ?? 0) > $baseLimit) {
                return false;
            }

            return $plugin->hasActiveDisplayedCourseCreationServiceBenefit(
                BuyCoursesPlugin::EXTRA_FIELD_HOSTING_LIMIT,
                $baseLimit,
            );
        } catch (Throwable $exception) {
            $this->debugLog('buyCourses:hostingLimitUpgradeCtaCheckFailed', [
                'courseId' => (int) $course->getId(),
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function shouldOfferBuyCoursesExerciseGeneratorUpgrade(Course $course): bool
    {
        $plugin = $this->getBuyCoursesPluginForUpgradeCta();
        if (!$plugin instanceof BuyCoursesPlugin) {
            return false;
        }

        try {
            $userId = $this->resolveBuyCoursesUpgradeUserId($course);
            if ($userId > 0 && $plugin->userHasActiveAiCourseFeatureService(
                $userId,
                BuyCoursesPlugin::AI_COURSE_FEATURE_EXERCISE_GENERATOR,
            )) {
                return false;
            }

            return $plugin->hasActiveDisplayedCourseCreationServiceAiFeature(
                BuyCoursesPlugin::AI_COURSE_FEATURE_EXERCISE_GENERATOR,
            );
        } catch (Throwable $exception) {
            $this->debugLog('buyCourses:exerciseGeneratorUpgradeCtaCheckFailed', [
                'courseId' => (int) $course->getId(),
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function getBuyCoursesPluginForUpgradeCta(): ?BuyCoursesPlugin
    {
        if (!$this->pluginHelper->isPluginEnabled('BuyCourses')) {
            return null;
        }

        try {
            $plugin = BuyCoursesPlugin::create();

            return $plugin->isEnabled() ? $plugin : null;
        } catch (Throwable $exception) {
            $this->debugLog('buyCourses:upgradeCtaPluginCheckFailed', [
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function resolveBuyCoursesUpgradeUserId(Course $course): int
    {
        $user = $this->security->getUser();
        if ($user instanceof User) {
            return (int) $user->getId();
        }

        $owner = $this->getCourseOwnerForQuota($course);

        return $owner instanceof User ? (int) $owner->getId() : 0;
    }

    public function resolveDocumentsToolQuotaMbForCourse(Course $course): int
    {
        if ($this->isGroupDocumentContext()) {
            $groupQuotaMb = $this->resolveDefaultGroupDocumentQuotaMb();

            if ($groupQuotaMb > 0) {
                return $groupQuotaMb;
            }
        }

        $owner = $this->getCourseOwnerForQuota($course);
        if ($owner instanceof User) {
            return $this->resolveEffectiveDocumentQuotaMbForUser($owner);
        }

        return $this->resolveDefaultDocumentQuotaMb();
    }

    public function resolveEffectiveDocumentQuotaMbForUser(?User $user): int
    {
        if ($user instanceof User) {
            $payload = $this->getUserExtraFieldJson($user, 'buycourses_document_quota');

            if (\is_array($payload)) {
                $expiry = (string) ($payload['expiry'] ?? '');
                $quotaMb = isset($payload['quota_mb']) ? (int) $payload['quota_mb'] : 0;

                if ($quotaMb <= 0 && isset($payload['limit'])) {
                    $quotaMb = (int) $payload['limit'];
                }

                if ($quotaMb > 0 && '' !== $expiry && date('Y-m-d') <= $expiry) {
                    return $quotaMb;
                }
            }
        }

        return $this->resolveDefaultDocumentQuotaMb();
    }

    private function getCourseOwnerForQuota(Course $course): ?User
    {
        $creator = $course->getCreator();
        if ($creator instanceof User) {
            return $creator;
        }

        $teachers = $course->getTeachersSubscriptions();
        if ($teachers->isEmpty()) {
            return null;
        }

        /** @var CourseRelUser|false $firstTeacherSubscription */
        $firstTeacherSubscription = $teachers->first();
        if (!$firstTeacherSubscription instanceof CourseRelUser) {
            return null;
        }

        $teacher = $firstTeacherSubscription->getUser();

        return $teacher instanceof User ? $teacher : null;
    }

    private function getUserExtraFieldJson(User $user, string $variable): ?array
    {
        return $this->extraFieldValuesRepository->getJsonValueByVariableAndItem(
            $variable,
            $user->getId(),
            ExtraField::USER_FIELD_TYPE
        );
    }
}
