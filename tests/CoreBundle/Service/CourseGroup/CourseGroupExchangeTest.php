<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\CourseGroup;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as CourseSession;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupExchange;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupSettings;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Repository\CGroupCategoryRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CourseGroupExchangeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private CourseGroupExchange $exchange;
    private CourseGroupWriter $writer;
    private Course $course;
    private CGroupCategory $category;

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

        $this->exchange = $container->get(CourseGroupExchange::class);
        $this->writer = $container->get(CourseGroupWriter::class);
        $this->course = $this->createCourse('Group exchange');
        $this->course->addUserAsStudent($this->createUser('group_exchange_in'));
        $this->createUser('group_exchange_out');
        $this->getEntityManager()->persist($this->course);
        $this->getEntityManager()->flush();

        $this->category = $this->writer->createCategory(
            'Teams',
            '',
            new CourseGroupSettings(docState: CGroup::TOOL_PRIVATE, wikiState: CGroup::TOOL_NOT_AVAILABLE, maxStudent: 0),
            1,
            $this->course,
            null
        );
        foreach (['Red', 'Blue', 'Green'] as $title) {
            $this->writer->createGroup($title, (int) $this->category->getIid(), 0, $this->course, null);
        }
        $this->getEntityManager()->clear();
        $this->course = $this->getEntityManager()->find(Course::class, $this->course->getId());
    }

    public function testTheToolsOfACategoryCanBePrivate(): void
    {
        $category = $this->getEntityManager()->find(CGroupCategory::class, $this->category->getIid());

        self::assertSame(CGroup::TOOL_PRIVATE, $category->getDocState());
        self::assertSame(CGroup::TOOL_NOT_AVAILABLE, $category->getWikiState());
        self::assertSame(CGroup::TOOL_PUBLIC, $category->getForumState());
    }

    public function testEveryGroupIsExportedOrOnlyTheOneAskedFor(): void
    {
        self::assertEqualsCanonicalizing(['Red', 'Blue', 'Green'], array_column($this->exportedRows(), 'group'));

        $group = $this->findGroup('Blue');
        self::assertSame(['Blue'], array_column($this->exportedRows($group), 'group'));
        self::assertSame(2, $this->exportedRows($group)[0]['doc_state']);
    }

    public function testWhatIsExportedCanBeImported(): void
    {
        $rows = $this->exchange->export($this->course, null);
        $header = array_shift($rows);
        $rows = array_map(static fn (array $row): array => array_combine($header, array_map('strval', $row)), $rows);

        $result = $this->exchange->import($rows, true, $this->course, null);

        self::assertSame(['updated'], array_keys($result));
        self::assertEqualsCanonicalizing(['Red', 'Blue', 'Green'], $result['updated']['group']);
        self::assertSame(CGroup::TOOL_PRIVATE, $this->findGroup('Red')->getDocState());
    }

    public function testTheGroupsThatAreNotInTheFileAreDeletedWhenAsked(): void
    {
        $this->exchange->import([['category' => 'Teams', 'group' => 'Red']], false, $this->course, null);
        self::assertCount(3, $this->titles(CGroupRepository::class));

        $this->writer->createCategory('Old', '', new CourseGroupSettings(), 1, $this->course, null);
        $result = $this->exchange->import(
            [['category' => 'Teams', 'group' => 'Red'], ['category' => 'Teams', 'group' => 'New', 'doc_state' => '0']],
            true,
            $this->course,
            null
        );

        self::assertEqualsCanonicalizing(['Red', 'New'], $this->titles(CGroupRepository::class));
        self::assertNotContains('Old', $this->titles(CGroupCategoryRepository::class));
        self::assertContains('Teams', $this->titles(CGroupCategoryRepository::class), 'Its groups are in the file.');
        self::assertEqualsCanonicalizing(['Blue', 'Green'], $result['deleted']['group']);
        self::assertSame(CGroup::TOOL_NOT_AVAILABLE, $this->findGroup('New')->getDocState());
    }

    public function testRowsWithoutTheColumnsDeleteNothing(): void
    {
        try {
            $this->exchange->import([['category;group' => 'Teams;Red']], true, $this->course, null);
            self::fail('The rows have neither categories nor groups.');
        } catch (InvalidArgumentException) {
            self::assertCount(3, $this->titles(CGroupRepository::class));
            self::assertContains('Teams', $this->titles(CGroupCategoryRepository::class));
        }
    }

    public function testASessionDoesNotDeleteTheGroupsOfTheCourse(): void
    {
        $session = $this->createSession('Group exchange');
        $session->addCourse($this->course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $category = $this->writer->createCategory('Of the session', '', new CourseGroupSettings(), 1, $this->course, $session);
        $this->writer->createGroup('Of the session', (int) $category->getIid(), 0, $this->course, $session);

        $result = $this->exchange->import([['category' => '', 'group' => 'Another']], true, $this->course, $session);

        self::assertSame(['group' => ['Of the session']], $result['deleted']);
        self::assertEqualsCanonicalizing(['Red', 'Blue', 'Green'], $this->titles(CGroupRepository::class));
        self::assertContains('Another', $this->titles(CGroupRepository::class, $session));
        self::assertContains('Teams', $this->titles(CGroupCategoryRepository::class));
    }

    public function testOnlyTheUsersOfTheCourseJoinTheGroup(): void
    {
        $result = $this->exchange->import(
            [['category' => 'Teams', 'group' => 'Red', 'students' => 'group_exchange_in, group_exchange_out,nobody']],
            false,
            $this->course,
            null
        );

        self::assertCount(1, $result['error']);
        self::assertSame('group_exchange_in', $this->exportedRows($this->findGroup('Red'))[0]['students']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportedRows(?CGroup $group = null): array
    {
        $rows = $this->exchange->export($this->course, null, $group, true);
        $header = array_shift($rows);

        return array_map(static fn (array $row): array => array_combine($header, $row), $rows);
    }

    private function findGroup(string $title): CGroup
    {
        $groups = self::getContainer()->get(CGroupRepository::class)->getResourcesByCourse($this->course)->getQuery()->getResult();
        foreach ($groups as $group) {
            if ($title === $group->getTitle()) {
                $this->getEntityManager()->refresh($group);

                return $group;
            }
        }

        self::fail("There is no group $title.");
    }

    /**
     * @param class-string<CGroupCategoryRepository|CGroupRepository> $repository
     *
     * @return list<string>
     */
    private function titles(string $repository, ?CourseSession $session = null): array
    {
        $resources = self::getContainer()->get($repository)->getResourcesByCourse($this->course, $session)->getQuery()->getResult();

        return array_values(array_map(static fn (CGroup|CGroupCategory $resource): string => (string) $resource->getTitle(), $resources));
    }
}
