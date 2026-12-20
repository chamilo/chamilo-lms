<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Agenda;
use AnnouncementManager;
use Answer;
use AppPlugin;
use BuyCoursesPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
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
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManager;
use DocumentManager;
use Event;
use Exception;
use Exercise;
use ExtraFieldValue;
use GroupManager;
use InvalidArgumentException;
use Link;
use LogicException;
use MultipleAnswer;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UrlManager;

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
            $this->insertExampleContent($course, $gradebook);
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
            $this->insertExampleContent($course, $demoGradebook);
        }
        $this->installCoursePlugins((int) $course->getId());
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

    private function insertExampleContent(Course $course, GradebookCategory $gradebook): void
    {
        /** @var User $currentUser */
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            $currentUser = $this->getFallbackAdminUser();
        }

        $docsCreated = 0;
        $foldersCreated = 0;
        $filesCreated = 0;
        $linksCreated = 0;
        $announcementId = null;
        $agendaAdded = false;
        $exerciseId = null;
        $forumCategoryId = null;
        $forumId = null;
        $threadId = null;

        $this->debugLog('insertExampleContent:begin', ['courseId' => $course->getId()]);

        $files = [
            ['path' => '/audio', 'title' => $this->translator->trans('Audio'), 'filetype' => 'folder', 'size' => 0],
            ['path' => '/images', 'title' => $this->translator->trans('Images'), 'filetype' => 'folder', 'size' => 0],
            ['path' => '/images/gallery', 'title' => $this->translator->trans('Gallery'), 'filetype' => 'folder', 'size' => 0],
            ['path' => '/video', 'title' => $this->translator->trans('Video'), 'filetype' => 'folder', 'size' => 0],
        ];
        $paths = [];
        $courseInfo = ['real_id' => $course->getId(), 'code' => $course->getCode()];
        foreach ($files as $file) {
            try {
                $doc = DocumentManager::addDocument(
                    $courseInfo,
                    $file['path'],
                    $file['filetype'],
                    $file['size'],
                    $file['title'],
                    null,
                    0,
                    null,
                    0,
                    0,
                    0,
                    false
                );
                $iid = method_exists($doc, 'getIid') ? $doc->getIid() : null;
                $paths[$file['path']] = $iid;
                $foldersCreated++;
                $docsCreated++;
                $this->debugLog('insertExampleContent:document:root', [
                    'path' => $file['path'],
                    'title' => $file['title'],
                    'iid' => $iid,
                ]);
            } catch (Throwable $e) {
                $this->debugLog('insertExampleContent:document:root:error', [
                    'path' => $file['path'],
                    'msg' => $e->getMessage(),
                ]);
            }
        }

        $projectDir = $this->parameterBag->get('kernel.project_dir');
        $defaultPath = $projectDir.'/public/img/document';

        $request = $this->requestStack->getCurrentRequest();
        $baseUrl = $request->getSchemeAndHttpHost().$request->getBasePath();

        $finder = new Finder();
        if (is_dir($defaultPath)) {
            $finder->in($defaultPath);
            $countFound = 0;

            /** @var SplFileInfo $file */
            foreach ($finder as $file) {
                $countFound++;
                $parentName = \dirname(str_replace($defaultPath, '', $file->getRealPath()));
                if ('/' === $parentName || '/certificates' === $parentName) {
                    continue;
                }

                $title = $file->getFilename();
                $parentId = $paths[$parentName] ?? null;

                if ($file->isDir()) {
                    try {
                        $realPath = str_replace($defaultPath, '', $file->getRealPath());
                        $document = DocumentManager::addDocument(
                            $courseInfo,
                            $realPath,
                            'folder',
                            null,
                            $title,
                            '',
                            null,
                            null,
                            null,
                            null,
                            null,
                            false,
                            null,
                            $parentId,
                            $file->getRealPath()
                        );
                        $iid = method_exists($document, 'getIid') ? $document->getIid() : null;
                        $paths[$realPath] = $iid;
                        $foldersCreated++;
                        $docsCreated++;
                        $this->debugLog('insertExampleContent:document:folder', [
                            'path' => $realPath,
                            'title' => $title,
                            'iid' => $iid,
                            'parentId' => $parentId,
                        ]);
                    } catch (Throwable $e) {
                        $this->debugLog('insertExampleContent:document:folder:error', [
                            'title' => $title,
                            'msg' => $e->getMessage(),
                        ]);
                    }
                } else {
                    try {
                        $realPath = str_replace($defaultPath, '', $file->getRealPath());
                        $document = DocumentManager::addDocument(
                            $courseInfo,
                            $realPath,
                            'file',
                            $file->getSize(),
                            $title,
                            '',
                            null,
                            null,
                            null,
                            null,
                            null,
                            false,
                            null,
                            $parentId,
                            $file->getRealPath()
                        );
                        $iid = method_exists($document, 'getIid') ? $document->getIid() : null;
                        $filesCreated++;
                        $docsCreated++;
                        $this->debugLog('insertExampleContent:document:file', [
                            'path' => $realPath,
                            'title' => $title,
                            'iid' => $iid,
                            'parentId' => $parentId,
                            'size' => $file->getSize(),
                        ]);
                    } catch (Throwable $e) {
                        $this->debugLog('insertExampleContent:document:file:error', [
                            'title' => $title,
                            'msg' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $this->debugLog('insertExampleContent:document:scan', [
                'basePath' => $defaultPath,
                'found' => $countFound,
                'foldersCreated' => $foldersCreated,
                'filesCreated' => $filesCreated,
                'totalDocsCreated' => $docsCreated,
            ]);
        } else {
            $this->debugLog('insertExampleContent:document:basePathMissing', ['basePath' => $defaultPath]);
        }

        try {
            $now = new DateTime('now', new DateTimeZone('UTC'));
            $formattedNow = $now->format('Y-m-d H:i:s');

            $agenda = new Agenda('course');
            $agenda->set_course($courseInfo);
            $agenda->addEvent(
                $formattedNow,
                $formattedNow,
                'false',
                $this->translator->trans('Course creation'),
                $this->translator->trans('This course was created at this time'),
                ['everyone' => 'everyone']
            );
            $agendaAdded = true;
            $this->debugLog('insertExampleContent:agenda:ok');
        } catch (Throwable $e) {
            $this->debugLog('insertExampleContent:agenda:error', ['msg' => $e->getMessage()]);
        }

        try {
            $link = new Link();
            $link->setCourse($courseInfo);
            $links = [
                [
                    'c_id' => $course->getId(),
                    'url' => 'http://www.google.com',
                    'title' => 'Quick and powerful search engine',
                    'description' => $this->translator->trans('Quick and powerful search engine'),
                    'category_id' => 0,
                    'on_homepage' => 0,
                    'target' => '_self',
                    'session_id' => 0,
                ],
                [
                    'c_id' => $course->getId(),
                    'url' => 'http://www.wikipedia.org',
                    'title' => 'Free online encyclopedia',
                    'description' => $this->translator->trans('Free online encyclopedia'),
                    'category_id' => 0,
                    'on_homepage' => 0,
                    'target' => '_self',
                    'session_id' => 0,
                ],
            ];

            foreach ($links as $params) {
                $link->save($params, false, false);
                $linksCreated++;
            }
            $this->debugLog('insertExampleContent:links:ok', ['linksCreated' => $linksCreated]);
        } catch (Throwable $e) {
            $this->debugLog('insertExampleContent:links:error', ['msg' => $e->getMessage()]);
        }

        try {
            $announcementId = AnnouncementManager::add_announcement(
                $courseInfo,
                0,
                $this->translator->trans('This is an announcement example'),
                $this->translator->trans('This is an announcement example. Only trainers are allowed to publish announcements.'),
                ['everyone' => 'everyone'],
                [],
                null,
                (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')
            );
            $this->debugLog('insertExampleContent:announcement:ok', ['announcementId' => $announcementId]);
        } catch (Throwable $e) {
            $this->debugLog('insertExampleContent:announcement:error', ['msg' => $e->getMessage()]);
        }

        try {
            $exercise = new Exercise($course->getId());
            $exercise->exercise = $this->translator->trans('Sample test');
            $html = '<table width="100%" border="0" cellpadding="0" cellspacing="0">
                        <tr>
                        <td width="220" valign="top" align="left">
                            <img src="'.$baseUrl.'/public/img/document/images/mr_chamilo/doubts.png">
                        </td>
                        <td valign="top" align="left">'.$this->translator->trans('Irony').'</td></tr>
                    </table>';
            $exercise->type = 1;
            $exercise->setRandom(0);
            $exercise->active = 1;
            $exercise->results_disabled = 0;
            $exercise->description = $html;
            $exercise->save();
            $exerciseId = $exercise->id;
            $this->debugLog('insertExampleContent:exercise:created', ['exerciseId' => $exerciseId]);

            $question = new MultipleAnswer();
            $question->course = $courseInfo;
            $question->question = $this->translator->trans('Socratic irony is...');
            $question->description = $this->translator->trans('(more than one answer can be true)');
            $question->weighting = 10;
            $question->position = 1;
            $question->course = $courseInfo;
            $question->save($exercise);
            $questionId = $question->id;

            $answer = new Answer($questionId, $courseInfo['real_id']);
            $answer->createAnswer($this->translator->trans("Ridiculise one's interlocutor in order to have him concede he is wrong."), 0, $this->translator->trans('No. Socratic irony is not a matter of psychology, it concerns argumentation.'), -5, 1);
            $answer->createAnswer($this->translator->trans("Admit one's own errors to invite one's interlocutor to do the same."), 0, $this->translator->trans('No. Socratic irony is not a seduction strategy or a method based on the example.'), -5, 2);
            $answer->createAnswer($this->translator->trans("Compell one's interlocutor, by a series of questions and sub-questions, to admit he doesn't know what he claims to know."), 1, $this->translator->trans('Indeed. Socratic irony is an interrogative method. The Greek "eirotao" means "ask questions"'), 5, 3);
            $answer->createAnswer($this->translator->trans("Use the Principle of Non Contradiction to force one's interlocutor into a dead end."), 1, $this->translator->trans("This answer is not false. It is true that the revelation of the interlocutor's ignorance means showing the contradictory conclusions where lead his premisses."), 5, 4);
            $answer->save();
            $this->debugLog('insertExampleContent:exercise:questionAnswers:ok', ['questionId' => $questionId]);

            // Gradebook link
            $manager = $this->entityManager;
            $childGradebookCategory = new GradebookCategory();
            $childGradebookCategory->setTitle($course->getCode());
            $childGradebookCategory->setLocked(0);
            $childGradebookCategory->setGenerateCertificates(false);
            $childGradebookCategory->setDescription('');
            $childGradebookCategory->setCourse($course);
            $childGradebookCategory->setWeight(100);
            $childGradebookCategory->setVisible(true);
            $childGradebookCategory->setCertifMinScore(75);
            $childGradebookCategory->setParent($gradebook);
            $childGradebookCategory->setUser($currentUser);

            $manager->persist($childGradebookCategory);
            $manager->flush();

            $quiz = $manager->getRepository(CQuiz::class)->find($exerciseId);
            if (!$quiz instanceof CQuiz || null === $quiz->getResourceNode()) {
                throw new RuntimeException('The example exercise has no resource node.');
            }

            $gradebookLink = new GradebookLink();
            $gradebookLink->setType(1);
            $gradebookLink->setResourceNode($quiz->getResourceNode());
            $gradebookLink->setUserScoreList([]);
            $gradebookLink->setCourse($course);
            $gradebookLink->setCategory($childGradebookCategory);
            $gradebookLink->setCreatedAt(new DateTime());
            $gradebookLink->setWeight(100);
            $gradebookLink->setVisible(1);
            $gradebookLink->setLocked(0);

            $manager->persist($gradebookLink);
            $manager->flush();
            $this->debugLog('insertExampleContent:gradebookLink:ok', [
                'childCategoryId' => $childGradebookCategory->getId(),
                'refId' => $exerciseId,
            ]);
        } catch (Throwable $e) {
            $this->debugLog('insertExampleContent:exercise:error', ['msg' => $e->getMessage()]);
        }

        try {
            $params = [
                'forum_category_title' => $this->translator->trans('Example Forum Category'),
                'forum_category_comment' => '',
            ];
            $forumCategoryId = saveForumCategory($params, $courseInfo, false);
            $this->debugLog('insertExampleContent:forum:category', ['forumCategoryId' => $forumCategoryId]);

            $params = [
                'forum_category' => $forumCategoryId,
                'forum_title' => $this->translator->trans('Example Forum'),
                'forum_comment' => '',
                'default_view_type_group' => ['default_view_type' => 'flat'],
            ];
            $forumId = store_forum($params, $courseInfo, true);
            $this->debugLog('insertExampleContent:forum:forum', ['forumId' => $forumId]);

            $repo = $this->entityManager->getRepository(CForum::class);
            $forumEntity = $repo->find($forumId);

            $params = [
                'post_title' => $this->translator->trans('Example Thread'),
                'forum_id' => $forumId,
                'post_text' => $this->translator->trans('Example content'),
                'calification_notebook_title' => '',
                'numeric_calification' => '',
                'weight_calification' => '',
                'forum_category' => $forumCategoryId,
                'thread_peer_qualify' => 0,
            ];
            $threadId = saveThread($forumEntity, $params, $courseInfo, false);
            $this->debugLog('insertExampleContent:forum:thread', ['threadId' => $threadId]);
        } catch (Throwable $e) {
            $this->debugLog('insertExampleContent:forum:error', ['msg' => $e->getMessage()]);
        }

        $this->debugLog('insertExampleContent:end', [
            'courseId' => $course->getId(),
            'docsCreated' => $docsCreated,
            'foldersCreated' => $foldersCreated,
            'filesCreated' => $filesCreated,
            'linksCreated' => $linksCreated,
            'agendaAdded' => $agendaAdded,
            'announcementId' => $announcementId,
            'exerciseId' => $exerciseId,
            'forumCategoryId' => $forumCategoryId,
            'forumId' => $forumId,
            'threadId' => $threadId,
        ]);
    }

    private function createExampleGradebookContent(Course $course, GradebookCategory $parentCategory, int $refId): void
    {
        $manager = $this->entityManager;

        /* Gradebook tool */
        $courseCode = $course->getCode();

        $childGradebookCategory = new GradebookCategory();
        $childGradebookCategory->setTitle($courseCode);
        $childGradebookCategory->setLocked(0);
        $childGradebookCategory->setGenerateCertificates(false);
        $childGradebookCategory->setDescription('');
        $childGradebookCategory->setCourse($course);
        $childGradebookCategory->setWeight(100);
        $childGradebookCategory->setVisible(true);
        $childGradebookCategory->setCertifMinScore(75);
        $childGradebookCategory->setParent($parentCategory);
        $childGradebookCategory->setUser(api_get_user_entity());

        $manager->persist($childGradebookCategory);
        $manager->flush();

        $quiz = $manager->getRepository(CQuiz::class)->find($refId);
        if (!$quiz instanceof CQuiz || null === $quiz->getResourceNode()) {
            throw new RuntimeException('The example exercise has no resource node.');
        }

        $gradebookLink = new GradebookLink();

        $gradebookLink->setType(1);
        $gradebookLink->setResourceNode($quiz->getResourceNode());
        $gradebookLink->setUserScoreList([]);
        $gradebookLink->setCourse($course);
        $gradebookLink->setCategory($childGradebookCategory);
        $gradebookLink->setCreatedAt(new DateTime());
        $gradebookLink->setWeight(100);
        $gradebookLink->setVisible(1);
        $gradebookLink->setLocked(0);

        $manager->persist($gradebookLink);
        $manager->flush();
    }

    private function installCoursePlugins(int $courseId): void
    {
        $app_plugin = new AppPlugin();
        $app_plugin->install_course_plugins($courseId);
    }

    public function useTemplateAsBasisIfRequired($courseCode, $courseTemplate, bool $complete = false): void
    {
        $templateSetting = $this->settingsManager->getSetting('course.course_creation_use_template', true);
        $teacherCanSelectCourseTemplate = 'true' === $this->settingsManager->getSetting('workflows.teacher_can_select_course_template', true);
        $courseTemplate = isset($courseTemplate) ? (int) $courseTemplate : 0;

        $useTemplate = false;
        if ($teacherCanSelectCourseTemplate && $courseTemplate > 0) {
            $this->assertCanUseSelectedTemplate($courseTemplate);
            $useTemplate = true;
            $originCourse = $this->courseRepository->findCourseAsArray((int) $courseTemplate);
        } elseif (!empty($templateSetting)) {
            $useTemplate = true;
            $originCourse = $this->courseRepository->findCourseAsArray((int) $templateSetting);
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
                $cr->set_file_option();
                $cr->restore($courseCode);
            } catch (Exception $e) {
                error_log('Error during course template application: '.$e->getMessage());
            } catch (Throwable $t) {
                error_log('Unexpected error during course template application: '.$t->getMessage());
            }
        }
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
            || $templateId === (int) $this->settingsManager->getSetting('course.course_creation_use_template', true)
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
            return api_get_group_id() > 0;
        }

        $groupId = $request->query->getInt('gid');

        if ($groupId <= 0) {
            $groupId = $request->request->getInt('gid');
        }

        return $groupId > 0 || api_get_group_id() > 0;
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
                'now' => api_get_utc_datetime(),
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

    public function deleteCourse(Course $course, bool $deleteExclusiveDocuments = false): bool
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
            UrlManager::delete_url_rel_course($course->getId(), $urlId);
            $count = UrlManager::getCountUrlRelCourse($course->getId());
        }

        // In a multi-URL portal the course may still be linked to other URLs.
        // In that case it was only unsubscribed from the current URL, not deleted.
        if (0 !== $count) {
            return false;
        }

        $groupCategories = GroupManager::get_categories($course);
        if (!empty($groupCategories)) {
            foreach ($groupCategories as $category) {
                GroupManager::delete_category($category['iid'], $course->getCode());
            }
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

        // Delete documents that were exclusively used by this course,
        // if the administrator explicitly requested it.
        if ($deleteExclusiveDocuments && !empty($exclusiveFiles)) {
            $this->deleteExclusiveResourceFiles($exclusiveFiles);
        }

        // Delete extra course fields
        $extraFieldValues = new ExtraFieldValue('course');
        $extraFieldValues->deleteValuesByItem($courseId);

        // Add event to system log
        Event::addEvent(
            LOG_COURSE_DELETE,
            LOG_COURSE_CODE,
            $courseCode,
            api_get_utc_datetime(),
            api_get_user_id(),
            $courseId
        );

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
        $dql = 'SELECT DISTINCT rf
            FROM Chamilo\CoreBundle\Entity\ResourceFile rf
            JOIN rf.resourceNode rn
            JOIN rn.resourceLinks rl
            WHERE rl.course = :course
                AND NOT EXISTS (
                    SELECT 1
                    FROM Chamilo\CoreBundle\Entity\ResourceLink rl2
                    WHERE rl2.resourceNode = rn
                    AND rl2.course != :course
                )
            ';

        return $this->entityManager
            ->createQuery($dql)
            ->setParameter('course', $course)
            ->getResult()
        ;
    }

    /**
     * Delete the given ResourceFile entries and their physical files
     * under var/upload/resource.
     *
     * @param ResourceFile[] $files
     */
    private function deleteExclusiveResourceFiles(array $files): void
    {
        if (empty($files)) {
            return;
        }

        $em = $this->entityManager;

        $basePath = api_get_path(SYS_PATH).'var/upload/resource';

        foreach ($files as $file) {
            if (!$file instanceof ResourceFile) {
                continue;
            }

            $relativePath = $this->resourceNodeRepository->getFilename($file);
            $absolutePath = $basePath.$relativePath;

            if (is_file($absolutePath) && is_writable($absolutePath)) {
                @unlink($absolutePath);
            }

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
