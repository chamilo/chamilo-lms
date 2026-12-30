<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\AccessUrl;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourseCategory;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\AccessUrl\AccessUrlAssigner;
use Chamilo\Tests\ChamiloTestTrait;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AccessUrlAssignerTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private AccessUrlAssigner $assigner;
    private int $urlId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->assigner = self::getContainer()->get(AccessUrlAssigner::class);
        $url = (new AccessUrl())
            ->setUrl('https://assigner.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);
        $this->urlId = (int) $url->getId();
    }

    public function testUsersAreAddedOnceAndCanLogIn(): void
    {
        $ana = (int) $this->createUser('assign_ana')->getId();
        $eva = (int) $this->createUser('assign_eva')->getId();

        self::assertSame([$ana], $this->assigner->addUsersWithLogin([$ana, $ana, 99999999], $this->urlId));
        self::assertSame([], $this->assigner->addUsersWithLogin([$ana], $this->urlId));
        self::assertSame([], $this->assigner->add(AccessUrlRelUser::class, [$ana], 99999999));
        self::assertSame(1, $this->countLogins($ana));

        $changes = $this->assigner->replaceUsersWithLogin([$eva], $this->urlId);
        self::assertSame(['added' => [$eva], 'removed' => [$ana]], $changes);
        self::assertSame([$eva], $this->getIds(AccessUrlRelUser::class, 'user'));
        self::assertSame(1, $this->countLogins($eva));

        // Without the login: it is up to the administrator.
        $this->assigner->remove(AccessUrlRelUser::class, [$eva], $this->urlId);
        $leo = (int) $this->createUser('assign_leo')->getId();
        $this->assigner->add(AccessUrlRelUser::class, [$leo], $this->urlId);
        self::assertSame([$leo], $this->getIds(AccessUrlRelUser::class, 'user'));
        self::assertSame(0, $this->countLogins($leo));
    }

    public function testACourseStaysInItsOtherUrls(): void
    {
        $courseId = (int) $this->createCourse('Assign course')->getId();
        self::assertSame(1, $this->assigner->countUrls(AccessUrlRelCourse::class, $courseId));

        $this->assigner->add(AccessUrlRelCourse::class, [$courseId], $this->urlId);
        self::assertSame(2, $this->assigner->countUrls(AccessUrlRelCourse::class, $courseId));

        $this->assigner->remove(AccessUrlRelCourse::class, [$courseId], $this->urlId);
        self::assertSame(1, $this->assigner->countUrls(AccessUrlRelCourse::class, $courseId));
    }

    public function testTheSubcategoriesStayWhenTheSameListIsSavedAgain(): void
    {
        $root = $this->createCategory('ASG_ROOT', null);
        $child = $this->createCategory('ASG_CHILD', $root);
        $grandchild = $this->createCategory('ASG_GRAND', $child);
        $other = $this->createCategory('ASG_OTHER', null);
        $tree = [(int) $root->getId(), (int) $child->getId(), (int) $grandchild->getId()];

        $this->assigner->replaceCourseCategories([(int) $root->getId()], $this->urlId);
        self::assertSame($tree, $this->getIds(AccessUrlRelCourseCategory::class, 'courseCategory'));

        $this->assigner->replaceCourseCategories([(int) $root->getId()], $this->urlId);
        self::assertSame($tree, $this->getIds(AccessUrlRelCourseCategory::class, 'courseCategory'));

        $this->assigner->replaceCourseCategories([(int) $other->getId()], $this->urlId);
        self::assertSame([(int) $other->getId()], $this->getIds(AccessUrlRelCourseCategory::class, 'courseCategory'));
    }

    public function testOnlyTheKnownRelationsAreAccepted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->assigner->remove(AccessUrlRelSession::class, [1], $this->urlId);
    }

    private function createCategory(string $code, ?CourseCategory $parent): CourseCategory
    {
        $category = (new CourseCategory())->setCode($code)->setTitle($code)->setParent($parent);
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();

        return $category;
    }

    private function countLogins(int $userId): int
    {
        $this->getEntityManager()->clear();
        $url = $this->getEntityManager()->find(AccessUrl::class, $this->urlId);

        return $this->getEntityManager()->find(User::class, $userId)->getAuthSourcesByUrl($url)->count();
    }

    /**
     * @param class-string $relationClass
     *
     * @return list<int>
     */
    private function getIds(string $relationClass, string $field): array
    {
        return array_map('intval', $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(r.'.$field.')')
            ->from($relationClass, 'r')
            ->where('r.url = :url')
            ->setParameter('url', $this->urlId)
            ->orderBy('r.id')
            ->getQuery()
            ->getSingleColumnResult());
    }
}
