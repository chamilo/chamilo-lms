<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathRuntime;
use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\LpAdvancedAccessHelper;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Helpers\SafeHttpClientHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\HotPotatoes\HotPotatoesArchiveService;
use Chamilo\CoreBundle\Service\HotPotatoes\HotPotatoesEntrypoints;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAccessChecker;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAssignmentResolver;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathFinalItemManager;
use Chamilo\CoreBundle\Service\LearningPath\ScormRuntimeManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CToolbox;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PHP_URL_SCHEME;

/** @implements ProviderInterface<LearningPathRuntime> */
final readonly class LearningPathRuntimeProvider implements ProviderInterface
{
    use LearningPathStateHelperTrait;

    private const array AUDIO_EXTENSIONS = ['aac', 'm4a', 'mp3', 'ogg', 'wav', 'webm'];
    private const array VIDEO_EXTENSIONS = ['avi', 'm4v', 'mov', 'mp4', 'ogv', 'webm'];
    private const array COMPLETED_STATUSES = ['completed', 'passed', 'succeeded', 'browsed', 'failed'];
    private const array ONLYOFFICE_SUPPORTED_EXTENSIONS = [
        'doc',
        'docx',
        'odt',
        'rtf',
        'txt',
        'xls',
        'xlsx',
        'ods',
        'csv',
        'ppt',
        'pptx',
        'odp',
        'pdf',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
        private Security $security,
        private SettingsManager $settingsManager,
        private SettingsCourseManager $settingsCourseManager,
        private LpAdvancedAccessHelper $advancedAccessHelper,
        private PluginHelper $pluginHelper,
        private ResourceNodeRepository $resourceNodeRepository,
        private LearningPathAccessChecker $accessChecker,
        private LearningPathFinalItemManager $finalItemManager,
        private ScormRuntimeManager $scormRuntimeManager,
        private LearningPathRuntimeProgressManager $progressManager,
        private CLpRepository $lpRepository,
        private CLpItemRepository $lpItemRepository,
        private CidReqHelper $cidReqHelper,
        private StudentViewHelper $studentViewHelper,
        private LearningPathAssignmentResolver $assignmentResolver,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LearningPathRuntime
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof Request) {
            throw new BadRequestHttpException('Request is missing.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $group = $this->getContextGroup($this->entityManager, $this->cidReqHelper, $course);
        $lp = $this->getLearningPath((int) ($uriVariables['lpId'] ?? 0));
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }

        $canEdit = $this->canManageLearningPaths($this->security);
        $canManage = $canEdit && !$this->studentViewHelper->isActive();
        $requestedStudentView = strtolower(trim((string) $request->query->get('isStudentView', 'true')));
        $toolboxTeacherPreview = $canEdit
            && \in_array($requestedStudentView, ['0', 'false', 'no', 'off'], true)
            && CLp::SCORM_TYPE === $lp->getLpType()
            && 'toolbox' === strtolower(trim((string) $lp->getContentMaker()));
        $this->assertRuntimeAccess($lp, $course, $session, $group, $user, $canEdit);

        $items = $this->getLearningPathItems($lp);
        $latestView = $toolboxTeacherPreview
            ? null
            : $this->findLatestView($lp, $course, $session, $user);
        $itemViewRows = $this->getItemViewRows($latestView);
        $itemViews = $this->indexLatestItemViews($itemViewRows);
        $itemsById = [];
        $childrenCountByParent = [];
        foreach ($items as $item) {
            $itemId = (int) $item->getIid();
            $itemsById[$itemId] = $item;
            $parent = $item->getParent();
            $parentId = $parent instanceof CLpItem && 'root' !== $parent->getItemType()
                ? (int) $parent->getIid()
                : 0;
            $childrenCountByParent[$parentId] = ($childrenCountByParent[$parentId] ?? 0) + 1;
        }

        $bypassPrerequisites = $canEdit && $this->isTruthySetting(
            $this->settingsManager->getSetting('lp.allow_teachers_to_access_blocked_lp_by_prerequisite', true),
        );
        $totalTime = $this->calculateTotalTime($itemViewRows, $latestView);
        $minimumTime = $this->minimumTimeEnabled() ? max(0, $lp->getAccumulateWorkTime() * 60) : 0;
        $minimumTimeReached = 0 === $minimumTime || $totalTime >= $minimumTime;
        $completedItemIds = $this->getCompletedItemIds($itemViews);
        $nonFinalContentIds = [];
        foreach ($items as $item) {
            if (!\in_array($item->getItemType(), ['dir', 'final_item'], true)) {
                $nonFinalContentIds[] = (int) $item->getIid();
            }
        }
        $allNonFinalItemsCompleted = [] === array_diff($nonFinalContentIds, $completedItemIds);

        $rows = [];
        $contentIds = [];
        $availableContentIds = [];
        $availabilityById = [];
        foreach ($items as $item) {
            $itemId = (int) $item->getIid();
            $itemType = trim($item->getItemType());
            $available = 'dir' === $itemType || $this->isItemAvailable(
                $item,
                $itemsById,
                $itemViews,
                $bypassPrerequisites,
            );
            if ('final_item' === $itemType && !$bypassPrerequisites) {
                $available = $available && $allNonFinalItemsCompleted && $minimumTimeReached;
            }
            $itemView = $itemViews[$itemId] ?? null;
            $status = $itemView instanceof CLpItemView ? trim($itemView->getStatus()) : 'not attempted';
            $parent = $item->getParent();
            $parentId = $parent instanceof CLpItem && 'root' !== $parent->getItemType()
                ? (int) $parent->getIid()
                : 0;

            if ('dir' !== $itemType) {
                $contentIds[] = $itemId;
                $availabilityById[$itemId] = $available;
                if ($available) {
                    $availableContentIds[] = $itemId;
                }
            }

            $rows[] = [
                'id' => $itemId,
                'title' => $this->plainTitle($item->getTitle()),
                'itemType' => $itemType,
                'parentId' => $parentId,
                'level' => $this->getItemDepth($item),
                'displayOrder' => (int) $item->getDisplayOrder(),
                'status' => '' !== $status ? $status : 'not attempted',
                'score' => $itemView instanceof CLpItemView ? (float) $itemView->getScore() : 0.0,
                'available' => $available,
                'isSection' => 'dir' === $itemType,
                'hasChildren' => ($childrenCountByParent[$itemId] ?? 0) > 0,
                'hasPrerequisite' => '' !== trim((string) $item->getPrerequisite()),
            ];
        }

        $totalItems = \count($contentIds);
        $completedItems = \count(array_intersect($contentIds, $completedItemIds));
        $progress = $this->progressManager->calculateProgress($lp, $items, $itemViews);
        $requestedItemId = (int) ($context['runtime_item_id'] ?? 0);
        if ($requestedItemId <= 0) {
            $requestedItemId = $request->query->getInt('itemId');
        }
        if ($requestedItemId <= 0) {
            $requestedItemId = $request->query->getInt('item_id');
        }

        $currentItemId = $this->resolveCurrentItemId(
            $requestedItemId,
            $latestView,
            $itemsById,
            $availableContentIds,
            $itemViews,
            $bypassPrerequisites,
        );
        $currentItem = $itemsById[$currentItemId] ?? null;
        $currentRuntimeType = '';
        if ($currentItem instanceof CLpItem) {
            $currentRuntimeType = $this->resolveRuntimeItemType($currentItem, $course, $session, $group);
            if ($currentRuntimeType !== strtolower(trim($currentItem->getItemType()))) {
                foreach ($rows as $rowIndex => $row) {
                    if ((int) $row['id'] === $currentItemId) {
                        $rows[$rowIndex]['itemType'] = $currentRuntimeType;

                        break;
                    }
                }
            }
        }

        $runtime = new LearningPathRuntime();
        $runtime->lpId = (int) $lp->getIid();
        $runtime->title = $this->plainTitle($lp->getTitle());
        $runtime->lpType = $lp->getLpType();
        $runtime->isCStudioContent = CLp::SCORM_TYPE === $lp->getLpType()
            && str_starts_with(strtolower($lp->getPath()), 'teachcs-');
        $runtime->isToolboxContent = CLp::SCORM_TYPE === $lp->getLpType()
            && 'toolbox' === strtolower(trim((string) $lp->getContentMaker()));
        $runtime->isToolboxPreview = $toolboxTeacherPreview;
        $displaySettings = $this->getDisplaySettings();
        $runtime->runtimeSupported = \in_array($lp->getLpType(), [CLp::LP_TYPE, CLp::SCORM_TYPE], true);
        $runtime->canManage = $canManage;
        $runtime->canEdit = $canEdit;
        $runtime->previewImageUrl = $lp->getResourceNode()?->hasResourceFile()
            ? $this->lpRepository->getResourceFileUrl($lp)
            : '/main/img/icons/128/unknown.png';
        $runtime->author = $this->plainTitle((string) $lp->getAuthor());
        $runtime->hideToc = $runtime->isToolboxContent || $lp->getHideTocFrame();
        $runtime->displayMode = $lp->getDefaultViewMod();
        $runtime->returnLink = (int) $this->settingsCourseManager->getCourseSettingValue('lp_return_link');
        $runtime->homeUrl = $runtime->isToolboxContent
            ? $this->buildToolboxListUrl($course, $session, $group, $request)
            : ($runtime->isCStudioContent
                ? $this->buildListUrl($course, $session, $group, $request)
                : $this->buildReturnUrl(
                    $runtime->returnLink,
                    $course,
                    $session,
                    $group,
                    $request,
                ));
        if ($runtime->isCStudioContent || $runtime->isToolboxContent) {
            $runtime->returnLink = 1;
        }
        $runtime->showHome = $runtime->isToolboxContent || $this->isTruthySetting(
            $this->settingsManager->getSetting('lp.allow_lp_return_link', true),
        );
        $runtime->reportingUrl = $this->buildReportingUrl($lp, $course, $session, $group, $request, $user);
        $runtime->showReporting = $canEdit
            && $this->displaySettingEnabled($displaySettings, 'show_reporting_icon', true);
        $runtime->showToolbarByDefault = $this->displaySettingEnabled(
            $displaySettings,
            'show_toolbar_by_default',
        );
        $runtime->navigationInTheMiddle = $this->displaySettingEnabled(
            $displaySettings,
            'navigation_in_the_middle',
        );
        $runtime->hideArrowNavigation = $runtime->isCStudioContent || $runtime->isToolboxContent || $this->displaySettingEnabled(
            $displaySettings,
            'hide_lp_arrow_navigation',
        );
        $runtime->menuLocation = $this->getMenuLocation();
        $runtime->accordionToc = $this->isTruthySetting(
            $this->settingsManager->getSetting('lp.lp_view_accordion', true),
        );
        $runtime->progress = max(0, min(100, $progress));
        $runtime->completedItems = $completedItems;
        $runtime->totalItems = $totalItems;
        $runtime->totalTime = $totalTime;
        $runtime->attemptMode = $this->getAttemptMode($lp);
        $runtime->currentAttempt = max(0, (int) ($latestView?->getViewCount() ?? 0));
        $runtime->currentItemAttempt = max(0, (int) (($itemViews[$currentItemId] ?? null)?->getViewCount() ?? 0));
        $runtime->maxAttempts = max(0, $lp->getMaxAttempts());
        $runtime->canRestart = !$canManage
            && $latestView instanceof CLpView
            && (0 === $runtime->maxAttempts || $runtime->currentAttempt < $runtime->maxAttempts);
        $runtime->minimumTime = $minimumTime;
        $runtime->minimumTimeReached = $minimumTimeReached;
        $runtime->currentItemId = $currentItemId;
        [$runtime->previousItemId, $runtime->nextItemId] = $this->getAdjacentItemIds(
            $currentItemId,
            $contentIds,
            $availabilityById,
        );
        $isFinalItem = $currentItem instanceof CLpItem
            && 'final_item' === strtolower(trim($currentItem->getItemType()));
        $runtime->finalItem = $runtime->runtimeSupported && $isFinalItem
            ? $this->finalItemManager->buildRuntimeData(
                $lp,
                $currentItem,
                $course,
                $session,
                $group,
                $user,
                $canEdit,
                $request,
            )
            : [];
        $runtime->contentUrl = $runtime->runtimeSupported
            && $currentItem instanceof CLpItem
            && !$isFinalItem
                ? $this->buildItemUrl(
                    $currentItem,
                    $itemViews[$currentItemId] ?? null,
                    $course,
                    $session,
                    $group,
                    $request,
                    $canManage,
                )
                : '';
        $currentView = $itemViews[$currentItemId] ?? null;
        if (!$canEdit
            && CLp::LP_TYPE === $runtime->lpType
            && 'video' === $currentRuntimeType
            && '' !== $runtime->contentUrl
            && $currentView instanceof CLpItemView
            && null !== ($position = $currentView->getVideoResumePosition())
        ) {
            $runtime->videoResumeItemViewId = (int) $currentView->getIid();
            $runtime->videoResumePosition = $position;
        }
        if ($currentItem instanceof CLpItem
            && 'link' === strtolower(trim($currentItem->getItemType()))
            && '' !== $runtime->contentUrl
        ) {
            $resourceId = ctype_digit((string) $currentItem->getPath()) ? (int) $currentItem->getPath() : 0;
            $link = $resourceId > 0
                ? $this->findContextResource(CLink::class, $resourceId, $course, $session, $group)
                : null;

            if ($link instanceof CLink && null === $this->parseExternalVideoUrl((string) $link->getUrl())) {
                $runtime->externalLinkOpenUrl = $runtime->contentUrl;
                $runtime->externalLinkRequiresNewTab = !$this->canEmbedExternalLink(
                    (string) $link->getUrl(),
                    $request,
                );
            }
        }
        [$runtime->audioUrl, $runtime->audioTitle] = $currentItem instanceof CLpItem
            ? $this->buildItemAudio($currentItem, $course, $session, $group, $request)
            : ['', ''];
        $runtime->audioAutoplay = '' !== $runtime->audioUrl
            && 'readout_text' !== strtolower(trim((string) $currentItem?->getItemType()));
        $runtime->scorm = $currentItem instanceof CLpItem
            ? $this->scormRuntimeManager->buildRuntimeConfiguration(
                $lp,
                $currentItem,
                $itemViews[$currentItemId] ?? null,
                $user,
            )
            : [];
        if (isset($runtime->scorm['debug'])) {
            $runtime->scorm['debug'] = true === $runtime->scorm['debug'] && $canEdit;
        }
        $currentItemIsToolbox = $currentItem instanceof CLpItem
            && 'toolbox' === strtolower(trim($currentItem->getItemType()));
        if (($runtime->isToolboxContent || $currentItemIsToolbox)
            && '' !== $runtime->contentUrl
            && true === ($runtime->scorm['enabled'] ?? false)
        ) {
            $encodedState = base64_encode((string) json_encode(
                $runtime->scorm['values'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
            $runtime->contentUrl .= '#chamilo_scorm_state='.rawurlencode($encodedState);
        }
        $runtime->listUrl = $this->buildListUrl($course, $session, $group, $request);
        [$runtime->nextLearningPathUrl, $runtime->nextLearningPathTitle] = $this->buildNextLearningPathInfo(
            $lp,
            $course,
            $session,
            $group,
            $request,
            $user,
            $canEdit,
        );
        $runtime->legacyFallbackUrl = CLp::AICC_TYPE === $lp->getLpType()
            ? $this->buildLegacyFallbackUrl($lp, $course, $session, $group, $request)
            : '';
        $runtime->items = $rows;

        return $runtime;
    }

    private function getLearningPath(int $lpId): CLp
    {
        if ($lpId <= 0) {
            throw new BadRequestHttpException('Invalid learning path identifier.');
        }

        $lp = $this->lpRepository->find($lpId);
        if (!$lp instanceof CLp) {
            throw new NotFoundHttpException('Learning path not found.');
        }

        return $lp;
    }

    private function assertRuntimeAccess(
        CLp $lp,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        User $user,
        bool $canManage,
    ): void {
        $denialReason = $this->accessChecker->getLearningPathAccessDenialReason(
            $lp,
            $course,
            $session,
            $group,
            $user,
            canManage: $canManage,
        );

        if (null !== $denialReason) {
            throw new AccessDeniedHttpException($denialReason);
        }
    }

    /**
     * @return array<int, CLpItem>
     */
    private function getLearningPathItems(CLp $lp): array
    {
        /** @var array<int, CLpItem> $items */
        $items = $this->lpItemRepository->createQueryBuilder('item')
            ->andWhere('item.lp = :lpId')
            ->andWhere('item.itemType != :rootType')
            ->setParameter('lpId', (int) $lp->getIid(), Types::INTEGER)
            ->setParameter('rootType', 'root', Types::STRING)
            ->orderBy('item.displayOrder', 'ASC')
            ->addOrderBy('item.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return $this->sortItemsDepthFirst($items);
    }

    /**
     * @param array<int, CLpItem> $items
     *
     * @return array<int, CLpItem>
     */
    private function sortItemsDepthFirst(array $items): array
    {
        $childrenByParent = [];
        foreach ($items as $item) {
            $parent = $item->getParent();
            $parentId = $parent instanceof CLpItem && 'root' !== $parent->getItemType()
                ? (int) $parent->getIid()
                : 0;
            $childrenByParent[$parentId][] = $item;
        }

        foreach ($childrenByParent as &$siblings) {
            usort(
                $siblings,
                static fn (CLpItem $left, CLpItem $right): int => [
                    (int) $left->getDisplayOrder(),
                    (int) $left->getIid(),
                ] <=> [
                    (int) $right->getDisplayOrder(),
                    (int) $right->getIid(),
                ],
            );
        }
        unset($siblings);

        $ordered = [];
        $visited = [];
        $appendChildren = function (int $parentId) use (&$appendChildren, &$childrenByParent, &$ordered, &$visited): void {
            foreach ($childrenByParent[$parentId] ?? [] as $item) {
                $itemId = (int) $item->getIid();
                if (isset($visited[$itemId])) {
                    continue;
                }

                $visited[$itemId] = true;
                $ordered[] = $item;
                $appendChildren($itemId);
            }
        };

        $appendChildren(0);
        foreach ($items as $item) {
            $itemId = (int) $item->getIid();
            if (isset($visited[$itemId])) {
                continue;
            }

            $visited[$itemId] = true;
            $ordered[] = $item;
            $appendChildren($itemId);
        }

        return $ordered;
    }

    private function getItemDepth(CLpItem $item): int
    {
        $depth = 0;
        $parent = $item->getParent();
        $visited = [];
        while ($parent instanceof CLpItem && 'root' !== $parent->getItemType()) {
            $parentId = (int) $parent->getIid();
            if (isset($visited[$parentId])) {
                break;
            }

            $visited[$parentId] = true;
            ++$depth;
            $parent = $parent->getParent();
        }

        return min($depth, 5);
    }

    private function findLatestView(CLp $lp, Course $course, ?Session $session, User $user): ?CLpView
    {
        /** @var CLpView|null $view */
        return $this->entityManager->getRepository(CLpView::class)->findOneBy(
            [
                'lp' => $lp,
                'course' => $course,
                'session' => $session,
                'user' => $user,
            ],
            [
                'viewCount' => 'DESC',
                'iid' => 'DESC',
            ],
        );
    }

    /**
     * @return array<int, CLpItemView>
     */
    private function getItemViewRows(?CLpView $view): array
    {
        if (!$view instanceof CLpView) {
            return [];
        }

        /** @var array<int, CLpItemView> $rows */
        return $this->entityManager->getRepository(CLpItemView::class)->findBy(
            ['view' => $view],
            ['viewCount' => 'DESC', 'iid' => 'DESC'],
        );
    }

    /**
     * @param array<int, CLpItemView> $rows
     *
     * @return array<int, CLpItemView>
     */
    private function indexLatestItemViews(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->getItem()->getIid();
            if (!isset($result[$itemId])) {
                $result[$itemId] = $row;
            }
        }

        return $result;
    }

    /**
     * @param array<int, CLpItemView> $rows
     */
    private function calculateTotalTime(array $rows, ?CLpView $view): int
    {
        $total = 0;
        $latestByItem = $this->indexLatestItemViews($rows);
        foreach ($rows as $row) {
            $total += max(0, (int) $row->getTotalTime());
        }

        $lastItemId = (int) ($view?->getLastItem() ?? 0);
        $currentView = $latestByItem[$lastItemId] ?? null;
        if ($currentView instanceof CLpItemView && $currentView->getStartTime() > 0) {
            $currentItem = $currentView->getItem();
            $scormTracksItsOwnTime = CLp::SCORM_TYPE === $currentItem->getLp()->getLpType()
                && 'sco' === strtolower(trim($currentItem->getItemType()));
            if (!$scormTracksItsOwnTime) {
                $elapsed = time() - (int) $currentView->getStartTime();
                if ($elapsed > 0 && $elapsed <= 3600) {
                    $total += $elapsed;
                }
            }
        }

        return $total;
    }

    /**
     * @param array<int, CLpItemView> $itemViews
     *
     * @return array<int, int>
     */
    private function getCompletedItemIds(array $itemViews): array
    {
        $ids = [];
        foreach ($itemViews as $itemId => $itemView) {
            $status = strtolower(trim($itemView->getStatus()));
            if (\in_array($status, self::COMPLETED_STATUSES, true)) {
                $ids[] = (int) $itemId;
            }
        }

        return $ids;
    }

    private function minimumTimeEnabled(): bool
    {
        return $this->isTruthySetting($this->settingsManager->getSetting('lp.lp_minimum_time', true));
    }

    /**
     * @param array<int, CLpItem>     $itemsById
     * @param array<int, CLpItemView> $itemViews
     */
    private function isItemAvailable(
        CLpItem $item,
        array $itemsById,
        array $itemViews,
        bool $bypassPrerequisites,
    ): bool {
        if ($bypassPrerequisites) {
            return true;
        }

        $prerequisite = trim((string) $item->getPrerequisite());
        if ('' === $prerequisite || '0' === $prerequisite || '_true_' === $prerequisite) {
            return true;
        }

        if ('_false_' === $prerequisite) {
            return false;
        }

        $prerequisiteId = $this->resolvePrerequisiteItemId($prerequisite, $itemsById);
        if ($prerequisiteId <= 0) {
            return false;
        }
        $prerequisiteItem = $itemsById[$prerequisiteId] ?? null;
        $prerequisiteView = $itemViews[$prerequisiteId] ?? null;
        if (!$prerequisiteItem instanceof CLpItem || !$prerequisiteView instanceof CLpItemView) {
            return false;
        }

        $status = strtolower(trim($prerequisiteView->getStatus()));
        if (!\in_array($status, self::COMPLETED_STATUSES, true)) {
            return false;
        }

        if (!\in_array($prerequisiteItem->getItemType(), ['quiz', 'hotpotatoes'], true)) {
            return true;
        }

        $minScore = (float) $item->getPrerequisiteMinScore();
        if ($minScore <= 0.0) {
            return true;
        }

        $maxScore = (float) $item->getPrerequisiteMaxScore();
        $score = (float) $prerequisiteView->getScore();

        return $score >= $minScore && $score <= $maxScore;
    }

    /**
     * @param array<int, CLpItem> $itemsById
     */
    private function resolvePrerequisiteItemId(string $prerequisite, array $itemsById): int
    {
        if (ctype_digit($prerequisite)) {
            return (int) $prerequisite;
        }

        if (1 !== preg_match('/^[A-Za-z0-9_.:-]+$/', $prerequisite)) {
            return 0;
        }

        foreach ($itemsById as $itemId => $candidate) {
            if ($prerequisite === trim((string) $candidate->getRef())) {
                return (int) $itemId;
            }
        }

        return 0;
    }

    /**
     * @param array<int, CLpItem>     $itemsById
     * @param array<int, int>         $availableContentIds
     * @param array<int, CLpItemView> $itemViews
     */
    private function resolveCurrentItemId(
        int $requestedItemId,
        ?CLpView $latestView,
        array $itemsById,
        array $availableContentIds,
        array $itemViews,
        bool $bypassPrerequisites,
    ): int {
        if ($requestedItemId > 0) {
            $requestedItem = $itemsById[$requestedItemId] ?? null;
            if (!$requestedItem instanceof CLpItem || 'dir' === $requestedItem->getItemType()) {
                throw new NotFoundHttpException('Learning path item not found.');
            }
            if (!$this->isItemAvailable($requestedItem, $itemsById, $itemViews, $bypassPrerequisites)) {
                throw new AccessDeniedHttpException('The learning path item prerequisite is not completed.');
            }

            return $requestedItemId;
        }

        $lastItemId = (int) ($latestView?->getLastItem() ?? 0);
        if ($lastItemId > 0 && \in_array($lastItemId, $availableContentIds, true)) {
            return $lastItemId;
        }

        return $availableContentIds[0] ?? 0;
    }

    /**
     * @param array<int, int>  $contentIds
     * @param array<int, bool> $availabilityById
     *
     * @return array{0: int, 1: int}
     */
    private function getAdjacentItemIds(
        int $currentItemId,
        array $contentIds,
        array $availabilityById,
    ): array {
        $index = array_search($currentItemId, $contentIds, true);
        if (false === $index) {
            return [0, 0];
        }

        $previousId = 0;
        for ($position = $index - 1; $position >= 0; --$position) {
            $candidateId = $contentIds[$position] ?? 0;
            if ($availabilityById[$candidateId] ?? false) {
                $previousId = $candidateId;

                break;
            }
        }

        $nextId = 0;
        $count = \count($contentIds);
        for ($position = $index + 1; $position < $count; ++$position) {
            $candidateId = $contentIds[$position] ?? 0;
            if ($availabilityById[$candidateId] ?? false) {
                $nextId = $candidateId;

                break;
            }
        }

        return [$previousId, $nextId];
    }

    private function buildItemUrl(
        CLpItem $item,
        ?CLpItemView $itemView,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
        bool $canManage,
    ): string {
        $params = $this->buildContextParams($course, $session, $group, $request);
        $learningPathId = (int) $item->getLp()->getIid();
        $learningPathItemId = (int) $item->getIid();
        $params['lp_id'] = $learningPathId;
        $params['item_id'] = $learningPathItemId;
        $params['returnToLp'] = 1;
        $params['embedded'] = 1;
        $params['type'] = 'step';
        $type = strtolower(trim($item->getItemType()));

        if (CLp::SCORM_TYPE === $item->getLp()->getLpType()
            && \in_array($type, ['sco', 'asset'], true)
        ) {
            $allowToolboxTeacherPreview = 'sco' === $type
                && $canManage
                && 'toolbox' === strtolower(trim((string) $item->getLp()->getContentMaker()));
            if ('sco' === $type && !$itemView instanceof CLpItemView && !$allowToolboxTeacherPreview) {
                return '';
            }

            return $this->scormRuntimeManager->buildLaunchUrl(
                $item->getLp(),
                $item,
                $course,
                $session,
                $group,
                $params,
            );
        }

        $resourceId = ctype_digit((string) $item->getPath()) ? (int) $item->getPath() : 0;
        if ($resourceId <= 0) {
            return '';
        }

        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);
        if ($courseNodeId <= 0) {
            return '';
        }

        if ('hotpotatoes' === $type) {
            $document = $this->findContextResource(CDocument::class, $resourceId, $course, $session, $group);
            if (!$document instanceof CDocument
                || !HotPotatoesArchiveService::isHotPotatoesDocument($document)
            ) {
                return '';
            }
            $entrypoint = trim($item->getRef());
            if ('' !== $entrypoint) {
                if (!\in_array($entrypoint, HotPotatoesEntrypoints::forDocument($document), true)) {
                    return '';
                }
                $params['entrypoint'] = $entrypoint;
            }
            $params['origin'] = 'learnpath';
            $params['lp_node'] = $request->query->getInt('node');
            unset($params['type']);

            return $this->appendQuery(
                '/resources/exercise/'.$courseNodeId.'/hotpotatoes/'.$resourceId,
                $params,
            );
        }

        if (\in_array($type, ['document', 'video', 'readout_text', CLpItem::TYPE_MANUAL_VALIDATION], true)) {
            $document = $this->findContextResource(CDocument::class, $resourceId, $course, $session, $group);
            if (!$document instanceof CDocument) {
                return '';
            }

            if ('document' === $type) {
                $onlyofficeUrl = $this->buildOnlyofficeDocumentUrl(
                    $document,
                    $item,
                    $course,
                    $session,
                    $group,
                    $request,
                    $canManage,
                );
                if ('' !== $onlyofficeUrl) {
                    return $onlyofficeUrl;
                }
            }

            $documentParams = $params;
            unset($documentParams['type']);

            return $this->resourceNodeRepository->getResourceFileUrl($document->getResourceNode(), $documentParams);
        }

        if ('toolbox' === $type) {
            if (!$itemView instanceof CLpItemView) {
                return '';
            }

            $toolbox = $this->findContextResource(CToolbox::class, $resourceId, $course, $session, $group);
            if (!$toolbox instanceof CToolbox) {
                return '';
            }

            $toolboxVersion = $toolbox->getCurrentVersionEntity();
            $toolboxLearningPath = $toolboxVersion?->getLearningPath();
            if (!$toolboxLearningPath instanceof CLp) {
                return '';
            }

            $toolboxItem = $this->lpItemRepository->createQueryBuilder('item')
                ->andWhere('item.lp = :lpId')
                ->andWhere('item.itemType = :itemType')
                ->setParameter('lpId', (int) $toolboxLearningPath->getIid())
                ->setParameter('itemType', 'sco')
                ->orderBy('item.displayOrder', 'ASC')
                ->addOrderBy('item.iid', 'ASC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult()
            ;
            if (!$toolboxItem instanceof CLpItem) {
                return '';
            }

            return $this->scormRuntimeManager->buildLaunchUrl(
                $toolboxLearningPath,
                $toolboxItem,
                $course,
                $session,
                $group,
                $params,
            );
        }

        if ('quiz' === $type) {
            $quiz = $this->findContextResource(CQuiz::class, $resourceId, $course, $session, $group);
            if (!$quiz instanceof CQuiz) {
                return '';
            }
            $params['origin'] = 'learnpath';
            $params['lp_init'] = 1;
            $params['learnpath_id'] = $learningPathId;
            $params['learnpath_item_id'] = $learningPathItemId;
            $params['learnpath_item_view_id'] = (int) ($itemView?->getIid() ?? 0);
            unset($params['type']);

            // The overview, like the legacy start page, lists the learner's attempts and links to their results.
            return $this->appendQuery(
                '/resources/exercise/'.$courseNodeId.'/'.$resourceId.'/overview',
                $params,
            );
        }

        if ('link' === $type) {
            $link = $this->findContextResource(CLink::class, $resourceId, $course, $session, $group);
            if (!$link instanceof CLink) {
                return '';
            }

            $externalVideo = $this->parseExternalVideoUrl((string) $link->getUrl());
            if (null !== $externalVideo) {
                $params['type'] = $externalVideo['type'];
                $params['source'] = $externalVideo['source'];

                return $this->appendQuery('/main/lp/embed.php', $params);
            }

            $params['link_id'] = $resourceId;

            return $this->appendQuery('/main/link/link_goto.php', $params);
        }

        if (\in_array($type, ['student_publication', 'assignments'], true)) {
            $assignment = $this->assignmentResolver->resolve($item, $course, $session, $group, $canManage);
            if (!$assignment instanceof CStudentPublication) {
                return '';
            }

            $assignmentNodeId = (int) ($assignment->getResourceNode()?->getId() ?? 0);
            if ($assignmentNodeId <= 0) {
                return '';
            }

            return $this->appendQuery('/resources/assignment/'.$assignmentNodeId.'/submission/'.$assignment->getIid(), $params);
        }

        if ('forum' === $type) {
            $forum = $this->findContextResource(CForum::class, $resourceId, $course, $session, $group);
            if (!$forum instanceof CForum) {
                return '';
            }

            $params['lp_item_id'] = $learningPathItemId;

            return $this->appendQuery('/resources/forum/'.$courseNodeId.'/forum/'.$resourceId, $params);
        }

        if ('thread' === $type) {
            $thread = $this->findContextResource(CForumThread::class, $resourceId, $course, $session, $group);
            $forumId = (int) ($thread instanceof CForumThread ? $thread->getForum()?->getIid() : 0);
            if (!$thread instanceof CForumThread || $forumId <= 0) {
                return '';
            }

            $params['lp_item_id'] = $learningPathItemId;

            return $this->appendQuery(
                '/resources/forum/'.$courseNodeId.'/forum/'.$forumId.'/thread/'.$resourceId,
                $params,
            );
        }

        if ('survey' === $type) {
            $survey = $this->findContextResource(CSurvey::class, $resourceId, $course, $session, $group);
            if (!$survey instanceof CSurvey) {
                return '';
            }

            $params['lpItemId'] = $learningPathItemId;
            $params['invitationCode'] = 'auto';

            return $this->appendQuery('/resources/survey/'.$courseNodeId.'/'.$resourceId.'/answer', $params);
        }

        return '';
    }

    private function canEmbedExternalLink(string $url, Request $request): bool
    {
        $url = trim($url);
        if ('' === $url) {
            return false;
        }

        $targetOrigin = $this->extractOrigin($url);
        $platformOrigin = strtolower(rtrim($request->getSchemeAndHttpHost(), '/'));
        if ('' === $targetOrigin) {
            return false;
        }

        if ($targetOrigin === $platformOrigin) {
            return true;
        }

        $targetScheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($request->isSecure() && 'http' === $targetScheme) {
            return false;
        }

        $options = SafeHttpClientHelper::withChamiloProxy([
            'timeout' => 4,
            'max_redirects' => 5,
        ]);

        try {
            $headers = SafeHttpClientHelper::create()
                ->request('GET', $url, $options)
                ->getHeaders(false)
            ;
        } catch (ExceptionInterface) {
            // Preserve the current behavior when the probe cannot determine the
            // framing policy (timeout, DNS/network error, blocked target, etc.).
            return true;
        }

        foreach ($headers['x-frame-options'] ?? [] as $headerValue) {
            $value = strtolower(trim($headerValue));
            if (str_contains($value, 'deny')) {
                return false;
            }

            if (str_contains($value, 'sameorigin') && $targetOrigin !== $platformOrigin) {
                return false;
            }

            if (str_starts_with($value, 'allow-from')) {
                $allowedOrigin = trim(substr($value, \strlen('allow-from')));
                if ('' === $allowedOrigin || $this->extractOrigin($allowedOrigin) !== $platformOrigin) {
                    return false;
                }
            }
        }

        foreach ($headers['content-security-policy'] ?? [] as $policy) {
            if (!$this->contentSecurityPolicyAllowsFraming($policy, $targetOrigin, $platformOrigin)) {
                return false;
            }
        }

        return true;
    }

    private function contentSecurityPolicyAllowsFraming(
        string $policy,
        string $targetOrigin,
        string $platformOrigin,
    ): bool {
        if (!preg_match('/(?:^|;)\s*frame-ancestors\s+([^;]+)/i', $policy, $matches)) {
            return true;
        }

        $sources = preg_split('/\s+/', trim((string) ($matches[1] ?? ''))) ?: [];
        if ([] === $sources || \in_array("'none'", $sources, true)) {
            return false;
        }

        foreach ($sources as $source) {
            $source = trim($source);
            if ('' === $source) {
                continue;
            }

            if ('*' === $source) {
                return true;
            }

            if ("'self'" === strtolower($source) && $targetOrigin === $platformOrigin) {
                return true;
            }

            if (preg_match('/^https?:$/i', $source)) {
                if (str_starts_with($platformOrigin, strtolower($source).'//')) {
                    return true;
                }

                continue;
            }

            if ($this->frameAncestorSourceMatchesOrigin($source, $platformOrigin)) {
                return true;
            }
        }

        return false;
    }

    private function frameAncestorSourceMatchesOrigin(string $source, string $platformOrigin): bool
    {
        $source = strtolower(rtrim(trim($source), '/'));
        if ('' === $source) {
            return false;
        }

        if (!str_contains($source, '*')) {
            return $this->extractOrigin($source) === $platformOrigin;
        }

        $sourceParts = parse_url($source);
        $platformParts = parse_url($platformOrigin);
        if (!\is_array($sourceParts) || !\is_array($platformParts)) {
            return false;
        }

        $sourceScheme = strtolower((string) ($sourceParts['scheme'] ?? ''));
        $platformScheme = strtolower((string) ($platformParts['scheme'] ?? ''));
        if ('' !== $sourceScheme && $sourceScheme !== $platformScheme) {
            return false;
        }

        $sourceHost = strtolower((string) ($sourceParts['host'] ?? ''));
        $platformHost = strtolower((string) ($platformParts['host'] ?? ''));
        if (!str_starts_with($sourceHost, '*.')) {
            return false;
        }

        $suffix = substr($sourceHost, 1);

        return '' !== $platformHost && str_ends_with($platformHost, $suffix);
    }

    private function extractOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!\is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!\in_array($scheme, ['http', 'https'], true) || '' === $host) {
            return '';
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = 'https' === $scheme ? 443 : 80;
        $portSuffix = null !== $port && $port !== $defaultPort ? ':'.$port : '';

        return $scheme.'://'.$host.$portSuffix;
    }

    private function resolveRuntimeItemType(
        CLpItem $item,
        Course $course,
        ?Session $session,
        ?CGroup $group,
    ): string {
        $type = strtolower(trim($item->getItemType()));
        if ('document' !== $type) {
            return $type;
        }

        $path = trim((string) $item->getPath());
        $resourceId = ctype_digit($path) ? (int) $path : 0;
        if ($resourceId <= 0) {
            return $type;
        }

        $document = $this->findContextResource(CDocument::class, $resourceId, $course, $session, $group);
        if (!$document instanceof CDocument) {
            return $type;
        }

        $resourceFile = $document->getResourceNode()?->getFirstResourceFile();
        $mimeType = strtolower(trim((string) $resourceFile?->getMimeType()));
        $originalName = strtolower(trim((string) $resourceFile?->getOriginalName()));
        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        if ('video' === strtolower(trim($document->getFiletype()))
            || str_starts_with($mimeType, 'video/')
            || \in_array($extension, self::VIDEO_EXTENSIONS, true)
        ) {
            return 'video';
        }

        return $type;
    }

    /**
     * @return array{type: 'youtube'|'vimeo', source: string}|null
     */
    private function parseExternalVideoUrl(string $url): ?array
    {
        $youtubeId = $this->extractYoutubeVideoId($url);
        if ('' !== $youtubeId) {
            return ['type' => 'youtube', 'source' => $youtubeId];
        }

        $vimeoId = $this->extractVimeoVideoId($url);
        if ('' !== $vimeoId) {
            return ['type' => 'vimeo', 'source' => $vimeoId];
        }

        return null;
    }

    private function extractYoutubeVideoId(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!\is_array($parts)) {
            return '';
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = trim((string) ($parts['path'] ?? ''), '/');
        $videoId = '';

        if ('youtu.be' === $host || str_ends_with($host, '.youtu.be')) {
            $videoId = explode('/', $path)[0] ?? '';
        } elseif (\in_array(
            $host,
            ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'],
            true,
        )) {
            if ('watch' === $path) {
                $query = [];
                parse_str((string) ($parts['query'] ?? ''), $query);
                $queryVideoId = $query['v'] ?? '';
                $videoId = \is_scalar($queryVideoId) ? (string) $queryVideoId : '';
            } elseif (preg_match('~^(?:embed|shorts|live)/([^/?#]+)~', $path, $matches)) {
                $videoId = (string) ($matches[1] ?? '');
            }
        }

        return preg_match('/^[A-Za-z0-9_-]{6,32}$/', $videoId) ? $videoId : '';
    }

    private function extractVimeoVideoId(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!\is_array($parts)) {
            return '';
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!\in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)) {
            return '';
        }

        $segments = array_values(array_filter(explode('/', trim((string) ($parts['path'] ?? ''), '/'))));
        foreach (array_reverse($segments) as $segment) {
            if (ctype_digit($segment)) {
                return $segment;
            }
        }

        return '';
    }

    /**
     * @return array{0:string, 1:string}
     */
    private function buildItemAudio(
        CLpItem $item,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
    ): array {
        $audioPath = trim((string) $item->getAudio());
        if ('' === $audioPath) {
            return ['', ''];
        }

        $normalizedAudioPath = $this->normalizeAudioReference($audioPath);
        $audioBasename = strtolower(basename($normalizedAudioPath));
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT document')
            ->from(CDocument::class, 'document')
            ->innerJoin('document.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->leftJoin('node.resourceFiles', 'files')
            ->andWhere(
                'node.path = :audioPath OR LOWER(files.originalName) = :audioBasename OR LOWER(node.title) = :audioBasename'
            )
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->setParameter('audioPath', $audioPath)
            ->setParameter('audioBasename', $audioBasename)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
        ;

        if ($session instanceof Session) {
            $queryBuilder
                ->andWhere('(IDENTITY(links.session) = :sessionId OR links.session IS NULL)')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('links.session IS NULL');
        }

        if ($group instanceof CGroup) {
            $queryBuilder
                ->andWhere('IDENTITY(links.group) = :groupId')
                ->setParameter('groupId', (int) $group->getIid(), Types::INTEGER)
            ;
        } else {
            $queryBuilder->andWhere('links.group IS NULL');
        }

        /** @var CDocument[] $documents */
        $documents = $queryBuilder->getQuery()->getResult();
        foreach ($documents as $document) {
            if (!$this->getContextResourceLink($document, $course, $session, $group) instanceof ResourceLink
                || !$this->isAudioDocument($document)
                || !\in_array($normalizedAudioPath, $this->getAudioDocumentReferences($document), true)
            ) {
                continue;
            }

            try {
                $url = $this->resourceNodeRepository->getResourceFileUrl(
                    $document->getResourceNode(),
                    $this->buildContextParams($course, $session, $group, $request),
                );
            } catch (FileNotFoundException) {
                continue;
            }

            if ('' !== $url) {
                return [$url, $this->plainTitle($document->getTitle())];
            }
        }

        return ['', ''];
    }

    /**
     * @return string[]
     */
    private function getAudioDocumentReferences(CDocument $document): array
    {
        $resourceNode = $document->getResourceNode();
        $resourceFile = $resourceNode?->getFirstResourceFile();
        $references = [];

        $nodePath = trim((string) $resourceNode?->getPath());
        if ('' !== $nodePath) {
            $references[] = $nodePath;
        }

        $fullPath = str_replace('\\', '/', trim($document->getFullPath()));
        $segments = array_values(array_filter(
            explode('/', trim($fullPath, '/')),
            static fn (string $part): bool => '' !== $part,
        ));
        foreach (array_keys($segments) as $index) {
            $relativePath = implode('/', \array_slice($segments, $index));
            $references[] = $relativePath;
            $references[] = '/'.$relativePath;
            $references[] = 'document/'.$relativePath;
        }

        $originalName = trim((string) $resourceFile?->getOriginalName());
        if ('' !== $originalName) {
            $references[] = $originalName;
            $references[] = '/audio/'.$originalName;
            $references[] = 'audio/'.$originalName;
        }

        return array_values(array_unique(array_filter(
            array_map($this->normalizeAudioReference(...), $references),
            static fn (string $reference): bool => '' !== $reference,
        )));
    }

    private function normalizeAudioReference(string $reference): string
    {
        return strtolower(trim(str_replace('\\', '/', $reference)));
    }

    private function isAudioDocument(CDocument $document): bool
    {
        $resourceFile = $document->getResourceNode()?->getFirstResourceFile();
        if (null === $resourceFile) {
            return false;
        }

        $mimeType = strtolower(trim((string) $resourceFile->getMimeType()));
        if (str_starts_with($mimeType, 'audio/')) {
            return true;
        }

        $originalName = strtolower(trim((string) $resourceFile->getOriginalName()));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return \in_array($extension, self::AUDIO_EXTENSIONS, true);
    }

    /**
     * @param class-string<AbstractResource> $entityClass
     */
    private function findContextResource(
        string $entityClass,
        int $resourceId,
        Course $course,
        ?Session $session,
        ?CGroup $group,
    ): ?AbstractResource {
        $resource = $this->entityManager->getRepository($entityClass)->find($resourceId);
        if (!$resource instanceof AbstractResource) {
            return null;
        }

        return $this->getContextResourceLink($resource, $course, $session, $group) instanceof ResourceLink
            ? $resource
            : null;
    }

    private function buildToolboxListUrl(Course $course, ?Session $session, ?CGroup $group, Request $request): string
    {
        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);

        return $this->appendQuery(
            '/resources/toolbox/'.$courseNodeId,
            $this->buildContextParams($course, $session, $group, $request),
        );
    }

    private function buildListUrl(Course $course, ?Session $session, ?CGroup $group, Request $request): string
    {
        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);

        return $this->appendQuery(
            '/resources/lp/'.$courseNodeId,
            $this->buildContextParams($course, $session, $group, $request),
        );
    }

    private function buildLegacyFallbackUrl(
        CLp $lp,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
    ): string {
        $params = $this->buildContextParams($course, $session, $group, $request);
        $params['lp_id'] = (int) $lp->getIid();
        $params['action'] = 'view';
        $params['legacy'] = 1;

        return $this->appendQuery('/main/lp/lp_controller.php', $params);
    }

    private function buildOnlyofficeDocumentUrl(
        CDocument $document,
        CLpItem $item,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
        bool $canManage,
    ): string {
        if (!$this->pluginHelper->isPluginEnabled('Onlyoffice')) {
            return '';
        }

        $resourceNode = $document->getResourceNode();
        if (null === $resourceNode || !$resourceNode->hasResourceFile()) {
            return '';
        }

        $resourceFile = $resourceNode->getFirstResourceFile();
        if (false === $resourceFile) {
            return '';
        }

        $fileName = trim((string) ($resourceFile->getOriginalName() ?: $document->getTitle()));
        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        if ('' === $extension || !\in_array($extension, self::ONLYOFFICE_SUPPORTED_EXTENSIONS, true)) {
            return '';
        }

        $params = [
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'docId' => (int) $document->getIid(),
            'nh' => 1,
            'origin' => 'learnpath',
            'embedded' => 1,
        ];

        $groupId = (int) ($group?->getIid() ?? 0);
        if ($groupId > 0) {
            $params['groupId'] = $groupId;
        }

        if ('pdf' === $extension || !$canManage) {
            $params['readOnly'] = 1;
        }

        $returnUrl = $this->buildRuntimeItemUrl($item, $course, $session, $group, $request);
        if ('' !== $returnUrl) {
            $params['returnUrl'] = $returnUrl;
        }

        return $this->appendQuery('/plugin/Onlyoffice/editor.php', $params);
    }

    private function buildRuntimeItemUrl(
        CLpItem $item,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
    ): string {
        $learningPath = $item->getLp();
        $resourceNodeId = (int) ($learningPath->getResourceNode()?->getId() ?? 0);
        $learningPathId = (int) $learningPath->getIid();
        $itemId = (int) $item->getIid();
        if ($resourceNodeId <= 0 || $learningPathId <= 0 || $itemId <= 0) {
            return '';
        }

        $params = $this->buildContextParams($course, $session, $group, $request);
        $params['item_id'] = $itemId;

        return $this->appendQuery(
            '/resources/lp/'.$resourceNodeId.'/'.$learningPathId.'/runtime',
            $params,
        );
    }

    /**
     * @return array<string, int|string>
     */
    private function buildContextParams(
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
    ): array {
        return [
            'cid' => (int) $course->getId(),
            'sid' => (int) ($session?->getId() ?? 0),
            'gid' => (int) ($group?->getIid() ?? 0),
            'origin' => 'learnpath',
            'gradebook' => $request->query->getInt('gradebook'),
        ];
    }

    /**
     * @param array<string, int|string> $params
     */
    private function appendQuery(string $path, array $params): string
    {
        return $path.'?'.http_build_query($params);
    }

    /**
     * @return array<string, mixed>
     */
    private function getDisplaySettings(): array
    {
        $settings = $this->settingsManager->getSetting('lp.lp_view_settings', true);
        if (!\is_array($settings)) {
            return [];
        }

        $display = $settings['display'] ?? [];

        return \is_array($display) ? $display : [];
    }

    /**
     * @param array<string, mixed> $displaySettings
     */
    private function displaySettingEnabled(
        array $displaySettings,
        string $name,
        bool $default = false,
    ): bool {
        if (!\array_key_exists($name, $displaySettings)) {
            return $default;
        }

        return $this->isTruthySetting($displaySettings[$name]);
    }

    private function getAttemptMode(CLp $lp): string
    {
        if ($lp->getSeriousgameMode() && $lp->getPreventReinit()) {
            return 'seriousgame';
        }

        return $lp->getPreventReinit() ? 'single' : 'multiple';
    }

    private function getMenuLocation(): string
    {
        $location = strtolower(trim((string) $this->settingsManager->getSetting('lp.lp_menu_location')));

        return \in_array($location, ['left', 'right'], true) ? $location : 'left';
    }

    private function buildReturnUrl(
        int $returnLink,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
    ): string {
        return match ($returnLink) {
            1 => $this->buildListUrl($course, $session, $group, $request),
            2 => '/courses',
            3 => '/',
            4 => '/sessions',
            default => $this->appendQuery(
                '/course/'.(int) $course->getId().'/home',
                [
                    'sid' => (int) ($session?->getId() ?? 0),
                    'gid' => (int) ($group?->getIid() ?? 0),
                ],
            ),
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function buildNextLearningPathInfo(
        CLp $lp,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
        User $user,
        bool $canEdit,
    ): array {
        if (!$this->isTruthySetting($this->settingsManager->getSetting('lp.lp_enable_flow', true))) {
            return ['', ''];
        }

        $nextLpId = $lp->getNextLpId();
        if ($nextLpId <= 0 || $nextLpId === (int) $lp->getIid()) {
            return ['', ''];
        }

        $nextLp = $this->lpRepository->find($nextLpId);
        if (!$nextLp instanceof CLp) {
            return ['', ''];
        }

        $nextLink = $this->getContextResourceLink($nextLp, $course, $session, $group);
        if (!$nextLink instanceof ResourceLink) {
            return ['', ''];
        }

        if (!$canEdit) {
            if (ResourceLink::VISIBILITY_PUBLISHED !== $nextLink->getVisibility()
                || !$this->advancedAccessHelper->isAllowed($course, $nextLp, $session, $user)
            ) {
                return ['', ''];
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $publishedOn = $nextLp->getPublishedOn();
            $expiredOn = $nextLp->getExpiredOn();
            if (($publishedOn instanceof DateTimeInterface && $publishedOn > $now)
                || ($expiredOn instanceof DateTimeInterface && $expiredOn < $now)
            ) {
                return ['', ''];
            }
        }

        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);
        if ($courseNodeId <= 0) {
            return ['', ''];
        }

        $params = $this->buildContextParams($course, $session, $group, $request);
        unset($params['item_id']);

        return [
            $this->appendQuery('/resources/lp/'.$courseNodeId.'/'.$nextLpId.'/runtime', $params),
            $this->plainTitle($nextLp->getTitle()),
        ];
    }

    private function buildReportingUrl(
        CLp $lp,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        Request $request,
        User $user,
    ): string {
        $params = $this->buildContextParams($course, $session, $group, $request);
        $params['self'] = 1;
        $params['showTeachers'] = 1;
        $params['studentId'] = (int) $user->getId();
        $params['returnItemId'] = $params['item_id'] ?? 0;
        $courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);

        $params['reporting'] = 1;

        return $this->appendQuery(
            '/resources/lp/'.$courseNodeId.'/'.(int) $lp->getIid().'/runtime',
            $params,
        );
    }

    private function plainTitle(string $title): string
    {
        return trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function isTruthySetting(mixed $value): bool
    {
        return \in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
