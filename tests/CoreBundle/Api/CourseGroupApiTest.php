<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The course groups tool: listing, forms, categories, membership, bulk actions, self-registration and CSV.
 *
 * @psalm-type Context = array{course: Course, teacher: User, alice: User, bob: User}
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class CourseGroupApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheTeacherListGetsADefaultCategory(): void
    {
        $f = $this->groupCourse('list');

        $learner = $this->fetch($f, $f['alice'], 'list');
        $this->assertSame(200, $learner['status'], json_encode($learner['data']));
        $this->assertFalse($learner['data']['canManageCourse']);
        $this->assertFalse($learner['data']['canCreateCategory']);
        $this->assertSame([], $this->categories($f), 'A learner reading the list creates nothing.');

        $result = $this->fetch($f, $f['teacher'], 'list');

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['canManageCourse']);
        $this->assertTrue($result['data']['canCreateCategory']);
        $this->assertSame((int) $f['course']->getId(), $result['data']['courseId']);
        $this->assertCount(1, $result['data']['categories']);
        $this->assertSame('Default groups', $result['data']['categories'][0]['title']);
        $this->assertFalse($result['data']['categories'][0]['canDelete'], 'The last category stays.');
    }

    public function testWithoutCategoriesTheGroupsAreListedTogetherAndNoneCanBeCreated(): void
    {
        $f = $this->groupCourse('flat');
        self::getContainer()->get(SettingsManager::class)->updateSetting('group.allow_group_categories', 'false');
        $this->createGroup($f, 'Flat', 0);

        $result = $this->fetch($f, $f['teacher'], 'list');

        $this->assertFalse($result['data']['allowCategories']);
        $this->assertFalse($result['data']['canCreateCategory']);
        $this->assertSame(['Groups'], array_column($result['data']['categories'], 'title'));
        $this->assertSame([], $this->categories($f), 'No default category is created.');
        $this->assertSame(403, $this->fetch($f, $f['teacher'], 'categories/form')['status']);
        $this->assertSame(403, $this->post($f, $f['teacher'], 'categories/form', ['title' => 'x'])['status']);
        $this->assertSame(403, $this->act($f, $f['teacher'], 'delete-category', ['categoryId' => 1])['status']);
        $this->assertSame(403, $this->act($f, $f['teacher'], 'move-category', ['categoryId' => 1, 'otherCategoryId' => 2])['status']);
    }

    public function testGroupsAreCreatedListedAndSearched(): void
    {
        $f = $this->groupCourse('create');

        $created = $this->act($f, $f['teacher'], 'create-groups', [
            'groups' => [['name' => 'Red team', 'maxStudent' => 3], ['name' => '  '], ['name' => 'Blue team']],
        ]);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $this->assertCount(2, $created['data']['affectedIds']);
        $this->assertSame('Groups created', $created['data']['message']);
        $all = $this->fetch($f, $f['teacher'], 'list');
        $this->assertSame(2, $all['data']['totalGroups']);
        $groups = $this->listed($all);
        $this->assertSame(['Blue team', 'Red team'], array_column($groups, 'title'));
        $this->assertSame('0/3', $groups[1]['membersLabel']);
        $found = $this->fetch($f, $f['teacher'], 'list', ['search' => 'red']);
        $this->assertSame(['Red team'], array_column($this->listed($found), 'title'));
    }

    public function testALearnerCannotManageGroups(): void
    {
        $f = $this->groupCourse('nomanage');
        $id = $this->createGroup($f, 'Kept');

        $actions = [
            'create-groups' => ['groups' => [['name' => 'x']]],
            'create-subgroups' => ['baseGroupId' => $id, 'numberOfGroups' => 2],
            'create-class-groups' => ['classIds' => [1]],
            'delete' => ['groupIds' => [$id]],
            'empty' => ['groupIds' => [$id]],
            'fill' => ['groupIds' => [$id]],
            'toggle-visibility' => ['groupId' => $id, 'visible' => false],
            'delete-category' => ['categoryId' => 1],
            'move-category' => ['categoryId' => 1, 'otherCategoryId' => 2],
            'remove-class-link' => ['groupId' => $id],
        ];
        foreach ($actions as $action => $body) {
            $this->assertSame(403, $this->act($f, $f['alice'], $action, $body)['status'], $action);
        }
        foreach (['overview', 'form', 'form/'.$id, $id.'/members', $id.'/tutors', 'categories/form', 'import'] as $path) {
            $this->assertSame(403, $this->fetch($f, $f['alice'], $path)['status'], $path);
        }
        $this->assertSame(403, $this->post($f, $f['alice'], 'form', ['title' => 'x'])['status']);
        $this->assertSame(403, $this->post($f, $f['alice'], 'categories/form', ['title' => 'x'])['status']);
        $this->assertSame(403, $this->post($f, $f['alice'], $id.'/members', ['selectedIds' => []])['status']);
        $this->assertNotNull($this->group($id));
    }

    public function testAnOutsiderReadsNothingAndAForeignGroupIsNotFound(): void
    {
        $f = $this->groupCourse('outside');
        $other = $this->groupCourse('outside_other');
        $foreign = $this->createGroup($other, 'Foreign');
        $admin = $this->getAdmin();

        $this->assertSame(403, $this->fetch($f, $other['alice'], 'list')['status']);
        $this->assertSame(404, $this->fetch($f, $admin, $foreign.'/detail')['status']);
        $this->assertSame(404, $this->fetch($f, $admin, 'form/'.$foreign)['status']);
        $this->assertSame(404, $this->act($f, $admin, 'delete', ['groupIds' => [$foreign]])['status']);
        $this->assertSame(404, $this->act($f, $admin, 'create-subgroups', ['baseGroupId' => $foreign, 'numberOfGroups' => 1])['status']);
        $this->assertSame(400, $this->act($f, $admin, 'toggle-visibility', ['groupId' => 0])['status']);
        $this->assertNotNull($this->group($foreign));
    }

    public function testAGroupIsSavedFromItsForm(): void
    {
        $f = $this->groupCourse('form');
        $this->fetch($f, $f['teacher'], 'list');

        $this->assertSame(400, $this->post($f, $f['teacher'], 'form', ['title' => ' '])['status']);
        $created = $this->post($f, $f['teacher'], 'form', [
            'title' => 'Green team',
            'description' => 'Gardeners',
            'maxStudent' => 4,
            'docState' => 9,
            'forumState' => -3,
            'announcementsState' => 3,
            'selfRegistrationAllowed' => true,
            'documentAccess' => 7,
        ]);

        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $id = $created['data']['groupId'];
        $group = $this->group($id);
        $this->assertSame('Green team', $group->getTitle());
        $this->assertSame(4, $group->getMaxStudent());
        $this->assertSame(CGroup::TOOL_PRIVATE, $group->getDocState(), 'An unknown state is brought back into range.');
        $this->assertSame(CGroup::TOOL_NOT_AVAILABLE, $group->getForumState());
        $this->assertSame(CGroup::TOOL_PRIVATE_BETWEEN_USERS, $group->getAnnouncementsState());
        $this->assertSame(2, $group->getDocumentAccess());
        $this->assertNotNull($group->getCategory(), 'The first category of the course by default.');

        $data = $this->fetch($f, $f['teacher'], 'form/'.$id)['data'];
        $this->assertSame('Green team', $data['title']);
        $this->assertSame('Gardeners', $data['description']);
        $this->assertTrue($data['selfRegistrationAllowed']);
        $this->assertFalse($data['linkedToClass']);
        $this->assertSame(2, $data['nextGroupNumber']);

        $updated = $this->post($f, $f['teacher'], 'form/'.$id, ['title' => 'Green', 'categoryId' => $data['categoryId']]);
        $this->assertSame(201, $updated['status'], json_encode($updated['data']));
        $this->assertSame('Green', $this->group($id)->getTitle());
        $this->assertSame(404, $this->post($f, $f['teacher'], 'form', ['title' => 'x', 'categoryId' => 999999999])['status']);
        $this->assertSame(404, $this->fetch($f, $f['teacher'], 'form', ['categoryId' => 999999999])['status']);
    }

    public function testCategoriesAreSavedMovedAndDeleted(): void
    {
        $f = $this->groupCourse('category');
        $first = $this->fetch($f, $f['teacher'], 'list')['data']['categories'][0]['id'];

        $this->assertSame(400, $this->post($f, $f['teacher'], 'categories/form', ['title' => ''])['status']);
        $this->assertSame(400, $this->post($f, $f['teacher'], 'categories/form', ['title' => 'x', 'groupsPerUser' => 11])['status']);
        $created = $this->post($f, $f['teacher'], 'categories/form', [
            'title' => 'Projects',
            'description' => 'By project',
            'groupsPerUser' => 2,
            'maxStudent' => 5,
            'selfRegistrationAllowed' => true,
        ]);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $second = $created['data']['categoryId'];

        $form = $this->fetch($f, $f['teacher'], 'categories/form/'.$second)['data'];
        $this->assertSame(['Projects', 'By project', 2, 5, true], [
            $form['title'], $form['description'], $form['groupsPerUser'], $form['maxStudent'], $form['selfRegistrationAllowed'],
        ]);
        $this->assertSame(201, $this->post($f, $f['teacher'], 'categories/form/'.$second, ['title' => 'Renamed'])['status']);
        $this->assertSame([$first, $second], $this->listedCategoryIds($f));

        $moved = $this->act($f, $f['teacher'], 'move-category', ['categoryId' => $second, 'otherCategoryId' => $first]);
        $this->assertSame(201, $moved['status'], json_encode($moved['data']));
        $this->assertSame([$second, $first], $this->listedCategoryIds($f));
        $this->assertSame(404, $this->act($f, $f['teacher'], 'move-category', ['categoryId' => $second, 'otherCategoryId' => 999999999])['status']);

        $this->assertSame(201, $this->act($f, $f['teacher'], 'delete-category', ['categoryId' => $second])['status']);
        $this->assertSame([$first], $this->listedCategoryIds($f));
        $this->assertSame(400, $this->act($f, $f['teacher'], 'delete-category', ['categoryId' => $first])['status']);
    }

    public function testMembersAndTutorsAreAssigned(): void
    {
        $f = $this->groupCourse('members');
        $id = $this->createGroup($f, 'Crew', 1);
        $stranger = $this->createUser('cg_stranger_members');
        $alice = (int) $f['alice']->getId();
        $bob = (int) $f['bob']->getId();

        $options = $this->fetch($f, $f['teacher'], $id.'/members')['data'];
        $this->assertContains($alice, array_column($options['options'], 'id'));
        $this->assertSame([], $options['selectedIds']);
        $this->assertSame(403, $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => [(int) $stranger->getId()]])['status']);
        $this->assertSame(400, $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => [$alice, $bob]])['status']);

        $saved = $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => [$alice]]);
        $this->assertSame(201, $saved['status'], json_encode($saved['data']));
        $this->assertSame([$alice], $this->memberIds($id));
        $others = [$bob, (int) $f['teacher']->getId()];
        $this->assertSame(400, $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => $others])['status']);
        $this->assertSame([$alice], $this->memberIds($id), 'A refused selection changes nobody.');
        $tutorOptions = $this->fetch($f, $f['teacher'], $id.'/tutors')['data'];
        $this->assertNotContains($alice, array_column($tutorOptions['options'], 'id'), 'A member cannot also tutor.');

        $this->assertSame(201, $this->post($f, $f['teacher'], $id.'/tutors', ['selectedIds' => [$bob]])['status']);
        $this->assertSame([$bob], $this->tutorIds($id));
        $this->assertSame(403, $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => [$bob]])['status'], 'A tutor cannot also be a member.');

        // The tutor manages the members of its own group.
        $this->assertSame(200, $this->fetch($f, $f['bob'], $id.'/members')['status']);
        $this->assertSame(201, $this->post($f, $f['bob'], $id.'/members', ['selectedIds' => []])['status']);
        $this->assertSame([], $this->memberIds($id));
        $this->assertSame(200, $this->fetch($f, $f['bob'], 'form/'.$id)['status']);
        $this->assertSame(403, $this->act($f, $f['bob'], 'delete', ['groupIds' => [$id]])['status']);
    }

    public function testBulkActionsFillEmptyHideAndDeleteGroups(): void
    {
        $f = $this->groupCourse('bulk');
        $id = $this->createGroup($f, 'Bulk', 0);

        $filled = $this->act($f, $f['teacher'], 'fill', ['groupIds' => [$id, $id, 0]]);
        $this->assertSame(201, $filled['status'], json_encode($filled['data']));
        $this->assertSame([$id], $filled['data']['affectedIds']);
        // Filling draws from the whole course, the teacher included.
        $everyone = [(int) $f['teacher']->getId(), (int) $f['alice']->getId(), (int) $f['bob']->getId()];
        $this->assertEqualsCanonicalizing($everyone, $this->memberIds($id));

        $overview = $this->fetch($f, $f['teacher'], 'overview')['data'];
        $this->assertSame(['Bulk'], array_column($overview['groups'], 'title'));
        $this->assertCount(3, $overview['groups'][0]['members']);
        $this->assertSame([], $this->fetch($f, $f['teacher'], 'overview', ['search' => 'nobody'])['data']['groups']);

        $this->assertSame(201, $this->act($f, $f['teacher'], 'empty', ['groupIds' => [$id]])['status']);
        $this->assertSame([], $this->memberIds($id));

        $this->assertSame(201, $this->act($f, $f['teacher'], 'toggle-visibility', ['groupId' => $id, 'visible' => false])['status']);
        $this->assertFalse((bool) $this->group($id)->getStatus());
        $this->assertSame([], $this->listed($this->fetch($f, $f['alice'], 'list')), 'A closed group is not listed to outsiders.');
        $this->assertSame(403, $this->fetch($f, $f['alice'], $id.'/detail')['status'], 'Nor can it be browsed.');
        $this->assertSame(201, $this->act($f, $f['teacher'], 'toggle-visibility', ['groupId' => $id, 'visible' => true])['status']);
        $this->assertTrue((bool) $this->group($id)->getStatus());

        $this->assertSame(201, $this->act($f, $f['teacher'], 'delete', ['groupIds' => [$id]])['status']);
        $this->assertNull($this->group($id));
    }

    public function testSubgroupsShareTheMembersOfAGroup(): void
    {
        $f = $this->groupCourse('sub');
        $id = $this->createGroup($f, 'Base', 0);
        $this->act($f, $f['teacher'], 'fill', ['groupIds' => [$id]]);

        $this->assertSame(400, $this->act($f, $f['teacher'], 'create-subgroups', ['baseGroupId' => $id])['status']);
        $result = $this->act($f, $f['teacher'], 'create-subgroups', ['baseGroupId' => $id, 'numberOfGroups' => 2]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $groups = $this->listed($this->fetch($f, $f['teacher'], 'list'));
        $subgroups = array_filter($groups, static fn (array $group): bool => str_starts_with($group['title'], 'Subgroup'));
        $this->assertCount(2, $subgroups);
        $this->assertSame(3, array_sum(array_column($subgroups, 'memberCount')), 'Every member goes to one subgroup.');
    }

    public function testALearnerRegistersAndUnregistersWhereTheGroupAllowsIt(): void
    {
        $f = $this->groupCourse('self');
        $closed = $this->createGroup($f, 'Closed', 0);
        $open = $this->post($f, $f['teacher'], 'form', [
            'title' => 'Open',
            'docState' => CGroup::TOOL_PUBLIC,
            'selfRegistrationAllowed' => true,
            'selfUnregistrationAllowed' => true,
        ])['data']['groupId'];

        $this->assertSame(403, $this->act($f, $f['alice'], 'self-register', ['groupId' => $closed])['status']);
        $this->assertSame(403, $this->act($f, $f['alice'], 'self-unregister', ['groupId' => $open])['status'], 'Not a member.');
        $detail = $this->fetch($f, $f['alice'], $open.'/detail');
        $this->assertSame(200, $detail['status'], json_encode($detail['data']));
        $this->assertTrue($detail['data']['canSelfRegister']);
        $this->assertFalse($detail['data']['canManage']);

        $joined = $this->act($f, $f['alice'], 'self-register', ['groupId' => $open]);
        $this->assertSame(201, $joined['status'], json_encode($joined['data']));
        $this->assertSame([(int) $f['alice']->getId()], $this->memberIds($open));
        $this->assertTrue($this->fetch($f, $f['alice'], $open.'/detail')['data']['canSelfUnregister']);
        $this->assertSame(201, $this->act($f, $f['alice'], 'self-unregister', ['groupId' => $open])['status']);
        $this->assertSame([], $this->memberIds($open));
    }

    public function testTheDetailShowsTheToolsOpenToTheReader(): void
    {
        $f = $this->groupCourse('detail');
        $id = $this->post($f, $f['teacher'], 'form', [
            'title' => 'Tools',
            'docState' => CGroup::TOOL_PUBLIC,
            'calendarState' => CGroup::TOOL_PRIVATE,
            'workState' => CGroup::TOOL_NOT_AVAILABLE,
        ])['data']['groupId'];
        $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => [(int) $f['alice']->getId()]]);

        $labels = fn (User $user): array => array_column($this->fetch($f, $user, $id.'/detail')['data']['tools'], 'label');

        $this->assertContains('Agenda', $labels($f['alice']));
        $this->assertNotContains('Assignments', $labels($f['teacher']));
        $outsider = $labels($f['bob']);
        $this->assertContains('Documents', $outsider);
        $this->assertNotContains('Agenda', $outsider, 'A private tool is for members.');
    }

    public function testClassesBecomeGroups(): void
    {
        $f = $this->groupCourse('class');
        $class = $this->courseClass($f);
        $this->fetch($f, $f['teacher'], 'list');

        $this->assertSame(400, $this->act($f, $f['teacher'], 'create-class-groups', ['classIds' => []])['status']);
        $this->assertSame(403, $this->act($f, $f['teacher'], 'create-class-groups', ['classIds' => [999999999]])['status']);
        $this->assertSame(403, $this->act($f, $f['alice'], 'create-class-groups', ['classIds' => [$class]])['status']);
        $result = $this->act($f, $f['teacher'], 'create-class-groups', ['classIds' => [$class], 'consistentLink' => true]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        // affectedIds are not used here: with a consistent link they are the ids of the class-group links.
        $this->assertCount(1, $result['data']['affectedIds']);
        $groups = $this->listed($this->fetch($f, $f['teacher'], 'list'));
        $this->assertSame(['Class of the course'], array_column($groups, 'title'));
        $id = $groups[0]['id'];
        $this->assertSame([(int) $f['alice']->getId()], $this->memberIds($id));
        $this->assertTrue($this->fetch($f, $f['teacher'], 'form/'.$id)['data']['linkedToClass']);
        $locked = $this->post($f, $f['teacher'], $id.'/members', ['selectedIds' => []]);
        $this->assertSame(403, $locked['status'], 'The class decides the members.');
        $this->assertSame(201, $this->act($f, $f['teacher'], 'remove-class-link', ['groupId' => $id])['status']);
        $this->assertFalse($this->fetch($f, $f['teacher'], 'form/'.$id)['data']['linkedToClass']);
    }

    public function testGroupsAreExportedAndImportedAsCsv(): void
    {
        $f = $this->groupCourse('csv');
        // The import puts the groups in a category, and refuses a course that has none.
        $this->assertSame(201, $this->post($f, $f['teacher'], 'categories/form', ['title' => 'Groups'])['status']);
        $this->createGroup($f, 'Exported', 0);

        $csv = $this->download($f, $f['teacher'], 'csv');
        $this->assertSame(200, $csv['status']);
        $this->assertStringContainsString('Exported', $csv['content']);
        $this->assertSame(403, $this->download($f, $f['alice'], 'csv')['status']);
        $this->assertSame(200, $this->download($f, $f['teacher'], 'xlsx')['status']);
        $pdf = $this->download($f, $f['teacher'], 'pdf');
        $this->assertStringStartsWith('%PDF', $pdf['content']);

        $this->assertSame(400, $this->import($f, $f['teacher'], null)['status']);
        // The exported file, with the group under another name. The columns are separated by commas.
        $rows = str_replace('Exported', 'Imported', $csv['content']);
        $this->assertSame(403, $this->import($f, $f['alice'], $rows)['status']);
        $result = $this->import($f, $f['teacher'], $rows);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame(['Imported'], $result['data']['result']['added']['group']);
        $titles = array_column($this->listed($this->fetch($f, $f['teacher'], 'list')), 'title');
        $this->assertContains('Imported', $titles);
        $this->assertContains('Exported', $titles);
    }

    public function testACourseOpenToThePlatformStillKeepsItsGroupsToItsMembers(): void
    {
        $f = $this->groupCourse('open');
        $stranger = $this->createUser('cg_stranger_open');
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $f['course']->getId());
        $course->setVisibility(Course::OPEN_PLATFORM);
        $em->flush();

        $this->assertSame(403, $this->fetch($f, $stranger, 'list')['status']);
    }

    public function testGroupsOfTheBaseCourseAreNotTheGroupsOfAForeignSession(): void
    {
        $f = $this->groupCourse('session');
        $session = $this->createSession('cg foreign session');

        $this->assertSame(403, $this->fetch($f, $this->getAdmin(), 'list', ['sid' => $session->getId()])['status']);
    }

    /**
     * @return Context
     */
    private function groupCourse(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Groups '.$prefix);
        $teacher = $this->createUser('cg_teacher_'.$prefix);
        $alice = $this->createUser('cg_alice_'.$prefix);
        $bob = $this->createUser('cg_bob_'.$prefix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($alice);
        $course->addUserAsStudent($bob);
        $courseRepo->update($course);
        // Off on a new platform; most of the tool is about categories.
        self::getContainer()->get(SettingsManager::class)->updateSetting('group.allow_group_categories', 'true');

        return ['course' => $course, 'teacher' => $teacher, 'alice' => $alice, 'bob' => $bob];
    }

    /**
     * @param Context $f
     */
    private function courseClass(array $f): int
    {
        $em = $this->getEntityManager();
        $em->clear();
        $class = (new Usergroup())->setTitle('Class of the course')->setDescription('')->setGroupType(Usergroup::NORMAL_CLASS);
        $class->setCreator($this->getAdmin());
        $class->addAccessUrl($this->getAccessUrl());
        $em->persist($class);
        $em->persist((new UsergroupRelCourse())->setUsergroup($class)->setCourse($em->find(Course::class, $f['course']->getId())));
        $member = (new UsergroupRelUser())->setUsergroup($class)->setRelationType(0);
        $member->setUser($em->find(User::class, $f['alice']->getId()));
        $em->persist($member);
        $em->flush();

        return (int) $class->getId();
    }

    /**
     * @param Context $f
     */
    private function createGroup(array $f, string $name, int $max = 0): int
    {
        $result = $this->act($f, $f['teacher'], 'create-groups', ['groups' => [['name' => $name, 'maxStudent' => $max]]]);
        $this->assertSame(201, $result['status'], json_encode($result['data']));

        return $result['data']['affectedIds'][0];
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $query
     *
     * @return Result
     */
    private function fetch(array $f, User $user, string $path, array $query = []): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/course-groups/'.$path.'?'.http_build_query($query + ['cid' => $f['course']->getId()]),
        );

        return $this->decoded($response->getStatusCode(), $response->getContent(false));
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function post(array $f, User $user, string $path, array $body): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/course-groups/'.$path.'?cid='.$f['course']->getId(),
            [
                'headers' => ['Content-Type' => 'application/ld+json'],
                'body' => json_encode($body, JSON_THROW_ON_ERROR),
            ],
        );

        return $this->decoded($response->getStatusCode(), $response->getContent(false));
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function act(array $f, User $user, string $action, array $body): array
    {
        return $this->post($f, $user, 'actions/'.$action, $body);
    }

    /**
     * @return Result
     */
    private function decoded(int $status, string $content): array
    {
        return ['status' => $status, 'data' => json_decode($content, true) ?? []];
    }

    /**
     * @param Context $f
     *
     * @return array{status: int, content: string}
     */
    private function download(array $f, User $user, string $format): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('GET', '/api/course-groups/export.'.$format.'?cid='.$f['course']->getId());
        $status = $response->getStatusCode();

        return ['status' => $status, 'content' => 200 === $status ? (string) $client->getKernelBrowser()->getInternalResponse()->getContent() : ''];
    }

    /**
     * @param Context $f
     *
     * @return Result
     */
    private function import(array $f, User $user, ?string $csv): array
    {
        $files = [];
        if (null !== $csv) {
            $path = tempnam(sys_get_temp_dir(), 'groups');
            file_put_contents($path, $csv);
            $files['file'] = new UploadedFile($path, 'groups.csv', 'text/csv', null, true);
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/course-groups/import?cid='.$f['course']->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['parameters' => [], 'files' => $files],
            ],
        );

        return $this->decoded($response->getStatusCode(), $response->getContent(false));
    }

    /**
     * @param Result $result
     *
     * @return list<array<string, mixed>>
     */
    private function listed(array $result): array
    {
        $this->assertSame(200, $result['status'], json_encode($result['data']));

        return array_merge(...array_column($result['data']['categories'], 'groups'), ...[[]]);
    }

    /**
     * @param Context $f
     *
     * @return list<int>
     */
    private function listedCategoryIds(array $f): array
    {
        return array_column($this->fetch($f, $f['teacher'], 'list')['data']['categories'], 'id');
    }

    /**
     * @param Context $f
     *
     * @return CGroupCategory[]
     */
    private function categories(array $f): array
    {
        $this->getEntityManager()->clear();
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());

        return $this->getEntityManager()->getRepository(CGroupCategory::class)->getResourcesByCourse($course)->getQuery()->getResult();
    }

    private function group(int $id): ?CGroup
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(CGroup::class, $id);
    }

    /**
     * @return list<int>
     */
    private function memberIds(int $groupId): array
    {
        $this->getEntityManager()->clear();
        $relations = $this->getEntityManager()->getRepository(CGroupRelUser::class)->findBy(['group' => $groupId]);

        return array_values(array_map(static fn (CGroupRelUser $relation): int => (int) $relation->getUser()->getId(), $relations));
    }

    /**
     * @return list<int>
     */
    private function tutorIds(int $groupId): array
    {
        $this->getEntityManager()->clear();
        $relations = $this->getEntityManager()->getRepository(CGroupRelTutor::class)->findBy(['group' => $groupId]);

        return array_values(array_map(static fn (CGroupRelTutor $relation): int => (int) $relation->getUser()->getId(), $relations));
    }
}
