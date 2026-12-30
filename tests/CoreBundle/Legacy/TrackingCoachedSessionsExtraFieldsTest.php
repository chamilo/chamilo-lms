<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

/**
 * Tracking::get_sessions_coached_by_user(): the sessions a user coaches as general coach (session_rel_user) or as
 * course coach (session_rel_course_rel_user), on the current access URL, with the extra field rules, the keyword,
 * the order, the page and the shapes. TrackingCoachCharacterizationTest pins the plain relations; this file pins
 * what goes through the extra field options, the duplicates of the joins and the limits of the merged list.
 *
 * The extra field rules are given through extraOptions(), the one place that knows the shape of the options.
 */
class TrackingCoachedSessionsExtraFieldsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    /**
     * @var array<string, int>
     */
    private array $f = [];

    private int $coach = 0;

    /**
     * Coached sessions, by title order: a (general), b (course coach), c (both), d (general), f (course coach, no extra
     * value). e is coached by somebody else and "out" is on another URL.
     *
     * @var array<string, int>
     */
    private array $s = [];

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::setRequest($request);
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $_GET = [];
    }

    // ------------------------------------------------------------------------------------------ relations

    public function testBothRelationsAreListedOnceAndOtherSessionsAreNot(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['a', 'b', 'c', 'd', 'f']), $this->ids([]));
        $this->assertSame(5, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true));
        // c is both general coach and course coach: once; the course coach branch is not the general coach one
        $other = $this->rawUser('other');
        $this->assertSame([], Tracking::get_sessions_coached_by_user($other));
        $this->assertSame(0, Tracking::get_sessions_coached_by_user($other, 0, 0, true));
        // A status other than "course coach" in a session course is not a coach
        $this->conn()->executeStatement(
            'UPDATE session_rel_course_rel_user SET status = 0 WHERE session_id = ? AND user_id = ?',
            [$this->s['b'], $this->coach]
        );
        $this->assertSame($this->sorted(['a', 'c', 'd', 'f']), $this->ids([]));
        // A relation type other than "general coach" in session_rel_user is not a coach either
        $this->conn()->executeStatement(
            'UPDATE session_rel_user SET relation_type = 0 WHERE session_id = ? AND user_id = ?',
            [$this->s['a'], $this->coach]
        );
        $this->assertSame($this->sorted(['c', 'd', 'f']), $this->ids([]));
    }

    public function testASessionOfAnotherUrlIsNotListedEvenWithAnExtraFieldMatch(): void
    {
        $this->fixtures();
        $out = $this->session('out', ['no_url' => true]);
        $this->rel($out, $this->coach, Session::GENERAL_COACH);
        $this->value($this->f['text'], $out, 'red');

        $this->assertNotContains($out, $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertNotContains($out, $this->ids([]));
        $this->assertSame(5, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true));
    }

    public function testASessionRegisteredOnlyOnAnotherUrlIsNotListed(): void
    {
        $this->fixtures();
        $elsewhere = $this->session('elsewhere', ['no_url' => true]);
        $this->conn()->executeStatement(
            "INSERT INTO access_url (url, description, active, created_by, tms, lft, rgt, lvl, tree_root, limit_courses, limit_active_courses, limit_sessions, limit_users, limit_teachers, limit_disk_space, email, is_login_only)
             VALUES ('http://tc4-other-url.example/', '', 1, 1, NOW(), 1, 2, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0)"
        );
        $otherUrl = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)', [$elsewhere, $otherUrl]);
        $this->rel($elsewhere, $this->coach, Session::GENERAL_COACH);
        $this->value($this->f['text'], $elsewhere, 'red');

        $this->assertNotContains($elsewhere, $this->ids([]));
        $this->assertNotContains($elsewhere, $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame(5, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true));
    }

    public function testTheDefaultOrderIsTheIdAndTheSameStartDateIsTieBrokenById(): void
    {
        $this->fixtures();

        $this->assertSame(
            [$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach)),
            'Ids grow with the creation order'
        );
        // The session titles are unique: the ties are on the dates
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ? WHERE id IN (?, ?)', ['2031-01-01 00:00:00', $this->s['b'], $this->s['d']]);
        $this->assertSame(
            [$this->s['b'], $this->s['d']],
            \array_slice(array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', 'access_start_date', 'asc')), 3, 2)
        );
        $this->assertSame(
            [$this->s['b'], $this->s['d']],
            \array_slice(array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', 'access_start_date', 'desc')), 0, 2),
            'The tie is broken by id ascending in both directions'
        );
    }

    // ------------------------------------------------------------------------------------------ extra fields

    public function testATextFieldKeepsTheCoachedSessionsWhoseValueMatches(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame($this->sorted(['a']), $this->ids($this->extraOptions([['text', 'eq', 'red']])));
        $this->assertSame($this->sorted(['c']), $this->ids($this->extraOptions([['text', 'bw', '10']])), 'bw');
        $this->assertSame($this->sorted(['b', 'c', 'd']), $this->ids($this->extraOptions([['text', 'ne', 'red']])), 'ne');
        $this->assertSame($this->sorted(['b']), $this->ids($this->extraOptions([['text', 'ew', 'blue']])), 'ew');
        $this->assertSame($this->sorted(['d']), $this->ids($this->extraOptions([['text', 'lt', '10']])), 'lt compares as strings');
        $this->assertSame([], $this->ids($this->extraOptions([['text', 'cn', 'zzz']])));
        // f is coached but has no value row: the INNER JOIN drops it even for a "not" operator
        $this->assertSame($this->sorted(['a', 'b', 'c', 'd']), $this->ids($this->extraOptions([['text', 'nc', 'zzz']])));
    }

    public function testAMatchingSessionThatIsNotCoachedIsNeverReturned(): void
    {
        $this->fixtures();

        // e has the value "red" too, but somebody else coaches it
        $this->assertNotContains($this->s['e'], $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame(2, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, '', '', '', '', $this->extraOptions([['text', 'cn', 'red']])));
    }

    public function testSeveralValuesKeepTheSubstringMatch(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['c', 'd']), $this->ids($this->extraOptions([['text', 'cn', ['1', 'zzz']]])));
        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([['text', 'cn', ['red', 'blue']]])));
    }

    public function testASelectFieldIsComparedThroughItsOptions(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['a', 'c']), $this->ids($this->extraOptions([['select', 'eq', 'o1']])));
        $this->assertSame($this->sorted(['b']), $this->ids($this->extraOptions([['select', 'ne', 'o1']])), 'd stores a value that is not an option: invisible');
        $this->assertSame($this->sorted(['a', 'b', 'c']), $this->ids($this->extraOptions([['select', 'bw', 'o']])));
    }

    public function testTagsAreOrAndSubstring(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([], ['ph'])));
        $this->assertSame($this->sorted(['a', 'd']), $this->ids($this->extraOptions([], ['js', 'java'])), 'OR across tags');
        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([], ['php', 'zzz'])));
        $this->assertSame([], $this->ids($this->extraOptions([], ['zzz'])));
        // a has two tags matching "p": it is listed and counted once
        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([], ['p', 'ph'])));
        $this->assertSame(2, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, '', '', '', '', $this->extraOptions([], ['p', 'ph'])));
    }

    public function testSeveralRulesAreAndedOrOred(): void
    {
        $this->fixtures();

        $this->assertSame($this->sorted(['a']), $this->ids($this->extraOptions([['text', 'cn', 'red'], ['select', 'eq', 'o1']])));
        $this->assertSame($this->sorted(['a']), $this->ids($this->extraOptions([['text', 'cn', 'red'], ['select', 'eq', 'o1']], ['js'])));
        $this->assertSame($this->sorted(['b']), $this->ids($this->extraOptions([['text', 'cn', 'dark']], ['php'])));
        // OR: the INNER JOIN of every rule remains, d has no usable select option so it is dropped even if its text matches
        $this->assertSame($this->sorted(['a', 'b']), $this->ids($this->extraOptions([['text', 'eq', 'red'], ['select', 'eq', 'o2']], [], 'OR')));
    }

    public function testExtraFieldsKeywordOrderAndPageAreCombined(): void
    {
        $this->fixtures();
        $options = $this->extraOptions([['text', 'cn', 'red']]);

        $this->assertSame(
            [$this->s['b']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, 'tc_b', '', '', '', $options))
        );
        $this->assertSame(
            [$this->s['b'], $this->s['a']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', 'title', 'desc', $options))
        );
        $this->assertSame(
            [$this->s['b']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach, 1, 1, false, '', '', 'title', 'asc', $options))
        );
        $this->assertSame(1, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, 'tc_b', '', '', '', $options));
    }

    public function testInjectionInTheFilterValuesIsOnlyData(): void
    {
        $this->fixtures();

        $this->assertSame([], $this->ids($this->extraOptions([['text', 'cn', "x' OR 1=1 -- "]])));
        $this->assertSame([], $this->ids($this->extraOptions([], ['"; DROP TABLE tag; --'])));
        $this->assertCount(5, Tracking::get_sessions_coached_by_user($this->coach));
    }

    public function testASessionThatJoinsSeveralValueRowsIsListedAndCountedOnce(): void
    {
        $this->fixtures();

        // a has the tags js and php, both match: the join repeats a, the query is DISTINCT itself
        $options = $this->extraOptions([], ['js', 'php']);
        $this->assertSame($this->sorted(['a', 'b']), $this->ids($options));
        $this->assertSame(2, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, '', '', '', '', $options));
        $this->assertSame(
            [$this->s['a']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 1, false, '', '', 'title', 'asc', $options)),
            'A page counts sessions, not joined rows'
        );
        $this->assertSame(
            [$this->s['b']],
            array_keys(Tracking::get_sessions_coached_by_user($this->coach, 1, 1, false, '', '', 'title', 'asc', $options))
        );
    }

    public function testSqlIsNoLongerAcceptedAsOptions(): void
    {
        $this->fixtures();

        foreach ([['where' => ' 1 = 1 '], ['extra' => [['id' => 1]]], ['order' => 's.id'], ['limit' => '1'], ['extra_filters' => ['not a filter']]] as $options) {
            try {
                Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', '', '', $options);
                $this->fail('SQL options must be refused: '.json_encode($options));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame($this->sorted(['a', 'b']), $this->ids(['extra_filters' => $this->extraOptions([['text', 'cn', 'red']])['extra_filters'], 'group_operator' => 'AND; DROP TABLE session']));
    }

    public function testACoachOfAnotherUserNeverSeesTheSessionsOfThisOne(): void
    {
        $this->fixtures();
        $other = $this->rawUser('stranger');

        $this->assertSame([], Tracking::get_sessions_coached_by_user($other, 0, 0, false, '', '', '', '', $this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame(0, Tracking::get_sessions_coached_by_user($other, 0, 0, true, '', '', '', '', $this->extraOptions([['text', 'cn', 'red']])));
        // The id is cast: a string that is not an id is user 0
        $this->assertSame([], Tracking::get_sessions_coached_by_user('1 OR 1=1'));
    }

    // ------------------------------------------------------------------------------------------ keyword, order, limit

    public function testKeywordIsAPlainLikeValue(): void
    {
        $this->fixtures();
        $quote = $this->session("tc_o'brien \"q\"");
        $this->rel($quote, $this->coach, Session::GENERAL_COACH);

        $this->assertSame([$quote], array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, "o'brien")));
        $this->assertSame([$quote], array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, 'n "q"')));
        $this->assertSame([], Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, "x' OR '1'='1"));
        // % stays a LIKE wildcard in the keyword
        $this->assertSame([$this->s['a']], array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, 'tc%_a')));
        $this->assertSame(1, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, "o'brien"));
        // with a description: title OR description
        $this->assertSame([$this->s['d']], array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, 'nomatch', 'about d')));
        $this->assertSame(1, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, true, 'nomatch', 'about d'));
        // a description without a keyword is ignored
        $this->assertCount(6, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', 'about d'));
        // keyword "0" is empty()
        $this->assertCount(6, Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '0'));
    }

    public function testOrderColumnsAndDirections(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ? WHERE id = ?', ['2031-01-03 00:00:00', $this->s['a']]);
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ? WHERE id = ?', ['2031-01-01 00:00:00', $this->s['b']]);
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ? WHERE id = ?', ['2031-01-02 00:00:00', $this->s['c']]);

        $order = fn (string $name, string $dir) => array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', $name, $dir));

        $byStart = $order('access_start_date', 'asc');
        $this->assertSame([$this->s['b'], $this->s['c'], $this->s['a']], \array_slice($byStart, 2), 'NULL dates sort first');
        $this->assertSame([$this->s['a'], $this->s['c'], $this->s['b']], \array_slice($order('access_start_date', 'DESC'), 0, 3));
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], $order('title', 'asc'));
        $this->assertSame([$this->s['f'], $this->s['d'], $this->s['c'], $this->s['b'], $this->s['a']], $order('title', 'DESC'));
        // A direction that is not asc/desc falls back to ascending
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], $order('title', 'sideways'));
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], $order('title', 'asc; DROP TABLE session'));
        // Only an allowlisted column is honoured: anything else leaves the natural order (all the rows are there)
        foreach (['id', 'id; DROP', 'description', '`title`', 'TITLE'] as $name) {
            $this->assertSame($this->sorted(['a', 'b', 'c', 'd', 'f']), $this->sortedIds($order($name, 'asc')), $name);
        }
    }

    public function testLimitAndOffset(): void
    {
        $this->fixtures();

        $page = fn (int $start, int $limit) => array_keys(Tracking::get_sessions_coached_by_user($this->coach, $start, $limit, false, '', '', 'title', 'asc'));
        $this->assertSame([$this->s['a'], $this->s['b']], $page(0, 2));
        $this->assertSame([$this->s['b'], $this->s['c']], $page(1, 2));
        $this->assertSame([$this->s['f']], $page(4, 10));
        $this->assertSame([], $page(9, 10));
        // A limit of 0 means no limit, whatever the start
        $this->assertCount(5, $page(0, 0));
        $this->assertCount(5, $page(2, 0));
        // A limit alone cuts the first page
        $this->assertCount(2, Tracking::get_sessions_coached_by_user($this->coach, 0, 2));
        $this->assertCount(2, Tracking::get_sessions_coached_by_user($this->coach, 1, 2));
        // The count ignores the page when it starts at 0
        $this->assertSame(5, Tracking::get_sessions_coached_by_user($this->coach, 0, 2, true));
    }

    // ------------------------------------------------------------------------------------------ shapes

    public function testRowShapesAndStatus(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ?, access_end_date = ? WHERE id = ?', ['2001-01-01 00:00:00', '2001-12-31 00:00:00', $this->s['a']]);
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ?, access_end_date = ? WHERE id = ?', ['2999-01-01 00:00:00', '2999-12-31 00:00:00', $this->s['b']]);
        $this->conn()->executeStatement('UPDATE session SET access_start_date = ?, access_end_date = ? WHERE id = ?', ['2001-01-01 00:00:00', '2999-12-31 00:00:00', $this->s['c']]);

        $rows = Tracking::get_sessions_coached_by_user($this->coach);
        $row = $rows[$this->s['a']];
        $this->assertSame('tc_a', $row['title']);
        $this->assertSame($this->s['a'], (int) $row['id']);
        $this->assertSame('2001-01-01 00:00:00', $row['access_start_date']);
        $this->assertSame('2001-12-31 00:00:00', $row['access_end_date']);
        $this->assertSame('Past', $row['status']);
        $this->assertSame('Not yet begun', $rows[$this->s['b']]['status']);
        $this->assertSame('active', $rows[$this->s['c']]['status']);
        $this->assertNull($rows[$this->s['d']]['access_start_date']);
        $this->assertSame('active', $rows[$this->s['d']]['status'], 'No start date: active');
        // What the callers read: id, title, access dates and status
        foreach (['id', 'title', 'access_start_date', 'access_end_date', 'status'] as $column) {
            $this->assertArrayHasKey($column, $row, $column);
        }
    }

    public function testAZeroStartDateIsNull(): void
    {
        if (!$this->conn()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('A zero date (0000-00-00) exists only in MySQL.');
        }

        $this->fixtures();
        $this->conn()->executeStatement('SET SESSION sql_mode = \'\'');
        $this->conn()->executeStatement('UPDATE session SET access_start_date = \'0000-00-00 00:00:00\' WHERE id = ?', [$this->s['a']]);

        $this->assertNull(Tracking::get_sessions_coached_by_user($this->coach)[$this->s['a']]['access_start_date']);
    }

    public function testAnUnknownUserCoachesNothing(): void
    {
        $this->fixtures();

        $this->assertSame([], Tracking::get_sessions_coached_by_user(2147480000));
        $this->assertSame(0, Tracking::get_sessions_coached_by_user(2147480000, 0, 0, true));
        $this->assertSame([], Tracking::get_sessions_coached_by_user(0));
    }

    // ------------------------------------------------------------------------------------------ helpers

    /**
     * @return list<int> the ids of the sessions $keys (a, b...), ascending
     */
    private function sorted(array $keys): array
    {
        $ids = array_map(fn (string $key): int => $this->s[$key], $keys);
        sort($ids);

        return $ids;
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int>
     */
    private function sortedIds(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int> the ids (ascending: the order of the list is not part of this call)
     */
    private function ids(array $options): array
    {
        return $this->sortedIds(array_keys(Tracking::get_sessions_coached_by_user($this->coach, 0, 0, false, '', '', '', '', $options)));
    }

    /**
     * The options for the extra field rules, the shape the function takes (rules: [fieldKey, operator, value|list]).
     */
    private function extraOptions(array $rules, array $tags = [], string $group = 'AND'): array
    {
        $filters = [];
        foreach ($rules as [$key, $op, $value]) {
            $filters[] = new ExtraFieldFilter(
                $this->f[$key],
                'select' === $key ? ExtraFieldFilter::OPTION : ExtraFieldFilter::VALUE,
                $op,
                array_map('strval', (array) $value)
            );
        }
        if ([] !== $tags) {
            $filters[] = new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', $tags);
        }

        return ['extra_filters' => $filters, 'group_operator' => $group];
    }

    private function fixtures(): void
    {
        $this->seq++;
        $this->coach = $this->rawUser('coach');
        $course = $this->rawCourse('cc');
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $key) {
            $this->s[$key] = $this->session('tc_'.$key, 'd' === $key ? ['description' => 'about d'] : []);
        }
        // a, c, d: general coach. b, c, f: course coach. e: somebody else.
        foreach (['a', 'c', 'd'] as $key) {
            $this->rel($this->s[$key], $this->coach, Session::GENERAL_COACH);
        }
        foreach (['b', 'c', 'f'] as $key) {
            $this->conn()->executeStatement(
                'INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)',
                [$this->s[$key], $course]
            );
            $this->conn()->executeStatement(
                'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, ?, 1, 0, 0)',
                [$this->s[$key], $course, $this->coach, Session::COURSE_COACH]
            );
        }
        $this->rel($this->s['e'], $this->rawUser('else'), Session::GENERAL_COACH);

        foreach (['text' => 1, 'select' => 4, 'tag' => 10] as $key => $valueType) {
            $this->f[$key] = $this->field($key.'fx'.$this->seq, $valueType);
        }
        foreach ([['a', 'red'], ['b', 'dark red;blue'], ['c', '10'], ['d', '1'], ['e', 'red']] as [$key, $v]) {
            $this->value($this->f['text'], $this->s[$key], $v);
        }
        foreach (['o1', 'o2', 'o3'] as $o) {
            $this->option($this->f['select'], $o);
        }
        $this->value($this->f['select'], $this->s['a'], 'o1');
        $this->value($this->f['select'], $this->s['b'], 'o2');
        $this->value($this->f['select'], $this->s['c'], 'o1');
        $this->value($this->f['select'], $this->s['d'], 'not-an-option');
        $this->tag($this->s['a'], 'js');
        $this->tag($this->s['a'], 'php');
        $this->tag($this->s['b'], 'php');
        $this->tag($this->s['d'], 'java');
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function rawUser(string $suffix): int
    {
        $name = 'tc4_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, 1, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', 'First'.$suffix, 'Last'.$suffix, json_encode(['ROLE_TEACHER'])]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);

        return $id;
    }

    private function session(string $title, array $extra = []): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position, description)
             VALUES (?, 0, 0, 0, 1, 0, 0, ?)',
            [$title, $extra['description'] ?? '']
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($extra['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $title): int
    {
        $code = strtoupper('tc4_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['tc4_'.$title, $code, $code, $code]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function rel(int $sessionId, int $userId, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
            [$sessionId, $userId, $type]
        );
    }

    private function field(string $variable, int $valueType): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (3, ?, ?, ?, 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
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

    private function option(int $fieldId, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, 0)',
            [$fieldId, $value, $value]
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
