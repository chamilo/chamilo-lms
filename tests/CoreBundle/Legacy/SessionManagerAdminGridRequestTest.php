<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use ExtraField;
use InvalidArgumentException;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The "get_sessions" request of the sessions admin grid (public/main/inc/ajax/model.ajax.php,
 * getSessionGridOptions()) turned into structured options, and handed to SessionManager.
 *
 * model.ajax.php is a script that runs when included, so the function is extracted from its source.
 */
class SessionManagerAdminGridRequestTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private static bool $loaded = false;

    /**
     * @var array<string, int>
     */
    private array $f = [];

    /**
     * @var array<string, int>
     */
    private array $s = [];

    private array $savedRequest = [];

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        Container::setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $this->savedRequest = $_REQUEST;
        $_REQUEST = [];

        if (!self::$loaded && !\function_exists('getSessionGridOptions')) {
            $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
            $start = strpos($source, "/**\n * The options of the sessions admin grid");
            // Stop before the user report options: CourseUserListExtraFieldsTest extracts that block itself, and a
            // function declared by both would be a fatal error when the whole suite runs in one process.
            $end = strpos($source, "/**\n * The options of the user report lists");
            $this->assertNotFalse($start);
            $this->assertNotFalse($end);
            eval('use Chamilo\CoreBundle\Helpers\GridFilter; use Chamilo\CoreBundle\Helpers\ExtraFieldFilter; '.substr($source, $start, $end - $start));
            self::$loaded = true;
        }
    }

    protected function tearDown(): void
    {
        $_REQUEST = $this->savedRequest;
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function field(string $variable, int $valueType): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (3, ?, ?, ?, 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
            [$valueType, $variable, $variable]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function request(array $request, string $listType = 'simple', string $sidx = 'title', string $sord = 'asc', bool $paged = true, int $start = 0): array
    {
        $_REQUEST = $request;

        return getSessionGridOptions($sidx, $sord, $start, 10, $listType, $paged);
    }

    private function filtersParam(array $rules, string $groupOp = 'AND', array $more = []): array
    {
        return ['_search' => 'true', 'filters' => json_encode(['groupOp' => $groupOp, 'rules' => $rules] + $more)];
    }

    public function testWithoutSearchOnlyTheOrderAndPageAreSet(): void
    {
        $options = $this->request([]);

        $this->assertSame([], $options['filters']);
        $this->assertNull($options['search_filter']);
        $this->assertSame([], $options['extra_filters']);
        $this->assertSame('AND', $options['group_operator']);
        $this->assertSame(['title', 'asc'], $options['order']);
        $this->assertSame([0, 10], $options['limit']);
        $this->assertSame([40, 10], $this->request([], 'simple', 'title', 'asc', true, 40)['limit']);
        $this->assertArrayNotHasKey('statuses', $options);
        $this->assertArrayNotHasKey('access_dates', $options);

        $count = $this->request([], 'simple', '', '', false);
        $this->assertArrayNotHasKey('order', $count);
        $this->assertArrayNotHasKey('limit', $count);
    }

    public function testSingleSearchRuleKeepsOnlySafeFieldCharacters(): void
    {
        $options = $this->request(['_search' => 'true', 'searchField' => 's.title; DROP', 'searchOper' => 'in', 'searchString' => "x' OR 1=1"]);

        $this->assertEquals(new GridFilter('s.titleDROP', 'in', "x' OR 1=1"), $options['search_filter']);

        $this->assertNull($this->request(['searchField' => 's.title', 'searchOper' => 'eq', 'searchString' => 'x'])['search_filter'], 'No search, no rule.');
        $this->assertNotNull($this->request(['_force_search' => 'true', 'searchField' => 's.title', 'searchOper' => 'eq', 'searchString' => 'x'])['search_filter']);
        $this->assertNull($this->request(['_search' => 'true', 'searchField' => '', 'searchOper' => 'eq', 'searchString' => 'x'])['search_filter']);
    }

    public function testGridRulesAndTheGroupOperator(): void
    {
        $options = $this->request($this->filtersParam([
            ['field' => 'title', 'op' => 'cn', 'data' => 'abc'],
            ['field' => 'status', 'op' => 'eq', 'data' => '-1'],
            ['field' => 'visibility', 'op' => 'eq', 'data' => 2],
            ['field' => 'category_name', 'op' => 'bw', 'data' => 'cat'],
            ['field' => 'extra_access_start_date', 'op' => 'ge', 'data' => '2020-01-01'],
            ['field' => '', 'op' => 'eq', 'data' => 'x'],
        ], 'or'));

        $this->assertSame('OR', $options['group_operator']);
        $this->assertEquals([new GridFilter('title', 'cn', 'abc'), new GridFilter('category_name', 'bw', 'cat')], $options['filters'], 'A -1, a non-string value, the access date pseudo fields and an empty field are no rules.');

        $this->assertSame('AND', $this->request($this->filtersParam([], 'DROP TABLE'))['group_operator']);
        $this->assertEquals([new GridFilter('title', 'cn', 'a')], $this->request(['_search' => 'true', 'filters2' => json_encode(['groupOp' => 'AND', 'rules' => [['field' => 'title', 'op' => 'cn', 'data' => 'a']]])])['filters'], 'filters2 wins');

        $this->expectException(InvalidArgumentException::class);
        $this->request($this->filtersParam([['field' => 'title', 'op' => 'DROP', 'data' => 'a']]));
    }

    public function testExtraFieldRulesBecomeExtraFieldFilters(): void
    {
        $text = $this->field('s3rtext', ExtraField::FIELD_TYPE_TEXT);
        $select = $this->field('s3rselect', ExtraField::FIELD_TYPE_SELECT);
        $tag = $this->field('s3rtag', ExtraField::FIELD_TYPE_TAG);
        $double = $this->field('s3rdouble', ExtraField::FIELD_TYPE_DOUBLE_SELECT);

        $options = $this->request($this->filtersParam([
            ['field' => 'extra_s3rtext', 'op' => 'cn', 'data' => 'red'],
            ['field' => 'extra_s3rselect', 'op' => 'eq', 'data' => 'o1'],
            ['field' => 'extra_s3rtag', 'op' => 'cn', 'data' => 'js'],
            ['field' => 'extra_s3rdouble', 'op' => 'eq', 'data' => '5#6'],
            ['field' => 'extra_s3rdouble_second', 'op' => 'eq', 'data' => '7'],
            ['field' => 'extra_s3rnothing', 'op' => 'cn', 'data' => 'x'],
            ['field' => 'extra_s3rtext', 'op' => 'cn', 'data' => ['a', ' b']],
            ['field' => 'extra_s3rtext', 'op' => 'cn', 'data' => -1],
        ]));

        $this->assertEquals([
            new ExtraFieldFilter($text, ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($select, ExtraFieldFilter::OPTION, 'eq', ['o1']),
            new ExtraFieldFilter($tag, ExtraFieldFilter::TAG, 'cn', ['js']),
            new ExtraFieldFilter($double, ExtraFieldFilter::ANY),
            new ExtraFieldFilter($text, ExtraFieldFilter::VALUE, 'cn', ['a', ' b']),
        ], $options['extra_filters'], 'The first select of a double select, an unknown field and the -1 placeholder give no filter; the second select only asks for a value.');
        $this->assertSame([], $options['filters']);
    }

    public function testCustomAccessDatesAndStatuses(): void
    {
        $both = $this->request($this->filtersParam([], 'AND', ['custom_dates' => ['start_date' => '2020-01-01', 'end_date' => '2020-12-31']]));
        $this->assertSame(['start' => '2020-01-01', 'end' => '2020-12-31'], $both['access_dates']);

        $startOnly = $this->request($this->filtersParam([], 'AND', ['custom_dates' => ['start_date' => '2020-01-01']]));
        $this->assertSame(['start' => '2020-01-01', 'end' => null], $startOnly['access_dates']);

        $this->assertArrayNotHasKey('access_dates', $this->request($this->filtersParam([], 'AND', ['custom_dates' => ['end_date' => '2020-12-31']])), 'An end date alone is ignored, as before.');

        $this->assertSame([3], $this->request($this->filtersParam([], 'AND', ['filter_status' => '3']), 'simple')['statuses']);
        $this->assertSame([3], $this->request($this->filtersParam([], 'AND', ['filter_status' => '3']), 'custom')['statuses'], 'An explicit status wins over the custom list default.');
        $this->assertSame([Session::STATUS_PLANNED, Session::STATUS_PROGRESS], $this->request([], 'custom')['statuses']);
        $this->assertArrayNotHasKey('statuses', $this->request([], 'all'));
    }

    public function testSortColumnsAreAllowlistedAndExtraFieldsCanBeSortedOn(): void
    {
        $field = $this->field('s3rsort', ExtraField::FIELD_TYPE_TEXT);

        $this->assertSame(['category_name', 'desc'], $this->request([], 'simple', 'category_name', 'desc')['order']);
        $this->assertSame(['display_start_date', 'asc'], $this->request([], 'simple', 'display_start_date', 'asc')['order']);
        $this->assertSame(['title', 'desc'], $this->request([], 'simple', 'users', 'desc')['order'], 'A column that cannot be sorted on falls back to the title.');
        $this->assertSame(['title', 'asc'], $this->request([], 'simple', 'title; DROP TABLE session', 'asc')['order']);
        $this->assertSame(['field_id' => $field, 'direction' => 'desc'], $this->request([], 'simple', 'extra_s3rsort', 'desc')['order_by_extra_field']);
        $this->assertSame(['field_id' => $field, 'direction' => 'asc'], $this->request([], 'simple', 's3rsort', 'asc')['order_by_extra_field']);
    }

    public function testTheRequestFiltersTheSessionsEndToEnd(): void
    {
        $text = $this->field('s3rtext2', ExtraField::FIELD_TYPE_TEXT);
        foreach (['red apple' => 'one', 'green pear' => 'two', 'red plum' => 'three'] as $value => $title) {
            $this->conn()->executeStatement(
                'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position) VALUES (?, 0, 0, 0, 2, 1, 0)',
                ['s3r_'.$title]
            );
            $id = (int) $this->conn()->lastInsertId();
            $this->s[$title] = $id;
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
            $this->conn()->executeStatement(
                'INSERT INTO extra_field_values (field_id, field_value, item_id, comment, created_at, updated_at) VALUES (?, ?, ?, \'\', NOW(), NOW())',
                [$text, $value, $id]
            );
        }

        $options = $this->request($this->filtersParam([
            ['field' => 'extra_s3rtext2', 'op' => 'cn', 'data' => 'red'],
            ['field' => 'title', 'op' => 'bw', 'data' => 's3r_'],
        ]), 'simple', 'extra_s3rtext2', 'desc');

        $rows = SessionManager::getSessionsForAdmin($this->getAdmin()->getId(), $options, false, [], 'simple');
        $this->assertSame(['s3r_three', 's3r_one'], array_column($rows, 'title'), 'Sorted by the value of the extra field, descending.');

        $countOptions = $this->request($this->filtersParam([
            ['field' => 'extra_s3rtext2', 'op' => 'cn', 'data' => 'red'],
            ['field' => 'title', 'op' => 'bw', 'data' => 's3r_'],
        ]), 'all', 'title', 'asc', false);
        $this->assertSame(2, SessionManager::formatSessionsAdminForGrid($countOptions, true));
    }
}
