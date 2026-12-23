<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CatalogueCourseRelAccessUrlRelUsergroup;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\RoomAccessUrlHelper;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Service\Admin\CourseEditExtraFieldFormService;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;

/** Administrative editing is independent from the teacher workflow. */
#[IsGranted('ROLE_ADMIN')]
final class CourseEditController extends AbstractController
{
    private const array PICTURE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'jpe', 'jfif', 'jif', 'webp'];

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
        private readonly LanguageRepository $languages,
        private readonly SettingsManager $settings,
        private readonly RoomAccessUrlHelper $rooms,
        private readonly UserRepository $users,
        private readonly SessionRelCourseRelUserRepository $courseSubscriptions,
        private readonly CourseCategoryRepository $categories,
        private readonly IllustrationRepository $illustrations,
        private readonly CourseEditExtraFieldFormService $extraFields,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('/admin/course-edit-data/{id}', name: 'admin_course_edit_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function data(int $id): JsonResponse
    {
        [$course, $url] = $this->scope($id);
        $categoryOptions = [];
        $categoryIds = $this->categoryIds($course, $url);
        if ([] !== $categoryIds) {
            foreach ($this->categories->findBy(['id' => $categoryIds], ['title' => 'ASC']) as $category) {
                $categoryOptions[] = ['value' => (int) $category->getId(), 'label' => $category->getTitle().' ('.$category->getCode().')'];
            }
        }
        $roomOptions = [];
        foreach ($this->em->getRepository(Room::class)->findBy([], ['title' => 'ASC']) as $room) {
            if ($this->rooms->isRoomAllowed($room) || $course->getRoom()?->getId() === $room->getId()) {
                $roomOptions[] = ['value' => (int) $room->getId(), 'label' => ($room->getBranch()?->getTitle() ? $room->getBranch()->getTitle().' - ' : '').$room->getTitle()];
            }
        }
        $languages = $this->languages->getAllForSelectIncludePlatformDefault();
        $currentLanguage = $course->getCourseLanguage();
        if ('' !== $currentLanguage && !isset($languages[$currentLanguage])) {
            $languages[$currentLanguage] = $currentLanguage;
        }
        $languageOptions = [];
        foreach ($languages as $value => $label) {
            $languageOptions[] = ['value' => $value, 'label' => $label];
        }
        $visibilityOptions = [];
        foreach (self::VISIBILITIES as $value => $label) {
            $visibilityOptions[] = ['value' => $value, 'label' => $this->translator->trans($label)];
        }
        $state = $this->state($course);
        $teacherOptions = [];
        foreach ($this->teacherRelations($course) as $relation) {
            $teacherOptions[] = $this->teacherOption($relation->getUser());
        }
        $sessions = [];
        if ($this->canEditCoaches()) {
            $editable = $this->editableSessions($course, $url);
            $bySession = $this->courseSubscriptions->findCourseCoachesBySession($id, array_keys($editable), (int) $url->getId());
            foreach ($editable as $sessionId => $session) {
                $coaches = [];
                foreach ($bySession[$sessionId] ?? [] as $coach) {
                    $coaches[] = $this->teacherOption($coach);
                }
                $sessions[] = ['id' => (int) $session->getId(), 'title' => $session->getTitle(), 'coaches' => $coaches];
            }
        }
        $groups = $this->groups($url);
        $selectedGroups = [];
        $globalCatalogueEntry = false;
        foreach ($this->catalogueRelations($course, $url) as $relation) {
            if (null === $relation->getUsergroup()) {
                $globalCatalogueEntry = true;
            } else {
                $selectedGroups[] = (int) $relation->getUsergroup()->getId();
            }
        }
        // A stale link must still block writes, but its foreign class ID is not part of this portal's options.
        $canEditCatalogue = [] === array_diff($selectedGroups, array_keys($groups));
        $selectedGroups = array_values(array_intersect($selectedGroups, array_keys($groups)));
        sort($selectedGroups);
        $shared = $course->getUrls()->count() > 1;
        $urls = [];
        if ('true' === $this->settings->getSetting('course.multiple_access_url_show_shared_course_marker', true)) {
            foreach ($course->getUrls() as $portal) {
                if (null !== $portal->getUrl()) {
                    $urls[] = $portal->getUrl()->getUrl();
                }
            }
        }

        return $this->response([
            'course' => $state,
            'id' => $id,
            'code' => $course->getCode(),
            'codeMaxLength' => CourseHelper::MAX_COURSE_LENGTH_CODE,
            'categories' => $categoryOptions,
            'rooms' => $roomOptions,
            'languages' => $languageOptions,
            'visibilityOptions' => $visibilityOptions,
            'showDuration' => $this->showDuration(),
            'teachers' => $teacherOptions,
            'sessions' => $sessions,
            'canPropagate' => $this->allSessionsEditable($course, $url),
            'groups' => array_values(array_map(static fn (Usergroup $group): array => ['value' => (int) $group->getId(), 'label' => $group->getTitle()], $groups)),
            'selectedGroups' => $selectedGroups,
            'canEditCatalogue' => $canEditCatalogue,
            'globalCatalogueEntry' => $globalCatalogueEntry,
            'shared' => $shared,
            'urls' => $urls,
            'pictureUrl' => $this->illustrations->getIllustrationUrl($course, 'course_picture_medium'),
            'pictureRevision' => $this->pictureRevision($course),
            'extraFields' => $this->extraFields->definitions($id),
        ]);
    }

    #[Route('/admin/course-edit-search-data/{id}', name: 'admin_course_edit_search_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function search(int $id, Request $request): JsonResponse
    {
        [, $url] = $this->scope($id);
        $query = trim((string) $request->query->get('q', ''));
        if (mb_strlen($query) > 100) {
            return $this->response([], 400);
        }
        $options = [];
        foreach ($this->users->findByRoleList(['ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'], $query, (int) $url->getId(), false, 50) as $user) {
            if ($this->eligibleTeacher($user, $url) && ('coaches' !== $request->query->get('type') || $user->isTeacher())) {
                $options[] = $this->teacherOption($user);
            }
        }

        return $this->response($options);
    }

    #[Route('/admin/course-edit-action/{id}', name: 'admin_course_edit_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function update(int $id, Request $request): JsonResponse
    {
        [$course, $url] = $this->scope($id);

        try {
            $payload = $request->toArray();
            $changes = $payload['changes'] ?? null;
            $original = $payload['original'] ?? null;
            if (!\is_array($changes) || !\is_array($original) || [] !== array_diff(array_keys($payload), ['changes', 'original'])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $this->em->wrapInTransaction(function () use ($course, $url, $changes, $original): void {
                $this->em->lock($course, LockMode::PESSIMISTIC_WRITE);
                if (\array_key_exists('course_teachers', $changes) || \array_key_exists('add_teachers_to_sessions_courses', $changes)) {
                    $this->lockCourseSessions($course);
                }
                $this->em->refresh($course);
                $current = $this->state($course);
                if ([] !== array_diff(array_keys($changes), array_keys($current)) || [] === $changes) {
                    throw new InvalidArgumentException('Invalid format');
                }
                foreach ($changes as $key => $value) {
                    if (!\array_key_exists($key, $original) || $original[$key] !== $current[$key]) {
                        throw new ConflictHttpException('The course was modified. Reload the page before saving.');
                    }
                }
                $this->applyChanges($course, $url, $changes);
            });
        } catch (ConflictHttpException $exception) {
            return $this->response(['error' => $this->translator->trans($exception->getMessage())], 409);
        } catch (InvalidArgumentException|JsonException) {
            return $this->response(['error' => $this->translator->trans('Invalid format')], 400);
        }

        $visualCodeInUse = false;
        if (\array_key_exists('visual_code', $changes)) {
            $visualCodeInUse = (int) $this->em->createQueryBuilder()->select('COUNT(c.id)')->from(Course::class, 'c')->where('c.visualCode = :code')->andWhere('c.id <> :id')->andWhere('c.deletedAt IS NULL')->setParameter('code', $course->getVisualCode())->setParameter('id', $id)->getQuery()->getSingleScalarResult() > 0;
        }

        return $this->response(['courseId' => $id, 'visualCodeInUse' => $visualCodeInUse]);
    }

    #[Route('/admin/course-edit-catalogue-action/{id}', name: 'admin_course_edit_catalogue_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function catalogue(int $id, Request $request): JsonResponse
    {
        [$course, $url] = $this->scope($id);

        try {
            $payload = $request->toArray();
            if ([] !== array_diff(array_keys($payload), ['groups', 'original', 'global', 'originalGlobal'])
                || !\is_bool($payload['global'] ?? null) || !\is_bool($payload['originalGlobal'] ?? null)) {
                throw new InvalidArgumentException('Invalid format');
            }
            $ids = $this->ids($payload['groups'] ?? null);
            $original = $this->ids($payload['original'] ?? null);
            $global = $payload['global'];
            if ($global && [] !== $ids) {
                throw new InvalidArgumentException('Invalid format');
            }
            $groups = $this->groups($url);
            if ([] !== array_diff($ids, array_keys($groups))) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            $this->em->wrapInTransaction(function () use ($course, $url, $ids, $original, $global, $payload, $groups): void {
                $this->em->lock($course, LockMode::PESSIMISTIC_WRITE);
                $existing = $this->catalogueRelations($course, $url);
                $current = [];
                $currentGlobal = false;
                foreach ($existing as $relation) {
                    if (null === $relation->getUsergroup()) {
                        $currentGlobal = true;
                    } else {
                        $current[] = (int) $relation->getUsergroup()->getId();
                    }
                }
                sort($current);
                if ([] !== array_diff($current, array_keys($groups))) {
                    throw new AccessDeniedHttpException('Not allowed');
                }
                if ($current !== $original || $currentGlobal !== $payload['originalGlobal']) {
                    throw new ConflictHttpException('The course was modified. Reload the page before saving.');
                }
                foreach ($existing as $relation) {
                    $this->em->remove($relation);
                }
                $this->em->flush();
                if ($global) {
                    $this->em->persist((new CatalogueCourseRelAccessUrlRelUsergroup())->setCourse($course)->setAccessUrl($url));
                }
                foreach ($ids as $groupId) {
                    $this->em->persist((new CatalogueCourseRelAccessUrlRelUsergroup())->setCourse($course)->setAccessUrl($url)->setUsergroup($groups[$groupId]));
                }
            });
        } catch (InvalidArgumentException|JsonException) {
            return $this->response(['error' => $this->translator->trans('Invalid format')], 400);
        }

        return $this->response(['courseId' => $id]);
    }

    #[Route('/admin/course-edit-coaches-action/{id}', name: 'admin_course_edit_coaches_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function coaches(int $id, Request $request): JsonResponse
    {
        [$course, $url] = $this->scope($id);
        if (!$this->canEditCoaches()) {
            throw new AccessDeniedHttpException('Not allowed');
        }

        try {
            $payload = $request->toArray();
            if ([] !== array_diff(array_keys($payload), ['sessionId', 'coaches', 'original'])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $sessionId = $this->integer($payload['sessionId'] ?? null, 1, 2147483647);
            $ids = $this->ids($payload['coaches'] ?? null);
            $original = $this->ids($payload['original'] ?? null);
            $this->em->wrapInTransaction(function () use ($course, $url, $sessionId, $id, $ids, $original): void {
                $this->em->lock($course, LockMode::PESSIMISTIC_WRITE);
                $this->lockCourseSessions($course, $sessionId);
                $sessions = $this->editableSessions($course, $url);
                if (!isset($sessions[$sessionId])) {
                    throw new AccessDeniedHttpException('Not allowed');
                }
                $session = $sessions[$sessionId];
                // Compare and change only the portal-visible subset, just as in the editor.
                $bySession = $this->courseSubscriptions->findCourseCoachesBySession($id, [$sessionId], (int) $url->getId());
                $current = array_keys($bySession[$sessionId] ?? []);
                sort($current);
                if ($current !== $original) {
                    throw new ConflictHttpException('The course was modified. Reload the page before saving.');
                }
                $this->validateCoachChanges($course, $session, $url, $current, $ids);
                foreach (array_diff($ids, $current) as $userId) {
                    $this->addCoach($course, $session, $userId);
                }
                foreach (array_diff($current, $ids) as $userId) {
                    $this->removeCoach($course, $session, $userId);
                }
            });
        } catch (ConflictHttpException $exception) {
            return $this->response(['error' => $this->translator->trans($exception->getMessage())], 409);
        } catch (InvalidArgumentException|JsonException) {
            return $this->response(['error' => $this->translator->trans('Invalid format')], 400);
        }

        return $this->response(['courseId' => $id]);
    }

    #[Route('/admin/course-edit-extra-action/{id}', name: 'admin_course_edit_extra_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function extras(int $id, Request $request): JsonResponse
    {
        [$course, $url] = $this->scope($id);
        $actor = $this->getUser();
        $sessionUser = $request->hasSession() ? $request->getSession()->get('_user') : null;
        if (!$actor instanceof User || !\is_array($sessionUser) || (int) ($sessionUser['id'] ?? 0) !== $actor->getId()) {
            throw new AccessDeniedHttpException('Not allowed');
        }

        // Verify the request's platform root independently of the portal resolved by scope().
        $requestUrlId = 1;
        if ($this->accessUrls->isMultiple()) {
            $root = $request->getSchemeAndHttpHost().$this->generateUrl('index');
            $requestUrlId = $this->em->getRepository(AccessUrl::class)->findOneBy(['url' => $root])?->getId() ?? 1;
        }
        if ($requestUrlId !== $url->getId()) {
            throw new AccessDeniedHttpException('Not allowed');
        }

        try {
            $variables = $request->request->all('changed_fields');
            $original = json_decode((string) $request->request->get('original'), true, 512, JSON_THROW_ON_ERROR);
            if (!\is_array($original)) {
                throw new InvalidArgumentException('Invalid format');
            }
            foreach ($variables as $variable) {
                if (!\is_string($variable)) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            $errors = $this->em->wrapInTransaction(function () use ($course, $id, $request, $variables, $original): array {
                $this->em->lock($course, LockMode::PESSIMISTIC_WRITE);

                return $this->extraFields->save($id, $request, $variables, $original);
            });
            if ([] !== $errors) {
                return $this->response(['error' => $this->translator->trans('Invalid format'), 'fieldErrors' => $errors], 400);
            }
        } catch (ConflictHttpException $exception) {
            return $this->response(['error' => $this->translator->trans($exception->getMessage())], 409);
        } catch (InvalidArgumentException|\JsonException) {
            return $this->response(['error' => $this->translator->trans('Invalid format')], 400);
        }

        return $this->response(['courseId' => $id]);
    }

    #[Route('/admin/course-edit-picture-action/{id}', name: 'admin_course_edit_picture_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function picture(int $id, Request $request): JsonResponse
    {
        [$course] = $this->scope($id);
        $actor = $this->getUser();
        if (!$actor instanceof User || null === $course->getResourceNode()) {
            throw new AccessDeniedHttpException('Not allowed');
        }

        try {
            if ([] !== array_diff(array_keys($request->request->all()), ['original', 'delete']) || [] !== array_diff(array_keys($request->files->all()), ['picture'])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $original = $this->ids(json_decode((string) $request->request->get('original'), true, 512, JSON_THROW_ON_ERROR));
            $delete = '1' === $request->request->get('delete');
            $file = $request->files->get('picture');
            if ($delete ? null !== $file : !$file instanceof UploadedFile) {
                throw new InvalidArgumentException('Invalid format');
            }
            if ($file instanceof UploadedFile) {
                $extension = strtolower($file->getClientOriginalExtension());
                if (!$file->isValid() || !\in_array($extension, self::PICTURE_EXTENSIONS, true) || $file->getSize() > 10 * 1024 * 1024
                    || !\in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                    throw new InvalidArgumentException('Invalid format');
                }
                $dimensions = @getimagesize($file->getPathname());
                if (false === $dimensions || $dimensions[0] * $dimensions[1] > 40000000) {
                    throw new InvalidArgumentException('Invalid format');
                }
            }
            $this->em->wrapInTransaction(function () use ($course, $actor, $file, $delete, $original): void {
                $this->em->lock($course, LockMode::PESSIMISTIC_WRITE);
                if ($this->pictureRevision($course) !== $original) {
                    throw new ConflictHttpException('The course was modified. Reload the page before saving.');
                }
                if ($delete) {
                    $this->illustrations->deleteIllustration($course);

                    return;
                }
                if (!$file instanceof UploadedFile || null === $course->getResourceNode()) {
                    throw new InvalidArgumentException('Invalid format');
                }
                $node = $this->illustrations->getIllustrationNodeFromParent($course->getResourceNode());
                $oldFiles = $node?->getResourceFiles()->toArray() ?? [];
                // Store the replacement before removing the previous illustration's files.
                $replacement = $this->illustrations->addIllustration($course, $actor, $file);
                if (null === $replacement) {
                    throw new ConflictHttpException('The picture could not be uploaded');
                }
                foreach ($oldFiles as $oldFile) {
                    $node?->removeResourceFile($oldFile);
                    $this->em->remove($oldFile);
                }
            });
        } catch (ConflictHttpException $exception) {
            return $this->response(['error' => $this->translator->trans($exception->getMessage())], 409);
        } catch (InvalidArgumentException|\JsonException) {
            return $this->response(['error' => $this->translator->trans('Invalid format')], 400);
        }

        return $this->response([
            'pictureUrl' => $this->illustrations->getIllustrationUrl($course, 'course_picture_medium'),
            'pictureRevision' => $this->pictureRevision($course),
        ]);
    }

    /**
     * @return list<int>
     */
    private function pictureRevision(Course $course): array
    {
        $parent = $course->getResourceNode();
        $node = null === $parent ? null : $this->illustrations->getIllustrationNodeFromParent($parent);
        $ids = [];
        if (null !== $node) {
            foreach ($node->getResourceFiles() as $file) {
                $ids[] = (int) $file->getId();
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @return array{Course, AccessUrl}
     */
    private function scope(int $id): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || 1 !== $actor->getActive() || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive() || !$this->belongsToUserUrl($actor, $url)) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        $course = $this->em->find(Course::class, $id);
        if (!$course instanceof Course || $course->isDeleted()) {
            throw $this->createNotFoundException();
        }
        foreach ($course->getUrls() as $portal) {
            if ($url->getId() === $portal->getUrl()?->getId()) {
                return [$course, $url];
            }
        }

        throw new AccessDeniedHttpException('Not allowed');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Course $course): array
    {
        $categories = array_values(array_unique($course->getCategories()->map(static fn (CourseCategory $category): int => (int) $category->getId())->toArray()));
        sort($categories);
        $teachers = array_values(array_unique(array_map(static fn (CourseRelUser $relation): int => (int) $relation->getUser()->getId(), $this->teacherRelations($course))));
        sort($teachers);
        $state = [
            'title' => $course->getTitle(),
            'visual_code' => $course->getVisualCode() ?? '',
            'course_categories' => $categories,
            'course_teachers' => $teachers,
            'department_name' => $course->getDepartmentName() ?? '',
            'department_url' => Course::normalizeDepartmentUrl($course->getDepartmentUrl()),
            'course_language' => $course->getCourseLanguage(),
            'room_id' => $course->getRoom()?->getId(),
            'visibility' => $course->getVisibility(),
            'subscribe' => (int) $course->getSubscribe(),
            'unsubscribe' => (int) $course->getUnsubscribe(),
            'disk_quota' => $course->getDiskQuota(),
            'video_url' => $course->getVideoUrl(),
            'sticky' => $course->isSticky(),
            'add_teachers_to_sessions_courses' => (bool) $course->isAddTeachersToSessionsCourses(),
        ];
        if ($this->showDuration()) {
            $state['duration'] = $course->getDuration();
        }

        return $state;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function applyChanges(Course $course, AccessUrl $url, array $changes): void
    {
        foreach ($changes as $key => $value) {
            switch ($key) {
                case 'title':
                    $title = $this->text($value, 255);
                    if ('' === $title) {
                        throw new InvalidArgumentException('Required field');
                    }
                    $course->setTitle($title);

                    break;

                case 'visual_code':
                    if (!\is_string($value) || !ctype_alnum($value) || \strlen($value) > CourseHelper::MAX_COURSE_LENGTH_CODE) {
                        throw new InvalidArgumentException('Invalid format');
                    }
                    $course->setVisualCode(strtoupper($value));

                    break;

                case 'department_name':
                    $course->setDepartmentName($this->text($value, 30));

                    break;

                case 'department_url':
                    $course->setDepartmentUrl($this->webUrl($value, true));

                    break;

                case 'video_url':
                    $course->setVideoUrl($this->webUrl($value));

                    break;

                case 'course_language':
                    if (!\is_string($value) || !isset($this->languages->getAllForSelectIncludePlatformDefault()[$value])) {
                        throw new InvalidArgumentException('Invalid format');
                    }
                    $language = $this->languages->findByIsoCode($value);
                    if (!$language instanceof Language) {
                        throw new InvalidArgumentException('Invalid format');
                    }
                    $course->setCourseLanguageEntity($language);

                    break;

                case 'room_id':
                    $room = null === $value ? null : $this->em->find(Room::class, $this->integer($value, 1, 2147483647));
                    if (null !== $value && (!$room instanceof Room || !$this->rooms->isRoomAllowed($room))) {
                        throw new AccessDeniedHttpException('Not allowed');
                    }
                    $course->setRoom($room);

                    break;

                case 'visibility':
                    if (!\is_int($value) || !isset(self::VISIBILITIES[$value])) {
                        throw new InvalidArgumentException('Invalid format');
                    }
                    $course->setVisibility($value);

                    break;

                case 'subscribe':
                    $course->setSubscribe(1 === $this->integer($value, 0, 1));

                    break;

                case 'unsubscribe':
                    $course->setUnsubscribe(1 === $this->integer($value, 0, 1));

                    break;

                case 'disk_quota':
                    $course->setDiskQuota($this->integer($value, 0, 2147483647));

                    break;

                case 'sticky':
                    $course->setSticky($this->boolean($value));

                    break;

                case 'duration':
                    if (!$this->showDuration()) {
                        throw new AccessDeniedHttpException('Not allowed');
                    }
                    $course->setDuration(null === $value ? null : $this->integer($value, 0, 2147483647));

                    break;

                case 'course_categories':
                    $this->updateCategories($course, $url, $this->ids($value));

                    break;

                case 'course_teachers':
                case 'add_teachers_to_sessions_courses':
                    // Process together below; order of JSON keys must not change the result.
                    break;
            }
        }
        $teacherChange = \array_key_exists('course_teachers', $changes);
        $propagationChange = \array_key_exists('add_teachers_to_sessions_courses', $changes);
        if (!$teacherChange && !$propagationChange) {
            return;
        }
        $teacherIds = $teacherChange ? $this->ids($changes['course_teachers']) : array_map(static fn (CourseRelUser $relation): int => (int) $relation->getUser()->getId(), $this->teacherRelations($course));
        $propagate = $propagationChange ? $this->boolean($changes['add_teachers_to_sessions_courses']) : (bool) $course->isAddTeachersToSessionsCourses();
        if ($propagate && !$this->allSessionsEditable($course, $url)) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        if ($teacherChange) {
            $this->updateTeachers($course, $url, $teacherIds);
        }
        if ($propagationChange) {
            $course->setAddTeachersToSessionsCourses($propagate);
        }
        if ($propagate) {
            $coachIds = [];
            foreach ($teacherIds as $userId) {
                $user = $this->users->find($userId);
                // Administrators can teach a course without being eligible as session coaches.
                if ($user instanceof User && !$user->isTeacher() && $this->eligibleTeacher($user, $url)) {
                    continue;
                }
                $coachIds[] = $userId;
            }

            $editable = $this->editableSessions($course, $url);
            $bySession = $this->courseSubscriptions->findCourseCoachesBySession((int) $course->getId(), array_keys($editable), (int) $url->getId());
            foreach ($editable as $sessionId => $session) {
                $existing = array_keys($bySession[$sessionId] ?? []);
                $target = array_values(array_unique([...$existing, ...$coachIds]));
                $this->validateCoachChanges($course, $session, $url, $existing, $target);
                foreach (array_diff($coachIds, $existing) as $userId) {
                    $this->addCoach($course, $session, $userId);
                }
            }
        }
    }

    /**
     * @return list<int>
     */
    private function categoryIds(Course $course, AccessUrl $url): array
    {
        return array_values(array_unique([...$course->getCategories()->map(static fn (CourseCategory $category): int => (int) $category->getId())->toArray(), ...$this->portalCategoryIds($url)]));
    }

    /**
     * @return list<int>
     */
    private function portalCategoryIds(AccessUrl $url): array
    {
        $ids = [(int) $url->getId()];
        if ('true' === $this->settings->getSetting('course.allow_base_course_category', true)) {
            $baseId = $this->accessUrls->getFirstAccessUrl()?->getId();
            if (null !== $baseId) {
                $ids[] = $baseId;
            }
        }

        return array_values($this->categories->findIdsInAccessUrlTree(array_values(array_unique($ids))));
    }

    /**
     * @param list<int> $ids
     */
    private function updateCategories(Course $course, AccessUrl $url, array $ids): void
    {
        if ([] !== array_diff($ids, $this->categoryIds($course, $url))) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        $existing = [];
        foreach ($course->getCategories() as $category) {
            $existing[] = (int) $category->getId();
            if (!\in_array((int) $category->getId(), $ids, true)) {
                if (!\in_array((int) $category->getId(), $this->portalCategoryIds($url), true)) {
                    throw new AccessDeniedHttpException('Not allowed');
                }
                $course->removeCategory($category);
            }
        }
        foreach (array_diff($ids, $existing) as $id) {
            $category = $this->categories->find($id);
            if (!$category instanceof CourseCategory) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            $course->addCategory($category);
        }
    }

    /**
     * @return list<CourseRelUser>
     */
    private function teacherRelations(Course $course): array
    {
        return array_values($this->em->getRepository(CourseRelUser::class)->findBy(['course' => $course, 'status' => CourseRelUser::TEACHER, 'relationType' => 0]));
    }

    /**
     * @param list<int> $ids
     */
    private function updateTeachers(Course $course, AccessUrl $url, array $ids): void
    {
        $existing = [];
        foreach ($this->teacherRelations($course) as $relation) {
            $userId = (int) $relation->getUser()->getId();
            $existing[] = $userId;
            if (!\in_array($userId, $ids, true)) {
                if (!$this->belongsToUserUrl($relation->getUser(), $url)) {
                    throw new AccessDeniedHttpException('Not allowed');
                }
                $this->em->remove($relation);
            }
        }
        foreach (array_diff($ids, $existing) as $id) {
            $teacher = $this->users->find($id);
            if (!$teacher instanceof User || !$this->eligibleTeacher($teacher, $url)) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            $relation = $this->em->getRepository(CourseRelUser::class)->findOneBy(['course' => $course, 'user' => $teacher, 'relationType' => 0]);
            if ($relation instanceof CourseRelUser) {
                throw new ConflictHttpException('The selected teacher already has a different course relationship.');
            }
            $this->em->persist((new CourseRelUser())->setCourse($course)->setUser($teacher)->setStatus(CourseRelUser::TEACHER)->setRelationType(0));
        }
    }

    /**
     * Two different courses may share a session-level coach subscription.
     * Lock the associated sessions after the course and before reading memberships.
     */
    private function lockCourseSessions(Course $course, ?int $sessionId = null): void
    {
        $query = $this->em->createQueryBuilder()
            ->select('s.id')
            ->from(Session::class, 's')
            ->innerJoin('s.courses', 'sc')
            ->where('sc.course = :course')
            ->setParameter('course', (int) $course->getId())
            ->orderBy('s.id', 'ASC')
        ;
        if (null !== $sessionId) {
            $query->andWhere('s.id = :session')->setParameter('session', $sessionId);
        }
        $query->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getScalarResult();
    }

    /**
     * @return array<int, Session>
     */
    private function editableSessions(Course $course, AccessUrl $url): array
    {
        $sessions = [];
        foreach ($course->getSessions() as $relation) {
            $session = $relation->getSession();
            $portals = $session->getUrls();
            if (1 !== $portals->count()) {
                continue;
            }
            foreach ($portals as $portal) {
                if ($url->getId() === $portal->getUrl()?->getId()) {
                    $sessions[(int) $session->getId()] = $session;
                }
            }
        }

        return $sessions;
    }

    private function allSessionsEditable(Course $course, AccessUrl $url): bool
    {
        return $course->getSessions()->count() === \count($this->editableSessions($course, $url));
    }

    /**
     * @param list<int> $current
     * @param list<int> $target
     */
    private function validateCoachChanges(Course $course, Session $session, AccessUrl $url, array $current, array $target): void
    {
        foreach (array_diff($current, $target) as $id) {
            $user = $this->users->find($id);
            if (!$user instanceof User || !$user->isTeacher() || !$this->belongsToUserUrl($user, $url)) {
                throw new AccessDeniedHttpException('Not allowed');
            }
        }
        foreach (array_diff($target, $current) as $id) {
            $user = $this->users->find($id);
            if (!$user instanceof User || !$user->isTeacher() || !$this->eligibleTeacher($user, $url)) {
                throw new AccessDeniedHttpException('Not allowed');
            }
            // A tutor assignment must never turn an existing learner relation into a coach silently.
            if (!$session->getUserInCourse($user, $course)->isEmpty()) {
                throw new ConflictHttpException('The selected tutor already has a different course relationship in this session.');
            }
        }
    }

    private function addCoach(Course $course, Session $session, int $userId): void
    {
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        // Use the entity operations directly. The old helper clears the entity manager.
        $session->addUserInSession(Session::COURSE_COACH, $user);
        $session->addUserInCourse(Session::COURSE_COACH, $user, $course);
    }

    private function removeCoach(Course $course, Session $session, int $userId): void
    {
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        foreach ($session->getUserInCourse($user, $course, Session::COURSE_COACH) as $relation) {
            $session->getSessionRelCourseRelUsers()->removeElement($relation);
            $this->em->remove($relation);
        }
        // Keep the general course-coach subscription when another course still uses it.
        $other = $this->courseSubscriptions->findBy([
            'session' => $session,
            'user' => $user,
            'status' => Session::COURSE_COACH,
        ]);
        foreach ($other as $relation) {
            if ($relation->getCourse()->getId() !== $course->getId()) {
                return;
            }
        }
        $session->removeUserInSession(Session::COURSE_COACH, $user);
    }

    /**
     * @return array<int, Usergroup>
     */
    private function groups(AccessUrl $url): array
    {
        $groups = [];
        foreach ($this->em->createQueryBuilder()->select('ug')->from(Usergroup::class, 'ug')->innerJoin('ug.urls', 'rel')->where('rel.url = :url')->setParameter('url', (int) $url->getId())->orderBy('ug.title', 'ASC')->getQuery()->getResult() as $group) {
            $groups[(int) $group->getId()] = $group;
        }

        return $groups;
    }

    /**
     * @return list<CatalogueCourseRelAccessUrlRelUsergroup>
     */
    private function catalogueRelations(Course $course, AccessUrl $url): array
    {
        return array_values($this->em->getRepository(CatalogueCourseRelAccessUrlRelUsergroup::class)->findBy(['course' => $course, 'accessUrl' => $url]));
    }

    private function canEditCoaches(): bool
    {
        return 'false' === $this->settings->getSetting('workflows.disabled_edit_session_coaches_course_editing_course', true);
    }

    private function showDuration(): bool
    {
        return 'true' === $this->settings->getSetting('course.show_course_duration', true);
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

    private function eligibleTeacher(User $user, AccessUrl $url): bool
    {
        return 1 === $user->getActive() && User::ANONYMOUS !== $user->getStatus() && [] !== array_intersect(['ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'], $user->getRoles()) && $this->belongsToUserUrl($user, $url);
    }

    /**
     * @return array{id: int, label: string}
     */
    private function teacherOption(User $user): array
    {
        return ['id' => (int) $user->getId(), 'label' => $user->getFullNameWithUsername()];
    }

    /**
     * @return list<int>
     */
    private function ids(mixed $values): array
    {
        if (!\is_array($values) || !array_is_list($values) || \count($values) > 500) {
            throw new InvalidArgumentException('Invalid format');
        }
        $ids = array_values(array_unique(array_map(fn (mixed $id): int => $this->integer($id, 1, 2147483647), $values)));
        sort($ids);

        return $ids;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $value;
    }

    private function boolean(mixed $value): bool
    {
        if (!\is_bool($value)) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $value;
    }

    private function text(mixed $value, int $max): string
    {
        if (!\is_string($value) || mb_strlen($value) > $max || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Invalid format');
        }

        return UserExtraFieldFormService::sanitizePlainText($value);
    }

    private function webUrl(mixed $value, bool $department = false): string
    {
        if (!\is_string($value)) {
            throw new InvalidArgumentException('Invalid format');
        }
        $url = $department ? Course::normalizeDepartmentUrl($value) : trim($value);
        if ('' === $url) {
            return '';
        }
        if ($department && !str_contains($url, ':')) {
            $url = 'http://'.$url;
        }
        if (!preg_match('#^https?://#i', $url) || \strlen($url) > 255 || false === filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid format');
        }

        return $url;
    }

    /**
     * @param array<mixed> $data
     */
    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
