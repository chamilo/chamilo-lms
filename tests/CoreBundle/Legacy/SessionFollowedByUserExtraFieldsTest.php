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
use InvalidArgumentException;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SessionManager::getSessionsFollowedByUser(): extra field filters, keyword, order, limit and the result shapes,
 * on top of the relation scoping pinned by SessionManagerReportsCharacterizationTest. The extra field filters are
 * given through extraOptions(), the one place that knows the shape of the options (rules as ExtraFieldFilter).
 */
class SessionFollowedByUserExtraFieldsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    /**
     * @var array<string, int>
     */
    private array $f = [];

    private int $hrm = 0;

    /**
     * Followed sessions, by title order: a, b, c, d (e is not followed, f is followed but has no extra value).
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

    // ------------------------------------------------------------------------------------------ extra fields

    public function testATextFieldKeepsTheFollowedSessionsWhoseValueMatches(): void
    {
        $this->fixtures();

        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame([$this->s['a']], $this->ids($this->extraOptions([['text', 'eq', 'red']])));
        $this->assertSame([$this->s['c']], $this->ids($this->extraOptions([['text', 'bw', '10']])), 'bw');
        $this->assertSame([$this->s['b'], $this->s['c'], $this->s['d']], $this->ids($this->extraOptions([['text', 'ne', 'red']])), 'ne');
        $this->assertSame([$this->s['b']], $this->ids($this->extraOptions([['text', 'ew', 'blue']])), 'ew');
        $this->assertSame([$this->s['d']], $this->ids($this->extraOptions([['text', 'lt', '10']])), 'lt compares as strings: "1" < "10"');
        $this->assertSame([], $this->ids($this->extraOptions([['text', 'cn', 'zzz']])));
        // f is followed but has no value row: the INNER JOIN drops it even for a "not" operator
        $this->assertNotContains($this->s['f'], $this->ids($this->extraOptions([['text', 'nc', 'zzz']])));
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d']], $this->ids($this->extraOptions([['text', 'nc', 'zzz']])));
    }

    public function testAMatchingSessionThatIsNotFollowedIsNeverReturned(): void
    {
        $this->fixtures();

        // e has the value "red" too, but nobody asked to follow it
        $this->assertNotContains($this->s['e'], $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertSame(2, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, false, null, '', '', $this->extraOptions([['text', 'cn', 'red']])));
    }

    public function testSeveralValuesKeepTheSubstringMatch(): void
    {
        $this->fixtures();

        // Decision of 2026-12-02: LIKE '%1%' substring match ("1" matches "10" and "1")
        $this->assertSame([$this->s['c'], $this->s['d']], $this->ids($this->extraOptions([['text', 'cn', ['1', 'zzz']]])));
        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($this->extraOptions([['text', 'cn', ['red', 'blue']]])));
        // nc with several values: only the first clause is NOT LIKE, the following ones are "OR LIKE"
        $nc = $this->ids($this->extraOptions([['text', 'nc', ['red', 'blue']]]));
        $this->assertContains($this->s['a'], $nc);
    }

    public function testASelectFieldIsComparedThroughItsOptions(): void
    {
        $this->fixtures();

        $this->assertSame([$this->s['a'], $this->s['c']], $this->ids($this->extraOptions([['select', 'eq', 'o1']])));
        $this->assertSame([$this->s['b']], $this->ids($this->extraOptions([['select', 'ne', 'o1']])), 'd stores a value that is not an option: invisible');
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c']], $this->ids($this->extraOptions([['select', 'bw', 'o']])));
    }

    public function testTagsAreOrAndSubstring(): void
    {
        $this->fixtures();

        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($this->extraOptions([], ['ph'])));
        $this->assertSame([$this->s['a'], $this->s['d']], $this->ids($this->extraOptions([], ['js', 'java'])), 'OR across tags');
        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($this->extraOptions([], ['php', 'zzz'])));
        $this->assertSame([], $this->ids($this->extraOptions([], ['zzz'])));
        // a also has two tags matching "p": it is listed once
        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($this->extraOptions([], ['p', 'ph'])));
        $this->assertSame(2, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, false, null, '', '', $this->extraOptions([], ['p', 'ph'])));
        $this->assertSame([$this->s['a'], $this->s['b']], array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, true, false, null, '', '', $this->extraOptions([], ['p', 'ph']))));
    }

    public function testASessionThatJoinsSeveralValueRowsIsListedAndCountedOnce(): void
    {
        $this->fixtures();

        // a has the tags js and php, both match: the join repeats a, the query is DISTINCT itself
        $options = $this->extraOptions([], ['js', 'php']);
        $this->assertSame([$this->s['a'], $this->s['b']], $this->ids($options));
        $this->assertSame(2, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, false, null, '', '', $options));
        $this->assertSame(
            [$this->s['a'], $this->s['b']],
            SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, true, true, null, '', '', $options),
            'The id list (formerly the SQL string) has no duplicates either'
        );
        $this->assertSame(
            [$this->s['a']],
            SessionManager::getSessionsFollowedByUser($this->hrm, DRH, 0, 1, false, true, true, null, '', '', $options),
            'A page counts sessions, not joined rows'
        );
        // getSql wins over the count
        $this->assertSame(
            [$this->s['a'], $this->s['b']],
            SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, true, null, '', '', $options)
        );
    }

    public function testSeveralRulesAreAndedOrOred(): void
    {
        $this->fixtures();

        $this->assertSame(
            [$this->s['a']],
            $this->ids($this->extraOptions([['text', 'cn', 'red'], ['select', 'eq', 'o1']]))
        );
        $this->assertSame(
            [$this->s['a']],
            $this->ids($this->extraOptions([['text', 'cn', 'red'], ['select', 'eq', 'o1']], ['js']))
        );
        $this->assertSame(
            [$this->s['b']],
            $this->ids($this->extraOptions([['text', 'cn', 'dark']], ['php']))
        );
        // OR: the INNER JOIN of every rule remains, d has no usable select option so it is dropped even if its text matches
        $this->assertSame(
            [$this->s['a'], $this->s['b']],
            $this->ids($this->extraOptions([['text', 'eq', 'red'], ['select', 'eq', 'o2']], [], 'OR'))
        );
    }

    public function testExtraFieldsKeywordAndRelationAreAnded(): void
    {
        $this->fixtures();

        $this->assertSame(
            [$this->s['b']],
            array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, 'fx_b', '', $this->extraOptions([['text', 'cn', 'red']])))
        );
        $this->assertSame(
            [$this->s['b'], $this->s['a']],
            array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, ' ORDER BY s.title DESC ', '', '', $this->extraOptions([['text', 'cn', 'red']])))
        );
        $this->assertSame(
            [$this->s['b']],
            array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, 1, 1, false, false, false, null, '', '', $this->extraOptions([['text', 'cn', 'red']])))
        );
    }

    // ------------------------------------------------------------------------------------------ keyword, order, limit

    public function testKeywordIsAPlainLikeValue(): void
    {
        $this->fixtures();
        $quote = $this->session("fx_o'brien \"q\"");
        $this->rel($quote, $this->hrm, Session::DRH);

        $this->assertSame([$quote], array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, "o'brien")));
        $this->assertSame([$quote], array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, 'n "q"')));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, "x' OR '1'='1"));
        // % stays a LIKE wildcard in the keyword (the old escape_string did not escape it)
        $this->assertSame([$this->s['a']], array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, 'fx%_a')));
        $this->assertSame(1, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, false, null, "o'brien"));
        // with a description: title OR description
        $this->assertSame(
            [$this->s['d']],
            array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, 'nomatch', 'about d'))
        );
        // a description without a keyword is ignored
        $this->assertCount(6, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, '', 'about d'));
        // keyword "0" is empty()
        $this->assertCount(6, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, '0'));
    }

    public function testOrderColumnsAndDirections(): void
    {
        $this->fixtures();
        $this->conn()->executeStatement('UPDATE session SET access_end_date = ? WHERE id = ?', ['2031-01-03 00:00:00', $this->s['a']]);
        $this->conn()->executeStatement('UPDATE session SET access_end_date = ? WHERE id = ?', ['2031-01-01 00:00:00', $this->s['b']]);
        $this->conn()->executeStatement('UPDATE session SET access_end_date = ? WHERE id = ?', ['2031-01-02 00:00:00', $this->s['c']]);

        $order = fn ($o) => array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, $o));

        $byEnd = $order('ORDER BY s.access_end_date');
        $this->assertSame([$this->s['d'], $this->s['f']], \array_slice($byEnd, 0, 2), 'NULL dates sort first (d, f in storage order)');
        $this->assertSame([$this->s['b'], $this->s['c'], $this->s['a']], \array_slice($byEnd, 2));
        $desc = $order('ORDER BY s.access_end_date DESC');
        $this->assertSame([$this->s['a'], $this->s['c'], $this->s['b']], \array_slice($desc, 0, 3));
        $this->assertSame([$this->s['f'], $this->s['d'], $this->s['c'], $this->s['b'], $this->s['a']], $order(' ORDER BY s.title DESC '));
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], $order(null), 'Default: title ascending');
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], $order('ORDER BY s.id'), 'ids grow with the creation order');
        $this->assertSame([$this->s['f'], $this->s['d'], $this->s['c'], $this->s['b'], $this->s['a']], $order('ORDER BY s.id DESC'));
    }

    public function testLimitAndOffset(): void
    {
        $this->fixtures();

        $page = fn (?int $start, ?int $limit) => array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, $start, $limit));
        $all = [$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']];
        $this->assertSame($all, $page(null, null));
        $this->assertSame($all, $page(2, null), 'A limit needs both values');
        $this->assertSame($all, $page(null, 2));
        $this->assertSame([$this->s['b'], $this->s['c']], $page(1, 2));
        $this->assertSame([$this->s['f']], $page(4, 10));
        $this->assertSame([], $page(9, 10));
        $this->assertSame([], $page(0, 0));
        // The old count query kept its LIMIT, so a page that starts after the first row counted nothing: now ignored
        $this->assertSame(5, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, 1, 2, true));
        // A negative page is clamped
        $this->assertSame([], $page(-3, -1));
    }

    // ------------------------------------------------------------------------------------------ shapes

    public function testRowShapes(): void
    {
        $this->fixtures();

        $rows = SessionManager::getSessionsFollowedByUser($this->hrm, DRH);
        $row = $rows[$this->s['a']];
        $this->assertSame('s3_fx_a', $row['title']);
        $this->assertSame((int) $this->s['a'], (int) $row['id']);
        $this->assertArrayHasKey('image', $row);
        foreach (['display_start_date', 'display_end_date', 'access_start_date', 'access_end_date', 'coach_access_start_date', 'coach_access_end_date', 'visibility', 'description', 'nbr_courses'] as $column) {
            $this->assertArrayHasKey($column, $row, $column);
        }
        $this->assertNull($row['access_start_date']);

        $ids = SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, true);
        $this->assertSame([$this->s['a'], $this->s['b'], $this->s['c'], $this->s['d'], $this->s['f']], array_keys($ids));
        $this->assertSame($this->s['a'], (int) $ids[$this->s['a']]['id']);

        $this->assertSame(5, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true));
        $this->assertSame(0, SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, true, false, false, null, 'nomatch'));
    }

    public function testRelationScopingWithSeveralRelationsToTheSameSession(): void
    {
        $user = $this->rawUser('multi');
        $both = $this->session('rel_both');
        $course = $this->rawCourse('rel');
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$both, $course]);
        $this->rel($both, $user, Session::GENERAL_COACH);
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$both, $course, $user, Session::COURSE_COACH]
        );

        $this->assertSame([$both], array_keys(SessionManager::getSessionsFollowedByUser($user, COURSEMANAGER)), 'General coach and course coach of one session: listed once');
        $this->assertSame(1, SessionManager::getSessionsFollowedByUser($user, COURSEMANAGER, null, null, true));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser($user, DRH));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser($user, SESSIONADMIN));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser($user));
    }

    public function testASessionOfAnotherUrlIsNotListedEvenWithAnExtraFieldMatch(): void
    {
        $this->fixtures();
        $out = $this->session('fx_out', ['no_url' => true]);
        $this->rel($out, $this->hrm, Session::DRH);
        $this->value($this->f['text'], $out, 'red');

        $this->assertNotContains($out, $this->ids($this->extraOptions([['text', 'cn', 'red']])));
        $this->assertNotContains($out, array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH)));
    }

    public function testAnUnknownUserFollowsNothing(): void
    {
        $this->fixtures();

        $this->assertSame([], SessionManager::getSessionsFollowedByUser(2147480000, DRH));
        $this->assertSame(0, SessionManager::getSessionsFollowedByUser(2147480000, DRH, null, null, true));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser(2147480000, DRH, null, null, false, false, true));
    }

    public function testSqlIsNoLongerAcceptedAsOptionsOrOrder(): void
    {
        $this->fixtures();

        foreach ([['where' => ' 1 = 1 '], ['extra' => [['id' => 1]]], ['order' => 's.id'], ['limit' => '1']] as $options) {
            try {
                SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, '', '', $options);
                $this->fail('SQL options must be refused: '.json_encode($options));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('not supported', $e->getMessage());
            }
        }
        foreach (['ORDER BY s.title; DROP TABLE session', 'ORDER BY (SELECT 1)', 'ORDER BY s.nope', 'ORDER BY s.title, s.id', 'title', ['password', 'ASC'], ['title', 'ASC; DROP'], ['title', 'sideways']] as $order) {
            try {
                SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, $order);
                $this->fail('The order must be refused: '.json_encode($order));
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(
            [$this->s['f'], $this->s['d'], $this->s['c'], $this->s['b'], $this->s['a']],
            array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, ['title', 'desc']))
        );
        $this->expectException(InvalidArgumentException::class);
        SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, '', '', ['extra_filters' => ['not a filter']]);
    }

    public function testInjectionInTheKeywordAndInTheFilterValuesIsOnlyData(): void
    {
        $this->fixtures();

        $this->assertSame([], $this->ids($this->extraOptions([['text', 'cn', "x' OR 1=1 -- "]])));
        $this->assertSame([], $this->ids($this->extraOptions([], ['"; DROP TABLE tag; --'])));
        $this->assertSame([], SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, "%' OR 1=1 -- ", "' OR 1=1 -- "));
        $this->assertCount(5, SessionManager::getSessionsFollowedByUser($this->hrm, DRH));
    }

    public function testTheWrapperPassesTheOptionsThrough(): void
    {
        $this->fixtures();
        $options = $this->extraOptions([['text', 'cn', 'red']]);

        $this->assertSame(
            [$this->s['a'], $this->s['b']],
            array_keys(SessionManager::get_sessions_followed_by_hrm($this->hrm, null, null, false, false, false, null, '', '', $options))
        );
        $this->assertSame(
            [$this->s['a'], $this->s['b']],
            array_keys(SessionManager::get_sessions_followed_by_drh($this->hrm, null, null, false, false, false, null, '', '', $options))
        );
        $this->assertSame(2, SessionManager::get_sessions_followed_by_hrm($this->hrm, null, null, true, false, false, null, '', '', $options));
    }

    // ------------------------------------------------------------------------------------------ helpers

    /**
     * @return list<int>
     */
    private function ids(array $options): array
    {
        return array_map('intval', array_keys(SessionManager::getSessionsFollowedByUser($this->hrm, DRH, null, null, false, false, false, null, '', '', $options)));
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
        $this->hrm = $this->rawUser('hrm', 'ROLE_HR', DRH);
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $key) {
            $this->s[$key] = $this->session('fx_'.$key, 'd' === $key ? ['description' => 'about d'] : []);
            if ('e' !== $key) {
                $this->rel($this->s[$key], $this->hrm, Session::DRH);
            }
        }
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

    private function rawUser(string $suffix, string $role = 'ROLE_STUDENT', int $status = 5): int
    {
        $name = 's3_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, ?, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', 'First'.$suffix, 'Last'.$suffix, json_encode([$role]), $status]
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
            ['s3_'.$title, $extra['description'] ?? '']
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($extra['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $title): int
    {
        $code = strtoupper('s3_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['s3_'.$title, $code, $code, $code]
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
