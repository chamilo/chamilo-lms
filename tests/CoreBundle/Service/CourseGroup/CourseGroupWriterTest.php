<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\CourseGroup;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CourseGroupMembershipHelper;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupSettings;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CourseGroupWriterTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private CourseGroupWriter $writer;
    private CourseGroupMembershipHelper $membership;
    private Course $course;

    /**
     * @var list<User>
     */
    private array $students = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';
        $admin = $this->getUser('admin');
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $container->get(SettingsManager::class)->updateSetting('group.allow_group_categories', 'true');

        $this->writer = $container->get(CourseGroupWriter::class);
        $this->membership = $container->get(CourseGroupMembershipHelper::class);
        $this->course = $this->createCourse('Group writer');
        foreach (range(1, 4) as $number) {
            $student = $this->createUser('group_writer_'.$number);
            self::assertInstanceOf(User::class, $student);
            $this->students[] = $student;
            $this->course->addUserAsStudent($student);
        }
        $this->getEntityManager()->persist($this->course);
        $this->getEntityManager()->flush();
    }

    public function testAGroupTakesTheSettingsOfItsCategoryAndGetsAForum(): void
    {
        $category = $this->createCategory(maxStudent: 5);

        $group = $this->createGroup($category, 9);

        self::assertSame(5, $group->getMaxStudent(), 'Not more than its category.');
        self::assertSame(CGroup::TOOL_NOT_AVAILABLE, $group->getWikiState());
        self::assertSame('public', $this->getForum($group)?->getForumGroupPublicPrivate());

        $this->writer->updateGroup(
            (int) $group->getIid(),
            'Renamed',
            'Text',
            new CourseGroupSettings(forumState: CGroup::TOOL_PRIVATE, maxStudent: 3),
        );
        $this->getEntityManager()->refresh($group);

        self::assertSame(['Renamed', 'Text', 3], [$group->getTitle(), $group->getDescription(), $group->getMaxStudent()]);
        self::assertSame($category, $group->getCategory(), 'It stays in its category when none is given.');
        self::assertSame('private', $this->getForum($group)?->getForumGroupPublicPrivate());
    }

    public function testMembersRespectTheCapacityAndTheGroupsPerUser(): void
    {
        $category = $this->createCategory(maxStudent: 0);
        $first = $this->createGroup($category, 2);
        $second = $this->createGroup($category, 0);
        $ids = $this->studentIds();
        $courseId = (int) $this->course->getId();

        $this->membership->addTutors([$ids[3]], $first, $courseId);
        $this->membership->addMembers([$ids[3], $ids[0], $ids[0], $ids[1], $ids[2]], $first, $courseId);

        self::assertSame([true, true, false, false], $this->areMembers($first), 'Two places, and none for its tutor.');
        self::assertFalse($this->membership->canJoin($ids[0], $second, $courseId), 'One group per user in the category.');
        self::assertTrue($this->membership->canJoin($ids[2], $second, $courseId));
        self::assertSame(1, $this->membership->getMaxGroupsOfOneUser((int) $category->getIid()));
        self::assertSame([$this->students[3]], $this->membership->getTutors($first));
        self::assertSame(
            [$ids[0] => ['Group'], $ids[3] => ['Group']],
            $this->membership->getGroupTitlesByUser([$ids[0], $ids[2], $ids[3]])
        );

        $this->membership->removeMembers([$ids[0]], $first, $courseId);
        self::assertSame([false, true, false, false], $this->areMembers($first));

        $this->writer->fillGroup($second, $this->course, null);
        self::assertSame([true, false, true, true], $this->areMembers($second), 'Those with no group of the category.');
    }

    public function testSubgroupsShareOutTheMembers(): void
    {
        $group = $this->createGroup(null, 0);
        $this->membership->addMembers(\array_slice($this->studentIds(), 0, 3), $group, (int) $this->course->getId());

        $this->writer->createSubgroups((int) $group->getIid(), 2, $this->course, null);

        $this->getEntityManager()->clear();
        $category = $this->getEntityManager()->getRepository(CGroupCategory::class)->findOneBy(['title' => 'Subgroups'], ['iid' => 'DESC']);
        $subgroups = $this->getEntityManager()->getRepository(CGroup::class)->findBy(['category' => $category], ['iid' => 'ASC']);
        self::assertSame([2, 1], array_map(static fn (CGroup $subgroup): int => $subgroup->getMaxStudent(), $subgroups));
        self::assertSame([2, 1], array_map(static fn (CGroup $subgroup): int => $subgroup->getMembers()->count(), $subgroups));
    }

    public function testDeletedCategoriesDoNotComeBackAndTheirGroupsStay(): void
    {
        $first = $this->createCategory();
        $second = $this->createCategory();
        $group = $this->createGroup($first, 0);
        $firstId = $first->getIid();

        $this->writer->deleteCategory($first);
        $this->writer->deleteCategory($second);

        $this->getEntityManager()->clear();
        self::assertNull($this->getEntityManager()->find(CGroupCategory::class, $firstId));
        self::assertSame(0, $this->getEntityManager()->getRepository(CGroupCategory::class)->count(['title' => 'Category']));
        $group = $this->getEntityManager()->find(CGroup::class, $group->getIid());
        self::assertNull($group?->getCategory());

        $this->writer->deleteGroup($group);
        self::assertNull($this->getForum($group));
    }

    /**
     * MySQL refuses to compare such a column with a number in an update or a deletion.
     */
    public function testForumsWithAnEmptyGroupDoNotGetInTheWay(): void
    {
        $group = $this->createGroup(null, 0);
        $other = $this->getForum($this->createGroup(null, 0));
        $other?->setForumOfGroup('');
        $this->getEntityManager()->flush();

        $this->writer->updateGroup((int) $group->getIid(), 'Renamed', '', new CourseGroupSettings(forumState: CGroup::TOOL_PRIVATE));
        self::assertSame('private', $this->getForum($group)?->getForumGroupPublicPrivate());

        $this->writer->deleteGroup($group);
        self::assertNotNull($this->getEntityManager()->getRepository(CForum::class)->find($other?->getIid()));
    }

    private function createCategory(int $maxStudent = 8): CGroupCategory
    {
        return $this->writer->createCategory(
            'Category',
            '',
            new CourseGroupSettings(wikiState: CGroup::TOOL_NOT_AVAILABLE, maxStudent: $maxStudent),
            1,
            $this->course,
            null
        );
    }

    private function createGroup(?CGroupCategory $category, int $places): CGroup
    {
        return $this->writer->createGroup('Group', (int) $category?->getIid(), $places, $this->course, null);
    }

    private function getForum(CGroup $group): ?CForum
    {
        $em = $this->getEntityManager();
        $forum = $em->getRepository(CForum::class)->findOneBy(['forumOfGroup' => (string) $group->getIid()]);
        if (null !== $forum) {
            $em->refresh($forum);
        }

        return $forum;
    }

    /**
     * @return list<int>
     */
    private function studentIds(): array
    {
        return array_map(static fn (User $student): int => (int) $student->getId(), $this->students);
    }

    /**
     * @return list<bool>
     */
    private function areMembers(CGroup $group): array
    {
        return array_map(
            fn (int $userId): bool => $this->membership->isMember($userId, $group, (int) $this->course->getId()),
            $this->studentIds()
        );
    }
}
