<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use Chamilo\CoreBundle\DataProvider\Extension\GroupContextQueryExtension;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The extension keeps the resources of the group in the request ("gid") and, outside a group, the ones that no group
 * owns. It must give each resource once, and it must not rely on a DISTINCT to do it: the resources carry text columns
 * that Oracle stores as CLOB, and a DISTINCT over them is refused there.
 */
final class GroupContextQueryExtensionTest extends KernelTestCase
{
    #[DataProvider('resources')]
    public function testAGroupAsksForALinkOfTheResourceNotForAJoinThatNeedsADistinct(string $class): void
    {
        $queryBuilder = $this->scopedQuery($class, 7);
        $dql = $queryBuilder->getDQL();

        self::assertStringNotContainsString('DISTINCT', $dql, 'The links of a node are asked as EXISTS, not joined.');
        self::assertStringNotContainsString('.resourceLinks', $dql, 'No join on the links is left to repeat a resource.');
        self::assertMatchesRegularExpression('/EXISTS \(SELECT 1 FROM Chamilo\\\CoreBundle\\\Entity\\\ResourceLink \w+ WHERE \w+\.resourceNode = \w+ AND \(IDENTITY\(\w+\.group\) = :gid/', $dql);
        self::assertSame(7, $queryBuilder->getParameter('gid')?->getValue());
        // The query is valid for the database in use, whichever it is, and nothing exists in the group yet.
        self::assertSame([], $queryBuilder->getQuery()->getResult());
    }

    public function testAnAssignmentOfAllTheGroupsIsAlsoInTheGroupWhateverItsLink(): void
    {
        $dql = $this->scopedQuery(CStudentPublication::class, 7)->getDQL();

        self::assertMatchesRegularExpression('/\(IDENTITY\(\w+\.group\) = :gid OR \w+\.groupCategoryWorkId = :allGroupsWorkId/', $dql);
    }

    #[DataProvider('resources')]
    public function testOutsideAGroupTheResourcesWithAGroupLinkAreLeftOutWithoutADistinct(string $class): void
    {
        $queryBuilder = $this->scopedQuery($class, 0);
        $dql = $queryBuilder->getDQL();

        self::assertStringNotContainsString('DISTINCT', $dql, 'The join only keeps the rows without a group link: it repeats nothing.');
        self::assertStringContainsString('.id IS NULL', $dql);
        // The query is valid for the database in use (the fixtures hold documents with no group link).
        self::assertIsArray($queryBuilder->getQuery()->getResult());
    }

    /**
     * @return iterable<string, array{0: class-string}>
     */
    public static function resources(): iterable
    {
        yield 'a document' => [CDocument::class];

        yield 'an assignment' => [CStudentPublication::class];
    }

    /**
     * @param class-string $class
     */
    private function scopedQuery(string $class, int $gid): QueryBuilder
    {
        self::bootKernel();
        $container = self::getContainer();

        $requests = new RequestStack();
        $requests->push(Request::create('/api/resource', 'GET', ['gid' => $gid]));

        $extension = new GroupContextQueryExtension(
            $requests,
            $this->createStub(Security::class),
            $container->get(AssignmentGroupCategoryResolver::class),
        );

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine')->getManager();
        $queryBuilder = $entityManager->createQueryBuilder()->select('resource')->from($class, 'resource');
        $extension->applyToCollection($queryBuilder, new QueryNameGenerator(), $class);

        return $queryBuilder;
    }
}
