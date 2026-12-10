<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\SearchController;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Tool;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CoreBundle\Security\CourseStudentAccessChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Uid\Uuid;

final class SearchResultPreparationTest extends TestCase
{
    public function testIndexedNodeMatchesReferenceAndAmbiguousLegacyHitsFailClosed(): void
    {
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(SearchController::class, 'resolveIndexedNodeId');
        $refs = ['byDoc' => [10 => [7 => true], 12 => [7 => true, 8 => true]], 'byNode' => [7 => true, 8 => true]];

        self::assertSame(7, $method->invoke($controller, ['doc_id' => 10, 'data' => []], $refs));
        self::assertSame(7, $method->invoke($controller, ['doc_id' => 10, 'data' => ['resource_node_id' => '7']], $refs));
        self::assertNull($method->invoke($controller, ['doc_id' => 10, 'data' => ['resource_node_id' => '8']], $refs));
        self::assertNull($method->invoke($controller, ['doc_id' => 11, 'data' => ['resource_node_id' => '7']], $refs));
        self::assertSame(7, $method->invoke($controller, ['doc_id' => 12, 'data' => ['resource_node_id' => '7']], $refs));
        self::assertSame(8, $method->invoke($controller, ['doc_id' => 12, 'data' => ['resource_node_id' => '8']], $refs));
        self::assertNull($method->invoke($controller, ['doc_id' => 12, 'data' => ['resource_node_id' => '9']], $refs));
        self::assertNull($method->invoke($controller, ['doc_id' => 12, 'data' => []], $refs));
        $refs['byDoc'][14] = [0 => true, 7 => true];
        self::assertNull($method->invoke($controller, ['doc_id' => 14, 'data' => ['resource_node_id' => '7']], $refs));
        self::assertSame(9, $method->invoke($controller, ['doc_id' => 13, 'data' => ['resource_node_id' => '9']], $refs));
    }

    public function testInvalidHitsDoNotPreventValidDocumentsAndCopiesRemainDistinct(): void
    {
        [$first, $firstDocument] = $this->document(21, 13, 'First course', true);
        [$second, $secondDocument] = $this->document(22, 14, 'Second course', true);
        [$unlinked, $unlinkedDocument] = $this->document(23, 15, 'Unlinked course', true, false);
        [$controller, $request] = $this->controller(
            [21 => $first, 22 => $second, 23 => $unlinked],
            [21 => $firstDocument, 22 => $secondDocument, 23 => $unlinkedDocument],
            true,
        );
        $hits = [
            $this->hit(1, 1), // Broken ORM proxy/lookup.
            $this->hit(2, 21, ['course_id' => '999', 'is_accessible' => false]),
            $this->hit(3, 21), // Duplicate hit, same live resource and context.
            $this->hit(4, 22), // Same title, different course: keep it.
            $this->hit(5, 23), // No navigation context, even for an administrator.
            $this->hit(6, 404),
            ['doc_id' => 7, 'data' => 'invalid'],
        ];
        $results = $this->prepare($controller, $hits, false, $request);

        self::assertSame([2, 4], array_column($results, 'doc_id'));
        self::assertSame(['First course', 'Second course'], array_column(array_column($results, 'data'), 'course_title'));
        foreach ($results as $result) {
            self::assertTrue($result['data']['is_accessible']);
            self::assertStringContainsString('cid='.$result['data']['course_id'], $result['data']['open_url']);
        }
    }

    public function testReusedIndexIdsResolveToCurrentDocuments(): void
    {
        [$old, $oldDocument] = $this->document(2844, 14, 'Old course', true);
        [$otherOld, $otherOldDocument] = $this->document(2845, 14, 'Old course', true);
        [$first, $firstDocument] = $this->document(7963, 13, 'English for beginners', true);
        [$second, $secondDocument] = $this->document(7964, 13, 'English for beginners', true);
        $references = [
            'byDoc' => [765 => [2844 => true, 7963 => true], 766 => [2845 => true, 7964 => true]],
            'byNode' => [2844 => true, 2845 => true, 7963 => true, 7964 => true],
        ];
        [$controller, $request] = $this->controller(
            [2844 => $old, 2845 => $otherOld, 7963 => $first, 7964 => $second],
            [2844 => $oldDocument, 2845 => $otherOldDocument, 7963 => $firstDocument, 7964 => $secondDocument],
            true,
        );
        $hits = [$this->hit(765, 7963), $this->hit(766, 7964)];
        foreach ([false, true] as $showUnlinked) {
            $results = $this->prepare($controller, $hits, $showUnlinked, $request, $references);
            self::assertSame([765, 766], array_column($results, 'doc_id'));
            self::assertSame(['7963', '7964'], array_column(array_column($results, 'data'), 'resource_node_id'));
            foreach ($results as $result) {
                self::assertSame('English for beginners', $result['data']['course_title']);
                self::assertTrue($result['data']['is_accessible']);
                self::assertStringContainsString('cid=13', $result['data']['open_url']);
            }
        }
    }

    public function testRestrictedSettingAndContextRolesAreIsolated(): void
    {
        [$visible, $visibleDocument] = $this->document(21, 13, 'Visible course', true);
        [$hidden, $hiddenDocument] = $this->document(22, 14, 'Restricted course', false);
        [$controller, $request, $user, $stack, $storage] = $this->controller(
            [21 => $visible, 22 => $hidden],
            [21 => $visibleDocument, 22 => $hiddenDocument],
            false,
        );
        $previousRoles = [ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER];
        $user->addTemporaryRole($previousRoles[0]);
        $previousToken = $storage->getToken();
        $hits = [$this->hit(2, 21), $this->hit(3, 22, ['is_accessible' => true, 'open_url' => 'https://example.invalid/'])];
        $results = $this->prepare($controller, $hits, false, $request);
        self::assertSame([2], array_column($results, 'doc_id'));

        $results = $this->prepare($controller, $hits, true, $request);
        self::assertSame([2, 3], array_column($results, 'doc_id'));
        $restricted = $results[1]['data'];
        self::assertFalse($restricted['is_accessible']);
        self::assertNull($restricted['open_url']);
        self::assertArrayNotHasKey('content', $restricted);
        self::assertSame($previousRoles, $user->getTemporaryRoles());
        self::assertSame($previousToken, $storage->getToken());
        self::assertSame($request, $stack->getCurrentRequest());
    }

    public function testShortQuestionIsNotDisclosedInFull(): void
    {
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(SearchController::class, 'buildSafeQuestionExcerptHtml');
        self::assertSame('', $method->invoke($controller, 'What is Firefox?', ['Firefox']));
        $excerpt = $method->invoke($controller, 'This is a long question with Firefox in the middle and several additional words at the end.', ['Firefox']);
        self::assertStringContainsString('<mark', $excerpt);
        self::assertStringNotContainsString('several additional words at the end', $excerpt);
    }

    public function testCourseAndSessionMustComeFromCompatibleLiveLinks(): void
    {
        $root = $this->createStub(ResourceNode::class);
        $root->method('getId')->willReturn(100);
        $courseA = $this->createStub(Course::class);
        $courseA->method('getId')->willReturn(13);
        $courseA->method('getResourceNode')->willReturn($root);
        $courseB = $this->createStub(Course::class);
        $courseB->method('getId')->willReturn(14);
        $courseB->method('getResourceNode')->willReturn($root);
        $session = $this->createStub(Session::class);
        $session->method('getId')->willReturn(7);
        $session->method('hasCourse')->willReturnCallback(static fn (Course $course): bool => 14 === $course->getId());
        $invalid = (new ResourceLink())->setCourse($courseA)->setSession($session);
        $valid = (new ResourceLink())->setCourse($courseB)->setSession($session);
        $node = $this->createStub(ResourceNode::class);
        $node->method('getResourceLinks')->willReturn(new ArrayCollection([$invalid, $valid]));
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        $contexts = (new ReflectionMethod(SearchController::class, 'resolveSearchContexts'))->invoke(
            $controller,
            $node,
            ['course_id' => '13', 'session_id' => '7'],
            new User(),
            null,
        );
        self::assertSame([[$valid, $courseB, $session]], $contexts);
    }

    public function testInventoryReconcilesLivePortalNodesWithPhysicalIndex(): void
    {
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(SearchController::class, 'collectIndexedDocuments');
        $refs = [
            'byDoc' => [10 => [21 => true, 99 => true], 12 => [22 => true], 15 => [24 => true], 16 => [25 => true], 17 => [21 => true, 99 => true], 999 => [26 => true]],
            'byNode' => [21 => true, 22 => true, 24 => true, 25 => true, 26 => true, 99 => true],
        ];
        $resources = ['document' => [21 => 101, 23 => 103, 26 => 106], 'question' => [24 => 901, 25 => 902]];
        $batches = [
            [$this->hit(10, 21), $this->hit(11, 21), $this->hit(12, 22), $this->hit(13, 23)],
            [
                $this->hit(14, 23),
                ['doc_id' => 15, 'data' => ['kind' => 'question', 'question_id' => '901']],
                $this->hit(16, 25, ['kind' => 'question', 'question_id' => '999']),
                ['doc_id' => 17, 'data' => []],
                $this->hit(18, 23, ['kind' => 'unsupported']),
            ],
        ];
        $inventory = $method->invoke($controller, $batches, $resources, $refs);
        self::assertSame([10 => 21, 13 => 23, 14 => 23, 15 => 24], $inventory);
        self::assertCount(3, array_unique($inventory));
        // An SQL-only reference, a foreign resource and stale physical hits never count.
        self::assertArrayNotHasKey(999, $inventory);
        self::assertArrayNotHasKey(12, $inventory);
        self::assertArrayNotHasKey(11, $inventory);
    }

    public function testPortalFilteringAndDeduplicationPrecedePagination(): void
    {
        [$first, $firstDocument] = $this->document(21, 13, 'Portal one', true, true, [1]);
        [$foreign, $foreignDocument] = $this->document(22, 14, 'Portal three', true, true, [3]);
        [$shared, $sharedDocument] = $this->document(23, 15, 'Shared course', true, true, [1, 3]);
        [$last, $lastDocument] = $this->document(24, 16, 'Another course', true, true, [1]);
        [$controller, $request] = $this->controller(
            [21 => $first, 22 => $foreign, 23 => $shared, 24 => $last],
            [21 => $firstDocument, 22 => $foreignDocument, 23 => $sharedDocument, 24 => $lastDocument],
            true,
        );
        $batches = [
            [$this->hit(1, 22), $this->hit(2, 21)],
            [$this->hit(3, 21), $this->hit(4, 23), $this->hit(5, 24)],
        ];
        // Include foreign candidates deliberately: live scope checks must still reject them.
        $inventory = [1 => 22, 2 => 21, 3 => 21, 4 => 23, 5 => 24];
        $refs = ['byDoc' => [], 'byNode' => []];
        $method = new ReflectionMethod(SearchController::class, 'collectPortalMatches');
        $pageOne = $method->invoke($controller, $batches, $inventory, $refs, 'search', false, $request, 1, 0, 2);
        $pageTwo = $method->invoke($controller, $batches, $inventory, $refs, 'search', false, $request, 1, 2, 2);
        $otherPortal = $method->invoke($controller, $batches, $inventory, $refs, 'search', true, $request, 3, 0, 2);
        self::assertSame(3, $pageOne['count']);
        self::assertSame(3, $pageTwo['count']);
        self::assertSame([2, 4], array_column($pageOne['results'], 'doc_id'));
        self::assertSame([5], array_column($pageTwo['results'], 'doc_id'));
        self::assertSame(2, $otherPortal['count']);
        self::assertSame([1, 4], array_column($otherPortal['results'], 'doc_id'));
    }

    public function testMatchingTotalRespectsRestrictedSettingOnEveryPage(): void
    {
        [$visible, $visibleDocument] = $this->document(21, 13, 'Visible course', true, true, [1]);
        [$hidden, $hiddenDocument] = $this->document(22, 14, 'Restricted course', false, true, [1]);
        [$foreign, $foreignDocument] = $this->document(23, 15, 'Foreign course', true, true, [3]);
        [$controller, $request] = $this->controller(
            [21 => $visible, 22 => $hidden, 23 => $foreign],
            [21 => $visibleDocument, 22 => $hiddenDocument, 23 => $foreignDocument],
            false,
        );
        $batches = [[$this->hit(1, 22), $this->hit(2, 23)], [$this->hit(3, 21)]];
        $inventory = [1 => 22, 2 => 23, 3 => 21];
        $refs = ['byDoc' => [], 'byNode' => []];
        $method = new ReflectionMethod(SearchController::class, 'collectPortalMatches');
        $hiddenPage = $method->invoke($controller, $batches, $inventory, $refs, 'search', false, $request, 1, 0, 1);
        self::assertSame(1, $hiddenPage['count']);
        self::assertSame([3], array_column($hiddenPage['results'], 'doc_id'));
        $restrictedPage = $method->invoke($controller, $batches, $inventory, $refs, 'search', true, $request, 1, 0, 1);
        self::assertSame(2, $restrictedPage['count']);
        self::assertSame([1], array_column($restrictedPage['results'], 'doc_id'));
        self::assertFalse($restrictedPage['results'][0]['data']['is_accessible']);
        self::assertNull($restrictedPage['results'][0]['data']['open_url']);
        self::assertArrayNotHasKey('content', $restrictedPage['results'][0]['data']);
        $nextPage = $method->invoke($controller, $batches, $inventory, $refs, 'search', true, $request, 1, 1, 1);
        self::assertSame(2, $nextPage['count']);
        self::assertSame([3], array_column($nextPage['results'], 'doc_id'));
    }

    public function testUnknownMultiUrlHostCannotFallbackToAnotherPortal(): void
    {
        $portal = $this->createStub(AccessUrl::class);
        $portal->method('getId')->willReturn(3);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('count')->willReturn(2);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria) => ['url' => 'https://portal-three.example.org/'] === $criteria ? $portal : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(AccessUrl::class)->willReturn($repository);
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(SearchController::class, 'em'))->setValue($controller, $em);
        $method = new ReflectionMethod(SearchController::class, 'resolveSearchPortalId');
        self::assertSame(3, $method->invoke($controller, Request::create('https://portal-three.example.org/search/ui?access_url_id=1')));
        $this->expectException(RuntimeException::class);
        $method->invoke($controller, Request::create('https://unregistered.example.org/search/ui'));
    }

    private function prepare(SearchController $controller, array $hits, bool $showUnlinked, Request $request, array $references = ['byDoc' => [], 'byNode' => []]): array
    {
        $prepared = (new ReflectionMethod(SearchController::class, 'prepareSearchResults'))->invoke($controller, $hits, $showUnlinked, $request, null, $references);

        return (new ReflectionMethod(SearchController::class, 'finalizeSearchResults'))->invoke($controller, $prepared, 'search');
    }

    private function hit(int $docId, int $nodeId, array $extra = []): array
    {
        return ['doc_id' => $docId, 'score' => 80, 'data' => $extra + ['resource_node_id' => (string) $nodeId, 'title' => 'Same document', 'filetype' => 'file', 'content' => 'Search text']];
    }

    private function document(int $nodeId, int $courseId, string $courseTitle, bool $published, bool $linked = true, array $portals = []): array
    {
        $root = $this->createStub(ResourceNode::class);
        $root->method('getId')->willReturn($courseId + 100);
        $course = $this->createStub(Course::class);
        $course->method('getId')->willReturn($courseId);
        $course->method('getTitle')->willReturn($courseTitle);
        $course->method('getCode')->willReturn('COURSE'.$courseId);
        $course->method('getResourceNode')->willReturn($root);
        $course->method('isHidden')->willReturn(false);
        $course->method('isPublic')->willReturn(true);
        $course->method('getVisibility')->willReturn(Course::OPEN_WORLD);
        $urls = [];
        foreach ($portals as $portalId) {
            $portal = $this->createStub(AccessUrl::class);
            $portal->method('getId')->willReturn($portalId);
            $urls[] = (new AccessUrlRelCourse())->setUrl($portal);
        }
        $course->method('getUrls')->willReturn(new ArrayCollection($urls));
        $link = (new ResourceLink())->setCourse($course)->setVisibility($published ? ResourceLink::VISIBILITY_PUBLISHED : ResourceLink::VISIBILITY_DRAFT);
        $type = (new ResourceType())->setTitle('files')->setTool((new Tool())->setTitle('document'));
        $node = $this->createStub(ResourceNode::class);
        $node->method('getId')->willReturn($nodeId);
        $node->method('getResourceType')->willReturn($type);
        $node->method('getResourceLinks')->willReturn(new ArrayCollection($linked ? [$link] : []));
        $node->method('getUuid')->willReturn(Uuid::v4());
        $node->method('hasResourceFile')->willReturn(true);
        $document = $this->createStub(CDocument::class);
        $document->method('getIid')->willReturn($nodeId);
        $document->method('getTitle')->willReturn('Same document');
        $document->method('getFiletype')->willReturn('file');
        $document->method('getFullPath')->willReturn('Same document.html');
        $document->method('getResourceNode')->willReturn($node);

        return [$node, $document];
    }

    private function controller(array $nodes, array $documents, bool $admin): array
    {
        $documentRepository = $this->createStub(EntityRepository::class);
        $documentRepository->method('findOneBy')->willReturnCallback(static fn (array $criteria) => $documents[$criteria['resourceNode']->getId()] ?? null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([[CDocument::class, $documentRepository]]);
        $em->method('find')->willReturnCallback(static function (string $class, mixed $id) use ($nodes) {
            if (1 === $id) {
                throw new RuntimeException('Invalid indexed resource');
            }

            return $nodes[$id] ?? null;
        });
        $request = Request::create('/search/ui?q=search&cid=99&lp_item_id=123');
        $stack = new RequestStack();
        $stack->push($request);
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn('false');
        $user = new User();
        $user->setUsername('search-test-user');
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken($user, 'main', ['ROLE_USER']));
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static function (mixed $attribute, mixed $subject = null) use ($admin, $stack, $user): bool {
            if ('ROLE_ADMIN' === $attribute) {
                return $admin;
            }
            if ($subject instanceof ResourceNode) {
                self::assertSame(13, $stack->getCurrentRequest()->query->getInt('cid'));
                self::assertFalse($stack->getCurrentRequest()->query->has('lp_item_id'));
                self::assertNotContains(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER, $user->getRoles());
            }

            return true;
        });
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/r/document/files/'.$parameters['id'].'/view?'.http_build_query(['cid' => $parameters['cid'], 'sid' => $parameters['sid']]));
        $controller = (new ReflectionClass(SearchController::class))->newInstanceWithoutConstructor();
        foreach ([
            'em' => $em,
            'settingsManager' => $settings,
            'courseAccessResolver' => new CourseAccessResolver($settings, new CourseStudentAccessChecker($settings)),
            'requestStack' => $stack,
            'tokenStorage' => $storage,
        ] as $property => $value) {
            (new ReflectionProperty(SearchController::class, $property))->setValue($controller, $value);
        }
        $container = new Container();
        $container->set('router', $router);
        $container->set('security.token_storage', $storage);
        $container->set('security.authorization_checker', $checker);
        $controller->setContainer($container);

        return [$controller, $request, $user, $stack, $storage];
    }
}
