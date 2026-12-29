<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Component\CourseCopy;

use AllowDynamicProperties;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Course as CourseEntity;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\Tool;
use Chamilo\CoreBundle\Entity\User as UserEntity;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\ResourceUploadDirectory;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\ResourceLinkRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Tool\User;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCalendarEventAttachment;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CGlossaryCategory;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestionCategory;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\CourseBundle\Entity\CThematic;
use Chamilo\CourseBundle\Entity\CThematicAdvance;
use Chamilo\CourseBundle\Entity\CThematicPlan;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Chamilo\CourseBundle\Entity\CWiki;
use Chamilo\CourseBundle\Entity\CWikiCategory;
use Chamilo\CourseBundle\Entity\CWikiConf;
use Chamilo\CourseBundle\Entity\CWikiDiscuss;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Chamilo\CourseBundle\Repository\CGlossaryCategoryRepository;
use Chamilo\CourseBundle\Repository\CGlossaryRepository;
use Chamilo\CourseBundle\Repository\CLinkCategoryRepository;
use Chamilo\CourseBundle\Repository\CLinkRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CWikiCategoryRepository;
use Chamilo\CourseBundle\Repository\CWikiRepository;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use DocumentManager;
use FilesystemIterator;
use PhpZip\ZipFile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use stdClass;
use SurveyManager;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use Traversable;
use ZipArchive;

use const ENT_HTML5;
use const ENT_QUOTES;
use const FILEINFO_MIME_TYPE;
use const FILTER_VALIDATE_BOOLEAN;
use const FILTER_VALIDATE_INT;
use const GLOB_ONLYDIR;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PHP_URL_PATH;
use const SORT_NUMERIC;

/**
 * Class CourseRestorer.
 *
 * Class to restore items from a course object to a Chamilo-course
 *
 * @author Bart Mollet <bart.mollet@hogent.be>
 * @author Julio Montoya <gugli100@gmail.com> Several fixes/improvements
 */
#[AllowDynamicProperties]
class CourseRestorer
{
    /**
     * Debug flag (default: true). Toggle with setDebug().
     */
    private bool $debug = false;

    /**
     * The course-object.
     */
    public object $course;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $destination_course_info = null;

    /**
     * What to do with files with same name (FILE_SKIP, FILE_RENAME, FILE_OVERWRITE).
     */
    public int $file_option;

    public bool $set_tools_invisible_by_default;

    public array $skip_content;

    /**
     * True when the content comes from a course of this platform and not from a backup: its files are not searched
     * in the backups that an unfinished import can have left.
     */
    public bool $isCopy = false;

    // Track if documents were already restored during this restore run.
    private bool $documentsRestored = false;

    /**
     * @var array<string, string>|null UUID of a source document => address of its copy
     */
    private ?array $copiedDocumentUrls = null;

    /**
     * The questions of the survey being restored, by the identifier they had.
     *
     * @var array<int, array{question: CSurveyQuestion, options: list<CSurveyQuestionOption>, parent: int, position: ?int}>
     */
    private array $restoredSurveyQuestions = [];

    /**
     * @var array<int, int>
     */
    private array $quizQuestionCategoryMap = [];

    /**
     * Restore order (keep existing order; docs first).
     *
     * @var string[]
     */
    public array $tools_to_restore = [
        'documents',
        'announcements',
        'attendance',
        'course_descriptions',
        'events',
        'forum_category',
        'forums',
        'glossary',
        'quizzes',
        'test_category',
        'links',
        'works',
        'surveys',
        'learnpath_category',
        'learnpaths',
        'scorm_documents',
        'tool_intro',
        'course_tools',
        'course_illustration',
        'thematic',
        'wiki',
        'gradebook',
        'assets',
    ];

    /**
     * Setting per tool.
     *
     * @var array<string, mixed>
     */
    public array $tool_copy_settings = [];

    /**
     * If true adds the text "copy" in the title of an item (only for LPs right now).
     */
    public bool $add_text_in_items = false;

    public ?int $destination_course_id = null;
    public bool $copySessionContent = false;

    /**
     * Optional course origin id (legacy).
     */
    private int|string|null $course_origin_id = null;

    /**
     * First teacher (owner) used for forums/posts.
     */
    private int $first_teacher_id = 0;

    private array $htmlFoldersByCourseDir = [];

    /**
     * @var array<string,array>
     */
    private array $resources_all_snapshot = [];

    /**
     * Tools whose restore threw: restore() carries on with the next tool, so the caller must tell
     * the user that this content is missing.
     *
     * @var string[]
     */
    private array $failedTools = [];

    /**
     * SCORM learning paths were left out because the administrator does not allow SCORM packages in
     * course imports and copies (lp.allow_import_scorm_package_in_course_builder). Kept apart from
     * $failedTools so that the user is told which setting to change.
     */
    private bool $scormImportDisabled = false;

    /**
     * The user confirmed that the gradebook of the destination is replaced, with the marks and certificates in it.
     */
    private bool $replaceGradebookWithMarks = false;

    /**
     * The gradebook was left out because the one of the destination already holds marks or certificates.
     */
    private bool $gradebookKept = false;

    /**
     * The content comes from a course of this platform, not from a backup file.
     */
    private bool $directCopy = false;

    /**
     * @param Course $course
     */
    public function __construct($course)
    {
        $this->course = $course ?: (object) [];

        $code = (string) ($this->course->code ?? '');
        if ('' === $code) {
            $origin = $this->currentCourse();
            $this->course->code = $origin?->getCode();
        } else {
            $origin = Container::getCourseRepository()->findOneByCode($code);
        }

        $this->course_origin_id = $origin?->getId();

        $this->file_option = FILE_RENAME;
        $this->set_tools_invisible_by_default = false;
        $this->skip_content = [];

        $this->dlog('Ctor: initial course info', [
            'course_code' => $this->course->code ?? null,
            'origin_id' => $this->course_origin_id,
            'has_resources' => \is_array($this->course->resources ?? null),
            'resource_keys' => array_keys((array) ($this->course->resources ?? [])),
        ]);
    }

    /**
     * Set the file-option.
     *
     * @param int $option FILE_SKIP, FILE_RENAME or FILE_OVERWRITE
     */
    public function set_file_option($option = FILE_OVERWRITE): void
    {
        $this->file_option = $option;
        $this->dlog('File option set', ['file_option' => $this->file_option]);
    }

    /**
     * Tell that the content was just built from a course of this platform, so files are read from the source
     * resources and never from a backup.
     *
     * Security: never call this for an imported backup. Its ids are not trusted, and could point to the attachments of
     * any course.
     */
    public function setDirectCopy(bool $directCopy = true): void
    {
        $this->directCopy = $directCopy;
    }

    private function isDirectCopy(): bool
    {
        return $this->directCopy || $this->isCopy;
    }

    /**
     * @param bool $status
     */
    public function set_add_text_in_items($status): void
    {
        $this->add_text_in_items = $status;
    }

    /**
     * Copy the resources without the dates from and until which they are available: they were for the learners of the
     * source course. The calendar keeps its dates, except the reminder of an assignment that no longer has a deadline.
     */
    public function resetDates(): void
    {
        $dates = [
            RESOURCE_QUIZ => ['start_time', 'end_time'],
            RESOURCE_WORK => ['expires_on', 'ends_on'],
            RESOURCE_LEARNPATH => ['published_on', 'expired_on'],
            RESOURCE_FORUM => ['start_time', 'end_time'],
            RESOURCE_FORUMTOPIC => ['thread_close_date'],
            RESOURCE_SURVEY => ['avail_from', 'avail_till'],
        ];

        foreach ($dates as $type => $fields) {
            foreach ((array) ($this->course->resources[$type] ?? []) as $resource) {
                if (!\is_object($resource)) {
                    continue;
                }
                foreach ($fields as $field) {
                    if (isset($resource->{$field})) {
                        $resource->{$field} = null;
                    }
                    if (isset($resource->obj->{$field})) {
                        $resource->obj->{$field} = null;
                    }
                    if (isset($resource->params[$field])) {
                        $resource->params[$field] = null;
                    }
                }
                if (RESOURCE_WORK === $type && !empty($resource->params['add_to_calendar'])) {
                    $resource->params['add_to_calendar'] = false;
                    unset($this->course->resources[RESOURCE_EVENT][$resource->params['event_calendar_id'] ?? 0]);
                }
            }
        }
    }

    /**
     * @param array $array
     */
    public function set_tool_copy_settings($array): void
    {
        $this->tool_copy_settings = $array;
    }

    /**
     * Entry point.
     *
     * @param mixed $destination_course_code
     * @param mixed $session_id
     * @param mixed $update_course_settings
     * @param mixed $respect_base_content
     */
    public function restore(
        $destination_course_code = '',
        $session_id = 0,
        $update_course_settings = false,
        $respect_base_content = false
    ) {
        $this->normalizeDocumentKeys();
        $session_id = (int) $session_id;
        $this->dlog('Restore() called', [
            'destination_code' => $destination_course_code,
            'session_id' => $session_id,
            'update_course_settings' => (bool) $update_course_settings,
            'respect_base_content' => (bool) $respect_base_content,
        ]);

        // Resolve destination course
        $destination = '' === (string) $destination_course_code
            ? $this->currentCourse()
            : Container::getCourseRepository()->findOneByCode($destination_course_code);

        if (null === $destination) {
            $this->dlog('Destination course not resolved', ['code' => $destination_course_code]);

            return false;
        }

        $this->destination_course_info = ['real_id' => (int) $destination->getId(), 'code' => $destination->getCode()];
        $this->destination_course_id = (int) $destination->getId();
        $this->destination_course_entity = $destination;

        // Resolve teacher for forum/thread/post ownership
        $this->first_teacher_id = $this->currentUserId();
        $this->first_teacher_id = Container::$container->get(CourseRelUserRepository::class)
            ->getTeacherIds($this->destination_course_id)[0] ?? $this->first_teacher_id
        ;

        if (empty($this->course)) {
            $this->dlog('No source course found');

            return false;
        }

        // Encoding detection/normalization
        if (empty($this->course->encoding)) {
            $sample_text = $this->course->get_sample_text();
            $this->course->encoding = mb_check_encoding($sample_text, 'UTF-8') ? 'UTF-8' : (string) mb_detect_encoding($sample_text);
        }
        $this->course->to_system_encoding();
        $this->dlog('Encoding resolved', ['encoding' => $this->course->encoding ?? '']);

        // Normalize forum bags + snapshot helpers
        $this->normalizeForumKeys();
        $this->ensureDepsBagsFromSnapshot();

        // Dump a compact view of the resource bags before restoring
        $this->debug_course_resources_simple(null);
        $deferredTools = ['gradebook'];
        $tools = $this->tools_to_restore ?? [];
        if (!\is_array($tools)) {
            $tools = (array) $tools;
        }

        $toolsNow = [];
        $toolsLater = [];

        foreach ($tools as $tool) {
            if (\in_array($tool, $deferredTools, true)) {
                $toolsLater[] = $tool;
            } else {
                $toolsNow[] = $tool;
            }
        }

        $this->dlog('Tool restore order resolved', [
            'tools_now' => $toolsNow,
            'tools_later' => $toolsLater,
        ]);

        // Local helper to call restore methods with the correct argument count
        $callRestore = function (string $tool) use ($session_id, $respect_base_content, $destination_course_code): void {
            $fn = 'restore_'.$tool;
            if (!method_exists($this, $fn)) {
                $this->dlog('Restore method not found for tool (skipping)', ['tool' => $tool, 'method' => $fn]);

                return;
            }

            $this->dlog('Starting tool restore', ['tool' => $tool, 'method' => $fn]);

            try {
                // call with the number of params the method actually accepts
                $args = [$session_id, $respect_base_content, $destination_course_code];
                $ref = new ReflectionMethod($this, $fn);
                $argc = $ref->getNumberOfParameters();
                $callArgs = \array_slice($args, 0, $argc);

                $this->dlog('Calling restore method', [
                    'tool' => $tool,
                    'method' => $fn,
                    'argc' => $argc,
                    'args' => $callArgs,
                ]);

                $this->{$fn}(...$callArgs);
            } catch (Throwable $e) {
                // Logged even without debug: the restore carries on with the next tool and the import
                // still reports success, so this line is the only trace of the content that was lost.
                error_log('COURSE_RESTORE: Tool restore failed with exception '.json_encode([
                    'tool' => $tool,
                    'method' => $fn,
                    'error' => $e->getMessage(),
                    'at' => $e->getFile().':'.$e->getLine(),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $this->failedTools[] = $tool;
                $this->resetDoctrineIfClosed();
                if ('learnpath_category' === $tool && $this->course->has_resources(RESOURCE_LEARNPATH_CATEGORY)) {
                    throw $e;
                }
            }

            $this->dlog('Finished tool restore', ['tool' => $tool, 'method' => $fn]);
        };

        // Restore tools (except deferred ones)
        foreach ($toolsNow as $tool) {
            $callRestore((string) $tool);
        }

        // Restore deferred tools LAST (gradebook)
        foreach ($toolsLater as $tool) {
            $this->dlog('Starting deferred tool restore (must run last)', ['tool' => (string) $tool]);
            $callRestore((string) $tool);
            $this->dlog('Finished deferred tool restore', ['tool' => (string) $tool]);
        }

        // Optionally restore safe course settings
        if ($update_course_settings) {
            $this->dlog('Restoring course settings');
            $this->restore_course_settings($destination_course_code);
        }

        $this->dlog('Restore() finished', [
            'destination_course_id' => $this->destination_course_id,
        ]);

        return null;
    }

    /**
     * Restore course-level metadata and per-course settings when explicitly requested.
     */
    public function restore_course_settings(string $destination_course_code = ''): void
    {
        $this->dlog('restore_course_settings() called');

        $courseEntity = null;

        if ('' !== $destination_course_code) {
            $courseEntity = Container::getCourseRepository()->findOneByCode($destination_course_code);
        } else {
            $courseEntity = $this->destinationCourse();
        }

        if (!$courseEntity) {
            $this->dlog('No destination course entity found, skipping settings restore');

            return;
        }

        $src = $this->course->info ?? [];

        if (!empty($src['language'])) {
            $language = Container::getEntityManager()->getRepository(Language::class)->findOneBy([
                'isocode' => (string) $src['language'],
            ]);
            if ($language instanceof Language) {
                $courseEntity->setCourseLanguageEntity($language);
            } else {
                $this->dlog('Unknown source course language, keeping destination language: '.(string) $src['language']);
            }
        }
        if (isset($src['visibility']) && '' !== $src['visibility']) {
            $courseEntity->setVisibility((int) $src['visibility']);
        }
        if (\array_key_exists('department_name', $src)) {
            $courseEntity->setDepartmentName((string) $src['department_name']);
        }
        if (\array_key_exists('department_url', $src)) {
            $courseEntity->setDepartmentUrl((string) $src['department_url']);
        }
        if (!empty($src['category_id'])) {
            $catRepo = Container::getCourseCategoryRepository();
            $cat = $catRepo?->find((int) $src['category_id']);
            if ($cat) {
                $courseEntity->setCategories(new ArrayCollection([$cat]));
            }
        }
        if (\array_key_exists('subscribe_allowed', $src)) {
            $courseEntity->setSubscribe((bool) $src['subscribe_allowed']);
        }
        if (\array_key_exists('unsubscribe', $src)) {
            $courseEntity->setUnsubscribe((bool) $src['unsubscribe']);
        }

        $em = Container::getEntityManager();
        $em->persist($courseEntity);
        $restoredRows = $this->restoreCourseSettingRows($courseEntity, $em);
        $em->flush();

        $this->dlog('Course settings restored', ['course_setting_rows' => $restoredRows]);
    }

    private function restoreCourseSettingRows(CourseEntity $courseEntity, EntityManagerInterface $em): int
    {
        $bag = $this->course->resources['course_settings'] ?? null;
        if (!\is_array($bag) || empty($bag)) {
            return 0;
        }

        $repo = $em->getRepository(CCourseSetting::class);
        $restored = 0;

        foreach ($bag as $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }

            $raw = isset($wrap->obj) && \is_object($wrap->obj) ? $wrap->obj : $wrap;
            $variable = trim((string) ($raw->variable ?? ''));
            if ('' === $variable || !preg_match('/^[A-Za-z0-9_.:-]{1,255}$/D', $variable)) {
                continue;
            }

            $value = $raw->value ?? null;
            if (null !== $value && !\is_scalar($value)) {
                continue;
            }
            $value = null === $value ? '' : $this->truncateCourseSettingValue((string) $value);

            /** @var CCourseSetting[] $existing */
            $existing = $repo->findBy([
                'cId' => (int) $courseEntity->getId(),
                'variable' => $variable,
            ], ['iid' => 'ASC']);

            $category = $this->courseSettingMetaValue($raw, 'category');
            if ([] !== $existing) {
                foreach ($existing as $setting) {
                    if (!$setting instanceof CCourseSetting) {
                        continue;
                    }
                    $setting->setValue($value);
                    if ('' !== $category && (null === $setting->getCategory() || '' === $setting->getCategory())) {
                        $setting->setCategory($category);
                    }
                    $em->persist($setting);
                }
                $restored++;

                continue;
            }

            $setting = (new CCourseSetting())
                ->setCId((int) $courseEntity->getId())
                ->setVariable($variable)
                ->setTitle($this->courseSettingMetaValue($raw, 'title') ?: $variable)
                ->setValue($value)
            ;

            if ('' !== $category) {
                $setting->setCategory($category);
            }

            $subkey = $this->courseSettingMetaValue($raw, 'subkey');
            if ('' !== $subkey) {
                $setting->setSubkey($subkey);
            }
            $type = $this->courseSettingMetaValue($raw, 'type');
            if ('' !== $type) {
                $setting->setType($type);
            }
            $comment = $this->courseSettingMetaValue($raw, 'comment');
            if ('' !== $comment) {
                $setting->setComment($comment);
            }
            $subkeytext = $this->courseSettingMetaValue($raw, 'subkeytext');
            if ('' !== $subkeytext) {
                $setting->setSubkeytext($subkeytext);
            }

            $em->persist($setting);
            $restored++;
        }

        return $restored;
    }

    private function courseSettingMetaValue(object $raw, string $property): string
    {
        $value = $raw->{$property} ?? null;
        if (null === $value || !\is_scalar($value)) {
            return '';
        }

        $value = trim((string) $value);

        return \function_exists('mb_substr') ? mb_substr($value, 0, 255) : substr($value, 0, 255);
    }

    private function truncateCourseSettingValue(string $value): string
    {
        return \function_exists('mb_substr') ? mb_substr($value, 0, 65535) : substr($value, 0, 65535);
    }

    /**
     * Restore documents.
     *
     * @param mixed $session_id
     * @param mixed $respect_base_content
     * @param mixed $destination_course_code
     */
    public function restore_documents($session_id = 0, $respect_base_content = false, $destination_course_code = ''): void
    {
        // Avoid double-restore in the same run (LP restore calls documents again).
        if ($this->documentsRestored) {
            $this->dlog('restore_documents: already restored in this run, skipping');

            return;
        }

        // Resolve the documents bucket robustly (RESOURCE_DOCUMENT vs document(s))
        $docBucketKey = null;
        $bucketCandidates = [];

        if (\defined('RESOURCE_DOCUMENT')) {
            $bucketCandidates[] = RESOURCE_DOCUMENT;
        }
        $bucketCandidates[] = 'documents';
        $bucketCandidates[] = 'document';

        foreach ($bucketCandidates as $cand) {
            if (isset($this->course->resources[$cand]) && \is_array($this->course->resources[$cand])) {
                $docBucketKey = $cand;

                break;
            }
        }

        if (null === $docBucketKey) {
            $this->dlog('restore_documents: no document bucket found', [
                'available_keys' => \is_array($this->course->resources ?? null) ? array_keys($this->course->resources) : [],
            ]);

            return;
        }

        /** @var array $docResources */
        $docResources = &$this->course->resources[$docBucketKey];

        if (empty($docResources)) {
            $this->dlog('restore_documents: document bucket is empty', ['bucket' => $docBucketKey]);

            return;
        }

        try {
            if (method_exists($this->course, 'has_resources') && \defined('RESOURCE_DOCUMENT')) {
                if (!$this->course->has_resources(RESOURCE_DOCUMENT)) {
                    $this->dlog('restore_documents: resource map did not declare documents; restoring anyway', [
                        'bucket' => $docBucketKey,
                    ]);
                }
            }
        } catch (Throwable $e) {
            $this->dlog('restore_documents: has_resources check failed; restoring anyway', [
                'bucket' => $docBucketKey,
                'err' => $e->getMessage(),
            ]);
        }

        $courseInfo = $this->destination_course_info;
        $docRepo = Container::getDocumentRepository();
        $courseEntity = $this->destinationCourse();
        $session = $this->sessionOrCurrent((int) $session_id);
        $group = Container::getCidReqHelper()->getDoctrineGroupEntity();

        $DBG = function (string $msg, array $ctx = []): void {
            error_log('[RESTORE:DOCS] '.$msg.(empty($ctx) ? '' : ' '.json_encode($ctx)));
        };

        // Normalize group context: the documents provider treats "no group" as rl.group IS NULL.
        $normalizeGroupCtx = function ($groupEntity) {
            if ($groupEntity instanceof CGroup) {
                if (method_exists($groupEntity, 'getIid') && (int) $groupEntity->getIid() > 0) {
                    return $groupEntity;
                }

                return null;
            }

            return null;
        };

        $groupCtx = $normalizeGroupCtx($group);

        // Resolve the import root deterministically:
        $resolveImportRoot = function (): string {
            if ($this->isCopy) {
                return '';
            }

            $metaRoot = (string) ($this->course->resources['__meta']['archiver_root'] ?? '');
            if ('' !== $metaRoot && is_dir($metaRoot) && (is_file($metaRoot.'/course_info.dat') || is_dir($metaRoot.'/document'))) {
                $this->dlog('resolveImportRoot: using meta.archiver_root', ['dir' => $metaRoot]);

                return rtrim($metaRoot, '/');
            }

            $bp = (string) ($this->course->backup_path ?? '');
            if ('' !== $bp) {
                if (is_dir($bp) && (is_file($bp.'/course_info.dat') || is_dir($bp.'/document'))) {
                    $this->dlog('resolveImportRoot: using backup_path (dir)', ['dir' => $bp]);

                    return rtrim($bp, '/');
                }

                if (is_file($bp) && preg_match('/\.zip$/i', $bp)) {
                    $base = \dirname($bp);
                    $cands = glob($base.'/CourseArchiver_*', GLOB_ONLYDIR) ?: [];
                    if (empty($cands) && is_dir($base)) {
                        $tmp = array_diff(scandir($base) ?: [], ['.', '..']);
                        foreach ($tmp as $name) {
                            if (str_starts_with($name, 'CourseArchiver_') && is_dir($base.'/'.$name)) {
                                $cands[] = $base.'/'.$name;
                            }
                        }
                    }
                    usort($cands, static function ($a, $b) {
                        return (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0);
                    });
                    foreach ($cands as $dir) {
                        if (is_file($dir.'/course_info.dat') || is_dir($dir.'/document')) {
                            $this->dlog('resolveImportRoot: using sibling CourseArchiver', ['dir' => $dir]);
                            $this->course->resources['__meta']['archiver_root'] = rtrim($dir, '/');

                            return rtrim($dir, '/');
                        }
                    }
                    $this->dlog('resolveImportRoot: no sibling CourseArchiver found next to zip', ['base' => $base]);
                }
            }

            // Scan the backups folder only for a course that came from an archive (it has a backup path). A course
            // built in this very process (a copy) has none: any CourseArchiver_* folder left there by an earlier
            // import is not its source, and taking it made the copy restore no file at all.
            $scanBase = $this->getCourseBackupsBase();
            if ('' !== $bp && is_dir($scanBase)) {
                $cands = glob($scanBase.'/CourseArchiver_*', GLOB_ONLYDIR) ?: [];
                if (empty($cands)) {
                    $tmp = array_diff(scandir($scanBase) ?: [], ['.', '..']);
                    foreach ($tmp as $name) {
                        if (str_starts_with($name, 'CourseArchiver_') && is_dir($scanBase.'/'.$name)) {
                            $cands[] = $scanBase.'/'.$name;
                        }
                    }
                }
                usort($cands, static function ($a, $b) {
                    return (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0);
                });
                foreach ($cands as $dir) {
                    if (is_file($dir.'/course_info.dat') || is_dir($dir.'/document')) {
                        $this->dlog('resolveImportRoot: using scanned CourseArchiver', ['dir' => $dir, 'scanBase' => $scanBase]);
                        $this->course->resources['__meta']['archiver_root'] = rtrim($dir, '/');

                        return rtrim($dir, '/');
                    }
                }
            }

            $this->dlog('resolveImportRoot: no valid import root found, falling back to copy mode');

            return '';
        };

        // A direct copy must not use the files of a backup left on the server by an unfinished import
        $backupRoot = $this->isDirectCopy() ? '' : $resolveImportRoot();
        $copyMode = '' === $backupRoot;
        $srcRoot = $copyMode ? null : ($backupRoot.'/');

        $this->dlog('restore_documents: begin', [
            'bucket' => $docBucketKey,
            'files' => \count($docResources),
            'session' => (int) $session_id,
            'mode' => $copyMode ? 'copy' : 'import',
            'srcRoot' => $srcRoot,
        ]);

        // Ensure ResourceLink.parent is set for the current context (course+session+group null)
        $syncContextLinkParent = function (int $childDocIid, int $parentFolderDocIid) use ($docRepo, $courseEntity, $session, $groupCtx, $DBG): void {
            try {
                if ($childDocIid <= 0) {
                    return;
                }

                $em = Container::getEntityManager();

                /** @var ResourceLinkRepository $linkRepo */
                $linkRepo = $em->getRepository(ResourceLink::class);

                $child = $docRepo->find($childDocIid);
                if (!$child || null === $child->getResourceNode()) {
                    return;
                }

                $usergroup = null;
                $user = null;

                $childLink = $linkRepo->findLinkForResourceInContext($child, $courseEntity, $session, $groupCtx, $usergroup, $user);
                if (null === $childLink) {
                    return;
                }

                $parentLink = null;
                if ($parentFolderDocIid > 0) {
                    $parent = $docRepo->find($parentFolderDocIid);
                    if ($parent && null !== $parent->getResourceNode()) {
                        $parentLink = $linkRepo->findLinkForResourceInContext($parent, $courseEntity, $session, $groupCtx, $usergroup, $user);
                    }
                }

                if ($childLink->getParent() !== $parentLink) {
                    $childLink->setParent($parentLink);
                    $em->persist($childLink);
                    $em->flush();

                    $DBG('rl.parent.synced', ['iid' => $childDocIid, 'parentIid' => $parentFolderDocIid]);
                }
            } catch (Throwable $e) {
                $DBG('rl.parent.sync.failed', ['iid' => $childDocIid, 'err' => $e->getMessage()]);
            }
        };

        // Helper: returns the logical path from source CDocument (starts with "/")
        $getLogicalPathFromSource = function ($sourceId) use ($docRepo): string {
            $doc = $docRepo->find((int) $sourceId);
            if ($doc && method_exists($doc, 'getPath')) {
                $p = (string) $doc->getPath();

                return '' !== $p && '/' === $p[0] ? $p : '/'.$p;
            }

            return '';
        };

        // Hide the /learning_path folder in Documents (draft visibility on ResourceLink).
        $forceDraftVisibilityForLearningPathRoot = function (int $docIid) use ($docRepo, $courseEntity, $session, $groupCtx, $DBG): void {
            try {
                $doc = $docRepo->find($docIid);
                if (!$doc || !method_exists($doc, 'getResourceNode') || null === $doc->getResourceNode()) {
                    return;
                }

                $em = Container::getEntityManager();
                $rlRepo = $em->getRepository(ResourceLink::class);

                $link = $rlRepo->findOneBy([
                    'resourceNode' => $doc->getResourceNode(),
                    'course' => $courseEntity,
                    'session' => $session,
                    'group' => $groupCtx,
                ]);

                if ($link && method_exists($link, 'getVisibility') && method_exists($link, 'setVisibility')) {
                    if (0 !== (int) $link->getVisibility()) {
                        $link->setVisibility(0);
                        $em->flush();
                        $DBG('learning_path.hidden', ['iid' => $docIid]);
                    }
                }
            } catch (Throwable $e) {
                $DBG('learning_path.hide.failed', ['iid' => $docIid, 'err' => $e->getMessage()]);
            }
        };

        // Top-level folders we never want to import as visible Documents (even in import mode)
        $alwaysSkipTopFolders = ['t'];

        // Reserved containers that must not leak into destination when copying
        $reservedTopFolders = ['certificates', 'learnpaths'];

        // Normalize any incoming "rel"
        $normalizeRel = function (string $rel) use ($copyMode): string {
            $rel = '/'.ltrim(str_replace('\\', '/', $rel), '/');
            $rel = preg_replace('#/+#', '/', $rel) ?: $rel;

            while (preg_match('#^/document(?:/|$)#i', $rel)) {
                $rel = preg_replace('#^/document(?:/|$)#i', '/', $rel, 1) ?: $rel;
            }

            while ('/t' === strtolower($rel) || preg_match('#^/t/#i', $rel)) {
                $rel = preg_replace('#^/t(?:/|$)#i', '/', $rel, 1) ?: $rel;
            }

            if ($copyMode) {
                if (preg_match('#^/certificates/[^/]+/[^/]+(?:/(.*))?$#i', $rel, $m)) {
                    $rest = $m[1] ?? '';

                    return '' === $rest ? '/' : '/'.ltrim($rest, '/');
                }

                if (preg_match('#^/certificates/(.*)$#i', $rel, $m)) {
                    return '/'.ltrim($m[1], '/');
                }
            }

            if ($copyMode && preg_match('#^/([^/]+)/([^/]+)(?:/(.*))?$#', $rel, $m)) {
                $host = $m[1];
                $course = $m[2];
                $rest = $m[3] ?? '';

                $hostLooksLikeHostname = ('localhost' === $host) || str_contains($host, '.');
                $courseLooksLikeCode = (bool) preg_match('/^[A-Za-z0-9_\-]{3,}$/', $course);

                if ($hostLooksLikeHostname && $courseLooksLikeCode) {
                    return '' === $rest ? '/' : '/'.ltrim($rest, '/');
                }
            }

            if ($copyMode && preg_match('#^/(?:learnpaths?|lp)/[^/]+/(.*)$#i', $rel, $m)) {
                return '/'.ltrim($m[1], '/');
            }

            if ($copyMode && preg_match('#^/(?:learnpaths?|lp)/(.*)$#i', $rel, $m)) {
                return '/'.ltrim($m[1], '/');
            }

            return $rel;
        };

        // Read optional ResourceLink visibility from a document bag item (0/1/2).
        $resolveItemVisibility = static function ($item): ?int {
            if (!\is_object($item)) {
                return null;
            }
            $raw = null;
            if (isset($item->visibility) && '' !== $item->visibility && null !== $item->visibility) {
                $raw = $item->visibility;
            } elseif (isset($item->obj) && \is_object($item->obj)
                && isset($item->obj->visibility) && '' !== $item->obj->visibility && null !== $item->obj->visibility
            ) {
                $raw = $item->obj->visibility;
            }
            if (null === $raw) {
                return null;
            }
            if (\is_bool($raw)) {
                return $raw ? ResourceLink::VISIBILITY_PUBLISHED : ResourceLink::VISIBILITY_DRAFT;
            }
            $value = (int) $raw;

            return \in_array(
                $value,
                [
                    ResourceLink::VISIBILITY_DRAFT,
                    ResourceLink::VISIBILITY_PENDING,
                    ResourceLink::VISIBILITY_PUBLISHED,
                ],
                true
            ) ? $value : null;
        };

        // Ensure a folder chain exists under Documents (skipping "document" as root)
        $ensureFolder = function (string $relPath, ?int $leafVisibility = null) use ($docRepo, $courseEntity, $courseInfo, $session_id, $session, $groupCtx, $DBG, $syncContextLinkParent) {
            $rel = '/'.ltrim($relPath, '/');
            if ('/' === $rel || '' === $rel) {
                return 0;
            }

            $parts = array_values(array_filter(explode('/', trim($rel, '/'))));
            $start = 0;
            if (isset($parts[0]) && 'document' === $parts[0]) {
                $start = 1;
            }

            $accum = '';
            $parentId = 0;
            $lastIndex = \count($parts) - 1;

            for ($i = $start; $i < \count($parts); $i++) {
                $seg = $parts[$i];
                $accum = $accum.'/'.$seg;

                $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
                $title = $seg;

                $existing = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentRes->getResourceNode(),
                    $courseEntity,
                    $session,
                    $groupCtx
                );

                if ($existing) {
                    $parentId = method_exists($existing, 'getIid') ? $existing->getIid() : 0;
                    // Apply leaf visibility when restoring an existing folder that was draft.
                    if ($i === $lastIndex && null !== $leafVisibility && $parentId > 0) {
                        $this->applyDocumentResourceLinkVisibility(
                            (int) $parentId,
                            $leafVisibility,
                            $courseEntity,
                            $session,
                            $groupCtx
                        );
                    }

                    continue;
                }

                $oldParentId = $parentId;
                $visibility = ($i === $lastIndex) ? $leafVisibility : null;

                $entity = DocumentManager::addDocument(
                    ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                    $accum,
                    'folder',
                    0,
                    $title,
                    null,
                    0,
                    $visibility,
                    0,
                    (int) $session_id,
                    0,
                    false,
                    '',
                    $parentId,
                    ''
                );
                $parentId = method_exists($entity, 'getIid') ? $entity->getIid() : 0;

                if ($parentId > 0) {
                    $syncContextLinkParent((int) $parentId, (int) $oldParentId);
                }

                $DBG('ensureFolder:create', ['accum' => $accum, 'iid' => $parentId, 'visibility' => $visibility]);
            }

            return $parentId;
        };

        // Robust HTML detection. Keep it as a local callback because the document
        // restore pipeline runs in two passes (binary first, HTML second).
        $isHtmlFile = fn (string $filePath, string $nameGuess): bool => $this->isHtmlDocumentFile(
            $filePath,
            $nameGuess
        );

        // Create folders first
        $folders = [];

        foreach ($docResources as $k => $item) {
            if (FOLDER !== $item->file_type) {
                continue;
            }

            if ($copyMode && !empty($item->source_id)) {
                $rel = $getLogicalPathFromSource($item->source_id);
                if ('' === $rel) {
                    $rel = '/'.ltrim(substr($item->path, 8), '/');
                }
            } else {
                $rel = '/'.ltrim(substr($item->path, 8), '/');
            }

            $rel = $normalizeRel($rel);

            if ('/' === $rel || '' === $rel) {
                continue;
            }

            $firstSeg = strtolower((string) (explode('/', trim($rel, '/'))[0] ?? ''));
            if (\in_array($firstSeg, $alwaysSkipTopFolders, true)) {
                $this->dlog('restore_documents: skipping reserved folder', ['folder' => $firstSeg, 'rel' => $rel]);

                continue;
            }

            if ($copyMode && \in_array($firstSeg, $reservedTopFolders, true)) {
                continue;
            }

            $parts = array_values(array_filter(explode('/', $rel)));
            $accum = '';
            $parentId = 0;
            $leafVisibility = $resolveItemVisibility($item);
            $lastIndex = \count($parts) - 1;

            foreach ($parts as $i => $seg) {
                $accum .= '/'.$seg;

                if (isset($folders[$accum])) {
                    $parentId = $folders[$accum];
                    if ($i === $lastIndex && null !== $leafVisibility && $parentId > 0) {
                        $this->applyDocumentResourceLinkVisibility(
                            (int) $parentId,
                            $leafVisibility,
                            $courseEntity,
                            $session,
                            $groupCtx
                        );
                    }

                    continue;
                }

                $parentResource = $parentId ? $docRepo->find($parentId) : $courseEntity;
                $title = $seg;

                if ($i === $lastIndex && !empty($item->title)) {
                    $itemTitle = (string) $item->title;
                    if (0 === strcasecmp($itemTitle, $seg)) {
                        $title = $itemTitle;
                    }
                }

                $existing = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentResource->getResourceNode(),
                    $courseEntity,
                    $session,
                    $groupCtx
                );

                if ($existing) {
                    $iid = method_exists($existing, 'getIid') ? $existing->getIid() : 0;
                    if ($i === $lastIndex && null !== $leafVisibility && $iid > 0) {
                        $this->applyDocumentResourceLinkVisibility(
                            (int) $iid,
                            $leafVisibility,
                            $courseEntity,
                            $session,
                            $groupCtx
                        );
                    }
                } else {
                    $oldParentId = $parentId;
                    $visibility = ($i === $lastIndex) ? $leafVisibility : null;
                    $entity = DocumentManager::addDocument(
                        ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                        $accum,
                        'folder',
                        0,
                        $title,
                        null,
                        0,
                        $visibility,
                        0,
                        (int) $session_id,
                        0,
                        false,
                        '',
                        $parentId,
                        ''
                    );
                    $iid = method_exists($entity, 'getIid') ? $entity->getIid() : 0;

                    if ($iid > 0) {
                        $syncContextLinkParent((int) $iid, (int) $oldParentId);
                    }
                }

                $folders[$accum] = $iid;
                if ($i === $lastIndex) {
                    $docResources[$k]->destination_id = $iid;
                }
                $parentId = $iid;

                if ('/learning_path' === strtolower($accum)) {
                    $forceDraftVisibilityForLearningPathRoot((int) $iid);
                }
            }
        }

        //    Pass A: non-HTML files (build URL maps)
        //    Pass B: HTML files (rewrite using URL maps)
        $urlMapByRel = [];
        $urlMapByBase = [];
        // old ResourceNode UUID → new resource file URL (modern /r/document/files/{uuid}/view embeds)
        $urlMapByUuid = [];

        $addToMaps = function (string $srcRelKey, int $iid, ?string $srcUuid = null) use (
            &$urlMapByRel,
            &$urlMapByBase,
            &$urlMapByUuid,
            $docRepo
        ): void {
            if ($iid <= 0) {
                return;
            }

            $doc = $docRepo->find($iid);
            if (!$doc) {
                return;
            }

            $url = $docRepo->getResourceFileUrl($doc);
            if (!$url) {
                return;
            }

            if ('' !== $srcRelKey && !isset($urlMapByRel[$srcRelKey])) {
                $urlMapByRel[$srcRelKey] = $url;
            }

            // Also index common path variants used in HTML embeds.
            if ('' !== $srcRelKey) {
                $variants = [
                    $srcRelKey,
                    ltrim($srcRelKey, '/'),
                    'document/'.ltrim(preg_replace('#^/?document/#i', '', $srcRelKey) ?: '', '/'),
                    '/document/'.ltrim(preg_replace('#^/?document/#i', '', $srcRelKey) ?: '', '/'),
                ];
                foreach ($variants as $variant) {
                    $variant = (string) $variant;
                    if ('' === $variant) {
                        continue;
                    }
                    if (!isset($urlMapByRel[$variant])) {
                        $urlMapByRel[$variant] = $url;
                    }
                }

                $base = basename(str_replace('\\', '/', $srcRelKey));
                if ('' !== $base && (!isset($urlMapByBase[$base]) || !$urlMapByBase[$base])) {
                    $urlMapByBase[$base] = $url;
                }
            }

            $uuid = strtolower(trim((string) $srcUuid));
            if ('' !== $uuid && preg_match('/^[0-9a-f-]{16,64}$/', $uuid)) {
                $urlMapByUuid[$uuid] = $url;
            }
        };

        /**
         * Resolve the source ResourceNode UUID for a bag item (export sidecar or copy-mode source).
         */
        $resolveSourceUuid = function ($item) use ($copyMode, $docRepo): ?string {
            if (!\is_object($item)) {
                return null;
            }
            $candidates = [
                $item->resource_node_uuid ?? null,
                (isset($item->obj) && \is_object($item->obj)) ? ($item->obj->resource_node_uuid ?? null) : null,
            ];
            foreach ($candidates as $c) {
                $u = strtolower(trim((string) $c));
                if ('' !== $u && preg_match('/^[0-9a-f-]{16,64}$/', $u)) {
                    return $u;
                }
            }

            // Course copy within the same portal: read UUID from the source CDocument.
            if ($copyMode && !empty($item->source_id)) {
                try {
                    $srcDoc = $docRepo->find((int) $item->source_id);
                    if ($srcDoc instanceof CDocument && $srcDoc->getResourceNode()?->getUuid()) {
                        return strtolower((string) $srcDoc->getResourceNode()->getUuid());
                    }
                } catch (Throwable $e) {
                    // ignore
                }
            }

            return null;
        };

        $resolveSrcPath = function ($item) use ($copyMode, $srcRoot, $docRepo): ?string {
            if ($copyMode) {
                $srcDoc = null;
                if (!empty($item->source_id)) {
                    $srcDoc = $docRepo->find((int) $item->source_id);
                }
                if (!$srcDoc) {
                    return null;
                }

                return $docRepo->getAbsolutePathForDocument($srcDoc);
            }

            // Defense in depth against path traversal: $item->path comes from the
            // deserialized backup metadata, so an authenticated user importing a tampered
            // backup fully controls it. Only accept files that resolve *inside* the
            // extraction root, so a forged path such as "../../../../etc/passwd" cannot
            // read files outside the backup directory.
            $containedRealPath = static function (string $root, string $relPath): ?string {
                $rootReal = realpath(rtrim($root, '/'));
                if (false === $rootReal) {
                    return null;
                }
                $candidate = realpath($root.$relPath);
                if (false === $candidate || !is_file($candidate) || !is_readable($candidate)) {
                    return null;
                }
                $rootReal = rtrim($rootReal, '/').'/';
                if (!str_starts_with($candidate, $rootReal)) {
                    return null;
                }

                return $candidate;
            };

            $p = $containedRealPath((string) $srcRoot, (string) $item->path);
            if (null !== $p) {
                return $p;
            }

            $altRoot = rtrim((string) ($this->course->resources['__meta']['archiver_root'] ?? ''), '/').'/';
            if ($altRoot && $altRoot !== $srcRoot) {
                $p2 = $containedRealPath($altRoot, (string) $item->path);
                if (null !== $p2) {
                    return $p2;
                }
            }

            return null;
        };

        $processOne = function (int $k, $item, bool $wantHtml) use (
            $copyMode,
            $docRepo,
            $courseEntity,
            $courseInfo,
            $session,
            $groupCtx,
            $session_id,
            &$folders,
            $ensureFolder,
            $getLogicalPathFromSource,
            $normalizeRel,
            $reservedTopFolders,
            $alwaysSkipTopFolders,
            $isHtmlFile,
            &$urlMapByRel,
            &$urlMapByBase,
            &$urlMapByUuid,
            $addToMaps,
            $resolveSrcPath,
            $resolveSourceUuid,
            $DBG,
            $syncContextLinkParent,
            $resolveItemVisibility,
            &$docResources
        ): void {
            // Chamilo ZIP exports use 'document' for regular files, while the
            // resource model uses DOCUMENT ('file') or 'html'. Accept both formats.
            $fileType = 'document' === $item->file_type ? DOCUMENT : $item->file_type;
            if (!\in_array($fileType, [DOCUMENT, 'html', 'video', 'certificate'], true)) {
                return;
            }

            $srcRelKey = (string) ($item->path ?? '');
            $srcUuid = $resolveSourceUuid($item);

            if (!empty($item->destination_id)) {
                $existing = $docRepo->find((int) $item->destination_id);
                if ($existing) {
                    $addToMaps($srcRelKey, (int) $item->destination_id, $srcUuid);

                    return;
                }
                $item->destination_id = 0;
            }

            $srcPath = $resolveSrcPath($item);
            if (!$srcPath || !is_file($srcPath) || !is_readable($srcPath)) {
                return;
            }

            $rawTitle = $item->title ?: basename((string) $item->path);
            $isHtml = $isHtmlFile($srcPath, (string) $rawTitle);

            if ($wantHtml !== $isHtml) {
                return;
            }

            if ($copyMode && !empty($item->source_id)) {
                $rel = $getLogicalPathFromSource($item->source_id);
                if ('' === $rel) {
                    $rel = '/'.ltrim(substr((string) $item->path, 8), '/');
                }
            } else {
                $rel = '/'.ltrim(substr((string) $item->path, 8), '/');
            }

            $rel = $normalizeRel($rel);

            $firstSeg = strtolower((string) (explode('/', trim($rel, '/'))[0] ?? ''));
            if (\in_array($firstSeg, $alwaysSkipTopFolders, true)) {
                return;
            }
            if ($copyMode && \in_array($firstSeg, $reservedTopFolders, true)) {
                return;
            }

            $parentRel = rtrim(\dirname($rel), '/');
            $parentId = $folders[$parentRel] ?? 0;
            if (!$parentId) {
                $parentId = $ensureFolder($parentRel);
                $folders[$parentRel] = $parentId;
            }

            $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;

            $baseTitle = (string) $rawTitle;
            $finalTitle = $baseTitle;

            $findExisting = function (string $t) use ($docRepo, $parentRes, $courseEntity, $session, $groupCtx) {
                $e = $docRepo->findCourseResourceByTitle($t, $parentRes->getResourceNode(), $courseEntity, $session, $groupCtx);

                return $e && method_exists($e, 'getIid') ? (int) $e->getIid() : null;
            };

            $existsIid = $findExisting($finalTitle);
            if ($existsIid) {
                if (\defined('FILE_SKIP') && FILE_SKIP === (int) $this->file_option) {
                    $docResources[$k]->destination_id = (int) $existsIid;
                    $addToMaps($srcRelKey, (int) $existsIid, $srcUuid);

                    return;
                }

                $pi = pathinfo($baseTitle);
                $name = $pi['filename'] ?? $baseTitle;
                $ext2 = (isset($pi['extension']) && '' !== $pi['extension']) ? '.'.$pi['extension'] : '';
                $i = 1;

                while ($findExisting($finalTitle)) {
                    $finalTitle = $name.'_'.$i.$ext2;
                    $i++;
                }
            }

            if (basename($rel) !== $finalTitle) {
                $rel = ('' === $parentRel || '/' === $parentRel)
                    ? '/'.$finalTitle
                    : $parentRel.'/'.$finalTitle;
            }

            $content = '';
            $realPath = '';

            if ($isHtml) {
                $raw = @file_get_contents($srcPath) ?: '';
                if (\defined('UTF8_CONVERT') && UTF8_CONVERT) {
                    $raw = utf8_encode($raw);
                }

                $courseDir = (string) ($courseInfo['code'] ?? '');

                $rew = ChamiloHelper::rewriteLegacyCourseUrlsWithMap(
                    $raw,
                    $courseDir,
                    $urlMapByRel,
                    $urlMapByBase,
                    $urlMapByUuid
                );

                $content = $rew['html'];

                $DBG('html.rewrite', [
                    'file' => $finalTitle,
                    'replaced' => (int) ($rew['replaced'] ?? 0),
                    'misses' => (int) ($rew['misses'] ?? 0),
                    'uuidMap' => \count($urlMapByUuid),
                ]);
            } else {
                $realPath = $srcPath;
            }

            $visibility = $resolveItemVisibility($item);

            $entity = DocumentManager::addDocument(
                ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                $rel,
                'document' === $item->file_type && $isHtml ? 'html' : $fileType,
                (int) ($item->size ?? 0),
                $finalTitle,
                $item->comment ?? '',
                0,
                $visibility,
                0,
                (int) $session_id,
                0,
                false,
                $content,
                $parentId,
                $realPath
            );

            $iid = method_exists($entity, 'getIid') ? (int) $entity->getIid() : 0;

            // ResourceFile MIME detection can still classify extensionless HTML as
            // text/plain. We already classified the source payload as HTML, so keep
            // persisted metadata aligned with the actual content.
            if ($isHtml && $entity instanceof CDocument) {
                $resourceFile = $entity->getResourceNode()?->getFirstResourceFile();
                if ($resourceFile instanceof ResourceFile) {
                    $resourceFile->setMimeType('text/html');
                    Container::getEntityManager()->persist($resourceFile);
                    Container::getEntityManager()->flush();
                }
            }

            // When addDocument returns an existing document (same title), still enforce
            // the source visibility so a re-import does not leave hidden files published.
            if ($iid > 0 && null !== $visibility) {
                $this->applyDocumentResourceLinkVisibility(
                    $iid,
                    $visibility,
                    $courseEntity,
                    $session,
                    $groupCtx
                );
            }

            $docResources[$k]->destination_id = $iid;
            $addToMaps($srcRelKey, $iid, $srcUuid);

            if ($iid > 0) {
                $syncContextLinkParent((int) $iid, (int) $parentId);
            }
        };

        // Pass A: non-HTML (images, PDFs, …) — build path + UUID URL maps first.
        foreach ($docResources as $k => $item) {
            $processOne((int) $k, $item, false);
        }

        // Pass B: HTML — rewrite embeds (legacy /courses/... and modern /r/document/files/{uuid}/...).
        foreach ($docResources as $k => $item) {
            $processOne((int) $k, $item, true);
        }

        $this->dlog('restore_documents: end', [
            'bucket' => $docBucketKey,
            'mapByRel' => \count($urlMapByRel),
            'mapByBase' => \count($urlMapByBase),
            'mapByUuid' => \count($urlMapByUuid),
        ]);

        $this->documentsRestored = true;
    }

    private function isHtmlDocumentFile(string $filePath, string $nameGuess): bool
    {
        $pathExtension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $nameExtension = strtolower(pathinfo($nameGuess, PATHINFO_EXTENSION));

        if (\in_array($pathExtension, ['html', 'htm'], true) || \in_array($nameExtension, ['html', 'htm'], true)) {
            return true;
        }

        // Check the real payload before searching for HTML tags. Compressed binary
        // formats can contain byte sequences such as "<p" by chance; scanning those
        // bytes as text can incorrectly classify images as HTML.
        if (\function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi) {
                $mimeType = (string) (@finfo_file($fi, $filePath) ?: '');
                finfo_close($fi);

                if (str_starts_with($mimeType, 'text/html')) {
                    return true;
                }

                if (
                    '' !== $mimeType
                    && !str_starts_with($mimeType, 'text/')
                    && !\in_array($mimeType, ['application/xhtml+xml', 'application/xml'], true)
                ) {
                    return false;
                }
            }
        }

        // Inspect enough of text-like payloads to classify extensionless Chamilo
        // documents. Some HTML pages contain a large preamble, so a 2 KiB sample
        // is not sufficient and finfo can legitimately report text/plain.
        $peek = (string) @file_get_contents($filePath, false, null, 0, 65536);
        if ('' === $peek) {
            return false;
        }

        $normalized = ltrim($peek, "\xEF\xBB\xBF \t\r\n");
        $lower = strtolower($normalized);
        if (str_contains($lower, '<html') || str_contains($lower, '<!doctype html')) {
            return true;
        }

        return 1 === preg_match(
            '/<\s*\/?\s*(?:body|div|p|span|section|article|header|footer|main|nav|h[1-6]|ul|ol|li|table|thead|tbody|tfoot|tr|td|th|a|img|strong|em|b|i|br|hr)\b/i',
            $normalized
        );
    }

    /**
     * Apply ResourceLink visibility for a restored document in the current context.
     *
     * Used both for newly created documents and for re-imports where addDocument
     * returns an existing entity without changing its link visibility.
     *
     * @param mixed $session
     * @param mixed $groupCtx
     */
    private function applyDocumentResourceLinkVisibility(
        int $docIid,
        int $visibility,
        CourseEntity $courseEntity,
        $session,
        $groupCtx
    ): void {
        if ($docIid <= 0) {
            return;
        }
        if (!\in_array(
            $visibility,
            [
                ResourceLink::VISIBILITY_DRAFT,
                ResourceLink::VISIBILITY_PENDING,
                ResourceLink::VISIBILITY_PUBLISHED,
            ],
            true
        )) {
            return;
        }

        try {
            $docRepo = Container::getDocumentRepository();
            $doc = $docRepo->find($docIid);
            if (!$doc instanceof CDocument || null === $doc->getResourceNode()) {
                return;
            }

            $em = Container::getEntityManager();

            /** @var ResourceLinkRepository $linkRepo */
            $linkRepo = $em->getRepository(ResourceLink::class);
            $link = $linkRepo->findLinkForResourceInContext(
                $doc,
                $courseEntity,
                $session,
                $groupCtx,
                null,
                null
            );
            if (null === $link) {
                // Fallback: first matching course(+session) link on the node.
                foreach ($doc->getResourceNode()->getResourceLinks() as $candidate) {
                    if ($candidate->getCourse()?->getId() !== $courseEntity->getId()) {
                        continue;
                    }
                    $candSessionId = $candidate->getSession()?->getId();
                    $wantSessionId = \is_object($session) && method_exists($session, 'getId')
                        ? $session->getId()
                        : null;
                    if ($candSessionId !== $wantSessionId && !(null === $candSessionId && null === $wantSessionId)) {
                        continue;
                    }
                    $link = $candidate;

                    break;
                }
            }

            if (null === $link) {
                return;
            }
            if ((int) $link->getVisibility() === $visibility) {
                return;
            }
            $link->setVisibility($visibility);
            $em->persist($link);
            $em->flush();
        } catch (Throwable $e) {
            $this->dlog('applyDocumentResourceLinkVisibility failed', [
                'iid' => $docIid,
                'visibility' => $visibility,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Restore forum categories in the destination course.
     *
     * @param mixed $session_id
     * @param mixed $respect_base_content
     * @param mixed $destination_course_code
     */
    public function restore_forum_category($session_id = 0, $respect_base_content = false, $destination_course_code = ''): void
    {
        $bucketKeys = ['Forum_Category', 'forum_category', 'ForumCategory', 'FORUM_CATEGORY'];

        // Resolve the real bucket key (so we write destination_id back consistently).
        $bucketKey = null;
        foreach ($bucketKeys as $k) {
            if (isset($this->course->resources[$k]) && \is_array($this->course->resources[$k])) {
                $bucketKey = $k;

                break;
            }
        }

        $bag = $bucketKey ? ($this->course->resources[$bucketKey] ?? []) : [];
        if (empty($bag)) {
            $this->dlog('restore_forum_category: empty bag');

            return;
        }

        $em = Container::getEntityManager();
        $catRepo = Container::getForumCategoryRepository();

        /** @var CourseEntity|null $courseEntity */
        $courseEntity = $this->destinationCourse();
        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_forum_category: missing destination course entity', [
                'course_id' => (int) $this->destination_course_id,
            ]);

            return;
        }

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $session_id ? Container::getSessionRepository()->find((int) $session_id) : null;

        $resolvedSid = (int) ($sessionEntity?->getId() ?? 0);

        $this->dlog('restore_forum_category: begin', [
            'count' => \count($bag),
            'session_arg' => (int) $session_id,
            'resolved_sid' => $resolvedSid,
            'bucket' => (string) $bucketKey,
            'respect_base_content' => (bool) $respect_base_content,
            'policy' => (int) ($this->file_option ?? -1),
        ]);

        $findExistingCategory = function (string $title, ?SessionEntity $sess) use ($catRepo, $courseEntity): ?CForumCategory {
            $qb = $catRepo->createQueryBuilder('c')
                ->innerJoin('c.resourceNode', 'n')
                ->innerJoin('n.resourceLinks', 'l')
                ->andWhere('l.course = :course')->setParameter('course', $courseEntity)
                ->andWhere('c.title = :title')->setParameter('title', $title)
                ->setMaxResults(1)
            ;

            if ($sess) {
                $qb->andWhere('l.session = :session')->setParameter('session', $sess);
            } else {
                $qb->andWhere('l.session IS NULL');
            }

            return $qb->getQuery()->getOneOrNullResult();
        };

        $isTitleTaken = function (string $title, ?SessionEntity $sess) use ($findExistingCategory): bool {
            return (bool) $findExistingCategory($title, $sess);
        };

        foreach ($bag as $srcCatId => $res) {
            if (!\is_object($res)) {
                continue;
            }

            if ((int) ($res->destination_id ?? 0) > 0) {
                continue;
            }

            $obj = \is_object($res->obj ?? null) ? $res->obj : (object) [];

            $title = trim((string) ($obj->cat_title ?? $obj->title ?? ''));
            if ('' === $title) {
                $title = 'Forum category #'.(int) $srcCatId;
            }

            $comment = (string) ($obj->cat_comment ?? $obj->description ?? '');
            $comment = $this->rewriteHtmlForCourse($comment, (int) $session_id, '[forums.cat]');
            $existing = $findExistingCategory($title, $sessionEntity);

            if (!$existing && $respect_base_content && $sessionEntity) {
                $existing = $findExistingCategory($title, null);
            }

            if ($existing) {
                $destIid = (int) $existing->getIid();

                if (FILE_SKIP === (int) ($this->file_option ?? FILE_RENAME)) {
                    $this->course->resources[$bucketKey][$srcCatId] ??= new stdClass();
                    $this->course->resources[$bucketKey][$srcCatId]->destination_id = $destIid;
                    $res->destination_id = $destIid;

                    $this->dlog('restore_forum_category: exists -> skip', [
                        'src_cat_id' => (int) $srcCatId,
                        'dst_cat_iid' => $destIid,
                        'title' => $title,
                        'resolved_sid' => $resolvedSid,
                    ]);

                    continue;
                }

                if (FILE_OVERWRITE === (int) ($this->file_option ?? FILE_RENAME)) {
                    $existing->setCatComment($comment);
                    $em->flush();

                    $this->course->resources[$bucketKey][$srcCatId] ??= new stdClass();
                    $this->course->resources[$bucketKey][$srcCatId]->destination_id = $destIid;
                    $res->destination_id = $destIid;

                    $this->dlog('restore_forum_category: exists -> updated (overwrite)', [
                        'src_cat_id' => (int) $srcCatId,
                        'dst_cat_iid' => $destIid,
                        'title' => $title,
                        'resolved_sid' => $resolvedSid,
                    ]);

                    continue;
                }

                $base = $title;
                $i = 1;
                $try = $base.' ('.$i.')';
                while ($isTitleTaken($try, $sessionEntity)) {
                    $i++;
                    $try = $base.' ('.$i.')';
                }
                $title = $try;
            }

            $cat = new CForumCategory();
            $cat->setTitle($title);
            $cat->setCatComment($comment);
            $cat->setParent($courseEntity);
            $cat->addCourseLink($courseEntity, $sessionEntity);

            $catRepo->create($cat);
            $em->flush();

            $destIid = (int) ($cat->getIid() ?? 0);

            $this->course->resources[$bucketKey][$srcCatId] ??= new stdClass();
            $this->course->resources[$bucketKey][$srcCatId]->destination_id = $destIid;
            $res->destination_id = $destIid;

            $this->dlog('restore_forum_category: created', [
                'src_cat_id' => (int) $srcCatId,
                'dst_cat_iid' => $destIid,
                'title' => $title,
                'resolved_sid' => $resolvedSid,
            ]);
        }

        $this->dlog('restore_forum_category: done', [
            'count' => \count($bag),
            'resolved_sid' => $resolvedSid,
        ]);
    }

    /**
     * Restore forums and their topics/posts.
     */
    public function restore_forums(int $sessionId = 0): void
    {
        $forumBucketKeys = ['forum', 'Forum', 'Forum_Forum', 'FORUM'];

        // Resolve bucket key for forums (so we write destination_id back consistently).
        $forumBucketKey = null;
        foreach ($forumBucketKeys as $k) {
            if (isset($this->course->resources[$k]) && \is_array($this->course->resources[$k])) {
                $forumBucketKey = $k;

                break;
            }
        }

        $forumsBag = $forumBucketKey ? ($this->course->resources[$forumBucketKey] ?? []) : [];
        if (empty($forumsBag)) {
            $this->dlog('restore_forums: empty forums bag');

            return;
        }

        $topicsBag = $this->getBag(['thread', 'Forum_Topic', 'forum_topic', 'FORUM_TOPIC']);
        $postsBag = $this->getBag(['post', 'Forum_Post', 'forum_post', 'FORUM_POST']);

        // Index threads by source forum_id (one pass).
        $threadsByForum = [];
        foreach ($topicsBag as $srcThreadId => $topicRes) {
            if (!\is_object($topicRes) || !\is_object($topicRes->obj)) {
                continue;
            }
            $fid = (int) ($topicRes->obj->forum_id ?? 0);
            if ($fid > 0) {
                $threadsByForum[$fid][] = (int) $srcThreadId;
            }
        }

        // Index posts by source thread_id (one pass).
        $postsByThread = [];
        foreach ($postsBag as $srcPostId => $postRes) {
            if (!\is_object($postRes) || !\is_object($postRes->obj)) {
                continue;
            }
            $tid = (int) ($postRes->obj->thread_id ?? 0);
            if ($tid > 0) {
                $postsByThread[$tid][] = (int) $srcPostId;
            }
        }

        $em = Container::getEntityManager();
        $catRepo = Container::getForumCategoryRepository();
        $forumRepo = Container::getForumRepository();

        /** @var CourseEntity|null $courseEntity */
        $courseEntity = $this->destinationCourse();
        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_forums: missing destination course entity', [
                'course_id' => (int) $this->destination_course_id,
            ]);

            return;
        }

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;
        $resolvedSid = (int) ($sessionEntity?->getId() ?? 0);

        // Build category map from the forum-category bucket (source cat iid => destination cat iid).
        $catBucketKeys = ['Forum_Category', 'forum_category', 'ForumCategory', 'FORUM_CATEGORY'];
        $catBucketKey = null;
        foreach ($catBucketKeys as $k) {
            if (isset($this->course->resources[$k]) && \is_array($this->course->resources[$k])) {
                $catBucketKey = $k;

                break;
            }
        }

        $catBag = $catBucketKey ? ($this->course->resources[$catBucketKey] ?? []) : [];
        $catMap = [];
        foreach ($catBag as $srcCatId => $res) {
            $dst = (int) ($res->destination_id ?? 0);
            if ($dst > 0) {
                $catMap[(int) $srcCatId] = $dst;
            }
        }

        $this->dlog('restore_forums: begin', [
            'forums' => \count($forumsBag),
            'session_arg' => (int) $sessionId,
            'resolved_sid' => $resolvedSid,
            'forum_bucket' => (string) $forumBucketKey,
            'cat_map_count' => \count($catMap),
            'policy' => (int) ($this->file_option ?? -1),
        ]);

        $findExistingForum = function (CForumCategory $category, string $title) use ($forumRepo, $courseEntity, $sessionEntity): ?CForum {
            $qb = $forumRepo->createQueryBuilder('f')
                ->innerJoin('f.resourceNode', 'n')
                ->innerJoin('n.resourceLinks', 'l')
                ->andWhere('l.course = :course')->setParameter('course', $courseEntity)
                ->andWhere('f.forumCategory = :cat')->setParameter('cat', $category)
                ->andWhere('f.title = :title')->setParameter('title', $title)
                ->setMaxResults(1)
            ;

            if ($sessionEntity) {
                $qb->andWhere('l.session = :session')->setParameter('session', $sessionEntity);
            } else {
                $qb->andWhere('l.session IS NULL');
            }

            return $qb->getQuery()->getOneOrNullResult();
        };

        $ensureDefaultCategory = function () use ($catRepo, $em, $courseEntity, $sessionEntity): CForumCategory {
            // Reuse "General" if it already exists in this (course, session) scope.
            $qb = $catRepo->createQueryBuilder('c')
                ->innerJoin('c.resourceNode', 'n')
                ->innerJoin('n.resourceLinks', 'l')
                ->andWhere('l.course = :course')->setParameter('course', $courseEntity)
                ->andWhere('c.title = :title')->setParameter('title', 'General')
                ->setMaxResults(1)
            ;

            if ($sessionEntity) {
                $qb->andWhere('l.session = :session')->setParameter('session', $sessionEntity);
            } else {
                $qb->andWhere('l.session IS NULL');
            }

            $existing = $qb->getQuery()->getOneOrNullResult();
            if ($existing instanceof CForumCategory) {
                return $existing;
            }

            $cat = new CForumCategory();
            $cat->setTitle('General');
            $cat->setCatComment('');
            $cat->setParent($courseEntity);
            $cat->addCourseLink($courseEntity, $sessionEntity);

            $catRepo->create($cat);
            $em->flush();

            return $cat;
        };

        foreach ($forumsBag as $srcForumId => $forumRes) {
            if (!\is_object($forumRes) || !\is_object($forumRes->obj)) {
                continue;
            }

            if ((int) ($forumRes->destination_id ?? 0) > 0) {
                continue;
            }

            $p = (array) $forumRes->obj;

            // Resolve destination category.
            $dstCategory = null;
            $srcCatId = (int) ($p['forum_category'] ?? 0);

            if ($srcCatId > 0 && isset($catMap[$srcCatId])) {
                $dstCategory = $catRepo->find((int) $catMap[$srcCatId]);
            }

            if (!$dstCategory instanceof CForumCategory) {
                $dstCategory = $ensureDefaultCategory();
            }

            $title = trim((string) ($p['forum_title'] ?? ''));
            if ('' === $title) {
                $title = 'Forum #'.(int) $srcForumId;
            }

            $forumComment = (string) ($p['forum_comment'] ?? '');
            $forumComment = $this->rewriteHtmlForCourse($forumComment, (int) $sessionId, '[forums.forum]');

            // Duplicate policy: match by (course+session link) + category + title
            $existingForum = $findExistingForum($dstCategory, $title);
            if ($existingForum) {
                $dstForumIid = (int) $existingForum->getIid();

                $policy = (int) ($this->file_option ?? FILE_RENAME);

                if (FILE_SKIP === $policy) {
                    $this->course->resources[$forumBucketKey][$srcForumId] ??= new stdClass();
                    $this->course->resources[$forumBucketKey][$srcForumId]->destination_id = $dstForumIid;
                    $forumRes->destination_id = $dstForumIid;

                    $this->dlog('restore_forums: exists -> skip', [
                        'src_forum_id' => (int) $srcForumId,
                        'dst_forum_iid' => $dstForumIid,
                        'title' => $title,
                        'resolved_sid' => $resolvedSid,
                    ]);

                    continue;
                }

                if (FILE_OVERWRITE === $policy) {
                    // Safe overwrite: update forum fields, avoid duplicating threads/posts.
                    $existingForum->setForumComment($forumComment);
                    $existingForum->setAllowAnonymous((int) ($p['allow_anonymous'] ?? 0));
                    $existingForum->setAllowEdit((int) ($p['allow_edit'] ?? 0));
                    $existingForum->setQuestionAnswer((bool) ($p['question_answer'] ?? $existingForum->isQuestionAnswer()));
                    $existingForum->setApprovalDirectPost((string) ($p['approval_direct_post'] ?? '0'));
                    $existingForum->setAllowAttachments((int) ($p['allow_attachments'] ?? 1));
                    $existingForum->setAllowNewThreads((int) ($p['allow_new_threads'] ?? 1));
                    $existingForum->setDefaultView((string) ($p['default_view'] ?? 'flat'));
                    $existingForum->setForumOfGroup('0');
                    $existingForum->setForumGroupPublicPrivate('public');
                    $existingForum->setModerated((bool) ($p['moderated'] ?? false));
                    $existingForum->setStartTime($this->toUtcDateTimeOrNull($p['start_time'] ?? null));
                    $existingForum->setEndTime($this->toUtcDateTimeOrNull($p['end_time'] ?? null));

                    $em->flush();

                    $this->course->resources[$forumBucketKey][$srcForumId] ??= new stdClass();
                    $this->course->resources[$forumBucketKey][$srcForumId]->destination_id = $dstForumIid;
                    $forumRes->destination_id = $dstForumIid;

                    $this->dlog('restore_forums: exists -> updated (overwrite)', [
                        'src_forum_id' => (int) $srcForumId,
                        'dst_forum_iid' => $dstForumIid,
                        'title' => $title,
                        'resolved_sid' => $resolvedSid,
                    ]);

                    continue;
                }

                // FILE_RENAME: generate a unique title within same scope+category
                $base = $title;
                $i = 1;
                $try = $base.' ('.$i.')';
                while ($findExistingForum($dstCategory, $try)) {
                    $i++;
                    $try = $base.' ('.$i.')';
                }
                $title = $try;
            }

            $forum = new CForum();
            $forum->setTitle($title);
            $forum->setForumComment($forumComment);
            $forum->setForumCategory($dstCategory);
            $forum->setAllowAnonymous((int) ($p['allow_anonymous'] ?? 0));
            $forum->setAllowEdit((int) ($p['allow_edit'] ?? 0));
            $forum->setQuestionAnswer((bool) ($p['question_answer'] ?? false));
            $forum->setApprovalDirectPost((string) ($p['approval_direct_post'] ?? '0'));
            $forum->setAllowAttachments((int) ($p['allow_attachments'] ?? 1));
            $forum->setAllowNewThreads((int) ($p['allow_new_threads'] ?? 1));
            $forum->setDefaultView((string) ($p['default_view'] ?? 'flat'));
            $forum->setForumOfGroup('0');
            $forum->setForumGroupPublicPrivate('public');
            $forum->setModerated((bool) ($p['moderated'] ?? false));
            $forum->setLocked((int) ($p['locked'] ?? 0));
            $forum->setStartTime($this->toUtcDateTimeOrNull($p['start_time'] ?? null));
            $forum->setEndTime($this->toUtcDateTimeOrNull($p['end_time'] ?? null));
            $forum->setParent($dstCategory);

            $forum->addCourseLink($courseEntity, $sessionEntity);

            $forumRepo->create($forum);
            $em->flush();

            $dstForumIid = (int) ($forum->getIid() ?? 0);

            $this->course->resources[$forumBucketKey][$srcForumId] ??= new stdClass();
            $this->course->resources[$forumBucketKey][$srcForumId]->destination_id = $dstForumIid;
            $forumRes->destination_id = $dstForumIid;

            $this->dlog('restore_forums: created forum', [
                'src_forum_id' => (int) $srcForumId,
                'dst_forum_iid' => $dstForumIid,
                'dst_cat_iid' => (int) $dstCategory->getIid(),
                'title' => $title,
                'resolved_sid' => $resolvedSid,
            ]);

            // Restore topics/posts
            foreach (($threadsByForum[(int) $srcForumId] ?? []) as $srcThreadId) {
                $this->restore_topic(
                    (int) $srcThreadId,
                    $dstForumIid,
                    (int) $sessionId,
                    $postsByThread[$srcThreadId] ?? null
                );
            }
        }

        $this->dlog('restore_forums: done', [
            'forums' => \count($forumsBag),
            'resolved_sid' => $resolvedSid,
        ]);
    }

    /**
     * Restore a forum topic (thread).
     */
    public function restore_topic(int $srcThreadId, int $dstForumId, int $sessionId = 0, ?array $srcPostIds = null): ?int
    {
        $topicsBag = $this->getBag(['thread', 'Forum_Topic', 'forum_topic', 'FORUM_TOPIC']);
        $topicRes = $topicsBag[$srcThreadId] ?? null;
        if (!$topicRes || !\is_object($topicRes->obj)) {
            $this->dlog('restore_topic: missing topic object', ['src_thread_id' => $srcThreadId]);

            return null;
        }

        $em = Container::getEntityManager();
        $forumRepo = Container::getForumRepository();
        $threadRepo = Container::getForumThreadRepository();
        $postRepo = Container::getForumPostRepository();

        $course = $this->destinationCourse();
        $session = $this->sessionOrCurrent((int) $sessionId);

        // Fallback poster user (consistent with your current approach)
        $user = $this->userOrCurrent((int) $this->first_teacher_id);

        /** @var CForum|null $forum */
        $forum = $forumRepo->find($dstForumId);
        if (!$forum) {
            $this->dlog('restore_topic: destination forum not found', ['dst_forum_id' => $dstForumId]);

            return null;
        }

        $p = (array) $topicRes->obj;

        $threadDate = $this->toUtcDateTime($p['thread_date'] ?? null) ?: new DateTime('now', new DateTimeZone('UTC'));

        $thread = (new CForumThread())
            ->setTitle((string) ($p['thread_title'] ?? "Thread #$srcThreadId"))
            ->setForum($forum)
            ->setUser($user)
            ->setThreadDate($threadDate)
            ->setThreadSticky((bool) ($p['thread_sticky'] ?? false))
            ->setThreadTitleQualify((string) ($p['thread_title_qualify'] ?? ''))
            ->setThreadQualifyMax((float) ($p['thread_qualify_max'] ?? 0))
            ->setThreadWeight((float) ($p['thread_weight'] ?? 0))
            ->setThreadPeerQualify((bool) ($p['thread_peer_qualify'] ?? false))
            ->setLocked((int) ($p['locked'] ?? 0))
            ->setParent($forum)
            ->addCourseLink($course, $session)
        ;

        $closeDate = $this->toUtcDateTimeOrNull($p['thread_close_date'] ?? null);
        if (null !== $closeDate) {
            $thread->setThreadCloseDate($closeDate);
        }

        $threadRepo->create($thread);
        $em->flush();

        $dstThreadIid = (int) $thread->getIid();

        $this->course->resources['thread'][$srcThreadId] ??= new stdClass();
        $this->course->resources['thread'][$srcThreadId]->destination_id = $dstThreadIid;

        $this->dlog('restore_topic: created', [
            'src_thread_id' => $srcThreadId,
            'dst_thread_iid' => $dstThreadIid,
            'dst_forum_iid' => (int) $forum->getIid(),
        ]);

        // Restore posts
        $postsBag = $this->getBag(['post', 'Forum_Post', 'forum_post', 'FORUM_POST']);
        if (null === $srcPostIds) {
            // Fallback scan (only if caller didn't pass indexed post IDs)
            $srcPostIds = [];
            foreach ($postsBag as $srcPostId => $postRes) {
                if (!\is_object($postRes) || !\is_object($postRes->obj)) {
                    continue;
                }
                if ((int) ($postRes->obj->thread_id ?? 0) === $srcThreadId) {
                    $srcPostIds[] = (int) $srcPostId;
                }
            }
        }

        // Sort by post_date then id (stable)
        usort($srcPostIds, function (int $a, int $b) use ($postsBag): int {
            $pa = \is_object($postsBag[$a]->obj ?? null) ? (array) $postsBag[$a]->obj : [];
            $pb = \is_object($postsBag[$b]->obj ?? null) ? (array) $postsBag[$b]->obj : [];
            $da = (string) ($pa['post_date'] ?? '');
            $db = (string) ($pb['post_date'] ?? '');
            if ($da === $db) {
                return $a <=> $b;
            }

            return strcmp($da, $db);
        });

        foreach ($srcPostIds as $srcPostId) {
            $this->restore_post($srcPostId, $dstThreadIid, $dstForumId, $sessionId);
        }

        // Second pass: ensure parents are linked even if order was weird
        foreach ($srcPostIds as $srcPostId) {
            $postRes = $postsBag[$srcPostId] ?? null;
            if (!$postRes || !\is_object($postRes->obj)) {
                continue;
            }

            $pp = (array) $postRes->obj;
            $srcParentId = (int) ($pp['post_parent_id'] ?? 0);
            if ($srcParentId <= 0) {
                continue;
            }

            $dstChildId = (int) ($this->course->resources['post'][$srcPostId]->destination_id ?? 0);
            $dstParentId = (int) ($this->course->resources['post'][$srcParentId]->destination_id ?? 0);

            if ($dstChildId > 0 && $dstParentId > 0) {
                $child = $postRepo->find($dstChildId);
                $parent = $postRepo->find($dstParentId);
                if ($child && $parent) {
                    $child->setPostParent($parent);
                    $em->persist($child);
                }
            }
        }
        $em->flush();

        // Update thread last post
        $last = $postRepo->findOneBy(['thread' => $thread], ['postDate' => 'DESC']);
        if ($last) {
            $thread->setThreadLastPost($last);
            $em->persist($thread);
            $em->flush();
        }

        return $dstThreadIid;
    }

    /**
     * Restore a forum post.
     */
    public function restore_post(int $srcPostId, int $dstThreadId, int $dstForumId, int $sessionId = 0): ?int
    {
        $postsBag = $this->getBag(['post', 'Forum_Post', 'forum_post', 'FORUM_POST']);
        $postRes = $postsBag[$srcPostId] ?? null;
        if (!$postRes || !\is_object($postRes->obj)) {
            $this->dlog('restore_post: missing post object', ['src_post_id' => $srcPostId]);

            return null;
        }

        $em = Container::getEntityManager();
        $forumRepo = Container::getForumRepository();
        $threadRepo = Container::getForumThreadRepository();
        $postRepo = Container::getForumPostRepository();

        $course = $this->destinationCourse();
        $session = $this->sessionOrCurrent((int) $sessionId);

        // Fallback poster user (consistent with current approach)
        $user = $this->userOrCurrent((int) $this->first_teacher_id);

        $thread = $threadRepo->find($dstThreadId);
        $forum = $forumRepo->find($dstForumId);
        if (!$thread || !$forum) {
            $this->dlog('restore_post: destination thread/forum not found', [
                'dst_thread_id' => $dstThreadId,
                'dst_forum_id' => $dstForumId,
            ]);

            return null;
        }

        $p = (array) $postRes->obj;

        $postText = (string) ($p['post_text'] ?? '');
        $postText = $this->rewriteHtmlForCourse($postText, (int) $sessionId, '[forums.post]');

        $postDate = $this->toUtcDateTime($p['post_date'] ?? null) ?: new DateTime('now', new DateTimeZone('UTC'));

        $status = (int) ($p['status'] ?? CForumPost::STATUS_VALIDATED);
        if (!\in_array($status, [CForumPost::STATUS_VALIDATED, CForumPost::STATUS_WAITING_MODERATION, CForumPost::STATUS_REJECTED], true)) {
            $status = CForumPost::STATUS_VALIDATED;
        }

        $visible = (bool) ($p['visible'] ?? true);

        $post = (new CForumPost())
            ->setTitle((string) ($p['post_title'] ?? "Post #$srcPostId"))
            ->setPostText($postText)
            ->setThread($thread)
            ->setForum($forum)
            ->setUser($user)
            ->setPostDate($postDate)
            ->setPostNotification((bool) ($p['post_notification'] ?? false))
            ->setVisible($visible)
            ->setStatus($status)
            ->setParent($thread)
            ->addCourseLink($course, $session)
        ;

        $postRepo->create($post);
        $em->flush();

        $this->course->resources['post'][$srcPostId] ??= new stdClass();
        $this->course->resources['post'][$srcPostId]->destination_id = (int) $post->getIid();
        $this->dlog('restore_post: created', [
            'src_post_id' => (int) $srcPostId,
            'dst_post_iid' => (int) $post->getIid(),
            'dst_thread_id' => (int) $thread->getIid(),
            'dst_forum_id' => (int) $forum->getIid(),
            'visible' => (int) $visible,
            'status' => (int) $status,
        ]);

        return (int) $post->getIid();
    }

    /**
     * Restore a link category.
     *
     * @param mixed $id
     * @param mixed $sessionId
     */
    public function restore_link_category($id, $sessionId = 0): int
    {
        $sessionId = (int) $sessionId;
        $policy = $this->normalizeFilePolicy($this->file_option ?? null);

        if (0 === (int) $id) {
            $this->dlog('restore_link_category: source category id=0 (no category), returning 0', []);

            return 0;
        }

        $resources = $this->course->resources ?? [];

        // Resolve the actual bucket key present in this backup
        $candidateKeys = ['link_category', 'Link_Category'];
        if (\defined('RESOURCE_LINKCATEGORY') && RESOURCE_LINKCATEGORY) {
            $candidateKeys[] = (string) RESOURCE_LINKCATEGORY;
        }

        $catKey = null;
        foreach ($candidateKeys as $k) {
            if (isset($resources[$k]) && \is_array($resources[$k])) {
                $catKey = $k;

                break;
            }
        }

        if (null === $catKey) {
            $this->dlog('restore_link_category: no category bucket found in course->resources', []);

            return 0;
        }

        $bucket = $resources[$catKey];

        // Build indexes to locate wrapper reliably
        $byIntKey = [];
        foreach ($bucket as $k => $wrap) {
            $ik = is_numeric($k) ? (int) $k : 0;
            if ($ik > 0) {
                $byIntKey[$ik] = $wrap;
            }
        }

        $bySourceId = [];
        foreach ($bucket as $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }
            $sid = isset($wrap->source_id) ? (int) $wrap->source_id : 0;
            if ($sid > 0) {
                $bySourceId[$sid] = $wrap;
            }
        }

        $byObjId = [];
        foreach ($bucket as $wrap) {
            if (\is_object($wrap) && isset($wrap->obj) && \is_object($wrap->obj)) {
                $oid = isset($wrap->obj->id) ? (int) $wrap->obj->id : 0;
                if ($oid > 0) {
                    $byObjId[$oid] = $wrap;
                }
            }
        }

        $iid = (int) $id;
        $srcCat = $byIntKey[$iid]
            ?? $bySourceId[$iid]
            ?? $byObjId[$iid]
            ?? ($bucket[(string) $id] ?? ($bucket[$id] ?? null));

        if (!\is_object($srcCat)) {
            $this->dlog('restore_link_category: source category object not found', [
                'asked_id' => $iid,
                'bucket' => $catKey,
            ]);

            return 0;
        }

        // Already mapped?
        if ((int) ($srcCat->destination_id ?? 0) > 0) {
            return (int) $srcCat->destination_id;
        }

        // Unwrap/normalize fields from mkLegacyItem wrapper
        $e = (isset($srcCat->obj) && \is_object($srcCat->obj)) ? $srcCat->obj : $srcCat;
        $title = trim((string) ($e->title ?? $e->category_title ?? ($srcCat->extra['title'] ?? '') ?? ''));
        if ('' === $title) {
            $title = 'Links';
        }
        $description = (string) ($e->description ?? ($srcCat->extra['description'] ?? '') ?? '');

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        /** @var CLinkCategoryRepository $catRepo */
        $catRepo = Container::getLinkCategoryRepository();

        /** @var CourseEntity $course */
        $course = $this->destinationCourse();

        /** @var SessionEntity|null $session */
        $session = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;

        // Look for existing category under same course + session scope (by title)
        $existing = null;
        $candidates = $catRepo->findBy(['title' => $title]);
        if (!empty($candidates)) {
            $courseNode = $course->getResourceNode();
            foreach ($candidates as $cand) {
                if (!$cand instanceof CLinkCategory) {
                    continue;
                }

                $node = method_exists($cand, 'getResourceNode') ? $cand->getResourceNode() : null;
                $parent = $node && method_exists($node, 'getParent') ? $node->getParent() : null;
                if (!$parent || !$courseNode || $parent->getId() !== $courseNode->getId()) {
                    continue;
                }

                $link = $cand->getFirstResourceLinkFromCourseSession($course, $session);
                if (null !== $link) {
                    $existing = $cand;

                    break;
                }
            }
        }

        if ($existing instanceof CLinkCategory) {
            if (1 === $policy) { // SKIP
                $destIid = (int) $existing->getIid();
                $srcCat->destination_id = $destIid;
                $this->dlog('restore_link_category: reuse (SKIP)', [
                    'src_cat_id' => $iid,
                    'dst_cat_id' => $destIid,
                    'title' => $title,
                ]);

                return $destIid;
            }

            if (3 === $policy) { // OVERWRITE => update existing
                $existing->setDescription($description);
                if (method_exists($existing, 'setParent')) {
                    $existing->setParent($course);
                }
                if (method_exists($existing, 'addCourseLink')) {
                    $existing->addCourseLink($course, $session);
                }
                $em->persist($existing);
                $em->flush();

                $destIid = (int) $existing->getIid();
                $srcCat->destination_id = $destIid;

                $this->dlog('restore_link_category: overwritten', [
                    'src_cat_id' => $iid,
                    'dst_cat_id' => $destIid,
                    'title' => $title,
                ]);

                return $destIid;
            }

            // RENAME
            $base = $title;
            $n = 2;
            $candidate = $base.' ('.$n.')';
            while (true) {
                $dup = $catRepo->findBy(['title' => $candidate]);
                $taken = false;

                if (!empty($dup)) {
                    $courseNode = $course->getResourceNode();
                    foreach ($dup as $cand) {
                        if (!$cand instanceof CLinkCategory) {
                            continue;
                        }
                        $node = $cand->getResourceNode();
                        $parent = $node && method_exists($node, 'getParent') ? $node->getParent() : null;
                        if ($parent && $courseNode && $parent->getId() === $courseNode->getId()) {
                            $link = $cand->getFirstResourceLinkFromCourseSession($course, $session);
                            if (null !== $link) {
                                $taken = true;

                                break;
                            }
                        }
                    }
                }

                if (!$taken) {
                    break;
                }

                $n++;
                $candidate = $base.' ('.$n.')';
                if ($n > 5000) {
                    $this->dlog('restore_link_category: rename safeguard triggered, returning 0', [
                        'src_cat_id' => $iid,
                        'base_title' => $base,
                    ]);

                    return 0;
                }
            }

            $this->dlog('restore_link_category: duplicate detected, policy=RENAME', [
                'src_cat_id' => $iid,
                'from' => $title,
                'to' => $candidate,
            ]);

            $title = $candidate;
        }

        // Create new category
        $cat = (new CLinkCategory())
            ->setTitle($title)
            ->setDescription($description)
        ;

        // Required order: setParent() before addCourseLink()
        if (method_exists($cat, 'setParent')) {
            $cat->setParent($course);
        }
        if (method_exists($cat, 'addCourseLink')) {
            $cat->addCourseLink($course, $session);
        }

        $em->persist($cat);
        $em->flush();

        $destIid = (int) $cat->getIid();
        $srcCat->destination_id = $destIid;

        $this->dlog('restore_link_category: created', [
            'src_cat_id' => $iid,
            'dst_cat_id' => $destIid,
            'title' => $title,
            'bucket' => $catKey,
            'session_id' => $sessionId,
        ]);

        return $destIid;
    }

    /**
     * Restore course links.
     *
     * @param mixed $session_id
     */
    public function restore_links($session_id = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_LINK)) {
            return;
        }

        $sessionId = (int) $session_id;
        $policy = $this->normalizeFilePolicy($this->file_option ?? null);

        $resources = $this->course->resources ?? [];
        $items = $resources[RESOURCE_LINK] ?? [];
        $count = \is_array($items) ? \count($items) : 0;

        $this->dlog('restore_links: begin', [
            'count' => $count,
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        /** @var CLinkRepository $linkRepo */
        $linkRepo = Container::getLinkRepository();

        /** @var CLinkCategoryRepository $catRepo */
        $catRepo = Container::getLinkCategoryRepository();

        /** @var CourseEntity $course */
        $course = $this->destinationCourse();

        /** @var SessionEntity|null $session */
        $session = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;

        if (!\is_array($items)) {
            $this->dlog('restore_links: invalid bucket type, aborting', [
                'bucket_type' => \gettype($items),
            ]);

            return;
        }

        // Duplicate finder for same course + session scope (title + url + category)
        $findDuplicate = function (string $t, string $u, ?CLinkCategory $cat) use ($linkRepo, $course, $session): ?CLink {
            $criteria = [
                'title' => $t,
                'url' => $u,
                'category' => ($cat instanceof CLinkCategory ? $cat : null),
            ];

            $candidates = $linkRepo->findBy($criteria);
            if (empty($candidates)) {
                return null;
            }

            $courseNode = $course->getResourceNode();
            foreach ($candidates as $cand) {
                if (!$cand instanceof CLink) {
                    continue;
                }

                $node = $cand->getResourceNode();
                $parent = $node && method_exists($node, 'getParent') ? $node->getParent() : null;
                if (!$parent || !$courseNode || $parent->getId() !== $courseNode->getId()) {
                    continue;
                }

                $link = $cand->getFirstResourceLinkFromCourseSession($course, $session);
                if (null !== $link) {
                    return $cand;
                }
            }

            return null;
        };

        foreach ($items as $oldLinkId => $link) {
            $oldLinkId = (int) $oldLinkId;

            if (!\is_object($link)) {
                $this->dlog('restore_links: skipping invalid legacy item (not object)', [
                    'src_link_id' => $oldLinkId,
                ]);

                continue;
            }

            $mapped = (int) ($link->destination_id ?? 0);
            if ($mapped > 0) {
                $this->dlog('restore_links: already mapped, skipping', [
                    'src_link_id' => $oldLinkId,
                    'dst_link_id' => $mapped,
                ]);

                continue;
            }

            // mkLegacyItem payload should be in ->extra (keep direct props as fallback)
            $rawUrl = (string) ($link->url ?? ($link->extra['url'] ?? ''));
            $rawTitle = (string) ($link->title ?? ($link->extra['title'] ?? ''));
            $rawDesc = (string) ($link->description ?? ($link->extra['description'] ?? ''));
            $target = isset($link->target) ? (string) $link->target : (string) ($link->extra['target'] ?? '');

            // Prefer explicit category_id
            $catSrcId = (int) ($link->category_id ?? ($link->extra['category_id'] ?? 0));

            // Fallback to linked_resources (if present)
            if ($catSrcId <= 0 && isset($link->linked_resources['Link_Category'][0])) {
                $catSrcId = (int) $link->linked_resources['Link_Category'][0];
            }
            if ($catSrcId <= 0 && isset($link->linked_resources['link_category'][0])) {
                $catSrcId = (int) $link->linked_resources['link_category'][0];
            }

            $onHome = (bool) ($link->on_homepage ?? ($link->extra['on_homepage'] ?? false));

            $url = trim($rawUrl);
            $title = '' !== trim($rawTitle) ? trim($rawTitle) : $url;

            if ('' === $url) {
                $this->dlog('restore_links: skipped (empty URL)', [
                    'src_link_id' => $oldLinkId,
                    'extra_keys' => isset($link->extra) ? implode(',', array_keys((array) $link->extra)) : '',
                ]);

                continue;
            }

            // Resolve/create category (optional)
            $category = null;
            if ($catSrcId > 0) {
                $dstCatIid = (int) $this->restore_link_category($catSrcId, $sessionId);
                if ($dstCatIid > 0) {
                    $category = $catRepo->find($dstCatIid);
                } else {
                    $this->dlog('restore_links: category not available, using null', [
                        'src_link_id' => $oldLinkId,
                        'src_cat_id' => $catSrcId,
                    ]);
                }
            }

            // Dedupe (same course + session scope)
            $existing = $findDuplicate($title, $url, $category);

            if ($existing instanceof CLink) {
                if (1 === $policy) { // SKIP
                    $destIid = (int) $existing->getIid();
                    $link->destination_id = $destIid;

                    $this->dlog('restore_links: reuse (SKIP)', [
                        'src_link_id' => $oldLinkId,
                        'dst_link_id' => $destIid,
                        'title' => $title,
                        'url' => $url,
                    ]);

                    continue;
                }

                if (3 === $policy) { // OVERWRITE => update existing
                    $descHtml = $this->rewriteHtmlForCourse($rawDesc, $sessionId, '[links.link.overwrite]');

                    $existing
                        ->setUrl($url)
                        ->setTitle($title)
                        ->setDescription($descHtml)
                        ->setTarget((string) ($target ?? ''))
                        ->setCategory($category instanceof CLinkCategory ? $category : null)
                    ;

                    // Required order: setParent() before addCourseLink()
                    if (method_exists($existing, 'setParent')) {
                        $existing->setParent($course);
                    }
                    if (method_exists($existing, 'addCourseLink')) {
                        $existing->addCourseLink($course, $session);
                    }

                    $em->persist($existing);
                    $em->flush();

                    $destIid = (int) $existing->getIid();
                    $link->destination_id = $destIid;

                    $this->dlog('restore_links: overwritten', [
                        'src_link_id' => $oldLinkId,
                        'dst_link_id' => $destIid,
                        'title' => $title,
                        'url' => $url,
                    ]);

                    continue;
                }

                // RENAME
                $base = $title;
                $n = 2;
                $candidate = $base.' ('.$n.')';
                while ($findDuplicate($candidate, $url, $category)) {
                    $n++;
                    $candidate = $base.' ('.$n.')';
                    if ($n > 5000) {
                        $this->dlog('restore_links: rename safeguard triggered, skipping item', [
                            'src_link_id' => $oldLinkId,
                            'base_title' => $base,
                        ]);

                        continue 2;
                    }
                }

                $this->dlog('restore_links: duplicate detected, policy=RENAME', [
                    'src_link_id' => $oldLinkId,
                    'from' => $title,
                    'to' => $candidate,
                ]);

                $title = $candidate;
            }

            $descHtml = $this->rewriteHtmlForCourse($rawDesc, $sessionId, '[links.link.create]');

            // Create new link
            $entity = (new CLink())
                ->setUrl($url)
                ->setTitle($title)
                ->setDescription($descHtml)
                ->setTarget((string) ($target ?? ''))
            ;

            // Required order: setParent() before addCourseLink()
            if (method_exists($entity, 'setParent')) {
                $entity->setParent($course);
            }
            if (method_exists($entity, 'addCourseLink')) {
                $entity->addCourseLink($course, $session);
            }

            if ($category instanceof CLinkCategory) {
                $entity->setCategory($category);
            }

            $em->persist($entity);
            $em->flush();

            $destIid = (int) $entity->getIid();
            $link->destination_id = $destIid;

            $this->dlog('restore_links: created', [
                'src_link_id' => $oldLinkId,
                'dst_link_id' => $destIid,
                'title' => $title,
                'url' => $url,
                'category' => $category ? $category->getTitle() : null,
            ]);

            // Homepage flag: build exports it, but restoring the actual "shortcut/homepage" placement
            // depends on how the platform stores it (not provided here). Keep only a trace log.
            if ($onHome) {
                $this->dlog('restore_links: on_homepage requested but no restore implementation provided, ignoring', [
                    'dst_link_id' => $destIid,
                    'title' => $title,
                ]);
            }
        }

        // Write back mutated items
        $this->course->resources[RESOURCE_LINK] = $items;

        $this->dlog('restore_links: end', [
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Restore tool introductions.
     *
     * Accept multiple bucket spellings to be robust against controller normalization:
     * - RESOURCE_TOOL_INTRO (if defined)
     * - 'Tool introduction' (legacy)
     * - 'tool_intro' / 'tool introduction' / 'tool_introduction'
     *
     * @param mixed $sessionId
     */
    public function restore_tool_intro($sessionId = 0): void
    {
        $resources = $this->course->resources ?? [];

        $bagKey = null;
        $candidates = [];

        if (\defined('RESOURCE_TOOL_INTRO')) {
            $candidates[] = RESOURCE_TOOL_INTRO;
        }

        $candidates = array_merge($candidates, [
            'Tool introduction',
            'tool introduction',
            'tool_introduction',
            'tool/intro',
            'tool_intro',
        ]);

        foreach ($candidates as $k) {
            if (!empty($resources[$k]) && \is_array($resources[$k])) {
                $bagKey = $k;

                break;
            }
        }

        if (null === $bagKey) {
            $this->dlog('restore_tool_intro: no matching bucket found', [
                'available_keys' => array_keys((array) $resources),
            ]);

            return;
        }

        $sessionId = (int) $sessionId;
        $this->dlog('restore_tool_intro: begin', [
            'bucket' => $bagKey,
            'count' => \count($resources[$bagKey]),
            'session_id' => $sessionId,
        ]);

        $em = Container::getEntityManager();
        $course = $this->destinationCourse();
        $session = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;

        $toolRepo = $em->getRepository(Tool::class);
        $cToolRepo = $em->getRepository(CTool::class);
        $introRepo = $em->getRepository(CToolIntro::class);

        foreach ($resources[$bagKey] as $rawId => $tIntro) {
            $toolKey = trim((string) ($tIntro->id ?? ''));
            if ('' === $toolKey || '0' === $toolKey) {
                $toolKey = (string) $rawId;
            }
            $alias = strtolower($toolKey);
            if ('homepage' === $alias || 'course_home' === $alias) {
                $toolKey = 'course_homepage';
            }

            $mapped = (int) ($tIntro->destination_id ?? 0);
            if ($mapped > 0) {
                $this->dlog('restore_tool_intro: already mapped, skipping', [
                    'tool' => $toolKey,
                    'dst_id' => $mapped,
                ]);

                continue;
            }

            $introHtml = $this->rewriteHtmlForCourse(
                (string) ($tIntro->intro_text ?? ''),
                $sessionId,
                '[tool_intro.intro]'
            );

            // Resolve global Tool entity
            $toolEntity = $toolRepo->findOneBy(['title' => $toolKey]);
            if (!$toolEntity) {
                $toolEntity = $toolRepo->findOneBy(['title' => strtolower($toolKey)])
                    ?: $toolRepo->findOneBy(['title' => ucfirst(strtolower($toolKey))]);
            }
            if (!$toolEntity) {
                $this->dlog('restore_tool_intro: missing Tool entity, skipping', ['tool' => $toolKey]);

                continue;
            }

            // Ensure CTool exists for destination course/session context
            $cTool = $cToolRepo->findOneBy([
                'course' => $course,
                'session' => $session,
                'title' => $toolKey,
            ]);

            if (!$cTool) {
                // Try to reuse base tool position if it exists
                $position = 1;
                $baseTool = $cToolRepo->findOneBy([
                    'course' => $course,
                    'session' => null,
                    'title' => $toolKey,
                ]);
                if ($baseTool) {
                    $position = (int) $baseTool->getPosition();
                }

                $cTool = (new CTool())
                    ->setTool($toolEntity)
                    ->setTitle($toolKey)
                    ->setCourse($course)
                    ->setSession($session)
                    ->setPosition($position)
                    ->setParent($course)
                    ->addCourseLink($course, $session)
                ;
                $em->persist($cTool);
                $em->flush();

                $this->dlog('restore_tool_intro: CTool created', [
                    'tool' => $toolKey,
                    'ctool_id' => (int) $cTool->getIid(),
                    'position' => $position,
                ]);
            }

            // Find intro for this session-specific CTool
            $intro = $introRepo->findOneBy(['courseTool' => $cTool]);

            if ($intro) {
                if (FILE_SKIP === $this->file_option) {
                    $this->dlog('restore_tool_intro: reuse existing (SKIP)', [
                        'tool' => $toolKey,
                        'intro_id' => (int) $intro->getIid(),
                    ]);
                } else {
                    $intro->setIntroText($introHtml);

                    // Ensure session context link exists (important for future exports)
                    $intro->setParent($course);
                    $intro->addCourseLink($course, $session);

                    $em->persist($intro);
                    $em->flush();

                    $this->dlog('restore_tool_intro: intro overwritten', [
                        'tool' => $toolKey,
                        'intro_id' => (int) $intro->getIid(),
                    ]);
                }
            } else {
                $intro = (new CToolIntro())
                    ->setCourseTool($cTool)
                    ->setIntroText($introHtml)
                    ->setParent($course)
                ;
                $intro->addCourseLink($course, $session);

                $em->persist($intro);
                $em->flush();

                $this->dlog('restore_tool_intro: intro created', [
                    'tool' => $toolKey,
                    'intro_id' => (int) $intro->getIid(),
                ]);
            }

            // Mark destination id on the exported object
            $tIntro->destination_id = (int) $intro->getIid();
        }

        $this->dlog('restore_tool_intro: end');
    }

    /**
     * Restore base-course tool visibility from a Moodle-path sidecar bag.
     *
     * No-op when resources['course_tools'] is absent (native zip backups).
     */
    public function restore_course_tools(int $sessionId = 0): void
    {
        $resources = $this->course->resources ?? [];
        $bag = $resources['course_tools'] ?? null;
        if (!\is_array($bag) || empty($bag)) {
            $this->dlog('restore_course_tools: no bag, skipping');

            return;
        }

        // Base-course visibility only (export intentionally omits session tools).
        $sessionId = 0;
        $course = $this->destination_course_entity ?: $this->destinationCourse();
        if (!$course instanceof CourseEntity) {
            $this->dlog('restore_course_tools: destination course missing');

            return;
        }

        $em = Container::getEntityManager();
        $toolRepo = $em->getRepository(Tool::class);
        $cToolRepo = $em->getRepository(CTool::class);

        $applied = 0;
        foreach ($bag as $rawId => $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }

            $title = trim((string) ($wrap->title ?? $wrap->obj->title ?? $rawId));
            if ('' === $title || '0' === $title) {
                continue;
            }

            $visibility = true;
            if (property_exists($wrap, 'visibility')) {
                $visibility = (bool) $wrap->visibility;
            } elseif (isset($wrap->obj) && \is_object($wrap->obj) && property_exists($wrap->obj, 'visibility')) {
                $visibility = (bool) $wrap->obj->visibility;
            }

            $toolEntity = $toolRepo->findOneBy(['title' => $title])
                ?: $toolRepo->findOneBy(['title' => strtolower($title)])
                ?: $toolRepo->findOneBy(['title' => ucfirst(strtolower($title))]);

            if (!$toolEntity) {
                $this->dlog('restore_course_tools: unknown Tool entity', ['title' => $title]);

                continue;
            }

            $cTool = $cToolRepo->findOneBy([
                'course' => $course,
                'session' => null,
                'title' => $title,
            ]);

            if (!$cTool instanceof CTool) {
                // Try alternate title casing used by some exports.
                $cTool = $cToolRepo->findOneBy([
                    'course' => $course,
                    'session' => null,
                    'tool' => $toolEntity,
                ]);
            }

            if (!$cTool instanceof CTool) {
                $position = 1;
                if (isset($wrap->position)) {
                    $position = (int) $wrap->position;
                } elseif (isset($wrap->obj) && \is_object($wrap->obj) && isset($wrap->obj->position)) {
                    $position = (int) $wrap->obj->position;
                }

                $cTool = (new CTool())
                    ->setTool($toolEntity)
                    ->setTitle($title)
                    ->setCourse($course)
                    ->setSession(null)
                    ->setPosition($position)
                    ->setParent($course)
                    ->addCourseLink($course, null)
                ;
                $em->persist($cTool);
                $em->flush();
            }

            $cTool->setVisibility($visibility);
            // Ensure a resource link exists so setVisibility can stick.
            if (null === $cTool->getResourceNode() || $cTool->getResourceNode()->getResourceLinks()->isEmpty()) {
                $cTool->setParent($course);
                $cTool->addCourseLink($course, null);
                $cTool->setVisibility($visibility);
            }

            $em->persist($cTool);
            $applied++;
        }

        if ($applied > 0) {
            $em->flush();
        }

        $this->dlog('restore_course_tools: end', ['applied' => $applied]);
    }

    /**
     * Restore course illustration (cover image) from a Moodle-path bag.
     *
     * Expects resources['course_illustration'] with contenthash/filename pointing
     * at backup_path/files/<hh>/<contenthash>. No-op when bag is empty.
     */
    public function restore_course_illustration(int $sessionId = 0): void
    {
        $resources = $this->course->resources ?? [];
        $bag = $resources['course_illustration'] ?? null;
        if (!\is_array($bag) || empty($bag)) {
            $this->dlog('restore_course_illustration: no bag, skipping');

            return;
        }

        $course = $this->destination_course_entity ?: $this->destinationCourse();
        if (!$course instanceof CourseEntity) {
            $this->dlog('restore_course_illustration: destination course missing');

            return;
        }

        $wrap = null;
        foreach ($bag as $item) {
            if (\is_object($item)) {
                $wrap = $item;

                break;
            }
        }
        if (null === $wrap) {
            return;
        }

        $contentHash = trim((string) ($wrap->contenthash ?? $wrap->obj->contenthash ?? ''));
        $filename = basename(str_replace('\\', '/', (string) ($wrap->filename ?? $wrap->obj->filename ?? 'course_image.jpg')));
        $mimetype = trim((string) ($wrap->mimetype ?? $wrap->obj->mimetype ?? 'application/octet-stream'));

        if ('' === $contentHash || !preg_match('/^[a-f0-9]{40}$/i', $contentHash)) {
            $this->dlog('restore_course_illustration: invalid contenthash', ['hash' => $contentHash]);

            return;
        }
        if ('' === $filename || '.' === $filename) {
            $filename = 'course_image.jpg';
        }

        $backupPath = rtrim((string) ($this->course->backup_path ?? ''), '/');
        if ('' === $backupPath) {
            $this->dlog('restore_course_illustration: backup_path missing');

            return;
        }

        $abs = $backupPath.'/files/'.strtolower(substr($contentHash, 0, 2)).'/'.strtolower($contentHash);
        if (!is_file($abs) || !is_readable($abs)) {
            // Some archives may store the hash file without the two-letter subdir.
            $fallback = $backupPath.'/files/'.strtolower($contentHash);
            if (is_file($fallback) && is_readable($fallback)) {
                $abs = $fallback;
            } else {
                $this->dlog('restore_course_illustration: blob missing', ['path' => $abs]);

                return;
            }
        }

        $userId = (int) ($this->first_teacher_id ?: $this->currentUserId());
        $user = $this->userOrCurrent($userId);
        if (null === $user) {
            $this->dlog('restore_course_illustration: creator user missing', ['user_id' => $userId]);

            return;
        }

        try {
            $illRepo = Container::getIllustrationRepository();
            if ($illRepo->hasIllustration($course)) {
                if (\defined('FILE_SKIP') && FILE_SKIP === (int) $this->file_option) {
                    $this->dlog('restore_course_illustration: existing illustration kept (SKIP)');

                    return;
                }
                $illRepo->deleteIllustration($course);
            }

            $upload = new UploadedFile(
                $abs,
                $filename,
                $mimetype ?: null,
                null,
                true
            );
            $illRepo->addIllustration($course, $user, $upload);
            $this->dlog('restore_course_illustration: applied', [
                'filename' => $filename,
                'hash' => strtolower($contentHash),
            ]);
        } catch (Throwable $e) {
            $this->dlog('restore_course_illustration: failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Restore calendar events.
     */
    public function restore_events(int $sessionId = 0): void
    {
        $resources = $this->course->resources ?? [];

        $bagKey = null;
        $candidates = [];

        if (\defined('RESOURCE_EVENT')) {
            $candidates[] = RESOURCE_EVENT;
        }
        $candidates[] = 'event';
        $candidates[] = 'events';

        foreach ($candidates as $cand) {
            if (isset($resources[$cand]) && \is_array($resources[$cand])) {
                $bagKey = $cand;

                break;
            }
        }

        if (null === $bagKey) {
            $this->dlog('restore_events: no event bucket found', [
                'available_keys' => \is_array($resources) ? array_keys($resources) : [],
            ]);

            return;
        }

        $bag = $resources[$bagKey] ?? [];
        $count = \is_array($bag) ? \count($bag) : 0;

        if (0 === $count) {
            $this->dlog('restore_events: empty bucket', ['bucket' => $bagKey]);

            return;
        }

        $this->dlog('restore_events: begin', [
            'bucket' => $bagKey,
            'count' => $count,
            'session_id' => (int) $sessionId,
        ]);

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();
        $course = $this->destinationCourse();
        $session = $this->sessionOrCurrent((int) $sessionId);
        $group = null;
        $eventRepo = Container::getCalendarEventRepository();
        $attachRepo = Container::getCalendarEventAttachmentRepository();

        $findExistingByTitle = function (string $title) use ($eventRepo, $course, $session) {
            $qb = $eventRepo->getResourcesByCourse($course, $session, null, null, true, true);
            $qb->andWhere('resource.title = :t')->setParameter('t', $title)->setMaxResults(1);

            return $qb->getQuery()->getOneOrNullResult();
        };

        $toDateTime = function ($value): ?DateTime {
            if ($value instanceof DateTime) {
                return $value;
            }

            if ($value instanceof DateTimeInterface) {
                return new DateTime($value->format('Y-m-d H:i:s'));
            }

            if (is_numeric($value)) {
                try {
                    $dt = new DateTime('@'.(int) $value);
                    $dt->setTimezone(new DateTimeZone('UTC'));

                    return $dt;
                } catch (Throwable) {
                    return null;
                }
            }

            $s = trim((string) $value);
            if ('' === $s) {
                return null;
            }

            try {
                return $this->toUtcDateTime($s);
            } catch (Throwable) {
                try {
                    return new DateTime($s);
                } catch (Throwable) {
                    return null;
                }
            }
        };

        $originPath = rtrim((string) ($this->course->backup_path ?? ''), '/').'/upload/calendar/';

        foreach ($bag as $oldId => $raw) {
            if (!\is_object($raw)) {
                continue;
            }

            $mapped = (int) ($raw->destination_id ?? 0);
            if ($mapped > 0) {
                $this->dlog('restore_events: already mapped, skipping', [
                    'src_id' => (int) $oldId,
                    'dst_id' => $mapped,
                ]);

                continue;
            }

            $title = trim((string) (
                $raw->title
                ?? $raw->name
                ?? 'Event'
            ));

            $content = (string) (
                $raw->content
                ?? $raw->description
                ?? ''
            );
            $content = $this->rewriteHtmlForCourse($content, $sessionId, '[events.content]');

            $allDay = (bool) (
                $raw->all_day
                ?? $raw->allday
                ?? false
            );

            $start = null;
            $end = null;

            if (isset($raw->start_date) || isset($raw->end_date)) {
                $start = $toDateTime($raw->start_date ?? null);
                $end = $toDateTime($raw->end_date ?? null);
            } else {
                $start = $toDateTime($raw->timestart ?? null);

                $duration = (int) ($raw->duration ?? 0);
                if ($start && $duration > 0) {
                    $end = clone $start;
                    $end->modify('+'.$duration.' seconds');
                } else {
                    $end = $start ? clone $start : null;
                }
            }

            $existing = $findExistingByTitle($title);
            if ($existing) {
                switch ($this->file_option) {
                    case FILE_SKIP:
                        $destId = (int) $existing->getIid();
                        $this->course->resources[$bagKey][$oldId] ??= new stdClass();
                        $this->course->resources[$bagKey][$oldId]->destination_id = $destId;
                        if ($this->isDirectCopy()) {
                            $this->copyAttachments(
                                $em->find(CCalendarEvent::class, (int) $oldId),
                                $existing,
                                $course,
                                $session,
                                $em
                            );
                        } else {
                            $this->restoreEventAttachments($raw, $existing, $originPath, $attachRepo, $em);
                        }

                        continue 2;

                    case FILE_OVERWRITE:
                        $existing
                            ->setTitle($title)
                            ->setContent($content)
                            ->setAllDay($allDay)
                            ->setParent($course)
                            ->addCourseLink($course, $session, $group)
                        ;
                        $existing->setStartDate($start);
                        $existing->setEndDate($end);

                        $em->persist($existing);
                        $em->flush();

                        $this->course->resources[$bagKey][$oldId] ??= new stdClass();
                        $this->course->resources[$bagKey][$oldId]->destination_id = (int) $existing->getIid();
                        if ($this->isDirectCopy()) {
                            $this->copyAttachments(
                                $em->find(CCalendarEvent::class, (int) $oldId),
                                $existing,
                                $course,
                                $session,
                                $em
                            );
                        } else {
                            $this->restoreEventAttachments($raw, $existing, $originPath, $attachRepo, $em);
                        }

                        continue 2;

                    case FILE_RENAME:
                    default:
                        $base = $title;
                        $i = 1;
                        $candidate = $base;
                        while ($findExistingByTitle($candidate)) {
                            $candidate = $base.' ('.(++$i).')';
                        }
                        $title = $candidate;

                        break;
                }
            }

            $entity = (new CCalendarEvent())
                ->setTitle($title)
                ->setContent($content)
                ->setAllDay($allDay)
                ->setParent($course)
                ->addCourseLink($course, $session, $group)
            ;

            $entity->setStartDate($start);
            $entity->setEndDate($end);
            if (!empty($raw->color)) {
                $entity->setColor((string) $raw->color);
            }

            $em->persist($entity);
            $em->flush();

            $destId = (int) $entity->getIid();
            $this->course->resources[$bagKey][$oldId] ??= new stdClass();
            $this->course->resources[$bagKey][$oldId]->destination_id = $destId;

            $this->dlog('restore_events: created', [
                'src_id' => (int) $oldId,
                'dst_id' => $destId,
                'title' => $title,
            ]);

            if ($this->isDirectCopy()) {
                $this->copyAttachments(
                    $em->find(CCalendarEvent::class, (int) $oldId),
                    $entity,
                    $course,
                    $session,
                    $em
                );
            } else {
                $this->restoreEventAttachments($raw, $entity, $originPath, $attachRepo, $em);
            }
        }

        $this->dlog('restore_events: end', [
            'bucket' => $bagKey,
            'count' => $count,
        ]);
    }

    /**
     * Copy the attachments of an announcement or event of this platform to its copy. Files are read through the storage
     * layer, so they can be in a remote storage.
     *
     * @return int Number of attachments copied
     */
    private function copyAttachments(
        CAnnouncement|CCalendarEvent|null $source,
        CAnnouncement|CCalendarEvent $copy,
        CourseEntity $course,
        ?SessionEntity $session,
        EntityManagerInterface $em
    ): int {
        if (null === $source || $source === $copy) {
            return 0;
        }

        $existing = [];
        foreach ($copy->getAttachments() as $attachment) {
            $existing[$attachment->getFilename()] = true;
        }

        $nodeRepo = Container::getResourceNodeRepository();
        $copied = 0;

        foreach ($source->getAttachments() as $sourceAttachment) {
            $filename = $sourceAttachment->getFilename();
            if (isset($existing[$filename])) {
                continue;
            }

            $node = $sourceAttachment->getResourceNode();
            $file = $node?->getFirstResourceFile();
            $path = tempnam(sys_get_temp_dir(), 'attachment');

            try {
                if (null === $file || false === $path) {
                    throw new RuntimeException('The attachment has no file.');
                }
                $stream = $nodeRepo->getResourceNodeFileStream($node, $file);
                if (!\is_resource($stream) || false === file_put_contents($path, $stream)) {
                    throw new RuntimeException('The file could not be read.');
                }
                fclose($stream);

                if ($sourceAttachment instanceof CAnnouncementAttachment) {
                    $attachment = (new CAnnouncementAttachment())
                        ->setPath(uniqid('announce_', true))
                        ->setSize((int) filesize($path))
                        ->setAnnouncement($copy)
                    ;
                    $attachRepo = Container::getAnnouncementAttachmentRepository();
                } else {
                    $attachment = (new CCalendarEventAttachment())->setEvent($copy);
                    $attachRepo = Container::getCalendarEventAttachmentRepository();
                }

                $attachment
                    ->setFilename($filename)
                    ->setComment((string) $sourceAttachment->getComment())
                    ->setParent($copy)
                    ->addCourseLink($course, $session)
                ;
                $copy->addAttachment($attachment);

                $em->persist($attachment);
                $em->flush();
                $attachRepo->addFileFromPath($attachment, $filename, $path);
                $copied++;
            } catch (RuntimeException $e) {
                // Do not lose the rest of the copy for one missing file
                error_log('COURSE_COPY: attachment '.$sourceAttachment->getIid().' not copied: '.$e->getMessage());
            } finally {
                if (false !== $path && is_file($path)) {
                    unlink($path);
                }
            }
        }

        return $copied;
    }

    /**
     * Handle event attachments.
     *
     * @param mixed $attachRepo
     */
    private function restoreEventAttachments(
        object $raw,
        CCalendarEvent $entity,
        string $originPath,
        $attachRepo,
        EntityManagerInterface $em
    ): void {
        // Helper to actually persist + move file
        $persistAttachmentFromFile = function (string $src, string $filename, ?string $comment) use ($entity, $attachRepo, $em): void {
            // Security: the attachment path comes from the backup, so confine it to the
            // extracted backup. Otherwise a tampered archive reads an arbitrary file of the
            // server and publishes it as a downloadable attachment.
            $resolvedSrc = $this->resolveFileInsideBackup($src);
            if (null === $resolvedSrc) {
                $this->dlog('restore_events: attachment source not readable', ['src' => $src]);

                return;
            }

            // Avoid duplicate filenames on same event
            foreach ($entity->getAttachments() as $att) {
                if ($att->getFilename() === $filename) {
                    $this->dlog('restore_events: attachment already exists, skipping', ['filename' => $filename]);

                    return;
                }
            }

            $attachment = (new CCalendarEventAttachment())
                ->setFilename($filename)
                ->setComment($comment ?? '')
                ->setEvent($entity)
                ->setParent($entity)
                ->addCourseLink(
                    $this->destinationCourse(),
                    $this->sessionOrCurrent(),
                    null
                )
            ;

            $em->persist($attachment);
            $em->flush();

            $attachRepo->addFileFromPath($attachment, $filename, $resolvedSrc);

            $this->dlog('restore_events: attachment created', [
                'event_id' => (int) $entity->getIid(),
                'filename' => $filename,
            ]);
        };

        foreach ((array) ($raw->attachments ?? []) as $attachment) {
            $persistAttachmentFromFile(
                rtrim((string) ($this->course->backup_path ?? ''), '/').'/'.$attachment['path'],
                $attachment['filename'],
                $attachment['comment']
            );
        }

        // modern backup fields on object
        if (!empty($raw->attachment_path)) {
            $src = rtrim($originPath, '/').'/'.$raw->attachment_path;
            $filename = (string) ($raw->attachment_filename ?? basename($src));
            $comment = (string) ($raw->attachment_comment ?? '');
            $persistAttachmentFromFile($src, $filename, $comment);

            return;
        }
    }

    /**
     * Restore course descriptions.
     */
    public function restore_course_descriptions(int $sessionId = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_COURSEDESCRIPTION)) {
            return;
        }

        $sessionId = (int) $sessionId;

        $items = $this->course->resources[RESOURCE_COURSEDESCRIPTION] ?? [];
        $count = \is_array($items) ? \count($items) : 0;

        $this->dlog('restore_course_descriptions: begin', [
            'count' => $count,
            'session_id' => $sessionId,
        ]);

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        $repo = Container::getCourseDescriptionRepository();

        // ✅ IMPORTANT: Use the Doctrine entity FQCN explicitly (avoid CourseCopy\Course collision)
        $courseEntity = null;
        $destinationCourseId = (int) ($this->destination_course_id ?? 0);

        if ($destinationCourseId > 0) {
            $courseEntity = $em->find(CourseEntity::class, $destinationCourseId);
        }

        if (!$courseEntity instanceof CourseEntity) {
            $destinationCode = (string) ($this->destination_course_code ?? $this->destination_code ?? '');
            if ('' !== $destinationCode) {
                $courseEntity = Container::getCourseRepository()->findOneByCode($destinationCode);
            }
        }

        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_course_descriptions: cannot resolve destination course entity, aborting', [
                'destination_course_id' => $destinationCourseId,
                'destination_course_code' => (string) ($this->destination_course_code ?? $this->destination_code ?? ''),
            ]);

            return;
        }

        $sessionEntity = null;
        if ($sessionId > 0) {
            $sessionEntity = Container::getSessionRepository()->find($sessionId);
        }

        $groupEntity = null;

        // Normalize file_option: 1=SKIP, 2=RENAME, 3=OVERWRITE
        $policy = 1;
        $rawPolicy = $this->file_option ?? null;

        if (\is_int($rawPolicy) || ctype_digit((string) $rawPolicy)) {
            $policy = (int) $rawPolicy;
        } else {
            $raw = strtoupper(trim((string) $rawPolicy));
            if ('FILE_SKIP' === $raw) {
                $policy = 1;
            } elseif ('FILE_RENAME' === $raw) {
                $policy = 2;
            } elseif ('FILE_OVERWRITE' === $raw) {
                $policy = 3;
            }
        }

        if (\defined('FILE_SKIP') && FILE_SKIP === $rawPolicy) {
            $policy = 1;
        } elseif (\defined('FILE_RENAME') && FILE_RENAME === $rawPolicy) {
            $policy = 2;
        } elseif (\defined('FILE_OVERWRITE') && FILE_OVERWRITE === $rawPolicy) {
            $policy = 3;
        }

        if (!\in_array($policy, [1, 2, 3], true)) {
            $this->dlog('restore_course_descriptions: invalid file_option, defaulting to SKIP', [
                'raw' => $rawPolicy,
            ]);
            $policy = 1;
        }

        if (!\is_array($items)) {
            $this->dlog('restore_course_descriptions: invalid resource list, aborting', []);

            return;
        }

        // The backup's optional order describes relative presentation order.
        // Create links in that order, allowing the existing Sortable listener to append them.
        // Keep the original iteration order of legacy backups and existing destination links.
        $positions = [];
        foreach ($items as $id => $item) {
            $position = filter_var(\is_object($item) ? ($item->display_order ?? null) : null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0],
            ]);
            if (false === $position) {
                $positions = [];

                break;
            }
            $positions[$id] = $position;
        }
        if ([] !== $positions) {
            asort($positions, SORT_NUMERIC);
            $items = array_replace($positions, $items);
        }

        // Preload existing by type in SAME scope (session vs base)
        $existingByType = [];
        $existingCustomByTitle = [];
        $existingTitles = [];

        try {
            $qb = $repo->getResourcesByCourse($courseEntity, $sessionEntity);
            $existing = $qb->getQuery()->getResult();

            foreach ($existing as $e) {
                if (!$e instanceof CCourseDescription) {
                    continue;
                }

                // If restoring to a session, only consider items really linked to that session
                if ($sessionId > 0 && $sessionEntity) {
                    $link = $e->getFirstResourceLinkFromCourseSession($courseEntity, $sessionEntity);
                    if (null === $link) {
                        continue;
                    }
                }

                $t = (int) $e->getDescriptionType();
                if ($t < 1 || $t > 8) {
                    $t = CCourseDescription::TYPE_DESCRIPTION;
                }

                $ttl = trim((string) $e->getTitle());

                if (CCourseDescription::TYPE_CUSTOM === $t) {
                    if ('' !== $ttl && !isset($existingCustomByTitle[$ttl])) {
                        $existingCustomByTitle[$ttl] = $e;
                    }
                } elseif (!isset($existingByType[$t])) {
                    $existingByType[$t] = $e;
                }

                if ('' !== $ttl) {
                    $existingTitles[$ttl] = true;
                }
            }
        } catch (Throwable $e) {
            $this->dlog('restore_course_descriptions: failed to preload existing, continuing', [
                'error' => $e->getMessage(),
            ]);
            $existingByType = [];
            $existingCustomByTitle = [];
            $existingTitles = [];
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $renamed = 0;

        foreach ($items as $oldId => $cd) {
            $oldId = (int) $oldId;

            if (!\is_object($cd)) {
                $this->dlog('restore_course_descriptions: skipping invalid item (not object)', [
                    'src_id' => $oldId,
                ]);

                continue;
            }

            $mapped = (int) ($cd->destination_id ?? 0);
            if ($mapped > 0) {
                $this->dlog('restore_course_descriptions: already mapped, skipping', [
                    'src_id' => $oldId,
                    'dst_id' => $mapped,
                ]);

                continue;
            }

            $title = trim((string) ($cd->title ?? ''));
            if ('' === $title) {
                $title = 'Description';
            }

            $rawContent = (string) ($cd->content ?? '');
            $content = $this->rewriteHtmlForCourse($rawContent, $sessionId, '[course_description.content]');

            $type = (int) ($cd->description_type ?? CCourseDescription::TYPE_DESCRIPTION);
            if ($type < 1 || $type > 8) {
                $type = CCourseDescription::TYPE_DESCRIPTION;
            }

            $progress = (int) ($cd->progress ?? 0);
            if ($progress < 0) {
                $progress = 0;
            }

            $existing = CCourseDescription::TYPE_CUSTOM === $type
                ? ($existingCustomByTitle[$title] ?? null)
                : ($existingByType[$type] ?? null);

            if ($existing instanceof CCourseDescription) {
                if (1 === $policy) { // SKIP
                    $destIid = (int) $existing->getIid();
                    $this->course->resources[RESOURCE_COURSEDESCRIPTION][$oldId]->destination_id = $destIid;

                    $this->dlog('restore_course_descriptions: reuse (SKIP)', [
                        'src_id' => $oldId,
                        'dst_id' => $destIid,
                        'type' => $type,
                        'title' => (string) $existing->getTitle(),
                    ]);

                    $skipped++;

                    continue;
                }

                if (3 === $policy) { // OVERWRITE
                    $existing->setSkipSearchIndex(true);

                    $existing
                        ->setTitle($title)
                        ->setContent($content)
                        ->setDescriptionType($type)
                        ->setProgress($progress)
                    ;

                    $existing->setParent($courseEntity);
                    $existing->addCourseLink($courseEntity, $sessionEntity, $groupEntity);

                    $em->persist($existing);
                    $this->applyCourseDescriptionLanguage($existing, $cd, $em);
                    $em->flush();

                    $destIid = (int) $existing->getIid();
                    $this->course->resources[RESOURCE_COURSEDESCRIPTION][$oldId]->destination_id = $destIid;

                    $this->dlog('restore_course_descriptions: overwrite', [
                        'src_id' => $oldId,
                        'dst_id' => $destIid,
                        'type' => $type,
                        'title' => (string) $existing->getTitle(),
                    ]);

                    $updated++;

                    continue;
                }

                // RENAME => create new with unique title
                $base = $title;
                $candidate = $base;
                $n = 2;
                while (isset($existingTitles[$candidate])) {
                    $candidate = $base.' ('.$n.')';
                    $n++;
                    if ($n > 5000) {
                        $this->dlog('restore_course_descriptions: rename safeguard triggered, skipping', [
                            'src_id' => $oldId,
                            'base_title' => $base,
                            'type' => $type,
                        ]);

                        continue 2;
                    }
                }

                if ($candidate !== $title) {
                    $this->dlog('restore_course_descriptions: duplicate detected, policy=RENAME', [
                        'src_id' => $oldId,
                        'from' => $title,
                        'to' => $candidate,
                        'type' => $type,
                    ]);
                    $renamed++;
                }

                $title = $candidate;
                $existingTitles[$title] = true;
            } else {
                $existingTitles[$title] = true;
            }

            $entity = new CCourseDescription();
            $entity->setSkipSearchIndex(true);

            $entity
                ->setTitle($title)
                ->setContent($content)
                ->setDescriptionType($type)
                ->setProgress($progress)
            ;

            $entity->setParent($courseEntity);
            $entity->addCourseLink($courseEntity, $sessionEntity, $groupEntity);

            $em->persist($entity);
            $em->flush();

            if ($this->applyCourseDescriptionLanguage($entity, $cd, $em)) {
                $em->flush();
            }

            $destIid = (int) $entity->getIid();
            $this->course->resources[RESOURCE_COURSEDESCRIPTION][$oldId]->destination_id = $destIid;

            if (CCourseDescription::TYPE_CUSTOM === $type) {
                $existingCustomByTitle[$title] = $entity;
            } else {
                $existingByType[$type] = $entity;
            }

            $this->dlog('restore_course_descriptions: created', [
                'src_id' => $oldId,
                'dst_id' => $destIid,
                'type' => $type,
                'title' => $title,
            ]);

            $created++;
        }

        $this->dlog('restore_course_descriptions: end', [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'renamed' => $renamed,
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);
    }

    private function applyCourseDescriptionLanguage(
        CCourseDescription $description,
        object $source,
        EntityManagerInterface $em
    ): bool {
        if (!property_exists($source, 'language')) {
            return false;
        }

        $resourceNode = $description->getResourceNode();
        if (null === $resourceNode) {
            return false;
        }

        $languageCode = trim((string) ($source->language ?? ''));
        $language = null;

        if ('' !== $languageCode) {
            $language = $em->getRepository(Language::class)->findOneBy([
                'isocode' => $languageCode,
                'available' => true,
            ]);

            if (!$language instanceof Language) {
                $this->dlog('restore_course_descriptions: language not found, keeping current value', [
                    'src_id' => (int) ($source->source_id ?? 0),
                    'language' => $languageCode,
                ]);

                return false;
            }
        }

        $resourceNode->setLanguage($language);
        $em->persist($resourceNode);

        return true;
    }

    /**
     * Restore announcements into the destination course.
     */
    public function restore_announcements(int $sessionId = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_ANNOUNCEMENT)) {
            return;
        }

        $sessionId = (int) $sessionId;
        $items = $this->course->resources[RESOURCE_ANNOUNCEMENT] ?? [];
        $count = \is_array($items) ? \count($items) : 0;

        $this->dlog('restore_announcements: begin', [
            'count' => $count,
            'session_id' => $sessionId,
        ]);

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        // Resolve destination course entity safely (avoid CourseCopy\Course collisions).
        $courseEntity = null;
        $destinationCourseId = (int) ($this->destination_course_id ?? 0);

        if ($destinationCourseId > 0) {
            $courseEntity = $em->find(CourseEntity::class, $destinationCourseId);
        }

        if (!$courseEntity instanceof CourseEntity) {
            $destinationCode = (string) ($this->destination_course_code ?? $this->destination_code ?? '');
            if ('' !== $destinationCode) {
                $courseEntity = Container::getCourseRepository()->findOneByCode($destinationCode);
            }
        }

        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_announcements: cannot resolve destination course entity, aborting', [
                'destination_course_id' => $destinationCourseId,
                'destination_course_code' => (string) ($this->destination_course_code ?? $this->destination_code ?? ''),
            ]);

            return;
        }

        $sessionEntity = $sessionId > 0 ? Container::getSessionRepository()->find($sessionId) : null;
        $groupEntity = null;

        $annRepo = Container::getAnnouncementRepository();

        // Normalize file_option (supports constants and numeric fallback 1/2/3).
        $policy = 1;
        $rawPolicy = $this->file_option ?? null;

        if (\is_int($rawPolicy) || ctype_digit((string) $rawPolicy)) {
            $policy = (int) $rawPolicy;
        } else {
            $raw = strtoupper(trim((string) $rawPolicy));
            if ('FILE_SKIP' === $raw) {
                $policy = 1;
            } elseif ('FILE_RENAME' === $raw) {
                $policy = 2;
            } elseif ('FILE_OVERWRITE' === $raw) {
                $policy = 3;
            }
        }

        if (\defined('FILE_SKIP') && FILE_SKIP === $rawPolicy) {
            $policy = 1;
        } elseif (\defined('FILE_RENAME') && FILE_RENAME === $rawPolicy) {
            $policy = 2;
        } elseif (\defined('FILE_OVERWRITE') && FILE_OVERWRITE === $rawPolicy) {
            $policy = 3;
        }

        if (!\in_array($policy, [1, 2, 3], true)) {
            $this->dlog('restore_announcements: invalid file_option, defaulting to SKIP', [
                'raw' => $rawPolicy,
            ]);
            $policy = 1;
        }

        // Origin path inside extracted backup (ZIP/import mode). In copy mode this is empty.
        $originPath = '';
        if (!empty($this->course->backup_path)) {
            $originPath = rtrim((string) $this->course->backup_path, '/').'/upload/announcements';
        }

        // Preload existing announcements by title in this course/session
        $existingByTitle = [];

        try {
            $qb = $annRepo->getResourcesByCourse($courseEntity, $sessionEntity);
            $existing = $qb->getQuery()->getResult();

            foreach ($existing as $e) {
                if (!$e instanceof CAnnouncement) {
                    continue;
                }
                $t = trim((string) $e->getTitle());
                if ('' !== $t && !isset($existingByTitle[$t])) {
                    $existingByTitle[$t] = $e;
                }
            }
        } catch (Throwable $e) {
            $this->dlog('restore_announcements: failed to preload existing announcements, continuing', [
                'error' => $e->getMessage(),
            ]);
            $existingByTitle = [];
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $renamed = 0;
        $attachmentsCreated = 0;

        if (!\is_array($items)) {
            $this->dlog('restore_announcements: invalid resource list, aborting', []);

            return;
        }

        foreach ($items as $oldId => $a) {
            $oldId = (int) $oldId;

            if (!\is_object($a)) {
                $this->dlog('restore_announcements: skipping invalid item (not object)', [
                    'src_id' => $oldId,
                ]);

                continue;
            }

            $mapped = (int) ($a->destination_id ?? 0);
            if ($mapped > 0) {
                $this->dlog('restore_announcements: already mapped, skipping', [
                    'src_id' => $oldId,
                    'dst_id' => $mapped,
                ]);

                continue;
            }

            $title = trim((string) ($a->title ?? ''));
            if ('' === $title) {
                $title = 'Announcement';
            }

            $contentHtml = (string) ($a->content ?? '');
            $rawDate = trim((string) ($a->date ?? ''));
            $emailSent = (bool) ($a->email_sent ?? false);

            $endDate = null;
            if ('' !== $rawDate) {
                try {
                    $endDate = new DateTime($rawDate);
                } catch (Throwable) {
                    $endDate = null;
                    $this->dlog('restore_announcements: invalid end date, ignoring', [
                        'src_id' => $oldId,
                        'raw_date' => $rawDate,
                    ]);
                }
            }

            $existing = $existingByTitle[$title] ?? null;

            if ($existing instanceof CAnnouncement) {
                if (1 === $policy) { // SKIP
                    $destId = (int) $existing->getIid();
                    $this->course->resources[RESOURCE_ANNOUNCEMENT][$oldId]->destination_id = $destId;

                    $this->dlog('restore_announcements: reuse (SKIP)', [
                        'src_id' => $oldId,
                        'dst_id' => $destId,
                        'title' => (string) $existing->getTitle(),
                    ]);

                    // Still ensure attachment rows exist (metadata only).
                    $attachmentsCreated += $this->restoreAnnouncementAttachments(
                        $oldId,
                        $a,
                        $existing,
                        $courseEntity,
                        $sessionEntity,
                        $groupEntity,
                        $originPath,
                        $em
                    );

                    $skipped++;

                    continue;
                }

                if (2 === $policy) { // RENAME
                    $base = $title;
                    $n = 2;
                    $candidate = $base.' ('.$n.')';
                    while (isset($existingByTitle[$candidate])) {
                        $n++;
                        $candidate = $base.' ('.$n.')';
                        if ($n > 5000) {
                            $this->dlog('restore_announcements: rename safeguard triggered, skipping', [
                                'src_id' => $oldId,
                                'base_title' => $base,
                            ]);

                            continue 2;
                        }
                    }

                    $this->dlog('restore_announcements: duplicate detected, policy=RENAME', [
                        'src_id' => $oldId,
                        'from' => $title,
                        'to' => $candidate,
                    ]);

                    $title = $candidate;
                    $renamed++;
                    $existing = null; // force create new
                }
            }

            $contentRewritten = $this->rewriteHtmlForCourse($contentHtml, $sessionId, '[announcements.content]');

            $entity = null;
            $mode = 'created';

            if ($existing instanceof CAnnouncement && 3 === $policy) {
                $entity = $existing;
                $mode = 'overwrite';
            } else {
                $entity = new CAnnouncement();
                $mode = 'created';
            }

            $entity->setTitle($title);
            $entity->setContent($contentRewritten);

            // Keep linkage consistent
            $entity->setParent($courseEntity);
            $entity->addCourseLink($courseEntity, $sessionEntity, $groupEntity);

            $entity->setEmailSent((bool) $emailSent);

            if ($endDate instanceof DateTimeInterface) {
                $entity->setEndDate($endDate);
            } elseif ('overwrite' === $mode) {
                $entity->setEndDate(null);
            }

            $em->persist($entity);
            $em->flush();

            $destId = (int) $entity->getIid();
            $this->course->resources[RESOURCE_ANNOUNCEMENT][$oldId]->destination_id = $destId;

            $existingByTitle[$title] = $entity;

            if ('overwrite' === $mode) {
                $updated++;
            } else {
                $created++;
            }

            $this->dlog('restore_announcements: '.$mode, [
                'src_id' => $oldId,
                'dst_id' => $destId,
                'title' => $title,
            ]);

            $attachmentsCreated += $this->restoreAnnouncementAttachments(
                $oldId,
                $a,
                $entity,
                $courseEntity,
                $sessionEntity,
                $groupEntity,
                $originPath,
                $em
            );
        }

        $this->dlog('restore_announcements: end', [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'renamed' => $renamed,
            'attachments_created' => $attachmentsCreated,
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Restore announcement attachments (metadata).
     * - Creates missing CAnnouncementAttachment rows
     * - Avoids duplicates (path|filename)
     * - Tries to verify file existence inside the extracted package (import mode).
     *
     * @param mixed $groupEntity
     */
    private function restoreAnnouncementAttachments(
        int $sourceId,
        object $payload,
        CAnnouncement $announcement,
        CourseEntity $courseEntity,
        ?Session $sessionEntity,
        $groupEntity,
        string $originPath,
        EntityManagerInterface $em
    ): int {
        if ($this->isDirectCopy()) {
            return $this->copyAttachments(
                $em->find(CAnnouncement::class, $sourceId),
                $announcement,
                $courseEntity,
                $sessionEntity,
                $em
            );
        }

        $created = 0;
        $attachments = [];

        $payloadData = [];
        if (isset($payload->obj) && \is_object($payload->obj)) {
            $payloadData = (array) $payload->obj;
        } else {
            $payloadData = (array) $payload;
        }

        $rawAttachments = $payloadData['attachments'] ?? ($payload->attachments ?? []);

        if ($rawAttachments instanceof Traversable) {
            $rawAttachments = iterator_to_array($rawAttachments);
        } elseif (\is_object($rawAttachments)) {
            $rawAttachments = get_object_vars($rawAttachments);
        }

        if (\is_array($rawAttachments)) {
            foreach ($rawAttachments as $row) {
                if ($row instanceof Traversable) {
                    $row = iterator_to_array($row);
                } elseif (\is_object($row)) {
                    $row = get_object_vars($row);
                }

                if (!\is_array($row)) {
                    continue;
                }

                $p = trim((string) ($row['path'] ?? ''));
                $f = trim((string) ($row['filename'] ?? ''));
                if ('' === $p || '' === $f) {
                    continue;
                }

                $attachments[] = [
                    'path' => $p,
                    'filename' => $f,
                    'size' => (int) ($row['size'] ?? 0),
                    'comment' => (string) ($row['comment'] ?? ''),
                    'asset_relpath' => (string) ($row['asset_relpath'] ?? ''),
                ];
            }
        }

        if (
            empty($attachments)
            && !empty($payloadData['attachment_path'] ?? $payload->attachment_path ?? null)
            && !empty($payloadData['attachment_filename'] ?? $payload->attachment_filename ?? null)
        ) {
            $attachments[] = [
                'path' => trim((string) ($payloadData['attachment_path'] ?? $payload->attachment_path ?? '')),
                'filename' => trim((string) ($payloadData['attachment_filename'] ?? $payload->attachment_filename ?? '')),
                'size' => (int) ($payloadData['attachment_size'] ?? $payload->attachment_size ?? 0),
                'comment' => (string) ($payloadData['attachment_comment'] ?? $payload->attachment_comment ?? ''),
                'asset_relpath' => '',
            ];
        }

        if (empty($attachments)) {
            $this->dlog('restore_announcements: no attachment descriptors found', [
                'dst_announcement_id' => (int) $announcement->getIid(),
                'has_payload_attachments' => isset($payloadData['attachments']) || isset($payload->attachments),
                'payload_attachments_type' => isset($payloadData['attachments'])
                    ? get_debug_type($payloadData['attachments'])
                    : (isset($payload->attachments) ? get_debug_type($payload->attachments) : 'null'),
            ]);

            return 0;
        }

        $existingByFilename = [];
        foreach ($announcement->getAttachments() as $existingAttachment) {
            if (!$existingAttachment instanceof CAnnouncementAttachment) {
                continue;
            }

            $filenameKey = trim((string) $existingAttachment->getFilename());
            if ('' !== $filenameKey) {
                $existingByFilename[$filenameKey] = true;
            }
        }

        $attachRepo = Container::getAnnouncementAttachmentRepository();

        foreach ($attachments as $row) {
            $p = trim((string) $row['path']);
            $f = trim((string) $row['filename']);
            if ('' === $p || '' === $f) {
                continue;
            }

            if (isset($existingByFilename[$f])) {
                $this->dlog('restore_announcements: attachment already exists, skipping', [
                    'dst_announcement_id' => (int) $announcement->getIid(),
                    'filename' => $f,
                ]);

                continue;
            }

            $sourceFile = $this->resolveAnnouncementAttachmentSourcePath($row, $originPath);

            if (null === $sourceFile) {
                $this->dlog('restore_announcements: attachment source missing', [
                    'dst_announcement_id' => (int) $announcement->getIid(),
                    'path' => $p,
                    'filename' => $f,
                    'originPath' => $originPath,
                    'assetRelPath' => (string) ($row['asset_relpath'] ?? ''),
                ]);

                continue;
            }

            $attachment = (new CAnnouncementAttachment())
                ->setFilename($f)
                ->setPath(uniqid('announce_', true))
                ->setComment((string) ($row['comment'] ?? ''))
                ->setAnnouncement($announcement)
                ->setSize((int) (($row['size'] ?? 0) ?: @filesize($sourceFile) ?: 0))
                ->setParent($announcement)
                ->addCourseLink($courseEntity, $sessionEntity, $groupEntity)
            ;

            $em->persist($attachment);
            $em->flush();

            $attachRepo->addFileFromPath($attachment, $f, $sourceFile);

            $announcement->addAttachment($attachment);
            $existingByFilename[$f] = true;
            $created++;

            $this->dlog('restore_announcements: attachment created', [
                'dst_announcement_id' => (int) $announcement->getIid(),
                'attachment_id' => (int) $attachment->getIid(),
                'filename' => $f,
                'sourceFile' => $sourceFile,
            ]);
        }

        return $created;
    }

    /**
     * Restore quizzes and their questions into the destination course.
     *
     * @param mixed $session_id
     * @param mixed $respect_base_content
     */
    public function restore_quizzes($session_id = 0, $respect_base_content = false): void
    {
        if (!$this->course->has_resources(RESOURCE_QUIZ)) {
            error_log('RESTORE_QUIZ: No quiz resources in backup.');

            return;
        }

        $em = Container::getEntityManager();
        $resources = $this->course->resources;

        /** @var CourseEntity $courseEntity */
        $courseEntity = $this->destinationCourse();

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $this->sessionOrCurrent((int) $session_id);

        // Safe wrapper around rewriteHtmlForCourse
        $rw = function (?string $html, string $dbgTag = 'QZ') use ($session_id) {
            if (null === $html || false === $html || '' === $html) {
                return '';
            }

            try {
                return $this->rewriteHtmlForCourse((string) $html, (int) $session_id, $dbgTag);
            } catch (Throwable $e) {
                error_log('RESTORE_QUIZ: rewriteHtmlForCourse failed: '.$e->getMessage());

                return (string) $html;
            }
        };

        // Backward compat alias for legacy key
        if (empty($this->course->resources[RESOURCE_QUIZQUESTION])
            && !empty($this->course->resources['Exercise_Question'])) {
            $this->course->resources[RESOURCE_QUIZQUESTION] = $this->course->resources['Exercise_Question'];
            $resources = $this->course->resources;
            error_log('RESTORE_QUIZ: Aliased Exercise_Question -> RESOURCE_QUIZQUESTION for restore.');
        }

        foreach ($resources[RESOURCE_QUIZ] as $id => $quizWrap) {
            if ((int) ($this->course->resources[RESOURCE_QUIZ][$id]->destination_id ?? 0) > 0) {
                $this->dlog('RESTORE_QUIZ: already mapped, skipping', ['src_quiz_id' => (int) $id]);

                continue;
            }
            $quiz = isset($quizWrap->obj) ? $quizWrap->obj : $quizWrap;

            // Rewrite HTML-bearing fields
            $description = $rw($quiz->description ?? '', 'QZ.desc');
            $textFinished = $rw($quiz->text_when_finished ?? '', 'QZ.done.ok');
            $textFinishedKo = $rw($quiz->text_when_finished_failure ?? '', 'QZ.done.ko');

            // Normalize dates
            $quiz->start_time = (property_exists($quiz, 'start_time') && '0000-00-00 00:00:00' !== $quiz->start_time)
                ? $quiz->start_time
                : null;
            $quiz->end_time = (property_exists($quiz, 'end_time') && '0000-00-00 00:00:00' !== $quiz->end_time)
                ? $quiz->end_time
                : null;

            global $_custom;
            if (!empty($_custom['exercises_clean_dates_when_restoring'])) {
                $quiz->start_time = null;
                $quiz->end_time = null;
            }

            if (-1 === (int) $id) {
                $this->course->resources[RESOURCE_QUIZ][$id]->destination_id = -1;
                error_log('RESTORE_QUIZ: Skipping virtual quiz (id=-1).');

                continue;
            }

            $linkSession = $respect_base_content
                ? $sessionEntity
                : (!empty($session_id) ? $sessionEntity : $this->sessionOrCurrent());

            $entity = (new CQuiz())
                ->setParent($courseEntity)
                ->addCourseLink($courseEntity, $linkSession, null)
                ->setTitle((string) ($quiz->title ?? ''))
                ->setDescription($description)
                ->setType(isset($quiz->quiz_type) ? (int) $quiz->quiz_type : (int) ($quiz->type ?? 0))
                ->setRandom((int) ($quiz->random ?? 0))
                ->setRandomAnswers((bool) ($quiz->random_answers ?? false))
                ->setResultsDisabled((int) ($quiz->results_disabled ?? 0))
                ->setMaxAttempt((int) ($quiz->max_attempt ?? 1))
                ->setFeedbackType((int) ($quiz->feedback_type ?? 0))
                ->setExpiredTime((int) ($quiz->expired_time ?? 0))
                ->setReviewAnswers((int) ($quiz->review_answers ?? 0))
                ->setRandomByCategory((int) ($quiz->random_by_category ?? 0))
                ->setTextWhenFinished($textFinished)
                ->setTextWhenFinishedFailure($textFinishedKo)
                ->setDisplayCategoryName((int) ($quiz->display_category_name ?? 0))
                ->setSaveCorrectAnswers(isset($quiz->save_correct_answers) ? (int) $quiz->save_correct_answers : 0)
                ->setPropagateNeg((int) ($quiz->propagate_neg ?? 0))
                ->setHideQuestionTitle((bool) ($quiz->hide_question_title ?? false))
                ->setHideQuestionType((bool) ($quiz->hide_question_type ?? false))
                ->setHideQuestionNumber((int) ($quiz->hide_question_number ?? 0))
                ->setPreventBackwards((int) ($quiz->prevent_backwards ?? 0))
                ->setShowPreviousButton((bool) ($quiz->show_previous_button ?? true))
                ->setHideAttemptsTable((bool) ($quiz->hide_attempts_table ?? false))
                ->setPageResultConfiguration((array) ($quiz->page_result_configuration ?? []))
                ->setDisplayChartDegreeCertainty((int) ($quiz->display_chart_degree_certainty ?? 0))
                ->setSendEmailChartDegreeCertainty((int) ($quiz->send_email_chart_degree_certainty ?? 0))
                ->setNotDisplayBalancePercentageCategorieQuestion((int) ($quiz->not_display_balance_percentage_categorie_question ?? 0))
                ->setDisplayChartDegreeCertaintyCategory((int) ($quiz->display_chart_degree_certainty_category ?? 0))
                ->setGatherQuestionsCategories((int) ($quiz->gather_questions_categories ?? 0))
                ->setDuration(isset($quiz->duration) ? (int) $quiz->duration : null)
                ->setStartTime(!empty($quiz->start_time) ? new DateTime((string) $quiz->start_time) : null)
                ->setEndTime(!empty($quiz->end_time) ? new DateTime((string) $quiz->end_time) : null)
            ;

            if (isset($quiz->access_condition) && '' !== (string) $quiz->access_condition) {
                $entity->setAccessCondition($rw((string) $quiz->access_condition, 'QZ.access'));
            }
            if (isset($quiz->pass_percentage) && '' !== (string) $quiz->pass_percentage && null !== $quiz->pass_percentage) {
                $entity->setPassPercentage((int) $quiz->pass_percentage);
            }
            if (isset($quiz->question_selection_type) && '' !== (string) $quiz->question_selection_type && null !== $quiz->question_selection_type) {
                $entity->setQuestionSelectionType((int) $quiz->question_selection_type);
            }
            if ('true' === Container::getSettingsManager()->getSetting('exercise.allow_notification_setting_per_exercise', true)) {
                $entity->setNotifications((string) ($quiz->notifications ?? ''));
            }
            if (isset($quiz->autolaunch)) {
                $entity->setAutoLaunch((bool) $quiz->autolaunch);
            }

            $em->persist($entity);
            $em->flush();

            $newQuizId = (int) $entity->getIid();
            $this->course->resources[RESOURCE_QUIZ][$id]->destination_id = $newQuizId;

            $qCount = isset($quiz->question_ids) ? \count((array) $quiz->question_ids) : 0;
            $order = 0;
            if (!empty($quiz->question_ids)) {
                foreach ($quiz->question_ids as $index => $question_id) {
                    $qid = $this->restore_quiz_question((int) $question_id, (int) $session_id);
                    if (!$qid) {
                        error_log('RESTORE_QUIZ: restore_quiz_question returned 0 for src_question_id='.(int) $question_id);

                        continue;
                    }

                    $question_order = !empty($quiz->question_orders[$index])
                        ? (int) $quiz->question_orders[$index]
                        : $order;

                    $order++;

                    $questionEntity = $em->getRepository(CQuizQuestion::class)->find($qid);
                    if (!$questionEntity) {
                        error_log('RESTORE_QUIZ: Question entity not found after insert. qid='.(int) $qid);

                        continue;
                    }

                    $rel = (new CQuizRelQuestion())
                        ->setQuiz($entity)
                        ->setQuestion($questionEntity)
                        ->setQuestionOrder($question_order)
                    ;

                    $em->persist($rel);
                    $em->flush();
                }
            } else {
                error_log('RESTORE_QUIZ: No questions bound to quiz src_id='.(int) $id.' (title="'.(string) ($quiz->title ?? '').'").');
            }

            $this->restoreQuizQuestionCategoryCounts($entity, $quiz, $courseEntity, $linkSession);
        }
    }

    private function restoreQuestionCategoriesForQuestion(
        CQuizQuestion $questionEntity,
        object $question,
        CourseEntity $courseEntity,
        ?SessionEntity $sessionEntity
    ): void {
        $categories = $question->categories ?? [];
        if (!is_iterable($categories)) {
            return;
        }

        $em = Container::getEntityManager();
        $hasChanges = false;

        foreach ($categories as $categoryData) {
            $category = $this->restoreQuizQuestionCategoryFromBackup($categoryData, $courseEntity, $sessionEntity);
            if (!$category instanceof CQuizQuestionCategory) {
                continue;
            }

            $questionEntity->addCategory($category);
            $hasChanges = true;
        }

        if (!$hasChanges) {
            return;
        }

        $em->persist($questionEntity);
        $em->flush();
    }

    private function restoreQuizQuestionCategoryCounts(
        CQuiz $quizEntity,
        object $quiz,
        CourseEntity $courseEntity,
        ?SessionEntity $sessionEntity
    ): void {
        $counts = $quiz->question_category_counts ?? [];
        if (!is_iterable($counts)) {
            return;
        }

        $em = Container::getEntityManager();

        foreach ($counts as $countData) {
            $row = $this->backupDataToArray($countData);
            $sourceCategoryId = (int) ($row['category_id'] ?? $row['id'] ?? $row['iid'] ?? 0);
            $countQuestions = (int) ($row['count_questions'] ?? -1);

            $category = null;
            if ($sourceCategoryId > 0 && isset($this->quizQuestionCategoryMap[$sourceCategoryId])) {
                $category = $em->getRepository(CQuizQuestionCategory::class)->find($this->quizQuestionCategoryMap[$sourceCategoryId]);
            }

            if (!$category instanceof CQuizQuestionCategory) {
                $category = $this->restoreQuizQuestionCategoryFromBackup($row, $courseEntity, $sessionEntity);
            }

            if (!$category instanceof CQuizQuestionCategory) {
                continue;
            }

            $existing = $em->getRepository(CQuizRelQuestionCategory::class)->findOneBy([
                'quiz' => $quizEntity,
                'category' => $category,
            ]);

            if ($existing instanceof CQuizRelQuestionCategory) {
                $existing->setCountQuestions($countQuestions);
                $em->persist($existing);

                continue;
            }

            $relCategory = (new CQuizRelQuestionCategory())
                ->setQuiz($quizEntity)
                ->setCategory($category)
                ->setCountQuestions($countQuestions)
            ;

            $em->persist($relCategory);
        }

        $em->flush();
    }

    private function restoreQuizQuestionCategoryFromBackup(
        mixed $categoryData,
        CourseEntity $courseEntity,
        ?SessionEntity $sessionEntity
    ): ?CQuizQuestionCategory {
        $row = $this->backupDataToArray($categoryData);
        $sourceCategoryId = (int) ($row['id'] ?? $row['category_id'] ?? $row['iid'] ?? 0);

        if ($sourceCategoryId > 0 && isset($this->quizQuestionCategoryMap[$sourceCategoryId])) {
            $existingMapped = Container::getEntityManager()
                ->getRepository(CQuizQuestionCategory::class)
                ->find($this->quizQuestionCategoryMap[$sourceCategoryId])
            ;

            if ($existingMapped instanceof CQuizQuestionCategory) {
                return $existingMapped;
            }
        }

        $title = trim((string) ($row['title'] ?? $row['name'] ?? ''));
        if ('' === $title) {
            return null;
        }

        $description = (string) ($row['description'] ?? '');
        $category = $this->findExistingQuizQuestionCategory($title, $courseEntity, $sessionEntity);

        if (!$category instanceof CQuizQuestionCategory) {
            $category = (new CQuizQuestionCategory())
                ->setParent($courseEntity)
                ->addCourseLink($courseEntity, $sessionEntity, null)
                ->setTitle($title)
                ->setDescription($description)
            ;

            $em = Container::getEntityManager();
            $em->persist($category);
            $em->flush();
        }

        if ($sourceCategoryId > 0) {
            $this->quizQuestionCategoryMap[$sourceCategoryId] = (int) $category->getIid();
        }

        return $category;
    }

    private function findExistingQuizQuestionCategory(
        string $title,
        CourseEntity $courseEntity,
        ?SessionEntity $sessionEntity
    ): ?CQuizQuestionCategory {
        $qb = Container::getEntityManager()->createQueryBuilder();

        $qb
            ->select('category')
            ->from(CQuizQuestionCategory::class, 'category')
            ->innerJoin('category.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('category.title = :title')
            ->andWhere('links.course = :course')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('title', $title)
            ->setParameter('course', $courseEntity)
            ->setMaxResults(1)
        ;

        if ($sessionEntity instanceof SessionEntity) {
            $qb
                ->andWhere('links.session = :session')
                ->setParameter('session', $sessionEntity)
            ;
        } else {
            $qb->andWhere('links.session IS NULL');
        }

        $result = $qb->getQuery()->getOneOrNullResult();

        return $result instanceof CQuizQuestionCategory ? $result : null;
    }

    private function backupDataToArray(mixed $data): array
    {
        if (\is_array($data)) {
            return $data;
        }

        if (!\is_object($data)) {
            return [];
        }

        $row = get_object_vars($data);

        if (isset($data->obj) && \is_object($data->obj)) {
            $row = array_merge(get_object_vars($data->obj), $row);
            unset($row['obj']);
        }

        return $row;
    }

    /**
     * Restore quiz-questions. Returns new question IID.
     *
     * @param mixed $id
     */
    public function restore_quiz_question($id, int $session_id = 0)
    {
        $em = Container::getEntityManager();
        $resources = $this->course->resources;

        if (empty($resources[RESOURCE_QUIZQUESTION]) && !empty($resources['Exercise_Question'])) {
            $resources[RESOURCE_QUIZQUESTION] = $this->course->resources[RESOURCE_QUIZQUESTION]
                = $this->course->resources['Exercise_Question'];
        }

        $wrapper = $resources[RESOURCE_QUIZQUESTION][$id] ?? null;
        if (!\is_object($wrapper)) {
            return 0;
        }

        // Use destination_id as restore marker.
        $alreadyRestored = (int) ($this->course->resources[RESOURCE_QUIZQUESTION][$id]->destination_id ?? 0);
        if ($alreadyRestored > 0) {
            return $alreadyRestored;
        }

        /** @var CourseEntity $courseEntity */
        $courseEntity = $this->destinationCourse();

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $this->sessionOrCurrent((int) $session_id);

        // Use the wrapped object when available.
        $question = isset($wrapper->obj) ? $wrapper->obj : $wrapper;

        $rawQuestion = (string) ($question->question ?? '');
        $rawDescription = (string) ($question->description ?? '');
        $rawFeedback = (string) ($question->feedback ?? '');
        $rawExtra = (string) ($question->extra ?? '');

        // Safe wrapper around HTML rewriting.
        $rewriteHtml = function (?string $html, string $tag = 'QZ.Q') use ($session_id) {
            if (null === $html || false === $html || '' === $html) {
                return '';
            }

            try {
                return $this->rewriteHtmlForCourse((string) $html, (int) $session_id, $tag);
            } catch (Throwable $e) {
                return (string) $html;
            }
        };

        // Rewrite question content fields.
        $questionText = $rewriteHtml($rawQuestion, 'QZ.Q.text');
        $descriptionText = $rewriteHtml($rawDescription, 'QZ.Q.desc');
        $feedbackText = $rewriteHtml($rawFeedback, 'QZ.Q.feedback');
        $extraText = $rewriteHtml($rawExtra, 'QZ.Q.extra');

        // Resolve question picture mapping.
        $newImageId = '';
        if (!empty($question->picture)) {
            if (isset($resources[RESOURCE_DOCUMENT]['image_quiz'][$question->picture])) {
                $newImageId = (string) $resources[RESOURCE_DOCUMENT]['image_quiz'][$question->picture]['destination_id'];
            } elseif (isset($resources[RESOURCE_DOCUMENT][$question->picture])) {
                $newImageId = (string) $resources[RESOURCE_DOCUMENT][$question->picture]->destination_id;
            }
        }

        $questionType = (int) ($question->quiz_type ?? $question->type ?? 0);

        $entity = (new CQuizQuestion())
            ->setParent($courseEntity)
            ->addCourseLink($courseEntity, $sessionEntity, null)
            ->setQuestion((string) $questionText)
            ->setDescription((string) $descriptionText)
            ->setPonderation((float) ($question->ponderation ?? 0))
            ->setPosition((int) ($question->position ?? 1))
            ->setType($questionType)
            ->setPicture((string) $newImageId)
            ->setLevel((int) ($question->level ?? 1))
            ->setExtra((string) $extraText)
            ->setFeedback((string) $feedbackText)
            ->setQuestionCode((string) ($question->question_code ?? ''))
            ->setDuration(isset($question->duration) ? (int) $question->duration : null)
            ->setParentMediaId(isset($question->parent_media_id) ? (int) $question->parent_media_id : null)
        ;

        $em->persist($entity);
        $em->flush();

        $this->restoreQuestionCategoriesForQuestion($entity, $question, $courseEntity, $sessionEntity);

        $newId = (int) $entity->getIid();
        if (!$newId) {
            return 0;
        }

        $answers = (array) ($question->answers ?? []);

        // Prepare remapping for matching question families.
        $isMatchingFamily = \in_array($questionType, [DRAGGABLE, MATCHING, MATCHING_DRAGGABLE], true);
        $correctMapDestinationToSource = [];
        $sourceAnswersById = [];
        $destinationAnswersByIdText = [];

        if ($isMatchingFamily) {
            foreach ($answers as $answerData) {
                if (isset($answerData['id'])) {
                    $sourceAnswersById[(int) $answerData['id']] = $rewriteHtml($answerData['answer'] ?? '', 'QZ.Q.ans.all');
                }
            }
        }

        foreach ($answers as $answerData) {
            $answerText = $rewriteHtml($answerData['answer'] ?? '', 'QZ.Q.ans');
            $commentText = $rewriteHtml($answerData['comment'] ?? '', 'QZ.Q.ans.cmt');

            $answerEntity = (new CQuizAnswer())
                ->setQuestion($entity)
                ->setAnswer((string) $answerText)
                ->setComment((string) $commentText)
                ->setPonderation((float) ($answerData['ponderation'] ?? 0))
                ->setPosition((int) ($answerData['position'] ?? 0))
                ->setHotspotCoordinates(isset($answerData['hotspot_coordinates']) ? (string) $answerData['hotspot_coordinates'] : null)
                ->setHotspotType(isset($answerData['hotspot_type']) ? (string) $answerData['hotspot_type'] : null)
            ;

            if (isset($answerData['correct']) && null !== $answerData['correct'] && '' !== (string) $answerData['correct']) {
                $answerEntity->setCorrect((int) $answerData['correct']);
            }

            $em->persist($answerEntity);
            $em->flush();

            if ($isMatchingFamily) {
                $destinationAnswerId = (int) $answerEntity->getIid();
                $correctMapDestinationToSource[$destinationAnswerId] = $answerData['correct'] ?? null;
                $destinationAnswersByIdText[$destinationAnswerId] = (string) $answerText;
            }
        }

        // Remap matching references to the new destination answer IDs.
        if ($isMatchingFamily && !empty($correctMapDestinationToSource)) {
            foreach ($entity->getAnswers() as $destinationAnswer) {
                $destinationAnswerId = (int) $destinationAnswer->getIid();
                $sourceReference = $correctMapDestinationToSource[$destinationAnswerId] ?? null;

                if (null === $sourceReference) {
                    continue;
                }

                $sourceReference = (int) $sourceReference;
                if (!isset($sourceAnswersById[$sourceReference])) {
                    continue;
                }

                $needle = $sourceAnswersById[$sourceReference];
                $newDestinationCorrectId = null;

                foreach ($destinationAnswersByIdText as $candidateId => $text) {
                    if ($text === $needle) {
                        $newDestinationCorrectId = (int) $candidateId;

                        break;
                    }
                }

                if (null !== $newDestinationCorrectId) {
                    $destinationAnswer->setCorrect((int) $newDestinationCorrectId);
                    $em->persist($destinationAnswer);
                }
            }

            $em->flush();
        }

        // Restore options for MULTIPLE_ANSWER_TRUE_FALSE questions.
        if (\defined('MULTIPLE_ANSWER_TRUE_FALSE') && MULTIPLE_ANSWER_TRUE_FALSE === $questionType) {
            $newOptionIdsByOldId = [];
            $options = $question->question_options ?? [];

            if (is_iterable($options)) {
                foreach ($options as $optionItem) {
                    $oldId = null;
                    $name = '';
                    $position = 0;

                    if (\is_array($optionItem)) {
                        $oldId = isset($optionItem['id']) ? (int) $optionItem['id'] : null;
                        $name = (string) ($optionItem['name'] ?? '');
                        $position = (int) ($optionItem['position'] ?? 0);
                    } elseif (\is_object($optionItem)) {
                        $optionObject = $optionItem->obj ?? $optionItem;
                        $oldId = isset($optionObject->id) ? (int) $optionObject->id : null;
                        $name = (string) ($optionObject->name ?? '');
                        $position = (int) ($optionObject->position ?? 0);
                    }

                    if (null === $oldId) {
                        continue;
                    }

                    $optionTitle = $rewriteHtml($name, 'QZ.Q.opt');

                    $optionEntity = (new CQuizQuestionOption())
                        ->setQuestion($entity)
                        ->setTitle((string) $optionTitle)
                        ->setPosition((int) $position)
                    ;

                    $em->persist($optionEntity);
                    $em->flush();

                    $newOptionIdsByOldId[$oldId] = (int) $optionEntity->getIid();
                }

                foreach ($entity->getAnswers() as $destinationAnswer) {
                    $correct = $destinationAnswer->getCorrect();
                    if (null !== $correct && isset($newOptionIdsByOldId[(int) $correct])) {
                        $destinationAnswer->setCorrect((int) $newOptionIdsByOldId[(int) $correct]);
                        $em->persist($destinationAnswer);
                    }
                }

                $em->flush();
            }
        }

        $this->course->resources[RESOURCE_QUIZQUESTION][$id]->destination_id = $newId;

        return $newId;
    }

    /**
     * Restore surveys from backup into the destination course.
     *
     * @param mixed $sessionId
     */
    public function restore_surveys($sessionId = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_SURVEY)) {
            return;
        }

        $em = Container::getEntityManager();
        $surveyRepo = Container::getSurveyRepository();

        /** @var CourseEntity $courseEntity */
        $courseEntity = $this->destinationCourse();

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;

        $sid = (int) ($sessionEntity?->getId() ?? 0);

        $rewrite = function (?string $html, string $tag = '') use ($sid) {
            if (null === $html || '' === $html) {
                return '';
            }

            return $this->rewriteHtmlForCourse((string) $html, $sid, $tag);
        };

        $resources = $this->course->resources;

        foreach ($resources[RESOURCE_SURVEY] as $legacySurveyId => $surveyWrap) {
            if (isset($surveyWrap->destination_id) && (int) $surveyWrap->destination_id > 0) {
                continue;
            }

            // Prefer payload in ->obj when present (consistent with other tools)
            $surveyObj = (isset($surveyWrap->obj) && \is_object($surveyWrap->obj)) ? $surveyWrap->obj : $surveyWrap;

            try {
                $code = trim((string) ($surveyObj->code ?? ''));
                $lang = trim((string) ($surveyObj->lang ?? ''));

                $rawTitleHtml = $rewrite(
                    $surveyObj->title
                    ?? $surveyObj->name
                    ?? '',
                    ':survey.title'
                );

                // Flattens to plain text, but keeps mce-translatehtml language blocks
                // intact (protected via placeholder) so multilingual markers survive
                // restore/copy instead of being destroyed by the bare strip_tags() below.
                $normalizeSurveyText = static function (?string $value): string {
                    $value = (string) $value;

                    $protectedBlocks = [];
                    $value = preg_replace_callback(
                        '#<(div|span)\b[^>]*\bclass\s*=\s*(["\'])[^"\']*\bmce-translatehtml\b[^"\']*\2[^>]*>.*?</\1>#is',
                        static function (array $matches) use (&$protectedBlocks): string {
                            // U+E000 (Private Use Area) survives strip_tags()/html_entity_decode()/\s+
                            // collapsing untouched, unlike NUL bytes which strip_tags() silently drops.
                            $token = "\u{E000}MCE_TRANSLATEHTML_".\count($protectedBlocks)."\u{E000}";
                            $protectedBlocks[$token] = $matches[0];

                            return $token;
                        },
                        $value
                    ) ?? $value;

                    $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
                    $text = trim($text);

                    return [] === $protectedBlocks ? $text : strtr($text, $protectedBlocks);
                };

                $title = $normalizeSurveyText($rawTitleHtml);
                if ('' === $title) {
                    $title = 'Survey '.(int) $legacySurveyId;
                }

                if ('' === $code) {
                    $baseCode = mb_strtolower($title, 'UTF-8');
                    $baseCode = preg_replace('/[^a-z0-9]+/i', '_', $baseCode) ?? $baseCode;
                    $baseCode = trim($baseCode, '_');

                    if ('' === $baseCode) {
                        $baseCode = 'survey_'.(int) $legacySurveyId;
                    }

                    $tryCode = $baseCode;
                    $i = 1;
                    while (!$this->is_survey_code_available($tryCode)) {
                        $tryCode = $baseCode.'_'.$i;
                        $i++;
                    }

                    $code = $tryCode;
                }

                $subtitle = $normalizeSurveyText($rewrite($surveyObj->subtitle ?? '', ':survey.subtitle'));
                $intro = $rewrite($surveyObj->intro ?? '', ':survey.intro');
                $surveyThanks = $rewrite(
                    $surveyObj->surveythanks
                    ?? $surveyObj->thanks
                    ?? '',
                    ':survey.thanks'
                );
                $inviteMail = $rewrite($surveyObj->invite_mail ?? '', ':survey.invite_mail');
                $reminderMail = $rewrite($surveyObj->reminder_mail ?? '', ':survey.reminder_mail');
                $mailSubject = $normalizeSurveyText($rewrite($surveyObj->mail_subject ?? '', ':survey.mail_subject'));

                $accessCondition = '';
                if (isset($surveyObj->access_condition) && '' !== (string) $surveyObj->access_condition) {
                    $accessCondition = $rewrite((string) $surveyObj->access_condition, ':survey.access_condition');
                }

                $onePerPage = !empty($surveyObj->one_question_per_page);
                $shuffle = isset($surveyObj->shuffle) ? (bool) $surveyObj->shuffle : (!empty($surveyObj->suffle));
                $anonymous = (string) ((int) ($surveyObj->anonymous ?? 0));

                try {
                    $creationDate = !empty($surveyObj->creation_date) ? new DateTime((string) $surveyObj->creation_date) : new DateTime();
                } catch (Throwable) {
                    $creationDate = new DateTime();
                }

                try {
                    $availFrom = !empty($surveyObj->avail_from) ? new DateTime((string) $surveyObj->avail_from) : null;
                } catch (Throwable) {
                    $availFrom = null;
                }

                try {
                    $availTill = !empty($surveyObj->avail_till) ? new DateTime((string) $surveyObj->avail_till) : null;
                } catch (Throwable) {
                    $availTill = null;
                }

                $visibleResults = isset($surveyObj->visible_results) ? (int) $surveyObj->visible_results : null;
                $resultsHiddenFromTeacher = isset($surveyObj->results_hidden_from_teacher)
                    ? (bool) $surveyObj->results_hidden_from_teacher
                    : false;
                $displayQuestionNumber = isset($surveyObj->display_question_number) ? (bool) $surveyObj->display_question_number : true;
                $surveyType = isset($surveyObj->survey_type) ? (int) $surveyObj->survey_type : null;
                $showFormProfile = isset($surveyObj->show_form_profile) ? (int) $surveyObj->show_form_profile : null;
                $formFields = isset($surveyObj->form_fields) ? (string) $surveyObj->form_fields : null;
                $duration = isset($surveyObj->duration) ? (int) $surveyObj->duration : null;
                $surveyVersion = isset($surveyObj->survey_version) ? (string) $surveyObj->survey_version : '';
                $isMandatory = isset($surveyObj->is_mandatory) ? (bool) $surveyObj->is_mandatory : false;

                $existing = null;

                try {
                    $candidate = $surveyRepo->findOneBy(['code' => $code, 'lang' => $lang]);
                    if ($candidate instanceof CSurvey) {
                        $link = $candidate->getFirstResourceLinkFromCourseSession($courseEntity, $sessionEntity);
                        if (null !== $link) {
                            $existing = $candidate;
                        }
                    }
                } catch (Throwable $e) {
                    $this->debug && error_log('COURSE_DEBUG: restore_surveys: duplicate check skipped: '.$e->getMessage());
                }

                if ($existing instanceof CSurvey) {
                    switch ($this->file_option) {
                        case FILE_SKIP:
                            $this->course->resources[RESOURCE_SURVEY][$legacySurveyId]->destination_id = (int) $existing->getIid();

                            continue 2;

                        case FILE_RENAME:
                            $base = '' !== $code ? $code.'_' : 'survey_';
                            $i = 1;
                            $try = $base.$i;
                            while (!$this->is_survey_code_available($try)) {
                                $try = $base.(++$i);
                            }
                            $code = $try;

                            break;

                        case FILE_OVERWRITE:
                            SurveyManager::deleteSurvey($existing);
                            $em->flush();

                            break;

                        default:
                            $this->course->resources[RESOURCE_SURVEY][$legacySurveyId]->destination_id = (int) $existing->getIid();

                            continue 2;
                    }
                }

                // --- Create survey ---
                $newSurvey = new CSurvey();
                $newSurvey
                    ->setCode($code)
                    ->setTitle($title)
                    ->setSubtitle($subtitle)
                    ->setLang($lang)
                    ->setIsShared((string) ($surveyObj->is_shared ?? '0'))
                    ->setTemplate((string) ($surveyObj->template ?? 'template'))
                    ->setIntro($intro)
                    ->setSurveythanks($surveyThanks)
                    ->setCreationDate($creationDate)
                    ->setInvited(0)
                    ->setAnswered(0)
                    ->setInviteMail((string) $inviteMail)
                    ->setReminderMail((string) $reminderMail)
                    ->setMailSubject((string) $mailSubject)
                    ->setOneQuestionPerPage($onePerPage)
                    ->setShuffle($shuffle)
                    ->setAnonymous($anonymous)
                    ->setDisplayQuestionNumber($displayQuestionNumber)
                    ->setResultsHiddenFromTeacher($resultsHiddenFromTeacher)
                    ->setIsMandatory($isMandatory)
                ;

                // Avoid setting "now" when null (entity setters default null->now).
                if ($availFrom instanceof DateTime) {
                    $newSurvey->setAvailFrom($availFrom);
                }
                if ($availTill instanceof DateTime) {
                    $newSurvey->setAvailTill($availTill);
                }

                if ('' !== $accessCondition) {
                    $newSurvey->setAccessCondition($accessCondition);
                }

                if ('' !== $surveyVersion) {
                    $newSurvey->setSurveyVersion($surveyVersion);
                }

                if (null !== $surveyType) {
                    $newSurvey->setSurveyType($surveyType);
                }
                if (null !== $showFormProfile) {
                    $newSurvey->setShowFormProfile($showFormProfile);
                }
                if (null !== $formFields) {
                    $newSurvey->setFormFields($formFields);
                }
                if (null !== $duration) {
                    $newSurvey->setDuration($duration);
                }
                if (null !== $visibleResults) {
                    $newSurvey->setVisibleResults($visibleResults);
                }

                // Required by AbstractResource::addCourseLink()
                $newSurvey->setParent($courseEntity);
                $newSurvey->addCourseLink($courseEntity, $sessionEntity);

                $em->persist($newSurvey);
                $em->flush();

                $newId = (int) $newSurvey->getIid();

                // Mark restored (this is the key to prevent second copy)
                $this->course->resources[RESOURCE_SURVEY][$legacySurveyId]->destination_id = $newId;

                // Restore questions
                $questionIds = \is_array($surveyObj->question_ids ?? null) ? $surveyObj->question_ids : [];
                if (empty($questionIds) && !empty($resources[RESOURCE_SURVEYQUESTION])) {
                    foreach ($resources[RESOURCE_SURVEYQUESTION] as $qid => $qWrap) {
                        $q = (isset($qWrap->obj) && \is_object($qWrap->obj)) ? $qWrap->obj : $qWrap;
                        if ((int) ($q->survey_id ?? 0) === (int) $legacySurveyId) {
                            $questionIds[] = (int) $qid;
                        }
                    }
                }

                $this->restoredSurveyQuestions = [];
                foreach ($questionIds as $legacyQid) {
                    $this->restore_survey_question((int) $legacyQid, $newId, $sid);
                }
                $this->linkConditionalSurveyQuestions($em);
            } catch (Throwable $e) {
                error_log('COURSE_DEBUG: restore_surveys: failed: '.$e->getMessage());
            }
        }
    }

    /**
     * A question that only shows after an answer of another one, once all of them exist.
     */
    private function linkConditionalSurveyQuestions(EntityManagerInterface $em): void
    {
        foreach ($this->restoredSurveyQuestions as $restored) {
            $parent = $this->restoredSurveyQuestions[$restored['parent']] ?? null;
            if (null === $parent) {
                continue;
            }
            $restored['question']->setParent($parent['question']);
            if (null !== $restored['position']) {
                $restored['question']->setParentOption($parent['options'][(int) $restored['position']] ?? null);
            }
        }
        $em->flush();
    }

    /**
     * Restore survey-questions. $survey_id is the NEW iid.
     *
     * @param mixed $id
     * @param mixed $survey_id
     */
    public function restore_survey_question($id, $survey_id, ?int $sid = null)
    {
        $resources = $this->course->resources;
        $qWrap = $resources[RESOURCE_SURVEYQUESTION][$id] ?? null;

        if (!$qWrap || !\is_object($qWrap)) {
            $this->debug && error_log("COURSE_DEBUG: restore_survey_question: legacy question $id not found.");

            return 0;
        }

        // No method_exists: use destination_id as restoration marker.
        if (isset($qWrap->destination_id) && (int) $qWrap->destination_id > 0) {
            return (int) $qWrap->destination_id;
        }

        $surveyRepo = Container::getSurveyRepository();
        $em = Container::getEntityManager();

        $survey = $surveyRepo->find((int) $survey_id);
        if (!$survey instanceof CSurvey) {
            $this->debug && error_log("COURSE_DEBUG: restore_survey_question: target survey $survey_id not found.");

            return 0;
        }

        $sid = (int) ($sid ?? Container::getCidReqHelper()->getSessionId());

        $rewrite = function (?string $html, string $tag = '') use ($sid) {
            if (null === $html || '' === $html) {
                return '';
            }

            return $this->rewriteHtmlForCourse((string) $html, $sid, $tag);
        };

        $q = (isset($qWrap->obj) && \is_object($qWrap->obj)) ? $qWrap->obj : $qWrap;

        $questionText = $rewrite($q->survey_question ?? '', ':survey.q');
        $commentText = $rewrite($q->survey_question_comment ?? '', ':survey.qc');

        try {
            $type = 'open';
            if (isset($q->survey_question_type) && '' !== (string) $q->survey_question_type) {
                $type = (string) $q->survey_question_type;
            } elseif (isset($q->type) && '' !== (string) $q->type) {
                $type = (string) $q->type;
            }

            $question = new CSurveyQuestion();
            $question
                ->setSurvey($survey)
                ->setSurveyQuestion((string) $questionText)
                ->setSurveyQuestionComment((string) $commentText)
                ->setType($type)
                ->setDisplay((string) ($q->display ?? 'vertical'))
                ->setSort((int) ($q->sort ?? 0))
                ->setIsMandatory((bool) ($q->is_required ?? false))
            ;

            if (isset($q->shared_question_id) && null !== $q->shared_question_id) {
                $question->setSharedQuestionId((int) $q->shared_question_id);
            }
            if (isset($q->max_value) && null !== $q->max_value) {
                $question->setMaxValue((int) $q->max_value);
            }

            $em->persist($question);
            $em->flush();

            // Options (value NOT NULL: default to 0 if missing)
            $answers = \is_array($q->answers ?? null) ? $q->answers : [];
            $options = [];
            foreach ($answers as $idx => $answer) {
                $optText = $rewrite($answer['option_text'] ?? '', ':survey.opt');
                $value = isset($answer['value']) && null !== $answer['value'] ? (int) $answer['value'] : 0;
                $sort = (int) ($answer['sort'] ?? ($idx + 1));

                $opt = new CSurveyQuestionOption();
                $opt
                    ->setSurvey($survey)
                    ->setQuestion($question)
                    ->setOptionText((string) $optText)
                    ->setSort($sort)
                    ->setValue($value)
                ;

                $em->persist($opt);
                $options[] = $opt;
            }
            $em->flush();

            $this->restoredSurveyQuestions[(int) ($q->source_question_id ?? $id)] = [
                'question' => $question,
                'options' => $options,
                'parent' => (int) ($q->parent_question_id ?? 0),
                'position' => $q->parent_option_position ?? null,
            ];

            $this->course->resources[RESOURCE_SURVEYQUESTION][$id]->destination_id = (int) $question->getIid();

            return (int) $question->getIid();
        } catch (Throwable $e) {
            error_log('COURSE_DEBUG: restore_survey_question: failed: '.$e->getMessage());

            return 0;
        }
    }

    public function restore_learnpath_category(int $sessionId = 0, bool $baseContent = false): void
    {
        if (!$this->course->has_resources(RESOURCE_LEARNPATH_CATEGORY)) {
            return;
        }

        $course = $this->destinationCourse();
        if (!$course instanceof CourseEntity) {
            throw new RuntimeException('Destination course not found while restoring learning path categories.');
        }

        $session = $sessionId > 0 ? Container::getSessionRepository()->find($sessionId) : null;
        $repository = Container::getLpCategoryRepository();
        $reuseExisting = true === ($this->tool_copy_settings['learnpath_category']['reuse_existing'] ?? false);

        foreach ($this->course->resources[RESOURCE_LEARNPATH_CATEGORY] as $id => $item) {
            if (!\is_object($item)) {
                continue;
            }

            $title = isset($item->object) && $item->object instanceof CLpCategory
                ? $item->object->getTitle()
                : ($item->title ?? $item->name ?? $item->obj->title ?? $item->obj->name ?? '');
            $title = trim((string) $title);
            if ('' === $title) {
                continue;
            }

            $category = null;
            if ($reuseExisting) {
                $courseNodeId = $course->getResourceNode()?->getId();
                foreach ($repository->findBy(['title' => $title]) as $candidate) {
                    if (!$candidate instanceof CLpCategory) {
                        continue;
                    }

                    $node = $candidate->getResourceNode();
                    if (null === $node || $node->getParent()?->getId() !== $courseNodeId) {
                        continue;
                    }

                    foreach ($node->getResourceLinks() as $link) {
                        if ($link->getCourse() === $course
                            && $link->getSession() === $session
                            && null === $link->getGroup()) {
                            $category = $candidate;

                            break 2;
                        }
                    }
                }
            }

            if (null === $category) {
                $category = (new CLpCategory())->setTitle($title);
                $category->setParent($course);
                $category->addCourseLink($course, $session);
                $repository->create($category);
            }

            $item->destination_id = (int) $category->getIid();
        }
    }

    /**
     * Restore SCORM ZIPs under Documents (Learning paths) for traceability.
     * Accepts real zips and on-the-fly temporary ones (temp will be deleted after upload).
     */
    public function restore_scorm_documents(): void
    {
        try {
            $this->attachScormPackages();
        } finally {
            $this->removeScormLearningPathsWithoutPackage();
        }
    }

    /**
     * Gives each restored SCORM learning path its package, and keeps a copy of the zip among the course
     * documents. Each package is handled on its own: an error on one (a storage folder that cannot be
     * written, for instance) must not leave the following learning paths without theirs.
     */
    private function attachScormPackages(): void
    {
        if ('true' !== Container::getSettingsManager()->getSetting('lp.allow_import_scorm_package_in_course_builder', true)) {
            return;
        }

        $logp = 'RESTORE_SCORM_ZIP: ';

        $getBucket = function (string $type) {
            if (!empty($this->course->resources[$type]) && \is_array($this->course->resources[$type])) {
                return $this->course->resources[$type];
            }
            foreach ($this->course->resources ?? [] as $k => $v) {
                if (\is_string($k) && strtolower($k) === strtolower($type) && \is_array($v)) {
                    return $v;
                }
            }

            return [];
        };

        $normalizeLpPath = function (?string $rawPath, ?string $fallbackTitle = null): string {
            $path = trim(str_replace('\\', '/', (string) $rawPath));
            $path = preg_replace('#/\.?$#', '', $path) ?? $path;
            $path = trim($path, '/');

            if (str_starts_with($path, 'document/scorm/')) {
                $path = substr($path, \strlen('document/scorm/'));
            } elseif (str_starts_with($path, 'documents/scorm/')) {
                $path = substr($path, \strlen('documents/scorm/'));
            } elseif (str_starts_with($path, 'scorm/')) {
                $path = substr($path, \strlen('scorm/'));
            }

            $path = trim($path, '/');

            if ('' === $path) {
                $path = trim(str_replace('\\', '/', (string) $fallbackTitle), '/');
            }

            return $path;
        };

        $docRepo = Container::getDocumentRepository();
        $lpRepo = Container::getLpRepository();

        /** @var AssetRepository $assetRepo */
        $assetRepo = Container::$container->get(AssetRepository::class);

        $em = Container::getEntityManager();

        $courseInfo = $this->destination_course_info;
        if (empty($courseInfo) || empty($courseInfo['real_id'])) {
            error_log($logp.'missing courseInfo/real_id');

            return;
        }

        $courseEntity = Container::getCourseRepository()->find((int) $courseInfo['real_id']);
        if (!$courseEntity) {
            error_log($logp.'destination course not found');

            return;
        }

        $sid = property_exists($this, 'current_session_id') ? (int) $this->current_session_id : 0;
        $session = $this->sessionOrCurrent((int) $sid);

        $entries = [];

        $scormBucket = $getBucket(RESOURCE_SCORM);
        foreach ($scormBucket as $sc) {
            $entries[] = $sc;
        }

        $lpBucket = $getBucket(RESOURCE_LEARNPATH);
        foreach ($lpBucket as $srcLpId => $lpObj) {
            $lpType = (int) ($lpObj->lp_type ?? $lpObj->type ?? 1);
            if (CLp::SCORM_TYPE === $lpType) {
                $entries[] = (object) [
                    'source_lp_id' => (int) $srcLpId,
                    'lp_id_dest' => (int) ($lpObj->destination_id ?? 0),
                    'path' => (string) ($lpObj->path ?? ''),
                    'name' => (string) ($lpObj->title ?? $lpObj->name ?? ''),
                ];
            }
        }

        if (empty($entries)) {
            return;
        }

        $lpTop = $docRepo->ensureLearningPathSystemFolder($courseEntity, $session);
        $seen = [];

        // A failed flush closes the entity manager. Reopen it and reload what the next packages use.
        $recover = function () use (&$em, &$courseEntity, &$session, &$lpTop, $docRepo, $courseInfo, $sid): void {
            $this->reopenEntityManagerIfClosed();
            $em = Container::getEntityManager();
            $courseEntity = Container::getCourseRepository()->find((int) $courseInfo['real_id']);
            $session = $this->sessionOrCurrent((int) $sid);
            $lpTop = $docRepo->ensureLearningPathSystemFolder($courseEntity, $session);
        };

        foreach ($entries as $sc) {
            $srcLpId = (int) ($sc->source_lp_id ?? 0);
            $pkg = $this->findScormPackageForEntry($sc);

            if (empty($pkg['zip'])) {
                error_log($logp.'No package (zip/folder) found for a SCORM entry');

                continue;
            }

            $zipAbs = $pkg['zip'];
            $zipTemp = (bool) ($pkg['temp'] ?? false);

            try {
                try {
                    $lpId = 0;
                    if (!empty($sc->lp_id_dest)) {
                        $lpId = (int) $sc->lp_id_dest;
                    } elseif ($srcLpId > 0 && !empty($lpBucket[$srcLpId]->destination_id)) {
                        $lpId = (int) $lpBucket[$srcLpId]->destination_id;
                    }

                    /** @var CLp|null $lpEntity */
                    $lpEntity = $lpId > 0 ? $lpRepo->find($lpId) : null;
                    if (!$lpEntity instanceof CLp) {
                        error_log($logp.'Destination LP not found for SCORM entry');

                        continue;
                    }

                    $lpTitle = trim((string) ($lpEntity->getTitle() ?? ''));
                    if ('' === $lpTitle) {
                        $lpTitle = trim((string) ($sc->name ?? 'Untitled'));
                    }
                    if ('' === $lpTitle) {
                        $lpTitle = 'Untitled';
                    }

                    $lpPath = $normalizeLpPath(
                        (string) ($lpEntity->getPath() ?? ($sc->path ?? '')),
                        $lpTitle
                    );

                    $dedupeKey = $lpId > 0 ? 'lp:'.$lpId : 'src:'.$srcLpId;
                    if (isset($seen[$dedupeKey])) {
                        continue;
                    }
                    $seen[$dedupeKey] = true;

                    $oldAsset = $lpEntity->getAsset();
                    if (null !== $oldAsset) {
                        if (FILE_SKIP === $this->file_option) {
                            error_log($logp."LP #{$lpId} already has asset, keeping existing one (SKIP)");
                        } else {
                            $lpEntity->setAsset(null);
                            $em->persist($lpEntity);
                            $em->flush();

                            $assetRepo->delete($oldAsset);
                        }
                    }

                    if (null === $lpEntity->getAsset()) {
                        $assetTitle = 'scorm_lp_'.$lpId;
                        $assetUpload = new UploadedFile(
                            $zipAbs,
                            basename($zipAbs),
                            'application/zip',
                            null,
                            true
                        );

                        $asset = (new Asset())
                            ->setCategory(Asset::SCORM)
                            ->setTitle($assetTitle)
                            ->setOriginalName(basename($zipAbs))
                            ->setMimeType('application/zip')
                            ->setCompressed(true)
                            ->setFile($assetUpload)
                        ;

                        $em->persist($asset);
                        $em->flush();

                        if ('' !== $lpPath) {
                            $assetRepo->unZipFile($asset, $lpPath);
                        } else {
                            $assetRepo->unZipFile($asset);
                        }

                        $lpEntity->setAsset($asset);
                        if ('' !== $lpPath) {
                            $lpEntity->setPath($lpPath);
                        }

                        $em->persist($lpEntity);
                        $em->flush();
                    }
                } catch (Throwable $e) {
                    error_log($logp.'Package not attached '.json_encode([
                        'source_lp_id' => $srcLpId,
                        'error' => $e->getMessage(),
                        'at' => $e->getFile().':'.$e->getLine(),
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    $recover();

                    continue;
                }

                // The copy among the documents is only a trace of the package: the learning path
                // already plays without it, so an error here is logged and the import goes on.
                try {
                    $cleanTitle = preg_replace('/\s+/', ' ', trim(str_replace(['/', '\\'], '-', (string) $lpTitle))) ?: 'Untitled';
                    $folderTitleBase = \sprintf('SCORM - %d - %s', $lpId ?: 0, $cleanTitle);
                    $folderTitle = $folderTitleBase;

                    $exists = $docRepo->findChildNodeByTitle($lpTop, $folderTitle);
                    if ($exists) {
                        if (FILE_SKIP === $this->file_option) {
                            continue;
                        }

                        if (FILE_RENAME === $this->file_option) {
                            $i = 1;
                            do {
                                $folderTitle = $folderTitleBase.' ('.$i.')';
                                $exists = $docRepo->findChildNodeByTitle($lpTop, $folderTitle);
                                $i++;
                            } while ($exists);
                        }

                        if (FILE_OVERWRITE === $this->file_option) {
                            $docRepo->purgeScormZip($courseEntity, $lpEntity);
                            $em->flush();
                        }
                    }

                    $traceUpload = new UploadedFile(
                        $zipAbs,
                        basename($zipAbs),
                        'application/zip',
                        null,
                        true
                    );

                    $lpFolder = $docRepo->ensureFolder(
                        $courseEntity,
                        $lpTop,
                        $folderTitle,
                        ResourceLink::VISIBILITY_DRAFT,
                        $session
                    );

                    $docRepo->createFileInFolder(
                        $courseEntity,
                        $lpFolder,
                        $traceUpload,
                        \sprintf('SCORM ZIP for LP #%d', $lpId),
                        ResourceLink::VISIBILITY_DRAFT,
                        $session
                    );
                    $em->flush();
                } catch (Throwable $e) {
                    error_log($logp.'Package copy not added to the documents '.json_encode([
                        'lp_id' => $lpId,
                        'error' => $e->getMessage(),
                        'at' => $e->getFile().':'.$e->getLine(),
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    $recover();
                }
            } finally {
                if ($zipTemp) {
                    @unlink($zipAbs);
                }
            }
        }
    }

    /**
     * Restore learnpaths with minimal dependencies hydration and robust path resolution.
     *
     * @param mixed $session_id
     * @param mixed $respect_base_content
     * @param mixed $destination_course_code
     */
    public function restore_learnpaths($session_id = 0, $respect_base_content = false, $destination_course_code = ''): void
    {
        // Ensure we have a resources snapshot (either internal or from the course)
        $this->ensureDepsBagsFromSnapshot();
        $all = $this->getAllResources(); // Uses snapshot if available

        $docBag = $all[RESOURCE_DOCUMENT] ?? [];
        $quizBag = $all[RESOURCE_QUIZ] ?? [];
        $linkBag = $all[RESOURCE_LINK] ?? [];
        $survBag = $all[RESOURCE_SURVEY] ?? [];
        $workBag = $all[RESOURCE_WORK] ?? [];
        $forumB = $all['forum'] ?? [];

        $this->dlog('LP: deps (after ensure/snapshot)', [
            'document' => \count($docBag),
            'quiz' => \count($quizBag),
            'link' => \count($linkBag),
            'assignment' => \count($workBag),
            'survey' => \count($survBag),
            'forum' => \count($forumB),
        ]);

        // Quick exit if no LPs selected
        $lpBag = $this->course->resources[RESOURCE_LEARNPATH] ?? [];
        if (empty($lpBag)) {
            $this->dlog('LP: nothing to restore (bag is empty).');

            return;
        }

        // Full snapshot to lookup deps without forcing user selection
        // Must be available BEFORE filtering in the import controller (controller already forwards it).
        $all = $this->getAllResources();

        // Map normalized resource types to bags (no extra validations)
        $type2bags = [
            'document' => ['document', RESOURCE_DOCUMENT],
            'video' => ['document', RESOURCE_DOCUMENT],
            'quiz' => ['quiz', RESOURCE_QUIZ],
            'exercise' => ['quiz', RESOURCE_QUIZ],
            'link' => ['link', RESOURCE_LINK],
            'weblink' => ['link', RESOURCE_LINK],
            'url' => ['link', RESOURCE_LINK],
            'work' => ['works', RESOURCE_WORK],
            'assignment' => ['works', RESOURCE_WORK],
            'student_publication' => ['works', RESOURCE_WORK],
            'survey' => ['survey', RESOURCE_SURVEY],
            'forum' => ['forum', 'forum'],
            // scorm/sco are not resolved here
        ];

        // ID collectors per dependency kind
        $need = [
            RESOURCE_DOCUMENT => [],
            RESOURCE_QUIZ => [],
            RESOURCE_LINK => [],
            RESOURCE_WORK => [],
            RESOURCE_SURVEY => [],
            'forum' => [],
        ];

        $takeId = static function ($v) {
            if (null === $v || '' === $v) {
                return null;
            }

            return ctype_digit((string) $v) ? (int) $v : null;
        };

        // Collect deps from LP items
        foreach ($lpBag as $srcLpId => $lpWrap) {
            $items = \is_array($lpWrap->items ?? null) ? $lpWrap->items : [];
            foreach ($items as $it) {
                $itype = strtolower((string) ($it['item_type'] ?? ''));
                $raw = $it['path'] ?? ($it['ref'] ?? ($it['identifierref'] ?? ''));
                $id = $takeId($raw);

                if (null === $id) {
                    continue;
                }
                if (!isset($type2bags[$itype])) {
                    continue;
                }

                [, $bag] = $type2bags[$itype];
                $need[$bag][$id] = true;
            }
        }

        // Collect deps from linked_resources (export helper)
        foreach ($lpBag as $srcLpId => $lpWrap) {
            $linked = \is_array($lpWrap->linked_resources ?? null) ? $lpWrap->linked_resources : [];
            foreach ($linked as $k => $ids) {
                $kk = strtolower((string) $k);
                if (isset($type2bags[$kk])) {
                    [, $bag] = $type2bags[$kk];
                } else {
                    // Sometimes exporter uses bag names directly (document/quiz/link/works/survey/forum)
                    $bag = $kk;
                }

                if (!isset($need[$bag])) {
                    continue;
                }
                if (!\is_array($ids)) {
                    continue;
                }

                foreach ($ids as $legacyId) {
                    $id = $takeId($legacyId);
                    if (null !== $id) {
                        $need[$bag][$id] = true;
                    }
                }
            }
        }

        // Build minimal bags from the snapshot using ONLY needed IDs.
        // Match bag key OR source_id fields so Moodle-imported sequential keys still resolve.
        $filterBag = static function (array $sourceBag, array $idSet): array {
            if (empty($idSet)) {
                return [];
            }
            $out = [];
            foreach ($idSet as $legacyId => $_) {
                $legacyId = (int) $legacyId;
                if ($legacyId <= 0) {
                    continue;
                }
                if (isset($sourceBag[$legacyId])) {
                    $out[$legacyId] = $sourceBag[$legacyId];

                    continue;
                }
                foreach ($sourceBag as $key => $wrap) {
                    if (!\is_object($wrap)) {
                        continue;
                    }
                    $candidates = [
                        (int) $key,
                        (int) ($wrap->source_id ?? 0),
                        (int) ($wrap->id ?? 0),
                        (int) ($wrap->iid ?? 0),
                    ];
                    if (isset($wrap->obj) && \is_object($wrap->obj)) {
                        $candidates[] = (int) ($wrap->obj->source_id ?? 0);
                        $candidates[] = (int) ($wrap->obj->id ?? 0);
                        $candidates[] = (int) ($wrap->obj->iid ?? 0);
                        $candidates[] = (int) ($wrap->obj->source_moduleid ?? 0);
                    }
                    if (\in_array($legacyId, $candidates, true)) {
                        $out[$key] = $wrap;

                        break;
                    }
                }
            }

            return $out;
        };

        // Inject minimal bags only if the selected set didn't include them.
        if (!isset($this->course->resources[RESOURCE_DOCUMENT])) {
            $src = $all[RESOURCE_DOCUMENT] ?? [];
            $this->course->resources[RESOURCE_DOCUMENT] = $filterBag($src, $need[RESOURCE_DOCUMENT]);
        }
        if (!isset($this->course->resources[RESOURCE_QUIZ])) {
            $src = $all[RESOURCE_QUIZ] ?? [];
            $this->course->resources[RESOURCE_QUIZ] = $filterBag($src, $need[RESOURCE_QUIZ]);
            if (!empty($this->course->resources[RESOURCE_QUIZ]) && !isset($this->course->resources[RESOURCE_QUIZQUESTION])) {
                $this->course->resources[RESOURCE_QUIZQUESTION] =
                    $all[RESOURCE_QUIZQUESTION] ?? ($all['Exercise_Question'] ?? []);
            }
        }
        if (!isset($this->course->resources[RESOURCE_LINK])) {
            $src = $all[RESOURCE_LINK] ?? [];
            $this->course->resources[RESOURCE_LINK] = $filterBag($src, $need[RESOURCE_LINK]);
            if (!isset($this->course->resources[RESOURCE_LINKCATEGORY]) && isset($all[RESOURCE_LINKCATEGORY])) {
                $this->course->resources[RESOURCE_LINKCATEGORY] = $all[RESOURCE_LINKCATEGORY];
            }
        }
        if (!isset($this->course->resources[RESOURCE_WORK])) {
            $src = $all[RESOURCE_WORK] ?? [];
            $this->course->resources[RESOURCE_WORK] = $filterBag($src, $need[RESOURCE_WORK]);
        }
        if (!isset($this->course->resources[RESOURCE_SURVEY])) {
            $src = $all[RESOURCE_SURVEY] ?? [];
            $this->course->resources[RESOURCE_SURVEY] = $filterBag($src, $need[RESOURCE_SURVEY]);
            if (!isset($this->course->resources[RESOURCE_SURVEYQUESTION]) && isset($all[RESOURCE_SURVEYQUESTION])) {
                $this->course->resources[RESOURCE_SURVEYQUESTION] = $all[RESOURCE_SURVEYQUESTION];
            }
        }
        if (!isset($this->course->resources['forum'])) {
            $src = $all['forum'] ?? [];
            $this->course->resources['forum'] = $filterBag($src, $need['forum']);

            // Minimal forum support if LP points to forums
            if (!empty($this->course->resources['forum'])) {
                foreach (['Forum_Category', 'thread', 'post'] as $k) {
                    if (!isset($this->course->resources[$k]) && isset($all[$k])) {
                        $this->course->resources[$k] = $all[$k];
                    }
                }
            }
        }

        $this->dlog('LP: minimal deps prepared', [
            'document' => \count($this->course->resources[RESOURCE_DOCUMENT] ?? []),
            'quiz' => \count($this->course->resources[RESOURCE_QUIZ] ?? []),
            'link' => \count($this->course->resources[RESOURCE_LINK] ?? []),
            'assignment' => \count($this->course->resources[RESOURCE_WORK] ?? []),
            'survey' => \count($this->course->resources[RESOURCE_SURVEY] ?? []),
            'forum' => \count($this->course->resources['forum'] ?? []),
        ]);

        // Restore ONLY those minimal bags ---
        if (!empty($this->course->resources[RESOURCE_DOCUMENT])) {
            $this->restore_documents($session_id, (bool) $respect_base_content, $destination_course_code);
        }
        if (!empty($this->course->resources[RESOURCE_QUIZ])) {
            $this->restore_quizzes($session_id, (bool) $respect_base_content);
        }
        if (!empty($this->course->resources[RESOURCE_LINK])) {
            $this->restore_links($session_id);
        }
        if (!empty($this->course->resources[RESOURCE_WORK])) {
            $this->restore_works($session_id);
        }
        if (!empty($this->course->resources[RESOURCE_SURVEY])) {
            $this->restore_surveys($session_id);
        }
        if (!empty($this->course->resources['forum'])) {
            $this->restore_forums($session_id);
        }

        // Create LP + items with resolved paths to new destination iids ---
        $em = Container::getEntityManager();

        $courseEnt = $this->destinationCourse();
        if (!$courseEnt) {
            $this->dlog('LP: destination course entity not found', ['course_id' => (int) $this->destination_course_id]);

            return;
        }

        $sessionEnt = $this->sessionOrCurrent((int) $session_id);
        $lpRepo = Container::getLpRepository();
        $lpItemRepo = Container::getLpItemRepository();
        $docRepo = Container::getDocumentRepository();
        $lpCatRepo = method_exists(Container::class, 'getLpCategoryRepository') ? Container::getLpCategoryRepository() : null;

        // Optional repos for title fallbacks (defensive)
        $quizRepo = method_exists(Container::class, 'getQuizRepository') ? Container::getQuizRepository() : null;
        $linkRepo = method_exists(Container::class, 'getLinkRepository') ? Container::getLinkRepository() : null;
        $forumRepo = method_exists(Container::class, 'getForumRepository') ? Container::getForumRepository() : null;
        $surveyRepo = method_exists(Container::class, 'getSurveyRepository') ? Container::getSurveyRepository() : null;
        $workRepo = method_exists(Container::class, 'getAssignmentRepository') ? Container::getAssignmentRepository() : null;

        /**
         * Resolve source/backup resource id → destination iid after restore.
         *
         * Bags are often keyed by sequential import ids while LP items still
         * reference the original source iid in path/identifierref. Match by:
         *  1) bag key
         *  2) wrap.source_id / wrap.id / obj.source_id / obj.iid / obj.id
         * across the bag and common aliases (quiz/quizzes, survey/surveys, …).
         */
        $getDst = function (string $bag, $legacyId): int {
            $legacyId = (int) $legacyId;
            if ($legacyId <= 0) {
                return 0;
            }

            $bagsToSearch = [$bag];
            // Include known aliases so MoodleImport 'surveys'/'quizzes' keys still resolve.
            $aliasMap = [
                RESOURCE_QUIZ => [RESOURCE_QUIZ, 'quiz', 'quizzes'],
                'quiz' => [RESOURCE_QUIZ, 'quiz', 'quizzes'],
                'quizzes' => [RESOURCE_QUIZ, 'quiz', 'quizzes'],
                RESOURCE_SURVEY => [RESOURCE_SURVEY, 'survey', 'surveys'],
                'survey' => [RESOURCE_SURVEY, 'survey', 'surveys'],
                'surveys' => [RESOURCE_SURVEY, 'survey', 'surveys'],
                RESOURCE_DOCUMENT => [RESOURCE_DOCUMENT, 'document', 'documents'],
                'document' => [RESOURCE_DOCUMENT, 'document', 'documents'],
                RESOURCE_LINK => [RESOURCE_LINK, 'link', 'links'],
                'link' => [RESOURCE_LINK, 'link', 'links'],
                RESOURCE_WORK => [RESOURCE_WORK, 'works', 'work', 'assignment', 'student_publication'],
                'works' => [RESOURCE_WORK, 'works', 'work', 'assignment', 'student_publication'],
                'forum' => ['forum', 'forums'],
            ];
            if (isset($aliasMap[$bag])) {
                $bagsToSearch = $aliasMap[$bag];
            }

            $readDest = static function ($wrap): int {
                if (!\is_object($wrap)) {
                    return 0;
                }
                $dest = (int) ($wrap->destination_id ?? 0);
                if ($dest > 0) {
                    return $dest;
                }
                if (isset($wrap->obj) && \is_object($wrap->obj)) {
                    return (int) ($wrap->obj->destination_id ?? 0);
                }

                return 0;
            };

            $matchesSource = static function ($wrap, int $want): bool {
                if (!\is_object($wrap)) {
                    return false;
                }
                $candidates = [
                    (int) ($wrap->source_id ?? 0),
                    (int) ($wrap->id ?? 0),
                    (int) ($wrap->iid ?? 0),
                ];
                if (isset($wrap->obj) && \is_object($wrap->obj)) {
                    $candidates[] = (int) ($wrap->obj->source_id ?? 0);
                    $candidates[] = (int) ($wrap->obj->id ?? 0);
                    $candidates[] = (int) ($wrap->obj->iid ?? 0);
                    $candidates[] = (int) ($wrap->obj->source_moduleid ?? 0);
                    $candidates[] = (int) ($wrap->obj->source_activity_id ?? 0);
                }
                $candidates[] = (int) ($wrap->source_moduleid ?? 0);
                $candidates[] = (int) ($wrap->source_activity_id ?? 0);

                return \in_array($want, $candidates, true);
            };

            foreach ($bagsToSearch as $bagName) {
                $bucket = $this->course->resources[$bagName] ?? null;
                if (!\is_array($bucket) || empty($bucket)) {
                    continue;
                }

                // Fast path: bag keyed by the legacy/source id.
                if (isset($bucket[$legacyId])) {
                    $dest = $readDest($bucket[$legacyId]);
                    if ($dest > 0) {
                        return $dest;
                    }
                }

                // Slow path: scan for matching source_id (Moodle sequential bag keys).
                foreach ($bucket as $key => $wrap) {
                    if ((int) $key === $legacyId) {
                        $dest = $readDest($wrap);
                        if ($dest > 0) {
                            return $dest;
                        }
                    }
                    if ($matchesSource($wrap, $legacyId)) {
                        $dest = $readDest($wrap);
                        if ($dest > 0) {
                            return $dest;
                        }
                    }
                }
            }

            return 0;
        };

        $findDocIidByTitle = function (string $title) use ($docRepo, $courseEnt, $sessionEnt): int {
            if ('' === $title) {
                return 0;
            }

            try {
                $hit = $docRepo->findCourseResourceByTitle(
                    $title,
                    $courseEnt->getResourceNode(),
                    $courseEnt,
                    $sessionEnt,
                    null
                );

                return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
            } catch (Throwable $e) {
                $this->dlog('LP: document title lookup failed', ['title' => $title, 'err' => $e->getMessage()]);

                return 0;
            }
        };

        // Generic title finders (defensive: method_exists checks)
        $findByTitle = [
            'quiz' => function (string $title) use ($quizRepo, $courseEnt, $sessionEnt): int {
                if (!$quizRepo || '' === $title) {
                    return 0;
                }

                try {
                    $hit = method_exists($quizRepo, 'findOneByTitleInCourse')
                        ? $quizRepo->findOneByTitleInCourse($title, $courseEnt, $sessionEnt)
                        : $quizRepo->findOneBy(['title' => $title]);

                    return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
                } catch (Throwable $e) {
                    return 0;
                }
            },
            'link' => function (string $title) use ($linkRepo, $courseEnt): int {
                if (!$linkRepo || '' === $title) {
                    return 0;
                }

                try {
                    $hit = method_exists($linkRepo, 'findOneByTitleInCourse')
                        ? $linkRepo->findOneByTitleInCourse($title, $courseEnt, null)
                        : $linkRepo->findOneBy(['title' => $title]);

                    return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
                } catch (Throwable $e) {
                    return 0;
                }
            },
            'forum' => function (string $title) use ($forumRepo, $courseEnt): int {
                if (!$forumRepo || '' === $title) {
                    return 0;
                }

                try {
                    $hit = method_exists($forumRepo, 'findOneByTitleInCourse')
                        ? $forumRepo->findOneByTitleInCourse($title, $courseEnt, null)
                        : ($forumRepo->findOneBy(['forum_title' => $title]) ?? $forumRepo->findOneBy(['title' => $title]));

                    return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
                } catch (Throwable $e) {
                    return 0;
                }
            },
            'survey' => function (string $title) use ($surveyRepo, $courseEnt): int {
                if (!$surveyRepo || '' === $title) {
                    return 0;
                }

                try {
                    $hit = method_exists($surveyRepo, 'findOneByTitleInCourse')
                        ? $surveyRepo->findOneByTitleInCourse($title, $courseEnt, null)
                        : $surveyRepo->findOneBy(['title' => $title]);

                    return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
                } catch (Throwable $e) {
                    return 0;
                }
            },
            'work' => function (string $title) use ($workRepo, $courseEnt): int {
                if (!$workRepo || '' === $title) {
                    return 0;
                }

                try {
                    $hit = method_exists($workRepo, 'findOneByTitleInCourse')
                        ? $workRepo->findOneByTitleInCourse($title, $courseEnt, null)
                        : $workRepo->findOneBy(['title' => $title]);

                    return ($hit && method_exists($hit, 'getIid')) ? (int) $hit->getIid() : 0;
                } catch (Throwable $e) {
                    return 0;
                }
            },
        ];

        $resolvePath = function (array $it) use ($getDst, $findDocIidByTitle, $findByTitle): string {
            $itype = strtolower((string) ($it['item_type'] ?? ''));
            $raw = $it['path'] ?? ($it['ref'] ?? ($it['identifierref'] ?? ''));
            $title = trim((string) ($it['title'] ?? ''));

            switch ($itype) {
                case 'document':
                case 'video':
                    // path/identifierref is the resource iid in native Chamilo LPs.
                    // ref may be an LP-local reference and can collide with an import
                    // bag key, so resolve the resource path before falling back to ref.
                    $rawId = ctype_digit((string) $raw) ? (int) $raw : 0;
                    if ($rawId > 0) {
                        $nid = $getDst(RESOURCE_DOCUMENT, $rawId);
                        if ($nid) {
                            return (string) $nid;
                        }
                    }

                    $refId = ctype_digit((string) ($it['ref'] ?? '')) ? (int) $it['ref'] : 0;
                    if ($refId > 0) {
                        $nid = $getDst(RESOURCE_DOCUMENT, $refId);
                        if ($nid) {
                            return (string) $nid;
                        }
                    }

                    $normalizedRaw = ltrim(str_replace('\\', '/', (string) $raw), '/');
                    if ('' !== $normalizedRaw && str_starts_with($normalizedRaw, 'document/')) {
                        return $normalizedRaw;
                    }

                    $lookupTitle = '' !== $title ? $title : basename('' !== $normalizedRaw ? $normalizedRaw : (string) $raw);
                    $maybe = $findDocIidByTitle($lookupTitle);

                    return $maybe ? (string) $maybe : '';

                case 'quiz':
                case 'exercise':
                    $id = ctype_digit((string) $raw) ? (int) $raw : 0;
                    $nid = $id ? $getDst(RESOURCE_QUIZ, $id) : 0;
                    if ($nid) {
                        return (string) $nid;
                    }
                    $nid = $findByTitle['quiz']('' !== $title ? $title : (string) $raw);

                    return $nid ? (string) $nid : '';

                case 'link':
                case 'weblink':
                case 'url':
                    $id = ctype_digit((string) $raw) ? (int) $raw : 0;
                    $nid = $id ? $getDst(RESOURCE_LINK, $id) : 0;
                    if ($nid) {
                        return (string) $nid;
                    }
                    $nid = $findByTitle['link']('' !== $title ? $title : (string) $raw);

                    return $nid ? (string) $nid : '';

                case 'work':
                case 'assignment':
                case 'student_publication': // backups of older versions
                    $id = ctype_digit((string) $raw) ? (int) $raw : 0;
                    $nid = $id ? $getDst(RESOURCE_WORK, $id) : 0;
                    if ($nid) {
                        return (string) $nid;
                    }
                    $nid = $findByTitle['work']('' !== $title ? $title : (string) $raw);

                    return $nid ? (string) $nid : '';

                case 'survey':
                    $id = ctype_digit((string) $raw) ? (int) $raw : 0;
                    $nid = $id ? $getDst(RESOURCE_SURVEY, $id) : 0;
                    if ($nid) {
                        return (string) $nid;
                    }
                    $nid = $findByTitle['survey']('' !== $title ? $title : (string) $raw);

                    return $nid ? (string) $nid : '';

                case 'forum':
                    $id = ctype_digit((string) $raw) ? (int) $raw : 0;
                    $nid = $id ? $getDst('forum', $id) : 0;
                    if ($nid) {
                        return (string) $nid;
                    }
                    $nid = $findByTitle['forum']('' !== $title ? $title : (string) $raw);

                    return $nid ? (string) $nid : '';

                default:
                    // Keep whatever was exported (SCORM/SCO, directories, unknown types, etc.)
                    return (string) $raw;
            }
        };

        foreach ($lpBag as $srcLpId => $lpWrap) {
            // Support both object and array wrappers
            $title = (string) ($lpWrap->title ?? $lpWrap->name ?? ('LP '.$srcLpId));
            $desc = (string) ($lpWrap->description ?? '');
            $lpType = (int) ($lpWrap->lp_type ?? $lpWrap->type ?? ($lpWrap->lpType ?? 1));

            // A SCORM learning path only runs from its package (restore_scorm_documents() attaches it).
            // Without one it would be created empty and fail as soon as a learner opens it.
            if (CLp::SCORM_TYPE === $lpType && !$this->isScormPackageRestorable((int) $srcLpId, $lpWrap)) {
                $scormImportEnabled = 'true' === Container::getSettingsManager()->getSetting('lp.allow_import_scorm_package_in_course_builder', true);
                error_log('COURSE_RESTORE: SCORM learning path not restored, its package is not available '.json_encode([
                    'source_lp_id' => (int) $srcLpId,
                    'title' => $title,
                    'scorm_import_enabled' => $scormImportEnabled,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                if (!$scormImportEnabled) {
                    $this->scormImportDisabled = true;
                } elseif (!\in_array('learnpaths', $this->failedTools, true)) {
                    $this->failedTools[] = 'learnpaths';
                }

                continue;
            }

            $lp = (new CLp())
                ->setLpType($lpType)
                ->setTitle($title)
                ->setParent($courseEnt)
            ;

            // Optional: hydrate more LP fields (safe via method_exists)
            if (method_exists($lp, 'setRef') && isset($lpWrap->ref)) {
                $lp->setRef((string) $lpWrap->ref);
            }
            if (method_exists($lp, 'setPath') && isset($lpWrap->path)) {
                $lp->setPath((string) $lpWrap->path);
            }
            if (method_exists($lp, 'setDescription')) {
                $lp->setDescription($this->rewriteHtmlForCourse($desc, (int) $session_id, '[lp.description]'));
            }
            if (method_exists($lp, 'setAutolaunch') && isset($lpWrap->autolaunch)) {
                $lp->setAutolaunch((int) $lpWrap->autolaunch);
            }
            if (method_exists($lp, 'setPreventReinit') && isset($lpWrap->prevent_reinit)) {
                $lp->setPreventReinit((bool) $lpWrap->prevent_reinit);
            }
            if (method_exists($lp, 'setForceCommit') && isset($lpWrap->force_commit)) {
                $lp->setForceCommit((bool) $lpWrap->force_commit);
            }
            if (method_exists($lp, 'setDefaultViewMod') && isset($lpWrap->default_view_mod)) {
                $lp->setDefaultViewMod((string) $lpWrap->default_view_mod);
            }
            if (method_exists($lp, 'setDefaultEncoding') && isset($lpWrap->default_encoding)) {
                $lp->setDefaultEncoding((string) $lpWrap->default_encoding);
            }
            if (method_exists($lp, 'setContentLocal') && isset($lpWrap->content_local)) {
                $lp->setContentLocal((string) $lpWrap->content_local);
            }
            if (method_exists($lp, 'setContentMaker') && isset($lpWrap->content_maker)) {
                $lp->setContentMaker((string) $lpWrap->content_maker);
            }
            if (method_exists($lp, 'setContentLicense') && isset($lpWrap->content_license)) {
                $lp->setContentLicense((string) $lpWrap->content_license);
            }
            if (method_exists($lp, 'setJsLib') && isset($lpWrap->js_lib)) {
                $lp->setJsLib((string) $lpWrap->js_lib);
            }
            if (method_exists($lp, 'setDebug') && isset($lpWrap->debug)) {
                $lp->setDebug((bool) $lpWrap->debug);
            }
            if (method_exists($lp, 'setAuthor') && isset($lpWrap->author)) {
                $lp->setAuthor((string) $lpWrap->author);
            }
            if (method_exists($lp, 'setUseMaxScore') && isset($lpWrap->use_max_score)) {
                $lp->setUseMaxScore((int) $lpWrap->use_max_score);
            }
            $this->restoreLearningPathSettings($lp, $lpWrap);

            // Optional: set category if categories were restored and repo exists
            if ($lpCatRepo && method_exists($lp, 'setCategory')) {
                $srcCatId = (int) ($lpWrap->category_id ?? $lpWrap->categoryId
                    ?? $lpWrap->obj->category_id ?? $lpWrap->obj->categoryId ?? 0);
                if ($srcCatId > 0) {
                    $dstCatId = $getDst(RESOURCE_LEARNPATH_CATEGORY, $srcCatId);
                    if ($dstCatId > 0) {
                        $catEnt = $lpCatRepo->find($dstCatId);
                        if ($catEnt) {
                            $lp->setCategory($catEnt);
                        }
                    }
                }
            }

            // Create links (kept defensive)
            if (method_exists($lp, 'addCourseLink')) {
                $lp->addCourseLink($courseEnt, $sessionEnt);
            }

            $lpRepo->createLp($lp);
            $em->flush();

            $this->course->resources[RESOURCE_LEARNPATH][$srcLpId]->destination_id = (int) $lp->getIid();

            // Root container item (created by repo/service)
            $root = $lpItemRepo->getRootItem($lp->getIid());
            if (!$root) {
                $this->dlog('LP: root item not found, skip items creation', ['lp_iid' => (int) $lp->getIid(), 'title' => $title]);

                continue;
            }

            $items = \is_array($lpWrap->items ?? null) ? $lpWrap->items : [];

            // Compatibility mode: if exporter provides "level/lvl", keep the old logic.
            $hasLevel = false;
            foreach ($items as $it) {
                if (isset($it['level']) || isset($it['lvl'])) {
                    $hasLevel = true;

                    break;
                }
            }

            // The level-based logic hangs each item under the last one created a level above, so it
            // only rebuilds the tree when items come depth-first. The Chamilo sidecar of a Moodle
            // export lists them by display_order, which is not depth-first: items landed under the
            // wrong chapter, in the wrong order. Whenever parent_item_id links the items, use it.
            $sourceItemIds = [];
            foreach ($items as $it) {
                if ((int) ($it['id'] ?? 0) > 0) {
                    $sourceItemIds[(int) $it['id']] = true;
                }
            }
            $hasParentLinks = false;
            foreach ($items as $it) {
                if (isset($sourceItemIds[(int) ($it['parent_item_id'] ?? 0)])) {
                    $hasParentLinks = true;

                    break;
                }
            }

            $createdCount = 0;

            if ($hasLevel && !$hasParentLinks) {
                // ---- Old logic (level-based), kept for backward compatibility ----
                $parents = [0 => $root];
                $order = 0;
                $createdMap = [];
                $sourceItemsById = [];

                foreach ($items as $it) {
                    $legacyItemId = (int) ($it['id'] ?? 0);
                    if ($legacyItemId > 0) {
                        $sourceItemsById[$legacyItemId] = $it;
                    }
                    $lvl = (int) ($it['level'] ?? $it['lvl'] ?? 0);
                    $pItem = $parents[$lvl] ?? $root;

                    $itype = (string) ($it['item_type'] ?? 'dir');
                    $itTitle = (string) ($it['title'] ?? '');
                    $path = $resolvePath($it);
                    $ref = (string) ($it['ref'] ?? ($it['identifier'] ?? ''));

                    $this->setLearningPathQuizVisibilityToDraft(
                        $itype,
                        $path,
                        $courseEnt,
                        $sessionEnt,
                        $em
                    );

                    $item = (new CLpItem())
                        ->setLp($lp)
                        ->setParent($pItem)
                        ->setItemType($itype)
                        ->setTitle($itTitle)
                        ->setPath($path)
                        ->setRef($ref)
                        ->setDisplayOrder(++$order)
                    ;

                    // Optional fields (only if present in payload)
                    if (isset($it['description']) && method_exists($item, 'setDescription')) {
                        $item->setDescription((string) $it['description']);
                    }
                    if (isset($it['min_score']) && method_exists($item, 'setMinScore')) {
                        $item->setMinScore((float) $it['min_score']);
                    }
                    if (\array_key_exists('max_score', $it) && method_exists($item, 'setMaxScore')) {
                        $item->setMaxScore(null !== $it['max_score'] ? (float) $it['max_score'] : 0.0);
                    }
                    if (\array_key_exists('mastery_score', $it) && method_exists($item, 'setMasteryScore')) {
                        if (null !== $it['mastery_score']) {
                            $item->setMasteryScore((float) $it['mastery_score']);
                        }
                    }
                    if (isset($it['parameters'])) {
                        $item->setParameters((string) $it['parameters']);
                    }
                    if (isset($it['prerequisite'])) {
                        $item->setPrerequisite((string) $it['prerequisite']);
                    }
                    if (\array_key_exists('prerequisite_min_score', $it) && null !== $it['prerequisite_min_score']) {
                        $item->setPrerequisiteMinScore((float) $it['prerequisite_min_score']);
                    }
                    if (\array_key_exists('prerequisite_max_score', $it) && null !== $it['prerequisite_max_score']) {
                        $item->setPrerequisiteMaxScore((float) $it['prerequisite_max_score']);
                    }
                    if (isset($it['launch_data'])) {
                        $item->setLaunchData((string) $it['launch_data']);
                    }
                    if (isset($it['audio']) && method_exists($item, 'setAudio')) {
                        $item->setAudio((string) $it['audio']);
                    }
                    if (isset($it['duration'])) {
                        $item->setDuration((int) $it['duration']);
                    }
                    if (isset($it['export_allowed'])) {
                        $item->setExportAllowed((bool) $it['export_allowed']);
                    }
                    if (isset($it['max_time_allowed'])) {
                        $item->setMaxTimeAllowed((string) $it['max_time_allowed']);
                    }

                    $lpItemRepo->create($item);
                    $parents[$lvl + 1] = $item;
                    if ($legacyItemId > 0) {
                        $createdMap[$legacyItemId] = $item;
                    }
                    $createdCount++;
                }

                $em->flush();
                $this->remapLearningPathPrerequisites($sourceItemsById, $createdMap);
                $em->flush();
            } else {
                // Index items by legacy "id" and group children by legacy "parent_item_id"
                $byId = [];
                $children = [];

                foreach ($items as $it) {
                    $legacyItemId = (int) ($it['id'] ?? 0);
                    if ($legacyItemId <= 0) {
                        continue;
                    }

                    $byId[$legacyItemId] = $it;

                    $pLegacyId = (int) ($it['parent_item_id'] ?? 0);
                    if (!isset($children[$pLegacyId])) {
                        $children[$pLegacyId] = [];
                    }
                    $children[$pLegacyId][] = $legacyItemId;
                }

                // Sort children lists by "display_order" if present (fallback to legacy id)
                foreach ($children as $pId => $list) {
                    usort($list, function (int $a, int $b) use ($byId): int {
                        $da = (int) ($byId[$a]['display_order'] ?? $a);
                        $db = (int) ($byId[$b]['display_order'] ?? $b);

                        return $da <=> $db;
                    });
                    $children[$pId] = $list;
                }

                $createdMap = []; // legacyItemId => CLpItem
                $fallbackOrder = 0;

                $createBranch = function (int $parentLegacyId, CLpItem $parentEntity) use (
                    &$createBranch,
                    &$createdMap,
                    &$children,
                    &$byId,
                    &$fallbackOrder,
                    $lp,
                    $lpItemRepo,
                    $resolvePath,
                    $courseEnt,
                    $sessionEnt,
                    $em
                ): void {
                    $kids = $children[$parentLegacyId] ?? [];
                    foreach ($kids as $legacyChildId) {
                        $it = $byId[$legacyChildId] ?? null;
                        if (!$it) {
                            continue;
                        }

                        $itype = (string) ($it['item_type'] ?? 'dir');
                        $itTitle = (string) ($it['title'] ?? '');
                        $path = $resolvePath($it);
                        $ref = (string) ($it['ref'] ?? ($it['identifier'] ?? ''));

                        $this->setLearningPathQuizVisibilityToDraft(
                            $itype,
                            $path,
                            $courseEnt,
                            $sessionEnt,
                            $em
                        );

                        // Numbered in reading order: the source display_order only orders siblings, its
                        // values can be global and in any order across the tree.
                        $order = ++$fallbackOrder;

                        $item = (new CLpItem())
                            ->setLp($lp)
                            ->setParent($parentEntity)
                            ->setItemType($itype)
                            ->setTitle($itTitle)
                            ->setPath($path)
                            ->setRef($ref)
                            ->setDisplayOrder($order)
                        ;

                        // Optional fields (only if present in payload)
                        if (isset($it['description']) && method_exists($item, 'setDescription')) {
                            $item->setDescription((string) $it['description']);
                        }
                        if (isset($it['min_score']) && method_exists($item, 'setMinScore')) {
                            $item->setMinScore((float) $it['min_score']);
                        }
                        if (\array_key_exists('max_score', $it) && method_exists($item, 'setMaxScore')) {
                            $item->setMaxScore(null !== $it['max_score'] ? (float) $it['max_score'] : 0.0);
                        }
                        if (\array_key_exists('mastery_score', $it) && method_exists($item, 'setMasteryScore')) {
                            if (null !== $it['mastery_score']) {
                                $item->setMasteryScore((float) $it['mastery_score']);
                            }
                        }
                        if (isset($it['parameters'])) {
                            $item->setParameters((string) $it['parameters']);
                        }
                        if (isset($it['prerequisite'])) {
                            $item->setPrerequisite((string) $it['prerequisite']);
                        }
                        if (\array_key_exists('prerequisite_min_score', $it) && null !== $it['prerequisite_min_score']) {
                            $item->setPrerequisiteMinScore((float) $it['prerequisite_min_score']);
                        }
                        if (\array_key_exists('prerequisite_max_score', $it) && null !== $it['prerequisite_max_score']) {
                            $item->setPrerequisiteMaxScore((float) $it['prerequisite_max_score']);
                        }
                        if (isset($it['launch_data'])) {
                            $item->setLaunchData((string) $it['launch_data']);
                        }
                        if (isset($it['audio']) && method_exists($item, 'setAudio')) {
                            $item->setAudio((string) $it['audio']);
                        }
                        if (isset($it['duration'])) {
                            $item->setDuration((int) $it['duration']);
                        }
                        if (isset($it['export_allowed'])) {
                            $item->setExportAllowed((bool) $it['export_allowed']);
                        }
                        if (isset($it['max_time_allowed'])) {
                            $item->setMaxTimeAllowed((string) $it['max_time_allowed']);
                        }

                        $lpItemRepo->create($item);

                        $createdMap[$legacyChildId] = $item;

                        // Recurse into its children (if any)
                        $createBranch($legacyChildId, $item);
                    }
                };

                // Build the tree from all effective root parents.
                $rootParentIds = [];

                foreach (array_keys($children) as $parentLegacyId) {
                    $parentLegacyId = (int) $parentLegacyId;

                    if ($parentLegacyId <= 0 || !isset($byId[$parentLegacyId])) {
                        $rootParentIds[$parentLegacyId] = true;
                    }
                }

                if (empty($rootParentIds)) {
                    $rootParentIds[0] = true;
                }

                ksort($rootParentIds);

                foreach (array_keys($rootParentIds) as $rootParentLegacyId) {
                    $createBranch((int) $rootParentLegacyId, $root);
                }

                $createdCount = \count($createdMap);

                $em->flush();

                $this->remapLearningPathPrerequisites($byId, $createdMap);
                $em->flush();
            }

            $this->dlog('LP: items created', [
                'lp_iid' => (int) $lp->getIid(),
                'items' => (int) $createdCount,
                'title' => $title,
            ]);
        }

        $this->remapLearningPathReferences($lpBag, $lpRepo, $em);
    }

    /**
     * The settings of a learning path that its content does not need. A backup of another version may not have them.
     */
    private function restoreLearningPathSettings(CLp $lp, object $source): void
    {
        if (isset($source->theme)) {
            $lp->setTheme((string) $source->theme);
        }
        if (isset($source->hide_toc_frame)) {
            $lp->setHideTocFrame((bool) $source->hide_toc_frame);
        }
        if (isset($source->seriousgame_mode)) {
            $lp->setSeriousgameMode((bool) $source->seriousgame_mode);
        }
        if (isset($source->max_attempts)) {
            $lp->setMaxAttempts((int) $source->max_attempts);
        }
        if (isset($source->subscribe_users)) {
            $lp->setSubscribeUsers((int) $source->subscribe_users);
        }
        if (isset($source->subscribe_user_by_date)) {
            $lp->setSubscribeUserByDate((bool) $source->subscribe_user_by_date);
        }
        if (isset($source->display_not_allowed_lp)) {
            $lp->setDisplayNotAllowedLp((bool) $source->display_not_allowed_lp);
        }
        if (isset($source->accumulate_scorm_time)) {
            $lp->setAccumulateScormTime((int) $source->accumulate_scorm_time);
        }
        if (isset($source->accumulate_work_time)) {
            $lp->setAccumulateWorkTime((int) $source->accumulate_work_time);
        }
        if (isset($source->duration)) {
            $lp->setDuration((int) $source->duration);
        }
        if (isset($source->auto_forward_video)) {
            $lp->setAutoForwardVideo((bool) $source->auto_forward_video);
        }

        try {
            if (!empty($source->published_on)) {
                $lp->setPublishedOn(new DateTime((string) $source->published_on));
            }
            if (!empty($source->expired_on)) {
                $lp->setExpiredOn(new DateTime((string) $source->expired_on));
            }
        } catch (Throwable $e) {
            $this->dlog('LP: date not restored', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The learning path required before another one, and the one that follows it, once all of them exist.
     *
     * @param array<int|string, object> $lpBag
     */
    private function remapLearningPathReferences(array $lpBag, CLpRepository $lpRepo, EntityManagerInterface $em): void
    {
        $destinations = [];
        foreach ($lpBag as $key => $source) {
            $destination = (int) ($this->course->resources[RESOURCE_LEARNPATH][$key]->destination_id ?? 0);
            if ($destination > 0) {
                $destinations[(int) ($source->source_id ?? $key)] = $destination;
            }
        }

        foreach ($lpBag as $key => $source) {
            $required = $destinations[(int) ($source->prerequisite ?? 0)] ?? 0;
            $next = $destinations[(int) ($source->next_lp_id ?? 0)] ?? 0;
            $lp = $required > 0 || $next > 0 ? $lpRepo->find($destinations[(int) ($source->source_id ?? $key)] ?? 0) : null;
            if (!$lp instanceof CLp) {
                continue;
            }
            if ($required > 0) {
                $lp->setPrerequisite($required);
            }
            if ($next > 0) {
                $lp->setNextLpId($next);
            }
        }
        $em->flush();
    }

    /**
     * Remap numeric learning-path prerequisites from source item IDs to the
     * destination CLpItem IIDs created during restore.
     *
     * Both the level-based compatibility branch and the parent-id branch receive
     * Chamilo sidecars containing source item IDs. Keeping the remap in one helper
     * prevents one restore path from persisting stale prerequisite references.
     *
     * @param array<int, array<string, mixed>> $sourceItemsById
     * @param array<int, CLpItem>              $createdMap
     */
    private function remapLearningPathPrerequisites(array $sourceItemsById, array $createdMap): void
    {
        foreach ($createdMap as $legacyItemId => $createdItem) {
            $rawPrerequisite = trim((string) ($sourceItemsById[$legacyItemId]['prerequisite'] ?? ''));
            if ('' === $rawPrerequisite || !ctype_digit($rawPrerequisite)) {
                continue;
            }

            $legacyPrerequisiteId = (int) $rawPrerequisite;
            $destinationPrerequisite = $createdMap[$legacyPrerequisiteId] ?? null;
            if (!$destinationPrerequisite instanceof CLpItem) {
                continue;
            }

            $destinationPrerequisiteId = (int) ($destinationPrerequisite->getIid() ?? 0);
            if ($destinationPrerequisiteId > 0) {
                $createdItem->setPrerequisite((string) $destinationPrerequisiteId);
            }
        }
    }

    private function setLearningPathQuizVisibilityToDraft(
        string $itemType,
        string $path,
        CourseEntity $course,
        ?SessionEntity $session,
        EntityManagerInterface $em
    ): void {
        if (!\in_array(strtolower(trim($itemType)), ['quiz', 'exercise'], true) || !ctype_digit($path)) {
            return;
        }

        $quizId = (int) $path;
        if ($quizId <= 0) {
            return;
        }

        $quiz = $em->getRepository(CQuiz::class)->find($quizId);
        if (!$quiz instanceof CQuiz) {
            $this->dlog('LP: restored quiz not found while applying LP visibility', [
                'quiz_iid' => $quizId,
            ]);

            return;
        }

        $resourceNode = $quiz->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $resourceLink = $resourceNode->getResourceLinkByContext($course, $session);
        if (!$resourceLink instanceof ResourceLink && null !== $session) {
            $resourceLink = $resourceNode->getResourceLinkByContext($course);
        }
        if (!$resourceLink instanceof ResourceLink
            || ResourceLink::VISIBILITY_DRAFT === $resourceLink->getVisibility()
        ) {
            return;
        }

        $resourceLink->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        $em->persist($resourceLink);
    }

    /**
     * Normalize file policy to: 1=SKIP, 2=RENAME, 3=OVERWRITE.
     * Accepts ints, numeric strings, "FILE_SKIP|FILE_RENAME|FILE_OVERWRITE", or constants.
     *
     * @param mixed $rawPolicy
     */
    private function normalizeFilePolicy($rawPolicy): int
    {
        $policy = 1;

        if (\is_int($rawPolicy) || ctype_digit((string) $rawPolicy)) {
            $policy = (int) $rawPolicy;
        } else {
            $raw = strtoupper(trim((string) $rawPolicy));
            if ('FILE_SKIP' === $raw) {
                $policy = 1;
            } elseif ('FILE_RENAME' === $raw) {
                $policy = 2;
            } elseif ('FILE_OVERWRITE' === $raw) {
                $policy = 3;
            }
        }

        if (\defined('FILE_SKIP') && FILE_SKIP === $rawPolicy) {
            $policy = 1;
        } elseif (\defined('FILE_RENAME') && FILE_RENAME === $rawPolicy) {
            $policy = 2;
        } elseif (\defined('FILE_OVERWRITE') && FILE_OVERWRITE === $rawPolicy) {
            $policy = 3;
        }

        if (!\in_array($policy, [1, 2, 3], true)) {
            $this->dlog('normalizeFilePolicy: invalid file_option, defaulting to SKIP', [
                'raw' => $rawPolicy,
            ]);
            $policy = 1;
        }

        return $policy;
    }

    /**
     * Restore Glossary resources for the destination course.
     *
     * @param mixed $sessionId
     */
    public function restore_glossary($sessionId = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_GLOSSARY)) {
            $this->dlog('restore_glossary: no glossary resources in backup, skipping', []);

            return;
        }

        $sessionId = (int) $sessionId;
        $policy = $this->normalizeFilePolicy($this->file_option ?? null);

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        /** @var CourseEntity $course */
        $course = $this->destinationCourse();

        /** @var SessionEntity|null $session */
        $session = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;

        /** @var CGlossaryRepository $repo */
        $repo = $em->getRepository(CGlossary::class);

        $items = $this->course->resources[RESOURCE_GLOSSARY] ?? [];
        $count = \is_array($items) ? \count($items) : 0;

        $this->dlog('restore_glossary: begin', [
            'count' => $count,
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);

        if (!\is_array($items)) {
            return;
        }

        // Duplicate finder within same course + session scope (by title)
        $findDuplicate = function (string $title) use ($repo, $course, $session): ?CGlossary {
            $candidates = $repo->findBy(['title' => $title]);
            if (empty($candidates)) {
                return null;
            }

            $courseNode = $course->getResourceNode();
            foreach ($candidates as $cand) {
                if (!$cand instanceof CGlossary) {
                    continue;
                }

                $node = $cand->getResourceNode();
                $parent = $node && method_exists($node, 'getParent') ? $node->getParent() : null;
                if (!$parent || !$courseNode || $parent->getId() !== $courseNode->getId()) {
                    continue;
                }

                // Must match the same course/session link scope
                $link = $cand->getFirstResourceLinkFromCourseSession($course, $session);
                if (null !== $link) {
                    return $cand;
                }
            }

            return null;
        };

        $findOrCreateCategory = function (string $title) use ($em, $course, $session): ?CGlossaryCategory {
            $title = trim($title);
            if ('' === $title) {
                return null;
            }

            $repository = $em->getRepository(CGlossaryCategory::class);
            if ($repository instanceof CGlossaryCategoryRepository) {
                $existing = $repository->findOneByTitleInExactContext($title, $course, $session);
                if ($existing instanceof CGlossaryCategory) {
                    return $existing;
                }
            }

            $category = (new CGlossaryCategory())
                ->setTitle($title)
                ->setParent($course)
                ->addCourseLink($course, $session)
            ;
            $em->persist($category);
            $em->flush();

            return $category;
        };

        $setMapped = function (int $legacyId, int $destIid) use (&$items): void {
            if (isset($items[$legacyId]) && \is_object($items[$legacyId])) {
                $items[$legacyId]->destination_id = $destIid;

                return;
            }

            // Fallback if legacy entry isn't an object
            $items[$legacyId] ??= new stdClass();
            $items[$legacyId]->destination_id = $destIid;
        };

        foreach ($items as $legacyId => $gls) {
            $legacyId = (int) $legacyId;

            try {
                if (!\is_object($gls)) {
                    $this->dlog('restore_glossary: skipping invalid legacy item (not object)', [
                        'src_id' => $legacyId,
                    ]);

                    continue;
                }

                $mapped = (int) ($gls->destination_id ?? 0);
                if ($mapped > 0) {
                    $this->dlog('restore_glossary: already mapped, skipping', [
                        'src_id' => $legacyId,
                        'dst_id' => $mapped,
                    ]);

                    continue;
                }

                // build_glossary created a Glossary legacy object (not mkLegacyItem),
                // so prefer ->name / ->title / ->description, but keep fallbacks.
                $title = trim((string) ($gls->name ?? $gls->title ?? ($gls->extra['title'] ?? '')));
                if ('' === $title) {
                    $title = 'Glossary term';
                }

                $desc = (string) ($gls->description ?? ($gls->extra['description'] ?? ''));
                $categoryTitle = (string) ($gls->category ?? '');

                // Rewrite HTML always
                $desc = $this->rewriteHtmlForCourse($desc, $sessionId, '[glossary.term]');

                $existing = $findDuplicate($title);

                if ($existing instanceof CGlossary) {
                    if (1 === $policy) { // SKIP
                        $destIid = (int) $existing->getIid();
                        $setMapped($legacyId, $destIid);

                        $this->dlog('restore_glossary: reuse (SKIP)', [
                            'src_id' => $legacyId,
                            'dst_id' => $destIid,
                            'title' => $title,
                        ]);

                        continue;
                    }

                    if (3 === $policy) { // OVERWRITE => update existing (do NOT delete)
                        $existing->setDescription($desc);
                        $existing->setCategory($findOrCreateCategory($categoryTitle));

                        // Ensure linkage for this scope
                        if (method_exists($existing, 'setParent')) {
                            $existing->setParent($course);
                        }
                        if (method_exists($existing, 'addCourseLink')) {
                            $existing->addCourseLink($course, $session);
                        }

                        $em->persist($existing);
                        $em->flush();

                        $destIid = (int) $existing->getIid();
                        $setMapped($legacyId, $destIid);

                        $this->dlog('restore_glossary: overwritten', [
                            'src_id' => $legacyId,
                            'dst_id' => $destIid,
                            'title' => $title,
                        ]);

                        continue;
                    }

                    // RENAME
                    if (2 === $policy) {
                        $base = $title;
                        $n = 2;
                        $candidate = $base.' ('.$n.')';
                        while ($findDuplicate($candidate)) {
                            $n++;
                            $candidate = $base.' ('.$n.')';
                            if ($n > 5000) {
                                $this->dlog('restore_glossary: rename safeguard triggered, skipping item', [
                                    'src_id' => $legacyId,
                                    'base_title' => $base,
                                ]);

                                continue 2;
                            }
                        }
                        $this->dlog('restore_glossary: duplicate detected, policy=RENAME', [
                            'src_id' => $legacyId,
                            'from' => $title,
                            'to' => $candidate,
                        ]);
                        $title = $candidate;
                        $existing = null;
                    }
                }

                // Create new
                $entity = (new CGlossary())
                    ->setTitle($title)
                    ->setDescription($desc)
                    ->setCategory($findOrCreateCategory($categoryTitle))
                ;

                // Required order: setParent() before addCourseLink()
                if (method_exists($entity, 'setParent')) {
                    $entity->setParent($course);
                }
                if (method_exists($entity, 'addCourseLink')) {
                    $entity->addCourseLink($course, $session);
                }

                $em->persist($entity);
                $em->flush();

                $destIid = (int) $entity->getIid();
                $setMapped($legacyId, $destIid);

                $this->dlog('restore_glossary: created', [
                    'src_id' => $legacyId,
                    'dst_id' => $destIid,
                    'title' => $title,
                ]);
            } catch (Throwable $e) {
                $this->dlog('restore_glossary: failed (ignored)', [
                    'src_id' => $legacyId,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }
        }

        // Write back possibly updated array (for safety if $items was local copy)
        $this->course->resources[RESOURCE_GLOSSARY] = $items;

        $this->dlog('restore_glossary: end', [
            'policy' => $policy,
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Restore Wiki resources for the destination course.
     *
     * @param mixed $sessionId
     */
    public function restore_wiki($sessionId = 0): void
    {
        $bucketKey = null;
        if (isset($this->course->resources[RESOURCE_WIKI]) && \is_array($this->course->resources[RESOURCE_WIKI])) {
            $bucketKey = RESOURCE_WIKI;
        } elseif (isset($this->course->resources['wiki']) && \is_array($this->course->resources['wiki'])) {
            $bucketKey = 'wiki';
        }

        $bag = null !== $bucketKey ? ($this->course->resources[$bucketKey] ?? []) : [];

        if (empty($bag)) {
            $this->dlog('restore_wiki: empty bag');

            return;
        }

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        /** @var CWikiRepository $repo */
        $repo = $em->getRepository(CWiki::class);

        /** @var ObjectRepository $confRepo */
        $confRepo = $em->getRepository(CWikiConf::class);

        /** @var CWikiCategoryRepository $categoryRepo */
        $categoryRepo = $em->getRepository(CWikiCategory::class);

        /** @var ObjectRepository $discussionRepo */
        $discussionRepo = $em->getRepository(CWikiDiscuss::class);

        /** @var CourseEntity|null $courseEntity */
        $courseEntity = $this->destinationCourse();
        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_wiki: missing destination course entity', [
                'course_id' => (int) $this->destination_course_id,
            ]);

            return;
        }

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;

        $cid = (int) $this->destination_course_id;
        $sid = (int) ($sessionEntity?->getId() ?? 0);

        $pageIdMap = [];
        $logicalPageIdMap = [];
        $basePageIdCache = [];
        $confCreatedForPage = [];
        $startedSourcePages = [];
        $destinationReflinks = [];
        $skippedSourcePages = [];
        $categoryPathCache = [];
        $discussionsRestoredForPage = [];

        $this->dlog('restore_wiki: begin', [
            'count' => \count($bag),
            'session_arg' => (int) $sessionId,
            'resolved_sid' => $sid,
            'bucket' => (string) $bucketKey,
            'policy' => (int) ($this->file_option ?? -1),
        ]);

        $resolveBasePageId = function (string $reflink, int $groupId) use ($repo, $cid, &$basePageIdCache): int {
            $key = $reflink.'|'.$groupId;
            if (\array_key_exists($key, $basePageIdCache)) {
                return (int) $basePageIdCache[$key];
            }

            $qb = $repo->createQueryBuilder('w')
                ->andWhere('w.cId = :cid')->setParameter('cid', $cid)
                ->andWhere('w.reflink = :r')->setParameter('r', $reflink)
                ->andWhere('COALESCE(w.groupId,0) = :gid')->setParameter('gid', $groupId)
                ->andWhere('COALESCE(w.sessionId,0) = 0')
                ->addOrderBy('w.version', 'DESC')
                ->addOrderBy('w.iid', 'DESC')
                ->setMaxResults(1)
            ;

            /** @var CWiki|null $base */
            $base = $qb->getQuery()->getOneOrNullResult();
            $basePid = 0;

            if ($base instanceof CWiki) {
                $basePid = (int) (($base->getPageId() ?: $base->getIid()) ?: 0);
            }

            $basePageIdCache[$key] = $basePid;

            return $basePid;
        };

        $findOrCreateCategory = function (array $path) use (
            $categoryRepo,
            $courseEntity,
            $sessionEntity,
            $em,
            $sid,
            &$categoryPathCache,
        ): ?CWikiCategory {
            $parent = null;
            foreach ($path as $node) {
                $node = \is_object($node) ? (array) $node : $node;
                if (!\is_array($node)) {
                    continue;
                }

                $title = trim((string) ($node['title'] ?? ''));
                if ('' === $title) {
                    continue;
                }

                $parentId = (int) ($parent?->getId() ?? 0);
                $cacheKey = $sid.'|'.$parentId.'|'.mb_strtolower($title);
                if (isset($categoryPathCache[$cacheKey])) {
                    $parent = $categoryPathCache[$cacheKey];

                    continue;
                }

                $qb = $categoryRepo->createQueryBuilder('category')
                    ->andWhere('category.course = :course')
                    ->andWhere('category.title = :title')
                    ->setParameter('course', $courseEntity)
                    ->setParameter('title', $title)
                    ->setMaxResults(1)
                ;
                if ($sessionEntity instanceof SessionEntity) {
                    $qb->andWhere('category.session = :session')->setParameter('session', $sessionEntity);
                } else {
                    $qb->andWhere('category.session IS NULL');
                }
                if ($parent instanceof CWikiCategory) {
                    $qb->andWhere('category.parent = :parent')->setParameter('parent', $parent);
                } else {
                    $qb->andWhere('category.parent IS NULL');
                }

                /** @var CWikiCategory|null $category */
                $category = $qb->getQuery()->getOneOrNullResult();
                if (!$category instanceof CWikiCategory) {
                    $category = new CWikiCategory();
                    $category->setCourse($courseEntity);
                    $category->setSession($sessionEntity);
                    $category->setTitle($title);
                    $category->setParent($parent);
                    $em->persist($category);
                    $em->flush();
                }

                $categoryPathCache[$cacheKey] = $category;
                $parent = $category;
            }

            return $parent;
        };

        foreach ($bag as $legacyId => $res) {
            if (!\is_object($res)) {
                continue;
            }

            $destId = $res->destination_id ?? null;
            if (null !== $destId && (int) $destId > 0) {
                $this->dlog('restore_wiki: skip already mapped', [
                    'legacy_id' => (string) $legacyId,
                    'destination_id' => (int) $destId,
                    'resolved_sid' => $sid,
                ]);

                continue;
            }

            $obj = \is_object($res->obj ?? null) ? $res->obj : (object) [];
            $src = !empty((array) $obj) ? $obj : $res;

            try {
                $rawTitle = (string) ($src->title ?? $src->name ?? '');
                $rawReflink = trim((string) ($src->reflink ?? ''));
                $content = (string) ($src->content ?? '');
                $comment = (string) ($src->comment ?? '');
                $progress = (string) ($src->progress ?? '');
                $version = (int) ($src->version ?? 1);

                $groupId = 0;
                $userId = (int) ($src->user_id ?? $src->userId ?? $this->currentUserId());

                $srcPageId = (int) ($src->page_id ?? $src->pageId ?? 0);
                if ($srcPageId <= 0) {
                    $srcPageId = (int) $legacyId;
                }

                $content = $this->rewriteHtmlForCourse($content, (int) $sessionId, '[wiki.page]');

                if ('' === trim($rawTitle)) {
                    $rawTitle = 'Wiki page';
                }
                if ('' === trim($content)) {
                    $content = '<p>&nbsp;</p>';
                }

                $makeSlug = static function (string $s): string {
                    $s = strtolower(trim($s));
                    $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?: '';
                    $s = trim($s, '-');

                    return '' === $s ? 'page' : $s;
                };

                $titleSlug = $makeSlug($rawTitle);
                $normalizedImportedReflink = '' !== $rawReflink ? $makeSlug($rawReflink) : '';
                $reflink = '' !== $normalizedImportedReflink ? $normalizedImportedReflink : $titleSlug;

                if (
                    '' !== $titleSlug
                    && '' !== $normalizedImportedReflink
                    && mb_strlen($normalizedImportedReflink) + 1 === mb_strlen($titleSlug)
                    && mb_substr($titleSlug, 1) === $normalizedImportedReflink
                ) {
                    $reflink = $titleSlug;
                }

                $sourceLogicalKey = $srcPageId.'|'.$groupId;
                if (isset($destinationReflinks[$sourceLogicalKey])) {
                    $reflink = $destinationReflinks[$sourceLogicalKey];
                }
                if (isset($skippedSourcePages[$sourceLogicalKey])) {
                    continue;
                }
                $logicalKey = $reflink.'|'.$groupId;

                $qbExists = $repo->createQueryBuilder('w')
                    ->select('w.iid')
                    ->andWhere('w.cId = :cid')->setParameter('cid', $cid)
                    ->andWhere('w.reflink = :r')->setParameter('r', $reflink)
                    ->andWhere('COALESCE(w.groupId,0) = :gid')->setParameter('gid', $groupId)
                ;

                if ($sid > 0) {
                    $qbExists->andWhere('COALESCE(w.sessionId,0) = :sid')->setParameter('sid', $sid);
                } else {
                    $qbExists->andWhere('COALESCE(w.sessionId,0) = 0');
                }

                $exists = (bool) $qbExists->getQuery()->getOneOrNullResult();

                if ($exists && !isset($startedSourcePages[$sourceLogicalKey])) {
                    switch ($this->file_option) {
                        case FILE_SKIP:
                            $skippedSourcePages[$sourceLogicalKey] = true;
                            $qbLast = $repo->createQueryBuilder('w')
                                ->andWhere('w.cId = :cid')->setParameter('cid', $cid)
                                ->andWhere('w.reflink = :r')->setParameter('r', $reflink)
                                ->andWhere('COALESCE(w.groupId,0) = :gid')->setParameter('gid', $groupId)
                                ->orderBy('w.version', 'DESC')
                                ->setMaxResults(1)
                            ;

                            if ($sid > 0) {
                                $qbLast->andWhere('COALESCE(w.sessionId,0) = :sid')->setParameter('sid', $sid);
                            } else {
                                $qbLast->andWhere('COALESCE(w.sessionId,0) = 0');
                            }

                            /** @var CWiki|null $last */
                            $last = $qbLast->getQuery()->getOneOrNullResult();

                            $destWikiIid = $last ? (int) $last->getIid() : 0;
                            $destPageId = $last ? (int) ($last->getPageId() ?: $last->getIid()) : 0;

                            $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                            $this->course->resources[$bucketKey][$legacyId]->destination_id = $destWikiIid;
                            $this->course->resources[$bucketKey][$legacyId]->destination_page_id = $destPageId;
                            $res->destination_id = $destWikiIid;
                            $res->destination_page_id = $destPageId;

                            $this->dlog('restore_wiki: exists -> skip', [
                                'reflink' => $reflink,
                                'wiki_iid' => $destWikiIid,
                                'page_id' => $destPageId,
                                'resolved_sid' => $sid,
                            ]);

                            continue 2;

                        case FILE_RENAME:
                            $baseSlug = $makeSlug($reflink);
                            $baseTitle = $rawTitle;
                            $i = 1;

                            $isTaken = function (string $slug) use ($repo, $cid, $sid, $groupId): bool {
                                $qb = $repo->createQueryBuilder('w')
                                    ->select('w.iid')
                                    ->andWhere('w.cId = :cid')->setParameter('cid', $cid)
                                    ->andWhere('w.reflink = :r')->setParameter('r', $slug)
                                    ->andWhere('COALESCE(w.groupId,0) = :gid')->setParameter('gid', $groupId)
                                    ->setMaxResults(1)
                                ;

                                if ($sid > 0) {
                                    $qb->andWhere('COALESCE(w.sessionId,0) = :sid')->setParameter('sid', $sid);
                                } else {
                                    $qb->andWhere('COALESCE(w.sessionId,0) = 0');
                                }

                                return (bool) $qb->getQuery()->getOneOrNullResult();
                            };

                            $trySlug = $baseSlug.'-'.$i;
                            while ($isTaken($trySlug)) {
                                $trySlug = $baseSlug.'-'.(++$i);
                            }

                            $reflink = $trySlug;
                            $rawTitle = $baseTitle.' ('.$i.')';
                            $logicalKey = $reflink.'|'.$groupId;

                            $destinationReflinks[$sourceLogicalKey] = $reflink;
                            $this->dlog('restore_wiki: renamed', [
                                'reflink' => $reflink,
                                'title' => $rawTitle,
                                'resolved_sid' => $sid,
                            ]);

                            break;

                        case FILE_OVERWRITE:
                            $qbAll = $repo->createQueryBuilder('w')
                                ->andWhere('w.cId = :cid')->setParameter('cid', $cid)
                                ->andWhere('w.reflink = :r')->setParameter('r', $reflink)
                                ->andWhere('COALESCE(w.groupId,0) = :gid')->setParameter('gid', $groupId)
                            ;

                            if ($sid > 0) {
                                $qbAll->andWhere('COALESCE(w.sessionId,0) = :sid')->setParameter('sid', $sid);
                            } else {
                                $qbAll->andWhere('COALESCE(w.sessionId,0) = 0');
                            }

                            /** @var CWiki[] $oldVersions */
                            $oldVersions = $qbAll->getQuery()->getResult();
                            $oldPageIds = [];
                            foreach ($oldVersions as $oldVersion) {
                                $oldPageId = (int) ($oldVersion->getPageId() ?? 0);
                                if ($oldPageId > 0) {
                                    $oldPageIds[$oldPageId] = $oldPageId;
                                }
                                $em->remove($oldVersion);
                            }
                            foreach ($oldPageIds as $oldPageId) {
                                foreach ($confRepo->findBy(['cId' => $cid, 'pageId' => $oldPageId]) as $oldConf) {
                                    $em->remove($oldConf);
                                }
                                foreach ($discussionRepo->findBy(['cId' => $cid, 'publicationId' => $oldPageId]) as $oldDiscussion) {
                                    $em->remove($oldDiscussion);
                                }
                            }
                            $em->flush();

                            $this->dlog('restore_wiki: removed old pages (overwrite)', [
                                'reflink' => $reflink,
                                'resolved_sid' => $sid,
                            ]);

                            break;

                        default:
                            continue 2;
                    }
                }

                $wiki = new CWiki();
                $wiki->setCId($cid);
                $wiki->setSessionId($sid);
                $wiki->setGroupId($groupId);
                $wiki->setReflink($reflink);
                $wiki->setTitle($rawTitle);
                $wiki->setContent($content);
                $wiki->setComment($comment);
                $wiki->setProgress($progress);
                $wiki->setVersion($version > 0 ? $version : 1);
                $wiki->setUserId($userId);

                try {
                    $dtimeStr = (string) ($src->dtime ?? '');
                    $wiki->setDtime('' !== trim($dtimeStr) ? new DateTime($dtimeStr) : new DateTime('now', new DateTimeZone('UTC')));
                } catch (Throwable) {
                    $wiki->setDtime(new DateTime('now', new DateTimeZone('UTC')));
                }

                $wiki->setIsEditing(0);
                $wiki->setTimeEdit(null);
                $wiki->setHits((int) ($src->hits ?? 0));
                $wiki->setAddlock((int) ($src->addlock ?? 1));
                $wiki->setEditlock((int) ($src->editlock ?? 0));
                $wiki->setVisibility((int) ($src->visibility ?? 1));
                $wiki->setAddlockDisc((int) ($src->addlock_disc ?? 1));
                $wiki->setVisibilityDisc((int) ($src->visibility_disc ?? 1));
                $wiki->setRatinglockDisc((int) ($src->ratinglock_disc ?? 1));
                $wiki->setAssignment((int) ($src->assignment ?? 0));
                $wiki->setScore(isset($src->score) ? (int) $src->score : 0);
                $wiki->setLinksto((string) ($src->linksto ?? ''));
                $wiki->setTag((string) ($src->tag ?? ''));
                $wiki->setUserIp((string) ($src->user_ip ?? Container::getRequest()?->getClientIp() ?? '127.0.0.1'));

                if (method_exists($wiki, 'setParent')) {
                    $wiki->setParent($courseEntity);
                }
                if (method_exists($wiki, 'setCreator')) {
                    $wiki->setCreator($this->userOrCurrent());
                }

                $groupEntity = null;
                if (method_exists($wiki, 'addCourseLink')) {
                    $wiki->addCourseLink($courseEntity, $sessionEntity, $groupEntity);
                }

                $em->persist($wiki);
                $em->flush();

                $destPageId = (int) ($logicalPageIdMap[$logicalKey] ?? 0);

                if ($destPageId <= 0 && $sid > 0) {
                    $basePid = (int) $resolveBasePageId($reflink, $groupId);
                    if ($basePid > 0) {
                        $destPageId = $basePid;
                        $logicalPageIdMap[$logicalKey] = $destPageId;
                    }
                }

                if ($destPageId <= 0) {
                    $destPageId = (int) ($pageIdMap[$srcPageId] ?? 0);
                }

                if ($destPageId <= 0) {
                    $destPageId = (int) ($wiki->getIid() ?? 0);
                    $pageIdMap[$srcPageId] = $destPageId;
                }

                if ($destPageId > 0) {
                    $logicalPageIdMap[$logicalKey] = $destPageId;
                }

                $wiki->setPageId($destPageId);
                $categoryPaths = $src->category_paths ?? $res->category_paths ?? [];
                if (\is_array($categoryPaths)) {
                    foreach ($categoryPaths as $categoryPath) {
                        $categoryPath = \is_object($categoryPath) ? (array) $categoryPath : $categoryPath;
                        if (!\is_array($categoryPath)) {
                            continue;
                        }
                        $category = $findOrCreateCategory($categoryPath);
                        if ($category instanceof CWikiCategory) {
                            $wiki->addCategory($category);
                        }
                    }
                }
                $em->flush();

                if (!isset($confCreatedForPage[$destPageId])) {
                    $existingConf = $confRepo->findOneBy([
                        'cId' => $cid,
                        'pageId' => $destPageId,
                    ]);

                    if (!$existingConf) {
                        $conf = new CWikiConf();
                        $conf->setCId($cid);
                        $conf->setPageId($destPageId);
                        $conf->setTask((string) ($src->task ?? ''));
                        $conf->setFeedback1((string) ($src->feedback1 ?? ''));
                        $conf->setFeedback2((string) ($src->feedback2 ?? ''));
                        $conf->setFeedback3((string) ($src->feedback3 ?? ''));
                        $conf->setFprogress1((string) ($src->fprogress1 ?? ''));
                        $conf->setFprogress2((string) ($src->fprogress2 ?? ''));
                        $conf->setFprogress3((string) ($src->fprogress3 ?? ''));

                        if (isset($src->max_size)) {
                            $conf->setMaxSize((int) $src->max_size);
                        }
                        $conf->setMaxText(isset($src->max_text) ? (int) $src->max_text : 0);
                        $conf->setMaxVersion(isset($src->max_version) ? (int) $src->max_version : 0);

                        try {
                            $conf->setStartdateAssig(!empty($src->startdate_assig) ? new DateTime((string) $src->startdate_assig) : null);
                        } catch (Throwable) {
                            $conf->setStartdateAssig(null);
                        }

                        try {
                            $conf->setEnddateAssig(!empty($src->enddate_assig) ? new DateTime((string) $src->enddate_assig) : null);
                        } catch (Throwable) {
                            $conf->setEnddateAssig(null);
                        }

                        $conf->setDelayedsubmit(isset($src->delayedsubmit) ? (int) $src->delayedsubmit : 0);

                        $em->persist($conf);
                        $em->flush();
                    }

                    $confCreatedForPage[$destPageId] = true;
                }

                $discussions = $src->discussions ?? $res->discussions ?? [];
                if (!isset($discussionsRestoredForPage[$sourceLogicalKey]) && \is_array($discussions)) {
                    foreach ($discussions as $discussionData) {
                        $discussionData = \is_object($discussionData) ? (array) $discussionData : $discussionData;
                        if (!\is_array($discussionData)) {
                            continue;
                        }

                        $discussion = new CWikiDiscuss();
                        $discussion->setCId($cid);
                        $discussion->setPublicationId($destPageId);
                        $discussion->setUsercId((int) ($discussionData['user_id'] ?? $this->currentUserId()));
                        $discussion->setComment((string) ($discussionData['comment'] ?? ''));
                        $discussion->setPScore((string) ($discussionData['score'] ?? '-'));

                        try {
                            $discussion->setDtime(new DateTime((string) ($discussionData['dtime'] ?? 'now')));
                        } catch (Throwable) {
                            $discussion->setDtime(new DateTime('now', new DateTimeZone('UTC')));
                        }
                        $em->persist($discussion);
                    }
                    $em->flush();
                    $discussionsRestoredForPage[$sourceLogicalKey] = true;
                }

                $startedSourcePages[$sourceLogicalKey] = true;
                $destinationReflinks[$sourceLogicalKey] = $reflink;
                $destWikiIid = (int) ($wiki->getIid() ?? 0);

                $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                $this->course->resources[$bucketKey][$legacyId]->destination_id = $destWikiIid;
                $this->course->resources[$bucketKey][$legacyId]->destination_page_id = $destPageId;
                $res->destination_id = $destWikiIid;
                $res->destination_page_id = $destPageId;

                $this->dlog('restore_wiki: created', [
                    'iid' => $destWikiIid,
                    'page_id' => $destPageId,
                    'reflink' => $reflink,
                    'title' => $rawTitle,
                    'version' => (int) ($wiki->getVersion() ?? 0),
                    'resolved_sid' => $sid,
                ]);
            } catch (Throwable $e) {
                $this->dlog('restore_wiki: failed', [
                    'error' => $e->getMessage(),
                    'legacy_id' => (string) $legacyId,
                    'resolved_sid' => $sid,
                ]);
            }
        }

        $this->dlog('restore_wiki: done', [
            'count' => \count($bag),
            'resolved_sid' => $sid,
        ]);
    }

    /**
     * Restore "Attendance" resources (register + calendar slots).
     *
     * @param mixed $sessionId
     */
    public function restore_attendance($sessionId = 0): void
    {
        $bucketKey = null;
        if (isset($this->course->resources[RESOURCE_ATTENDANCE]) && \is_array($this->course->resources[RESOURCE_ATTENDANCE])) {
            $bucketKey = RESOURCE_ATTENDANCE;
        } elseif (isset($this->course->resources['attendance']) && \is_array($this->course->resources['attendance'])) {
            $bucketKey = 'attendance';
        }

        $bag = null !== $bucketKey ? ($this->course->resources[$bucketKey] ?? []) : [];

        if (empty($bag)) {
            $this->debug && error_log('COURSE_DEBUG: restore_attendance: empty bag.');

            return;
        }

        $em = Container::getEntityManager();

        /** @var CourseEntity|null $courseEntity */
        $courseEntity = $this->destinationCourse();
        if (!$courseEntity instanceof CourseEntity) {
            $this->debug && error_log('COURSE_DEBUG: restore_attendance: missing destination course entity.');

            return;
        }

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;
        $repo = Container::getAttendanceRepository();
        $findExisting = function (string $title) use ($repo, $courseEntity, $sessionEntity): ?CAttendance {
            $qb = $repo->createQueryBuilder('resource')
                ->innerJoin('resource.resourceNode', 'n')
                ->innerJoin('n.resourceLinks', 'l')
                ->andWhere('l.course = :course')->setParameter('course', $courseEntity)
                ->andWhere('resource.title = :title')->setParameter('title', $title)
                ->setMaxResults(1)
            ;

            if ($sessionEntity) {
                $qb->andWhere('l.session = :session')->setParameter('session', $sessionEntity);
            } else {
                $qb->andWhere('l.session IS NULL');
            }

            return $qb->getQuery()->getOneOrNullResult();
        };

        $makeUniqueTitle = function (string $base) use ($findExisting): string {
            $base = '' !== trim($base) ? $base : 'Attendance';
            if (!$findExisting($base)) {
                return $base;
            }

            $i = 1;
            do {
                $try = $base.' ('.$i.')';
                $i++;
            } while ($findExisting($try));

            return $try;
        };

        foreach ($bag as $legacyId => $att) {
            try {
                if (!\is_object($att)) {
                    continue;
                }

                $payload = [];
                if (isset($att->params) && \is_array($att->params)) {
                    $payload = $att->params;
                } elseif (isset($att->obj) && \is_object($att->obj)) {
                    $payload = (array) $att->obj;
                } else {
                    $payload = (array) $att;
                }

                $title = trim((string) (
                    $payload['title']
                    ?? $payload['name']
                    ?? ($att->title ?? null)
                    ?? ($att->name ?? null)
                    ?? ''
                ));
                if ('' === $title) {
                    $title = 'Attendance';
                }

                $desc = (string) ($payload['description'] ?? $payload['intro'] ?? $payload['introtext'] ?? '');
                $desc = $this->rewriteHtmlForCourse($desc, (int) $sessionId, '[attendance.main]');

                $active = (int) ($payload['active'] ?? 1);
                $qualTitle = (string) ($payload['attendance_qualify_title'] ?? $payload['grade_title'] ?? '');
                $qualMax = (int) ($payload['attendance_qualify_max'] ?? $payload['grade_max'] ?? 0);
                $weight = (float) ($payload['attendance_weight'] ?? 0.0);
                $locked = (int) ($payload['locked'] ?? 0);
                $requireUnique = (bool) ($payload['require_unique'] ?? false);

                $existing = $findExisting($title);
                $policy = (int) ($this->file_option ?? FILE_RENAME);

                if ($existing) {
                    $dstIid = (int) $existing->getIid();

                    if (FILE_SKIP === $policy) {
                        $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                        $this->course->resources[$bucketKey][$legacyId]->destination_id = $dstIid;
                        $att->destination_id = $dstIid;

                        continue;
                    }

                    if (FILE_OVERWRITE === $policy) {
                        $existing
                            ->setTitle($title)
                            ->setDescription($desc)
                            ->setActive($active)
                            ->setAttendanceQualifyTitle($qualTitle)
                            ->setAttendanceQualifyMax($qualMax)
                            ->setAttendanceWeight($weight)
                            ->setLocked($locked)
                            ->setRequireUnique($requireUnique)
                        ;

                        foreach ($existing->getCalendars() as $oldCal) {
                            $em->remove($oldCal);
                        }

                        $em->flush();

                        $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                        $this->course->resources[$bucketKey][$legacyId]->destination_id = $dstIid;
                        $att->destination_id = $dstIid;

                        $target = $existing;
                    } else {
                        $title = $makeUniqueTitle($title);
                        $target = null;
                    }
                } else {
                    $target = null;
                }

                if (!$target instanceof CAttendance) {
                    $a = (new CAttendance())
                        ->setTitle($title)
                        ->setDescription($desc)
                        ->setActive($active)
                        ->setAttendanceQualifyTitle($qualTitle)
                        ->setAttendanceQualifyMax($qualMax)
                        ->setAttendanceWeight($weight)
                        ->setLocked($locked)
                        ->setRequireUnique($requireUnique)
                    ;

                    $a->setParent($courseEntity);
                    $a->setCreator($this->userOrCurrent());
                    $a->addCourseLink($courseEntity, $sessionEntity);

                    $repo->create($a);
                    $em->flush();

                    $target = $a;

                    $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                    $this->course->resources[$bucketKey][$legacyId]->destination_id = (int) $a->getIid();
                    $att->destination_id = (int) $a->getIid();
                }

                $calList = [];
                if (isset($payload['attendance_calendar']) && \is_array($payload['attendance_calendar'])) {
                    $calList = $payload['attendance_calendar'];
                } elseif (isset($payload['attendance_calendar_list']) && \is_array($payload['attendance_calendar_list'])) {
                    $calList = $payload['attendance_calendar_list'];
                } elseif (isset($payload['calendars']) && \is_array($payload['calendars'])) {
                    $calList = $payload['calendars'];
                } elseif (isset($att->attendance_calendar) && \is_array($att->attendance_calendar)) {
                    $calList = $att->attendance_calendar;
                } elseif (isset($att->attendance_calendar_list) && \is_array($att->attendance_calendar_list)) {
                    $calList = $att->attendance_calendar_list;
                } elseif (isset($att->calendars) && \is_array($att->calendars)) {
                    $calList = $att->calendars;
                } elseif (isset($att->obj) && \is_object($att->obj)) {
                    if (isset($att->obj->attendance_calendar) && \is_array($att->obj->attendance_calendar)) {
                        $calList = $att->obj->attendance_calendar;
                    } elseif (isset($att->obj->attendance_calendar_list) && \is_array($att->obj->attendance_calendar_list)) {
                        $calList = $att->obj->attendance_calendar_list;
                    } elseif (isset($att->obj->calendars) && \is_array($att->obj->calendars)) {
                        $calList = $att->obj->calendars;
                    }
                }

                foreach ($calList as $c) {
                    $c = \is_array($c) ? $c : (array) $c;

                    $rawDate = $c['date_time'] ?? $c['dateTime'] ?? $c['datetime'] ?? $c['start_date'] ?? null;
                    if (null === $rawDate || '' === trim((string) $rawDate)) {
                        continue;
                    }

                    $dt = $this->toUtcDateTime($rawDate);
                    $done = (bool) ($c['done_attendance'] ?? $c['doneAttendance'] ?? false);
                    $blocked = (bool) ($c['blocked'] ?? false);
                    $duration = \array_key_exists('duration', $c) ? (null !== $c['duration'] ? (int) $c['duration'] : null) : null;

                    $cal = (new CAttendanceCalendar())
                        ->setAttendance($target)
                        ->setDateTime($dt)
                        ->setDoneAttendance($done)
                        ->setBlocked($blocked)
                        ->setDuration($duration)
                    ;

                    $em->persist($cal);
                }

                $em->flush();
            } catch (Throwable $e) {
                error_log('COURSE_DEBUG: restore_attendance: failed: '.$e->getMessage());

                continue;
            }
        }
    }

    /**
     * Restore "Thematic" resources for the destination course.
     *
     * @param mixed $sessionId
     */
    public function restore_thematic($sessionId = 0): void
    {
        $bucketKey = null;
        if (isset($this->course->resources[RESOURCE_THEMATIC]) && \is_array($this->course->resources[RESOURCE_THEMATIC])) {
            $bucketKey = RESOURCE_THEMATIC;
        } elseif (isset($this->course->resources['thematic']) && \is_array($this->course->resources['thematic'])) {
            $bucketKey = 'thematic';
        }

        $bag = null !== $bucketKey ? ($this->course->resources[$bucketKey] ?? []) : [];

        if (empty($bag)) {
            $this->debug && error_log('COURSE_DEBUG: restore_thematic: empty bag.');

            return;
        }

        $em = Container::getEntityManager();

        /** @var CourseEntity|null $courseEntity */
        $courseEntity = $this->destinationCourse();
        if (!$courseEntity instanceof CourseEntity) {
            $this->debug && error_log('COURSE_DEBUG: restore_thematic: missing destination course entity.');

            return;
        }

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;
        $repo = Container::getThematicRepository();
        $findExisting = function (string $title) use ($repo, $courseEntity, $sessionEntity): ?CThematic {
            $qb = $repo->createQueryBuilder('resource')
                ->innerJoin('resource.resourceNode', 'n')
                ->innerJoin('n.resourceLinks', 'l')
                ->andWhere('l.course = :course')->setParameter('course', $courseEntity)
                ->andWhere('resource.title = :title')->setParameter('title', $title)
                ->setMaxResults(1)
            ;

            if ($sessionEntity) {
                $qb->andWhere('l.session = :session')->setParameter('session', $sessionEntity);
            } else {
                $qb->andWhere('l.session IS NULL');
            }

            return $qb->getQuery()->getOneOrNullResult();
        };

        $makeUniqueTitle = function (string $base) use ($findExisting): string {
            $base = '' !== trim($base) ? $base : 'Thematic';
            if (!$findExisting($base)) {
                return $base;
            }

            $i = 1;
            do {
                $try = $base.' ('.$i.')';
                $i++;
            } while ($findExisting($try));

            return $try;
        };

        foreach ($bag as $legacyId => $t) {
            try {
                if (!\is_object($t)) {
                    continue;
                }

                $payload = [];
                if (isset($t->params) && \is_array($t->params)) {
                    $payload = $t->params;
                } elseif (isset($t->obj) && \is_object($t->obj)) {
                    $payload = (array) $t->obj;
                } else {
                    $payload = (array) $t;
                }

                $title = trim((string) (
                    $payload['title']
                    ?? $payload['name']
                    ?? ($t->title ?? null)
                    ?? ($t->name ?? null)
                    ?? ''
                ));
                if ('' === $title) {
                    $title = 'Thematic';
                }

                $content = (string) ($payload['content'] ?? $payload['summary'] ?? $payload['description'] ?? $payload['intro'] ?? '');
                $active = (bool) ($payload['active'] ?? true);

                $content = $this->rewriteHtmlForCourse($content, (int) $sessionId, '[thematic.main]');

                $existing = $findExisting($title);
                $policy = (int) ($this->file_option ?? FILE_RENAME);

                if ($existing) {
                    $dstIid = (int) $existing->getIid();

                    if (FILE_SKIP === $policy) {
                        $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                        $this->course->resources[$bucketKey][$legacyId]->destination_id = $dstIid;
                        $t->destination_id = $dstIid;

                        continue;
                    }

                    if (FILE_OVERWRITE === $policy) {
                        $existing->setTitle($title)->setContent($content)->setActive($active);

                        foreach ($existing->getAdvances() as $oldAdv) {
                            $em->remove($oldAdv);
                        }
                        foreach ($existing->getPlans() as $oldPlan) {
                            $em->remove($oldPlan);
                        }
                        $em->flush();

                        $thematic = $existing;

                        $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                        $this->course->resources[$bucketKey][$legacyId]->destination_id = $dstIid;
                        $t->destination_id = $dstIid;
                    } else {
                        $title = $makeUniqueTitle($title);
                        $thematic = null;
                    }
                } else {
                    $thematic = null;
                }

                if (!$thematic instanceof CThematic) {
                    $thematic = (new CThematic())
                        ->setTitle($title)
                        ->setContent($content)
                        ->setActive($active)
                    ;

                    $thematic->setParent($courseEntity);
                    $thematic->setCreator($this->userOrCurrent());
                    $thematic->addCourseLink($courseEntity, $sessionEntity);

                    $repo->create($thematic);
                    $em->flush();

                    $this->course->resources[$bucketKey][$legacyId] ??= new stdClass();
                    $this->course->resources[$bucketKey][$legacyId]->destination_id = (int) $thematic->getIid();
                    $t->destination_id = (int) $thematic->getIid();
                }

                $advList = [];
                if (isset($payload['thematic_advance_list']) && \is_array($payload['thematic_advance_list'])) {
                    $advList = $payload['thematic_advance_list'];
                } elseif (isset($payload['thematic_advances']) && \is_array($payload['thematic_advances'])) {
                    $advList = $payload['thematic_advances'];
                } elseif (isset($payload['advances']) && \is_array($payload['advances'])) {
                    $advList = $payload['advances'];
                } elseif (isset($t->thematic_advance_list) && \is_array($t->thematic_advance_list)) {
                    $advList = $t->thematic_advance_list;
                } elseif (isset($t->thematic_advance) && \is_array($t->thematic_advance)) {
                    $advList = $t->thematic_advance;
                } elseif (isset($t->obj) && \is_object($t->obj)) {
                    if (isset($t->obj->thematic_advance_list) && \is_array($t->obj->thematic_advance_list)) {
                        $advList = $t->obj->thematic_advance_list;
                    } elseif (isset($t->obj->thematic_advance) && \is_array($t->obj->thematic_advance)) {
                        $advList = $t->obj->thematic_advance;
                    } elseif (isset($t->obj->advances) && \is_array($t->obj->advances)) {
                        $advList = $t->obj->advances;
                    }
                }

                foreach ($advList as $adv) {
                    $adv = \is_array($adv) ? $adv : (array) $adv;

                    $advContent = (string) ($adv['content'] ?? '');
                    $advContent = $this->rewriteHtmlForCourse($advContent, (int) $sessionId, '[thematic.advance]');

                    $startDate = $this->toUtcDateTime($adv['start_date'] ?? $adv['startDate'] ?? null);

                    $duration = (int) ($adv['duration'] ?? 1);
                    $doneAdvance = (bool) ($adv['done_advance'] ?? $adv['doneAdvance'] ?? false);

                    $advance = (new CThematicAdvance())
                        ->setThematic($thematic)
                        ->setContent($advContent)
                        ->setStartDate($startDate)
                        ->setDuration($duration)
                        ->setDoneAdvance($doneAdvance)
                    ;

                    $srcAttId = (int) ($adv['attendance_id'] ?? 0);
                    if ($srcAttId > 0) {
                        $dstAttIid = $this->resolveDestinationIid(RESOURCE_ATTENDANCE, $srcAttId);
                        if ($dstAttIid > 0) {
                            $dstAtt = $em->getRepository(CAttendance::class)->find($dstAttIid);
                            if ($dstAtt instanceof CAttendance) {
                                $advance->setAttendance($dstAtt);
                            }
                        }
                    }

                    $roomId = (int) ($adv['room_id'] ?? 0);
                    if ($roomId > 0) {
                        $room = $em->getRepository(Room::class)->find($roomId);
                        if ($room instanceof Room) {
                            $advance->setRoom($room);
                        }
                    }

                    $em->persist($advance);
                }

                $planList = [];
                if (isset($payload['thematic_plan_list']) && \is_array($payload['thematic_plan_list'])) {
                    $planList = $payload['thematic_plan_list'];
                } elseif (isset($payload['thematic_plans']) && \is_array($payload['thematic_plans'])) {
                    $planList = $payload['thematic_plans'];
                } elseif (isset($payload['plans']) && \is_array($payload['plans'])) {
                    $planList = $payload['plans'];
                } elseif (isset($t->thematic_plan_list) && \is_array($t->thematic_plan_list)) {
                    $planList = $t->thematic_plan_list;
                } elseif (isset($t->thematic_plan) && \is_array($t->thematic_plan)) {
                    $planList = $t->thematic_plan;
                } elseif (isset($t->obj) && \is_object($t->obj)) {
                    if (isset($t->obj->thematic_plan_list) && \is_array($t->obj->thematic_plan_list)) {
                        $planList = $t->obj->thematic_plan_list;
                    } elseif (isset($t->obj->thematic_plan) && \is_array($t->obj->thematic_plan)) {
                        $planList = $t->obj->thematic_plan;
                    } elseif (isset($t->obj->plans) && \is_array($t->obj->plans)) {
                        $planList = $t->obj->plans;
                    }
                }

                foreach ($planList as $pl) {
                    $pl = \is_array($pl) ? $pl : (array) $pl;

                    $plTitle = trim((string) ($pl['title'] ?? ''));
                    if ('' === $plTitle) {
                        $plTitle = 'Plan';
                    }

                    $plDesc = (string) ($pl['description'] ?? '');
                    $plDesc = $this->rewriteHtmlForCourse($plDesc, (int) $sessionId, '[thematic.plan]');

                    $descType = (int) ($pl['description_type'] ?? $pl['descriptionType'] ?? 0);

                    $plan = (new CThematicPlan())
                        ->setThematic($thematic)
                        ->setTitle($plTitle)
                        ->setDescription($plDesc)
                        ->setDescriptionType($descType)
                    ;

                    $em->persist($plan);
                }

                $em->flush();
            } catch (Throwable $e) {
                error_log('COURSE_DEBUG: restore_thematic: failed: '.$e->getMessage());

                continue;
            }
        }
    }

    private function toUtcDateTimeOrNull(mixed $value): ?DateTime
    {
        return empty($value) ? null : $this->toUtcDateTime($value);
    }

    /**
     * Normalize any value (string|DateTimeInterface|timestamp|null) into a UTC DateTime.
     *
     * @param mixed $value
     */
    private function toUtcDateTime($value): DateTime
    {
        $tz = new DateTimeZone('UTC');

        if ($value instanceof DateTimeInterface) {
            $dt = DateTimeImmutable::createFromInterface($value)->setTimezone($tz);

            return new DateTime($dt->format('Y-m-d H:i:s'), $tz);
        }

        if (\is_int($value) || (\is_string($value) && ctype_digit($value))) {
            $ts = (int) $value;
            $dt = (new DateTimeImmutable('@'.$ts))->setTimezone($tz);

            return new DateTime($dt->format('Y-m-d H:i:s'), $tz);
        }

        $s = trim((string) $value);
        if ('' === $s) {
            return new DateTime('now', $tz);
        }

        try {
            $dt = new DateTime($s, $tz);
            $dt->setTimezone($tz);

            return $dt;
        } catch (Throwable) {
            return new DateTime('now', $tz);
        }
    }

    /**
     * Resolve destination iid for a source id within a bucket using destination_id + params['id'] fallback.
     */
    private function resolveDestinationIid(string $bucket, int $srcId): int
    {
        $bag = $this->course->resources[$bucket] ?? [];
        if (isset($bag[$srcId]) && \is_object($bag[$srcId]) && !empty($bag[$srcId]->destination_id)) {
            return (int) $bag[$srcId]->destination_id;
        }

        foreach ($bag as $key => $res) {
            if (!\is_object($res)) {
                continue;
            }
            $p = (array) ($res->params ?? []);
            $id = (int) ($p['id'] ?? $key);
            if ($id === $srcId && !empty($res->destination_id)) {
                return (int) $res->destination_id;
            }
        }

        return 0;
    }

    /**
     * Restore Assignments (works) from backup selection.
     * - Honors file policy: FILE_SKIP (1), FILE_RENAME (2), FILE_OVERWRITE (3)
     * - Dedupe across multiple restore calls: if the same item was already restored, reuse it and adjust links.
     * - If "copy only session items" is enabled: skip base restore (sid=0) and enforce session-only link.
     */
    public function restore_works(int $sessionId = 0): void
    {
        if (!$this->course->has_resources(RESOURCE_WORK)) {
            return;
        }

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        $copyOnlySessionItems = (bool) (
            $this->course->copy_only_session_items
            ?? $this->course->copyOnlySessionItems
            ?? false
        );

        // If user asked to copy only session items, never restore works for sid=0.
        if ($copyOnlySessionItems && 0 === (int) $sessionId) {
            $this->dlog('restore_works: skipped base restore because copy_only_session_items is enabled', []);

            return;
        }

        // Resolve destination course entity safely.
        $courseEntity = $this->destinationCourse();

        if (!$courseEntity instanceof CourseEntity) {
            $destinationCode = (string) ($this->destination_course_code ?? $this->destination_code ?? '');
            if ('' !== $destinationCode) {
                $courseEntity = Container::getCourseRepository()->findOneByCode($destinationCode);
            }
        }

        if (!$courseEntity instanceof CourseEntity) {
            $this->dlog('restore_works: cannot resolve destination course entity, aborting', [
                'destination_course_id' => (int) ($this->destination_course_id ?? 0),
                'destination_course_code' => (string) ($this->destination_course_code ?? $this->destination_code ?? ''),
            ]);

            return;
        }

        $sessionEntity = $sessionId ? Container::getSessionRepository()->find((int) $sessionId) : null;

        /** @var CAssignmentRepository $pubRepo */
        $pubRepo = Container::getAssignmentRepository();

        $FILE_SKIP = \defined('FILE_SKIP') ? (int) FILE_SKIP : 1;
        $FILE_RENAME = \defined('FILE_RENAME') ? (int) FILE_RENAME : 2;
        $FILE_OVERWRITE = \defined('FILE_OVERWRITE') ? (int) FILE_OVERWRITE : 3;

        $filePolicy = (int) ($this->file_option ?? $FILE_RENAME);

        $mappedBySource = [];
        // enforce session-only link when copy_only_session_items is enabled.
        $ensureSessionOnlyLink = function (CAssignment $pub) use ($em, $courseEntity, $sessionEntity, $copyOnlySessionItems): void {
            if (!$copyOnlySessionItems || !$sessionEntity) {
                return;
            }

            // Ensure session link exists.
            try {
                if (!$pub->getFirstResourceLinkFromCourseSession($courseEntity, $sessionEntity)) {
                    $pub->addCourseLink($courseEntity, $sessionEntity);
                }
            } catch (Throwable) {
                // Ignore link creation failures.
            }

            // Remove base link (session IS NULL) to avoid showing it in base course and causing "exists" conflicts.
            try {
                if (method_exists($pub, 'getResourceNode') && $pub->getResourceNode()) {
                    $node = $pub->getResourceNode();
                    if (method_exists($node, 'getResourceLinks')) {
                        foreach ($node->getResourceLinks() as $rl) {
                            // Defensive checks
                            if (!method_exists($rl, 'getCourse') || !method_exists($rl, 'getSession')) {
                                continue;
                            }
                            $rlCourse = $rl->getCourse();
                            $rlSession = $rl->getSession();

                            $sameCourse = $rlCourse && method_exists($rlCourse, 'getId') && (int) $rlCourse->getId() === (int) $courseEntity->getId();
                            $isBase = null === $rlSession;

                            if ($sameCourse && $isBase) {
                                $em->remove($rl);
                            }
                        }
                        $em->flush();
                    }
                }
            } catch (Throwable) {
                // Ignore base-link removal failures.
            }
        };

        // strict "exists" check, avoiding "session IS NULL" when we are restoring session-only.
        $findExistingStrict = function (string $title) use ($em, $courseEntity, $sessionEntity, $sessionId): ?CAssignment {
            $qb = $em->createQueryBuilder();
            $qb
                ->select('w')
                ->from(CAssignment::class, 'w')
                ->innerJoin('w.resourceNode', 'rn')
                ->innerJoin('rn.resourceLinks', 'rl')
                ->andWhere('w.filetype = :ft')
                ->andWhere('w.publicationParent IS NULL')
                ->andWhere('w.active IN (0,1)')
                ->andWhere('w.title = :title')
                ->andWhere('rl.course = :course')
                ->setParameter('ft', 'folder')
                ->setParameter('title', $title)
                ->setParameter('course', $courseEntity)
                ->setMaxResults(1)
            ;

            if ((int) $sessionId > 0) {
                $qb->andWhere('rl.session = :session')->setParameter('session', $sessionEntity);
            } else {
                $qb->andWhere('rl.session IS NULL');
            }

            return $qb->getQuery()->getOneOrNullResult();
        };

        $this->dlog('restore_works: begin', [
            'count' => \count($this->course->resources[RESOURCE_WORK] ?? []),
            'policy' => $filePolicy,
            'session_id' => (int) $sessionId,
            'copy_only_session_items' => (bool) $copyOnlySessionItems,
        ]);

        foreach (($this->course->resources[RESOURCE_WORK] ?? []) as $legacyId => $obj) {
            $legacyId = (int) $legacyId;

            try {
                $p = (array) ($obj->params ?? []);
                $root = \is_object($obj) ? get_object_vars($obj) : (array) $obj;

                $legacyObj = [];
                if (isset($root['obj']) && \is_object($root['obj'])) {
                    $legacyObj = get_object_vars($root['obj']);
                } elseif (isset($root['obj']) && \is_array($root['obj'])) {
                    $legacyObj = $root['obj'];
                }

                $readFirst = static function (array ...$bags): string {
                    foreach ($bags as $bag) {
                        foreach (['title', 'name'] as $key) {
                            if (isset($bag[$key])) {
                                $value = trim((string) $bag[$key]);
                                if ('' !== $value) {
                                    return $value;
                                }
                            }
                        }
                    }

                    return '';
                };

                $readField = static function (string $key, array ...$bags) {
                    foreach ($bags as $bag) {
                        if (\array_key_exists($key, $bag)) {
                            return $bag[$key];
                        }
                    }

                    return null;
                };

                $sourceIid = (int) ($readField('iid', $p, $root, $legacyObj) ?? $legacyId);

                // If already restored earlier (even in another call), don't create again.
                $alreadyDst = (int) (($obj->destination_id ?? -1) ?: -1);
                if ($alreadyDst > 0) {
                    $pub = $em->find(CAssignment::class, $alreadyDst);
                    if ($pub instanceof CAssignment) {
                        $ensureSessionOnlyLink($pub);
                    }

                    $this->dlog('restore_works: reused already restored item', [
                        'src_id' => $legacyId,
                        'src_iid' => $sourceIid,
                        'dst_iid' => $alreadyDst,
                    ]);

                    continue;
                }

                // Dedupe within this call (in case build produced duplicates).
                if (isset($mappedBySource[$sourceIid])) {
                    $this->course->resources[RESOURCE_WORK][$legacyId] ??= new stdClass();
                    $this->course->resources[RESOURCE_WORK][$legacyId]->destination_id = (int) $mappedBySource[$sourceIid];

                    $this->dlog('restore_works: duplicate source entry ignored', [
                        'src_id' => $legacyId,
                        'src_iid' => $sourceIid,
                        'dst_iid' => (int) $mappedBySource[$sourceIid],
                    ]);

                    continue;
                }

                $title = $readFirst($p, $root, $legacyObj);
                if ('' === $title) {
                    $title = 'Work';
                }
                $baseTitle = $title;

                $rawDescription = (string) ($readField('description', $p, $root, $legacyObj) ?? '');
                $rewrittenDescription = $this->rewriteHtmlForCourse($rawDescription, (int) $sessionId, '[work.description]');

                $enableQualification = filter_var($p['enable_qualification'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $addToCalendar = filter_var($p['add_to_calendar'] ?? false, FILTER_VALIDATE_BOOLEAN);

                $expiresOn = null;
                if (!empty($p['expires_on'])) {
                    try {
                        $expiresOn = new DateTime((string) $p['expires_on']);
                    } catch (Throwable) {
                        $expiresOn = null;
                    }
                }

                $endsOn = null;
                if (!empty($p['ends_on'])) {
                    try {
                        $endsOn = new DateTime((string) $p['ends_on']);
                    } catch (Throwable) {
                        $endsOn = null;
                    }
                }

                if ($expiresOn && $endsOn && $endsOn < $expiresOn) {
                    $endsOn = clone $expiresOn;
                }

                $weight = isset($p['weight']) ? (float) $p['weight'] : 0.0;
                $qualification = isset($p['qualification']) ? (float) $p['qualification'] : 0.0;
                $allowText = isset($p['allow_text_assignment']) ? (int) $p['allow_text_assignment'] : 0;

                $defaultVisibility = filter_var($p['default_visibility'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $studentMayDelete = filter_var($p['student_delete_own_publication'] ?? false, FILTER_VALIDATE_BOOLEAN);

                $extensions = isset($p['extensions']) ? trim((string) $p['extensions']) : '';
                $extensions = '' !== $extensions ? $extensions : null;
                $allowMultipleFiles = filter_var($p['allow_multiple_files'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $maxSubmissions = max(0, min(1000, (int) ($p['max_submissions'] ?? 0)));

                $groupCategoryWorkId = 0;
                $postGroupId = 0;

                $creatorId = (int) ($p['user_id'] ?? 0);
                if ($creatorId <= 0) {
                    $creatorId = $this->currentUserId();
                }
                $creatorRef = $em->getReference(UserEntity::class, $creatorId);

                // Strict exists check: session-only must NOT match base (session NULL).
                $existing = $findExistingStrict($title);

                if ($existing) {
                    if ($filePolicy === $FILE_SKIP) {
                        $dstIid = (int) $existing->getIid();
                        $mappedBySource[$sourceIid] = $dstIid;

                        $this->course->resources[RESOURCE_WORK][$legacyId] ??= new stdClass();
                        $this->course->resources[RESOURCE_WORK][$legacyId]->destination_id = $dstIid;

                        $ensureSessionOnlyLink($existing);

                        $this->dlog('restore_works: skipped (exists)', [
                            'src_id' => $legacyId,
                            'src_iid' => $sourceIid,
                            'dst_iid' => $dstIid,
                            'title' => (string) $existing->getTitle(),
                        ]);

                        continue;
                    }

                    if ($filePolicy === $FILE_RENAME) {
                        $n = 1;
                        while (true) {
                            $candidate = $baseTitle.' ('.$n.')';
                            $dup = $findExistingStrict($candidate);

                            if (!$dup) {
                                $title = $candidate;

                                break;
                            }

                            $n++;
                            if ($n > 5000) {
                                $this->dlog('restore_works: rename safeguard triggered, skipping', [
                                    'src_id' => $legacyId,
                                    'src_iid' => $sourceIid,
                                    'base_title' => $baseTitle,
                                ]);

                                continue 2;
                            }
                        }

                        $existing = null; // force create
                    }
                    // FILE_OVERWRITE keeps $existing
                }

                if (!$existing) {
                    $pub = (new CAssignment())
                        ->setTitle($title)
                        ->setDescription($rewrittenDescription)
                        ->setFiletype('folder')
                        ->setContainsFile(0)
                        ->setWeight($weight)
                        ->setQualification($qualification)
                        ->setAllowTextAssignment($allowText)
                        ->setDefaultVisibility($defaultVisibility)
                        ->setStudentDeleteOwnPublication($studentMayDelete)
                        ->setExtensions($extensions)
                        ->setGroupCategoryWorkId($groupCategoryWorkId)
                        ->setPostGroupId($postGroupId)
                        ->setUser($creatorRef)
                        ->setDuration(isset($p['duration']) ? (int) $p['duration'] : null)
                    ;
                    if (isset($p['view_properties'])) {
                        $pub->setViewProperties((bool) $p['view_properties']);
                    }

                    $pub->setParent($courseEntity);
                    $pub->addCourseLink($courseEntity, $sessionEntity);

                    $em->persist($pub);

                    $assignment = (new CAssignmentSettings())
                        ->setPublication($pub)
                        ->setEnableQualification($enableQualification || $qualification > 0.0)
                        ->setAllowMultipleFiles($allowMultipleFiles)
                        ->setMaxSubmissions($maxSubmissions)
                        ->setExpiresOn($expiresOn)
                        ->setEndsOn($endsOn)
                    ;

                    $em->persist($assignment);
                    foreach ((array) ($p['documents'] ?? []) as $documentId) {
                        $document = $em->find(CDocument::class, $this->gb_resolveDestinationId(RESOURCE_DOCUMENT, (int) $documentId));
                        if (null !== $document) {
                            $em->persist((new CAssignmentRelDocument())->setPublication($pub)->setDocument($document));
                        }
                    }
                    $em->flush();

                    $ensureSessionOnlyLink($pub);
                    $copiedEventId = (int) ($this->course->resources[RESOURCE_EVENT][$p['event_calendar_id'] ?? 0]->destination_id ?? 0);
                    if ($addToCalendar && $copiedEventId > 0) {
                        // The reminder was already copied with the calendar.
                        $assignment->setEventCalendarId($copiedEventId);
                        $em->flush();
                    } elseif ($addToCalendar) {
                        try {
                            $link = $pub->getFirstResourceLink();
                            if ($link) {
                                $eventTitle = \sprintf(Container::getTranslator()->trans('Handing over of task %s'), $pub->getTitle());

                                $content = (string) $pub->getDescription();
                                $content = $this->rewriteHtmlForCourse($content, (int) $sessionId, '[work.calendar]');

                                $start = $expiresOn ? clone $expiresOn : new DateTime('now', new DateTimeZone('UTC'));
                                $end = $expiresOn ? clone $expiresOn : new DateTime('now', new DateTimeZone('UTC'));

                                $event = (new CCalendarEvent())
                                    ->setTitle($eventTitle)
                                    ->setContent($content)
                                    ->setParent($courseEntity)
                                    ->setCreator($creatorRef)
                                    ->addLink(clone $link)
                                    ->setStartDate($start)
                                    ->setEndDate($end)
                                    ->setColor(CCalendarEvent::COLOR_ASSIGNMENT)
                                ;

                                $em->persist($event);
                                $em->flush();

                                $assignment->setEventCalendarId((int) $event->getIid());
                                $em->flush();
                            }
                        } catch (Throwable $e) {
                            $this->dlog('restore_works: calendar failed (ignored)', [
                                'src_id' => $legacyId,
                                'dst_iid' => (int) $pub->getIid(),
                                'err' => $e->getMessage(),
                            ]);
                        }
                    }

                    $dstIid = (int) $pub->getIid();
                    $mappedBySource[$sourceIid] = $dstIid;

                    $this->course->resources[RESOURCE_WORK][$legacyId] ??= new stdClass();
                    $this->course->resources[RESOURCE_WORK][$legacyId]->destination_id = $dstIid;

                    $this->dlog('restore_works: created', [
                        'src_id' => $legacyId,
                        'src_iid' => $sourceIid,
                        'dst_iid' => $dstIid,
                        'title' => (string) $pub->getTitle(),
                    ]);

                    continue;
                }

                // Overwrite existing
                $existing
                    ->setDescription($rewrittenDescription)
                    ->setWeight($weight)
                    ->setQualification($qualification)
                    ->setAllowTextAssignment($allowText)
                    ->setDefaultVisibility($defaultVisibility)
                    ->setStudentDeleteOwnPublication($studentMayDelete)
                    ->setExtensions($extensions)
                    ->setGroupCategoryWorkId($groupCategoryWorkId)
                    ->setPostGroupId($postGroupId)
                ;

                if (null !== $existing->getAssignment()) {
                    $existing->getAssignment()
                        ->setAllowMultipleFiles($allowMultipleFiles)
                        ->setMaxSubmissions($maxSubmissions)
                    ;
                }
                $em->persist($existing);
                $em->flush();

                $ensureSessionOnlyLink($existing);

                $dstIid = (int) $existing->getIid();
                $mappedBySource[$sourceIid] = $dstIid;

                $this->course->resources[RESOURCE_WORK][$legacyId] ??= new stdClass();
                $this->course->resources[RESOURCE_WORK][$legacyId]->destination_id = $dstIid;

                $this->dlog('restore_works: overwritten', [
                    'src_id' => $legacyId,
                    'src_iid' => $sourceIid,
                    'dst_iid' => $dstIid,
                    'title' => (string) $existing->getTitle(),
                ]);
            } catch (Throwable $e) {
                $this->dlog('restore_works: failed', [
                    'src_id' => $legacyId,
                    'err' => $e->getMessage(),
                ]);

                continue;
            }
        }

        $this->dlog('restore_works: end');
    }

    /**
     * Restore course assets (not included in documents).
     */
    public function restore_assets(): void
    {
        if ($this->course->has_resources(RESOURCE_ASSET)) {
            // Arrays describe attachments, which are restored with their announcement or event
            $assets = array_filter($this->course->resources[RESOURCE_ASSET], 'is_object');
            if ([] === $assets) {
                return;
            }
            $path = api_get_path(SYS_COURSE_PATH).$this->course->destination_path.'/';

            foreach ($assets as $asset) {
                // Security: the asset path comes from the backup, so a tampered archive
                // controls it. Confine the destination to the sub-trees the exporter fills
                // and neutralize an executable extension, to prevent an arbitrary file
                // write. The source keeps the real name of the archive entry.
                $destination = $this->getSafeAssetPath((string) $asset->path);
                if (null === $destination) {
                    continue;
                }

                $source = $this->resolveFileInsideBackup(
                    $this->course->backup_path.'/'.$asset->path
                );
                if (null === $source) {
                    continue;
                }

                if (is_dir(\dirname($path.$destination))
                    && is_writable(\dirname($path.$destination))
                ) {
                    switch ($this->file_option) {
                        case FILE_SKIP:
                            break;

                        case FILE_OVERWRITE:
                            copy($source, $path.$destination);

                            break;
                    }
                }
            }
        }
    }

    /**
     * Get all resources from snapshot or live course object.
     *
     * @return array<string,array>
     */
    public function getAllResources(): array
    {
        // Prefer the previously captured snapshot if present; otherwise fall back to current course->resources
        return !empty($this->resources_all_snapshot)
            ? $this->resources_all_snapshot
            : (array) ($this->course->resources ?? []);
    }

    /**
     * Back-fill empty dependency bags from the snapshot into $this->course->resources.
     */
    private function ensureDepsBagsFromSnapshot(): void
    {
        // Read the authoritative set of resources (snapshot or live)
        $all = $this->getAllResources();

        // Reference the course resources by reference to update in place
        $c = &$this->course->resources;

        // Ensure these resource bags exist; if missing/empty, copy them from snapshot
        foreach (['document', 'link', 'quiz', 'work', 'survey', 'Forum_Category', 'forum', 'thread', 'post', 'Exercise_Question', 'survey_question', 'Link_Category'] as $k) {
            $cur = $c[$k] ?? [];
            if ((!\is_array($cur) || 0 === \count($cur)) && !empty($all[$k]) && \is_array($all[$k])) {
                // Back-fill from snapshot to keep dependencies consistent
                $c[$k] = $all[$k];
            }
        }
    }

    /**
     * Rewrite HTML content so legacy course URLs point to destination course documents.
     *
     * Returns the (possibly) rewritten HTML.
     */
    private function rewriteHtmlForCourse(string $html, int $sessionId, string $dbgTag = ''): string
    {
        if ('' === $html) {
            return '';
        }

        $courseEntity = $this->destinationCourse();
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;
        $groupEntity = null;

        $docRepo = Container::getDocumentRepository();

        $courseDir = (string) ($this->course->courseDir ?? ($this->course->info['path'] ?? ''));
        $courseDir = trim($courseDir, '/');
        $courseDir = preg_replace('#^courses/#i', '', $courseDir) ?: $courseDir;

        $DBG = function (string $tag, array $ctx = []) use ($dbgTag): void {
            $this->dlog('HTMLRW'.$dbgTag.': '.$tag, $ctx);
        };

        $hasLegacyTarget = str_contains($html, '/courses/'.$courseDir.'/document/')
            || (bool) preg_match('#/(?:app/)?courses/[^/]+/document/#i', $html)
            || str_contains($html, '/document/');

        if ($hasLegacyTarget) {
            $DBG('html.rewrite.input', [
                'dbgTag' => $dbgTag,
                'html' => mb_substr($html, 0, 1000),
            ]);
        }

        $srcRoot = $this->getHtmlRewriteSourceRoot($courseDir, $DBG);

        $DBG('html.rewrite.context', [
            'courseDir' => $courseDir,
            'srcRoot' => $srcRoot,
            'srcRootIsDir' => ('' !== $srcRoot) && is_dir($srcRoot),
        ]);

        if ('' === $srcRoot || !is_dir($srcRoot)) {
            $DBG('html.rewrite.skip', ['reason' => 'No valid source root directory found']);

            // A copy has no files to look for: its documents are already in the course.
            return $this->pointToCopiedDocuments($html);
        }

        // Make sure referenced assets exist physically under the extracted backup root.
        $this->materializeMissingHtmlAssetsFromZip($html, $courseDir, $srcRoot, $DBG);

        if (!isset($this->htmlFoldersByCourseDir[$courseDir]) || !\is_array($this->htmlFoldersByCourseDir[$courseDir])) {
            $this->htmlFoldersByCourseDir[$courseDir] = [];
        }

        $folders = &$this->htmlFoldersByCourseDir[$courseDir];

        $fileOption = 0;
        if (isset($this->course->file_option)) {
            $fileOption = (int) $this->course->file_option;
        } elseif (isset($this->file_option)) {
            $fileOption = (int) $this->file_option;
        }

        $ensureFolder = function (string $parentRelPath) use (
            &$folders,
            $docRepo,
            $courseEntity,
            $sessionEntity,
            $groupEntity,
            $sessionId,
            $DBG
        ): int {
            $parentRelPath = '/'.trim($parentRelPath, '/');
            if ('/' === $parentRelPath) {
                return 0;
            }

            if (!empty($folders[$parentRelPath])) {
                return (int) $folders[$parentRelPath];
            }

            $parts = array_values(array_filter(explode('/', trim($parentRelPath, '/'))));
            $currentPath = '';
            $parentId = 0;

            $courseInfo = [
                'real_id' => method_exists($courseEntity, 'getId') ? (int) $courseEntity->getId() : 0,
                'code' => method_exists($courseEntity, 'getCode') ? (string) $courseEntity->getCode() : null,
            ];

            foreach ($parts as $part) {
                $currentPath .= '/'.$part;

                if (!empty($folders[$currentPath])) {
                    $parentId = (int) $folders[$currentPath];

                    continue;
                }

                $title = $part;
                $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
                $existing = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentRes->getResourceNode(),
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity
                );

                if ($existing && method_exists($existing, 'getIid')) {
                    $parentId = (int) $existing->getIid();
                    $folders[$currentPath] = $parentId;
                    $DBG('html.ensureFolder.reuse', ['path' => $currentPath, 'iid' => $parentId]);

                    continue;
                }

                try {
                    $entity = DocumentManager::addDocument(
                        $courseInfo,
                        $currentPath,
                        'folder',
                        0,
                        $title,
                        null,
                        0,
                        null,
                        0,
                        (int) $sessionId,
                        0,
                        false,
                        '',
                        $parentId,
                        null
                    );

                    $iid = ($entity && method_exists($entity, 'getIid')) ? (int) $entity->getIid() : 0;
                    if ($iid > 0) {
                        $folders[$currentPath] = $iid;
                        $parentId = $iid;
                        $DBG('html.ensureFolder.created', ['path' => $currentPath, 'iid' => $iid]);
                    }
                } catch (Throwable $e) {
                    $DBG('html.ensureFolder.error', [
                        'path' => $currentPath,
                        'message' => $e->getMessage(),
                        'class' => $e::class,
                    ]);
                }
            }

            return $parentId;
        };

        // Prefer UUID rewrite from already-restored document bag (old → new resource URLs).
        $urlMapByUuid = $this->buildRestoredDocumentUuidUrlMap($docRepo);
        if (!empty($urlMapByUuid) && str_contains($html, '/r/document/files/')) {
            $modern = ChamiloHelper::rewriteModernResourceUrlsWithMap($html, $urlMapByUuid);
            if ((int) ($modern['replaced'] ?? 0) > 0) {
                $html = (string) ($modern['html'] ?? $html);
                $DBG('html.rewrite.uuid', [
                    'replaced' => (int) $modern['replaced'],
                    'misses' => (int) ($modern['misses'] ?? 0),
                    'mapSize' => \count($urlMapByUuid),
                ]);
            }
        }

        // Once documents are already restored, avoid the helper path that can recreate dependencies.
        if ($this->documentsRestored) {
            $fallback = $this->rewriteHtmlDocumentUrlsFallback(
                $html,
                $srcRoot,
                $folders,
                $ensureFolder,
                $docRepo,
                $courseEntity,
                $sessionEntity,
                $groupEntity,
                (int) $sessionId,
                (int) $fileOption,
                $DBG
            );

            return (string) ($fallback['html'] ?? $html);
        }

        try {
            $map = ChamiloHelper::buildUrlMapForHtmlFromPackage(
                $html,
                $courseDir,
                $srcRoot,
                $folders,
                $ensureFolder,
                $docRepo,
                $courseEntity,
                $sessionEntity,
                $groupEntity,
                (int) $sessionId,
                (int) $fileOption,
                $DBG
            );

            $byRel = $map['byRel'] ?? [];
            $byBase = $map['byBase'] ?? [];

            $DBG('html.rewrite.map', [
                'byRel' => \is_array($byRel) ? \count($byRel) : 0,
                'byBase' => \is_array($byBase) ? \count($byBase) : 0,
                'byUuid' => \count($urlMapByUuid),
            ]);

            $result = ChamiloHelper::rewriteLegacyCourseUrlsWithMap(
                $html,
                $courseDir,
                $byRel,
                $byBase,
                $urlMapByUuid
            );

            $DBG('html.rewrite.result', [
                'replaced' => (int) ($result['replaced'] ?? 0),
                'misses' => (int) ($result['misses'] ?? 0),
            ]);

            $outHtml = (string) ($result['html'] ?? $html);

            if ((int) ($result['replaced'] ?? 0) > 0) {
                return $outHtml;
            }

            $fallback = $this->rewriteHtmlDocumentUrlsFallback(
                $html,
                $srcRoot,
                $folders,
                $ensureFolder,
                $docRepo,
                $courseEntity,
                $sessionEntity,
                $groupEntity,
                (int) $sessionId,
                (int) $fileOption,
                $DBG
            );

            $fallbackHtml = (string) ($fallback['html'] ?? $html);

            if ((int) ($fallback['replaced'] ?? 0) > 0) {
                return $fallbackHtml;
            }

            return $outHtml;
        } catch (Throwable $e) {
            $DBG('html.rewrite.error', [
                'message' => $e->getMessage(),
                'class' => $e::class,
            ]);
        }

        return $html;
    }

    /**
     * Changes the addresses of the source documents by those of their copies.
     */
    private function pointToCopiedDocuments(string $html): string
    {
        $addresses = str_contains($html, '/document/') ? $this->course->documentAddresses ?? [] : [];
        foreach ($addresses as $path => $address) {
            $html = str_replace(
                ['"'.$path.'"', "'".$path."'", '('.$path.')'],
                ['"'.$address.'"', "'".$address."'", '('.$address.')'],
                $html
            );
        }

        if (!str_contains($html, '/r/document/files/')) {
            return $html;
        }

        // The documents come first, and the map does not change after them.
        $urls = $this->copiedDocumentUrls ?? $this->buildRestoredDocumentUuidUrlMap(Container::getDocumentRepository());
        if ($this->documentsRestored) {
            $this->copiedDocumentUrls = $urls;
        }

        return (string) ChamiloHelper::rewriteModernResourceUrlsWithMap($html, $urls)['html'];
    }

    /**
     * Build old ResourceNode UUID → new resource file URL from the document bag
     * after documents have been restored (destination_id populated).
     *
     * @param mixed $docRepo
     *
     * @return array<string,string>
     */
    private function buildRestoredDocumentUuidUrlMap($docRepo): array
    {
        $map = [];
        $bag = null;
        foreach ([RESOURCE_DOCUMENT, 'document', 'documents'] as $key) {
            if (!empty($this->course->resources[$key]) && \is_array($this->course->resources[$key])) {
                $bag = $this->course->resources[$key];

                break;
            }
        }
        if (null === $bag) {
            return [];
        }

        foreach ($bag as $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }
            $destId = (int) ($wrap->destination_id ?? 0);
            if ($destId <= 0) {
                continue;
            }
            $uuid = strtolower(trim((string) (
                $wrap->resource_node_uuid
                ?? ((isset($wrap->obj) && \is_object($wrap->obj)) ? ($wrap->obj->resource_node_uuid ?? '') : '')
                ?? ''
            )));
            if ('' === $uuid || !preg_match('/^[0-9a-f-]{16,64}$/', $uuid)) {
                // Copy mode: resolve from source document.
                $srcId = (int) ($wrap->source_id ?? 0);
                if ($srcId > 0) {
                    try {
                        $srcDoc = $docRepo->find($srcId);
                        if ($srcDoc instanceof CDocument && $srcDoc->getResourceNode()?->getUuid()) {
                            $uuid = strtolower((string) $srcDoc->getResourceNode()->getUuid());
                        }
                    } catch (Throwable $e) {
                        $uuid = '';
                    }
                }
            }
            if ('' === $uuid || !preg_match('/^[0-9a-f-]{16,64}$/', $uuid)) {
                continue;
            }

            try {
                $dstDoc = $docRepo->find($destId);
                if (!$dstDoc instanceof CDocument) {
                    continue;
                }
                $url = (string) $docRepo->getResourceFileUrl($dstDoc);
                if ('' !== $url) {
                    $map[$uuid] = $url;
                }
            } catch (Throwable $e) {
                // skip
            }
        }

        return $map;
    }

    private function getImportBackupZipPath(): string
    {
        $metaZip = (string) ($this->course->resources['__meta']['backup_zip_path'] ?? '');
        if ('' !== $metaZip && is_file($metaZip)) {
            return $metaZip;
        }

        $bpZip = (string) ($this->course->backup_zip_path ?? '');
        if ('' !== $bpZip && is_file($bpZip)) {
            return $bpZip;
        }

        $bp = (string) ($this->course->backup_path ?? '');
        if ('' !== $bp && is_file($bp) && preg_match('/\.zip$/i', $bp)) {
            return $bp;
        }

        return '';
    }

    /**
     * Validates a relative path coming from an (untrusted) course backup archive
     * before it is used in a file operation.
     *
     * Rejects path traversal ("..") and NUL bytes, and optionally enforces that the
     * path stays within an expected sub-directory. This prevents a tampered backup
     * from escaping the extraction directory and writing an arbitrary file
     * (ZIP-slip -> arbitrary file write -> RCE).
     */
    private function isSafeBackupPath(string $path, string $requiredPrefix = ''): bool
    {
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }

        if ('' !== $requiredPrefix && !str_starts_with($path, $requiredPrefix)) {
            return false;
        }

        return true;
    }

    /**
     * Same as isSafeBackupPath(), but also rejects an absolute path and a remote URL,
     * so the value can only ever address a file inside the extracted backup.
     */
    private function isSafeRelativeBackupPath(string $path): bool
    {
        if ('' === $path || !$this->isSafeBackupPath($path)) {
            return false;
        }

        if (str_contains($path, '://')) {
            return false;
        }

        $normalized = str_replace('\\', '/', $path);

        return !str_starts_with($normalized, '/') && 1 !== preg_match('#^[a-z]:#i', $normalized);
    }

    /**
     * Returns the directories the current backup was extracted to, as real paths with a
     * trailing slash.
     *
     * @return string[]
     */
    private function getBackupRoots(): array
    {
        $roots = [];

        $candidates = [
            (string) ($this->course->resources['__meta']['archiver_root'] ?? ''),
            (string) ($this->course->backup_path ?? ''),
        ];

        foreach ($candidates as $candidate) {
            if ('' === $candidate) {
                continue;
            }

            $real = realpath(rtrim($candidate, '/'));
            if (false !== $real) {
                $roots[] = rtrim($real, '/').'/';
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Resolves a candidate path and keeps it only when it stays inside the extracted
     * backup. Every path a backup carries is controlled by the user who uploads it, so a
     * candidate that escapes those roots would reach a file the importer must never read.
     */
    private function resolveInsideBackup(string $candidate): ?string
    {
        if ('' === $candidate || str_contains($candidate, "\0")) {
            return null;
        }

        $real = realpath($candidate);
        if (false === $real) {
            return null;
        }

        foreach ($this->getBackupRoots() as $root) {
            if (str_starts_with(rtrim($real, '/').'/', $root)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Same as resolveInsideBackup(), but only accepts a readable file.
     */
    private function resolveFileInsideBackup(string $candidate): ?string
    {
        $real = $this->resolveInsideBackup($candidate);

        if (null === $real || !is_file($real) || !is_readable($real)) {
            return null;
        }

        return $real;
    }

    /**
     * Confines the destination name of a backup-supplied asset to the sub-trees the course
     * exporter really fills, and neutralizes an executable extension on that name.
     */
    private function getSafeAssetPath(string $path): ?string
    {
        if (!$this->isSafeRelativeBackupPath($path)) {
            return null;
        }

        $relative = ltrim(str_replace('\\', '/', $path), '/');
        if ('' === $relative || str_ends_with($relative, '/')) {
            return null;
        }

        $allowed = !str_contains($relative, '/')
            || str_starts_with($relative, 'document/')
            || str_starts_with($relative, 'upload/learning_path/images/');

        if (!$allowed) {
            return null;
        }

        return disable_dangerous_file($relative);
    }

    private function extractSingleDocumentEntryFromBackupZip(
        string $rel,
        string $srcRoot,
        callable $DBG
    ): ?string {
        $zipPath = $this->getImportBackupZipPath();
        if ('' === $zipPath || !is_file($zipPath)) {
            $DBG('html.rewrite.zip.missing', [
                'rel' => $rel,
                'zipPath' => $zipPath,
            ]);

            return null;
        }

        $requestedRel = ltrim(str_replace('\\', '/', $rel), '/');
        $normalizedRel = $this->normalizeImportedDocumentRelativePath($requestedRel);

        $candidateRels = array_values(array_unique(array_filter([
            $requestedRel,
            $normalizedRel,
        ])));

        $zip = new ZipArchive();
        if (true !== $zip->open($zipPath)) {
            $DBG('html.rewrite.zip.open_failed', [
                'rel' => $requestedRel,
                'zipPath' => $zipPath,
            ]);

            return null;
        }

        $entryName = null;

        foreach ($candidateRels as $candidateRel) {
            if (false !== $zip->locateName($candidateRel, ZipArchive::FL_NOCASE)) {
                $entryName = $candidateRel;

                break;
            }
        }

        if (null === $entryName) {
            foreach ($candidateRels as $candidateRel) {
                $suffix = '/'.$candidateRel;

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    $name = (string) ($stat['name'] ?? '');
                    if ('' === $name) {
                        continue;
                    }

                    $normalizedName = ltrim(str_replace('\\', '/', $name), '/');

                    if (
                        0 === strcasecmp($normalizedName, $candidateRel)
                        || str_ends_with(strtolower($normalizedName), strtolower($suffix))
                    ) {
                        $entryName = $name;

                        break 2;
                    }
                }
            }
        }

        if (null === $entryName) {
            $zip->close();

            $DBG('html.rewrite.zip.entry_not_found', [
                'requestedRel' => $requestedRel,
                'normalizedRel' => $normalizedRel,
                'zipPath' => $zipPath,
            ]);

            return null;
        }

        $data = $zip->getFromName($entryName);
        $zip->close();

        if (false === $data) {
            $DBG('html.rewrite.zip.read_failed', [
                'requestedRel' => $requestedRel,
                'entryName' => $entryName,
                'zipPath' => $zipPath,
            ]);

            return null;
        }

        $targetRel = '' !== $normalizedRel ? $normalizedRel : $requestedRel;

        // Security: the target rel comes from the (untrusted) backup ZIP entry name.
        // Confine it to the "document" sub-tree and reject traversal/NUL bytes so a
        // crafted entry cannot escape $srcRoot and write an arbitrary file (ZIP-slip -> RCE).
        if (!$this->isSafeBackupPath($targetRel, 'document')) {
            $DBG('html.rewrite.zip.unsafe_target', [
                'rel' => $targetRel,
            ]);

            return null;
        }

        $target = rtrim($srcRoot, '/').'/'.$targetRel;
        $targetDir = \dirname($target);

        if (!is_dir($targetDir) && !@mkdir($targetDir, CourseArchiver::getDirectoryPermissions(), true) && !is_dir($targetDir)) {
            $DBG('html.rewrite.zip.mkdir_failed', [
                'rel' => $targetRel,
                'targetDir' => $targetDir,
            ]);

            return null;
        }

        if (false === @file_put_contents($target, $data)) {
            $DBG('html.rewrite.zip.write_failed', [
                'rel' => $targetRel,
                'target' => $target,
            ]);

            return null;
        }

        // Keep a legacy alias when the HTML asked for document/t/... but the ZIP stored document/...
        // The alias path also comes from the (untrusted) requested rel — confine it too.
        if ($requestedRel !== $targetRel && $this->isSafeBackupPath($requestedRel, 'document')) {
            $aliasTarget = rtrim($srcRoot, '/').'/'.$requestedRel;
            $aliasDir = \dirname($aliasTarget);

            if (!is_dir($aliasDir)) {
                @mkdir($aliasDir, CourseArchiver::getDirectoryPermissions(), true);
            }

            if (!is_file($aliasTarget)) {
                @copy($target, $aliasTarget);
            }
        }

        $DBG('html.rewrite.zip.extracted', [
            'requestedRel' => $requestedRel,
            'targetRel' => $targetRel,
            'entryName' => $entryName,
            'target' => $target,
        ]);

        return is_file($target) ? $target : null;
    }

    private function materializeMissingHtmlAssetsFromZip(
        string $html,
        string $courseDir,
        string $srcRoot,
        callable $DBG
    ): void {
        if ('' === $html || '' === $srcRoot || !is_dir($srcRoot)) {
            return;
        }

        $pattern = '/(?P<attr>src|href)\s*=\s*["\'](?P<full>(?:(?P<scheme>https?:)?\/\/[^"\']+)?(?P<path>\/(?:(?:app\/)?courses\/(?P<dir>[^\/]+)\/)?document\/[^"\']+))["\']/i';

        if (!preg_match_all($pattern, $html, $matches) || empty($matches['full'])) {
            return;
        }

        foreach ($matches['full'] as $idx => $fullUrl) {
            $matchedDir = (string) ($matches['dir'][$idx] ?? '');
            $path = parse_url(html_entity_decode($fullUrl, ENT_QUOTES | ENT_HTML5), PHP_URL_PATH) ?: $fullUrl;
            $path = str_replace('\\', '/', (string) $path);

            if ('' !== $matchedDir && 0 !== strcasecmp($matchedDir, $courseDir)) {
                $path = preg_replace(
                    '#^/(?:app/)?courses/'.preg_quote($matchedDir, '#').'/#i',
                    '/courses/'.$courseDir.'/',
                    $path
                ) ?: $path;
            }

            $rel = preg_replace(
                '#^/(?:app/)?courses/'.preg_quote($courseDir, '#').'/#i',
                '',
                $path
            ) ?: $path;

            $rel = ltrim((string) $rel, '/');
            $rel = $this->normalizeImportedDocumentRelativePath($rel);

            if (!str_starts_with($rel, 'document/')) {
                continue;
            }

            $abs = rtrim($srcRoot, '/').'/'.$rel;
            if (is_file($abs) && is_readable($abs)) {
                $DBG('html.rewrite.asset.present', [
                    'rel' => $rel,
                    'abs' => $abs,
                ]);

                continue;
            }

            $DBG('html.rewrite.asset.missing_before_zip', [
                'rel' => $rel,
                'abs' => $abs,
            ]);

            $this->extractSingleDocumentEntryFromBackupZip($rel, $srcRoot, $DBG);
        }
    }

    /**
     * Fallback HTML rewrite for legacy document URLs when the helper map finds nothing.
     * This is more permissive and only depends on the /document/ segment.
     *
     * @param mixed $docRepo
     * @param mixed $courseEntity
     * @param mixed $sessionEntity
     * @param mixed $groupEntity
     */
    private function rewriteHtmlDocumentUrlsFallback(
        string $html,
        string $srcRoot,
        array &$folders,
        callable $ensureFolder,
        $docRepo,
        $courseEntity,
        $sessionEntity,
        $groupEntity,
        int $sessionId,
        int $fileOption,
        callable $DBG
    ): array {
        $replaced = 0;
        $misses = 0;

        $attrRegex = '/(?P<attr>src|href)\s*=\s*["\'](?P<full>[^"\']+)["\']/i';

        $courseInfo = [
            'real_id' => method_exists($courseEntity, 'getId') ? (int) $courseEntity->getId() : 0,
            'code' => method_exists($courseEntity, 'getCode') ? (string) $courseEntity->getCode() : null,
        ];

        $findExisting = static function ($docRepo, $parentRes, $courseEntity, $sessionEntity, $groupEntity, string $title): ?int {
            $existing = $docRepo->findCourseResourceByTitle(
                $title,
                $parentRes->getResourceNode(),
                $courseEntity,
                $sessionEntity,
                $groupEntity
            );

            return ($existing && method_exists($existing, 'getIid')) ? (int) $existing->getIid() : null;
        };

        $html = preg_replace_callback(
            $attrRegex,
            function (array $m) use (
                &$replaced,
                &$misses,
                $srcRoot,
                &$folders,
                $ensureFolder,
                $docRepo,
                $courseEntity,
                $sessionEntity,
                $groupEntity,
                $sessionId,
                $courseInfo,
                $findExisting,
                $DBG
            ) {
                $attr = (string) $m['attr'];
                $fullUrl = html_entity_decode((string) $m['full'], ENT_QUOTES | ENT_HTML5);
                $urlPath = (string) (parse_url($fullUrl, PHP_URL_PATH) ?: $fullUrl);

                $rel = '';
                $docPos = stripos($urlPath, '/document/');
                if (false !== $docPos) {
                    $rel = 'document/'.ltrim(substr($urlPath, $docPos + 10), '/');
                } elseif (str_starts_with($urlPath, 'document/')) {
                    $rel = $urlPath;
                } elseif (str_starts_with($urlPath, '/document/')) {
                    $rel = ltrim($urlPath, '/');
                } else {
                    return $m[0];
                }

                $rel = preg_replace('#/+#', '/', $rel) ?: $rel;
                $rel = rawurldecode($rel);
                $rel = $this->normalizeImportedDocumentRelativePath($rel);

                $ext = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));
                if ('' === $ext || \in_array($ext, ['html', 'htm'], true)) {
                    return $m[0];
                }

                $resolvedRel = $this->resolveHtmlDocumentSourceRelativePath($srcRoot, $rel);
                if (null !== $resolvedRel) {
                    $rel = $resolvedRel;
                }

                // Security: the asset path comes from the (untrusted) HTML of the backup and may
                // still carry traversal. Confine the source file to the extracted backup, so a
                // crafted reference cannot publish a file of the server as a course document.
                $depAbs = $this->resolveFileInsideBackup(rtrim($srcRoot, '/').'/'.$rel);
                if (null === $depAbs) {
                    $misses++;
                    $DBG('html.rewrite.fallback.missing', [
                        'rel' => $rel,
                        'fullUrl' => $fullUrl,
                    ]);

                    return $m[0];
                }

                $logicalRel = '/'.ltrim(preg_replace('#^document/#i', '', $rel) ?: $rel, '/');
                $parentRelPath = \dirname($logicalRel);
                if ('.' === $parentRelPath || '' === $parentRelPath) {
                    $parentRelPath = '/';
                }

                $parentId = $ensureFolder($parentRelPath);
                $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
                $title = basename($logicalRel);

                $existingIid = $findExisting(
                    $docRepo,
                    $parentRes,
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity,
                    $title
                );

                if ($existingIid > 0) {
                    $existingDoc = $docRepo->find($existingIid);
                    $newUrl = $existingDoc ? (string) $docRepo->getResourceFileUrl($existingDoc) : '';

                    if ('' !== $newUrl) {
                        $replaced++;
                        $DBG('html.rewrite.fallback.reuse', [
                            'rel' => $rel,
                            'iid' => $existingIid,
                            'url' => $newUrl,
                        ]);

                        return \sprintf('%s="%s"', $attr, htmlspecialchars($newUrl, ENT_QUOTES | ENT_HTML5));
                    }
                }

                $entity = DocumentManager::addDocument(
                    $courseInfo,
                    $logicalRel,
                    'file',
                    (int) (@filesize($depAbs) ?: 0),
                    $title,
                    '',
                    0,
                    null,
                    0,
                    $sessionId,
                    0,
                    false,
                    '',
                    $parentId,
                    $depAbs
                );

                $iid = ($entity && method_exists($entity, 'getIid')) ? (int) $entity->getIid() : 0;
                if ($iid <= 0) {
                    $misses++;
                    $DBG('html.rewrite.fallback.create_failed', [
                        'rel' => $rel,
                        'logicalRel' => $logicalRel,
                    ]);

                    return $m[0];
                }

                $doc = $docRepo->find($iid);
                $newUrl = $doc ? (string) $docRepo->getResourceFileUrl($doc) : '';
                if ('' === $newUrl) {
                    $misses++;
                    $DBG('html.rewrite.fallback.url_failed', [
                        'rel' => $rel,
                        'iid' => $iid,
                    ]);

                    return $m[0];
                }

                $replaced++;
                $DBG('html.rewrite.fallback.created', [
                    'rel' => $rel,
                    'logicalRel' => $logicalRel,
                    'iid' => $iid,
                    'url' => $newUrl,
                ]);

                return \sprintf('%s="%s"', $attr, htmlspecialchars($newUrl, ENT_QUOTES | ENT_HTML5));
            },
            $html
        ) ?? $html;

        return [
            'html' => $html,
            'replaced' => $replaced,
            'misses' => $misses,
        ];
    }

    /**
     * Centralized logger controlled by $this->debug.
     */
    private function dlog(string $message, array $context = []): void
    {
        if (!$this->debug) {
            return;
        }

        $ctx = '';
        if (!empty($context)) {
            $ctx = ' '.json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        error_log('COURSE_DEBUG: '.$message.$ctx);
    }

    /**
     * Public setter for the debug flag.
     */
    public function setDebug(?bool $on = true): void
    {
        $this->debug = (bool) $on;
    }

    /**
     * @return string[] the tools (as in $tools_to_restore) whose restore failed during restore()
     */
    public function getFailedTools(): array
    {
        return $this->failedTools;
    }

    /**
     * Whether SCORM learning paths were left out because the administrator does not allow SCORM
     * packages in course imports and copies.
     */
    public function isScormImportDisabled(): bool
    {
        return $this->scormImportDisabled;
    }

    /**
     * Only call this when the user confirmed it: the marks and certificates of the destination are deleted.
     */
    public function replaceGradebookWithMarks(): void
    {
        $this->replaceGradebookWithMarks = true;
    }

    /**
     * Whether the gradebook was left out because the one of the destination already holds marks or certificates.
     */
    public function isGradebookKept(): bool
    {
        return $this->gradebookKept;
    }

    /**
     * A SCORM learning path only plays from its package. restore_learnpaths() creates it once the
     * package is found in the backup, but attaching it can still fail (storage, disk space): such a
     * learning path is removed and reported, rather than left to fail when a learner opens it.
     */
    private function removeScormLearningPathsWithoutPackage(): void
    {
        $this->reopenEntityManagerIfClosed();
        $lpRepo = Container::getLpRepository();

        foreach ($this->course->resources[RESOURCE_LEARNPATH] ?? [] as $srcLpId => $lpWrap) {
            if (!\is_object($lpWrap)) {
                continue;
            }
            $lpType = (int) ($lpWrap->lp_type ?? $lpWrap->type ?? ($lpWrap->lpType ?? 1));
            $lpId = (int) ($lpWrap->destination_id ?? 0);
            if (CLp::SCORM_TYPE !== $lpType || $lpId <= 0) {
                continue;
            }

            $lp = $lpRepo->find($lpId);
            if (!$lp instanceof CLp || null !== $lp->getAsset()) {
                continue;
            }

            error_log('COURSE_RESTORE: SCORM learning path removed, its package could not be attached '.json_encode([
                'source_lp_id' => (int) $srcLpId,
                'lp_id' => $lpId,
                'title' => $lp->getTitle(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            try {
                $lpRepo->delete($lp);
                $lpWrap->destination_id = 0;
            } catch (Throwable $e) {
                error_log('COURSE_RESTORE: SCORM learning path without package could not be removed '.json_encode([
                    'lp_id' => $lpId,
                    'error' => $e->getMessage(),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $this->reopenEntityManagerIfClosed();
            }

            if (!\in_array('learnpaths', $this->failedTools, true)) {
                $this->failedTools[] = 'learnpaths';
            }
        }
    }

    /**
     * Given a RESOURCE_* bucket and legacy id, return destination id (if that item was restored).
     *
     * @param mixed $type
     */
    private function gb_resolveDestinationId($type, int $legacyId): int
    {
        if (empty($type) || $legacyId <= 0) {
            return 0;
        }

        $resources = $this->course->resources ?? [];
        $bucket = $resources[$type] ?? null;

        if (!\is_array($bucket) || empty($bucket)) {
            return 0;
        }

        // 0) In a Moodle backup the keys are only positions: a small source id can be the position of another one.
        if (!$this->isDirectCopy()) {
            foreach ($bucket as $key => $res) {
                if (\is_object($res) && (int) $key !== $legacyId
                    && $legacyId === (int) ($res->obj->source_id ?? $res->source_id ?? 0)
                    && (int) ($res->destination_id ?? 0) > 0
                ) {
                    return (int) $res->destination_id;
                }
            }
        }

        // 1) Direct key match
        if (isset($bucket[$legacyId])) {
            $res = $bucket[$legacyId];
            $destId = 0;

            if (isset($res->destination_id)) {
                $destId = (int) $res->destination_id;
            }
            if ($destId <= 0 && isset($res->destination_iid)) {
                $destId = (int) $res->destination_iid;
            }

            if ($destId > 0) {
                return $destId;
            }
        }

        // 2) Search by source_id / obj->source_id / iid / id / source_lp_id
        foreach ($bucket as $key => $res) {
            if (!\is_object($res)) {
                continue;
            }

            $obj = (isset($res->obj) && \is_object($res->obj)) ? $res->obj : $res;

            $candidates = [
                (int) $key,
                (int) ($res->source_id ?? 0),
                (int) ($res->id ?? 0),
                (int) ($res->iid ?? 0),

                (int) ($obj->source_id ?? 0),
                (int) ($obj->id ?? 0),
                (int) ($obj->iid ?? 0),
                (int) ($obj->source_lp_id ?? 0),
                (int) ($obj->page_id ?? $obj->pageId ?? 0),
            ];

            if (!\in_array($legacyId, $candidates, true)) {
                continue;
            }

            $destId = 0;

            if (isset($res->destination_id)) {
                $destId = (int) $res->destination_id;
            }
            if ($destId <= 0 && isset($res->destination_iid)) {
                $destId = (int) $res->destination_iid;
            }
            if ($destId <= 0 && isset($obj->destination_id)) {
                $destId = (int) $obj->destination_id;
            }
            if ($destId <= 0 && isset($obj->destination_iid)) {
                $destId = (int) $obj->destination_iid;
            }

            if ($destId > 0) {
                $this->dlog('restore_gradebook: destination resolved by source lookup', [
                    'resource_type' => (string) $type,
                    'legacy_id' => $legacyId,
                    'bucket_key' => (string) $key,
                    'destination_id' => $destId,
                ]);

                return $destId;
            }
        }

        return 0;
    }

    /**
     * Map GradebookLink type → RESOURCE_* bucket used in $this->course->resources.
     */
    private function gb_guessResourceTypeByLinkType(int $linkType): ?string
    {
        return match ($linkType) {
            LINK_EXERCISE => RESOURCE_QUIZ,
            LINK_HOTPOTATOES => RESOURCE_QUIZ,

            // Assignments / works
            LINK_ASSIGNMENT => RESOURCE_WORK,

            // Learning paths
            LINK_LEARNPATH => RESOURCE_LEARNPATH,

            // Attendance
            LINK_ATTENDANCE => RESOURCE_ATTENDANCE,

            // Surveys
            LINK_SURVEY => RESOURCE_SURVEY,

            // Forum thread and participation links both target the restored thread.
            LINK_FORUM_THREAD, LINK_FORUM_PARTICIPATION => RESOURCE_FORUMTOPIC,

            // Not supported / not mapped
            LINK_DROPBOX => null,
            LINK_PORTFOLIO => null,

            default => null,
        };
    }

    private function gb_getDestinationResourceNode(int $linkType, int $legacyRef): ?ResourceNode
    {
        $resourceClass = match ($linkType) {
            LINK_EXERCISE, LINK_HOTPOTATOES => CQuiz::class,
            LINK_ASSIGNMENT => CAssignment::class,
            LINK_LEARNPATH => CLp::class,
            LINK_FORUM_THREAD, LINK_FORUM_PARTICIPATION => CForumThread::class,
            LINK_ATTENDANCE => CAttendance::class,
            LINK_SURVEY => CSurvey::class,
            default => null,
        };

        if (null === $resourceClass || $legacyRef <= 0) {
            return null;
        }

        $resource = Container::getEntityManager()->getRepository($resourceClass)->find($legacyRef);
        if (!\is_object($resource) || !method_exists($resource, 'getResourceNode')) {
            return null;
        }

        $resourceNode = $resource->getResourceNode();

        return $resourceNode instanceof ResourceNode ? $resourceNode : null;
    }

    public function restore_gradebook(int $sessionId = 0): void
    {
        // Always restore it in destination to avoid an empty gradebook.
        if (\in_array($this->file_option, [FILE_SKIP, FILE_RENAME], true)) {
            $this->dlog('restore_gradebook: forcing overwrite policy', ['file_option' => (int) $this->file_option]);
        }

        if (!$this->course->has_resources(RESOURCE_GRADEBOOK)) {
            $this->dlog('restore_gradebook: no gradebook resources');

            return;
        }

        /** @var EntityManagerInterface $em */
        $em = Container::getEntityManager();

        /** @var Course $courseEntity */
        $courseEntity = $this->destinationCourse();

        /** @var SessionEntity|null $sessionEntity */
        $sessionEntity = $sessionId ? Container::getSessionRepository()->find($sessionId) : null;

        /** @var UserEntity $currentUser */
        $currentUser = $this->userOrCurrent();

        $catRepo = Container::getGradeBookCategoryRepository();

        // The categories are replaced below, and their marks and certificates would go with them.
        if (!$this->replaceGradebookWithMarks && $catRepo->hasMarksOrCertificates($courseEntity, $sessionEntity)) {
            $this->gradebookKept = true;
            $this->dlog('restore_gradebook: skipped, the destination has marks or certificates');

            return;
        }

        // Debug payload overview (helps detect empty export)
        $payloadCats = 0;
        $payloadEvals = 0;
        $payloadLinks = 0;
        foreach ($this->course->resources[RESOURCE_GRADEBOOK] as $gbItem) {
            $categories = (array) ($gbItem->categories ?? []);
            $payloadCats += \count($categories);

            foreach ($categories as $rawCat) {
                $c = \is_array($rawCat) ? $rawCat : (array) $rawCat;
                $payloadEvals += \count((array) ($c['evaluations'] ?? []));
                $payloadLinks += \count((array) ($c['links'] ?? []));
            }
        }
        $this->dlog('restore_gradebook: payload overview', [
            'session_id' => (int) $sessionId,
            'categories' => $payloadCats,
            'evaluations' => $payloadEvals,
            'links' => $payloadLinks,
        ]);

        // Clean destination categories for this course/session (overwrite semantics)
        try {
            $existingCats = $catRepo->findBy([
                'course' => $courseEntity,
                'session' => $sessionEntity,
            ]);

            foreach ($existingCats as $cat) {
                $em->remove($cat);
            }
            $em->flush();

            $this->dlog('restore_gradebook: destination cleaned', ['removed' => \count($existingCats)]);
        } catch (Throwable $e) {
            $this->dlog('restore_gradebook: clean failed (continuing)', ['error' => $e->getMessage()]);
        }

        $oldIdToNewCat = [];

        // Create categories
        foreach ($this->course->resources[RESOURCE_GRADEBOOK] as $gbItem) {
            $categories = (array) ($gbItem->categories ?? []);
            foreach ($categories as $rawCat) {
                $c = \is_array($rawCat) ? $rawCat : (array) $rawCat;

                $oldId = (int) ($c['id'] ?? $c['iid'] ?? 0);
                $title = (string) ($c['title'] ?? 'Category');
                $desc = (string) ($c['description'] ?? '');
                $weight = (float) ($c['weight'] ?? 0.0);
                $visible = (bool) ($c['visible'] ?? true);
                $locked = (int) ($c['locked'] ?? 0);

                $desc = $this->rewriteHtmlForCourse($desc, (int) $sessionId, '[gradebook.category]');

                $new = (new GradebookCategory())
                    ->setCourse($courseEntity)
                    ->setSession($sessionEntity)
                    ->setUser($currentUser)
                    ->setTitle($title)
                    ->setDescription($desc)
                    ->setWeight($weight)
                    ->setVisible($visible)
                    ->setLocked($locked)
                ;

                // Optional fields
                if (isset($c['certif_min_score'])) {
                    $new->setCertifMinScore((int) $c['certif_min_score']);
                }
                $calculationMode = GradebookCalculationMode::tryFrom((string) ($c['calculation_mode'] ?? ''));
                if (null !== $calculationMode) {
                    $new->setCalculationMode($calculationMode);
                }
                $templateId = $this->gb_resolveDestinationId(RESOURCE_DOCUMENT, (int) ($c['certificate_document_id'] ?? 0));
                $template = $templateId > 0 ? Container::getDocumentRepository()->find($templateId) : null;
                if ($template instanceof CDocument && $new->acceptsCertificateTemplate($template)) {
                    $new->setDocument($template);
                }
                if (isset($c['generate_certificates'])) {
                    $new->setGenerateCertificates((bool) $c['generate_certificates']);
                }
                if (isset($c['generateCertificates'])) {
                    $new->setGenerateCertificates((bool) $c['generateCertificates']);
                }
                if (isset($c['certificate_validity_period'])) {
                    $new->setCertificateValidityPeriod((int) $c['certificate_validity_period']);
                }
                if (isset($c['certificateValidityPeriod'])) {
                    $new->setCertificateValidityPeriod((int) $c['certificateValidityPeriod']);
                }
                if (isset($c['is_requirement'])) {
                    $new->setIsRequirement((bool) $c['is_requirement']);
                }
                if (isset($c['isRequirement'])) {
                    $new->setIsRequirement((bool) $c['isRequirement']);
                }
                if (isset($c['default_lowest_eval_exclude'])) {
                    $new->setDefaultLowestEvalExclude((bool) $c['default_lowest_eval_exclude']);
                }
                if (isset($c['defaultLowestEvalExclude'])) {
                    $new->setDefaultLowestEvalExclude((bool) $c['defaultLowestEvalExclude']);
                }
                if (\array_key_exists('minimum_to_validate', $c)) {
                    $new->setMinimumToValidate((int) $c['minimum_to_validate']);
                }
                if (\array_key_exists('minimumToValidate', $c)) {
                    $new->setMinimumToValidate((int) $c['minimumToValidate']);
                }
                if (\array_key_exists('gradebooks_to_validate_in_dependence', $c)) {
                    $new->setGradeBooksToValidateInDependence((int) $c['gradebooks_to_validate_in_dependence']);
                }
                if (\array_key_exists('gradeBooksToValidateInDependence', $c)) {
                    $new->setGradeBooksToValidateInDependence((int) $c['gradeBooksToValidateInDependence']);
                }
                if (\array_key_exists('allow_skills_by_subcategory', $c)) {
                    $new->setAllowSkillsBySubcategory((int) $c['allow_skills_by_subcategory']);
                }
                if (\array_key_exists('allowSkillsBySubcategory', $c)) {
                    $new->setAllowSkillsBySubcategory((int) $c['allowSkillsBySubcategory']);
                }
                if (!empty($c['grade_model_id'])) {
                    $gm = $em->find(GradeModel::class, (int) $c['grade_model_id']);
                    if ($gm) {
                        $new->setGradeModel($gm);
                    }
                }

                $em->persist($new);
                $em->flush();

                if ($oldId > 0) {
                    $oldIdToNewCat[$oldId] = $new;
                }
            }
        }

        // Wire parents
        foreach ($this->course->resources[RESOURCE_GRADEBOOK] as $gbItem) {
            $categories = (array) ($gbItem->categories ?? []);
            foreach ($categories as $rawCat) {
                $c = \is_array($rawCat) ? $rawCat : (array) $rawCat;

                $oldId = (int) ($c['id'] ?? $c['iid'] ?? 0);
                $parentOld = (int) ($c['parent_id'] ?? $c['parentId'] ?? 0);

                if ($oldId > 0 && $parentOld > 0 && isset($oldIdToNewCat[$oldId], $oldIdToNewCat[$parentOld])) {
                    $cat = $oldIdToNewCat[$oldId];
                    $cat->setParent($oldIdToNewCat[$parentOld]);
                    $em->persist($cat);
                }
            }
        }
        $em->flush();

        // Evaluations and Links
        foreach ($this->course->resources[RESOURCE_GRADEBOOK] as $gbItem) {
            $categories = (array) ($gbItem->categories ?? []);
            foreach ($categories as $rawCat) {
                $c = \is_array($rawCat) ? $rawCat : (array) $rawCat;

                $oldId = (int) ($c['id'] ?? $c['iid'] ?? 0);
                if ($oldId <= 0 || !isset($oldIdToNewCat[$oldId])) {
                    continue;
                }

                $dstCat = $oldIdToNewCat[$oldId];

                // Evaluations
                foreach ((array) ($c['evaluations'] ?? []) as $rawEval) {
                    $e = \is_array($rawEval) ? $rawEval : (array) $rawEval;

                    $evalDesc = (string) ($e['description'] ?? '');
                    $evalDesc = $this->rewriteHtmlForCourse($evalDesc, (int) $sessionId, '[gradebook.evaluation]');

                    $eval = (new GradebookEvaluation())
                        ->setCourse($courseEntity)
                        ->setCategory($dstCat)
                        ->setTitle((string) ($e['title'] ?? 'Evaluation'))
                        ->setDescription($evalDesc)
                        ->setWeight((float) ($e['weight'] ?? 0.0))
                        ->setMax((float) ($e['max'] ?? 100.0))
                        ->setType((string) ($e['type'] ?? 'evaluation'))
                        ->setVisible((int) ($e['visible'] ?? 1))
                        ->setLocked((int) ($e['locked'] ?? 0))
                    ;

                    if (isset($e['best_score'])) {
                        $eval->setBestScore((float) $e['best_score']);
                    }
                    if (isset($e['average_score'])) {
                        $eval->setAverageScore((float) $e['average_score']);
                    }
                    if (isset($e['score_weight'])) {
                        $eval->setScoreWeight((float) $e['score_weight']);
                    }
                    if (isset($e['min_score'])) {
                        $eval->setMinScore((float) $e['min_score']);
                    }

                    $em->persist($eval);
                }

                // Links
                foreach ((array) ($c['links'] ?? []) as $rawLink) {
                    $l = \is_array($rawLink) ? $rawLink : (array) $rawLink;

                    $linkType = (int) ($l['type'] ?? $l['link_type'] ?? 0);
                    $legacyRef = (int) ($l['ref_id'] ?? $l['refId'] ?? 0);

                    if ($linkType <= 0 || $legacyRef <= 0) {
                        $this->dlog('restore_gradebook: skipping link (missing type/ref)', $l);

                        continue;
                    }

                    $resourceType = $this->gb_guessResourceTypeByLinkType($linkType);
                    $newRefId = $this->gb_resolveDestinationId($resourceType, $legacyRef);

                    if (null === $resourceType) {
                        $this->dlog('restore_gradebook: skipping link (type not mapped)', [
                            'type' => $linkType,
                            'legacyRef' => $legacyRef,
                        ]);

                        continue;
                    }

                    if ($newRefId <= 0) {
                        $this->dlog('restore_gradebook: skipping link (no destination id)', [
                            'type' => $linkType,
                            'legacyRef' => $legacyRef,
                            'resourceType' => (string) $resourceType,
                        ]);

                        continue;
                    }

                    $resourceNode = $this->gb_getDestinationResourceNode($linkType, $newRefId);
                    if (!$resourceNode instanceof ResourceNode) {
                        $this->dlog('restore_gradebook: skipping link (destination resource has no resource node)', [
                            'type' => $linkType,
                            'legacyRef' => $legacyRef,
                            'destinationId' => $newRefId,
                        ]);

                        continue;
                    }

                    $link = (new GradebookLink())
                        ->setCourse($courseEntity)
                        ->setCategory($dstCat)
                        ->setType($linkType)
                        ->setResourceNode($resourceNode)
                        ->setWeight((float) ($l['weight'] ?? 0.0))
                        ->setVisible((int) ($l['visible'] ?? 1))
                        ->setLocked((int) ($l['locked'] ?? 0))
                    ;

                    if (isset($l['best_score'])) {
                        $link->setBestScore((float) $l['best_score']);
                    }
                    if (isset($l['average_score'])) {
                        $link->setAverageScore((float) $l['average_score']);
                    }
                    if (isset($l['score_weight'])) {
                        $link->setScoreWeight((float) $l['score_weight']);
                    }
                    if (isset($l['min_score'])) {
                        $link->setMinScore((float) $l['min_score']);
                    }
                    if (isset($l['points_one'])) {
                        $link->setPointsOne((string) $l['points_one']);
                    }
                    if (isset($l['points_many'])) {
                        $link->setPointsMany((string) $l['points_many']);
                    }

                    $em->persist($link);
                }

                $em->flush();
            }
        }

        $this->dlog('restore_gradebook: done');
    }

    /**
     * Add this setter to forward the full resources snapshot from the controller.
     */
    public function setResourcesAllSnapshot(array $snapshot): void
    {
        // Keep a private property like $this->resources_all_snapshot
        // (declare it if you don't have it: private array $resources_all_snapshot = [];)
        $this->resources_all_snapshot = $snapshot;
        $this->dlog('Restorer: all-resources snapshot injected', [
            'keys' => array_keys($snapshot),
        ]);
    }

    /**
     * Zip a SCORM folder (must contain imsmanifest.xml) into a temp ZIP.
     * Returns absolute path to the temp ZIP or null on error.
     */
    private function zipScormFolder(string $folderAbs): ?string
    {
        $folderAbs = rtrim($folderAbs, '/');
        $manifest = $folderAbs.'/imsmanifest.xml';
        if (!is_file($manifest)) {
            error_log("SCORM ZIPPER: 'imsmanifest.xml' not found in folder: $folderAbs");

            return null;
        }

        $tmpZip = sys_get_temp_dir().'/scorm_'.uniqid('', true).'.zip';

        try {
            $zip = new ZipFile();
            // Put folder contents at the ZIP root – important for SCORM imports
            $zip->addDirRecursive($folderAbs, '');
            $zip->saveAsFile($tmpZip);
            $zip->close();
        } catch (Throwable $e) {
            error_log('SCORM ZIPPER: Failed to create temp zip: '.$e->getMessage());

            return null;
        }

        if (!is_file($tmpZip) || 0 === filesize($tmpZip)) {
            @unlink($tmpZip);
            error_log("SCORM ZIPPER: Temp zip is empty or missing: $tmpZip");

            return null;
        }

        return $tmpZip;
    }

    /**
     * Find a SCORM package for a given LP.
     * It returns ['zip' => <abs path or null>, 'temp' => true if zip is temporary].
     *
     * Search order:
     *  1) resources[SCORM] entries bound to this LP (zip or path).
     *     - If 'path' is a folder containing imsmanifest.xml, it will be zipped on the fly.
     *  2) Heuristics: scan typical folders for *.zip
     *  3) Heuristics: scan backup recursively for an imsmanifest.xml, then zip that folder.
     */
    /**
     * Whether restore_scorm_documents() will be able to attach a package to this learning path: the
     * administrator allows SCORM packages in course imports, and the backup carries one, looked up
     * the same way restore_scorm_documents() does.
     */
    private function isScormPackageRestorable(int $srcLpId, object $lpWrap): bool
    {
        if ('true' !== Container::getSettingsManager()->getSetting('lp.allow_import_scorm_package_in_course_builder', true)) {
            return false;
        }

        $entries = [];
        foreach ($this->course->resources ?? [] as $type => $bucket) {
            if (!\is_string($type) || strtolower($type) !== strtolower(RESOURCE_SCORM) || !\is_array($bucket)) {
                continue;
            }
            foreach ($bucket as $entry) {
                if (\is_object($entry) && (int) ($entry->source_lp_id ?? 0) === $srcLpId) {
                    $entries[] = $entry;
                }
            }
        }
        $entries[] = (object) [
            'source_lp_id' => $srcLpId,
            'path' => (string) ($lpWrap->path ?? ''),
            'name' => (string) ($lpWrap->title ?? $lpWrap->name ?? ''),
        ];

        foreach ($entries as $entry) {
            $package = $this->findScormPackageForEntry($entry);
            if (empty($package['zip'])) {
                continue;
            }
            if (!empty($package['temp'])) {
                @unlink($package['zip']);
            }

            return true;
        }

        return false;
    }

    private function findScormPackageForLp(int $srcLpId): array
    {
        $out = ['zip' => '', 'temp' => false];
        $backupPath = rtrim((string) ($this->course->backup_path ?? ''), '/');

        if ('' !== $backupPath) {
            if (!empty($this->course->resources[RESOURCE_SCORM]) && \is_array($this->course->resources[RESOURCE_SCORM])) {
                foreach ($this->course->resources[RESOURCE_SCORM] as $sc) {
                    $src = isset($sc->source_lp_id) ? (int) $sc->source_lp_id : 0;
                    $dst = isset($sc->lp_id_dest) ? (int) $sc->lp_id_dest : 0;
                    $match = ($src > 0 && $src === $srcLpId);

                    if (
                        !$match
                        && $dst > 0
                        && !empty($this->course->resources[RESOURCE_LEARNPATH][$srcLpId]->destination_id)
                    ) {
                        $match = ($dst === (int) $this->course->resources[RESOURCE_LEARNPATH][$srcLpId]->destination_id);
                    }

                    if (!$match) {
                        continue;
                    }

                    $candidates = [];
                    if (!empty($sc->zip)) {
                        $candidates[] = $backupPath.'/'.ltrim((string) $sc->zip, '/');
                    }
                    if (!empty($sc->path)) {
                        $candidates[] = $backupPath.'/'.ltrim((string) $sc->path, '/');
                    }

                    foreach ($candidates as $abs) {
                        // Security: zip and path come from the backup. Confine the package to
                        // the extracted backup, so a tampered archive cannot zip an arbitrary
                        // directory of the server and import it as a lesson.
                        $resolved = $this->resolveInsideBackup($abs);
                        if (null === $resolved) {
                            continue;
                        }

                        if (is_file($resolved) && is_readable($resolved)) {
                            return ['zip' => $resolved, 'temp' => false];
                        }

                        if (is_dir($resolved) && is_readable($resolved)) {
                            $tmp = $this->zipScormFolder($resolved);
                            if ($tmp) {
                                return ['zip' => $tmp, 'temp' => true];
                            }
                        }
                    }
                }
            }

            foreach (['/scorm', '/document/scorm', '/documents/scorm'] as $dir) {
                $full = $backupPath.$dir;
                if (!is_dir($full)) {
                    continue;
                }

                $glob = glob($full.'/*.zip') ?: [];
                if (!empty($glob)) {
                    return ['zip' => $glob[0], 'temp' => false];
                }
            }

            try {
                $rii = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($backupPath, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($rii as $f) {
                    if ($f->isFile() && 'imsmanifest.xml' === strtolower($f->getFilename())) {
                        $folder = $f->getPath();
                        $tmp = $this->zipScormFolder($folder);
                        if ($tmp) {
                            return ['zip' => $tmp, 'temp' => true];
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('SCORM FINDER: Recursive scan failed: '.$e->getMessage());
            }
        }

        // Only a course copy, which has no backup folder, takes the package of a learning path of this
        // platform: the copy has already checked access to the source course. The learning path ids
        // of an imported backup come from another platform, and a tampered backup could otherwise
        // bring the package of any course of this one.
        if ('' !== $backupPath) {
            return $out;
        }

        /** @var CLp|null $sourceLp */
        $sourceLp = Container::getLpRepository()->find($srcLpId);
        if (!$sourceLp instanceof CLp) {
            return $out;
        }

        $asset = $sourceLp->getAsset();
        if (null === $asset) {
            return $out;
        }

        /** @var AssetRepository $assetRepo */
        $assetRepo = Container::$container->get(AssetRepository::class);

        $storage = $assetRepo->getStorage();
        $filesystem = $assetRepo->getFileSystem();
        $assetUri = (string) $storage->resolveUri($asset);

        if ('' === $assetUri || !$filesystem->fileExists($assetUri)) {
            return $out;
        }

        $tmp = rtrim(sys_get_temp_dir(), '/').'/scorm_src_lp_'.$srcLpId.'_'.uniqid('', true).'.zip';

        $in = $filesystem->readStream($assetUri);
        if (false === $in) {
            return $out;
        }

        $outStream = @fopen($tmp, 'wb');
        if (false === $outStream) {
            if (\is_resource($in)) {
                fclose($in);
            }

            return $out;
        }

        stream_copy_to_stream($in, $outStream);

        if (\is_resource($in)) {
            fclose($in);
        }
        fclose($outStream);

        if (!is_file($tmp) || !is_readable($tmp) || filesize($tmp) <= 0) {
            @unlink($tmp);

            return $out;
        }

        return ['zip' => $tmp, 'temp' => true];
    }

    /**
     * Check if a survey code is available.
     *
     * @param mixed $survey_code
     *
     * @return bool
     */
    public function is_survey_code_available($survey_code)
    {
        $survey_code = (string) $survey_code;
        $surveyRepo = Container::getSurveyRepository();

        try {
            // If a survey with this code exists, it's not available
            $hit = $surveyRepo->findOneBy(['code' => $survey_code]);

            return $hit ? false : true;
        } catch (Throwable $e) {
            // Fallback to "available" on repository failure
            $this->debug && error_log('COURSE_DEBUG: is_survey_code_available: fallback failed: '.$e->getMessage());

            return true;
        }
    }

    /**
     * Compact dump of resources: keys, per-bag counts and one sample (trimmed).
     */
    private function debug_course_resources_simple(?string $focusBag = null, int $maxObjFields = 10): void
    {
        try {
            $resources = \is_array($this->course->resources ?? null) ? $this->course->resources : [];

            $safe = function ($data): string {
                try {
                    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '[json_encode_failed]';
                } catch (Throwable $e) {
                    return '[json_exception: '.$e->getMessage().']';
                }
            };
            $short = function ($v, int $max = 200) {
                if (\is_string($v)) {
                    $s = trim($v);

                    return mb_strlen($s) > $max ? (mb_substr($s, 0, $max).'…('.mb_strlen($s).' chars)') : $s;
                }
                if (is_numeric($v) || \is_bool($v) || null === $v) {
                    return $v;
                }

                return '['.\gettype($v).']';
            };
            $sample = function ($item) use ($short, $maxObjFields) {
                $out = [
                    'source_id' => null,
                    'destination_id' => null,
                    'type' => null,
                    'has_obj' => false,
                    'obj_fields' => [],
                    'has_item_props' => false,
                    'extra' => [],
                ];
                if (\is_object($item) || \is_array($item)) {
                    $arr = (array) $item;
                    $out['source_id'] = $arr['source_id'] ?? null;
                    $out['destination_id'] = $arr['destination_id'] ?? null;
                    $out['type'] = $arr['type'] ?? null;
                    $out['has_item_props'] = !empty($arr['item_properties']);

                    $obj = $arr['obj'] ?? null;
                    if (\is_object($obj) || \is_array($obj)) {
                        $out['has_obj'] = true;
                        $objArr = (array) $obj;
                        $fields = [];
                        $i = 0;
                        foreach ($objArr as $k => $v) {
                            if ($i++ >= $maxObjFields) {
                                $fields['__notice'] = 'truncated';

                                break;
                            }
                            $fields[$k] = $short($v);
                        }
                        $out['obj_fields'] = $fields;
                    }
                    foreach (['path', 'title', 'comment'] as $k) {
                        if (isset($arr[$k])) {
                            $out['extra'][$k] = $short($arr[$k]);
                        }
                    }
                } else {
                    $out['extra']['_type'] = \gettype($item);
                }

                return $out;
            };

            $this->dlog('Resources overview', ['keys' => array_keys($resources)]);

            foreach ($resources as $bagName => $bag) {
                if (!\is_array($bag)) {
                    $this->dlog('Bag not an array, skipping', ['bag' => $bagName, 'type' => \gettype($bag)]);

                    continue;
                }
                $count = \count($bag);
                $this->dlog('Bag count', ['bag' => $bagName, 'count' => $count]);

                if ($count > 0) {
                    $firstKey = array_key_first($bag);
                    $firstVal = $bag[$firstKey];
                    $s = $sample($firstVal);
                    $s['__first_key'] = $firstKey;
                    $s['__class'] = \is_object($firstVal) ? $firstVal::class : \gettype($firstVal);
                    $this->dlog('Bag sample', ['bag' => $bagName, 'sample' => $s]);
                }

                if (null !== $focusBag && $focusBag === $bagName) {
                    $preview = [];
                    $i = 0;
                    foreach ($bag as $k => $v) {
                        if ($i++ >= 10) {
                            $preview[] = ['__notice' => 'truncated-after-10-items'];

                            break;
                        }
                        $preview[] = ['key' => $k, 'sample' => $sample($v)];
                    }
                    $this->dlog('Bag deep preview', ['bag' => $bagName, 'items' => $preview]);
                }
            }
        } catch (Throwable $e) {
            $this->dlog('Failed to dump resources', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Get absolute base path where ResourceFiles are stored in the project.
     */
    private function projectUploadBase(): string
    {
        // Resource uploads live under var/upload/resource, or where the test environment moves them
        return ResourceUploadDirectory::path();
    }

    /**
     * Resolve the absolute file path for a CDocument's first ResourceFile, if readable.
     */
    private function resourceFileAbsPathFromDocument(CDocument $doc): ?string
    {
        // Each CDocument references a ResourceNode; bail out if missing
        $node = $doc->getResourceNode();
        if (!$node) {
            return null;
        }

        // Use the first ResourceFile attached to the node
        $file = $node->getFirstResourceFile();
        if (!$file) {
            return null;
        }

        /** @var ResourceNodeRepository $rnRepo */
        $rnRepo = Container::$container->get(ResourceNodeRepository::class);

        // Repository provides the relative path for the resource file
        $rel = $rnRepo->getFilename($file);
        if (!$rel) {
            return null;
        }

        // Compose absolute path and validate readability
        $abs = $this->projectUploadBase().$rel;

        return is_readable($abs) ? $abs : null;
    }

    /**
     * Normalize forum keys so internal bags are always available.
     */
    private function normalizeForumKeys(): void
    {
        if (!\is_array($this->course->resources ?? null)) {
            $this->course->resources = [];

            return;
        }
        $r = $this->course->resources;

        // Categories
        if (!isset($r['Forum_Category']) && isset($r['forum_category'])) {
            $r['Forum_Category'] = $r['forum_category'];
        }

        // Forums
        if (!isset($r['forum']) && isset($r['Forum'])) {
            $r['forum'] = $r['Forum'];
        }

        // Topics
        if (!isset($r['thread']) && isset($r['forum_topic'])) {
            $r['thread'] = $r['forum_topic'];
        } elseif (!isset($r['thread']) && isset($r['Forum_Thread'])) {
            $r['thread'] = $r['Forum_Thread'];
        }

        // Posts
        if (!isset($r['post']) && isset($r['forum_post'])) {
            $r['post'] = $r['forum_post'];
        } elseif (!isset($r['post']) && isset($r['Forum_Post'])) {
            $r['post'] = $r['Forum_Post'];
        }

        $this->course->resources = $r;
        $this->dlog('Forum keys normalized', [
            'has_Forum_Category' => isset($r['Forum_Category']),
            'forum_count' => isset($r['forum']) && \is_array($r['forum']) ? \count($r['forum']) : 0,
            'thread_count' => isset($r['thread']) && \is_array($r['thread']) ? \count($r['thread']) : 0,
            'post_count' => isset($r['post']) && \is_array($r['post']) ? \count($r['post']) : 0,
        ]);
    }

    /**
     * Reset Doctrine if the EntityManager is closed; otherwise clear it.
     */
    /**
     * Unlike resetDoctrineIfClosed(), leaves an open entity manager as it is: clearing it would detach
     * the entities the next restore steps still use (the destination course, for instance).
     */
    private function currentUserId(): int
    {
        return Container::$container->get(UserHelper::class)->getCurrentId();
    }

    /**
     * Read again each time: the entity manager is cleared or reopened between two tools.
     */
    private function userOrCurrent(int $userId = 0): ?UserEntity
    {
        return Container::getUserRepository()->find($userId ?: $this->currentUserId());
    }

    private function currentCourse(): ?CourseEntity
    {
        return Container::getCidReqHelper()->getDoctrineCourseEntity();
    }

    /**
     * The course being restored, or the course of the request before restore() resolved it.
     */
    private function destinationCourse(): ?CourseEntity
    {
        return empty($this->destination_course_id)
            ? $this->currentCourse()
            : Container::getCourseRepository()->find((int) $this->destination_course_id);
    }

    /**
     * Without an id it is the session of the request: a course restored inside a session stays in it.
     */
    private function sessionOrCurrent(int $sessionId = 0): ?SessionEntity
    {
        return 0 === $sessionId
            ? Container::getCidReqHelper()->getDoctrineSessionEntity()
            : Container::getSessionRepository()->find($sessionId);
    }

    private function reopenEntityManagerIfClosed(): void
    {
        if (!Container::getEntityManager()->isOpen()) {
            Container::$container->get('doctrine')->resetManager();
        }
    }

    private function resetDoctrineIfClosed(): void
    {
        try {
            // Get the current EntityManager
            $em = Container::getEntityManager();

            if (!$em->isOpen()) {
                // If closed, reset the manager to recover from fatal transaction errors
                $registry = Container::$container->get('doctrine');
                $registry->resetManager();
            } else {
                // If open, just clear to free managed entities and avoid memory leaks
                $em->clear();
            }
        } catch (Throwable $e) {
            // Never break the flow due to maintenance logic
            error_log('COURSE_DEBUG: resetDoctrineIfClosed failed: '.$e->getMessage());
        }
    }

    private function getCourseBackupsBase(): string
    {
        try {
            if (method_exists(CourseArchiver::class, 'getBackupDir')) {
                $dir = rtrim(CourseArchiver::getBackupDir(), '/');
                if ('' !== $dir) {
                    return $dir;
                }
            }
        } catch (Throwable $e) {
        }

        return rtrim(Container::getCacheDir(), '/').'/course_backups';
    }

    /**
     * Returns the correct source root used to resolve legacy HTML dependencies
     * from the extracted CourseArchiver folder (local), not from a legacy server absolute path.
     */
    private function getHtmlRewriteSourceRoot(string $courseDir, ?callable $DBG = null): string
    {
        $candidates = [];

        // 1) Preferred: __meta.archiver_root (extracted CourseArchiver folder)
        $meta = $this->course->resources['__meta'] ?? null;
        if (\is_array($meta) && !empty($meta['archiver_root'])) {
            $candidates[] = (string) $meta['archiver_root'];
        } elseif (\is_object($meta) && !empty($meta->archiver_root)) {
            $candidates[] = (string) $meta->archiver_root;
        }

        // 2) If your class has resolveImportRoot(), try it
        if (method_exists($this, 'resolveImportRoot')) {
            try {
                $resolved = $this->resolveImportRoot();
                if (\is_array($resolved) && !empty($resolved['dir'])) {
                    $candidates[] = (string) $resolved['dir'];
                } elseif (\is_string($resolved) && '' !== $resolved) {
                    $candidates[] = $resolved;
                }
            } catch (Throwable $e) {
                if (null !== $DBG) {
                    $DBG('html.sourceRoot.resolveImportRoot.error', [
                        'message' => $e->getMessage(),
                        'class' => $e::class,
                    ]);
                }
            }
        }

        // 3) Legacy backup_path (only if it exists locally)
        if (!empty($this->course->backup_path)) {
            $candidates[] = (string) $this->course->backup_path;
        }

        foreach ($candidates as $candidate) {
            $candidate = rtrim(trim((string) $candidate), '/');
            if ('' === $candidate || !is_dir($candidate)) {
                continue;
            }

            // Most common: extracted folder contains "document/" directly
            if (is_dir($candidate.'/document')) {
                if (null !== $DBG) {
                    $DBG('html.sourceRoot.selected', ['srcRoot' => $candidate, 'reason' => 'has_document_dir']);
                }

                return $candidate;
            }

            // Alternative: candidate/<courseDir>/document/
            if ('' !== $courseDir && is_dir($candidate.'/'.$courseDir.'/document')) {
                $srcRoot = $candidate.'/'.$courseDir;
                if (null !== $DBG) {
                    $DBG('html.sourceRoot.selected', ['srcRoot' => $srcRoot, 'reason' => 'root_contains_courseDir']);
                }

                return $srcRoot;
            }
        }

        if (null !== $DBG) {
            $DBG('html.sourceRoot.notFound', ['courseDir' => $courseDir]);
        }

        return '';
    }

    /**
     * Return the first non-empty resource bag found for the given keys.
     *
     * @param array<int, string> $keys
     */
    private function getBag(array $keys): array
    {
        foreach ($keys as $k) {
            $bag = $this->course->resources[$k] ?? null;
            if (!empty($bag) && \is_array($bag)) {
                return $bag;
            }
        }

        return [];
    }

    /**
     * Best-effort resolver for SCORM package zip.
     * - If $srcLpId > 0: uses existing findScormPackageForLp()
     * - Else: uses scorm bucket entry path/name (folder or zip).
     *
     * @return array{zip:string,temp:bool}
     */
    private function findScormPackageForEntry(object $sc): array
    {
        $backupPath = rtrim((string) ($this->course->backup_path ?? ''), '/');

        // 1) Strongest source: explicit sidecar zip path (e.g. files/95/<contenthash>)
        $rawZip = trim(str_replace('\\', '/', (string) ($sc->zip ?? '')));
        if ('' !== $backupPath && '' !== $rawZip) {
            // Security: zip comes from the backup. Both candidates go through the same
            // confinement below, so an absolute path of the server is never accepted.
            $zipCandidates = [
                $rawZip,
                $backupPath.'/'.ltrim($rawZip, '/'),
            ];

            $seenZip = [];
            foreach ($zipCandidates as $absZip) {
                $absZip = preg_replace('#/+#', '/', $absZip) ?? $absZip;
                if (isset($seenZip[$absZip])) {
                    continue;
                }
                $seenZip[$absZip] = true;

                $resolvedZip = $this->resolveFileInsideBackup($absZip);
                if (null !== $resolvedZip && filesize($resolvedZip) > 0) {
                    return ['zip' => $resolvedZip, 'temp' => false];
                }
            }
        }

        // 2) If bound to an LP, reuse the LP-aware resolver. A course copy has no backup folder: this
        // resolver then takes the package of the source learning path.
        $srcLpId = (int) ($sc->source_lp_id ?? 0);
        if ($srcLpId > 0) {
            $pkg = $this->findScormPackageForLp($srcLpId);
            if (!empty($pkg['zip'])) {
                return $pkg;
            }
        }

        if ('' === $backupPath) {
            return ['zip' => '', 'temp' => false];
        }

        // 3) Fallback: resolve by folder/path/name
        $name = trim((string) ($sc->name ?? ''));
        $path = trim((string) ($sc->path ?? ''));
        $folder = trim(str_replace('\\', '/', $path), '/');
        $folder = preg_replace('#/\.?$#', '', $folder) ?? $folder;

        if ('' === $folder) {
            $folder = trim(str_replace('\\', '/', $name), '/');
        }
        if ('' === $folder) {
            return ['zip' => '', 'temp' => false];
        }

        $normalizedFolder = $folder;
        if (str_starts_with($normalizedFolder, 'document/scorm/')) {
            $normalizedFolder = substr($normalizedFolder, \strlen('document/scorm/'));
        } elseif (str_starts_with($normalizedFolder, 'documents/scorm/')) {
            $normalizedFolder = substr($normalizedFolder, \strlen('documents/scorm/'));
        } elseif (str_starts_with($normalizedFolder, 'scorm/')) {
            $normalizedFolder = substr($normalizedFolder, \strlen('scorm/'));
        }
        $normalizedFolder = trim($normalizedFolder, '/');

        $candidates = [
            $backupPath.'/'.$folder,
            $backupPath.'/'.$normalizedFolder,
            $backupPath.'/scorm/'.$normalizedFolder,
            $backupPath.'/document/scorm/'.$normalizedFolder,
            $backupPath.'/documents/scorm/'.$normalizedFolder,
        ];

        $seen = [];
        foreach ($candidates as $abs) {
            $abs = preg_replace('#/+#', '/', $abs) ?? $abs;
            if (isset($seen[$abs])) {
                continue;
            }
            $seen[$abs] = true;

            // Security: path and name come from the backup. Confine every candidate to the
            // extracted backup, so a tampered archive cannot zip an arbitrary directory of
            // the server and import it as a lesson.
            $resolved = $this->resolveInsideBackup($abs);
            $resolvedZip = $this->resolveFileInsideBackup($abs.'.zip');

            if (null !== $resolved && is_file($resolved) && is_readable($resolved) && filesize($resolved) > 0) {
                return ['zip' => $resolved, 'temp' => false];
            }

            if (null !== $resolvedZip && filesize($resolvedZip) > 0) {
                return ['zip' => $resolvedZip, 'temp' => false];
            }

            if (null !== $resolved && is_dir($resolved)) {
                return $this->zipDirectoryToTemp(
                    $resolved,
                    'scorm_'.preg_replace('#[^A-Za-z0-9_\-]#', '_', $normalizedFolder ?: 'package')
                );
            }
        }

        return ['zip' => '', 'temp' => false];
    }

    /**
     * Zip a directory to a temporary zip file.
     *
     * @return array{zip:string,temp:bool}
     */
    private function zipDirectoryToTemp(string $dirAbs, string $prefix): array
    {
        if (!class_exists(ZipArchive::class)) {
            error_log('RESTORE_SCORM_ZIP: ZipArchive is not available, cannot zip directory');

            return ['zip' => '', 'temp' => false];
        }

        $tmp = rtrim(sys_get_temp_dir(), '/').'/'.$prefix.'_'.uniqid('', true).'.zip';

        $zip = new ZipArchive();
        if (true !== $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            return ['zip' => '', 'temp' => false];
        }

        $dirAbs = rtrim($dirAbs, '/');
        $baseLen = \strlen($dirAbs) + 1;

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dirAbs, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($it as $fs) {
            /** @var SplFileInfo $fs */
            $abs = $fs->getPathname();
            $rel = substr($abs, $baseLen);

            if ($fs->isDir()) {
                $zip->addEmptyDir(rtrim($rel, '/'));

                continue;
            }

            if ($fs->isFile()) {
                $zip->addFile($abs, $rel);
            }
        }

        $zip->close();

        return ['zip' => $tmp, 'temp' => true];
    }

    // Ensure all known document bucket keys point to the same array (by reference).
    private function normalizeDocumentKeys(): void
    {
        if (!\is_array($this->course->resources ?? null)) {
            $this->course->resources = [];

            return;
        }

        $r = &$this->course->resources;

        $candidates = [];
        if (\defined('RESOURCE_DOCUMENT')) {
            $candidates[] = RESOURCE_DOCUMENT;
        }
        $candidates[] = 'documents';
        $candidates[] = 'document';

        $found = null;
        foreach ($candidates as $k) {
            if (isset($r[$k]) && \is_array($r[$k]) && \count($r[$k]) > 0) {
                $found = $k;

                break;
            }
        }

        if (null === $found) {
            return;
        }

        if (\defined('RESOURCE_DOCUMENT') && RESOURCE_DOCUMENT !== $found) {
            $r[RESOURCE_DOCUMENT] = &$r[$found];
        }
        $r['documents'] = &$r[$found];
        $r['document'] = &$r[$found];
    }

    private function normalizeImportedDocumentRelativePath(string $rel): string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        $rel = preg_replace('#/+#', '/', $rel) ?: $rel;

        if ('' === $rel || '.' === $rel) {
            return '';
        }

        // Remove legacy absolute prefixes first.
        $rel = preg_replace('~^(?:t|courses)/[^/]+/document/~i', 'document/', $rel) ?: $rel;
        $rel = preg_replace('~^main/document/~i', 'document/', $rel) ?: $rel;

        // Remove stray technical root "t/" even when it comes without "document/".
        while (str_starts_with(strtolower($rel), 't/')) {
            $rel = ltrim(substr($rel, 2), '/');
        }

        // Normalize document-prefixed paths too.
        if (str_starts_with(strtolower($rel), 'document/')) {
            $rel = substr($rel, \strlen('document/'));

            while (str_starts_with(strtolower($rel), 't/')) {
                $rel = ltrim(substr($rel, 2), '/');
            }

            $rel = 'document/'.ltrim($rel, '/');
        }

        return trim($rel, '/');
    }

    private function resolveAnnouncementAttachmentSourcePath(array $row, string $originPath): ?string
    {
        $path = trim((string) ($row['path'] ?? ''));
        $filename = trim((string) ($row['filename'] ?? ''));
        $assetRelPath = trim((string) ($row['asset_relpath'] ?? ''));

        $candidates = [];

        if ('' !== $originPath) {
            $originPath = rtrim($originPath, '/');
            $uploadBase = \dirname($originPath);

            if ('' !== $path) {
                $normalizedPath = ltrim(str_replace('\\', '/', $path), '/');

                $candidates[] = $originPath.'/'.$normalizedPath;
                $candidates[] = $originPath.'/'.trim($normalizedPath, '/').'/'.$filename;

                $candidates[] = $uploadBase.'/'.$normalizedPath;
                $candidates[] = $uploadBase.'/'.trim($normalizedPath, '/').'/'.$filename;
            }
        }

        $backupRoot = (string) ($this->course->resources['__meta']['archiver_root'] ?? '');
        if ('' === $backupRoot) {
            $backupRoot = (string) ($this->course->backup_path ?? '');
        }
        $backupRoot = rtrim($backupRoot, '/');

        if ('' !== $backupRoot) {
            if ('' !== $assetRelPath) {
                $candidates[] = $backupRoot.'/'.ltrim(str_replace('\\', '/', $assetRelPath), '/');
            }

            if ('' !== $path) {
                $normalizedPath = ltrim(str_replace('\\', '/', $path), '/');

                $candidates[] = $backupRoot.'/'.$normalizedPath;

                if (!str_starts_with(strtolower($normalizedPath), 'document/')) {
                    $candidates[] = $backupRoot.'/document/'.$normalizedPath;
                }

                $candidates[] = $backupRoot.'/upload/announcements/'.$normalizedPath;
            }
        }

        foreach (array_values(array_unique(array_filter($candidates))) as $candidate) {
            if (is_dir($candidate) && '' !== $filename) {
                $candidate = rtrim($candidate, '/').'/'.$filename;
            }

            // Security: path, filename and asset_relpath all come from the backup. Confine
            // the candidate to the extracted backup, so a tampered archive cannot publish an
            // arbitrary file of the server as an announcement attachment.
            $resolved = $this->resolveFileInsideBackup($candidate);
            if (null !== $resolved) {
                return $resolved;
            }
        }

        return null;
    }

    private function resolveHtmlDocumentSourceRelativePath(string $srcRoot, string $rel): ?string
    {
        $rel = $this->normalizeImportedDocumentRelativePath($rel);
        $rel = ltrim(str_replace('\\', '/', $rel), '/');

        if ('' === $rel) {
            return null;
        }

        $exact = rtrim($srcRoot, '/').'/'.$rel;
        if (is_file($exact) && is_readable($exact)) {
            return $rel;
        }

        $docRoot = rtrim($srcRoot, '/').'/document';
        if (!is_dir($docRoot)) {
            return null;
        }

        $basename = basename($rel);
        if ('' === $basename) {
            return null;
        }

        $matches = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($docRoot, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if (0 !== strcasecmp($file->getFilename(), $basename)) {
                continue;
            }

            $fullPath = str_replace('\\', '/', $file->getPathname());
            $rootPrefix = str_replace('\\', '/', rtrim($srcRoot, '/')).'/';

            if (!str_starts_with($fullPath, $rootPrefix)) {
                continue;
            }

            $candidate = ltrim(substr($fullPath, \strlen($rootPrefix)), '/');
            if (!str_starts_with(strtolower($candidate), 'document/')) {
                continue;
            }

            $matches[] = $candidate;
        }

        $matches = array_values(array_unique($matches));

        if (1 === \count($matches)) {
            return $matches[0];
        }

        $requestedDir = trim(str_replace('\\', '/', \dirname($rel)), '/');
        if ('.' === $requestedDir) {
            $requestedDir = '';
        }

        foreach ($matches as $candidate) {
            $candidateDir = trim(str_replace('\\', '/', \dirname($candidate)), '/');

            if ('' !== $requestedDir && str_ends_with(strtolower($candidateDir), strtolower($requestedDir))) {
                return $candidate;
            }
        }

        return $matches[0] ?? null;
    }
}
