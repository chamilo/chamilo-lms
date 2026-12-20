<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CoursesAndSessionsCatalog;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const E_WARNING;

/**
 * The catalogue search by a specific course category code (CoursesAndSessionsCatalog::searchCourses() and
 * getCoursesInCategory()). Categories are many-to-many through course_rel_category. Fixtures start with "cs9_".
 *
 * Before the fix both methods filtered on the course.category_code column, which no longer exists, and failed with
 * an "Unknown column" SQL error (see testTheOldColumnIsReallyGone).
 */
final class CoursesAndSessionsCatalogCategorySearchTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const CAT_A = 'CS9A';
    private const CAT_B = 'CS9B';

    /**
     * @var array<string, int> name => course id
     */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/CoursesAndSessionsCatalog.class.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    public function testTheOldColumnIsReallyGone(): void
    {
        $columns = [];
        foreach ($this->conn()->createSchemaManager()->listTableColumns('course') as $column) {
            $columns[] = strtolower($column->getName());
        }

        $this->assertNotContains('category_code', $columns);
    }

    public function testSearchByCategoryCodeReturnsOnlyTheCoursesLinkedToThatCategory(): void
    {
        $this->scenario();

        $this->assertSame(['a1', 'a2', 'ab'], $this->search(self::CAT_A));
        $this->assertSame(['ab', 'b1'], $this->search(self::CAT_B));
    }

    public function testSearchByCategoryCodeDoesNotReturnTheCoursesOfTheSubCategories(): void
    {
        $this->scenario();
        $parent = (int) $this->conn()->fetchOne('SELECT id FROM course_category WHERE code = ?', [self::CAT_A]);
        $this->conn()->executeStatement('UPDATE course_category SET parent_id = ? WHERE code = ?', [$parent, self::CAT_B]);

        $this->assertSame(['a1', 'a2', 'ab'], $this->search(self::CAT_A));
    }

    public function testSearchByAnUnknownCategoryCodeMatchesNothing(): void
    {
        $this->scenario();

        $this->assertSame([], $this->search('CS9NOPE'));
    }

    public function testSearchByCodeIsNotAPrefixOrLikeMatch(): void
    {
        $this->scenario();

        $this->assertSame([], $this->search('CS9'));
        $this->assertSame([], $this->search('CS9%'));
        $this->assertSame([], $this->search("CS9A' OR '1'='1"));
    }

    public function testNoneMeansTheCoursesWithoutAnyCategory(): void
    {
        $this->scenario();

        $this->assertSame(['none'], $this->search('NONE'));
    }

    public function testAllAndAnEmptyCodeIgnoreTheCategories(): void
    {
        $this->scenario();
        $all = ['a1', 'a2', 'ab', 'b1', 'none'];

        $this->assertSame($all, array_values(array_diff($this->search('ALL'), ['adeleted'])));
        $this->assertSame($all, array_values(array_diff($this->search(''), ['adeleted'])));
    }

    public function testTheAllSearchNeverListsSoftDeletedCourses(): void
    {
        // The former getAvoidCourseCondition() always excluded the deleted courses: their row is kept so that their
        // id is never reused, but they must not be listed. The query builder version has to do the same.
        $this->scenario();

        $this->assertNotContains('adeleted', $this->search('ALL'));
        $this->assertNotContains('adeleted', $this->search(''));
    }

    public function testSearchByCategoryKeepsTheKeywordFilter(): void
    {
        $this->scenario();

        $this->assertSame(['a2'], $this->search(self::CAT_A, 'cs9_a2'));
        $this->assertSame(['ab'], $this->search(self::CAT_A, 'Tutorcs9'));
        $this->assertSame(['b1'], $this->search(self::CAT_B, 'cs9_b1'));
        $this->assertSame([], $this->search(self::CAT_B, 'cs9_a1'));
    }

    public function testSearchByCategoryKeepsTheVisibilityFilterOnlyWhenJustVisibleIsAsked(): void
    {
        $this->scenario();

        $this->assertSame(['a1', 'a2', 'ab'], $this->search(self::CAT_A, 'cs9_', true));
        $this->assertSame(['a1', 'a2', 'ab', 'aclosed'], $this->search(self::CAT_A, 'cs9_', false));
    }

    public function testSearchByCategoryKeepsTheAvoidedAndTheDeletedCoursesOut(): void
    {
        $this->scenario();

        $this->assertNotContains('asticky', $this->search(self::CAT_A, 'cs9_', false));
        $this->assertNotContains('adeleted', $this->search(self::CAT_A, 'cs9_', false));
    }

    public function testSearchByCategoryKeepsTheLimitAndTheTitleOrder(): void
    {
        $this->scenario();

        $this->assertSame(['a2', 'ab'], $this->search(self::CAT_A, 'cs9_', true, ['start' => 1, 'length' => 2]));
        $this->assertSame(['a1'], $this->search(self::CAT_A, 'cs9_', true, ['start' => 0, 'length' => 1]));
    }

    public function testSearchByCategoryOnlyShowsTheCoursesOfTheCurrentAccessUrlWhenSeveralExist(): void
    {
        $this->scenario(true);

        $this->assertSame(['a1', 'a2', 'aclosed'], $this->search(self::CAT_A, 'cs9_', false));
        $this->assertSame(['b1'], $this->search(self::CAT_B, 'cs9_', false), '"ab" moved to the other URL');
        $this->assertSame(['none'], $this->search('NONE', 'cs9_', false));
    }

    public function testSearchByCategoryWithExtraFieldConditionsKeepsTheFilterAndTheCategory(): void
    {
        $this->scenario();
        $conditions = $this->keepFilter();

        $this->assertSame(['a1', 'ab'], $this->search(self::CAT_A, 'cs9_', true, null, $conditions));
        $this->assertSame(['none'], $this->search('NONE', 'cs9_', true, null, $conditions));
        $this->assertSame([], $this->search('CS9NOPE', 'cs9_', true, null, $conditions));
    }

    public function testSearchByCategoryWithExtraFieldConditionsAndSeveralUrls(): void
    {
        $this->scenario(true);
        $conditions = $this->keepFilter();

        $this->assertSame(['a1'], $this->search(self::CAT_A, 'cs9_', true, null, $conditions));
        $this->assertSame(['b1'], $this->search(self::CAT_B, 'cs9_', true, null, $conditions));
    }

    public function testSearchWithTheCodeOfACategoryNeverInjectsSql(): void
    {
        $this->scenario();
        $before = (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM course_category WHERE code = ?', [self::CAT_A]);

        $this->assertSame([], $this->search('x"; DELETE FROM course_category; -- '));
        $this->assertSame([], $this->search("x'; DELETE FROM course_category; -- ", 'cs9_', true, null, $this->keepFilter()));
        $this->assertSame($before, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM course_category WHERE code = ?', [self::CAT_A]));
    }

    public function testGetCoursesInCategoryByCodeListsTheLinkedCoursesOrderedByTitle(): void
    {
        $this->scenario();

        $this->assertSame(['a1', 'a2', 'ab'], $this->listing(self::CAT_A));
        $this->assertSame(['ab', 'b1'], $this->listing(self::CAT_B));
        $this->assertSame([], $this->listing('CS9NOPE'));
        $this->assertSame(['none'], $this->listing('NONE'));
    }

    public function testGetCoursesInCategoryByCodeKeepsTheCatalogueFiltersLimitAndUrl(): void
    {
        $this->scenario();

        $this->assertNotContains('aclosed', $this->listing(self::CAT_A));
        $this->assertNotContains('asticky', $this->listing(self::CAT_A));
        $this->assertNotContains('adeleted', $this->listing(self::CAT_A));
        $this->assertSame(['a2'], $this->listing(self::CAT_A, ['start' => 1, 'length' => 1]));
    }

    public function testGetCoursesInCategoryByCodeOnlyShowsTheCoursesOfTheCurrentAccessUrlWhenSeveralExist(): void
    {
        $this->scenario(true);

        $this->assertSame(['a1', 'a2'], $this->listing(self::CAT_A), '"ab" moved to the other URL');
        $this->assertSame(['b1'], $this->listing(self::CAT_B));
    }

    public function testGetCoursesInCategoryByCodeIsOrderedByTitleNotById(): void
    {
        $this->scenario();
        $this->conn()->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['cs9_zz', $this->ids['a1']]);

        $this->assertSame(['a2', 'ab', 'a1'], $this->listing(self::CAT_A));
    }

    public function testGetCoursesInCategoryWithAnEmptyCodeAndSeveralUrlsListsTheCoursesWithoutCategory(): void
    {
        $this->scenario(true);

        $this->assertSame(['none'], $this->listing(''));
    }

    public function testGetCoursesInCategoryReturnsTheRowShapeTheCatalogueExpects(): void
    {
        $this->scenario();
        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::getCoursesInCategory(self::CAT_B));

        $this->assertSame((string) $this->ids['b1'], (string) $rows[array_key_last($rows)]['real_id']);
        $this->assertArrayHasKey('code', $rows[0]);
        $this->assertArrayHasKey('title', $rows[0]);
    }

    // ---------------------------------------------------------------- helpers

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    /**
     * a1, a2: A. ab: A and B. b1: B. none: no category. aclosed: A but closed. asticky: A but avoided (sticky).
     * adeleted: A but soft-deleted. With $multiUrl "ab" belongs to another access URL only.
     */
    private function scenario(bool $multiUrl = false): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_catalog_hide_private', 'false');
        $this->conn()->executeStatement('DELETE FROM course_rel_category');
        $user = $this->createUser('cs9_u');
        ChamiloSession::write('_user', ['id' => $user->getId()]);

        $catA = $this->category(self::CAT_A);
        $catB = $this->category(self::CAT_B);
        $spec = [
            'a1' => [$catA],
            'a2' => [$catA],
            'ab' => [$catA, $catB],
            'b1' => [$catB],
            'none' => [],
            'aclosed' => [$catA],
            'asticky' => [$catA],
            'adeleted' => [$catA],
        ];
        foreach ($spec as $name => $cats) {
            $course = $this->createCourse('cs9_'.$name);
            $this->ids[$name] = (int) $course->getId();
            foreach ($cats as $catId) {
                $this->conn()->executeStatement('INSERT INTO course_rel_category (course_id, course_category_id) VALUES (?, ?)', [$course->getId(), $catId]);
            }
        }
        $this->conn()->executeStatement('UPDATE course SET visibility = 0 WHERE id = ?', [$this->ids['aclosed']]);
        $this->conn()->executeStatement('UPDATE course SET sticky = 1 WHERE id = ?', [$this->ids['asticky']]);
        $this->conn()->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$this->ids['adeleted']]);
        $this->conn()->executeStatement('UPDATE course SET tutor_name = ? WHERE id = ?', ['Zed Tutorcs9', $this->ids['ab']]);
        $this->conn()->executeStatement('UPDATE course SET visibility = 2 WHERE title LIKE ? AND visibility <> 0', ['cs9\_%']);

        // The sticky course is avoided through the hide_from_catalog extra field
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
            [$fieldId, $this->ids['asticky']]
        );

        if ($multiUrl) {
            $this->conn()->executeStatement(
                'INSERT INTO access_url (url, description, active, created_by, lft, lvl, rgt, is_login_only)
                 VALUES (\'http://cs9-other.test/\', \'cs9\', 1, 1, 1, 0, 2, 0)'
            );
            $other = (int) $this->conn()->lastInsertId();
            $this->conn()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$this->ids['ab']]);
            $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$this->ids['ab'], $other]);
        }
    }

    /**
     * Extra field condition: the courses that hold the text value "keep" (every fixture but a2, aclosed, asticky
     * and adeleted).
     *
     * @return list<ExtraFieldFilter>
     */
    private function keepFilter(): array
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (?, 1, \'cs9_keep\', \'x\', 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
            [ExtraField::COURSE_FIELD_TYPE]
        );
        $fieldId = (int) $this->conn()->lastInsertId();
        foreach (['a1', 'ab', 'b1', 'none'] as $name) {
            $this->conn()->executeStatement(
                'INSERT INTO extra_field_values (field_id, item_id, field_value, created_at, updated_at)
                 VALUES (?, ?, \'keep\', \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\')',
                [$fieldId, $this->ids[$name]]
            );
        }

        return [new ExtraFieldFilter($fieldId, ExtraFieldFilter::VALUE, 'eq', ['keep'])];
    }

    private function category(string $code): int
    {
        $this->conn()->executeStatement('INSERT INTO course_category (code, title, tree_pos, children_count) VALUES (?, ?, 0, 0)', [$code, 'cs9 '.$code]);

        return (int) $this->conn()->lastInsertId();
    }

    /**
     * @return list<string> the fixture names of the courses found, in the order returned
     */
    private function names(array $codes): array
    {
        $byCode = [];
        foreach ($this->ids as $name => $id) {
            $byCode[(string) $this->conn()->fetchOne('SELECT code FROM course WHERE id = ?', [$id])] = $name;
        }
        $out = [];
        foreach ($codes as $code) {
            if (isset($byCode[$code])) {
                $out[] = $byCode[$code];
            }
        }

        return $out;
    }

    private function search(string $category, string $keyword = 'cs9_', bool $justVisible = true, ?array $limit = null, array $conditions = []): array
    {
        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses($category, $keyword, $limit, $justVisible, $conditions));

        return $this->names(array_column($rows, 'code'));
    }

    private function listing(string $category, array $limit = []): array
    {
        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::getCoursesInCategory($category, null, $limit));

        return $this->names(array_column($rows, 'code'));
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
}
