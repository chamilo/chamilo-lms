<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseCodeHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseCategory as LegacyCourseCategory;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/** Preserve the existing course lifecycle; only the CSV orchestration moves here. */
final readonly class CourseCsvImportService
{
    public function __construct(
        private CourseCategoryRepository $categories,
        private UserRepository $users,
        private AccessUrlRepository $urls,
        private CourseCsvImportValidator $validator,
        private LoggerInterface $logger,
        private SettingsManager $settingsManager,
        private CourseRepository $courseRepository,
        private CourseRelUserRepository $courseUserRepository,
        private CourseSubscriptionWriter $courseSubscriptions,
        private AdministrativeCourseCreator $courseCreator,
        private CourseHelper $courseHelper,
        private LanguageRepository $languageRepository,
    ) {}

    /**
     * @param list<array<string, string>> $records
     *
     * @return array{validated: bool, results: list<array<string, mixed>>}
     */
    public function import(array $records, User $actor, AccessUrl $url, bool $addMe): array
    {
        $lines = [];
        $rows = $this->validator->normalizeRows($records, $lines);
        $prepared = [];
        $errors = [];
        $seen = [];
        $categoryIds = $this->categoryIds($url);
        $defaultLanguage = $this->languageRepository->getPlatformDefaultIso() ?: array_key_first($this->languageRepository->getAllAvailableToArray(true, true));
        foreach ($rows as $index => $row) {
            $line = $lines[$index];
            $code = CourseCodeHelper::normalize($row['Code']);
            $title = UserExtraFieldFormService::sanitizePlainText($row['Title']);
            $messages = [];
            if ('' === $code || '0' === $code) {
                $messages[] = 'The course code is invalid.';
            } elseif (isset($seen[$code])) {
                $messages[] = 'A code has been used twice in the file. This is not authorized. Courses codes should be unique.';
            } elseif ($this->courseRepository->courseCodeExists($code)) {
                $messages[] = 'This code exists';
            }
            $seen[$code] = true;
            if ('' === $title || '0' === $title) {
                $messages[] = 'Required field';
            }
            $categoryCode = $row['CourseCategory'];
            $categoryName = UserExtraFieldFormService::sanitizePlainText($row['CourseCategoryName'] ?: $categoryCode);
            $category = null;
            if ('' !== $categoryCode) {
                $normalized = CourseCodeHelper::normalize($categoryCode);
                $category = $this->findCategory($categoryCode, $normalized);
                if ($category instanceof CourseCategory) {
                    if (!\in_array((int) $category->getId(), $categoryIds, true)) {
                        $messages[] = 'Invalid course category.';
                    }
                } elseif ('' === $normalized || '' === $categoryName) {
                    $messages[] = 'Invalid course category.';
                }
                // Store the actual existing code, or the normalized code that add() will use.
                $categoryCode = $category?->getCode() ?? $normalized;
            } elseif ('' !== $row['CourseCategoryName']) {
                $messages[] = 'Invalid course category.';
            }
            $teachers = [];
            foreach (array_unique(array_map('trim', explode('|', $row['Teacher']))) as $username) {
                if ('' === $username) {
                    continue;
                }
                $teacher = $this->users->findByUsernameCaseInsensitive($username);
                if (!$teacher instanceof User || !$this->eligible($teacher, $url)) {
                    // Do not distinguish an unknown account from one outside this portal.
                    $messages[] = 'Unknown trainer: '.$username;
                } else {
                    $teachers[] = (int) $teacher->getId();
                }
            }
            if ($addMe) {
                $teachers[] = (int) $actor->getId();
            }
            $language = $row['Language'] ?: $defaultLanguage;
            $known = $this->languageRepository->findByIsoCodeOrEnglishName((string) $language);
            if (null === $known) {
                $messages[] = 'Invalid course language.';
            } else {
                $language = $known->getIsocode();
            }
            if ([] !== $messages) {
                $errors[] = $this->result($line, $row['Code'], $title, 'error', $messages);
            }
            $prepared[] = ['line' => $line, 'code' => $code, 'title' => $title, 'categoryCode' => $categoryCode, 'categoryName' => $categoryName, 'teachers' => array_values(array_unique($teachers)), 'language' => $language];
        }
        if ([] !== $errors) {
            // No category or course is created until every record is valid.
            return ['validated' => false, 'results' => $errors];
        }

        $results = [];
        $stop = false;
        foreach ($prepared as $row) {
            $code = $row['code'];
            $line = $row['line'];
            $title = $row['title'];
            if ($stop) {
                $results[] = $this->result($line, $code, $title, 'skipped', ['Not processed after an uncertain course creation.']);

                continue;
            }
            $localCourseId = null;

            try {
                if ($this->courseRepository->courseCodeExists($code)) {
                    $results[] = $this->result($line, $code, $title, 'error', ['This code exists']);

                    continue;
                }
                // Recheck the portal boundary before each write, including categories created earlier in this file.
                foreach ($row['teachers'] as $teacherId) {
                    $teacher = $this->users->find($teacherId);
                    if (!$teacher instanceof User || !$this->eligible($teacher, $url)) {
                        throw new RuntimeException('Trainer is no longer available in the current portal.');
                    }
                }
                $ids = [];
                if ('' !== $row['categoryCode']) {
                    $category = $this->categories->findOneBy(['code' => $row['categoryCode']]);
                    if (null === $category) {
                        $category = LegacyCourseCategory::add($row['categoryCode'], $row['categoryName'], 'TRUE');
                        $category ??= $this->categories->findOneBy(['code' => $row['categoryCode']]);
                    }
                    if (!$category instanceof CourseCategory || !\in_array((int) $category->getId(), $this->categoryIds($url), true)) {
                        throw new RuntimeException('Course category is unavailable in the current portal.');
                    }
                    $ids[] = (int) $category->getId();
                }
                $data = $this->courseData($code, $title, $row['language'], $ids);
                $course = $this->courseCreator->register($actor, $url, $data, null, null, $addMe);
                $this->courseCreator->initialize($course, $actor, $data);
                if (!$course->getUrls()->exists(static fn ($key, $relation): bool => $url->getId() === $relation->getUrl()?->getId())) {
                    throw new RuntimeException('Created course is outside the current portal.');
                }
                $localCourseId = (int) $course->getId();
                $messages = [];
                foreach ($row['teachers'] as $teacherId) {
                    if (\in_array((int) $teacherId, $this->courseUserRepository->getTeacherIds((int) $course->getId()), true)) {
                        continue;
                    }
                    if (!$this->courseSubscriptions->subscribe((int) $teacherId, $localCourseId, CourseRelUser::TEACHER)->done) {
                        $messages[] = 'Could not subscribe teacher: '.$teacherId;
                    }
                }
                if ($course->getCode() !== $code) {
                    $messages[] = 'The created course code differs from the requested code.';
                }
                $results[] = $this->result($line, $course->getCode(), $course->getTitle(), [] === $messages ? 'created' : 'warning', $messages, (int) $course->getId());
            } catch (Throwable $exception) {
                $this->logger->error('Course CSV import did not complete.', ['line' => $line, 'code' => $code, 'exception' => $exception]);
                // The legacy lifecycle can flush courses/categories before a later failure.
                // Never claim rollback, and do not continue with an uncertain database state.
                $results[] = $this->result($line, $code, $title, 'uncertain', ['Course creation did not complete. Check the course list before retrying.'], $localCourseId);
                $stop = true;
            }
        }

        return ['validated' => true, 'results' => $results];
    }

    private function eligible(User $user, AccessUrl $url): bool
    {
        // Keep legacy course-level teacher assignment (no global teacher role requirement).
        return $user->isActive() && !\in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true)
            && $this->urls->isUrlActiveForUser($url, $user);
    }

    /**
     * @return list<int>
     */
    private function categoryIds(AccessUrl $url): array
    {
        return $this->categories->findIdsInAccessUrlTree('true' === $this->settingsManager->getSetting('course.allow_base_course_category', true) ? [(int) $url->getId(), 1] : [(int) $url->getId()]);
    }

    private function findCategory(string $code, string $normalized): ?CourseCategory
    {
        return $this->categories->findOneBy(['code' => $code]) ?? ('' === $normalized ? null : $this->categories->findOneBy(['code' => $normalized]));
    }

    /**
     * @param list<int> $categoryIds
     *
     * @return array<string, mixed> what the course creator needs, with the default options of the platform
     */
    private function courseData(string $code, string $title, string $language, array $categoryIds): array
    {
        $visibility = $this->settingsManager->getSetting('course.courses_default_creation_visibility', true);
        $visibility = is_numeric($visibility) ? (int) $visibility : Course::OPEN_PLATFORM;

        return [
            'title' => $title,
            'code' => $code,
            'course_language' => $language,
            'course_categories' => $categoryIds,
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
            'course_template' => $this->courseHelper->getDefaultTemplateId(),
            'exemplary_content' => false,
        ];
    }

    /**
     * @param list<string> $messages
     *
     * @return array<string, mixed>
     */
    private function result(int $line, string $code, string $title, string $status, array $messages, ?int $courseId = null): array
    {
        return ['line' => $line, 'code' => $code, 'title' => $title, 'status' => $status, 'messages' => $messages, 'courseId' => $courseId];
    }
}
