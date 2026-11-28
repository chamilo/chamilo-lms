<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\SessionExtraFieldFilter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use ExtraField;
use InvalidArgumentException;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization tests for the sessions admin grid of SessionManager: getSessionsForAdmin() and
 * formatSessionsAdminForGrid() (the "get_sessions" grid of model.ajax.php): grid search rules, ordering, paging,
 * list types, language filter, session admin / teacher restriction, multiple URLs, extra field filters and the
 * formatted HTML rows.
 *
 * Every test describes the grid request as a neutral "spec" (see spec keys in options()); options() is the ONLY
 * place that knows the shape of the options handed to the library. Everything created here is tagged "s3d_".
 */
class SessionManagerAdminListTier3CharacterizationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    private int $catA;

    private int $catB;

    /**
     * @var array<string, int> session ids by short name
     */
    private array $s = [];

    /**
     * @var array<string, int> extra field ids by short name
     */
    private array $f = [];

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
        $this->loginAs($this->getAdmin()->getId());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    // ---------------------------------------------------------------- helpers

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function loginAs(int $userId): void
    {
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        Container::getSession()->set('_user', ['id' => $userId]);
        $this->getEntityManager()->clear();
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
        $this->getEntityManager()->clear();
    }

    private function rawUser(string $suffix, string $role = 'ROLE_STUDENT', int $status = 5): int
    {
        $name = 's3d_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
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

    private function rawSession(string $title, array $x = []): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, display_start_date,
                display_end_date, access_start_date, access_end_date, session_category_id, position, description,
                parent_id, days_to_new_repetition)
             VALUES (?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, \'\', ?, ?)',
            [
                's3d_'.$title,
                $x['visibility'] ?? Session::VISIBLE,
                $x['status'] ?? Session::STATUS_UNKNOWN,
                $x['dstart'] ?? null,
                $x['dend'] ?? null,
                $x['start'] ?? null,
                $x['end'] ?? null,
                $x['category'] ?? null,
                $x['position'] ?? 0,
                $x['parent'] ?? null,
                $x['repeat'] ?? null,
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($x['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rel(int $sessionId, int $userId, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
            [$sessionId, $userId, $type]
        );
    }

    private function rawCourse(string $title, ?int $languageId): int
    {
        $code = strtoupper('s3d_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES (?, ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            [$languageId, 's3d_'.$title, $code, $code, $code]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function sessionCourse(int $sessionId, int $courseId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)',
            [$sessionId, $courseId]
        );
    }

    private function field(string $variable, int $valueType, int $itemType = 3): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (?, ?, ?, ?, 0, 1, 1, 1, 1, \'2020-01-01 00:00:00\', 0)',
            [$itemType, $valueType, $variable, $variable.' label']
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

    private function option(int $fieldId, string $value, string $text, int $order): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, ?)',
            [$fieldId, $value, $text, $order]
        );
    }

    private function tag(int $fieldId, int $itemId, string $tag): void
    {
        $tagId = $this->conn()->fetchOne('SELECT id FROM tag WHERE field_id = ? AND tag = ?', [$fieldId, $tag]);
        if (false === $tagId) {
            $this->conn()->executeStatement('INSERT INTO tag (field_id, tag, count) VALUES (?, ?, 1)', [$fieldId, $tag]);
            $tagId = (int) $this->conn()->lastInsertId();
        }
        $this->conn()->executeStatement('INSERT INTO extra_field_rel_tag (field_id, tag_id, item_id) VALUES (?, ?, ?)', [$fieldId, $tagId, $itemId]);
    }

    /**
     * Five sessions in two categories with different dates, visibility and status:
     *   alpha   cat A, running access window, vis READ_ONLY, status PLANNED, display 2020-03-01 .. 2020-04-01
     *   bravo   cat B, access closed, vis INVISIBLE, status PROGRESS, display 2020-01-01 .. 2020-02-01
     *   charlie no category, no dates at all, vis VISIBLE, status unknown
     *   delta   cat A, access in the future, vis AVAILABLE, status FINISHED, display 2020-05-01 .. 2020-06-01
     *   echo    cat B, no start but a past end date, vis VISIBLE, status CANCELLED
     */
    private function fixture(): void
    {
        $this->catA = (int) SessionManager::create_category_session('s3d_catA', 2030, 1, 1, 0, 0, 0);
        $this->catB = (int) SessionManager::create_category_session('s3d_catB', 2030, 1, 1, 0, 0, 0);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $fmt = 'Y-m-d H:i:s';
        $this->s['alpha'] = $this->rawSession('alpha', [
            'category' => $this->catA, 'visibility' => Session::READ_ONLY, 'status' => Session::STATUS_PLANNED,
            'dstart' => '2020-03-01 00:00:00', 'dend' => '2020-04-01 00:00:00', 'position' => 3,
            'start' => $now->modify('-20 days')->format($fmt), 'end' => $now->modify('+5 days')->format($fmt),
        ]);
        $this->s['bravo'] = $this->rawSession('bravo', [
            'category' => $this->catB, 'visibility' => Session::INVISIBLE, 'status' => Session::STATUS_PROGRESS,
            'dstart' => '2020-01-01 00:00:00', 'dend' => '2020-02-01 00:00:00', 'position' => 2,
            'start' => $now->modify('-30 days')->format($fmt), 'end' => $now->modify('-10 days')->format($fmt),
        ]);
        $this->s['charlie'] = $this->rawSession('charlie', ['position' => 1]);
        $this->s['delta'] = $this->rawSession('delta', [
            'category' => $this->catA, 'visibility' => Session::AVAILABLE, 'status' => Session::STATUS_FINISHED,
            'dstart' => '2020-05-01 00:00:00', 'dend' => '2020-06-01 00:00:00', 'position' => 4,
            'start' => $now->modify('+10 days')->format($fmt), 'end' => $now->modify('+20 days')->format($fmt),
        ]);
        $this->s['echo'] = $this->rawSession('echo', [
            'category' => $this->catB, 'status' => Session::STATUS_CANCELLED, 'position' => 5,
            'end' => $now->modify('-5 days')->format($fmt),
        ]);
    }

    private function ids(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    private function idsOf(string ...$names): array
    {
        return array_map(fn (string $n): int => $this->s[$n], $names);
    }

    /**
     * The grid request as the neutral spec -> the options handed to SessionManager.
     *
     * Spec keys: search [field, op, value]; rules [[field, op, value]...]; group 'AND'|'OR'; order [column, dir];
     * limit [start, count]; extra [[variable, valueType, op, value|list]...] (op "exists" = any value);
     * status int; statuses int[]; dates [start, end|null].
     */
    private function options(array $spec): array
    {
        $options = [];
        if (isset($spec['search'])) {
            $options['search_filter'] = new GridFilter(...$spec['search']);
        }
        $options['group_operator'] = $spec['group'] ?? 'AND';
        $options['filters'] = array_map(static fn (array $rule): GridFilter => new GridFilter(...$rule), $spec['rules'] ?? []);

        $extra = [];
        foreach ($spec['extra'] ?? [] as [$variable, $type, $op, $value]) {
            $fieldId = $this->f[$variable];
            if ('exists' === $op) {
                $extra[] = new SessionExtraFieldFilter($fieldId, SessionExtraFieldFilter::ANY);
            } elseif (ExtraField::FIELD_TYPE_TAG === $type) {
                $extra[] = new SessionExtraFieldFilter($fieldId, SessionExtraFieldFilter::TAG, $op, (array) $value);
            } elseif (ExtraField::FIELD_TYPE_SELECT === $type) {
                $extra[] = new SessionExtraFieldFilter($fieldId, SessionExtraFieldFilter::OPTION, $op, (array) $value);
            } else {
                $extra[] = new SessionExtraFieldFilter($fieldId, SessionExtraFieldFilter::VALUE, $op, (array) $value);
            }
        }
        $options['extra_filters'] = $extra;

        if (isset($spec['dates'])) {
            $options['access_dates'] = ['start' => $spec['dates'][0], 'end' => $spec['dates'][1]];
        }
        if (isset($spec['status'])) {
            $options['statuses'] = [$spec['status']];
        }
        if (isset($spec['statuses'])) {
            $options['statuses'] = $spec['statuses'];
        }
        if (isset($spec['order'])) {
            if (str_starts_with($spec['order'][0], 'extra_')) {
                $options['order_by_extra_field'] = ['field_id' => $this->f[substr($spec['order'][0], 6)], 'direction' => $spec['order'][1]];
            } else {
                $options['order'] = $spec['order'];
            }
        }
        if (isset($spec['limit'])) {
            $options['limit'] = $spec['limit'];
        }

        return $options;
    }

    /**
     * Only the sessions of this test (every list is scoped by the title prefix, as a grid search would).
     */
    private function mine(array $spec = []): array
    {
        if (!($spec['noscope'] ?? false)) {
            $spec['search'] ??= ['s.title', 'bw', 's3d_'];
        }

        return $spec;
    }

    private function list(array $spec = [], string $listType = 'all', array $more = []): mixed
    {
        return SessionManager::getSessionsForAdmin(
            $more['user'] ?? $this->getAdmin()->getId(),
            $this->options($this->mine($spec)),
            $more['count'] ?? false,
            $more['columns'] ?? [],
            $listType,
            $more['load'] ?? [],
            $more['formatted'] ?? false,
            $more['language'] ?? ''
        );
    }

    private function titles(array $rows): array
    {
        $rows = array_filter($rows, static fn (array $r): bool => str_starts_with($r['title'], 's3d_'));

        return array_values(array_map(static fn (array $r): string => substr($r['title'], 4), $rows));
    }

    // ---------------------------------------------------------------- shape of a row

    public function testRowShapeOfTheDefaultAndOfTheReplicationAndExtraFieldSelects(): void
    {
        $this->fixture();

        $rows = $this->list(['order' => ['title', 'asc']]);
        $this->assertSame(
            ['title', 'display_start_date', 'display_end_date', 'access_start_date', 'access_end_date', 'visibility', 'session_category_id', 'id', 'status'],
            array_keys($rows[0])
        );
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], $this->titles($rows));
        $this->assertSame('s3d_alpha', $rows[0]['title']);
        $this->assertSame('2020-03-01 00:00:00', $rows[0]['display_start_date']);
        $this->assertSame($this->s['alpha'], (int) $rows[0]['id']);
        $this->assertSame((string) Session::READ_ONLY, (string) $rows[0]['visibility']);
        $this->assertSame((string) Session::STATUS_PLANNED, (string) $rows[0]['status']);
        $this->assertNull($rows[2]['display_start_date']);
        $this->assertNull($rows[2]['session_category_id']);

        $replication = $this->list(['order' => ['title', 'asc']], 'replication');
        $this->assertSame([], $replication, 'Only sessions with days_to_new_repetition are replication candidates.');

        // The "$extraFieldsToLoad" mode selects every column of the session.
        $all = $this->list(['order' => ['title', 'asc']], 'all', ['load' => [['id' => 0, 'variable' => 'none']]]);
        $this->assertContains('position', array_keys($all[0]));
        $this->assertContains('description', array_keys($all[0]));
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], $this->titles($all));
    }

    // ---------------------------------------------------------------- count mode

    public function testCountModeReturnsTheCountForAllAndAnArrayForTheOtherListTypes(): void
    {
        $this->fixture();

        $this->assertSame(5, (int) $this->list([], 'all', ['count' => true]));
        $byType = $this->list([], 'active', ['count' => true]);
        $this->assertIsArray($byType, 'PINNED QUIRK: a count with a list type other than "all" is the raw row set.');
        $this->assertCount(1, $byType);
        $this->assertSame(['total_rows'], array_keys($byType[0]));
        $this->assertSame(2, (int) $byType[0]['total_rows'], 'alpha and charlie.');
        $this->assertSame(2, (int) $this->list(['rules' => [['category_name', 'cn', 'catA']]], 'all', ['count' => true]));
        $this->assertSame(5, (int) $this->list(['order' => ['title', 'desc']], 'all', ['count' => true]), 'An order is accepted by the count.');
    }

    // ---------------------------------------------------------------- list types

    public function testListTypes(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];

        $this->assertSame(['alpha', 'charlie'], $this->titles($this->list($order, 'active')), 'No end date, or running now, or no start with a future end: delta (start AND end ahead) is not active.');
        $this->assertSame(['bravo', 'echo'], $this->titles($this->list($order, 'close')));
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], $this->titles($this->list($order, 'all')));
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], $this->titles($this->list($order, 'simple')), 'Unknown list types add no condition.');
    }

    public function testReplicationListTypeKeepsSessionsWithARepetitionAndAtMostOneChildAndNestsTheChildren(): void
    {
        $parent = $this->rawSession('rep_parent', ['repeat' => 30]);
        $child = $this->rawSession('rep_child', ['parent' => $parent, 'repeat' => 30]);
        $busy = $this->rawSession('rep_busy', ['repeat' => 30]);
        $this->rawSession('rep_busy_c1', ['parent' => $busy]);
        $this->rawSession('rep_busy_c2', ['parent' => $busy]);
        $plain = $this->rawSession('rep_plain');

        $rows = $this->list(['order' => ['title', 'asc']], 'replication');

        $this->assertSame(
            ['s3d_rep_child', 's3d_rep_parent', '-- s3d_rep_child'],
            array_column($rows, 'title'),
            'A child that is a candidate itself is listed on its own and again right after its parent, with a "-- " prefix.'
        );
        $this->assertContains('parent_id', array_keys($rows[0]), 'The replication list also selects parent_id.');
        $this->assertSame($parent, (int) $rows[2]['parent_id']);
        $this->assertNotContains($busy, $this->ids($rows), 'More than one child: not a candidate any more.');
        $this->assertNotContains($plain, $this->ids($rows));
        $this->assertSame($child, (int) $rows[2]['id']);
    }

    // ---------------------------------------------------------------- order, paging

    public function testOrderingAndPaging(): void
    {
        $this->fixture();

        $this->assertSame(['echo', 'delta', 'charlie', 'bravo', 'alpha'], $this->titles($this->list(['order' => ['title', 'desc']])));
        $this->assertSame(
            ['charlie', 'echo', 'bravo', 'alpha', 'delta'],
            $this->titles($this->list(['order' => ['display_start_date', 'asc']])),
            'NULL first, tie broken by title.'
        );
        $this->assertSame(
            ['delta', 'alpha', 'bravo', 'charlie', 'echo'],
            $this->titles($this->list(['order' => ['display_start_date', 'desc']]))
        );
        $this->assertSame(
            ['alpha', 'charlie', 'echo', 'bravo', 'delta'],
            $this->titles($this->list(['order' => ['visibility', 'asc']])),
            'READ_ONLY(1), VISIBLE(2: charlie, echo), INVISIBLE(3), AVAILABLE(4).'
        );
        $this->assertSame(['bravo', 'charlie'], $this->titles($this->list(['order' => ['title', 'asc'], 'limit' => [1, 2]])));
        $this->assertSame(['echo'], $this->titles($this->list(['order' => ['title', 'asc'], 'limit' => [4, 10]])));
        $this->assertSame([], $this->list(['order' => ['title', 'asc'], 'limit' => [10, 10]]));
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], $this->titles($this->list()), 'Without an order the list is sorted by title.');
    }

    public function testTiesOfTheSortedColumnAreBrokenByTitleWhateverTheIdOrder(): void
    {
        $this->rawSession('tie_b', ['status' => Session::STATUS_CANCELLED + 1]);
        $this->rawSession('tie_a', ['status' => Session::STATUS_CANCELLED + 1]);
        $this->rawSession('tie_c', ['status' => Session::STATUS_CANCELLED + 1]);

        $this->assertSame(['tie_a', 'tie_b', 'tie_c'], $this->titles($this->list(['order' => ['status', 'desc'], 'rules' => [['title', 'bw', 's3d_tie']]])));
    }

    public function testDefaultOrderFollowsThePositionWhenTheSettingIsOn(): void
    {
        $this->fixture();
        $this->setSetting('session.session_list_order', 'true');

        $this->assertSame(['charlie', 'bravo', 'alpha', 'delta', 'echo'], $this->titles($this->list()));
        $this->assertSame(
            ['alpha', 'bravo', 'charlie', 'delta', 'echo'],
            $this->titles($this->list(['order' => ['title', 'asc']])),
            'An explicit order wins over the position.'
        );
    }

    // ---------------------------------------------------------------- grid filters

    public function testCategoryNameFilterAndOrder(): void
    {
        $this->fixture();

        $this->assertSame(['alpha', 'delta'], $this->titles($this->list(['rules' => [['category_name', 'cn', 'catA']], 'order' => ['title', 'asc']])));
        $this->assertSame(['alpha', 'delta'], $this->titles($this->list(['search' => ['sc.title', 'in', 'catA'], 'order' => ['title', 'asc']])), 'The custom session list page searches on sc.title.');
        $this->assertSame(['bravo', 'echo'], $this->titles($this->list(['rules' => [['category_name', 'bw', 's3d_catB']], 'order' => ['title', 'asc']])));
        $this->assertSame(
            ['charlie', 'alpha', 'delta', 'bravo', 'echo'],
            $this->titles($this->list(['order' => ['category_name', 'asc']])),
            'No category first, then catA, then catB; ties by title.'
        );
        $this->assertSame(
            ['bravo', 'echo', 'alpha', 'delta', 'charlie'],
            $this->titles($this->list(['order' => ['category_name', 'desc']]))
        );
    }

    public function testSearchRulesOperatorsAndGroupOperator(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];

        $this->assertSame(['bravo'], $this->titles($this->list(['search' => ['title', 'cn', 'rav']] + $order)));
        $this->assertSame(['alpha', 'charlie', 'delta', 'echo'], $this->titles($this->list(['search' => ['title', 'nc', 'rav']] + $order)));
        $this->assertSame(['echo'], $this->titles($this->list(['search' => ['title', 'ew', 'cho']] + $order)));
        $this->assertSame(['bravo'], $this->titles($this->list(['search' => ['s.title', 'eq', 's3d_bravo']] + $order)));
        $this->assertSame(['alpha', 'charlie', 'delta', 'echo'], $this->titles($this->list(['search' => ['s.title', 'ne', 's3d_bravo']] + $order)));
        $this->assertSame(['alpha'], $this->titles($this->list(['rules' => [['title', 'cn', 'a'], ['status', 'in', '1']], 'group' => 'AND'] + $order)));
        $this->assertSame(['alpha'], $this->titles($this->list(['rules' => [['title', 'cn', 'a'], ['status', 'eq', '1']], 'group' => 'AND'] + $order)));
        $this->assertSame(
            ['alpha', 'bravo', 'charlie', 'delta'],
            $this->titles($this->list(['rules' => [['title', 'cn', 'a'], ['status', 'eq', '2']], 'group' => 'OR', 'noscope' => true] + $order)),
            'OR: every title containing an "a" plus the session in progress (not echo).'
        );
        $this->assertSame(
            ['bravo'],
            $this->titles($this->list(['search' => ['s.title', 'bw', 's3d_'], 'rules' => [['title', 'eq', 's3d_bravo'], ['title', 'cn', 'rav']], 'group' => 'AND'] + $order))
        );
        $this->assertSame(
            ['bravo', 'charlie'],
            $this->titles($this->list(['rules' => [['title', 'eq', 's3d_bravo'], ['title', 'eq', 's3d_charlie']], 'group' => 'OR', 'noscope' => true] + $order)),
            'BEHAVIOUR CHANGE: an OR group without a search rule used to be "1 = 1 OR (...)" and matched every session.'
        );
        $this->assertSame(
            ['alpha'],
            $this->titles($this->list(['search' => ['title', 'cn', 'a'], 'rules' => [['status', 'eq', '1'], ['status', 'eq', '4']], 'group' => 'OR'] + $order)),
            'BEHAVIOUR CHANGE: the search rule is AND-ed with the group (it used to be OR-ed with it: "(search) OR (rules)").'
        );
        $this->assertSame(
            [],
            $this->titles($this->list(['search' => ['title', 'cn', 'a'], 'rules' => [['status', 'eq', '1'], ['status', 'eq', '4']], 'group' => 'AND'] + $order)),
            'AND: two different statuses at once match nothing.'
        );
    }

    public function testDateStatusAndVisibilityRules(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];

        $this->assertSame(['alpha', 'delta'], $this->titles($this->list(['rules' => [['display_start_date', 'ge', '2020-03-01']]] + $order)));
        $this->assertSame(['bravo'], $this->titles($this->list(['rules' => [['display_start_date', 'lt', '2020-03-01']]] + $order)));
        $this->assertSame(['bravo', 'alpha'], array_map(static fn ($t) => $t, $this->titles($this->list(['rules' => [['display_end_date', 'le', '2020-04-01 00:00:00']], 'order' => ['display_end_date', 'asc']]))));
        $this->assertSame(['delta'], $this->titles($this->list(['status' => Session::STATUS_FINISHED] + $order)));
        $this->assertSame(['alpha', 'bravo'], $this->titles($this->list(['statuses' => [Session::STATUS_PLANNED, Session::STATUS_PROGRESS]] + $order)));
        $this->assertSame(['alpha'], $this->titles($this->list(['rules' => [['visibility', 'eq', (string) Session::READ_ONLY]]] + $order)));
        $this->assertSame(['bravo'], $this->titles($this->list(['rules' => [['s.id', 'eq', (string) $this->s['bravo']]]] + $order)));
    }

    public function testCustomAccessDates(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $from = $now->modify('-25 days')->format('Y-m-d H:i:s');
        $to = $now->modify('+15 days')->format('Y-m-d H:i:s');

        $this->assertSame(
            ['alpha', 'charlie', 'delta'],
            $this->titles($this->list(['dates' => [$from, null]] + $order)),
            'Start only: sessions starting after it, plus the ones with no dates at all.'
        );
        $this->assertSame(
            ['alpha', 'charlie'],
            $this->titles($this->list(['dates' => [$from, $to]] + $order)),
            'Start and end: inside the window, plus the ones with no dates; delta ends after the window.'
        );
        $this->assertSame(
            ['charlie'],
            $this->titles($this->list(['dates' => [$now->modify('+50 days')->format('Y-m-d H:i:s'), null]] + $order))
        );
        $this->rawSession('openended', ['start' => $now->modify('-1 days')->format('Y-m-d H:i:s')]);
        $this->assertSame(
            ['alpha', 'charlie', 'openended'],
            $this->titles($this->list(['dates' => [$from, $to]] + $order)),
            'Starting inside the window with no end date counts.'
        );
        $this->assertSame(
            ['alpha', 'charlie', 'delta', 'openended'],
            $this->titles($this->list(['dates' => [$from, null]] + $order))
        );
    }

    // ---------------------------------------------------------------- language

    public function testLanguageFilterWithAndWithoutMultipleLanguageCourses(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];
        $es = (int) $this->conn()->fetchOne("SELECT id FROM language WHERE isocode = 'es'");
        $fr = (int) $this->conn()->fetchOne("SELECT id FROM language WHERE isocode = 'fr_FR' OR isocode = 'fr' ORDER BY id LIMIT 1");
        $this->assertGreaterThan(0, $es);
        $this->assertGreaterThan(0, $fr);
        $esCourse = $this->rawCourse('lang_es', $es);
        $frCourse = $this->rawCourse('lang_fr', $fr);
        $this->sessionCourse($this->s['alpha'], $esCourse);
        $this->sessionCourse($this->s['bravo'], $esCourse);
        $this->sessionCourse($this->s['bravo'], $frCourse);
        $this->sessionCourse($this->s['delta'], $frCourse);

        $this->setSetting('language.allow_course_multiple_languages', 'false');
        $rows = $this->list($order, 'all', ['language' => 'es']);
        $this->assertSame(['alpha', 'bravo'], $this->titles($rows), 'A session with several courses of the language is listed once.');
        $this->assertSame(
            2,
            (int) $this->list($order, 'all', ['language' => 'es', 'count' => true]),
            'The count is a count of distinct sessions.'
        );
        $this->assertSame(['bravo', 'delta'], $this->titles($this->list($order, 'all', ['language' => 'fr_FR'])) ?: $this->titles($this->list($order, 'all', ['language' => 'fr'])));
        $this->assertSame([], $this->list($order, 'all', ['language' => 'xx_unknown']), 'An unknown language matches nothing.');

        // Multiple languages: the course extra field "multiple_language" also counts.
        $this->setSetting('language.allow_course_multiple_languages', 'true');
        $this->assertSame(['alpha', 'bravo'], $this->titles($this->list($order, 'all', ['language' => 'es'])), 'No such extra field yet: same as before.');
        $field = (int) $this->conn()->fetchOne("SELECT id FROM extra_field WHERE item_type = 2 AND variable = 'multiple_language'");
        if (0 === $field) {
            $field = $this->field('multiple_language', ExtraField::FIELD_TYPE_TEXT, 2);
        }
        $this->value($field, $frCourse, 'es;fr');
        $this->assertSame(['alpha', 'bravo', 'delta'], $this->titles($this->list($order, 'all', ['language' => 'es'])), 'delta: its french course also is flagged "es".');
        $this->assertSame([], $this->list($order, 'all', ['language' => 'xx_unknown']), 'Unknown language and no match in the extra field.');
        $this->assertSame(3, (int) $this->list($order, 'all', ['language' => 'es', 'count' => true]));
    }

    // ---------------------------------------------------------------- session admin / teacher restriction

    public function testSessionAdminAndTeacherOnlySeeTheSessionsTheyAreRelatedTo(): void
    {
        $this->fixture();
        $sessionAdmin = $this->rawUser('sadm', 'ROLE_SESSION_MANAGER', 3);
        $teacher = $this->rawUser('teach', 'ROLE_TEACHER', 1);
        $this->rel($this->s['alpha'], $sessionAdmin, Session::SESSION_ADMIN);
        $this->rel($this->s['bravo'], $sessionAdmin, Session::GENERAL_COACH);
        $this->rel($this->s['charlie'], $teacher, Session::GENERAL_COACH);
        $this->rel($this->s['delta'], $teacher, Session::SESSION_ADMIN);
        $this->rel($this->s['echo'], $teacher, Session::GENERAL_COACH);
        $this->rel($this->s['echo'], $teacher, Session::COURSE_COACH);
        $order = ['order' => ['title', 'asc']];

        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'false');
        $this->setSetting('session.allow_teachers_to_create_sessions', 'true');

        $this->loginAs($sessionAdmin);
        $this->assertSame(['alpha'], $this->titles($this->list($order, 'all', ['user' => $sessionAdmin])), 'A session admin: relation SESSION_ADMIN only.');
        $this->assertSame(1, (int) $this->list($order, 'all', ['user' => $sessionAdmin, 'count' => true]));
        $this->assertSame(['alpha'], $this->titles($this->list($order, 'active', ['user' => $sessionAdmin])));
        $this->assertSame([], $this->list($order, 'close', ['user' => $sessionAdmin]));

        $this->loginAs($teacher);
        $this->assertSame(['charlie', 'echo'], $this->titles($this->list($order, 'all', ['user' => $teacher])), 'A teacher: relation GENERAL_COACH only, a session once even with two relations.');
        $this->assertSame(2, (int) $this->list($order, 'all', ['user' => $teacher, 'count' => true]));

        // Both restrictions at once cannot happen (a session admin is not a teacher), and the platform admin is never restricted.
        $this->loginAs($this->getAdmin()->getId());
        $this->assertSame(5, \count($this->list($order)));

        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'true');
        $this->loginAs($sessionAdmin);
        $this->assertSame(5, \count($this->list($order, 'all', ['user' => $sessionAdmin])));
        $this->loginAs($this->getAdmin()->getId());
    }

    // ---------------------------------------------------------------- multiple URLs

    public function testWithSeveralUrlsOnlyTheSessionsOfTheCurrentUrlAreListed(): void
    {
        $this->fixture();
        $order = ['order' => ['title', 'asc']];
        $this->assertSame(5, \count($this->list($order)), 'One URL: the access url relation is not looked at.');
        $orphan = $this->rawSession('orphan', ['no_url' => true]);
        $this->assertContains($orphan, $this->ids($this->list($order)));

        $second = (new AccessUrl())->setUrl('http://s3d-second-url.test/')->setActive(1)->setCreator($this->getUser('admin'));
        $this->getEntityManager()->persist($second);
        $this->getEntityManager()->flush();
        $this->assertTrue(api_get_multiple_access_url());
        $currentUrlId = (int) api_get_current_access_url_id();
        $this->conn()->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$this->s['bravo']]);
        $this->conn()->executeStatement(
            'INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)',
            [$this->s['bravo'], (int) $second->getId() === $currentUrlId ? 1 : (int) $second->getId()]
        );
        $this->assertNotSame($currentUrlId, (int) $this->conn()->fetchOne('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ?', [$this->s['bravo']]));

        $rows = $this->list($order);
        $this->assertSame(['alpha', 'charlie', 'delta', 'echo'], $this->titles($rows), 'bravo belongs to the other URL, the orphan to none.');
        $this->assertSame(4, (int) $this->list($order, 'all', ['count' => true]));
        $this->assertSame(['alpha', 'charlie'], $this->titles($this->list($order, 'active')));
        $this->assertSame(['echo'], $this->titles($this->list($order, 'close')));
        $this->assertSame(['alpha', 'delta'], $this->titles($this->list(['rules' => [['category_name', 'cn', 'catA']]] + $order)));
    }

    // ---------------------------------------------------------------- extra field filters

    private function extraFixture(): void
    {
        $this->fixture();
        $this->f['txt'] = $this->field('s3dtxt', ExtraField::FIELD_TYPE_TEXT);
        $this->value($this->f['txt'], $this->s['alpha'], 'red apple');
        $this->value($this->f['txt'], $this->s['bravo'], 'green pear');
        $this->value($this->f['txt'], $this->s['delta'], 'red cherry');

        $this->f['sel'] = $this->field('s3dsel', ExtraField::FIELD_TYPE_SELECT);
        $this->option($this->f['sel'], 'o1', 'One', 1);
        $this->option($this->f['sel'], 'o2', 'Two', 2);
        $this->value($this->f['sel'], $this->s['alpha'], 'o1');
        $this->value($this->f['sel'], $this->s['bravo'], 'o2');
        $this->value($this->f['sel'], $this->s['delta'], 'o1');

        $this->f['tag'] = $this->field('s3dtag', ExtraField::FIELD_TYPE_TAG);
        $this->tag($this->f['tag'], $this->s['alpha'], 'php');
        $this->tag($this->f['tag'], $this->s['alpha'], 'js');
        $this->tag($this->f['tag'], $this->s['bravo'], 'js');

        $this->f['dbl'] = $this->field('s3ddbl', ExtraField::FIELD_TYPE_DOUBLE_SELECT);
        $this->value($this->f['dbl'], $this->s['bravo'], '1::2');
    }

    private function extraIds(array $extra, array $more = [], string $listType = 'all'): array
    {
        $rows = $this->list(['extra' => $extra, 'order' => ['title', 'asc']] + $more, $listType);

        return array_values(array_unique($this->titles($rows)));
    }

    public function testTextExtraFieldFilter(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_TEXT;

        $this->assertSame(['alpha', 'delta'], $this->extraIds([['txt', $t, 'cn', 'red']]));
        $this->assertSame(['bravo'], $this->extraIds([['txt', $t, 'cn', 'pear']]));
        $this->assertSame(['alpha'], $this->extraIds([['txt', $t, 'eq', 'red apple']]));
        $this->assertSame(['alpha', 'delta'], $this->extraIds([['txt', $t, 'bw', 'red']]));
        $this->assertSame(['bravo'], $this->extraIds([['txt', $t, 'nc', 'red']]), 'NOT LIKE: a session with no value at all is not listed either (charlie, echo).');
        $this->assertSame([], $this->extraIds([['txt', $t, 'cn', 'nothing']]));
        $this->assertSame(['delta'], $this->extraIds([['txt', $t, 'cn', 'red']], ['rules' => [['title', 'cn', 'delta']]]), 'AND with a normal rule.');
        $this->assertSame(
            2,
            (int) $this->list(['extra' => [['txt', $t, 'cn', 'red']]], 'all', ['count' => true])
        );
        // The extra field value only counts when it belongs to that very session of that field.
        $other = $this->field('s3dother', ExtraField::FIELD_TYPE_TEXT);
        $this->value($other, $this->s['charlie'], 'red');
        $this->assertSame(['alpha', 'delta'], $this->extraIds([['txt', $t, 'cn', 'red']]));
    }

    public function testSelectExtraFieldFilter(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_SELECT;

        $this->assertSame(['alpha', 'delta'], $this->extraIds([['sel', $t, 'eq', 'o1']]));
        $this->assertSame(['bravo'], $this->extraIds([['sel', $t, 'eq', 'o2']]));
        $this->assertSame(['bravo'], $this->extraIds([['sel', $t, 'ne', 'o1']]));
        $this->assertSame([], $this->extraIds([['sel', $t, 'eq', 'o3']]));
    }

    public function testTagExtraFieldFilter(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_TAG;

        $this->assertSame(['alpha', 'bravo'], $this->extraIds([['tag', $t, 'cn', ['js']]]));
        $this->assertSame(['alpha'], $this->extraIds([['tag', $t, 'cn', ['php']]]));
        $this->assertSame(['alpha', 'bravo'], $this->extraIds([['tag', $t, 'cn', ['php', 'js']]]), 'Several tags: a tag matching any of them.');
        $this->assertSame([], $this->extraIds([['tag', $t, 'cn', ['ruby']]]));
        $this->assertSame(['alpha', 'bravo'], $this->extraIds([['tag', $t, 'cn', ['j']]]), 'A tag containing the value is enough.');
        $this->assertSame(['alpha'], $this->extraIds([['tag', $t, 'cn', ['js']]], ['rules' => [['title', 'cn', 'alpha']]]));
    }

    public function testDoubleSelectExtraFieldSecondRuleRequiresAValue(): void
    {
        $this->extraFixture();

        $this->assertSame(
            ['bravo'],
            $this->extraIds([['dbl', ExtraField::FIELD_TYPE_DOUBLE_SELECT, 'exists', '']]),
            'BEHAVIOUR CHANGE: the join had no field condition, so every session with ANY extra field value passed (alpha, bravo, delta); now only the sessions with a value of that field.'
        );
    }

    public function testSeveralExtraFieldFiltersAreCombined(): void
    {
        $this->extraFixture();

        $this->assertSame(
            ['alpha'],
            $this->extraIds([
                ['txt', ExtraField::FIELD_TYPE_TEXT, 'cn', 'apple'],
                ['sel', ExtraField::FIELD_TYPE_SELECT, 'eq', 'o1'],
            ])
        );
        $this->assertSame(
            [],
            $this->extraIds([
                ['txt', ExtraField::FIELD_TYPE_TEXT, 'cn', 'apple'],
                ['sel', ExtraField::FIELD_TYPE_SELECT, 'eq', 'o2'],
            ])
        );
    }

    public function testExtraFieldFilterWithListTypeAndLoadedExtraFields(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_TEXT;

        $this->assertSame(['alpha'], $this->extraIds([['txt', $t, 'cn', 'red']], [], 'active'), 'delta is not active.');
        $this->assertSame([], $this->extraIds([['txt', $t, 'cn', 'red']], [], 'close'));
        $rows = $this->list(
            ['extra' => [['txt', $t, 'cn', 'red']], 'order' => ['title', 'asc']],
            'all',
            ['load' => [['id' => $this->f['txt'], 'variable' => 's3dtxt']]]
        );
        $this->assertSame(['alpha', 'delta'], array_values(array_unique($this->titles($rows))));
        $this->assertContains('position', array_keys($rows[0]), 'extraFieldsToLoad: every session column.');
    }

    public function testOrderByAnExtraField(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_TEXT;

        $rows = $this->list(['extra' => [['txt', $t, 'cn', 'r']], 'order' => ['extra_txt', 'desc']]);
        $this->assertSame(['delta', 'alpha', 'bravo'], $this->titles($rows), 'Descending by value: "red cherry", "red apple", "green pear".');
        $this->assertSame(['bravo', 'alpha', 'delta'], $this->titles($this->list(['extra' => [['txt', $t, 'cn', 'r']], 'order' => ['extra_txt', 'asc']])));

        // NEW: the sort no longer needs a filter on that field. Sessions without a value come first, then by title.
        $this->assertSame(
            ['charlie', 'echo', 'bravo', 'alpha', 'delta'],
            $this->titles($this->list(['order' => ['extra_txt', 'asc']])),
            'BEHAVIOUR CHANGE: sorting by an extra field without filtering on it used to be an SQL error.'
        );
    }

    public function testASessionIsListedOnceWhateverTheNumberOfMatchingExtraValues(): void
    {
        $this->extraFixture();
        $this->value($this->f['txt'], $this->s['alpha'], 'red again');
        $this->tag($this->f['tag'], $this->s['alpha'], 'jsx');

        $rows = $this->list(['extra' => [
            ['txt', ExtraField::FIELD_TYPE_TEXT, 'cn', 'red'],
            ['tag', ExtraField::FIELD_TYPE_TAG, 'cn', ['js', 'php']],
        ], 'order' => ['title', 'asc']]);

        $this->assertSame(['alpha'], $this->titles($rows), 'BEHAVIOUR CHANGE: the old joins listed a session once per matching value/tag combination.');
        $this->assertSame(1, (int) $this->list(['extra' => [['tag', ExtraField::FIELD_TYPE_TAG, 'cn', ['js', 'php']]], 'rules' => [['title', 'cn', 'alpha']]], 'all', ['count' => true]));
    }

    public function testMultipleValuesOfATextFilterAreMatchedByAnyOfThem(): void
    {
        $this->extraFixture();
        $t = ExtraField::FIELD_TYPE_TEXT;

        $this->assertSame(['alpha', 'bravo'], $this->extraIds([['txt', $t, 'cn', ['apple', 'pear']]]));
        $this->assertSame(['alpha', 'bravo', 'delta'], $this->extraIds([['txt', $t, 'in', ['red', 'green']]]));
        $this->assertSame([], $this->extraIds([['txt', $t, 'cn', ['kiwi', 'plum']]]));
        // PINNED QUIRK: only the first alternative gets the negation ("NOT LIKE '%apple;pear%' OR LIKE '%apple%' OR ..."),
        // so every session with a value matches a "not containing" filter with several values.
        $this->assertSame(['alpha', 'bravo', 'delta'], $this->extraIds([['txt', $t, 'nc', ['apple', 'pear']]]));
    }

    public function testCountIgnoresOrderAndLimit(): void
    {
        $this->fixture();

        $this->assertSame(5, (int) $this->list(['order' => ['title', 'desc'], 'limit' => [2, 1]], 'all', ['count' => true]), 'BEHAVIOUR CHANGE: a limit on a count used to hide the only row.');
    }

    public function testSqlFragmentsAreRefused(): void
    {
        $this->fixture();

        foreach (['where' => ' s.id = 1 ', 'order' => 's.title ASC', 'limit' => '0, 10'] as $key => $value) {
            try {
                SessionManager::getSessionsForAdmin($this->getAdmin()->getId(), [$key => $value]);
                $this->fail('A free-form "'.$key.'" must be refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }
        $this->assertIsArray(SessionManager::getSessionsForAdmin($this->getAdmin()->getId(), ['where' => '', 'order' => ' ', 'limit' => ''], false, [], 'replication'), 'Blank strings are no fragment.');
    }

    public function testOnlyAllowedColumnsCanBeFilteredOrSorted(): void
    {
        $this->fixture();

        foreach ([
            ['filters' => [new GridFilter('password', 'eq', 'x')]],
            ['search_filter' => new GridFilter('s.title; DROP TABLE session', 'eq', 'x')],
            ['order' => ['users', 'asc']],
            ['order' => ['title; DROP TABLE session', 'asc']],
        ] as $options) {
            try {
                SessionManager::getSessionsForAdmin($this->getAdmin()->getId(), $options);
                $this->fail('A column outside the allowlist must be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $injection = SessionManager::getSessionsForAdmin(
            $this->getAdmin()->getId(),
            ['search_filter' => new GridFilter('title', 'bw', "s3d_'; DROP TABLE session; --")]
        );
        $this->assertSame([], $injection, 'A value is only ever a bound parameter.');
        $this->assertSame(5, (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM session WHERE title LIKE 's3d_%'"));
    }

    // ---------------------------------------------------------------- formatted rows

    public function testFormattedRowsOfGetSessionsForAdminWhenTheSearchIsActive(): void
    {
        $this->fixture();
        $rows = $this->list(['order' => ['title', 'asc']], 'all', ['formatted' => true]);

        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta', 'echo'], array_map(static fn ($r) => substr(strip_tags($r['title']), 4), $rows));
        $this->assertStringContainsString('resume_session.php?id_session='.$this->s['alpha'], $rows[0]['title']);
        $this->assertSame('s3d_catA', $rows[0]['category_name']);
        $this->assertSame('', $rows[2]['category_name']);
        $this->assertSame(get_lang('Read only'), $rows[0]['visibility']);
        $this->assertSame(api_ucfirst(get_lang('Invisible')), $rows[1]['visibility']);
        $this->assertSame(get_lang('Visible'), $rows[2]['visibility']);
        $this->assertSame(get_lang('Visible'), $rows[3]['visibility'], 'AVAILABLE is shown as Visible.');
        $this->assertSame(get_lang('Planned'), $rows[0]['status']);
        $this->assertSame(get_lang('No status'), $rows[2]['status']);
        $this->assertStringContainsString('mdi', $rows[0]['session_active']);
        $this->assertNotSame('', $rows[0]['display_start_date']);
        $this->assertSame('', $rows[2]['display_start_date'] ?? '');

        $this->assertSame(5, (int) $this->list([], 'all', ['formatted' => true, 'count' => true]));
        $this->assertSame([], $this->list(['rules' => [['title', 'eq', 'nothing']]], 'all', ['formatted' => true]));
    }

    public function testFormattedRowsWithLoadedExtraFieldsAndUsersColumn(): void
    {
        $this->extraFixture();
        $u = $this->rawUser('fmt1');
        $this->rel($this->s['alpha'], $u, Session::STUDENT);
        $this->conn()->executeStatement("UPDATE user SET locale = 'es' WHERE id = ?", [$u]);
        $this->value($this->f['txt'], $this->s['alpha'], 'second value');
        $columns = ['column_model' => [['name' => 'users']]];

        $rows = $this->list(
            ['order' => ['title', 'asc'], 'limit' => [0, 2]],
            'all',
            ['formatted' => true, 'columns' => $columns, 'load' => [['id' => $this->f['txt'], 'variable' => 's3dtxt']]]
        );

        $this->assertCount(2, $rows);
        $this->assertStringContainsString('session/about.php?session_id='.$this->s['alpha'], $rows[0]['title'], 'With extra fields to load the title links to the public about page.');
        $this->assertSame('red apple, second value', $rows[0]['s3dtxt']);
        $this->assertSame('green pear', $rows[1]['s3dtxt']);
        $this->assertSame(1, (int) strip_tags($rows[0]['users']));
        $this->assertStringContainsString('title="ES 1"', $rows[0]['users']);
        $this->assertSame('', $rows[0]['teachers']);
    }

    public function testUsersColumnOfTheUnformattedList(): void
    {
        $this->fixture();
        $u = $this->rawUser('unf1');
        $this->rel($this->s['alpha'], $u, Session::STUDENT);
        $this->rel($this->s['alpha'], $this->rawUser('unf2'), Session::STUDENT);
        $this->rel($this->s['alpha'], $this->rawUser('unf3', 'ROLE_TEACHER', 1), Session::GENERAL_COACH);

        $rows = $this->list(['order' => ['title', 'asc']], 'all', ['columns' => ['column_model' => [['name' => 'users']]]]);

        $this->assertSame(2, (int) $rows[0]['users'], 'Only students are counted.');
        $this->assertSame(0, (int) $rows[1]['users']);
    }

    public function testFormatSessionsAdminForGridRowsCountAndLinks(): void
    {
        $this->extraFixture();
        $order = $this->options($this->mine(['order' => ['title', 'asc']]));

        $this->assertSame(5, SessionManager::formatSessionsAdminForGrid($this->options($this->mine()), true));
        $this->assertSame(2, SessionManager::formatSessionsAdminForGrid($this->options($this->mine(['rules' => [['category_name', 'cn', 'catA']]])), true));
        $this->assertSame(1, SessionManager::formatSessionsAdminForGrid($this->options($this->mine()), true, [], [], 'active'), 'PINNED QUIRK: the count of a list type other than "all" is the raw row set, cast to int (1).');

        $rows = SessionManager::formatSessionsAdminForGrid($order);
        $this->assertCount(5, $rows);
        $this->assertStringContainsString('resume_session.php?id_session='.$this->s['alpha'], $rows[0]['title']);
        $this->assertSame('s3d_catA', $rows[0]['category_name']);
        $this->assertSame('', $rows[2]['category_name']);
        $this->assertSame(get_lang('Planned'), $rows[0]['status']);
        $this->assertSame(get_lang('Cancelled'), $rows[4]['status']);
        $this->assertSame(get_lang('Read only'), $rows[0]['visibility']);
        $this->assertSame(api_ucfirst(get_lang('Invisible')), $rows[1]['visibility']);
        $this->assertSame(get_lang('Visible'), $rows[3]['visibility']);
        $this->assertSame(
            ['title', 'display_start_date', 'display_end_date', 'access_start_date', 'access_end_date', 'visibility', 'session_category_id', 'id', 'status', 'session_active', 'coach_access_start_date', 'coach_access_end_date', 'category_name'],
            array_keys($rows[0])
        );

        $active = SessionManager::formatSessionsAdminForGrid($order, false, [], [], 'active');
        $this->assertSame(['alpha', 'charlie'], array_map(static fn ($r) => substr(strip_tags($r['title']), 4), $active));
        $close = SessionManager::formatSessionsAdminForGrid($order, false, [], [], 'close');
        $this->assertSame(['bravo', 'echo'], array_map(static fn ($r) => substr(strip_tags($r['title']), 4), $close));

        $paged = SessionManager::formatSessionsAdminForGrid($this->options($this->mine(['order' => ['title', 'desc'], 'limit' => [1, 2]])));
        $this->assertSame(['delta', 'charlie'], array_map(static fn ($r) => substr(strip_tags($r['title']), 4), $paged));

        $withExtra = SessionManager::formatSessionsAdminForGrid(
            $this->options($this->mine(['order' => ['title', 'asc'], 'limit' => [0, 1]])),
            false,
            [],
            [['id' => $this->f['txt'], 'variable' => 's3dtxt'], ['id' => $this->f['sel'], 'variable' => 's3dsel']]
        );
        $this->assertSame('red apple', $withExtra[0]['s3dtxt']);
        $this->assertSame('o1', $withExtra[0]['s3dsel']);
        $this->assertStringContainsString('/sessions/'.$this->s['alpha'].'/about/', $withExtra[0]['title'], 'With extra fields to load the title links to the public about page.');
    }

    public function testFormatSessionsAdminForGridWithTheUsersColumn(): void
    {
        $this->fixture();
        $u = $this->rawUser('fgu1');
        $this->rel($this->s['alpha'], $u, Session::STUDENT);
        $this->conn()->executeStatement("UPDATE user SET locale = 'es' WHERE id = ?", [$u]);

        $rows = SessionManager::formatSessionsAdminForGrid(
            $this->options($this->mine(['order' => ['title', 'asc']])),
            false,
            ['column_model' => [['name' => 'users']]]
        );

        $this->assertSame(1, (int) strip_tags($rows[0]['users']));
        $this->assertStringContainsString('title="ES 1"', $rows[0]['users']);
        $this->assertSame('', $rows[0]['teachers']);
        $this->assertSame(0, (int) strip_tags($rows[1]['users']));
    }
}
