<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\RoomAccessUrlHelper;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Service\Admin\CourseCreationExtraFieldFormService;
use Chamilo\CoreBundle\Service\Admin\CourseEditExtraFieldFormService;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseManager;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const FILTER_VALIDATE_INT;
use const FILTER_VALIDATE_URL;

/** Administrative creation is deliberately independent from the teacher's /course/create flow. */
#[IsGranted('ROLE_ADMIN')]
final class CourseAddController extends AbstractController
{
    private const array TEACHER_ROLES = ['ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'];

    private const array VISIBILITIES = [
        Course::OPEN_WORLD => 'Public - access allowed for the whole world',
        Course::OPEN_PLATFORM => 'Open - access allowed for users registered on the platform',
        Course::REGISTERED => 'Private access (access authorized to group members only)',
        Course::CLOSED => 'Closed - the course is only accessible to the teachers',
        Course::HIDDEN => 'Hidden - Completely hidden to all users except the administrators',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly RoomAccessUrlHelper $rooms,
        private readonly UserRepository $users,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseCreationExtraFieldFormService $extraFields,
        private readonly CourseEditExtraFieldFormService $fieldStorage,
        private readonly LanguageRepository $languages,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/admin/course-add-data', name: 'admin_course_add_data', methods: ['GET'], priority: 10)]
    public function data(): JsonResponse
    {
        [$actor, $url] = $this->scope();
        $languages = $this->languages->getAllForSelectIncludePlatformDefault();
        $locale = $this->languages->getPlatformDefaultIso();
        $defaultLanguage = null !== $locale && isset($languages[$locale]) ? $locale : array_key_first($languages);
        $templateId = $this->globalTemplateId();
        $globalTemplate = $templateId > 0 ? $this->em->find(Course::class, $templateId) : null;
        $categoryOptions = [];
        $categoryIds = $this->categoryIds($url);
        if ([] !== $categoryIds) {
            foreach ($this->categories->findBy(['id' => $categoryIds], ['title' => 'ASC']) as $category) {
                $categoryOptions[] = ['value' => (int) $category->getId(), 'label' => $category->getTitle().' ('.$category->getCode().')'];
            }
        }
        $roomOptions = [];
        foreach ($this->em->getRepository(Room::class)->findBy([], ['title' => 'ASC']) as $room) {
            if ($this->rooms->isRoomAllowed($room)) {
                $roomOptions[] = ['value' => (int) $room->getId(), 'label' => ($room->getBranch()?->getTitle() ? $room->getBranch()->getTitle().' - ' : '').$room->getTitle()];
            }
        }
        $visibilityOptions = [];
        foreach (self::VISIBILITIES as $value => $label) {
            $visibilityOptions[] = ['value' => $value, 'label' => $this->translator->trans($label)];
        }
        $gradeModels = $this->gradeModels();
        $defaultGrade = (int) $this->settings->getSetting('gradebook.gradebook_default_grade_model_id', true);
        $defaultVisibility = $this->settings->getSetting('course.courses_default_creation_visibility', true);
        $languageOptions = [];
        foreach ($languages as $value => $label) {
            $languageOptions[] = ['value' => $value, 'label' => $label];
        }

        return $this->response([
            'hideCode' => $this->enabled('course.course_creation_form_hide_course_code'),
            'categoryRequired' => $this->enabled('course.course_creation_form_set_course_category_mandatory'),
            'codeMaxLength' => CourseHelper::MAX_COURSE_LENGTH_CODE,
            'categories' => $categoryOptions,
            'rooms' => $roomOptions,
            'defaultTeacher' => $this->teacherOption($actor),
            'languages' => $languageOptions,
            'defaultLanguage' => $defaultLanguage,
            'templateRequiredByPlatform' => $templateId > 0,
            // A forced template is trusted configuration, but its title is not exposed across portals.
            'globalTemplateLabel' => $globalTemplate instanceof Course && $this->belongsToUrl($globalTemplate, $url) && !$globalTemplate->isDeleted() ? $globalTemplate->getTitleAndCode() : '',
            'canSelectTemplate' => 0 === $templateId && $this->enabled('workflows.teacher_can_select_course_template'),
            'visibilityOptions' => $visibilityOptions,
            'defaultVisibility' => null !== $defaultVisibility && isset(self::VISIBILITIES[(int) $defaultVisibility]) ? (int) $defaultVisibility : Course::OPEN_PLATFORM,
            'defaultQuota' => max(0, (int) $this->settings->getSetting('default_document_quotum', true)),
            'gradeModelEnabled' => $this->enabled('gradebook.gradebook_enable_grade_model'),
            'gradeModels' => $gradeModels,
            'defaultGradeModel' => \in_array($defaultGrade, array_column($gradeModels, 'value'), true) ? $defaultGrade : -1,
            'showDuration' => $this->enabled('course.show_course_duration'),
            'extraFields' => $this->extraFields->definitions($actor),
        ]);
    }

    #[Route('/admin/course-add-search-data', name: 'admin_course_add_search_data', methods: ['GET'], priority: 10)]
    public function search(Request $request): JsonResponse
    {
        [, $url] = $this->scope();
        $query = trim((string) $request->query->get('q', ''));
        if (mb_strlen($query) > 100) {
            return $this->response([], 400);
        }
        if ('teachers' === $request->query->get('type')) {
            $options = [];
            foreach ($this->users->findByRoleList(self::TEACHER_ROLES, $query, (int) $url->getId(), false, 50) as $user) {
                if ($this->eligibleTeacher($user, $url)) {
                    $options[] = $this->teacherOption($user);
                }
            }

            return $this->response($options);
        }
        if ('templates' !== $request->query->get('type') || $this->globalTemplateId() > 0 || !$this->enabled('workflows.teacher_can_select_course_template')) {
            return $this->response([], 400);
        }
        $courses = $this->em->createQueryBuilder()
            ->select('DISTINCT c')
            ->from(Course::class, 'c')
            ->innerJoin('c.urls', 'rel')
            ->where('rel.url = :url')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('(c.title LIKE :query OR c.code LIKE :query)')
            ->setParameter('url', (int) $url->getId())
            ->setParameter('query', '%'.$query.'%')
            ->orderBy('c.title', 'ASC')
            ->setMaxResults(50)
            ->getQuery()->getResult()
        ;
        $options = [];
        foreach ($courses as $course) {
            if ($this->isGranted(CourseVoter::USE_AS_TEMPLATE, $course)) {
                $options[] = ['id' => $course->getId(), 'label' => $course->getTitleAndCode()];
            }
        }

        return $this->response($options);
    }

    #[Route('/admin/course-add-action', name: 'admin_course_add_action', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope();
        if (api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()) {
            throw new AccessDeniedHttpException('The authenticated user and legacy creation context do not match.');
        }
        $payload = $request->request;

        try {
            $title = $this->text($payload->get('title', ''), 255);
            if ('' === $title || '0' === $title) {
                throw new InvalidArgumentException('Required field');
            }
            $code = $this->enabled('course.course_creation_form_hide_course_code') ? '' : strtoupper(trim((string) $payload->get('visual_code', '')));
            if ('' !== $code && (\strlen($code) > CourseHelper::MAX_COURSE_LENGTH_CODE || !ctype_alnum($code))) {
                throw new InvalidArgumentException('Only letters (a-z) and numbers (0-9)');
            }
            $categories = $this->ids($payload->all('course_categories'));
            if ([] === $categories && $this->enabled('course.course_creation_form_set_course_category_mandatory')) {
                throw new InvalidArgumentException('Required field');
            }
            if ([] !== array_diff($categories, $this->categoryIds($url))) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            $teachers = $this->ids($payload->all('course_teachers'));
            foreach ($teachers as $id) {
                $teacher = $this->users->find($id);
                if (!$teacher instanceof User || !$this->eligibleTeacher($teacher, $url)) {
                    throw new AccessDeniedHttpException('Not allowed');
                }
            }
            $roomId = $this->optionalId($payload->get('room_id'));
            $room = null === $roomId ? null : $this->em->find(Room::class, $roomId);
            if (null !== $roomId && (!$room instanceof Room || !$this->rooms->isRoomAllowed($room))) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            $language = (string) $payload->get('course_language', '');
            if (!isset($this->languages->getAllForSelectIncludePlatformDefault()[$language])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $visibility = $this->integer($payload->get('visibility'), 0, 4);
            if (!isset(self::VISIBILITIES[$visibility])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $templateId = $this->globalTemplateId();
            if ($templateId > 0) {
                $template = $this->em->find(Course::class, $templateId);
                if (!$template instanceof Course || $template->isDeleted()) {
                    throw new InvalidArgumentException('Invalid course template');
                }
            } else {
                $templateId = $this->optionalId($payload->get('course_template')) ?? 0;
                if ($templateId > 0) {
                    $template = $this->em->find(Course::class, $templateId);
                    if (!$this->enabled('workflows.teacher_can_select_course_template') || !$template instanceof Course || $template->isDeleted()
                        || !$this->belongsToUrl($template, $url) || !$this->isGranted(CourseVoter::USE_AS_TEMPLATE, $template)
                    ) {
                        throw new AccessDeniedHttpException('Not allowed');
                    }
                }
            }
            $grade = -1;
            if ($this->enabled('gradebook.gradebook_enable_grade_model')) {
                $grade = $this->integer($payload->get('gradebook_model_id', '-1'), -1, 2147483647);
                if (!\in_array($grade, array_column($this->gradeModels(), 'value'), true)) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            $quota = $this->integer($payload->get('disk_quota'), 0, 2147483647);
            $params = [
                'title' => $title,
                'wanted_code' => $code,
                'course_categories' => $categories,
                'teachers' => $teachers,
                'user_id' => (int) $actor->getId(),
                'course_language' => $language,
                'department_name' => $this->text($payload->get('department_name', ''), 30),
                'department_url' => $this->webUrl($payload->get('department_url', '')),
                'video_url' => $this->webUrl($payload->get('video_url', '')),
                'visibility' => $visibility,
                'subscribe' => $this->integer($payload->get('subscribe'), 0, 1),
                'unsubscribe' => $this->integer($payload->get('unsubscribe'), 0, 1),
                'disk_quota' => $quota,
                'sticky' => $this->integer($payload->get('sticky', '0'), 0, 1),
                'exemplary_content' => 1 === $this->integer($payload->get('exemplary_content', '0'), 0, 1),
                'course_template' => $templateId,
                'gradebook_model_id' => $grade,
            ];
            if ($this->enabled('course.show_course_duration') && '' !== (string) $payload->get('duration', '')) {
                $params['duration'] = 60 * $this->integer($payload->get('duration'), 0, intdiv(2147483647, 60));
            }
            $fields = $this->extraFields->definitions($actor);
            ['values' => $extra, 'errors' => $errors] = $this->extraFields->collect($request, $fields);
            if ([] !== $errors) {
                return $this->response(['error' => $this->translator->trans('Invalid format'), 'fieldErrors' => $errors], 400);
            }
            $this->fieldStorage->validateCreation($fields, $extra, $request);
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $this->translator->trans($exception->getMessage())], 400);
        }

        // Preserve the legacy administrative lifecycle, including course settings, group category,
        // demo data, plugins, notifications, grading model and template restoration. Do not call
        // the teacher creation endpoint (which has different permission and initialization rules).
        $course = null;
        $previousLocale = $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : null;

        try {
            if ($this->translator instanceof LocaleAwareInterface) {
                $this->translator->setLocale($language);
            }
            $course = CourseManager::create_course($params, (int) $actor->getId(), (int) $url->getId());
            if (!$course instanceof Course || null === $course->getId()) {
                return $this->response(['error' => $this->translator->trans('Error'), 'creationUncertain' => true], 500);
            }
            if (!$this->belongsToUrl($course, $url)) {
                throw new AccessDeniedHttpException('Created course does not belong to the current access URL.');
            }
            if ($room instanceof Room || [] !== $extra) {
                $this->em->wrapInTransaction(function () use ($course, $room, $fields, $extra, $request): void {
                    if ($room instanceof Room) {
                        $course->setRoom($room);
                    }
                    $this->fieldStorage->saveCreation((int) $course->getId(), $fields, $extra, $request);
                });
            }
        } catch (Throwable $exception) {
            $this->logger->error('Administrative course creation did not complete.', ['courseId' => $course instanceof Course ? $course->getId() : null, 'exception' => $exception]);

            // Course creation has external effects and the legacy lifecycle may already have flushed.
            // Never suggest retrying blindly, or claim that rollback has removed the course.
            return $this->response(['error' => $this->translator->trans('Error'), 'creationUncertain' => true, 'courseId' => $course instanceof Course ? $course->getId() : null], 500);
        } finally {
            if (null !== $previousLocale && $this->translator instanceof LocaleAwareInterface) {
                $this->translator->setLocale($previousLocale);
            }
        }

        return $this->response(['courseId' => $course->getId(), 'code' => $course->getCode()], 201);
    }

    /**
     * @return array{User, AccessUrl}
     */
    private function scope(): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || 1 !== $actor->getActive() || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive()
            || !$this->belongsToUserUrl($actor, $url)
        ) {
            throw new AccessDeniedHttpException('Not allowed');
        }

        return [$actor, $url];
    }

    private function enabled(string $key): bool
    {
        return 'true' === strtolower((string) $this->settings->getSetting($key, true));
    }

    private function globalTemplateId(): int
    {
        $value = $this->settings->getSetting('course.course_creation_use_template', true);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * @return list<int>
     */
    private function categoryIds(AccessUrl $url): array
    {
        $ids = [(int) $url->getId()];
        if ($this->enabled('course.allow_base_course_category')) {
            $baseId = $this->accessUrls->getFirstAccessUrl()?->getId();
            if (null !== $baseId) {
                $ids[] = $baseId;
            }
        }

        return array_values($this->categories->findIdsInAccessUrlTree(array_values(array_unique($ids))));
    }

    private function belongsToUserUrl(User $user, AccessUrl $url): bool
    {
        foreach ($user->getPortals() as $portal) {
            if ($url->getId() === $portal->getUrl()?->getId()) {
                return true;
            }
        }

        return false;
    }

    private function belongsToUrl(Course $course, AccessUrl $url): bool
    {
        foreach ($course->getUrls() as $portal) {
            if ($url->getId() === $portal->getUrl()?->getId()) {
                return true;
            }
        }

        return false;
    }

    private function eligibleTeacher(User $user, AccessUrl $url): bool
    {
        return 1 === $user->getActive() && User::ANONYMOUS !== $user->getStatus() && [] !== array_intersect(self::TEACHER_ROLES, $user->getRoles()) && $this->belongsToUserUrl($user, $url);
    }

    private function teacherOption(User $user): array
    {
        return ['id' => $user->getId(), 'label' => $user->getFullNameWithUsername()];
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function gradeModels(): array
    {
        $options = [['value' => -1, 'label' => $this->translator->trans('None')]];
        if ($this->enabled('gradebook.gradebook_enable_grade_model')) {
            foreach ($this->em->getRepository(GradeModel::class)->findBy([], ['title' => 'ASC']) as $model) {
                $options[] = ['value' => (int) $model->getId(), 'label' => (string) $model->getTitle()];
            }
        }

        return $options;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if (!\is_string($value) && !\is_int($value)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if (false === $integer) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $integer;
    }

    private function optionalId(mixed $value): ?int
    {
        return null === $value || '' === $value ? null : $this->integer($value, 1, 2147483647);
    }

    /**
     * @return list<int>
     */
    private function ids(array $values): array
    {
        if (!array_is_list($values) || \count($values) > 500) {
            throw new InvalidArgumentException('Invalid format');
        }

        return array_values(array_unique(array_map(fn (mixed $id): int => $this->integer($id, 1, 2147483647), $values)));
    }

    private function text(mixed $value, int $max): string
    {
        if (!\is_string($value)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $text = UserExtraFieldFormService::sanitizePlainText($value);
        if (mb_strlen($text) > $max) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $text;
    }

    private function webUrl(mixed $value): string
    {
        $url = Course::normalizeDepartmentUrl($this->text($value, 255));
        if ('' === $url) {
            return '';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            $url = 'http://'.$url;
        }
        if (!preg_match('#^https?://#i', $url) || false === filter_var($url, FILTER_VALIDATE_URL) || \strlen($url) > 255) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $url;
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
