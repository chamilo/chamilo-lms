<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\ExerciseLearnpathVisibilityHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAccessChecker;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpItemViewRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * An unpublished quiz stays playable inside a lesson that contains it, and attempts are counted per learning-path
 * triple. Both rest on ids the learner can edit in the URL, so a forged id must never open a hidden quiz nor give
 * the learner a private, empty attempt counter.
 */
final class ExerciseLearnpathVisibilityHelperTest extends TestCase
{
    private const QUIZ_ID = 11;
    private const COURSE_ID = 5;
    private const USER_ID = 9;

    private CLpItemRepository $itemRepo;

    /**
     * @var list<array<int, mixed>>
     */
    private array $viewLookups = [];
    private bool $viewBelongs = true;

    protected function setUp(): void
    {
        $this->itemRepo = $this->createStub(CLpItemRepository::class);
        $this->viewLookups = [];
        $this->viewBelongs = true;
    }

    public function testNoRequestIsNotVisible(): void
    {
        $helper = $this->helper(null, $this->user());

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
    }

    public function testPlainExerciseToolRequestIsNotVisible(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->never())->method('hasPublishedQuizItem');

        $helper = $this->helper(new Request(), $this->user());

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
    }

    public function testOriginAloneWithoutIdsIsNotEnough(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->never())->method('hasPublishedQuizItem');

        $helper = $this->helper(new Request(['origin' => 'learnpath']), $this->user());

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
    }

    public function testAnonymousUserIsNotVisible(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->never())->method('hasPublishedQuizItem');

        $helper = $this->helper(new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2]), null);

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
    }

    public function testVisibleWhenLessonPublishesTheQuizAndNoItemViewIsGiven(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->once())
            ->method('hasPublishedQuizItem')
            ->with(2, 1, self::QUIZ_ID, self::COURSE_ID, null)
            ->willReturn(true)
        ;

        $helper = $this->helper(new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2]), $this->user());

        $this->assertTrue($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
        $this->assertSame([], $this->viewLookups);
    }

    public function testLegacySpellingsOfTheIdsAreAccepted(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->once())
            ->method('hasPublishedQuizItem')
            ->with(4, 3, self::QUIZ_ID, self::COURSE_ID, 77)
            ->willReturn(true)
        ;

        $helper = $this->helper(new Request(['lp_id' => 3, 'lp_item_id' => 4]), $this->user());

        $this->assertTrue($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), $this->session(77)));
    }

    public function testQuizNotPublishedInThatLessonIsNotVisible(): void
    {
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(false);

        $helper = $this->helper(new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2]), $this->user());

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
    }

    public function testForeignItemViewIsNotVisible(): void
    {
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(true);
        $this->viewBelongs = false;

        $helper = $this->helper(
            new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2, 'learnpath_item_view_id' => 8]),
            $this->user()
        );

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
        $this->assertSame([[8, 2, 1, self::COURSE_ID, null, self::USER_ID]], $this->viewLookups);
    }

    public function testBodyIdsAreReadOnlyWhenAskedTo(): void
    {
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(true);
        $request = new Request([], ['learnpath_id' => 1, 'learnpath_item_id' => 2]);

        $helper = $this->helper($request, $this->user());

        $this->assertFalse($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null));
        $this->assertTrue($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null, true));
    }

    public function testQueryWinsOverBody(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->once())
            ->method('hasPublishedQuizItem')
            ->with(2, 1, self::QUIZ_ID, self::COURSE_ID, null)
            ->willReturn(true)
        ;
        $request = new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2], ['learnpath_id' => 99, 'learnpath_item_id' => 98]);

        $helper = $this->helper($request, $this->user());

        $this->assertTrue($helper->isVisibleThroughLearnpath($this->quiz(), $this->course(), null, true));
    }

    public function testAttemptTripleIsResolvedWhenEverythingBelongs(): void
    {
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(true);

        $helper = $this->helper(
            new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2, 'learnpath_item_view_id' => 3]),
            $this->user()
        );

        $this->assertSame(
            ['lpId' => 1, 'lpItemId' => 2, 'lpItemViewId' => 3],
            $helper->resolveValidatedAttemptTriple($this->quiz(), $this->course(), null, $this->user())
        );
    }

    public function testForgedItemViewIdFallsBackToTheExerciseToolCounter(): void
    {
        // ?learnpath_item_view_id=7 on its own must not give the learner a private attempt counter.
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(true);
        $this->viewBelongs = false;

        $helper = $this->helper(
            new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2, 'learnpath_item_view_id' => 7]),
            $this->user()
        );

        $this->assertSame(
            ['lpId' => 0, 'lpItemId' => 0, 'lpItemViewId' => 0],
            $helper->resolveValidatedAttemptTriple($this->quiz(), $this->course(), null, $this->user())
        );
    }

    public function testIncompleteTripleFallsBackWithoutQueryingTheDatabase(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->never())->method('hasPublishedQuizItem');

        $helper = $this->helper(new Request(['learnpath_id' => 1, 'learnpath_item_id' => 2]), $this->user());

        $this->assertSame(
            ['lpId' => 0, 'lpItemId' => 0, 'lpItemViewId' => 0],
            $helper->resolveValidatedAttemptTriple($this->quiz(), $this->course(), null, $this->user())
        );
    }

    public function testTripleOfAnotherQuizFallsBack(): void
    {
        $this->itemRepo->method('hasPublishedQuizItem')->willReturn(false);

        $helper = $this->helper(
            new Request(['lp_id' => 1, 'lp_item_id' => 2, 'learnpath_item_view_id' => 3]),
            $this->user()
        );

        $this->assertSame(
            ['lpId' => 0, 'lpItemId' => 0, 'lpItemViewId' => 0],
            $helper->resolveValidatedAttemptTriple($this->quiz(), $this->course(), null, $this->user())
        );
    }

    public function testAttemptTripleIgnoresTheRequestBody(): void
    {
        $this->itemRepo = $this->createMock(CLpItemRepository::class);
        $this->itemRepo->expects($this->never())->method('hasPublishedQuizItem');

        $helper = $this->helper(
            new Request([], ['learnpath_id' => 1, 'learnpath_item_id' => 2, 'learnpath_item_view_id' => 3]),
            $this->user()
        );

        $this->assertSame(
            ['lpId' => 0, 'lpItemId' => 0, 'lpItemViewId' => 0],
            $helper->resolveValidatedAttemptTriple($this->quiz(), $this->course(), null, $this->user())
        );
    }

    private function helper(?Request $request, ?User $current): ExerciseLearnpathVisibilityHelper
    {
        $stack = new RequestStack();
        if (null !== $request) {
            $stack->push($request);
        }

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($current);

        return new ExerciseLearnpathVisibilityHelper(
            $stack,
            new UserHelper($security),
            $this->itemRepo,
            $this->itemViewRepository(),
            // Final classes that only getStartDenialReason() uses: ExerciseStartAvailabilityApiSecurityTest covers it.
            (new ReflectionClass(CQuizRepository::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(CidReqHelper::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(LearningPathAccessChecker::class))->newInstanceWithoutConstructor(),
        );
    }

    /**
     * CLpItemViewRepository is final, so it cannot be doubled: build the real one over a stubbed query layer that
     * records the lookup and answers with $this->viewBelongs.
     */
    private function itemViewRepository(): CLpItemViewRepository
    {
        $query = $this->createStub(Query::class);
        $query->method('getOneOrNullResult')->willReturnCallback(
            fn () => $this->viewBelongs ? ['iid' => 1] : null
        );

        $parameters = [];
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('innerJoin')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('setParameter')->willReturnCallback(
            function (string $name, mixed $value) use (&$parameters, $queryBuilder) {
                $parameters[$name] = $value;

                return $queryBuilder;
            }
        );
        $queryBuilder->method('getQuery')->willReturnCallback(function () use (&$parameters, $query) {
            $this->viewLookups[] = [
                $parameters['itemViewId'],
                $parameters['itemId'],
                $parameters['learningPathId'],
                $parameters['courseId'],
                $parameters['sessionId'] ?? null,
                $parameters['userId'],
            ];

            return $query;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(stdClass::class));
        $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        return new CLpItemViewRepository($registry);
    }

    private function user(): User
    {
        return $this->withId(new User(), self::USER_ID);
    }

    private function course(): Course
    {
        return $this->withId(new Course(), self::COURSE_ID);
    }

    private function session(int $id): Session
    {
        return $this->withId(new Session(), $id);
    }

    private function quiz(): CQuiz
    {
        $quiz = new CQuiz();
        $property = new ReflectionProperty(CQuiz::class, 'iid');
        $property->setValue($quiz, self::QUIZ_ID);

        return $quiz;
    }

    private function withId(object $entity, int $id): object
    {
        $property = new ReflectionProperty($entity::class, 'id');
        $property->setValue($entity, $id);

        return $entity;
    }
}
