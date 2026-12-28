<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\AbstractCourseMaintenanceController;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\RuntimeLimitsHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Component\CourseCopy\Course as LegacyCourse;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SplObjectStorage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const SORT_STRING;

/** Administrative copy between two session courses, independent of the coach maintenance tool. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/session-course-copy-data', name: 'admin_session_course_copy_')]
final class SessionCourseCopyAdminController extends AbstractCourseMaintenanceController
{
    protected bool $debug = false;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'options', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        $url = $this->scope($request);
        $sessions = [];
        foreach ($this->sessionRepository->getTitlesByUrl((int) $url->getId()) as $row) {
            $session = $this->em->find(Session::class, (int) $row['id']);
            if (!$session instanceof Session || !$this->manageable($session, $url)) {
                continue;
            }
            $category = $session->getCategory();
            $title = $session->getTitle();
            if ($category && $category->getUrl()?->getId() === $url->getId()) {
                $title .= ' ('.$category->getTitle().')';
            }
            $sessions[] = ['id' => (int) $session->getId(), 'title' => $title, 'canReceive' => 1 === $session->getUrls()->count()];
        }

        return $this->reply(['sessions' => $sessions]);
    }

    #[Route('/courses/{id}', name: 'courses', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function courses(int $id, Request $request): JsonResponse
    {
        $url = $this->scope($request);
        $session = $this->session($id, $url);
        $courses = [];
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            if ($this->inPortal($course->getUrls(), $url)) {
                $courses[] = ['id' => (int) $course->getId(), 'title' => $course->getTitle(), 'code' => $course->getVisualCode() ?: $course->getCode()];
            }
        }
        usort($courses, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']) ?: $a['id'] <=> $b['id']);

        return $this->reply(['courses' => $courses]);
    }

    #[Route('/preview', name: 'preview', methods: ['POST'], priority: 10)]
    public function preview(Request $request): JsonResponse
    {
        $url = $this->scope($request);

        try {
            $payload = $this->payload($request);
            [$origin, $source, $destination, $target] = $this->pair($payload, $url);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }

        try {
            RuntimeLimitsHelper::raiseFor(1800, '256M');
            $builder = $this->buildSource($origin, $source, $payload['onlySession']);
            $course = $builder->course;

            return $this->reply([
                'tree' => $this->selectionTree($course),
                'hasDestinationGradebook' => $this->hasGradebook($destination, $target),
            ]);
        } catch (Throwable $e) {
            $this->logger->error('Administrative session course copy preview failed.', ['exception' => $e]);

            return $this->reply(['error' => 'Unable to load source resources.'], 500);
        }
    }

    #[Route('/execute', name: 'execute', methods: ['POST'], priority: 10)]
    public function execute(Request $request): JsonResponse
    {
        $url = $this->scope($request);

        try {
            $payload = $this->payload($request);
            [$origin, $source, $destination, $target] = $this->pair($payload, $url);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }
        // Share the existing session-enrollment locks so concurrent administrative edits cannot
        // change either session's membership while copying. The old coach tool is independent.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams());
        $keys = array_map(static fn (int $id): string => hash('sha256', 'chamilo:session-enrollment:'.$database.':'.$id), [(int) $origin->getId(), (int) $destination->getId()]);
        sort($keys, SORT_STRING);
        $locks = [];
        $writeStarted = false;

        try {
            foreach ($keys as $key) {
                $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
                if (!($mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire())) {
                    return $this->reply(['error' => 'Another session operation is in progress. Please try again later.'], 409);
                }
                $locks[$key] = $lock;
            }
            // Reload the four entities and check authorization after acquiring the locks.
            $this->em->refresh($origin);
            $this->em->refresh($destination);
            $this->em->refresh($source);
            $this->em->refresh($target);
            [$origin, $source, $destination, $target] = $this->pair($payload, $url);
            RuntimeLimitsHelper::raiseFor(1800, '256M');
            $builder = $this->buildSource($origin, $source, $payload['onlySession']);
            $course = $builder->course;
            if ('select_items' === $payload['mode']) {
                $selection = $this->validateSelection($course, $payload['resources']);
                $this->selectResources($course, $selection);
                // Include documents referenced by the selected content, not by every resource in the source.
                $builder->documentsAddedInText = [];
                $this->collectDocumentReferences($builder, $course->resources, new SplObjectStorage());
                $builder->restoreDocumentsFromList($source, $origin);
            }
            if (!$course->has_resources() || !array_filter($course->resources)) {
                return $this->reply(['error' => 'Source course has no resources.'], 422);
            }
            if ($course->has_resources(RESOURCE_GRADEBOOK) && $this->hasGradebook($destination, $target) && !$payload['replaceGradebook']) {
                return $this->reply(['error' => 'Confirm replacement of destination assessments before copying.'], 409);
            }
            $restorer = new CourseRestorer($course);
            $restorer->isCopy = true;
            $restorer->set_file_option(FILE_RENAME);
            $restorer->setDebug(false);
            $writeStarted = true;
            // Do not enable respect_base_content: that option can create base-course links.
            $restorer->setDirectCopy();
            $result = $restorer->restore($target->getCode(), (int) $destination->getId());
            $failedTools = $restorer->getFailedTools();
            if (false === $result || $failedTools || $restorer->isScormImportDisabled()) {
                return $this->reply([
                    'error' => 'Copy may be incomplete. Check the destination before retrying.',
                    'partial' => true,
                    'failedTools' => $failedTools,
                    'scormDisabled' => $restorer->isScormImportDisabled(),
                ], 500);
            }

            return $this->reply(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            if (!$writeStarted) {
                return $this->reply(['error' => $e->getMessage()], 422);
            }
            $this->logger->error('Administrative session course copy failed after restore started.', ['exception' => $e]);

            return $this->reply(['error' => 'Copy may be incomplete. Check the destination before retrying.', 'partial' => true], 500);
        } catch (AccessDeniedException $e) {
            if (!$writeStarted) {
                throw $e;
            }
            $this->logger->error('Administrative session course copy failed during restore.', ['exception' => $e]);

            return $this->reply(['error' => 'Copy may be incomplete. Check the destination before retrying.', 'partial' => true], 500);
        } catch (Throwable $e) {
            $this->logger->error('Administrative session course copy failed.', ['exception' => $e, 'writeStarted' => $writeStarted]);

            return $this->reply(['error' => $writeStarted ? 'Copy may be incomplete. Check the destination before retrying.' : 'Unable to load source resources.', 'partial' => $writeStarted], 500);
        } finally {
            foreach (array_reverse($locks, true) as $key => $lock) {
                if ($mysql) {
                    $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                } else {
                    $lock->release();
                }
            }
        }
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        // The legacy entrypoint calls api_protect_admin_script() without allowSessionAdmins.
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()
        ) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function inPortal(iterable $relations, AccessUrl $url): bool
    {
        foreach ($relations as $relation) {
            if ($relation->getUrl()?->getId() === $url->getId()) {
                return true;
            }
        }

        return false;
    }

    private function manageable(Session $session, AccessUrl $url): bool
    {
        return $this->inPortal($session->getUrls(), $url) && $this->sessionAccessHelper->canManageId((int) $session->getId());
    }

    private function session(int $id, AccessUrl $url): Session
    {
        $session = $this->em->find(Session::class, $id);
        if (!$session instanceof Session || !$this->manageable($session, $url)) {
            throw $this->createAccessDeniedException();
        }

        return $session;
    }

    private function sessionCourse(Session $session, int $id, AccessUrl $url): Course
    {
        $course = $this->em->find(Course::class, $id);
        if (!$course instanceof Course || !$this->inPortal($course->getUrls(), $url) || !$session->hasCourse($course)) {
            throw $this->createAccessDeniedException();
        }

        return $course;
    }

    /**
     * @return array{Session, Course, Session, Course}
     */
    private function pair(array $payload, AccessUrl $url): array
    {
        $origin = $this->session($payload['originSessionId'], $url);
        $destination = $this->session($payload['destinationSessionId'], $url);
        if ($origin->getId() === $destination->getId()) {
            throw new InvalidArgumentException('Please select a different destination');
        }
        if (1 !== $destination->getUrls()->count()) {
            throw $this->createAccessDeniedException();
        }

        return [$origin, $this->sessionCourse($origin, $payload['originCourseId'], $url), $destination, $this->sessionCourse($destination, $payload['destinationCourseId'], $url)];
    }

    private function payload(Request $request): array
    {
        $content = $request->getContent();
        $data = \strlen($content) <= 1048576 ? json_decode($content, true) : null;
        if (!\is_array($data)) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        foreach (['originSessionId', 'originCourseId', 'destinationSessionId', 'destinationCourseId'] as $key) {
            if (!\is_int($data[$key] ?? null) || $data[$key] <= 0) {
                throw new InvalidArgumentException('Invalid selection.');
            }
        }
        foreach (['onlySession', 'replaceGradebook'] as $key) {
            if (!\is_bool($data[$key] ?? false)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $data[$key] ??= false;
        }
        $data['mode'] ??= 'full_copy';
        $data['resources'] ??= [];
        if (!\in_array($data['mode'], ['full_copy', 'select_items'], true) || !\is_array($data['resources']) || ('full_copy' === $data['mode'] && $data['resources'])) {
            throw new InvalidArgumentException('Invalid selection.');
        }

        return $data;
    }

    private function buildSource(Session $session, Course $course, bool $onlySession): CourseBuilder
    {
        $info = api_get_course_info($course->getCode());
        // CourseBuilder recognizes constructor-provided info by official_code.
        $info['official_code'] = ($info['official_code'] ?? '') ?: $course->getCode();
        $builder = new CourseBuilder('partial', $info);
        $builder->build((int) $session->getId(), $course->getCode(), !$onlySession);
        // The existing builder falls back to a base homepage introduction if the session has none.
        // That fallback contradicts the explicit session-only option in this administrative tool.
        if ($onlySession && $builder->course->has_resources(RESOURCE_TOOL_INTRO)) {
            $count = $this->em->createQueryBuilder()->select('COUNT(ti.iid)')->from(CToolIntro::class, 'ti')
                ->innerJoin('ti.courseTool', 'ct')->where('ct.course = :course')->andWhere('ct.session = :session')->andWhere('ct.title = :title')
                ->setParameter('course', (int) $course->getId())->setParameter('session', (int) $session->getId())->setParameter('title', 'course_homepage')->getQuery()->getSingleScalarResult()
            ;
            if (!(int) $count) {
                unset($builder->course->resources[RESOURCE_TOOL_INTRO]);
            }
        }

        return $builder;
    }

    private function hasGradebook(Session $session, Course $course): bool
    {
        return $this->em->getRepository(GradebookCategory::class)->count(['session' => $session, 'course' => $course]) > 0;
    }

    private function selectionTree(LegacyCourse $course): array
    {
        $tree = $this->buildResourceTreeForVue($course);
        // ResourceSelector builds the folder hierarchy from flat document paths. Feed it the actual
        // paths and IDs rather than a nested tree that its normalizer would flatten again.
        $tree = array_values(array_filter($tree, static fn (array $group): bool => 'document' !== $group['type']));
        $documents = [];
        foreach ($course->resources[RESOURCE_DOCUMENT] ?? [] as $id => $document) {
            $documents[] = ['id' => $id, 'type' => 'document', 'label' => (string) $document->title, 'selectable' => true, 'extra' => ['path' => 'document/'.preg_replace('~^(?:/?document/)+~i', '', $document->path), 'filetype' => $document->filetype]];
        }
        if ($documents) {
            array_unshift($tree, ['type' => 'document', 'title' => $this->translator->trans('Documents'), 'items' => $documents]);
        }
        // Virtual categories are UI groupings, not copyable resources.
        $sanitize = static function (array &$nodes) use (&$sanitize): void {
            foreach ($nodes as &$node) {
                if (!empty($node['_virtual']) || 'link_category' === ($node['type'] ?? '')) {
                    $node['selectable'] = false;
                }
                foreach (['items', 'children'] as $key) {
                    if (isset($node[$key]) && \is_array($node[$key])) {
                        $sanitize($node[$key]);
                    }
                }
            }
        };
        $sanitize($tree);

        return $tree;
    }

    private function validateSelection(LegacyCourse $course, array $raw): array
    {
        $available = [];
        $walk = static function (array $nodes, string $parent = '') use (&$walk, &$available): void {
            foreach ($nodes as $node) {
                $type = $node['type'] ?? $parent;
                if (isset($node['id']) && false !== ($node['selectable'] ?? true)) {
                    $available[$type][$node['id']] = true;
                }
                $walk($node['children'] ?? $node['items'] ?? [], $type);
            }
        };
        $walk($this->selectionTree($course));
        $selected = [];
        foreach ($raw as $type => $items) {
            if (!\is_string($type) || !\is_array($items)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            foreach ($items as $id => $value) {
                if (!\in_array($value, [1, true], true) || !isset($available[$type][$id])) {
                    throw new InvalidArgumentException('The resource selection has changed. Please select resources again.');
                }
                $selected[$type][$id] = true;
            }
        }
        if (!$selected) {
            throw new InvalidArgumentException('Please select at least one resource.');
        }

        return $selected;
    }

    private function selectResources(LegacyCourse $course, array $selected): void
    {
        $all = $course->resources;
        // LP dependencies must be present before restoring linked content. Never inject the entire
        // unfiltered snapshot into CourseRestorer: its fallback would copy unselected tools.
        foreach (array_intersect_key($all[RESOURCE_LEARNPATH] ?? [], $selected['learnpath'] ?? []) as $lp) {
            $data = $this->objectEntity($lp);
            $category = (int) ($data->category_id ?? 0);
            if (isset($all[RESOURCE_LEARNPATH_CATEGORY][$category])) {
                $selected['learnpath_category'][$category] = true;
            }
            foreach ($data->linked_resources ?? $lp->linked_resources ?? [] as $type => $ids) {
                $type = 'assignment' === $type ? 'work' : $type;
                $bucket = $this->findBucket($all, $type);
                foreach ($ids as $id) {
                    if (isset($bucket[$id])) {
                        $selected[$type][$id] = true;
                        if ('forum' === $type) {
                            foreach ($all[RESOURCE_FORUMTOPIC] ?? [] as $topicId => $topic) {
                                if ((int) ($this->objectEntity($topic)->forum_id ?? 0) === (int) $id) {
                                    $selected['forum_topic'][$topicId] = true;
                                }
                            }
                        }
                    }
                }
            }
        }
        // Preserve the exact selected forum topics. The generic maintenance filter expands any
        // selected forum to all topics and returns early, dropping other dependency handling.
        $forumSelection = $selected['forum'] ?? [];
        $topicSelection = $selected['forum_topic'] ?? [];
        $categorySelection = $selected['forum_category'] ?? [];
        foreach (array_intersect_key($all[RESOURCE_FORUMTOPIC] ?? [], $topicSelection) as $topic) {
            $forumSelection[(int) ($this->objectEntity($topic)->forum_id ?? 0)] = true;
        }
        foreach (array_intersect_key($all[RESOURCE_FORUM] ?? [], $forumSelection) as $forum) {
            $categorySelection[(int) ($this->objectEntity($forum)->forum_category ?? 0)] = true;
        }
        unset($selected['forum'], $selected['forum_topic'], $selected['forum_category']);
        $this->filterLegacyCourseBySelection($course, $selected);
        foreach ([RESOURCE_FORUM => $forumSelection, RESOURCE_FORUMCATEGORY => $categorySelection, RESOURCE_FORUMTOPIC => $topicSelection] as $type => $ids) {
            $items = array_intersect_key($all[$type] ?? [], $ids);
            if ($items) {
                $course->resources[$type] = $items;
            }
        }
        foreach ($all[RESOURCE_FORUMPOST] ?? [] as $id => $post) {
            if (isset($topicSelection[(int) ($this->objectEntity($post)->thread_id ?? 0)])) {
                $course->resources[RESOURCE_FORUMPOST][$id] = $post;
            }
        }
        foreach ($all[RESOURCE_SCORM] ?? [] as $id => $scorm) {
            if (isset($selected['learnpath'][(int) ($this->objectEntity($scorm)->source_lp_id ?? 0)])) {
                $course->resources[RESOURCE_SCORM][$id] = $scorm;
            }
        }
    }

    private function collectDocumentReferences(CourseBuilder $builder, mixed $value, SplObjectStorage $seen): void
    {
        if (\is_object($value)) {
            if ($seen->contains($value)) {
                return;
            }
            $seen->attach($value);
            $value = get_object_vars($value);
        }
        if (\is_array($value)) {
            foreach ($value as $item) {
                $this->collectDocumentReferences($builder, $item, $seen);
            }
        } elseif (\is_string($value) && str_contains($value, '<')) {
            $builder->findAndSetDocumentsInText($value);
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        $response = $this->json($data, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
