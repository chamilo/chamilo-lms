<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ExtraField as ExtraFieldEntity;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CourseCategory;
use CoursesAndSessionsCatalog;
use Database;
use Doctrine\DBAL\Connection;
use ExtraField;
use FormValidator;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const E_WARNING;

/**
 * The catalogue course search with the extra field rules of the search form (auth/courses.php):
 * CoursesAndSessionsCatalog::searchCourses() / searchAndSortCourses() fed by the rules of the course extra fields
 * form. Fixtures start with "cx16_".
 *
 * The conditions go through conditions(): the one place that knows what the page hands to the search.
 */
final class CoursesCatalogExtraFieldsSearchTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const CAT = 'CX16A';

    /**
     * @var array<string, int> name => course id
     */
    private array $ids = [];

    /**
     * @var array<string, int> key => extra field id
     */
    private array $f = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/auth/courses.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    // ------------------------------------------------------------------------------------------ one field

    public function testATextFieldMatchesTheValuesAsASubstring(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2', 'c5'], $this->search([['text', 'red']], 'ALL', false), 'dark red, reddish: substring; c5 closed only when not just visible');
        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red']]));
        $this->assertSame(['c3', 'c4'], $this->search([['text', '1']]), '"1" matches "10"');
        $this->assertSame([], $this->search([['text', 'nothing']]));
    }

    public function testSeveralValuesOfATextFieldMatchAnyOfThemAsASubstring(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2', 'c3', 'c4'], $this->search([['text', ['red', '1']]]));
        $this->assertSame(['c1', 'c2'], $this->search([['text', ['blue', 'reddish']]]));
    }

    public function testASelectFieldMatchesItsOptionAsASubstring(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c3'], $this->search([['select', ['o1']]]));
        $this->assertSame(['c1', 'c2', 'c3'], $this->search([['select', ['o1', 'o2']]]));
        $this->assertSame([], $this->search([['select', ['o3']]]));
        $this->assertSame(['c1', 'c2', 'c3'], $this->search([['select', ['o']]]), 'substring of the option value');
        $this->assertSame([], $this->search([['select', ['not-an-option']]]), 'a stored value that is not an option never matches');
    }

    public function testATagFieldMatchesAnyOfTheTags(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2'], $this->search([['tag', ['php']]]));
        $this->assertSame(['c1', 'c4'], $this->search([['tag', ['js', 'java']]]), 'OR across the tags');
        $this->assertSame(['c1', 'c4'], $this->search([['tag', ['j']]]), 'substring of the tag');
        $this->assertSame([], $this->search([['tag', ['nothing']]]));
    }

    public function testTheFirstSelectOfADoubleSelectNeverFiltersExceptWithoutAHash(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2', 'c3', 'c4'], $this->search([['double', '12#7']], 'ALL', true), 'id#id: no condition');
        $this->assertSame([], $this->search([['double', '12']]), 'without a hash: LIKE the empty option, nobody');
    }

    // ------------------------------------------------------------------------------------------ several fields

    public function testSeveralFieldsAreAnded(): void
    {
        $this->scenario();

        $this->assertSame(['c1'], $this->search([['text', 'red'], ['select', ['o1']]]));
        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red'], ['tag', ['php']]]));
        $this->assertSame(['c1'], $this->search([['text', 'red'], ['select', ['o1', 'o2']], ['tag', ['js']]]));
        $this->assertSame([], $this->search([['text', '10'], ['tag', ['js']]]));
    }

    // ------------------------------------------------------------------------------------------ the rest of the query

    public function testTheCategoryCodeAndTheExtraFieldsAreBothRequired(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red']], self::CAT));
        $this->assertSame(['c1'], $this->search([['select', ['o1']]], self::CAT));
        $this->assertSame(['c3', 'c4'], $this->search([['text', '1']], 'NONE'));
        $this->assertSame([], $this->search([['text', 'red']], 'CX16NOPE'));
        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red']], ''), 'an empty code is no category');
        $this->assertSame([], $this->search([['text', 'red']], "x' OR '1'='1"));
    }

    public function testTheKeywordKeepsItsLikeSemanticsWithTheExtraFields(): void
    {
        $this->scenario();

        $this->assertSame(['c2'], $this->search([['text', 'red']], 'ALL', true, 'cx16_c2'));
        $this->assertSame(['c1'], $this->search([['text', 'red']], 'ALL', true, 'Tutorcx16'), 'the tutor name too');
        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red']], 'ALL', true, 'cx16%c'), 'the wildcards of the keyword are not escaped');
        $this->assertSame([], $this->search([['text', 'red']], 'ALL', true, "cx16_c2' OR '1'='1"));
    }

    public function testTheVisibilityTheAvoidedAndTheDeletedCoursesStayOut(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2', 'c5'], $this->search([['text', 'red']], 'ALL', false));
        $this->assertNotContains('c6', $this->search([['text', 'red']], 'ALL', false), 'deleted');
        $this->assertNotContains('c7', $this->search([['text', 'red']], 'ALL', false), 'hidden from the catalogue');
        $this->assertNotContains('c5', $this->search([['text', 'red']], 'ALL', true), 'closed');
    }

    public function testOnlyTheCoursesOfTheCurrentAccessUrlAreShownWhenSeveralExist(): void
    {
        $this->scenario(true);

        $this->assertSame(['c1', 'c5'], $this->search([['text', 'red']], 'ALL', false), 'c2 is in the other URL only');
        $this->assertSame(['c1', 'c5'], $this->search([['text', 'red']], self::CAT, false));
        $this->assertSame(['c1'], $this->search([['select', ['o1', 'o2']]]), 'c3 is in no URL, c2 in the other');
    }

    public function testTheOrderIsTheTitleThenTheVisualCodeNotTheId(): void
    {
        $this->scenario();
        $this->conn()->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['cx16_zz', $this->ids['c1']]);

        $this->assertSame(['c2', 'c1'], $this->search([['text', 'red']]));
    }

    public function testTheLimitCutsTheOrderedResult(): void
    {
        $this->scenario();

        $this->assertSame(['c2'], $this->search([['select', ['o1', 'o2']]], 'ALL', true, 'cx16_', ['start' => 1, 'length' => 1]));
        $this->assertSame(['c1', 'c2'], $this->search([['select', ['o1', 'o2']]], 'ALL', true, 'cx16_', ['start' => 0, 'length' => 2]));
        $this->assertSame(['c3'], $this->search([['select', ['o1', 'o2']]], 'ALL', true, 'cx16_', ['start' => 2, 'length' => 5]));
    }

    public function testALimitWithoutALengthShowsTwelveCoursesAndWithoutAStartStartsAtTheFirst(): void
    {
        $this->scenario();

        $this->assertSame(['c1', 'c2', 'c3'], $this->search([['select', ['o1', 'o2']]], 'ALL', true, 'cx16_', ['start' => 0]));
        $this->assertSame(['c1', 'c2'], $this->search([['select', ['o1', 'o2']]], 'ALL', true, 'cx16_', ['length' => 2]));
    }

    public function testACourseWithSeveralMatchingValuesIsListedOnce(): void
    {
        $this->scenario();
        // c1 has two text values ("red", "reddish") and two tags
        $this->assertSame(['c1', 'c2'], $this->search([['text', 'red']]));
        $this->assertSame(['c1', 'c2'], $this->search([['tag', ['php', 'js']]]));
        $rows = $this->quiet(fn (): array => CoursesAndSessionsCatalog::searchCourses('ALL', 'cx16_', null, true, $this->conditions([['text', 'red']])));
        $this->assertCount(2, $rows);
    }

    public function testSearchAndSortCoursesKeepsTheFilterTheSortAndTheSlice(): void
    {
        $this->scenario();
        $conditions = $this->conditions([['select', ['o1', 'o2']]]);

        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchAndSortCourses('ALL', 'cx16_', ['start' => 1, 'length' => 5], true, $conditions, ['title']));

        $this->assertSame(['c2', 'c3'], $this->names(array_column($rows, 'code')));
    }

    public function testTheCountOfACategoryIgnoresTheExtraFieldConditions(): void
    {
        // PINNED: CourseCategory::countCoursesInCategory() takes the conditions but never uses them
        $this->scenario();
        $conditions = $this->conditions([['text', 'nothing']]);

        $this->assertSame(2, CourseCategory::countCoursesInCategory(self::CAT, '', true, $conditions));
    }

    public function testLegacySqlFragmentsAreRefused(): void
    {
        $this->scenario();
        $fragment = [
            'inject_joins' => '',
            'where' => " AND course.title = 'cx16_c1' ",
            'inject_where' => '',
            'inject_extra_fields' => '',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses('ALL', 'cx16_', null, true, $fragment));
    }

    public function testSomethingThatIsNotAListOfFiltersIsRefused(): void
    {
        $this->scenario();

        $this->expectException(InvalidArgumentException::class);
        $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses('ALL', 'cx16_', null, true, 'AND 1 = 1'));
    }

    // ------------------------------------------------------------------------------------------ helpers

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    /**
     * @param list<array{0: string, 1: string|list<string>}> $rules key of the field and value of the form
     *
     * @return list<string> the fixture names of the courses found, in the order returned
     */
    private function search(array $rules, string $category = 'ALL', bool $justVisible = true, string $keyword = 'cx16_', ?array $limit = null): array
    {
        $conditions = $this->conditions($rules);
        $rows = $this->quiet(static fn (): array => CoursesAndSessionsCatalog::searchCourses($category, $keyword, $limit, $justVisible, $conditions));

        return $this->names(array_column($rows, 'code'));
    }

    /**
     * What auth/courses.php hands to the search: the rules of the course extra fields form.
     */
    private function conditions(array $rules): array
    {
        $values = [];
        $form = new FormValidator('extra_fields', 'get');
        foreach ($rules as [$key, $value]) {
            $variable = 'extra_'.$this->var($key);
            $values[$variable] = $value;
            $form->addElement('select', $variable, '', [], ['multiple' => 'multiple']);
        }

        return (new ExtraField('course'))->processExtraFieldSearchFilters($values, $form)['filters'];
    }

    private function var(string $key): string
    {
        return $key.'cx'.$this->seq;
    }

    /**
     * c1: A, text red + reddish, select o1, tags js and php. c2: A, text "dark red;blue", select o2, tag php.
     * c3: no category, text 10, select o1. c4: no category, text 1, tag java. c5: closed, text red.
     * c6: soft-deleted, text red. c7: hidden from the catalogue, text red. Double select: c1..c4 hold "12:7".
     * With $multiUrl c2 belongs to another access URL only and c3 to none.
     */
    private function scenario(bool $multiUrl = false): void
    {
        ++$this->seq;
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_catalog_hide_private', 'false');
        $this->conn()->executeStatement('DELETE FROM course_rel_category');
        $user = $this->createUser('cx16_u'.$this->seq);
        ChamiloSession::write('_user', ['id' => $user->getId()]);

        $this->conn()->executeStatement('INSERT INTO course_category (code, title, tree_pos, children_count) VALUES (?, ?, 0, 0)', [self::CAT, 'cx16']);
        $category = (int) $this->conn()->lastInsertId();
        foreach (['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7'] as $name) {
            $course = $this->createCourse('cx16_'.$name);
            $this->ids[$name] = (int) $course->getId();
        }
        foreach (['c1', 'c2', 'c5', 'c6', 'c7'] as $name) {
            $this->conn()->executeStatement('INSERT INTO course_rel_category (course_id, course_category_id) VALUES (?, ?)', [$this->ids[$name], $category]);
        }
        $this->conn()->executeStatement('UPDATE course SET visibility = 2 WHERE title LIKE ?', ['cx16\_%']);
        $this->conn()->executeStatement('UPDATE course SET visibility = 0 WHERE id = ?', [$this->ids['c5']]);
        $this->conn()->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$this->ids['c6']]);
        $this->conn()->executeStatement('UPDATE course SET tutor_name = ? WHERE id = ?', ['Zed Tutorcx16', $this->ids['c1']]);

        $this->conn()->executeStatement('DELETE FROM extra_field WHERE variable = ?', ['hide_from_catalog']);
        $hide = $this->field('hide_from_catalog', 1, 0);
        $this->value($hide, $this->ids['c7'], '1');

        foreach (['text' => 1, 'select' => 4, 'tag' => 10, 'double' => 8] as $key => $valueType) {
            $this->f[$key] = $this->field($this->var($key), $valueType, 1);
        }
        foreach ([['c1', 'red'], ['c1', 'reddish'], ['c2', 'dark red;blue'], ['c3', '10'], ['c4', '1'], ['c5', 'red'], ['c6', 'red'], ['c7', 'red']] as [$name, $v]) {
            $this->value($this->f['text'], $this->ids[$name], $v);
        }
        foreach (['o1', 'o2', 'o3'] as $o) {
            $this->conn()->executeStatement('INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, 0)', [$this->f['select'], $o, $o]);
        }
        $this->value($this->f['select'], $this->ids['c1'], 'o1');
        $this->value($this->f['select'], $this->ids['c2'], 'o2');
        $this->value($this->f['select'], $this->ids['c3'], 'o1');
        $this->value($this->f['select'], $this->ids['c4'], 'not-an-option');
        foreach ([['c1', 'js'], ['c1', 'php'], ['c2', 'php'], ['c4', 'java']] as [$name, $tag]) {
            $this->tag($this->ids[$name], $tag);
        }
        foreach (['c1', 'c2', 'c3', 'c4'] as $name) {
            $this->value($this->f['double'], $this->ids[$name], '12:7');
        }

        if ($multiUrl) {
            $this->conn()->executeStatement(
                'INSERT INTO access_url (url, description, active, created_by, lft, lvl, rgt, is_login_only)
                 VALUES (\'http://cx16-other.test/\', \'cx16\', 1, 1, 1, 0, 2, 0)'
            );
            $other = (int) $this->conn()->lastInsertId();
            $this->conn()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id IN (?, ?)', [$this->ids['c2'], $this->ids['c3']]);
            $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$this->ids['c2'], $other]);
        }
    }

    private function field(string $variable, int $valueType, int $filter): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (?, ?, ?, ?, 0, 1, 1, 1, ?, \'2020-01-01 00:00:00\', 0)',
            [ExtraFieldEntity::COURSE_FIELD_TYPE, $valueType, $variable, $variable.' label', $filter]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function value(int $fieldId, int $itemId, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, field_value, item_id, comment, created_at, updated_at)
             VALUES (?, ?, ?, \'\', \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\')',
            [$fieldId, $value, $itemId]
        );
    }

    private function tag(int $itemId, string $tag): void
    {
        $fieldId = $this->f['tag'];
        $tagId = $this->conn()->fetchOne('SELECT id FROM tag WHERE field_id = ? AND tag = ?', [$fieldId, $tag]);
        if (false === $tagId) {
            $this->conn()->executeStatement('INSERT INTO tag (field_id, tag, count) VALUES (?, ?, 1)', [$fieldId, $tag]);
            $tagId = (int) $this->conn()->lastInsertId();
        }
        $this->conn()->executeStatement('INSERT INTO extra_field_rel_tag (field_id, tag_id, item_id) VALUES (?, ?, ?)', [$fieldId, $tagId, $itemId]);
    }

    /**
     * @return list<string>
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
