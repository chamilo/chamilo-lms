<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\ResourceIllustrationInterface;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\SearchEngineRef;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Search\Xapian\XapianIndexService;
use Chamilo\CoreBundle\Search\Xapian\XapianSearchService;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\SessionVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use ChamiloSession;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PATHINFO_EXTENSION;
use const PHP_INT_MAX;

#[IsGranted('ROLE_USER')]
#[Route('/search')]
final class SearchController extends AbstractController
{
    private const int DEFAULT_RESULTS_PER_PAGE = 20;

    private const int MAX_RESULTS_PER_PAGE = 100;

    public function __construct(
        private readonly XapianSearchService $xapianSearchService,
        private readonly XapianIndexService $xapianIndexService,
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settingsManager,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly CourseAccessResolver $courseAccessResolver,
        private readonly RequestStack $requestStack,
        private readonly TokenStorageInterface $tokenStorage,
    ) {}

    #[Route(
        path: '/xapian',
        name: 'chamilo_core.search_xapian',
        methods: ['GET']
    )]
    public function xapianSearchAction(Request $request): JsonResponse
    {
        $q = trim((string) $request->query->get('q', ''));

        if ('' === $q) {
            return $this->json([
                'query' => '',
                'total' => 0,
                'results' => [],
            ]);
        }

        $languageIso = $this->resolveRequestLanguageIso($request);

        $itemsPerPage = $this->resolveItemsPerPage($request);
        $page = max(1, min(intdiv(PHP_INT_MAX, $itemsPerPage), (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * $itemsPerPage;

        try {
            $result = $this->xapianSearchService->search(
                queryString: $q,
                offset: $offset,
                length: $itemsPerPage,
                extra: [
                    'language' => $languageIso,
                ]
            );

            $estimatedTotal = (int) ($result['count'] ?? 0);
            $showUnlinked = 'true' === (string) $this->settingsManager->getSetting('search.search_show_unlinked_results', true);
            $results = $this->prepareSearchResults($result['results'] ?? [], $q, $showUnlinked, $request);

            return $this->json([
                'query' => $q,
                'language' => $languageIso,
                'page' => $page,
                'itemsPerPage' => $itemsPerPage,
                'total' => $estimatedTotal,
                'visibleTotal' => \count($results),
                'results' => $results,
            ]);
        } catch (Throwable $e) {
            error_log('[Search] Search failed: '.$e->getMessage());

            return $this->json([
                'query' => $q,
                'language' => $languageIso,
                'error' => 'Search error',
                'results' => [],
            ], 500);
        }
    }

    #[Route(
        path: '/ui',
        name: 'chamilo_core.search_ui',
        methods: ['GET']
    )]
    public function xapianSearchPageAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');

        $q = trim((string) $request->query->get('q', ''));
        $itemsPerPage = $this->resolveItemsPerPage($request);
        $page = max(1, min(intdiv(PHP_INT_MAX, $itemsPerPage), (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * $itemsPerPage;

        $estimatedTotal = 0;
        $results = [];
        $error = null;

        $languageIso = $this->resolveRequestLanguageIso($request);

        // Setting: show results even if user has no access?
        $showUnlinked = 'true' === (string) $this->settingsManager->getSetting('search.search_show_unlinked_results', true);

        if ('' !== $q) {
            try {
                $searchResult = $this->xapianSearchService->search(
                    queryString: $q,
                    offset: $offset,
                    length: $itemsPerPage,
                    extra: [
                        'language' => $languageIso,
                    ]
                );

                $estimatedTotal = (int) ($searchResult['count'] ?? 0);
                // Only publish the processed list. An exception must never expose raw index hits.
                $results = $this->prepareSearchResults($searchResult['results'] ?? [], $q, $showUnlinked, $request);
            } catch (Throwable $e) {
                error_log('[Search] Search failed: '.$e->getMessage());
                $results = [];
                $estimatedTotal = 0;
                $error = true;
            }
        }

        $visibleTotal = \is_array($results) ? \count($results) : 0;
        $firstResultNumber = $visibleTotal > 0 ? $offset + 1 : 0;
        $lastResultNumber = $visibleTotal > 0 ? $offset + $visibleTotal : 0;
        $totalPages = $estimatedTotal > 0 ? (int) ceil($estimatedTotal / $itemsPerPage) : 1;

        return $this->render('@ChamiloCore/Search/xapian_search.html.twig', [
            'query' => $q,
            'language' => $languageIso,
            'show_unlinked' => $showUnlinked,
            'estimated_total' => $estimatedTotal,
            'visible_total' => $visibleTotal,
            'first_result_number' => $firstResultNumber,
            'last_result_number' => $lastResultNumber,
            'current_page' => $page,
            'items_per_page' => $itemsPerPage,
            'total_pages' => $totalPages,
            'results' => $results,
            'error' => $error,
        ]);
    }

    #[Route(
        path: '/xapian/demo-index',
        name: 'chamilo_core.search_xapian_demo_index',
        methods: ['POST']
    )]
    #[IsGranted('ROLE_ADMIN')]
    public function xapianDemoIndexAction(): JsonResponse
    {
        try {
            $docId = $this->xapianIndexService->indexDemoDocument();

            return $this->json([
                'indexed' => true,
                'doc_id' => $docId,
            ]);
        } catch (Throwable $e) {
            return $this->json([
                'indexed' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Search index entries are hints, not authorization decisions. Process each
     * hit in isolation and never return a partially hydrated/raw result on error.
     * Both the HTML and JSON endpoints must use this same pipeline.
     *
     * @param array<int, array<string, mixed>> $results
     *
     * @return array<int, array<string, mixed>>
     */
    private function prepareSearchResults(array $results, string $query, bool $showUnlinked, Request $request): array
    {
        $user = $this->getUser();
        if (!$user instanceof User || [] === $results) {
            return [];
        }

        $portalId = null;
        if ($this->accessUrlHelper->isMultiple()) {
            $portalId = $this->accessUrlHelper->getCurrent()?->getId();
            if (null === $portalId) {
                return [];
            }
        }

        $references = $this->loadSearchReferences($results);
        $prepared = [];
        foreach ($results as $result) {
            if (!\is_array($result) || !\is_array($result['data'] ?? null)) {
                continue;
            }

            try {
                $data = $this->resolveLiveSearchData($result, $references, $user, $portalId, $showUnlinked, $request);
                if (null === $data || (!$showUnlinked && (!$data['is_accessible'] || empty($data['open_url'])))) {
                    continue;
                }

                // Keep copies in different courses/sessions, but not repeated hits
                // for the same live resource in the same navigation context.
                $key = implode(':', [$data['kind'], $data['resource_node_id'], $data['course_id'], $data['session_id']]);
                if (isset($prepared[$key])) {
                    continue;
                }

                $decorated = $this->decorateResultsForUi([[
                    'doc_id' => (int) ($result['doc_id'] ?? 0),
                    'score' => (int) ($result['score'] ?? 0),
                    'data' => $data,
                ]], $query)[0];

                // The UI deliberately exposes only a small question excerpt. Do
                // not bypass that protection through the JSON endpoint.
                if ('question' === $data['kind'] || !$data['is_accessible']) {
                    unset($decorated['data']['content'], $decorated['data']['description'], $decorated['data']['full_path'], $decorated['data']['searchFieldValues'], $decorated['data']['xapian_data']);
                }

                $prepared[$key] = $decorated;
            } catch (Throwable $e) {
                error_log('[Search] Skipping invalid Xapian hit '.(int) ($result['doc_id'] ?? 0).': '.$e->getMessage());
            }
        }

        return array_values($prepared);
    }

    /**
     * Read the current reference mappings once per page. Superseded hits from an
     * older index entry must not appear alongside a resource's current entry.
     *
     * @return array{byDoc: array<int, array<int, true>>, byNode: array<int, true>}
     */
    private function loadSearchReferences(array $results): array
    {
        $docIds = [];
        $nodeIds = [];
        foreach ($results as $result) {
            if (!\is_array($result) || !\is_array($result['data'] ?? null)) {
                continue;
            }
            $docId = (int) ($result['doc_id'] ?? 0);
            $nodeId = (int) ($result['data']['resource_node_id'] ?? 0);
            if ($docId > 0) {
                $docIds[$docId] = true;
            }
            if ($nodeId > 0) {
                $nodeIds[$nodeId] = true;
            }
        }

        $repository = $this->em->getRepository(SearchEngineRef::class);
        $references = [] === $docIds ? [] : $repository->findBy(['searchDid' => array_keys($docIds)]);
        if ([] !== $nodeIds) {
            $references = array_merge($references, $repository->findBy(['resourceNode' => array_keys($nodeIds)]));
        }
        $byDoc = [];
        $byNode = [];
        foreach ($references as $reference) {
            try {
                $nodeId = (int) ($reference->getResourceNode()?->getId() ?? 0);
            } catch (Throwable $e) {
                // Mark this document id unusable rather than falling back to raw data.
                $byDoc[$reference->getSearchDid()][0] = true;
                error_log('[Search] Invalid index reference: '.$e->getMessage());

                continue;
            }
            if ($nodeId > 0) {
                $byDoc[$reference->getSearchDid()][$nodeId] = true;
                $byNode[$nodeId] = true;
            }
        }

        return ['byDoc' => $byDoc, 'byNode' => $byNode];
    }

    private function resolveIndexedNodeId(array $result, array $references): ?int
    {
        $docId = (int) ($result['doc_id'] ?? 0);
        $nodeId = (int) ($result['data']['resource_node_id'] ?? 0);
        $mappedNodes = $references['byDoc'][$docId] ?? [];
        if ([] !== $mappedNodes) {
            // A reused Xapian document id may still have old SQL references.
            // The current payload identifies its node only if that pair is registered.
            if (isset($mappedNodes[0])) {
                return null;
            }
            if ($nodeId > 0) {
                return isset($mappedNodes[$nodeId]) ? $nodeId : null;
            }

            // Without a node in the payload, never guess among multiple references.
            return 1 === \count($mappedNodes) ? (int) array_key_first($mappedNodes) : null;
        }

        // A valid legacy node without a reference can still be resolved, but
        // an untracked hit for a node with a current reference is superseded.
        return $nodeId > 0 && !isset($references['byNode'][$nodeId]) ? $nodeId : null;
    }

    /**
     * Resolve the actual entity behind a hit, then choose a current, authorized
     * navigation context. An old index may contain missing or obsolete course
     * and session ids; neither is a substitute for the resource's own links.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>|null
     */
    private function resolveLiveSearchData(array $result, array $references, User $user, ?int $portalId, bool $showUnlinked, Request $request): ?array
    {
        $indexed = $result['data'];
        $kind = (string) ($indexed['kind'] ?? '');
        $tool = (string) ($indexed['tool'] ?? '');
        $kind = match (true) {
            'question' === $kind || 'quiz_question' === $tool => 'question',
            'quiz' === $kind || 'quiz' === $tool => 'quiz',
            'learnpath' === $kind || 'learnpath' === $tool => 'learnpath',
            'course_description' === $kind || 'course_description' === $tool => 'course_description',
            \in_array($kind, ['', 'document'], true) && \in_array($tool, ['', 'document'], true) => 'document',
            default => null,
        };
        if (null === $kind) {
            return null;
        }

        $nodeId = $this->resolveIndexedNodeId($result, $references);
        if (null === $nodeId) {
            return null;
        }

        $node = $this->em->find(ResourceNode::class, $nodeId);
        if (!$node instanceof ResourceNode) {
            return null;
        }

        $entityClass = match ($kind) {
            'question' => CQuizQuestion::class,
            'quiz' => CQuiz::class,
            'learnpath' => CLp::class,
            'course_description' => CCourseDescription::class,
            'document' => CDocument::class,
        };
        $entity = $this->em->getRepository($entityClass)->findOneBy(['resourceNode' => $node]);
        if (!$entity instanceof $entityClass || (int) $entity->getIid() <= 0) {
            return null;
        }

        // Do not trust an unrelated node id for a quiz/question/learning path.
        $entityIdKey = match ($kind) {
            'question' => 'question_id',
            'quiz' => 'quiz_id',
            'learnpath' => 'lp_id',
            default => null,
        };
        if (null !== $entityIdKey && (int) ($indexed[$entityIdKey] ?? 0) > 0
            && (int) $indexed[$entityIdKey] !== $entity->getIid()
        ) {
            return null;
        }

        // Start with an explicit allowlist: access flags, URLs, and display
        // metadata must never come from the stored Xapian payload.
        $data = [
            'kind' => $kind,
            'tool' => 'question' === $kind ? 'quiz_question' : $kind,
            'resource_node_id' => (string) $nodeId,
            'content' => (string) ($indexed['content'] ?? ''),
            'description' => (string) ($indexed['description'] ?? ''),
        ];
        if (isset($indexed['searchFieldValues']) && \is_array($indexed['searchFieldValues'])) {
            $data['searchFieldValues'] = $indexed['searchFieldValues'];
        }
        if ($entity instanceof CDocument) {
            if ('folder' === $entity->getFiletype() || !$node->hasResourceFile()) {
                return null;
            }
            $data['filetype'] = $entity->getFiletype();
            $data['full_path'] = $entity->getFullPath();
        }
        if ($entity instanceof CLp) {
            $data['filetype'] = 'learnpath';
            $data['full_path'] = (string) $entity->getPath();
        }
        if ($entity instanceof CQuizQuestion) {
            $data['question_id'] = (string) $entity->getIid();
            // Join to existing exercises instead of dereferencing a potentially
            // orphaned CQuizRelQuestion proxy (including quiz_id = 0).
            $targets = $this->em->getRepository(CQuiz::class)->createQueryBuilder('quiz')
                ->innerJoin('quiz.questions', 'relation')
                ->innerJoin('relation.question', 'question')
                ->andWhere('question.iid = :questionId AND quiz.iid > 0')
                ->setParameter('questionId', $entity->getIid())
                ->orderBy('quiz.iid', 'ASC')
                ->getQuery()->getResult()
            ;
            // Prefer the indexed parent if it is still related to this question.
            $quizId = (int) ($indexed['quiz_id'] ?? 0);
            usort($targets, static fn (CQuiz $a, CQuiz $b): int => (int) ($b->getIid() === $quizId) <=> (int) ($a->getIid() === $quizId));
            $data['content'] = $entity->getQuestion().' '.($entity->getDescription() ?? '');
        } else {
            $targets = [$entity];
        }

        $restricted = null;
        foreach ($targets as $target) {
            $targetNode = $target->getResourceNode();
            if (!$targetNode instanceof ResourceNode) {
                continue;
            }
            $data['title'] = (string) $target->getTitle();
            if ($target instanceof CQuiz) {
                $data['quiz_id'] = (string) $target->getIid();
                $data['quiz_title'] = $data['title'];
            } elseif ($target instanceof CLp) {
                $data['lp_id'] = (string) $target->getIid();
            }

            foreach ($this->resolveSearchContexts($targetNode, $indexed, $user, $portalId) as [$link, $course, $session]) {
                $candidate = $data;
                $candidate['course_id'] = (string) $course->getId();
                $candidate['course_root_node_id'] = (string) $course->getResourceNode()->getId();
                $candidate['course_title'] = $course->getTitle();
                $candidate['course_code'] = $course->getCode();
                $candidate['session_id'] = (string) ($session?->getId() ?? 0);
                $candidate['resolved_session_id'] = (int) $candidate['session_id'];
                $candidate['session_title'] = $session?->getTitle() ?? '';
                if ($target instanceof CQuiz && 'quiz' === $kind) {
                    $candidate['xapian_data'] = json_encode([
                        'type' => 'exercise',
                        'exercise_id' => $target->getIid(),
                        'course_id' => $course->getId(),
                    ]);
                } elseif ($target instanceof CLp || $target instanceof CCourseDescription) {
                    $isLp = $target instanceof CLp;
                    $candidate['xapian_data'] = json_encode([
                        'type' => $isLp ? 'learnpath' : 'course_description',
                        ($isLp ? 'lp_id' : 'description_id') => $target->getIid(),
                        'course_id' => $course->getId(),
                        'session_id' => $session?->getId(),
                    ]);
                }

                // Require a structurally valid destination, even for administrators.
                // This is not the access decision; it is used only after a successful vote.
                $url = $this->resolveSearchOpenUrl($candidate, $request);
                if (null === $url || '' === $url) {
                    continue;
                }

                $candidate['is_accessible'] = $this->canViewSearchContext($user, $targetNode, $link, $course, $session, $request);
                $candidate['open_url'] = $candidate['is_accessible'] ? $url : null;
                if ('document' === $kind) {
                    $candidate['document_open_url'] = $candidate['open_url'];
                }
                if ($candidate['is_accessible']) {
                    $candidate['course_image_url'] = $this->resolveCourseImageUrl($course);

                    return $candidate;
                }

                if ($showUnlinked && null === $restricted) {
                    // Unlinked results remain available when explicitly enabled,
                    // but never reveal the contents of an inaccessible question.
                    if ('question' === $kind) {
                        $candidate['content'] = '';
                    }
                    $restricted = $candidate;
                }
            }
        }

        return $restricted;
    }

    /**
     * Find real course/session contexts for this node. Group/user-scoped links
     * cannot be represented by the existing search links (gid=0).
     *
     * @return list<array{ResourceLink, Course, ?Session}>
     */
    private function resolveSearchContexts(ResourceNode $node, array $indexed, User $user, ?int $portalId): array
    {
        $contexts = [];
        $requestedCourseId = (int) ($indexed['course_id'] ?? 0);
        $requestedSessionId = (int) ($indexed['session_id'] ?? 0);
        foreach ($node->getResourceLinks() as $link) {
            if (!$link instanceof ResourceLink || null !== $link->getDeletedAt()
                || null !== $link->getGroup() || null !== $link->getUser() || null !== $link->getUserGroup()
            ) {
                continue;
            }
            $course = $link->getCourse();
            if (!$course instanceof Course || !$course->getResourceNode()
                || !$this->belongsToSearchPortal($course, $portalId)
            ) {
                continue;
            }

            $linkSession = $link->getSession();
            $sessions = [$linkSession];
            if (null === $linkSession) {
                // Base resources can be read in a session of their own course.
                // Try actual memberships rather than borrowing an arbitrary sid.
                if ($requestedSessionId > 0 && $requestedCourseId === $course->getId()) {
                    $indexedSession = $this->em->find(Session::class, $requestedSessionId);
                    if ($indexedSession instanceof Session) {
                        $sessions[] = $indexedSession;
                    }
                }
                foreach ($user->getSessionRelCourseRelUsers() as $subscription) {
                    if ($subscription->getCourse()->getId() === $course->getId()) {
                        $sessions[] = $subscription->getSession();
                    }
                }
                foreach ($user->getSessionsAsGeneralCoach() as $coachSession) {
                    if ($coachSession->hasCourse($course)) {
                        $sessions[] = $coachSession;
                    }
                }
            }
            foreach ($sessions as $session) {
                if (null !== $session && (!$session->hasCourse($course) || !$this->belongsToSearchPortal($session, $portalId))) {
                    continue;
                }
                $cid = $course->getId();
                $sid = $session?->getId() ?? 0;
                $key = $cid.':'.$sid;
                // Prefer the actual session link over the inherited base link.
                if (!isset($contexts[$key]) || null !== $linkSession) {
                    $contexts[$key] = [$link, $course, $session];
                }
            }
        }

        $contexts = array_values($contexts);
        $rank = static fn (array $context): int => 2 * (int) ($context[1]->getId() === $requestedCourseId)
            + (int) (($context[2]?->getId() ?? 0) === $requestedSessionId);
        usort($contexts, static fn (array $a, array $b): int => $rank($b) <=> $rank($a));

        return $contexts;
    }

    private function belongsToSearchPortal(Course|Session $resource, ?int $portalId): bool
    {
        if (null === $portalId) {
            return true;
        }
        foreach ($resource->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $portalId) {
                return true;
            }
        }

        return false;
    }

    private function canViewSearchContext(User $user, ResourceNode $node, ResourceLink $link, Course $course, ?Session $session, Request $request): bool
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $token = $this->tokenStorage->getToken();
        if (null === $token) {
            return false;
        }
        $cid = $course->getId();
        $sid = $session?->getId() ?? 0;
        // The resource and course voters read the current request. Do not use
        // the previous page's cid/sid, or leak teacher roles from another hit.
        $contextRequest = $request->duplicate(
            ['cid' => $cid, 'sid' => $sid, 'gid' => 0],
            null,
            ['cid' => $cid, 'sid' => $sid, 'gid' => 0],
        );
        $previousRoles = $user->getTemporaryRoles();
        $this->requestStack->push($contextRequest);

        try {
            foreach (User::CONTEXT_ROLES as $role) {
                $user->removeTemporaryRole($role);
            }
            $roles = $this->courseAccessResolver->resolveCourseRoles($user, $course, $session);
            if ([] === $roles || !$this->isGranted(CourseVoter::VIEW, $course)) {
                return false;
            }
            if ($this->courseAccessResolver->requiresRegistrationPassword($course, $user, $session)
                && true !== (bool) ChamiloSession::read('course_password_'.$cid, false)
            ) {
                return false;
            }
            if (!$this->hasAcceptedSearchCourseTerms($user, $course)) {
                return false;
            }
            if (null !== $session) {
                $sessionContext = clone $session;
                $sessionContext->setCurrentCourse($course);
                if (!$this->isGranted(SessionVoter::VIEW, $sessionContext)) {
                    return false;
                }
                // The resolver returns base roles first for open courses.
                if ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course)) {
                    $roles[] = ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER;
                } elseif ($session->hasUserInCourse($user, $course, Session::STUDENT)) {
                    $roles[] = ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_STUDENT;
                }
            }
            $canTeach = \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, $roles, true)
                || \in_array(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER, $roles, true);
            if (!$canTeach) {
                $now = new DateTimeImmutable();
                if (!$link->isPublished()
                    || (null !== $link->getStartVisibilityAt() && $link->getStartVisibilityAt() > $now)
                    || (null !== $link->getEndVisibilityAt() && $link->getEndVisibilityAt() < $now)
                ) {
                    return false;
                }
            }
            foreach ($roles as $role) {
                $user->addTemporaryRole($role);
            }
            $firewallName = method_exists($token, 'getFirewallName') ? (string) $token->getFirewallName() : 'main';
            $roleNames = array_values(array_unique(array_merge(array_diff($token->getRoleNames(), User::CONTEXT_ROLES), $roles)));
            $this->tokenStorage->setToken(new PostAuthenticationToken($user, $firewallName ?: 'main', $roleNames));

            return $this->isGranted(ResourceNodeVoter::VIEW, $node);
        } catch (NotAllowedException) {
            return false;
        } finally {
            $this->tokenStorage->setToken($token);
            $user->clearTemporaryRoles();
            foreach ($previousRoles as $role) {
                $user->addTemporaryRole($role);
            }
            $this->requestStack->pop();
        }
    }

    /**
     * Match the course-entry legal gate in CidReqListener without changing the
     * user's session or issuing redirects from a global search.
     */
    private function hasAcceptedSearchCourseTerms(User $user, Course $course): bool
    {
        if (!$user->isStudent()
            || 'true' !== $this->settingsManager->getSetting('registration.allow_terms_conditions', true)
            || 'course' !== $this->settingsManager->getSetting('workflows.load_term_conditions_section', true)
        ) {
            return true;
        }
        if (Course::OPEN_WORLD === $course->getVisibility()
            && 'true' === $this->settingsManager->getSetting('course.allow_public_course_with_no_terms_conditions', true)
        ) {
            return true;
        }

        $acceptance = $this->em->getRepository(ExtraFieldValues::class)->findLegalAcceptByItemId($user->getId());
        if (empty($acceptance['value'])) {
            return false;
        }
        $conditions = explode(':', $acceptance['value']);
        $version = $conditions[0];
        $languageId = (int) ($conditions[1] ?? 0);
        $currentVersion = $this->em->getRepository(Legal::class)->getLastVersion($languageId);

        return $version >= $currentVersion;
    }

    private function resolveSearchOpenUrl(array $data, Request $request): ?string
    {
        $courseId = (int) $data['course_id'];
        $rootId = (int) $data['course_root_node_id'];
        $sessionId = (int) $data['session_id'];
        if ($courseId <= 0 || $rootId <= 0) {
            return null;
        }
        if ('document' === $data['kind']) {
            return $this->resolveDocumentOpenUrl($data + ['is_accessible' => true], $sessionId);
        }
        $query = http_build_query(['cid' => $courseId, 'sid' => $sessionId, 'gid' => 0]);
        $basePath = $request->getBasePath();

        return match ($data['kind']) {
            'question', 'quiz' => (int) ($data['quiz_id'] ?? 0) > 0
                ? $basePath.'/resources/exercise/'.$rootId.'/'.(int) $data['quiz_id'].'/overview?'.$query.'&gradebook=0&origin=' : null,
            'learnpath' => (int) ($data['lp_id'] ?? 0) > 0
                ? $basePath.'/main/lp/lp_controller.php?'.$query.'&gradebook=0&origin=&action=view&lp_id='.(int) $data['lp_id'] : null,
            'course_description' => $basePath.'/resources/course-description/'.$rootId.'/?'.$query,
            default => null,
        };
    }

    /**
     * Resolve a document's current UUID instead of linking to the course root.
     * The resource view route independently checks VIEW access on every request.
     */
    private function resolveDocumentOpenUrl(array $data, int $sessionId): ?string
    {
        if (true !== ($data['is_accessible'] ?? false) || !empty($data['search_is_stale'])) {
            return null;
        }

        $nodeId = (int) ($data['resource_node_id'] ?? 0);
        $courseId = (int) ($data['course_id'] ?? 0);
        if ($nodeId <= 0 || $courseId <= 0) {
            return null;
        }

        $node = $this->em->find(ResourceNode::class, $nodeId);
        if (!$node instanceof ResourceNode || !$node->hasResourceFile() || null === $node->getUuid()) {
            return null;
        }

        $type = $node->getResourceType();
        if ('files' !== $type->getTitle() || 'document' !== $type->getTool()->getTitle()) {
            return null;
        }

        // Do not build a URL from a stale or unrelated course/session association.
        $selectedLink = null;
        foreach ($node->getResourceLinks() as $link) {
            if (null !== $link->getDeletedAt() || $courseId !== $link->getCourse()?->getId()) {
                continue;
            }
            $linkSessionId = $link->getSession()?->getId() ?? 0;
            if (0 !== $linkSessionId && $sessionId !== $linkSessionId) {
                continue;
            }
            // Search hits do not contain an authenticated group/user context.
            // Keep that restriction rather than choosing a group or user link for the caller.
            if (null !== $link->getGroup() || null !== $link->getUser() || null !== $link->getUserGroup()) {
                continue;
            }
            $selectedLink = $link;
            if ($sessionId === $linkSessionId) {
                break;
            }
        }

        if ($selectedLink instanceof ResourceLink) {
            return $this->generateUrl('chamilo_core_resource_view', [
                'tool' => $type->getTool()->getTitle(),
                'type' => $type->getTitle(),
                'id' => (string) $node->getUuid(),
                'cid' => $courseId,
                'sid' => $sessionId,
                'gid' => 0,
            ]);
        }

        return null;
    }

    private function resolveCourseImageUrl(Course $course): ?string
    {
        // The course must support illustrations (it normally does).
        if (!$course instanceof ResourceIllustrationInterface) {
            return null;
        }

        try {
            // Only show an image if the course really has an uploaded illustration.
            if (!$this->illustrationRepository->hasIllustration($course)) {
                return null;
            }

            // Use a glide filter intended for course pictures if available.
            // If you don't have a specific filter yet, you can pass ''.
            return $this->illustrationRepository->getIllustrationUrl(
                $course,
                '',
                96
            );
        } catch (Throwable $e) {
            error_log('[Search] resolveCourseImageUrl: failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Adds UI-friendly fields:
     * - file icon based on extension
     * - excerpt with highlighted terms
     * - is_accessible flag (session-aware)
     *
     * Important: for question results, do NOT expose full question text.
     *
     * @param array<int, array<string, mixed>> $results
     *
     * @return array<int, array<string, mixed>>
     */
    private function decorateResultsForUi(array $results, string $queryString): array
    {
        $terms = $this->extractQueryTerms($queryString);

        foreach ($results as &$result) {
            if (!\is_array($result)) {
                continue;
            }

            $data = $result['data'] ?? [];
            if (!\is_array($data)) {
                $data = [];
            }

            $kind = (string) ($data['kind'] ?? '');
            $tool = (string) ($data['tool'] ?? '');
            $isQuestion = ('question' === $kind) || ('quiz_question' === $tool);

            $title = isset($data['title']) ? $this->normalizeDisplayText((string) $data['title']) : '';
            $data['title'] = $title;
            $fullPath = isset($data['full_path']) ? (string) $data['full_path'] : '';
            $content = isset($data['content']) ? (string) $data['content'] : '';

            if (isset($data['title']) && \is_string($data['title'])) {
                $data['title'] = html_entity_decode($data['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            if (!empty($data['quiz_title']) && \is_string($data['quiz_title'])) {
                $data['quiz_title'] = html_entity_decode($data['quiz_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $title = isset($data['title']) ? (string) $data['title'] : $title;
            $filetype = (string) ($data['filetype'] ?? '');
            $ext = $this->guessFileExtension($fullPath, $title);
            $data['file_ext'] = $ext;
            $data['file_icon'] = $this->guessFileIconMdi($ext, $filetype);
            $data['thumbnail_icon'] = $this->guessFileThumbnailIconMdi($ext, $filetype);
            if ('document' !== $kind) {
                $ext = '';
                $data['file_ext'] = '';
                $data['file_icon'] = $data['thumbnail_icon'] = match ($kind) {
                    'quiz', 'question' => 'mdi-file-document-outline',
                    'learnpath' => 'mdi-book-open-page-variant-outline',
                    default => 'mdi-file-document-outline',
                };
            }

            // Build excerpt safely.
            if ($isQuestion) {
                // Use quiz title as the main visible title if available.
                if (!empty($data['quiz_title'])) {
                    $data['title'] = $this->normalizeDisplayText((string) $data['quiz_title']);
                }

                // Show only a tiny context around the match, never the full question content.
                $data['excerpt_html'] = $this->buildSafeQuestionExcerptHtml($content, $terms, 3);
            } else {
                $data['excerpt_html'] = $this->buildExcerptHtml($content, $terms, 220);
            }

            $data['thumbnail_url'] = $this->resolveSearchResultThumbnailUrl($data, $ext, $filetype);
            $data['thumbnail_source'] = '' !== (string) $data['thumbnail_url']
                ? $this->resolveSearchResultThumbnailSource($data, $ext, $filetype)
                : 'icon';

            $result['data'] = $data;
        }

        return $results;
    }

    /**
     * Builds a safe excerpt for question-like content:
     * show only a few words around the first matched term, with <mark> highlight.
     * Never returns the full text.
     *
     * @param string   $content     Raw indexed content (question text may be here)
     * @param string[] $terms       Query terms
     * @param int      $radiusWords Number of words before/after the match
     */
    private function buildSafeQuestionExcerptHtml(string $content, array $terms, int $radiusWords = 3): string
    {
        $plain = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = trim($plain);

        if ('' === $plain || empty($terms)) {
            return '';
        }

        $lower = mb_strtolower($plain, 'UTF-8');

        $matchPos = null;
        $matchedTerm = null;

        foreach ($terms as $t) {
            $t = trim((string) $t);
            if ('' === $t) {
                continue;
            }
            $p = mb_stripos($lower, mb_strtolower($t, 'UTF-8'), 0, 'UTF-8');
            if (false !== $p) {
                $matchPos = (int) $p;
                $matchedTerm = $t;

                break;
            }
        }

        if (null === $matchPos || null === $matchedTerm) {
            // If we cannot locate a match safely, do not reveal anything.
            return '';
        }

        // Split into words, find the word index that contains the match.
        $words = preg_split('/\s+/u', $plain) ?: [];
        if (empty($words)) {
            return '';
        }

        $charCount = 0;
        $matchWordIndex = 0;

        foreach ($words as $i => $w) {
            $wLen = mb_strlen($w, 'UTF-8');
            // Approximate char span with 1 whitespace between words.
            $spanStart = $charCount;
            $spanEnd = $charCount + $wLen;

            if ($matchPos >= $spanStart && $matchPos <= $spanEnd) {
                $matchWordIndex = (int) $i;

                break;
            }

            $charCount = $spanEnd + 1;
        }

        $start = max(0, $matchWordIndex - $radiusWords);
        $end = min(\count($words) - 1, $matchWordIndex + $radiusWords);

        // A short question can fit entirely in the radius. Do not expose it in full.
        if (0 === $start && $end === \count($words) - 1) {
            return '';
        }

        $slice = \array_slice($words, $start, ($end - $start) + 1);
        $snippet = implode(' ', $slice);

        $escaped = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Highlight terms
        foreach ($terms as $t) {
            $t = trim((string) $t);
            if ('' === $t) {
                continue;
            }
            $pattern = '/('.preg_quote(htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '/').')/iu';
            $escaped = preg_replace($pattern, '<mark class="rounded bg-yellow-200">$1</mark>', $escaped) ?? $escaped;
        }

        if ($start > 0) {
            $escaped = '…'.$escaped;
        }
        if ($end < (\count($words) - 1)) {
            $escaped .= '…';
        }

        return $escaped;
    }

    /**
     * Normalize a UI text field coming from the index.
     * It may contain HTML entities (e.g. &eacute;) depending on how it was indexed.
     */
    private function normalizeDisplayText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Extract query terms for snippet highlighting.
     *
     * @return string[] small list of tokens
     */
    private function extractQueryTerms(string $queryString): array
    {
        $q = trim($queryString);
        if ('' === $q) {
            return [];
        }

        // Remove field prefixes like t:, d:, k:, etc.
        $q = preg_replace('/\b[a-zA-Z]{1,3}:/', ' ', $q) ?? $q;

        // Remove operators and punctuation that usually appear in Xapian queries.
        $q = str_replace(['"', "'", '(', ')', '[', ']', '{', '}', '+', '-', '*', '~', '^', ':'], ' ', $q);

        $parts = preg_split('/\s+/', $q) ?: [];

        $stop = [
            'and', 'or', 'not', 'near', 'adj',
        ];

        $out = [];
        foreach ($parts as $p) {
            $p = mb_strtolower(trim($p), 'UTF-8');
            if ('' === $p) {
                continue;
            }
            if (\in_array($p, $stop, true)) {
                continue;
            }
            if (mb_strlen($p, 'UTF-8') < 3) {
                continue;
            }
            $out[$p] = true;
            if (\count($out) >= 6) {
                break;
            }
        }

        return array_keys($out);
    }

    private function guessFileExtension(string $fullPath, string $title): string
    {
        $candidate = '' !== $fullPath ? $fullPath : $title;
        $ext = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));

        return $ext ?: '';
    }

    private function guessFileIconMdi(string $ext, string $filetype): string
    {
        $ext = strtolower(trim($ext));
        $filetype = strtolower(trim($filetype));

        // Generic kinds
        if ('folder' === $filetype) {
            return 'mdi-folder';
        }

        // Office / docs
        return match ($ext) {
            'pdf' => 'mdi-file-pdf-box',
            'doc', 'docx' => 'mdi-file-word-box',
            'xls', 'xlsx', 'ods' => 'mdi-file-excel-box',
            'ppt', 'pptx', 'odp' => 'mdi-file-powerpoint-box',
            'txt', 'md', 'log', 'csv' => 'mdi-file-document-outline',
            'html', 'htm' => 'mdi-language-html5',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff' => 'mdi-file-image',
            'mp4', 'webm', 'ogg', 'mov', 'avi', 'mkv' => 'mdi-file-video-outline',
            'mp3', 'wav', 'm4a', 'flac' => 'mdi-file-music-outline',
            'zip', 'rar', '7z', 'tar', 'gz' => 'mdi-folder-zip-outline',
            default => 'mdi-file-outline',
        };
    }

    private function guessFileThumbnailIconMdi(string $ext, string $filetype): string
    {
        $ext = strtolower(trim($ext));
        $filetype = strtolower(trim($filetype));

        if ('folder' === $filetype) {
            return 'mdi-folder';
        }

        if (\in_array($ext, ['pdf'], true)) {
            return 'mdi-file-pdf-box';
        }

        if (\in_array($ext, ['html', 'htm'], true)) {
            return 'mdi-language-html5';
        }

        if (\in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff'], true)) {
            return 'mdi-file-image';
        }

        if (\in_array($ext, ['mp4', 'webm', 'ogg', 'mov', 'avi', 'mkv'], true)) {
            return 'mdi-file-video-outline';
        }

        if (\in_array($ext, ['doc', 'docx'], true)) {
            return 'mdi-file-word-box';
        }

        if (\in_array($ext, ['xls', 'xlsx', 'ods'], true)) {
            return 'mdi-file-excel-box';
        }

        if (\in_array($ext, ['ppt', 'pptx', 'odp'], true)) {
            return 'mdi-file-powerpoint-box';
        }

        return 'mdi-file-outline';
    }

    private function resolveSearchResultThumbnailUrl(array $data, string $ext, string $filetype): string
    {
        if (($data['is_accessible'] ?? false) === true) {
            $documentThumbnailUrl = $this->resolveDocumentThumbnailUrl($data, $ext, $filetype);
            if ('' !== $documentThumbnailUrl) {
                return $documentThumbnailUrl;
            }
        }

        return (string) ($data['course_image_url'] ?? '');
    }

    private function resolveSearchResultThumbnailSource(array $data, string $ext, string $filetype): string
    {
        if (($data['is_accessible'] ?? false) === true && '' !== $this->resolveDocumentThumbnailUrl($data, $ext, $filetype)) {
            return 'document';
        }

        if ('' !== (string) ($data['course_image_url'] ?? '')) {
            return 'course';
        }

        return 'icon';
    }

    private function resolveDocumentThumbnailUrl(array $data, string $ext, string $filetype): string
    {
        if (!$this->isImageFileType($ext, $filetype)) {
            return '';
        }

        $resourceNodeId = isset($data['resource_node_id']) && '' !== (string) $data['resource_node_id']
            ? (int) $data['resource_node_id']
            : 0;

        if ($resourceNodeId <= 0) {
            return '';
        }

        /** @var ResourceNode|null $resourceNode */
        $resourceNode = $this->em->find(ResourceNode::class, $resourceNodeId);
        if (!$resourceNode || !$resourceNode->hasResourceFile()) {
            return '';
        }

        try {
            return $this->generateUrl('chamilo_core_resource_view', [
                'id' => $resourceNode->getUuid(),
                'tool' => $resourceNode->getResourceType()->getTool()->getTitle(),
                'type' => $resourceNode->getResourceType()->getTitle(),
                'cid' => (int) $data['course_id'],
                'sid' => (int) $data['session_id'],
                'gid' => 0,
                'filter' => 'editor_thumbnail',
            ]);
        } catch (Throwable $e) {
            error_log('[Search] resolveDocumentThumbnailUrl: failed: '.$e->getMessage());

            return '';
        }
    }

    private function isImageFileType(string $ext, string $filetype): bool
    {
        $ext = strtolower(trim($ext));
        $filetype = strtolower(trim($filetype));

        if ('image' === $filetype || str_contains($filetype, 'image')) {
            return true;
        }

        return \in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff'], true);
    }

    /**
     * Build a small excerpt around the first occurrence of a term.
     * Returns safe HTML with <mark> highlights.
     */
    private function buildExcerptHtml(string $content, array $terms, int $maxLen): string
    {
        $plain = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = trim($plain);

        if ('' === $plain) {
            return '';
        }

        $pos = null;

        foreach ($terms as $t) {
            $t = trim((string) $t);
            if ('' === $t) {
                continue;
            }

            $p = mb_stripos($plain, $t, 0, 'UTF-8');
            if (false !== $p) {
                $pos = (int) $p;

                break;
            }
        }

        if (null === $pos) {
            $snippet = mb_substr($plain, 0, $maxLen, 'UTF-8');
            $escaped = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return $escaped.(mb_strlen($plain, 'UTF-8') > $maxLen ? '…' : '');
        }

        $radius = (int) floor($maxLen / 2);
        $start = max(0, $pos - $radius);

        $snippet = mb_substr($plain, $start, $maxLen, 'UTF-8');
        $snippet = trim($snippet);

        $escaped = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Highlight all terms in escaped string.
        foreach ($terms as $t) {
            $t = trim((string) $t);
            if ('' === $t) {
                continue;
            }
            $pattern = '/('.preg_quote(htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '/').')/iu';
            $escaped = preg_replace($pattern, '<mark class="rounded bg-yellow-200">$1</mark>', $escaped) ?? $escaped;
        }

        if ($start > 0) {
            $escaped = '…'.$escaped;
        }
        if (($start + $maxLen) < mb_strlen($plain, 'UTF-8')) {
            $escaped .= '…';
        }

        return $escaped;
    }

    private function resolveItemsPerPage(Request $request): int
    {
        $itemsPerPage = (int) $request->query->get('itemsPerPage', (string) self::DEFAULT_RESULTS_PER_PAGE);

        if ($itemsPerPage <= 0) {
            return self::DEFAULT_RESULTS_PER_PAGE;
        }

        return min($itemsPerPage, self::MAX_RESULTS_PER_PAGE);
    }

    private function resolveRequestLanguageIso(Request $request): ?string
    {
        $lang = trim((string) $request->query->get('lang', ''));
        if ('' !== $lang) {
            return $lang;
        }

        if (\function_exists('api_get_language_isocode')) {
            $iso = (string) api_get_language_isocode();
            $iso = trim($iso);

            if ('' !== $iso) {
                return $iso;
            }
        }

        $locale = trim((string) $request->getLocale());
        if ('' !== $locale) {
            return $locale;
        }

        return null;
    }
}
