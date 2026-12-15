<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use ExtraField;
use FormValidator;
use InvalidArgumentException;
use SortableTable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use TrackingCourseLog;

/**
 * TrackingCourseLog::getUserData() and getNumberOfUsers(): the learners table of the course report. The users shown
 * are the ones of the id list handed by the caller (the course or session students): the function itself only adds
 * the invited-users exclusion, the access URL, the keyword, the class or group of the search form and the user extra
 * fields of the search form. This file pins those filters, the order, the page, the count and the shape of the rows.
 *
 * Every call goes through rows()/count() and the conditions are built by conditions(): the one place that knows the
 * shape of what the function takes.
 */
class TrackingCourseLogUserDataTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    private array $savedGet = [];

    /**
     * @var array<string, int>
     */
    private array $f = [];

    /**
     * @var array<string, int>
     */
    private array $u = [];

    /**
     * @var array<string, string>
     */
    private array $nameOf = [];

    /**
     * @var array<int, int> class ids by the number used in the tests
     */
    private array $cls = [];

    private int $grp = 0;

    private int $courseId = 0;

    private int $sessionId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => 1]);
        $httpSession->set('access_url_id', 1);
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::setRequest($request);
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $this->savedGet = $_GET;
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------ scope

    public function testOnlyTheUsersOfTheIdListAreShownAndTheInvitedOnesAreHiddenUnlessAsked(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->rows([])), 'inv (invited) is out of the default list');
        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['ids' => ['ann', 'bob']])));
        $this->assertSame(['ann', 'bob', 'inv'], $this->names($this->rows(['ids' => ['ann', 'bob', 'inv'], 'invited' => true])));
        $this->assertSame(['ann'], $this->names($this->rows(['ids' => ['ann', 'inv']])), 'invited users stay out');
        $this->assertSame([], $this->rows(['ids' => []]), 'no id: no user');
        $this->assertSame(0, $this->total(['ids' => []]));
        $this->assertSame([], $this->rows(['ids' => [0]]));
        $this->assertSame(['gus'], $this->names($this->rows(['ids' => ['gus']])), 'PINNED: no active or deleted filter, the id list is the scope');
        $this->assertSame(5, $this->total([]));
        $this->assertSame(3, $this->total(['invited' => true, 'ids' => ['ann', 'bob', 'inv']]));
    }

    public function testTheIdListIsNotTrustedAsTypedAndAnUnknownCourseGivesNothing(): void
    {
        $this->fixtures();

        $rows = TrackingCourseLog::getUserData(0, 10, 0, 'ASC', [], true, false, 'NOPE_'.$this->seq, 0, false, [(string) $this->u['ann'], $this->u['bob'].'; DROP TABLE user']);
        $this->assertSame([], $rows, 'no course: nothing');
        $rows = TrackingCourseLog::getUserData(0, 10, 0, 'ASC', [], true, false, $this->code(), 0, false, [(string) $this->u['ann'], $this->u['bob'].'; DROP TABLE user']);
        $this->assertSame(['ann', 'bob'], $this->names($rows), 'ids are cast to numbers');
    }

    public function testTheSessionOnlyChangesTheTrackingColumnsNotTheUsers(): void
    {
        $this->fixtures();

        $rows = $this->rows(['session' => $this->sessionId, 'ids' => ['ann', 'bob']]);
        $this->assertSame(['ann', 'bob'], $this->names($rows));
        $this->assertSame('', $rows[0][13], 'registered_at replaces the survey column in a session');
        $rows = $this->rows(['ids' => ['ann']]);
        $this->assertMatchesRegularExpression('#^\d+ / \d+$#', (string) $rows[0][13], 'survey column outside a session');
    }

    public function testTheAccessUrlHidesTheUsersOfAnotherUrlOnlyWhenThereIsASecondUrl(): void
    {
        $this->fixtures();
        $this->assertCount(6, $this->rows(['ids' => ['ann', 'bob', 'cat', 'dan', 'eve', 'zed']]), 'one URL: no scoping');

        $this->conn()->executeStatement(
            "INSERT INTO access_url (url, description, active, created_by, tms, lft, rgt, lvl, tree_root, limit_courses, limit_active_courses, limit_sessions, limit_users, limit_teachers, limit_disk_space, email, is_login_only)
             VALUES ('http://tcl-other-url.example/', '', 1, 1, NOW(), 1, 2, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)"
        );
        $this->assertTrue(api_get_multiple_access_url());
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->rows(['ids' => ['ann', 'bob', 'cat', 'dan', 'eve', 'zed']])), 'zed has no row for the URL');
        $this->assertSame(5, $this->total(['ids' => ['ann', 'bob', 'cat', 'dan', 'eve', 'zed']]));

        // A user of the other URL only is not a user of this one either
        $otherUrl = (int) $this->conn()->fetchOne('SELECT id FROM access_url WHERE url = ?', ['http://tcl-other-url.example/']);
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$otherUrl, $this->u['zed']]);
        $this->assertSame(['ann', 'bob', 'cat', 'dan', 'eve'], $this->names($this->rows(['ids' => ['ann', 'bob', 'cat', 'dan', 'eve', 'zed']])));
        $this->assertSame(5, $this->total(['ids' => ['ann', 'bob', 'cat', 'dan', 'eve', 'zed']]));
    }

    public function testTheKeywordIsALikeOnTheNamesAndTheEmailWithWildcardsAroundIt(): void
    {
        $this->fixtures();

        $_GET['user_keyword'] = 'Fbob';
        $this->assertSame(['bob'], $this->names($this->rows([])), 'firstname');
        $this->assertSame(1, $this->total([]));
        $_GET['user_keyword'] = 'Laaa';
        $this->assertSame(['cat'], $this->names($this->rows([])), 'lastname');
        $_GET['user_keyword'] = $this->nameOf['dan'];
        $this->assertSame(['dan'], $this->names($this->rows([])), 'username');
        $_GET['user_keyword'] = $this->nameOf['eve'].'@example';
        $this->assertSame(['eve'], $this->names($this->rows([])), 'email');
        $_GET['user_keyword'] = '  Fann ';
        $this->assertSame(['ann'], $this->names($this->rows([])), 'trimmed');
        $_GET['user_keyword'] = 'F';
        $this->assertCount(5, $this->rows([]), 'substring');
        $_GET['user_keyword'] = "x' OR '1'='1";
        $this->assertSame([], $this->rows([]));
        $_GET['user_keyword'] = '0';
        $this->assertCount(5, $this->rows([]), 'keyword 0 is empty()');
    }

    public function testAKeywordThatIsAnArrayMatchesNobody(): void
    {
        $this->fixtures();

        $_GET['user_keyword'] = ['Fann'];
        $this->assertSame([], $this->rows([]));
        $this->assertSame(0, $this->total([]));
    }

    // ------------------------------------------------------------------------------------------ order and page

    public function testTheColumnsOfTheOrder(): void
    {
        $this->fixtures();

        // col0 official code (cat and bob share it: tie), col3 username, col4 email
        $this->assertSame(['eve', 'ann', 'bob', 'cat', 'dan'], $this->order(['column' => 0, 'ids' => ['ann', 'bob', 'cat', 'dan', 'eve']]), 'official code, ties in any order');
        $this->assertSame(['dan', 'cat', 'bob', 'ann'], $this->order(['column' => 3, 'direction' => 'DESC', 'ids' => ['ann', 'bob', 'cat', 'dan']]), 'username');
        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->order(['column' => 4, 'ids' => ['dan', 'cat', 'bob', 'ann']]), 'email follows the username');
        // col1 and col2 are swapped when the platform sorts by first name; lastname order: Laaa (cat), Lann, Lbbb (dan), Lbob2
        $lastname = ['cat', 'ann', 'dan', 'bob'];
        $firstname = ['ann', 'bob', 'cat', 'dan'];
        $this->assertSame(api_sort_by_first_name() ? $firstname : $lastname, $this->order(['column' => 1, 'ids' => ['ann', 'bob', 'cat', 'dan']]));
        $this->assertSame(api_sort_by_first_name() ? $lastname : $firstname, $this->order(['column' => 2, 'ids' => ['ann', 'bob', 'cat', 'dan']]));
    }

    public function testTheDirectionDefaultsToAscendingAndIsCaseInsensitive(): void
    {
        $this->fixtures();

        $this->assertSame(['dan', 'cat', 'bob', 'ann'], $this->order(['column' => 3, 'direction' => 'desc', 'ids' => ['ann', 'bob', 'cat', 'dan']]));
        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->order(['column' => 3, 'direction' => 'sideways; DROP TABLE user', 'ids' => ['dan', 'cat', 'bob', 'ann']]));
        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->order(['column' => '3', 'direction' => null, 'ids' => ['dan', 'cat', 'bob', 'ann']]));
        $this->assertSame(['ann', 'bob', 'cat', 'dan'], $this->order(['column' => 3, 'direction' => 'ASC', 'ids' => ['dan', 'cat', 'bob', 'ann']]));
    }

    public function testTheOffsetAndTheNumberOfItems(): void
    {
        $this->fixtures();

        $ids = ['ann', 'bob', 'cat', 'dan', 'eve'];
        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['column' => 3, 'ids' => $ids, 'from' => 0, 'number' => 2])));
        $this->assertSame(['cat', 'dan'], $this->names($this->rows(['column' => 3, 'ids' => $ids, 'from' => 2, 'number' => 2])));
        $this->assertSame(['eve'], $this->names($this->rows(['column' => 3, 'ids' => $ids, 'from' => 4, 'number' => 10])));
        $this->assertSame([], $this->rows(['column' => 3, 'ids' => $ids, 'from' => 9, 'number' => 10]));
        $this->assertSame([], $this->rows(['column' => 3, 'ids' => $ids, 'from' => 0, 'number' => 0]), 'zero items is an empty page');
        $this->assertSame(5, $this->total(['ids' => $ids, 'from' => 2, 'number' => 1]), 'the count ignores the page');
        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['column' => 3, 'ids' => $ids, 'from' => '0', 'number' => '2'])), 'numeric strings');
    }

    public function testAnUnknownOrderColumnFallsBackToTheOfficialCode(): void
    {
        $this->fixtures();

        $ids = ['dan', 'eve', 'ann'];
        $expected = $this->order(['column' => 0, 'ids' => $ids]);
        $this->assertSame(['eve', 'ann', 'dan'], $expected);
        $this->assertSame($expected, $this->order(['column' => 9, 'ids' => $ids]));
        $this->assertSame($expected, $this->order(['column' => -1, 'ids' => $ids]));
    }

    public function testANegativePageIsTheFirstPageOrEmpty(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['column' => 3, 'from' => -5, 'number' => 2])));
        $this->assertSame([], $this->rows(['column' => 3, 'from' => 0, 'number' => -2]));
    }

    /**
     * With the setting "hide_course_report_graph" (courseLog.php) the report is a SortableTable that calls back
     * TrackingCourseLog: the callbacks it used to name no longer existed, the page died with a fatal error.
     */
    public function testTheSortableTableOfTheReportCountsAndListsTheUsersOfTheIdList(): void
    {
        $this->fixtures();
        $params = $this->conditions(['invited' => true, 'ids' => ['ann', 'bob', 'inv']]) + [
            'user_ids' => $this->ids(['ids' => ['ann', 'bob', 'inv']]),
            'session_id' => $this->sessionId,
            'course_code' => $this->code(),
        ];
        $table = new SortableTable(
            'users_tracking',
            ['TrackingCourseLog', 'getNumberOfUsersForTable'],
            ['TrackingCourseLog', 'getUserDataForTable'],
            3,
            20
        );
        $table->setDataFunctionParams($params);

        $this->assertSame(3, $table->get_total_number_of_items(), 'the invited user counts when asked');
        $rows = $table->get_table_data();
        $this->assertSame(['ann', 'bob', 'inv'], $this->names($rows));
        $this->assertSame('', $rows[0][13], 'the session of the report reaches the rows (registered_at in a session)');

        $params['include_invited_users'] = false;
        $params['user_ids'] = $this->ids(['ids' => ['ann', 'bob', 'inv']]);
        $table = new SortableTable('users_tracking', ['TrackingCourseLog', 'getNumberOfUsersForTable'], ['TrackingCourseLog', 'getUserDataForTable'], 3, 20);
        $table->setDataFunctionParams($params);
        $this->assertSame(2, $table->get_total_number_of_items());
        $this->assertSame(['ann', 'bob'], $this->names($table->get_table_data()));
    }

    public function testTheLegacyFragmentsAndMalformedFiltersAreRefused(): void
    {
        $this->fixtures();

        foreach (['where' => ' AND 1 = 1 ', 'inject_joins' => ' JOIN x ', 'inject_where' => 'x', 'inject_extra_fields' => 'x', 'order' => 'x', 'limit' => '1', 'field_value_to_join' => ['x']] as $key => $value) {
            try {
                TrackingCourseLog::getUserData(0, 10, 0, 'ASC', [$key => $value], true, false, $this->code(), 0, false, [$this->u['ann']]);
                $this->fail('The condition '.$key.' must be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }
        // Empty fragments (what the old form code returned when there was nothing to filter) are no fragments
        $rows = TrackingCourseLog::getUserData(0, 10, 0, 'ASC', ['where' => '', 'inject_joins' => null, 'extra_filters' => []], true, false, $this->code(), 0, false, [$this->u['ann']]);
        $this->assertSame(['ann'], $this->names($rows));
        foreach (['x', ['not a filter']] as $bad) {
            try {
                TrackingCourseLog::getUserData(0, 10, 0, 'ASC', ['extra_filters' => $bad], true, false, $this->code(), 0, false, [$this->u['ann']]);
                $this->fail('A malformed extra_filters must be refused');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheFirstSelectOfADoubleSelectNeverFiltersExceptWithoutAHash(): void
    {
        $this->fixtures();
        $variable = 'dblfx'.$this->seq;
        $fieldId = $this->field($variable, ExtraField::FIELD_TYPE_DOUBLE_SELECT);
        $form = new FormValidator('extra_fields', 'get');
        $form->addElement('select', 'extra_'.$variable, '', [], ['multiple' => 'multiple']);
        $extraField = new ExtraField('user');

        $this->assertSame([], $extraField->processExtraFieldSearchFilters(['extra_'.$variable => '12#7'], $form)['filters'], 'id#id: no condition, as before');
        $this->assertSame([], $extraField->processExtraFieldSearchFilters(['extra_'.$variable => ['12#7']], $form)['filters'], 'a list: no condition, as before');
        $filters = $extraField->processExtraFieldSearchFilters(['extra_'.$variable => '12'], $form)['filters'];
        $this->assertCount(1, $filters);
        $this->assertSame([$fieldId, ExtraFieldFilter::OPTION, 'eq', ['']], [$filters[0]->fieldId, $filters[0]->kind, $filters[0]->operator, $filters[0]->values], 'without a hash: LIKE the empty option, nobody');
    }

    public function testTheSearchFormRulesBecomeFiltersLikeTheLegacyCode(): void
    {
        $this->fixtures();
        $form = new FormValidator('extra_fields', 'get');
        $extraField = new ExtraField('user');
        $names = [];
        foreach (['text', 'select', 'tag'] as $key) {
            $names[$key] = 'extra_'.$this->variable($key);
            $form->addElement('select', $names[$key], '', [], ['multiple' => 'multiple']);
        }

        $result = $extraField->processExtraFieldSearchFilters([$names['text'] => 'red', $names['select'] => ['o1', 'o2'], $names['tag'] => ['js'], 'other' => 'x', $names['tag'].'_second' => 'y'], $form);
        $this->assertCount(3, $result['filters']);
        $this->assertSame([ExtraFieldFilter::VALUE, ExtraFieldFilter::OPTION, ExtraFieldFilter::TAG], array_map(static fn (ExtraFieldFilter $f): string => $f->kind, $result['filters']));
        $this->assertSame([$this->f['text'], $this->f['select'], $this->f['tag']], array_map(static fn (ExtraFieldFilter $f): int => $f->fieldId, $result['filters']));
        $this->assertSame([['red'], ['o1', 'o2'], ['js']], array_map(static fn (ExtraFieldFilter $f): array => $f->values, $result['filters']));
        $this->assertSame([$names['text'], $names['select'], $names['tag'], $names['tag'].'_second'], array_keys($result['fields']), 'the extra_ values, as the legacy code returned them');

        $this->assertSame([], $extraField->processExtraFieldSearchFilters(['extra_nonexistent' => 'x', $names['text'] => '', $names['select'] => '0'], $form)['filters'], 'unknown fields and empty values are no rules');
    }

    // ------------------------------------------------------------------------------------------ rows

    public function testTheShapeOfARowAndTheEscapingOfTheProfileValues(): void
    {
        $this->fixtures();

        $rows = $this->rows(['ids' => ['ann']]);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('B1', $row[0], 'official code');
        $this->assertSame($this->nameOf['ann'], $row[3], 'username');
        $this->assertSame(['Lann', 'Fann'], api_sort_by_first_name() ? [$row[2], $row[1]] : [$row[1], $row[2]]);
        $this->assertSame('0%', $row[5]);
        $this->assertStringContainsString('course_user_details.php', (string) end($row), 'the link is the last cell');
        $this->assertSame(array_values($row), $row, 'rows are lists');

        $this->conn()->executeStatement('UPDATE user SET lastname = ?, official_code = ? WHERE id = ?', ['<b>"x"</b>', 'A&B', $this->u['ann']]);
        $row = $this->rows(['ids' => ['ann']])[0];
        $this->assertSame('A&amp;B', $row[0]);
        $this->assertContains('&lt;b&gt;&quot;x&quot;&lt;/b&gt;', [$row[1], $row[2]]);
    }

    public function testTheCsvExportKeepsTheRawValuesAndStoresTheRowsInTheSession(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE user SET official_code = ? WHERE id = ?', ['A&B', $this->u['ann']]);

        $rows = TrackingCourseLog::getUserData(0, 10, 3, 'ASC', ['include_invited_users' => false], true, true, $this->code(), $this->sessionId, true, [$this->u['ann']]);
        $this->assertSame('A&B', $rows[0][4], 'raw, not escaped');
        $csv = ChamiloSession::read('csv_content');
        $this->assertCount(1, $csv);
        $this->assertSame('A&B', $csv[0]['official_code']);
        $this->assertSame($this->nameOf['ann'], $csv[0]['username']);
        $this->assertArrayHasKey('session_name', $csv[0]);
        $this->assertArrayNotHasKey('link', $csv[0]);
    }

    // ------------------------------------------------------------------------------------------ class and group

    public function testTheClassAndTheGroupOfTheSearchForm(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['class' => 701])));
        $this->assertSame(['bob', 'cat'], $this->names($this->rows(['class' => 702])));
        $this->assertSame(['ann', 'dan'], $this->names($this->rows(['group' => 801])));
        $this->assertSame(2, $this->total(['class' => 701]));
        $this->assertSame(2, $this->total(['group' => 801]));
        $this->assertSame([], $this->rows(['class' => 799]), 'a class nobody is in');
        $this->assertSame(['ann'], $this->names($this->rows(['class' => 701, 'ids' => ['ann', 'cat']])), 'still inside the id list');
        $this->assertSame(['bob'], $this->names($this->rows(['class' => 701, 'extra' => [['text', 'dark red']]])), 'class and extra field are ANDed when both are given');
    }

    // ------------------------------------------------------------------------------------------ extra fields

    public function testATextFieldContainsTheValueAndUsersWithoutValueAreOut(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['extra' => [['text', 'red']]])), 'substring: red and dark red');
        $this->assertSame(['bob'], $this->names($this->rows(['extra' => [['text', 'dark']]])));
        $this->assertSame(['cat', 'dan'], $this->names($this->rows(['extra' => [['text', '1']]])), '1 matches 1 and 10');
        $this->assertSame([], $this->rows(['extra' => [['text', 'zzz']]]));
        $this->assertSame(2, $this->total(['extra' => [['text', 'red']]]));
        $this->assertSame(['ann'], $this->names($this->rows(['extra' => [['text', 'red']], 'ids' => ['ann', 'eve']])), 'eve has no value: out');
        $this->assertSame([], $this->rows(['extra' => [['text', "red'; DROP TABLE user; --"]], 'ids' => ['ann']]), 'a quote is only text');
        $this->assertSame([], $this->rows(['extra' => [['text', "red' OR '1'='1"]]]));
    }

    public function testSeveralValuesOfOneFieldAreOredAsSubstrings(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob', 'cat'], $this->names($this->rows(['extra' => [['text', ['red', '10']]]])));
        $this->assertSame(['cat', 'dan'], $this->names($this->rows(['extra' => [['text', ['10', '1']]]])), 'PINNED: 1 matches 10');
        $this->assertSame(['bob'], $this->names($this->rows(['extra' => [['text', ['dark red;blue']]]])));
        $this->assertSame(['ann', 'bob'], $this->names($this->rows(['extra' => [['text', ['red', 'zzz']]]])));
    }

    public function testASelectFieldMatchesTheOptionsAndAnUnknownStoredValueIsOut(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'cat'], $this->names($this->rows(['extra' => [['select', 'o1']]])));
        $this->assertSame(['bob'], $this->names($this->rows(['extra' => [['select', 'o2']]])));
        $this->assertSame(['ann', 'bob', 'cat'], $this->names($this->rows(['extra' => [['select', ['o1', 'o2']]]])));
        $this->assertSame([], $this->rows(['extra' => [['select', 'not-an-option']]]), 'dan holds a value that is not an option');
        $this->assertSame(['ann', 'bob', 'cat'], $this->names($this->rows(['extra' => [['select', 'o']]])), 'PINNED: LIKE on the option, o matches o1 and o2');
    }

    public function testSeveralFieldsAreAnded(): void
    {
        $this->fixtures();

        $this->assertSame(['ann'], $this->names($this->rows(['extra' => [['text', 'red'], ['select', 'o1']]])));
        $this->assertSame([], $this->rows(['extra' => [['text', 'dark'], ['select', 'o1']]]));
        $this->assertSame(['ann'], $this->namesUnique($this->rows(['extra' => [['text', 'red'], ['select', 'o1'], ['tag', ['js']]]])), 'three fields are all required');
    }

    public function testATagFieldMatchesAnyOfTheTags(): void
    {
        $this->fixtures();

        $this->assertSame(['ann', 'bob'], $this->namesUnique($this->rows(['extra' => [['tag', ['php']]]])));
        $this->assertSame(['ann'], $this->namesUnique($this->rows(['extra' => [['tag', ['js']]]])));
        $this->assertSame(['ann', 'dan'], $this->namesUnique($this->rows(['extra' => [['tag', ['js', 'java']]]])), 'OR across the tags');
        $this->assertSame(['ann'], $this->namesUnique($this->rows(['extra' => [['tag', ['js']], ['text', 'red']]])));
        $this->assertSame([], $this->rows(['extra' => [['tag', ['cobol']]]]));
        $this->assertSame(['ann', 'dan'], $this->namesUnique($this->rows(['extra' => [['tag', ['j']]]])), 'substring: js and java');
        $this->assertSame(2, $this->total(['extra' => [['tag', ['js', 'java']]]]), 'the count is distinct users');
    }

    public function testAUserIsOneRowWhateverTheNumberOfJoinedTagsAndValues(): void
    {
        $this->fixtures();

        // ann has two tags and two values: the joins used to give her one row per combination
        $names = $this->names($this->rows(['extra' => [['tag', ['js', 'php']]]]));
        $this->assertSame(['ann', 'bob'], array_values(array_unique($names)));
        $this->assertSame(1, \count(array_keys($names, 'ann', true)), 'one row per user, whatever the number of joined tags and values');
        $this->assertSame(1, $this->total(['extra' => [['tag', ['js', 'php']]], 'ids' => ['ann']]), 'the count is distinct users');
    }

    public function testTheValuesAreOnlyEverBoundNotInterpreted(): void
    {
        $this->fixtures();

        $this->assertSame([], $this->rows(['extra' => [['text', '" OR 1=1 OR "']]]));
        $this->assertSame([], $this->rows(['extra' => [['tag', ['x") OR (1=1']]]]));
        $this->assertSame([], $this->rows(['extra' => [['select', "o1' OR '1'='1"]]]));
        $this->assertCount(5, $this->rows([]), 'the users table is still there');
    }

    // ------------------------------------------------------------------------------------------ helpers

    /**
     * @param array<string, mixed> $p ids (keys), invited, column, direction, from, number, session, class, group,
     *                                extra ([fieldKey, value|list]...)
     */
    private function rows(array $p): array
    {
        return TrackingCourseLog::getUserData(
            $p['from'] ?? 0,
            $p['number'] ?? 100,
            \array_key_exists('column', $p) ? $p['column'] : 3,
            \array_key_exists('direction', $p) ? $p['direction'] : 'ASC',
            $this->conditions($p),
            true,
            false,
            $this->code(),
            (int) ($p['session'] ?? 0),
            false,
            $this->ids($p)
        );
    }

    private function total(array $p): int
    {
        return TrackingCourseLog::getUserData(0, 0, 0, '', $this->conditions($p) + ['get_count' => true], true, false, $this->code(), (int) ($p['session'] ?? 0), false, $this->ids($p));
    }

    private function ids(array $p): array
    {
        return array_map(fn (int|string $key): int => \is_int($key) ? $key : $this->u[$key], $p['ids'] ?? ['ann', 'bob', 'cat', 'dan', 'eve']);
    }

    /**
     * The conditions the report page builds: the class or group of the search form, or the rules of the extra
     * fields form (processExtraFieldSearch), plus the course and the invited users flag.
     */
    private function conditions(array $p): array
    {
        $conditions = [];
        if (isset($p['class'])) {
            $conditions['class_id'] = $this->cls[$p['class']] ?? (int) $p['class'];
        }
        if (isset($p['group'])) {
            $conditions['group_id'] = $this->grp;
        }
        if (isset($p['extra'])) {
            $values = [];
            $form = new FormValidator('extra_fields', 'get');
            foreach ($p['extra'] as [$key, $value]) {
                $variable = 'extra_'.$this->variable($key);
                $values[$variable] = $value;
                $form->addElement('select', $variable, '', [], ['multiple' => 'multiple']);
            }
            // The boundary of the page: the rules of the search form, as filters
            $conditions['extra_filters'] = (new ExtraField('user'))->processExtraFieldSearchFilters($values, $form)['filters'];
        }
        $conditions['course_id'] = $this->courseId;
        $conditions['include_invited_users'] = (bool) ($p['invited'] ?? false);

        return $conditions;
    }

    private function variable(string $key): string
    {
        return $this->varOf[$key];
    }

    /**
     * @var array<string, string>
     */
    private array $varOf = [];

    private function code(): string
    {
        return 'TCL'.$this->seq.'CODE';
    }

    /**
     * @return list<string> the usernames (without the unique prefix) in the order of the list
     */
    private function names(array $rows): array
    {
        return array_values(array_map(fn (array $row): string => $this->short((string) $row[3]), $rows));
    }

    private function namesUnique(array $rows): array
    {
        return array_values(array_unique($this->names($rows)));
    }

    private function order(array $p): array
    {
        return $this->names($this->rows($p));
    }

    private function short(string $username): string
    {
        return preg_replace('/^tcl\d+_/', '', preg_replace('/_\d+$/', '', $username));
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function fixtures(): void
    {
        $this->seq++;
        $code = $this->code();
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['tcl_course', $code, $code, $code.$this->seq]
        );
        $this->courseId = (int) $this->conn()->lastInsertId();

        // ann (B1), bob and cat (B2), dan (B3), eve (A0, inactive), inv invited, gus soft deleted, zed without URL
        $spec = [
            'ann' => ['official_code' => 'B1'],
            'bob' => ['official_code' => 'B2', 'lastname' => 'Lbob2'],
            'cat' => ['official_code' => 'B2', 'lastname' => 'Laaa'],
            'dan' => ['official_code' => 'B3', 'lastname' => 'Lbbb'],
            'eve' => ['official_code' => 'A0', 'active' => 0],
            'inv' => ['status' => INVITEE],
            'gus' => ['active' => -2],
            'zed' => ['no_url' => true],
        ];
        foreach ($spec as $key => $attributes) {
            $this->u[$key] = $this->rawUser($key, $attributes);
        }

        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position, description) VALUES (?, 0, 0, 0, 1, 0, 0, \'\')',
            ['tcl_session']
        );
        $this->sessionId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$this->sessionId]);
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$this->sessionId, $this->courseId]);

        // Classes 701 (ann, bob) and 702 (bob, cat); course group 801 (ann, dan)
        foreach ([701, 702] as $class) {
            $this->conn()->executeStatement(
                'INSERT INTO usergroup (title, group_type, visibility, allow_members_leave_group, created_at, updated_at) VALUES (?, 0, \'1\', 0, NOW(), NOW())',
                ['tcl_class_'.$class.'_'.$this->seq]
            );
            $this->cls[$class] = (int) $this->conn()->lastInsertId();
        }
        foreach ([[701, 'ann'], [701, 'bob'], [702, 'bob'], [702, 'cat']] as [$class, $user]) {
            $this->conn()->executeStatement('INSERT INTO usergroup_rel_user (user_id, usergroup_id, relation_type) VALUES (?, ?, 1)', [$this->u[$user], $this->cls[$class]]);
        }
        $this->conn()->executeStatement(
            'INSERT INTO c_group_info (title, status, max_student, doc_state, calendar_state, work_state, announcements_state, forum_state, wiki_state, chat_state, self_registration_allowed, self_unregistration_allowed, document_access) VALUES (?, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)',
            ['tcl_group_'.$this->seq]
        );
        $this->grp = (int) $this->conn()->lastInsertId();
        foreach (['ann', 'dan'] as $user) {
            $this->conn()->executeStatement('INSERT INTO c_group_rel_user (user_id, group_id, c_id, status, role) VALUES (?, ?, ?, 0, \'\')', [$this->u[$user], $this->grp, $this->courseId]);
        }

        foreach (['text' => 1, 'select' => 4, 'tag' => 10] as $key => $valueType) {
            $variable = $key.'fx'.$this->seq;
            $this->varOf[$key] = $variable;
            $this->f[$key] = $this->field($variable, $valueType);
        }
        foreach ([['ann', 'red'], ['bob', 'dark red;blue'], ['cat', '10'], ['dan', '1']] as [$key, $v]) {
            $this->value($this->f['text'], $this->u[$key], $v);
        }
        foreach (['o1', 'o2', 'o3'] as $o) {
            $this->conn()->executeStatement('INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, 0)', [$this->f['select'], $o, $o]);
        }
        $this->value($this->f['select'], $this->u['ann'], 'o1');
        $this->value($this->f['select'], $this->u['bob'], 'o2');
        $this->value($this->f['select'], $this->u['cat'], 'o1');
        $this->value($this->f['select'], $this->u['dan'], 'not-an-option');
        $this->tag($this->u['ann'], 'js');
        $this->tag($this->u['ann'], 'php');
        $this->tag($this->u['bob'], 'php');
        $this->tag($this->u['dan'], 'java');
    }

    private function rawUser(string $key, array $attributes): int
    {
        $name = 'tcl'.$this->seq.'_'.$key.'_'.getmypid();
        $this->nameOf[$key] = $name;
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, ?, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), ?)',
            [
                $name, $name, $name.'@example.com', $name.'@example.com', 'F'.$key, $attributes['lastname'] ?? 'L'.$key,
                json_encode(['ROLE_USER']), $attributes['status'] ?? 5, $attributes['active'] ?? 1, $attributes['official_code'] ?? '',
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($attributes['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);
        }

        return $id;
    }

    private function field(string $variable, int $valueType): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (1, ?, ?, ?, 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
            [$valueType, $variable, $variable.' label']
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
}
