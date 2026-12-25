<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\LpAdvancedAccessHelper;
use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261130100000;
use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261130110000;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Repository\CLpCategoryRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use UserGroupModel;

/**
 * Tier 3 characterization tests for the UserGroupModel methods that UserGroupCharacterizationTest
 * leaves uncovered (multi-URL branches, popularity/age listings, tag search, topic deletion, ...).
 * They pin today's behaviour before the raw SQL is rewritten to DQL. All data is prefixed "ug3_".
 */
final class UserGroupTier3CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private UserGroupModel $model;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/admin/usergroups.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->createUser('ug3_creator');
        $this->model = new UserGroupModel();
    }

    public function testAStrangerIsNeitherRelatedNorMemberOfAPopulatedGroup(): void
    {
        $group = $this->group('ug3_social', Usergroup::SOCIAL_CLASS);
        $reader = $this->createUser('ug3_reader');
        $stranger = $this->createUser('ug3_stranger');
        $this->addUser($group, $reader, 0);

        $this->assertTrue($this->model->hasRelation($group->getId(), $reader->getId()));
        $this->assertFalse($this->model->hasRelation($group->getId(), $stranger->getId()));
        $this->assertTrue($this->model->is_group_member($group->getId(), $reader->getId()));
        $this->assertFalse($this->model->is_group_member($group->getId(), $stranger->getId()));
        // Adding the stranger as a reader must not be skipped because somebody else already is one.
        $this->assertSame([$group->getId() => [$stranger->getId() => 1]], $this->model->add_users_to_groups([$stranger->getId()], [$group->getId()]));
    }

    public function testGetUserGroupUsersInMultiUrlModeKeepsOnlyUsersOfTheCurrentUrl(): void
    {
        $alice = $this->createUser('ug3_alice');
        $bob = $this->createUser('ug3_bob');
        $group = $this->group('ug3_group');
        $this->addUser($group, $alice);
        $this->addUser($group, $bob);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$bob->getId()]);

        $this->model->useMultipleUrl = true;

        $this->assertEquals(1, $this->model->getUserGroupUsers($group->getId(), true));
        $list = $this->model->getUserGroupUsers($group->getId());
        $this->assertCount(1, $list);
        $this->assertSame($alice->getId(), (int) $list[0]['user_id']);
    }

    public function testGetUserGroupByCourseWithDataCountInMultiUrlModeIgnoresTheTypeAndOtherUrls(): void
    {
        $course = $this->createCourse('ug3_course');
        $mine = $this->group('ug3_mine', Usergroup::NORMAL_CLASS);
        $social = $this->group('ug3_social', Usergroup::SOCIAL_CLASS);
        $elsewhere = $this->group('ug3_elsewhere');
        foreach ([$mine, $social, $elsewhere] as $group) {
            $this->addCourse($group, $course);
        }
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$elsewhere->getId()]);

        $this->model->useMultipleUrl = true;

        // The type argument is not applied in multi-URL mode.
        $this->assertEquals(2, $this->model->getUserGroupByCourseWithDataCount($course->getId(), 0));
        $this->assertEquals(2, $this->model->getUserGroupByCourseWithDataCount($course->getId()));
        $this->assertEquals(0, $this->model->getUserGroupByCourseWithDataCount($course->getId() + 100000));
    }

    public function testGetUserGroupUsersPaginationSkipsTheFirstRows(): void
    {
        $group = $this->group('ug3_page');
        foreach (['a', 'b', 'c'] as $n) {
            $this->addUser($group, $this->createUser('ug3_p'.$n));
        }

        $this->assertCount(3, $this->model->getUserGroupUsers($group->getId()));
        $this->assertCount(1, $this->model->getUserGroupUsers($group->getId(), false, 2, 5));
        $this->assertCount(0, $this->model->getUserGroupUsers($group->getId(), false, 3, 5));
    }

    public function testGetUserGroupByCourseWithDataCountAppliesTheTypeInSingleUrlMode(): void
    {
        $course = $this->createCourse('ug3_course_type');
        foreach (['a', 'b'] as $n) {
            $this->addCourse($this->group('ug3_class_'.$n, Usergroup::NORMAL_CLASS), $course);
        }
        $this->addCourse($this->group('ug3_social_x', Usergroup::SOCIAL_CLASS), $course);

        $this->assertEquals(2, $this->model->getUserGroupByCourseWithDataCount($course->getId(), 0));
        $this->assertEquals(1, $this->model->getUserGroupByCourseWithDataCount($course->getId(), 1));
        $this->assertEquals(3, $this->model->getUserGroupByCourseWithDataCount($course->getId()));
    }

    public function testGetUsersByGroupOrdersByFirstnameWithinTheSameRelation(): void
    {
        $group = $this->group('ug3_order');
        $zed = $this->createUser('ug3_zed');
        $amy = $this->createUser('ug3_amy');
        $this->conn()->executeStatement("UPDATE user SET firstname = 'Zed' WHERE id = ?", [$zed->getId()]);
        $this->conn()->executeStatement("UPDATE user SET firstname = 'Amy' WHERE id = ?", [$amy->getId()]);
        $this->addUser($group, $zed, 0);
        $this->addUser($group, $amy, 0);

        $this->assertSame([$amy->getId(), $zed->getId()], array_keys($this->model->get_users_by_group($group->getId())));
        $this->assertSame([$amy->getId(), $zed->getId()], array_keys($this->model->get_all_users_by_group($group->getId())));
    }

    public function testSetParentGroupStoresTheRelationTypeOnInsertAndOnUpdate(): void
    {
        $parent = $this->group('ug3_parent');
        $child = $this->group('ug3_child');

        $this->model->setParentGroup($child->getId(), $parent->getId());
        $this->assertSame(1, $this->relationOfSubgroup($child));
        $this->model->setParentGroup($child->getId(), $parent->getId(), 3);
        $this->assertSame(3, $this->relationOfSubgroup($child));

        $other = $this->group('ug3_other_child');
        $this->model->setParentGroup($other->getId(), $parent->getId(), 4);
        $this->assertSame(4, $this->relationOfSubgroup($other));
        // Re-parenting one child must not touch its sibling.
        $this->assertSame(3, $this->relationOfSubgroup($child));
    }

    private function relationOfSubgroup(Usergroup $group): int
    {
        return (int) $this->conn()->fetchOne('SELECT relation_type FROM usergroup_rel_usergroup WHERE subgroup_id = ?', [$group->getId()]);
    }

    public function testGroupsByPopularityAreSocialOrderedByMemberCountAndExcludePendingRoles(): void
    {
        $users = [];
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $users[$n] = $this->createUser('ug3_u'.$n);
        }
        $big = $this->group('ug3_big', Usergroup::SOCIAL_CLASS);
        $small = $this->group('ug3_small', Usergroup::SOCIAL_CLASS);
        $class = $this->group('ug3_class', Usergroup::NORMAL_CLASS);
        $this->addUser($big, $users['a'], 1);
        $this->addUser($big, $users['b'], 0);
        $this->addUser($big, $users['c'], 3);
        $this->addUser($small, $users['a'], 2);
        $this->addUser($class, $users['a'], 0);

        $rows = $this->model->get_groups_by_popularity(100, false);

        $this->assertArrayNotHasKey($class->getId(), $rows);
        $this->assertSame(['count', 'picture', 'title', 'description', 'id'], array_keys($rows[$big->getId()]));
        // Roles 1 and 0 are counted; 3 (pending invitation) and 2 are not (so the small group is absent).
        $this->assertEquals(2, $rows[$big->getId()]['count']);
        $this->assertEquals(0, $this->memberCountOf($rows, $small->getId()));
        $mine = array_values(array_filter(array_keys($rows), fn ($id) => \in_array($id, [$big->getId(), $small->getId()], true)));
        $this->assertSame([$big->getId()], $mine);
        $this->assertCount(1, $this->model->get_groups_by_popularity(1, false));
    }

    public function testGroupsByAgeAreSocialNewestFirstAndCountTheirMembers(): void
    {
        $alice = $this->createUser('ug3_alice');
        $bob = $this->createUser('ug3_bob');
        $old = $this->group('ug3_old', Usergroup::SOCIAL_CLASS);
        $new = $this->group('ug3_new', Usergroup::SOCIAL_CLASS);
        $this->conn()->executeStatement("UPDATE usergroup SET created_at = '2020-01-01 00:00:00' WHERE id = ?", [$old->getId()]);
        $this->conn()->executeStatement("UPDATE usergroup SET created_at = '2030-01-01 00:00:00' WHERE id = ?", [$new->getId()]);
        $this->addUser($old, $alice, 1);
        $this->addUser($old, $bob, 5);
        $this->addUser($new, $alice, 1);

        $rows = $this->model->get_groups_by_age(2, false);

        $this->assertSame([$new->getId(), $old->getId()], array_keys($rows));
        $this->assertSame(['count', 'picture', 'title', 'description', 'id'], array_keys($rows[$old->getId()]));
        $this->assertEquals(2, $rows[$old->getId()]['count']);
        $this->assertEquals(1, $rows[$new->getId()]['count']);
        $this->assertCount(1, $this->model->get_groups_by_age(1, false));
    }

    public function testGetAllGroupTagsSearchesTitleDescriptionAndUrlWithinTheCurrentUrl(): void
    {
        $byTitle = $this->group('ug3_needle_title');
        $byDescription = $this->group('ug3_plain');
        $byUrl = $this->group('ug3_plain_url');
        $none = $this->group('ug3_unrelated');
        $elsewhere = $this->group('ug3_needle_elsewhere');
        $this->conn()->executeStatement("UPDATE usergroup SET description = 'about the needle' WHERE id = ?", [$byDescription->getId()]);
        $this->conn()->executeStatement("UPDATE usergroup SET url = 'http://x.test/needle' WHERE id = ?", [$byUrl->getId()]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$elsewhere->getId()]);

        $rows = $this->model->get_all_group_tags('needle');
        $this->assertEqualsCanonicalizing(
            [$byTitle->getId(), $byDescription->getId(), $byUrl->getId(), $elsewhere->getId()],
            array_keys($rows)
        );
        $this->assertSame(['id', 'title', 'description', 'url', 'picture'], array_keys($rows[$byTitle->getId()]));

        $this->model->useMultipleUrl = true;
        $this->assertEqualsCanonicalizing(
            [$byTitle->getId(), $byDescription->getId(), $byUrl->getId()],
            array_keys($this->model->get_all_group_tags('needle'))
        );
        $this->assertCount(1, $this->model->get_all_group_tags('needle', 1, 1));
        // The offset skips rows: 4 matches in this URL's scope... only 3 remain with the join, so skip 2.
        $this->assertCount(1, $this->model->get_all_group_tags('needle', 2, 10));
        $this->assertSame([], $this->model->get_all_group_tags('ug3_no_such_text'));
        $this->assertArrayNotHasKey($none->getId(), $this->model->get_all_group_tags('needle'));
    }

    public function testSearchUserGroupAjaxListsTenTitlesByPrefixAndEllipsisForMore(): void
    {
        require_once api_get_path(SYS_CODE_PATH).'inc/lib/xajax/xajax.inc.php';
        for ($i = 10; $i < 22; $i++) {
            $this->group('ug3_ajax_'.$i);
        }
        $this->group('ug3_other');

        $xml = (string) UserGroupModel::searchUserGroupAjax('ug3_ajax_')->getXML();

        $this->assertSame(10, substr_count($xml, 'add_user_to_url'));
        $this->assertStringContainsString('ug3_ajax_10', $xml);
        $this->assertStringContainsString('ug3_ajax_19', $xml);
        $this->assertStringNotContainsString('ug3_ajax_20', $xml);
        $this->assertStringContainsString('...', $xml);
        // Only the 11th row (the probe for "there is more") becomes an ellipsis, not the 12th.
        $this->assertSame(1, substr_count($xml, '...<br'));
        $this->assertStringNotContainsString('ug3_other', $xml);
        $small = (string) UserGroupModel::searchUserGroupAjax('ug3_oth')->getXML();
        $this->assertSame(1, substr_count($small, 'add_user_to_url'));
        $this->assertStringNotContainsString('...', $small);
    }

    public function testDeleteTopicMarksTheTopicAndItsRepliesOfThatGroupOnly(): void
    {
        $user = $this->createUser('ug3_poster');
        $group = $this->group('ug3_forum', Usergroup::SOCIAL_CLASS);
        $other = $this->group('ug3_forum_other', Usergroup::SOCIAL_CLASS);
        $topic = $this->message($user, $group, null);
        $reply = $this->message($user, $group, $topic);
        $unrelated = $this->message($user, $group, null);
        $foreignReply = $this->message($user, $other, $topic);

        $this->model->delete_topic($group->getId(), $topic);

        $this->assertSame(3, $this->msgType($topic));
        $this->assertSame(3, $this->msgType($reply));
        $this->assertSame(1, $this->msgType($unrelated));
        $this->assertSame(1, $this->msgType($foreignReply));
    }

    // ---------------------------------------------------------------- DQL migration, wave 3: filters, teachers, ordering

    public function testGetCountAppliesGridStyleConditionsWithLikeWildcardsAndTheUrlScope(): void
    {
        $this->group('ug3gc_ab');
        $this->group('ug3gc_xb');
        $outside = $this->group('ug3gc_zz');
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$outside->getId()]);

        foreach ([false, true] as $multi) {
            $this->model->useMultipleUrl = $multi;
            $expectedAll = $multi ? 2 : 3;
            $this->assertEquals($expectedAll, $this->countByRule('title', 'bw', 'ug3gc'), 'begins with');
            // "_" typed by the user stays a LIKE wildcard: it matches the "_" and any other character.
            $this->assertEquals($expectedAll, $this->countByRule('title', 'bw', 'ug3g_'), 'wildcard');
            $this->assertEquals(0, $this->countByRule('title', 'bw', 'ug3gcXXX'));
            $this->assertEquals(2, $this->countByRule('title', 'ew', 'b'), 'ends with');
            $this->assertEquals($multi ? 2 : 3, $this->countByRule('title', 'cn', 'ug3gc_'), 'contains');
            $this->assertEquals(1, $this->countByRule('title', 'eq', 'ug3gc_ab'), 'equal');
            $this->assertEquals($multi ? 1 : 2, $this->countByRule('title', 'ne', 'ug3gc_ab', 'ug3gc'), 'not equal combined with a prefix');
            $this->assertEquals($multi ? 1 : 2, $this->countByRule('title', 'nc', 'ab', 'ug3gc'), 'does not contain');
            $this->assertEquals($multi ? 1 : 2, $this->countByRule('title', 'bn', 'ug3gc_a', 'ug3gc'), 'does not begin with');
            $this->assertEquals($multi ? 1 : 2, $this->countByRule('title', 'en', 'ab', 'ug3gc'), 'does not end with');
            $this->assertEquals($multi ? 2 : 3, $this->countByRule('title', 'in', 'g3gc_', 'ug3gc'), 'is in');
            $this->assertEquals(0, $this->countByRule('title', 'ni', 'ug3gc', 'ug3gc'), 'is not in');
            $this->assertEquals(1, $this->countByRule('title', 'lt', 'ug3gc_b', 'ug3gc'), 'lt');
            $this->assertEquals(2, $this->countByRule('title', 'le', 'ug3gc_xb', 'ug3gc'), 'le');
            $this->assertEquals($multi ? 1 : 2, $this->countByRule('title', 'gt', 'ug3gc_ab', 'ug3gc'), 'gt');
            $this->assertEquals($multi ? 2 : 3, $this->countByRule('title', 'ge', 'ug3gc_ab', 'ug3gc'), 'ge');
        }
    }

    public function testGetCountOnlyCountsTheGroupsOfTheCurrentTeacherWhenTeachersMayManageClasses(): void
    {
        $this->setTeachersMayManageClasses();
        $teacher = $this->createUser('ug3_teacher');
        $other = $this->createUser('ug3_other_author');
        $mine = $this->group('ug3gt_mine');
        $theirs = $this->group('ug3gt_theirs');
        $this->conn()->executeStatement('UPDATE usergroup SET author_id = ? WHERE id = ?', [$teacher->getId(), $mine->getId()]);
        $this->conn()->executeStatement('UPDATE usergroup SET author_id = ? WHERE id = ?', [$other->getId(), $theirs->getId()]);

        $model = new UserGroupModel();
        $this->loginAs($teacher);
        $this->assertEquals(1, $model->get_count(new GridFilter('title', 'bw', 'ug3gt')));
        $this->assertEquals(0, $model->get_count(new GridFilter('title', 'eq', 'ug3gt_theirs')));
        $model->useMultipleUrl = true;
        $this->assertEquals(1, $model->get_count(new GridFilter('title', 'bw', 'ug3gt')));
        $this->assertEquals(1, $model->get_count());

        // A platform administrator sees every group, whoever wrote it.
        $this->loginAs($this->getAdmin());
        $model->useMultipleUrl = false;
        $this->assertEquals(2, $model->get_count(new GridFilter('title', 'bw', 'ug3gt')));
        $model->useMultipleUrl = true;
        $this->assertEquals(2, $model->get_count(new GridFilter('title', 'bw', 'ug3gt')));
    }

    public function testGetUsergroupsPaginationScopesToTheUrlAndTheTeacherAndOrdersByTitle(): void
    {
        $this->setTeachersMayManageClasses();
        $teacher = $this->createUser('ug3_teacher');
        $b = $this->group('ug3gp_b');
        $a = $this->group('ug3gp_a');
        $c = $this->group('ug3gp_c');
        $outside = $this->group('ug3gp_d');
        foreach ([$a, $b] as $group) {
            $this->conn()->executeStatement('UPDATE usergroup SET author_id = ? WHERE id = ?', [$teacher->getId(), $group->getId()]);
        }
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$outside->getId()]);
        $where = new GridFilter('title', 'bw', 'ug3gp');

        $model = new UserGroupModel();
        $this->loginAs($this->getAdmin());
        $this->assertSame(['ug3gp_a', 'ug3gp_b', 'ug3gp_c', 'ug3gp_d'], array_column($model->getUsergroupsPagination('title', 'asc', 0, 10, $where), 'title'));
        // The SQL LIMIT applies to the title order in the requested direction, then the page is sorted in PHP.
        $this->assertSame(['ug3gp_d', 'ug3gp_c'], array_column($model->getUsergroupsPagination('title', 'desc', 0, 2, $where), 'title'));
        // Unknown direction behaves as desc.
        $this->assertSame(['ug3gp_d', 'ug3gp_c'], array_column($model->getUsergroupsPagination('title', 'sideways', 0, 2, $where), 'title'));
        // Unknown sort column falls back to the title.
        $this->assertSame(['ug3gp_d', 'ug3gp_c'], array_column($model->getUsergroupsPagination('nope; DROP', 'desc', 0, 2, $where), 'title'));

        $model->useMultipleUrl = true;
        $this->assertSame(['ug3gp_a', 'ug3gp_b', 'ug3gp_c'], array_column($model->getUsergroupsPagination('title', 'asc', 0, 10, $where), 'title'));
        $model->useMultipleUrl = false;

        $this->loginAs($teacher);
        $this->assertSame(['ug3gp_a', 'ug3gp_b'], array_column($model->getUsergroupsPagination('title', 'asc', 0, 10, $where), 'title'));
        $model->useMultipleUrl = true;
        $this->assertSame(['ug3gp_a', 'ug3gp_b'], array_column($model->getUsergroupsPagination('title', 'asc', 0, 10, $where), 'title'));
        $this->assertNotNull($c->getId());
    }

    public function testGetUsergroupsPaginationCombinesTheSearchRuleWithTheGroupOperator(): void
    {
        $this->group('ug3go_a', Usergroup::NORMAL_CLASS);
        $this->group('ug3go_b', Usergroup::SOCIAL_CLASS);
        $this->group('ug3go_c', Usergroup::SOCIAL_CLASS);
        $prefix = new GridFilter('title', 'bw', 'ug3go');
        $eq = static fn (string $field, string $value): GridFilter => new GridFilter($field, 'eq', $value);

        $this->loginAs($this->getAdmin());
        $titles = fn (array $rules = [], string $op = 'AND'): array => array_column(
            $this->model->getUsergroupsPagination('title', 'asc', 0, 10, $rules, $op, $prefix),
            'title'
        );
        $this->assertSame(['ug3go_a', 'ug3go_b', 'ug3go_c'], $titles());
        // The shape jqGrid produced: the single search rule AND (rules glued with the group operator).
        $this->assertSame(['ug3go_b'], $titles([$eq('title', 'ug3go_b'), $eq('group_type', '1')]));
        $this->assertSame(['ug3go_a', 'ug3go_b'], $titles([$eq('title', 'ug3go_a'), $eq('title', 'ug3go_b')], 'OR'));
        $this->assertSame(['ug3go_b', 'ug3go_c'], $titles([$eq('group_type', '1')]));
        $this->assertSame(['ug3go_a', 'ug3go_b', 'ug3go_c'], $titles([$eq('group_type', '1'), $eq('title', 'ug3go_a')], 'OR'));
        // A rule without a field is ignored, as the legacy getWhereClause() did.
        $this->assertSame(['ug3go_a', 'ug3go_b', 'ug3go_c'], $titles([new GridFilter('', 'eq', 'x')]));
        // The search rule itself is also applied alone, with its own value.
        $this->assertSame(['ug3go_a'], array_column($this->model->getUsergroupsPagination('title', 'asc', 0, 10, null, 'AND', new GridFilter('title', 'eq', 'ug3go_a')), 'title'));
    }

    public function testGridFiltersRejectFreeFormSqlAndColumnsOutsideTheAllowlist(): void
    {
        foreach ([
            fn () => $this->model->get_count("title = 'x'"),
            fn () => $this->model->get_count(new GridFilter('password', 'eq', 'x')),
            fn () => $this->model->get_count(new GridFilter('title) OR (1=1', 'eq', 'x')),
            fn () => $this->model->getUsergroupsPagination('title', 'asc', 0, 10, "title = 'x'"),
            fn () => $this->model->getUsergroupsPagination('title', 'asc', 0, 10, [new GridFilter('nope', 'eq', 'x')]),
        ] as $call) {
            try {
                $call();
                $this->fail('An InvalidArgumentException was expected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // An injection attempt in the VALUE is only data: it matches nothing and nothing is executed.
        $this->assertEquals(0, $this->model->get_count(new GridFilter('title', 'eq', "x' OR '1'='1")));
    }

    public function testGetUserListByUserGroupReturnsTheRawUserRowsOrderedByAnAllowedColumn(): void
    {
        $group = $this->group('ug3_ulist');
        $zed = $this->createUser('ug3_ul_zed');
        $amy = $this->createUser('ug3_ul_amy');
        $this->conn()->executeStatement("UPDATE user SET lastname = 'Zulu' WHERE id = ?", [$zed->getId()]);
        $this->conn()->executeStatement("UPDATE user SET lastname = 'Alpha' WHERE id = ?", [$amy->getId()]);
        $this->addUser($group, $zed);
        $this->addUser($group, $amy);

        $rows = $this->model->getUserListByUserGroup($group->getId());
        $this->assertCount(2, $rows);
        // Raw row of the wide user table: the callers read username, lastname, firstname, email, id...
        foreach (['id', 'username', 'lastname', 'firstname', 'email', 'active', 'official_code'] as $key) {
            $this->assertArrayHasKey($key, $rows[0]);
        }
        $this->assertSame((int) $zed->getId(), (int) $rows[0]['id']);
        $this->assertSame(['Alpha', 'Zulu'], array_column($this->model->getUserListByUserGroup($group->getId(), 'u.lastname ASC'), 'lastname'));
        $this->assertSame(['Zulu', 'Alpha'], array_column($this->model->getUserListByUserGroup($group->getId(), 'lastname DESC'), 'lastname'));
        $this->assertSame(['ug3_ul_amy', 'ug3_ul_zed'], array_column($this->model->getUserListByUserGroup($group->getId(), 'username'), 'username'));
        $this->assertSame([], $this->model->getUserListByUserGroup($group->getId() + 100000));
    }

    public function testGetGroupsByLpReadsTheUsergroupLinksOfThePathInTheSessionContext(): void
    {
        $course = $this->createCourse('ug3_lp_course');
        $teacher = $this->createUser('ug3_lp_teacher');
        $g0 = $this->group('ug3_lp_0');
        $g5 = $this->group('ug3_lp_5');
        $g6 = $this->group('ug3_lp_6');
        $gOtherLp = $this->group('ug3_lp_other');
        $sessionA = $this->createSession('ug3_lp_session_a');
        $sessionB = $this->createSession('ug3_lp_session_b');
        $lp = $this->learningPath('ug3_lp', $course, $teacher);
        $otherLp = $this->learningPath('ug3_lp_2', $course, $teacher);
        $lp->addUserGroupLink($course, $g0);
        $lp->addUserGroupLink($course, $g5, $sessionA);
        $lp->addUserGroupLink($course, $g6, $sessionB);
        $lp->addUserGroupLink($course, $g0);
        $otherLp->addUserGroupLink($course, $gOtherLp);
        $this->getEntityManager()->flush();

        $ids = fn ($rows): array => array_map('intval', array_column($rows, 'usergroup_id'));
        $rows = $this->model->getGroupsByLp($lp->getIid(), $course->getId(), 0);
        $this->assertSame(['usergroup_id'], array_keys($rows[0]));
        $this->assertSame([$g0->getId()], $ids($rows), 'one link per class, base context only');
        // The session context has NO base content.
        $this->assertSame([$g5->getId()], $ids($this->model->getGroupsByLp($lp->getIid(), $course->getId(), $sessionA->getId())));
        $this->assertSame([$g6->getId()], $ids($this->model->getGroupsByLp($lp->getIid(), $course->getId(), $sessionB->getId())));
        $this->assertSame([], $this->model->getGroupsByLp($lp->getIid(), $course->getId() + 100000, 0));
        $this->assertSame([$gOtherLp->getId()], $ids($this->model->getGroupsByLp($otherLp->getIid(), $course->getId(), 0)));
    }

    public function testAClassSubscribedLearningPathIsOnlyOpenToTheMembersOfItsClasses(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('lp.allow_lp_subscription_to_usergroups', 'true');
        $course = $this->createCourse('ug3_acc_course');
        $teacher = $this->createUser('ug3_acc_teacher');
        $member = $this->createUser('ug3_acc_member');
        $stranger = $this->createUser('ug3_acc_stranger');
        $class = $this->group('ug3_acc_class');
        $this->addUser($class, $member);
        $lp = $this->learningPath('ug3_acc', $course, $teacher);
        $lp->setSubscribeUsers(1);
        $helper = self::getContainer()->get(LpAdvancedAccessHelper::class);
        $this->getEntityManager()->flush();

        // No subscription of any kind: nobody is allowed.
        $this->assertFalse($helper->isAllowed($course, $lp, null, $member));
        $lp->addUserGroupLink($course, $class);
        $this->getEntityManager()->flush();

        $this->assertTrue($helper->isAllowed($course, $lp, null, $member));
        $this->assertFalse($helper->isAllowed($course, $lp, null, $stranger));
        // The class links of the base context do not open the path inside a session.
        $session = $this->createSession('ug3_acc_session');
        $this->assertFalse($helper->isAllowed($course, $lp, $session, $member));
        // ... and the links of a session do not open it outside that session.
        $sessionOnly = $this->learningPath('ug3_acc_session_only', $course, $teacher);
        $sessionOnly->setSubscribeUsers(1);
        $sessionOnly->addUserGroupLink($course, $class, $session);
        $this->getEntityManager()->flush();
        $this->assertTrue($helper->isAllowed($course, $sessionOnly, $session, $member));
        $this->assertFalse($helper->isAllowed($course, $sessionOnly, null, $member));
        // The class subscription of another path opens nothing here.
        $untouched = $this->learningPath('ug3_acc_untouched', $course, $teacher);
        $untouched->setSubscribeUsers(1);
        $this->getEntityManager()->flush();
        $this->assertFalse($helper->isAllowed($course, $untouched, null, $member));
    }

    public function testTheMigrationCopiesTheOldLearningPathSubscriptionsWithoutTheRemovedEntity(): void
    {
        if (!$this->conn()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('The test shadows a removed table with a MySQL TEMPORARY table.');
        }

        $course = $this->createCourse('ug3_lpmig_course');
        $teacher = $this->createUser('ug3_lpmig_teacher');
        $session = $this->createSession('ug3_lpmig_session');
        $a = $this->group('ug3_lpmig_a');
        $b = $this->group('ug3_lpmig_b');
        $lp = $this->learningPath('ug3_lpmig', $course, $teacher);
        $this->conn()->executeStatement('CREATE TEMPORARY TABLE c_lp_rel_usergroup (id INT AUTO_INCREMENT PRIMARY KEY, lp_id INT NULL, session_id INT NULL, c_id INT NOT NULL, usergroup_id INT NULL, created_at DATETIME NOT NULL)');
        foreach ([[$a, null], [$b, null], [$a, null], [$a, $session->getId()]] as [$group, $sessionId]) {
            $this->conn()->insert('c_lp_rel_usergroup', ['lp_id' => $lp->getIid(), 'c_id' => $course->getId(), 'session_id' => $sessionId, 'usergroup_id' => $group->getId(), 'created_at' => '2025-05-05 10:00:00']);
        }

        $this->conn()->executeStatement(Version20261130110000::copySql());
        $this->conn()->executeStatement(Version20261130110000::copySql());
        $this->conn()->executeStatement('DROP TEMPORARY TABLE c_lp_rel_usergroup');

        $ids = array_map('intval', array_column($this->model->getGroupsByLp($lp->getIid(), $course->getId(), 0), 'usergroup_id'));
        $this->assertEqualsCanonicalizing([$a->getId(), $b->getId()], $ids);
        $this->assertSame([$a->getId()], array_map('intval', array_column($this->model->getGroupsByLp($lp->getIid(), $course->getId(), $session->getId()), 'usergroup_id')));
    }

    private function learningPath(string $title, $course, $teacher): CLp
    {
        $lp = (new CLp())
            ->setTitle($title)
            ->setTheme('chamilo')
            ->setAuthor('author')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return $lp;
    }

    public function testGetUserGroupInCourseHonoursTypeOrderLimitKeywordAndTheUrlScope(): void
    {
        $course = $this->createCourse('ug3_ic_course');
        $other = $this->createCourse('ug3_ic_other');
        $b = $this->group('ug3ic_b', Usergroup::NORMAL_CLASS);
        $a = $this->group('ug3ic_a', Usergroup::NORMAL_CLASS);
        $c = $this->group('ug3ic_c', Usergroup::SOCIAL_CLASS);
        $noUrl = $this->group('ug3ic_nourl', Usergroup::NORMAL_CLASS);
        $elsewhere = $this->group('ug3ic_elsewhere', Usergroup::NORMAL_CLASS);
        foreach ([$a, $b, $c, $noUrl] as $group) {
            $this->addCourse($group, $course);
        }
        $this->addCourse($elsewhere, $other);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$noUrl->getId()]);
        $where = [' usergroup.course_id = ? ' => $course->getId()];
        // The jqGrid callers also leave these two non-where keys in the options.
        $base = ['course_id' => $course->getId(), 'session_id' => 0, 'where' => $where];
        $titles = fn (array $options, int $type = -1): array => array_column($this->model->getUserGroupInCourse($options, $type), 'title');

        foreach ([false, true] as $multi) {
            $this->model->useMultipleUrl = $multi;
            $all = $multi ? ['ug3ic_a', 'ug3ic_b', 'ug3ic_c'] : ['ug3ic_a', 'ug3ic_b', 'ug3ic_c', 'ug3ic_nourl'];
            $classes = $multi ? ['ug3ic_a', 'ug3ic_b'] : ['ug3ic_a', 'ug3ic_b', 'ug3ic_nourl'];
            $this->assertEqualsCanonicalizing($all, $titles($base), 'scope');
            $this->assertEquals(\count($all), $this->model->getUserGroupInCourse($base, -1, true));
            $this->assertEqualsCanonicalizing($classes, $titles($base, 0), 'classes only');
            $this->assertSame(['ug3ic_c'], $titles($base, 1), 'social only');
            $this->assertEquals(1, $this->model->getUserGroupInCourse($base, 1, true));

            $ordered = $base + ['order' => 'title asc'];
            $this->assertSame($all, $titles($ordered));
            $this->assertSame(array_reverse($all), $titles($base + ['order' => 'title desc']));
            $this->assertSame(array_reverse($all), $titles($base + ['order' => 'title']), 'no direction means DESC');
            $this->assertSame([$all[1]], $titles($ordered + ['limit' => '1 , 1']), 'offset, count');
            $this->assertSame([$all[0], $all[1]], $titles($ordered + ['limit' => '2']), 'count only');
        }
    }

    public function testGetUserGroupInCourseWithClassesHonoursTheUrlScopeAndIgnoresTheWhereOptions(): void
    {
        $course = $this->createCourse('ug3_icc_course');
        $other = $this->createCourse('ug3_icc_other');
        $sessionEntity = $this->createSession('ug3_icc_session');
        $otherSession = $this->createSession('ug3_icc_session2');
        $in = $this->group('ug3icc_in');
        $noUrl = $this->group('ug3icc_nourl');
        $otherSessionGroup = $this->group('ug3icc_other_session');
        foreach ([$in, $noUrl] as $group) {
            $this->conn()->insert('usergroup_rel_session', ['usergroup_id' => $group->getId(), 'session_id' => $sessionEntity->getId()]);
        }
        $this->conn()->insert('usergroup_rel_session', ['usergroup_id' => $otherSessionGroup->getId(), 'session_id' => $otherSession->getId()]);
        $this->conn()->insert('session_rel_course', ['session_id' => $sessionEntity->getId(), 'c_id' => $course->getId(), 'nbr_users' => 0, 'position' => 0]);
        $this->conn()->insert('session_rel_course', ['session_id' => $otherSession->getId(), 'c_id' => $other->getId(), 'nbr_users' => 0, 'position' => 0]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$noUrl->getId()]);
        $options = ['course_id' => $course->getId(), 'session_id' => $sessionEntity->getId(), 'where' => ['AND group_type = ? ' => 1], 'order' => 'title asc', 'limit' => '0 , 1'];

        foreach ([false, true] as $multi) {
            $this->model->useMultipleUrl = $multi;
            $expected = $multi ? ['ug3icc_in'] : ['ug3icc_in', 'ug3icc_nourl'];
            // The where, order, limit and type are NOT applied to the classes query.
            $this->assertEqualsCanonicalizing($expected, array_column($this->model->getUserGroupInCourse($options, 1, false, true), 'title'));
            $this->assertEquals(\count($expected), $this->model->getUserGroupInCourse($options, 1, true, true));
        }
    }

    public function testGetUserGroupNotInCourseHonoursKeywordTypeOrderLimitCountAndTheUrlScope(): void
    {
        $course = $this->createCourse('ug3_nic_course');
        $in = $this->group('ug3nic_in', Usergroup::NORMAL_CLASS);
        $b = $this->group('ug3nic_b', Usergroup::NORMAL_CLASS);
        $a = $this->group('ug3nic_a', Usergroup::NORMAL_CLASS);
        $social = $this->group('ug3nic_c', Usergroup::SOCIAL_CLASS);
        $noUrl = $this->group('ug3nic_nourl', Usergroup::NORMAL_CLASS);
        $this->addCourse($in, $course);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$noUrl->getId()]);
        $base = ['course_id' => $course->getId(), 'session_id' => 0, 'where' => [' course_id IS NULL OR course_id <> ? ' => $course->getId()]];
        $mine = fn ($rows): array => array_values(array_filter(array_column($rows, 'title'), static fn (string $t): bool => str_starts_with($t, 'ug3nic_')));
        $prefix = $base;
        $prefix['where']['AND title like %?% '] = 'ug3nic_';

        foreach ([false, true] as $multi) {
            $this->model->useMultipleUrl = $multi;
            $all = $multi ? ['ug3nic_a', 'ug3nic_b', 'ug3nic_c'] : ['ug3nic_a', 'ug3nic_b', 'ug3nic_c', 'ug3nic_nourl'];
            $this->assertEqualsCanonicalizing($all, $mine($this->model->getUserGroupNotInCourse($prefix)), 'scope');
            $this->assertEquals(\count($all), $this->model->getUserGroupNotInCourse($prefix, -1, true));
            $this->assertEqualsCanonicalizing(array_values(array_diff($all, ['ug3nic_c'])), $mine($this->model->getUserGroupNotInCourse($prefix, 0)));
            $this->assertEquals(1, $this->model->getUserGroupNotInCourse($prefix, 1, true));
            $this->assertSame($all, array_column($this->model->getUserGroupNotInCourse($prefix + ['order' => 'title asc']), 'title'));
            $this->assertSame(array_reverse($all), array_column($this->model->getUserGroupNotInCourse($prefix + ['order' => 'title desc']), 'title'));
            $this->assertSame([$all[1]], array_column($this->model->getUserGroupNotInCourse($prefix + ['order' => 'title asc', 'limit' => '1 , 1']), 'title'));
            $keyword = $base;
            $keyword['where']['AND title like %?% '] = 'nic_b';
            $this->assertSame(['ug3nic_b'], array_column($this->model->getUserGroupNotInCourse($keyword), 'title'));
        }
        // BEHAVIOUR CHANGE of the migration: Database::parse_conditions() used to let "where" replace what "order" and
        // "limit" had built before it (the jqGrid callers set them first), so the grid never sorted nor paged.
        $this->model->useMultipleUrl = false;
        $sortedFirst = ['order' => 'title desc', 'limit' => '1'] + $prefix;
        $this->assertSame(['ug3nic_nourl'], $mine($this->model->getUserGroupNotInCourse($sortedFirst)));
        // The group already in the course is only listed for another course.
        $this->model->useMultipleUrl = false;
        $this->assertNotContains('ug3nic_in', $mine($this->model->getUserGroupNotInCourse($prefix)));
    }

    public function testGetUserGroupNotInCourseWithClassesListsTheGroupsOfOtherSessions(): void
    {
        $course = $this->createCourse('ug3_nicc_course');
        $sessionA = $this->createSession('ug3_nicc_a');
        $sessionB = $this->createSession('ug3_nicc_b');
        $inA = $this->group('ug3nicc_in_a');
        $inB = $this->group('ug3nicc_in_b');
        $noUrl = $this->group('ug3nicc_nourl');
        $this->conn()->insert('usergroup_rel_session', ['usergroup_id' => $inA->getId(), 'session_id' => $sessionA->getId()]);
        $this->conn()->insert('usergroup_rel_session', ['usergroup_id' => $inB->getId(), 'session_id' => $sessionB->getId()]);
        $this->conn()->insert('usergroup_rel_session', ['usergroup_id' => $noUrl->getId(), 'session_id' => $sessionB->getId()]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_usergroup WHERE usergroup_id = ?', [$noUrl->getId()]);
        $options = ['course_id' => $course->getId(), 'session_id' => $sessionA->getId(), 'where' => ['AND group_type = ? ' => 1]];
        $mine = fn ($rows): array => array_values(array_filter(array_column($rows, 'title'), static fn (string $t): bool => str_starts_with($t, 'ug3nicc_')));

        foreach ([false, true] as $multi) {
            $this->model->useMultipleUrl = $multi;
            $expected = $multi ? ['ug3nicc_in_b'] : ['ug3nicc_in_b', 'ug3nicc_nourl'];
            // The where options (type, keyword, ...) are not applied to the classes query.
            $this->assertEqualsCanonicalizing($expected, $mine($this->model->getUserGroupNotInCourse($options, 1, false, true)));
            $this->assertGreaterThanOrEqual(\count($expected), (int) $this->model->getUserGroupNotInCourse($options, 1, true, true));
        }
        // Without a session id the withClasses flag falls back to the course query.
        unset($options['session_id']);
        $options['where'] = [' course_id IS NULL OR course_id <> ? ' => $course->getId()];
        $this->model->useMultipleUrl = false;
        $this->assertContains('ug3nicc_in_a', array_column($this->model->getUserGroupNotInCourse($options, -1, false, true), 'title'));
    }

    public function testGetGroupsByLpCategoryReadsTheUsergroupLinksOfTheCategoryInTheSessionContext(): void
    {
        $course = $this->createCourse('ug3_cat_course');
        $teacher = $this->createUser('ug3_cat_teacher');
        $session = $this->createSession('ug3_cat_session');
        $inCourse = $this->group('ug3_cat_course_group');
        $inSession = $this->group('ug3_cat_session_group');
        $category = $this->category('ug3_cat', $course, $teacher);
        $other = $this->category('ug3_cat_other', $course, $teacher);
        $category->addUserGroupLink($course, $inCourse);
        $category->addUserGroupLink($course, $inSession, $session);
        $other->addUserGroupLink($course, $this->group('ug3_cat_foreign'));
        // Adding the same class twice must not create a second link.
        $category->addUserGroupLink($course, $inCourse);
        $this->getEntityManager()->flush();

        $ids = fn ($rows): array => array_map('intval', array_column($rows, 'usergroup_id'));
        $rows = $this->model->getGroupsByLpCategory($category->getIid(), $course->getId(), 0);
        $this->assertSame(['usergroup_id'], array_keys($rows[0]));
        $this->assertSame([$inCourse->getId()], $ids($rows));
        $this->assertSame([$inSession->getId()], $ids($this->model->getGroupsByLpCategory($category->getIid(), $course->getId(), $session->getId())));
        $this->assertSame([], $this->model->getGroupsByLpCategory($category->getIid(), $course->getId() + 100000, 0));

        // The class links never become a place where the category lives or the link of a plain context.
        $repo = self::getContainer()->get(CLpCategoryRepository::class);
        $this->getEntityManager()->clear();
        $listed = $repo->getResourcesByCourse($this->getCourse($course->getId()), null, null, $this->getCourse($course->getId())->getResourceNode(), false)->getQuery()->getResult();
        $this->assertSame(2, \count($listed));
        foreach ($listed as $listedCategory) {
            foreach ($listedCategory->getResourceNode()->getResourceLinks() as $listedLink) {
                $this->assertNull($listedLink->getUserGroup(), 'the class links are not part of the course listing');
            }
        }
        // The listing hydrated the links collection with its own filter: start again from a clean identity map.
        $this->getEntityManager()->clear();
        $category = $this->getEntityManager()->find(CLpCategory::class, $category->getIid());
        $course = $this->getCourse($course->getId());
        $inCourse = $this->getEntityManager()->find(Usergroup::class, $inCourse->getId());
        $link = $category->getResourceNode()->getResourceLinkByContext($course);
        $this->assertNull($link->getUserGroup());
        $this->assertSame($inCourse->getId(), $category->getResourceNode()->getResourceLinkByContext($course, null, null, $inCourse)->getUserGroup()->getId());

        // Removing the link unsubscribes the class.
        $link = $category->getResourceNode()->getResourceLinkByContext($course, null, null, $inCourse);
        $this->getEntityManager()->remove($link);
        $this->getEntityManager()->flush();
        $this->assertSame([], $this->model->getGroupsByLpCategory($category->getIid(), $course->getId(), 0));
    }

    public function testAClassLinkCreatedBeforeTheCourseLinkIsNeverTheLinkOfTheCourseContext(): void
    {
        $course = $this->createCourse('ug3_first_course');
        $teacher = $this->createUser('ug3_first_teacher');
        $group = $this->group('ug3_first_group');
        $category = (new CLpCategory())->setTitle('ug3_first')->setParent($course)->setCreator($teacher)
            ->addUserGroupLink($course, $group)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpCategoryRepository::class)->create($category);
        $this->getEntityManager()->clear();
        $node = $this->getEntityManager()->find(CLpCategory::class, $category->getIid())->getResourceNode();

        $link = $node->getResourceLinkByContext($this->getCourse($course->getId()));
        $this->assertNotNull($link);
        $this->assertNull($link->getUserGroup());
    }

    public function testTheMigrationCopiesTheOldCategorySubscriptionsAndDoesNotDuplicateThem(): void
    {
        if (!$this->conn()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('The test shadows a removed table with a MySQL TEMPORARY table.');
        }

        $course = $this->createCourse('ug3_mig_course');
        $teacher = $this->createUser('ug3_mig_teacher');
        $a = $this->group('ug3_mig_a');
        $b = $this->group('ug3_mig_b');
        $category = $this->category('ug3_mig_cat', $course, $teacher);
        // A TEMPORARY table shadows the (absent) real one without committing the test transaction.
        $this->conn()->executeStatement('CREATE TEMPORARY TABLE c_lp_category_rel_usergroup (id INT AUTO_INCREMENT PRIMARY KEY, lp_category_id INT NOT NULL, usergroup_id INT NOT NULL, c_id INT NOT NULL, session_id INT NULL, created_at DATETIME NOT NULL)');
        foreach ([[$a], [$b], [$a]] as [$group]) {
            $this->conn()->insert('c_lp_category_rel_usergroup', ['lp_category_id' => $category->getIid(), 'usergroup_id' => $group->getId(), 'c_id' => $course->getId(), 'created_at' => '2025-05-05 10:00:00']);
        }

        $this->conn()->executeStatement(Version20261130100000::copySql());
        $this->conn()->executeStatement(Version20261130100000::copySql());
        $this->conn()->executeStatement('DROP TEMPORARY TABLE c_lp_category_rel_usergroup');

        $ids = array_map('intval', array_column($this->model->getGroupsByLpCategory($category->getIid(), $course->getId(), 0), 'usergroup_id'));
        $this->assertEqualsCanonicalizing([$a->getId(), $b->getId()], $ids);
        $this->assertSame(2, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM resource_link WHERE resource_node_id = ? AND usergroup_id IS NOT NULL', [$category->getResourceNode()->getId()]));
    }

    private function category(string $title, $course, $teacher): CLpCategory
    {
        $category = (new CLpCategory())->setTitle($title)->setParent($course)->setCreator($teacher)->addCourseLink($course);
        self::getContainer()->get(CLpCategoryRepository::class)->create($category);

        return $category;
    }

    private function countByRule(string $field, string $operator, string $value, ?string $prefix = null): int
    {
        $rules = [new GridFilter($field, $operator, $value)];
        if (null !== $prefix) {
            array_unshift($rules, new GridFilter('title', 'bw', $prefix));
        }

        return (int) $this->model->get_count($rules);
    }

    private function setTeachersMayManageClasses(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.allow_teachers_to_classes', 'true');
    }

    private function loginAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        ChamiloSession::write('_user', ['id' => $user->getId()]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function memberCountOf(array $rows, int $id): int
    {
        return isset($rows[$id]) ? (int) $rows[$id]['count'] : 0;
    }

    private function message($user, Usergroup $group, ?int $parent): int
    {
        $this->conn()->insert('message', [
            'user_sender_id' => $user->getId(),
            'group_id' => $group->getId(),
            'parent_id' => $parent,
            'msg_type' => 1,
            'status' => 0,
            'send_date' => '2026-01-01 00:00:00',
            'title' => 't',
            'content' => 'c',
        ]);

        return (int) $this->conn()->lastInsertId();
    }

    private function msgType(int $id): int
    {
        return (int) $this->conn()->fetchOne('SELECT msg_type FROM message WHERE id = ?', [$id]);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function group(string $title, int $type = Usergroup::NORMAL_CLASS): Usergroup
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle($title)
            ->setDescription('desc')
            ->setCreator($this->getUser('ug3_creator'))
            ->setGroupType($type)
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();

        return $group;
    }

    private function addUser(Usergroup $group, $user, int $relation = 0): void
    {
        $this->conn()->insert('usergroup_rel_user', [
            'usergroup_id' => $group->getId(),
            'user_id' => $user->getId(),
            'relation_type' => $relation,
        ]);
    }

    private function addCourse(Usergroup $group, $course): void
    {
        $this->conn()->insert('usergroup_rel_course', [
            'usergroup_id' => $group->getId(),
            'course_id' => $course->getId(),
        ]);
    }
}
