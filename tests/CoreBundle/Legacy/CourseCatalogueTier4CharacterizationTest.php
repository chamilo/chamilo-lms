<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Auth;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CourseCategory;
use CourseManager;
use CoursesAndSessionsCatalog;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Throwable;

use const E_WARNING;
use const SORT_FLAG_CASE;
use const SORT_STRING;

/**
 * Characterization tests for the course catalogue code (CourseManager, CoursesAndSessionsCatalog, CourseCategory,
 * Auth). Fixtures start with "cc4_".
 */
final class CourseCatalogueTier4CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/course.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    public function testCourseCodeFromDirectoryIsCaseSensitiveBetweenTwoDirectoriesDifferingOnlyByCase(): void
    {
        $lower = $this->createCourse('cc4_dir_lower');
        $upper = $this->createCourse('cc4_dir_upper');
        $this->conn()->executeStatement('UPDATE course SET directory = ? WHERE id = ?', ['cc4dirx', $lower->getId()]);
        $this->conn()->executeStatement('UPDATE course SET directory = ? WHERE id = ?', ['CC4DIRX', $upper->getId()]);

        $this->assertSame($lower->getCode(), CourseManager::getCourseCodeFromDirectory('cc4dirx'));
        $this->assertSame($upper->getCode(), CourseManager::getCourseCodeFromDirectory('CC4DIRX'));
        $this->assertFalse(CourseManager::getCourseCodeFromDirectory('Cc4dirx'));
    }

    // ---------------------------------------------------------------- catalogue visibility

    /**
     * getCoursesInCategory() reads course.category_id (no such column any more: always null), which raises a PHP
     * warning on every row, so the warnings are ignored here.
     *
     * @param null|mixed $random
     */
    private function listing(string $category, $random = null, array $limit = []): array
    {
        return $this->quiet(static fn (): array => CoursesAndSessionsCatalog::getCoursesInCategory($category, $random, $limit));
    }

    /**
     * searchCourses() reads tutor_name, which api_get_course_info() does not return: same ignored warning.
     */
    private function search(string $keyword, ?array $limit, bool $justVisible): array
    {
        return $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses('ALL', $keyword, $limit, $justVisible));
    }

    private function quiet(callable $call): array
    {
        set_error_handler(static fn (): bool => true, E_WARNING);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function sub(User $user, Course $course, int $sort): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, relation_type, status, is_tutor, sort, user_course_cat, legal_agreement, progress)
             VALUES (?, ?, 0, 5, 0, ?, 0, 0, 0)',
            [$user->getId(), $course->getId(), $sort]
        );
    }

    private function catalogueList(User $user, Course $course, int $visible): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user_catalogue (user_id, c_id, visible) VALUES (?, ?, ?)',
            [$user->getId(), $course->getId(), $visible]
        );
    }

    private function course(string $name, int $visibility): Course
    {
        $course = $this->createCourse('cc4_'.$name);
        $this->conn()->executeStatement('UPDATE course SET visibility = ? WHERE id = ?', [$visibility, $course->getId()]);

        return $course;
    }

    private function hideFromCatalog(Course $course): void
    {
        $this->conn()->executeStatement('DELETE FROM extra_field WHERE variable = ?', ['hide_from_catalog']);
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (?, 1, \'hide_from_catalog\', \'x\', 0, 1, 1, 1, 0, \'2020-01-01 00:00:00\', 0)',
            [ExtraField::COURSE_FIELD_TYPE]
        );
        $fieldId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, item_id, field_value, created_at, updated_at)
             VALUES (?, ?, \'1\', \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\')',
            [$fieldId, $course->getId()]
        );
    }

    /**
     * Courses of the scenario, all subscribed to $u. Returns name => Course.
     *
     * @return array<string, Course>
     */
    private function fixtures(User $u, User $v): array
    {
        $c = [
            'open' => $this->course('open', 2),
            'reg' => $this->course('reg', 1),
            'world' => $this->course('world', 3),
            'closed' => $this->course('closed', 0),
            'hidden' => $this->course('hidden', 4),
            'sticky' => $this->course('sticky', 2),
            'hidefield' => $this->course('hidefield', 2),
            'allowv' => $this->course('allowv', 2),
            'allowu' => $this->course('allowu', 2),
            'denyu' => $this->course('denyu', 2),
            'denyv' => $this->course('denyv', 2),
        ];
        $this->conn()->executeStatement('UPDATE course SET sticky = 1 WHERE id = ?', [$c['sticky']->getId()]);
        $this->hideFromCatalog($c['hidefield']);
        $this->catalogueList($v, $c['allowv'], 1);
        $this->catalogueList($u, $c['allowu'], 1);
        $this->catalogueList($u, $c['denyu'], 0);
        $this->catalogueList($v, $c['denyv'], 0);
        $sort = 1;
        foreach ($c as $course) {
            $this->sub($u, $course, $sort++);
        }

        return $c;
    }

    /**
     * @param list<mixed> $codes
     *
     * @return list<string> the fixture names (in the order given) among the codes
     */
    private function names(array $codes, array $fixtures): array
    {
        $byCode = [];
        foreach ($fixtures as $name => $course) {
            $byCode[$course->getCode()] = $name;
        }
        $out = [];
        foreach ($codes as $code) {
            if (isset($byCode[$code])) {
                $out[] = $byCode[$code];
            }
        }

        return $out;
    }

    /**
     * What every catalogue entry point shows for the current user: name lists of the fixtures.
     *
     * @return array<string, mixed>
     */
    private function probe(User $current, array $fixtures, int $countBefore, bool $hidePrivateArg = true): array
    {
        ChamiloSession::write('_user', ['id' => $current->getId()]);
        $limit = ['start' => 0, 'length' => 1000];

        $category = $this->conn()->executeStatement(
            'INSERT INTO course_category (code, title, tree_pos, children_count) VALUES (?, ?, 0, 0)',
            ['CC4CAT'.random_int(1000, 9999), 'cc4 cat']
        );
        $catId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            'INSERT INTO access_url_rel_course_category (access_url_id, course_category_id) VALUES (1, ?)',
            [$catId]
        );
        foreach ($fixtures as $course) {
            $this->conn()->executeStatement('INSERT INTO course_rel_category (course_id, course_category_id) VALUES (?, ?)', [$course->getId(), $catId]);
        }

        $sorted = $this->names(
            array_column($this->listing('ALL', null, $limit), 'code'),
            $fixtures
        );
        $search = $this->names(
            array_column($this->search('cc4_', null, true), 'code'),
            $fixtures
        );
        $searchAll = $this->names(
            array_column($this->search('cc4_', null, false), 'code'),
            $fixtures
        );
        $byCategory = [];
        foreach (CourseCategory::getCoursesInCategory($catId, '', true) as $course) {
            $byCategory[] = $course->getCode();
        }
        $authRows = [];
        foreach ((new Auth())->getCoursesInCategory($hidePrivateArg) as $group) {
            foreach ($group as $row) {
                $authRows[] = $row['code'];
            }
        }

        return [
            'count' => CoursesAndSessionsCatalog::countAvailableCoursesToShowInCatalog(1) - $countBefore,
            'listing' => $sorted,
            'search' => $search,
            'searchAll' => $searchAll,
            'category' => $this->names($byCategory, $fixtures),
            'auth' => $this->names($authRows, $fixtures),
            'mine' => $this->names(array_column(CourseManager::getCoursesByUserCourseCategory($current->getId()), 'code'), $fixtures),
        ];
    }

    private function scenario(string $hidePrivate, bool $asV = false, bool $multiUrl = false): array
    {
        $this->setSetting('catalog.course_catalog_hide_private', $hidePrivate);
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        ChamiloSession::write('_user', ['id' => $u->getId()]);
        $before = CoursesAndSessionsCatalog::countAvailableCoursesToShowInCatalog(1);
        $fixtures = $this->fixtures($u, $v);
        if ($multiUrl) {
            $this->conn()->executeStatement(
                'INSERT INTO access_url (url, description, active, created_by, lft, lvl, rgt, is_login_only)
                 VALUES (\'http://cc4-other.test/\', \'cc4\', 1, 1, 1, 0, 2, 0)'
            );
            $other = (int) $this->conn()->lastInsertId();
            // "open" and "world" leave the main URL and belong to the other one
            foreach (['open', 'world'] as $name) {
                $this->conn()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$fixtures[$name]->getId()]);
                $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$fixtures[$name]->getId(), $other]);
            }
        }

        $this->lastFixtures = $fixtures;

        return $this->probe($asV ? $v : $u, $fixtures, $before);
    }

    /**
     * @var array<string, Course>
     */
    private array $lastFixtures = [];

    public function testDefaultSettingsHideClosedHiddenAvoidedAndRestrictedCoursesFromU(): void
    {
        $r = $this->scenario('false');

        // closed/hidden: never; sticky and hide_from_catalog: avoided; allowv: only V is allowed; denyu: U is denied
        $visible = ['open', 'reg', 'world', 'allowu', 'denyv'];
        $this->assertSame(5, $r['count']);
        $this->assertEqualsCanonicalizing($visible, $r['listing']);
        $this->assertEqualsCanonicalizing($visible, $r['search']);
        $this->assertEqualsCanonicalizing($visible, $r['category']);
        $this->assertEqualsCanonicalizing($visible, $r['auth']);
        $this->assertEqualsCanonicalizing($visible, $r['mine']);
    }

    public function testSearchWithoutJustVisibleKeepsTheClosedAndHiddenCourses(): void
    {
        $r = $this->scenario('false');

        // justVisible=false drops the visibility predicates but keeps the avoid list
        $this->assertEqualsCanonicalizing(
            ['open', 'reg', 'world', 'closed', 'hidden', 'allowv', 'allowu', 'denyu', 'denyv'],
            $r['searchAll']
        );
    }

    public function testHidePrivateSettingHidesTheRegisteredOnlyCourses(): void
    {
        $r = $this->scenario('true');

        $visible = ['open', 'world', 'allowu', 'denyv'];
        $this->assertSame(4, $r['count']);
        $this->assertEqualsCanonicalizing($visible, $r['listing']);
        $this->assertEqualsCanonicalizing($visible, $r['search']);
        $this->assertEqualsCanonicalizing($visible, $r['category']);
        $this->assertEqualsCanonicalizing($visible, $r['auth']);
        $this->assertEqualsCanonicalizing($visible, $r['mine']);
    }

    public function testAuthCanSkipTheHidePrivateSetting(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'true');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);
        $codes = [];
        foreach ((new Auth())->getCoursesInCategory(false) as $group) {
            foreach ($group as $row) {
                $codes[] = $row['code'];
            }
        }

        $this->assertContains('reg', $this->names($codes, $fixtures));
        $this->assertNotContains('closed', $this->names($codes, $fixtures));
    }

    public function testTheCatalogueListsOfAnotherUserChangeWhatIsShown(): void
    {
        $r = $this->scenario('false', true);

        // V is allowed allowv, denied denyv, not allowed allowu (restricted to U)
        $visible = ['open', 'reg', 'world', 'allowv', 'denyu'];
        $this->assertEqualsCanonicalizing($visible, $r['listing']);
        $this->assertEqualsCanonicalizing($visible, $r['search']);
        $this->assertEqualsCanonicalizing($visible, $r['category']);
    }

    public function testMultipleUrlsKeepOnlyTheCoursesOfTheCurrentUrl(): void
    {
        $r = $this->scenario('false', false, true);

        $visible = ['reg', 'allowu', 'denyv'];
        $this->assertSame(3, $r['count']);
        $this->assertEqualsCanonicalizing($visible, $r['listing']);
        $this->assertEqualsCanonicalizing($visible, $r['search']);
        $this->assertEqualsCanonicalizing($visible, $r['category']);
        // the user's own course lists do not look at the access URL
        $this->assertEqualsCanonicalizing(['open', 'reg', 'world', 'allowu', 'denyv'], $r['mine']);
        $this->assertEqualsCanonicalizing(['open', 'reg', 'world', 'allowu', 'denyv'], $r['auth']);
    }

    public function testListingIsOrderedByTitleAndLimited(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);

        $all = $this->listing('ALL', null, ['start' => 0, 'length' => 1000]);
        $mine = $this->names(array_column($all, 'code'), $fixtures);
        $titles = array_column($all, 'title');
        $sorted = $titles;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $titles);
        $this->assertSame(['allowu', 'denyv', 'open', 'reg', 'world'], $mine);

        $first = $this->listing('ALL', null, ['start' => 0, 'length' => 2]);
        $this->assertSame(\array_slice($titles, 0, 2), array_column($first, 'title'));
        $second = $this->listing('ALL', null, ['start' => 2, 'length' => 2]);
        $this->assertSame(\array_slice($titles, 2, 2), array_column($second, 'title'));
        $this->assertSame(
            ['real_id', 'point_info', 'code', 'directory', 'visual_code', 'title', 'tutor', 'subscribe', 'unsubscribe', 'registration_code', 'creation_date', 'visibility', 'category', 'count_users', 'count_connections'],
            array_keys($all[0])
        );
        $search = $this->search('cc4_', ['start' => 1, 'length' => 2], true);
        $this->assertSame(['denyv', 'open'], $this->names(array_column($search, 'code'), $fixtures));
    }

    public function testRandomPickReturnsEverythingWhenAskedForMoreThanThereIs(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);

        $codes = array_column($this->listing('ALL', 100000), 'code');

        $names = $this->names($codes, $fixtures);
        $this->assertEqualsCanonicalizing(['open', 'reg', 'world', 'allowu', 'denyv'], $names);
    }

    public function testRandomPickNeverReturnsMoreThanAskedNorACourseOutOfTheCatalogue(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);

        $picked = $this->listing('ALL', 2);

        $this->assertLessThanOrEqual(2, \count($picked));
        foreach ($this->names(array_column($picked, 'code'), $fixtures) as $name) {
            $this->assertContains($name, ['open', 'reg', 'world', 'allowu', 'denyv']);
        }
    }

    public function testASpecificCategoryCodeFailsBecauseTheCourseTableHasNoCategoryCodeColumn(): void
    {
        // PINNED BROKEN: both queries filter on course.category_code, a column that no longer exists. Left raw.
        $this->expectException(Throwable::class);
        $this->listing('CC4XYZ');
    }

    public function testSearchWithASpecificCategoryCodeFailsForTheSameReason(): void
    {
        $this->expectException(Throwable::class);
        $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses('CC4XYZ', 'cc4_', null, true));
    }

    public function testSearchMatchesCodeTitleAndTutorAndKeepsTheLikeWildcards(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);
        $this->conn()->executeStatement('UPDATE course SET tutor_name = ? WHERE id = ?', ['Zed Tutorcc4', $fixtures['open']->getId()]);

        $byTutor = $this->names(array_column($this->search('Tutorcc4', null, true), 'code'), $fixtures);
        $wild = $this->names(array_column($this->search('cc4%ope_', null, true), 'code'), $fixtures);
        $quote = $this->search("cc4_o'pen", null, true);

        $this->assertSame(['open'], $byTutor);
        $this->assertSame(['open'], $wild, 'LIKE wildcards of the keyword are not escaped');
        $this->assertSame([], $quote);
    }

    public function testSearchWithExtraFieldConditionsKeepsTheInjectedFragments(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $u = $this->createUser('cc4_u');
        $v = $this->createUser('cc4_v');
        $fixtures = $this->fixtures($u, $v);
        ChamiloSession::write('_user', ['id' => $u->getId()]);
        $conditions = [
            'inject_joins' => '',
            'where' => " AND course.title = 'cc4_world' ",
            'inject_where' => '',
            'inject_extra_fields' => '',
        ];

        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses('ALL', 'cc4_', null, true, $conditions));

        $this->assertSame(['world'], $this->names(array_column($rows, 'code'), $fixtures));
    }

    public function testMyCoursesHonourTheTeacherDefinedStudentAccessSettingAndTheLowestCategoryId(): void
    {
        $this->setSetting('workflows.teacher_defined_student_access_to_course', 'true');
        $u = $this->createUser('cc4_u');
        $shown = $this->course('mine_shown', 2);
        $off = $this->course('mine_off', 2);
        $teacher = $this->course('mine_teacher', 2);
        $this->sub($u, $shown, 1);
        $this->sub($u, $off, 2);
        $this->sub($u, $teacher, 3);
        $this->conn()->executeStatement('UPDATE course_rel_user SET visibility = 0 WHERE user_id = ? AND c_id = ?', [$u->getId(), $off->getId()]);
        $this->conn()->executeStatement('UPDATE course_rel_user SET visibility = 0, status = 1 WHERE user_id = ? AND c_id = ?', [$u->getId(), $teacher->getId()]);
        $this->conn()->executeStatement('UPDATE course_rel_user SET visibility = 1 WHERE user_id = ? AND c_id = ?', [$u->getId(), $shown->getId()]);
        foreach (['CC4B' => 'b', 'CC4A' => 'a'] as $code => $title) {
            $this->conn()->executeStatement('INSERT INTO course_category (code, title, tree_pos, children_count) VALUES (?, ?, 0, 0)', [$code, $title]);
            $this->conn()->executeStatement('INSERT INTO course_rel_category (course_id, course_category_id) VALUES (?, ?)', [$shown->getId(), $this->conn()->lastInsertId()]);
        }

        $rows = CourseManager::getCoursesByUserCourseCategory($u->getId());

        $this->assertSame([$shown->getCode(), $teacher->getCode()], array_column($rows, 'code'));
        $this->assertSame('CC4B', $rows[0]['category'], 'the category with the lowest id, not the first by code');
    }

    public function testRandomPickInMultipleUrlsStaysInTheCurrentUrl(): void
    {
        $this->scenario('false', false, true);

        $names = $this->names(array_column($this->listing('ALL', 100000), 'code'), $this->lastFixtures);

        $this->assertEqualsCanonicalizing(['reg', 'allowu', 'denyv'], $names);
    }

    public function testRandomPickInMultipleUrlsWithBaseCategoriesKeepsTheMainUrlToo(): void
    {
        $this->setSetting('course.allow_base_course_category', 'true');
        $this->scenario('false', false, true);

        $names = $this->names(array_column($this->listing('ALL', 100000), 'code'), $this->lastFixtures);

        $this->assertEqualsCanonicalizing(['reg', 'allowu', 'denyv'], $names);
    }

    public function testAuthGroupsTheUserCoursesByUserCategoryAndSortAndSkipsHrRelations(): void
    {
        $u = $this->createUser('cc4_u');
        $late = $this->course('auth_late', 2);
        $early = $this->course('auth_early', 2);
        $hr = $this->course('auth_hr', 2);
        $inCat = $this->course('auth_cat', 2);
        $this->sub($u, $late, 2);
        $this->sub($u, $early, 1);
        $this->sub($u, $hr, 3);
        $this->sub($u, $inCat, 4);
        $this->conn()->executeStatement('UPDATE course_rel_user SET relation_type = ? WHERE c_id = ?', [COURSE_RELATION_TYPE_RRHH, $hr->getId()]);
        $this->conn()->executeStatement('UPDATE course_rel_user SET user_course_cat = 3 WHERE c_id = ?', [$inCat->getId()]);
        ChamiloSession::write('_user', ['id' => $u->getId()]);

        $data = (new Auth())->getCoursesInCategory();

        $this->assertSame([0, 3], array_keys($data), 'ordered by user_course_cat');
        $this->assertSame([$early->getCode(), $late->getCode()], array_column($data[0], 'code'), 'then by sort');
        $this->assertSame([$inCat->getCode()], array_column($data[3], 'code'));
        $this->assertSame(['real_id', 'code', 'visual_code', 'subscr', 'unsubscr', 'title', 'tutor', 'directory', 'status', 'sort', 'user_course_cat'], \array_slice(array_keys($data[0][0]), 0, 11));
        $mine = array_column(CourseManager::getCoursesByUserCourseCategory($u->getId()), 'code');
        $this->assertSame([$early->getCode(), $late->getCode(), $inCat->getCode()], $mine, 'by sort, HR relations skipped');
    }

    public function testSearchOrdersByTitleThenVisualCode(): void
    {
        $this->setSetting('catalog.course_catalog_hide_private', 'false');
        $second = $this->course('same', 2);
        $first = $this->course('same', 2);
        $this->conn()->executeStatement('UPDATE course SET visual_code = ? WHERE id = ?', ['CC4VB', $second->getId()]);
        $this->conn()->executeStatement('UPDATE course SET visual_code = ? WHERE id = ?', ['CC4VA', $first->getId()]);

        $rows = $this->search('cc4_same', null, true);

        $this->assertSame([$first->getCode(), $second->getCode()], array_column($rows, 'code'));
    }
}
