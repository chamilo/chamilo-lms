<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * UserManager::getPickerExtraFieldUserIds(): the users the extra field filters of the admin user pickers select
 * (subscribe_user2course.php, session/add_users_to_session_course.php, user/add_users_to_session.php). Those pages
 * read the POSTed "field_<variable>" of every filterable select (and tag) field; the user must satisfy ALL of them.
 *
 * Fixtures are raw prepared statements; users and fields are tagged "up16".
 */
class UserPickerExtraFieldsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    /**
     * @var array<string, int> users by key
     */
    private array $u = [];

    /**
     * @var array<string, int> extra field ids by key
     */
    private array $f = [];

    /**
     * @var array<string, string> variables by key
     */
    private array $v = [];

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    public function testNoFilterOrTheSelectPlaceholderLeavesEverybodyListed(): void
    {
        $this->fixtures();

        $this->assertNull(UserManager::getPickerExtraFieldUserIds([]));
        $this->assertNull(UserManager::getPickerExtraFieldUserIds(['field_'.$this->v['a'] => '0', 'field_'.$this->v['b'] => '0']));
        $this->assertNull(UserManager::getPickerExtraFieldUserIds(['field_'.$this->v['plain'] => 'p1']), 'a field without filter is not a filter');
        $this->assertNull(UserManager::getPickerExtraFieldUserIds(['field_nonexistent'.$this->seq => 'x']));
        $this->assertNull(UserManager::getPickerExtraFieldUserIds(['unrelated' => 'a1']));
    }

    public function testOneFieldSelectsTheUsersHoldingExactlyThatValue(): void
    {
        $this->fixtures();

        $this->assertSame(['u1', 'u2', 'u3'], $this->ids(['a' => 'a1']));
        $this->assertSame(['u4'], $this->ids(['a' => 'a2']));
        $this->assertSame([], $this->ids(['a' => 'a']), 'exact value, not a substring');
        $this->assertSame([], $this->ids(['a' => 'nothing']));
        $this->assertSame([], $this->ids(['a' => "a1' OR '1'='1"]));
    }

    public function testTwoFieldsAreBothRequired(): void
    {
        $this->fixtures();

        $this->assertSame(['u1', 'u2'], $this->ids(['a' => 'a1', 'b' => 'b1']));
        $this->assertSame(['u3'], $this->ids(['a' => 'a1', 'b' => 'b2']));
        $this->assertSame([], $this->ids(['a' => 'a2', 'b' => 'b2']));
    }

    public function testThreeFieldsAreAllRequired(): void
    {
        $this->fixtures();

        // u1 holds a1, b1 and c1. u4 holds a2 (not a1) but b1 and c1.
        // PINNED BUG (old code): only the last two fields are intersected, the first one is ignored
        $this->assertSame(['u1', 'u4'], $this->ids(['a' => 'a1', 'b' => 'b1', 'c' => 'c1']));
        $this->assertSame(['u3'], $this->ids(['a' => 'a1', 'b' => 'b2', 'c' => 'c1']));
        $this->assertSame(['u3'], $this->ids(['a' => 'a2', 'b' => 'b2', 'c' => 'c1']));
    }

    public function testATagFieldAndSelectFieldsAreCombined(): void
    {
        $this->fixtures();

        $this->assertSame(['u1', 'u2'], $this->ids(['t' => 'php']));
        $this->assertSame(['u1'], $this->ids(['t' => 'js']));
        $this->assertSame([], $this->ids(['t' => 'nothing']));
        $this->assertSame(['u1', 'u2'], $this->ids(['t' => 'php', 'a' => 'a1']));
        $this->assertSame(['u1'], $this->ids(['t' => 'php', 'b' => 'b1', 'c' => 'c1']));
        $this->assertSame(['u2'], $this->ids(['t' => 'php', 'a' => 'a1', 'c' => 'c2']), 'the tag is the first field, a select the others');
    }

    public function testSeveralTagFieldsUseTheirOwnFieldNotTheOneOfTheForm(): void
    {
        $this->fixtures();

        // PINNED BUG (old code): every tag field is read through the hidden "field_id" of the form (the last one)
        $this->assertSame([], $this->ids(['t' => 'php', 't2' => 'rust']));
        $this->assertSame([], $this->ids(['t' => 'js', 't2' => 'rust']));
    }

    public function testTheSelectFieldsAloneWhenTagsAreNotRequested(): void
    {
        $this->fixtures();
        $request = $this->request(['a' => 'a1', 't' => 'js']);

        $this->assertSame(['u1', 'u2', 'u3'], $this->sorted(UserManager::getPickerExtraFieldUserIds($request, false)));
        $this->assertSame(['u1'], $this->sorted(UserManager::getPickerExtraFieldUserIds($request, true)));
    }

    public function testTheIdsAreIntegers(): void
    {
        $this->fixtures();

        $ids = UserManager::getPickerExtraFieldUserIds($this->request(['a' => 'a1']));
        $this->assertIsArray($ids);
        foreach ($ids as $id) {
            $this->assertIsInt($id);
        }
        $this->assertSame([], UserManager::getPickerExtraFieldUserIds($this->request(['a' => 'nothing'])));
    }

    // ------------------------------------------------------------------------------------------ helpers

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    /**
     * @param array<string, string> $values field key => POSTed value
     *
     * @return list<string> the keys of the users found
     */
    private function ids(array $values): array
    {
        $ids = UserManager::getPickerExtraFieldUserIds($this->request($values));
        $this->assertIsArray($ids);

        return $this->sorted($ids);
    }

    /**
     * @param array<int> $ids
     *
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        $keys = [];
        foreach ($ids as $id) {
            $key = array_search((int) $id, $this->u, true);
            if (false !== $key) {
                $keys[] = $key;
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * What the pages receive: "field_<variable>" and, for the tags, the hidden "field_id" of the form (the id of
     * the last tag field).
     */
    private function request(array $values): array
    {
        $request = [];
        foreach ($values as $key => $value) {
            $request['field_'.$this->v[$key]] = $value;
        }
        $request['field_id'] = (string) $this->f['t'];

        return $request;
    }

    /**
     * Users u1..u4, select fields a, b, c (filter on), plain (select, no filter), tag fields t and t2 (filter on).
     *   a: u1 a1, u2 a1, u3 a1, u4 a2     b: u1 b1, u2 b1, u3 b2, u4 b1     c: u1 c1, u2 c2, u3 c1, u4 c1
     *   t: u1 js php, u2 php               t2: u2 rust, u3 go
     */
    private function fixtures(): void
    {
        ++$this->seq;
        foreach (['u1', 'u2', 'u3', 'u4'] as $key) {
            $this->u[$key] = $this->rawUser($key);
        }
        foreach (['a' => [4, 1, 1], 'b' => [4, 2, 1], 'c' => [4, 3, 1], 'plain' => [4, 4, 0], 't' => [10, 5, 1], 't2' => [10, 6, 1]] as $key => [$type, $order, $filter]) {
            $this->v[$key] = 'up16'.$key.$this->seq.getmypid();
            $this->f[$key] = $this->field($this->v[$key], $type, $order, $filter);
        }
        $values = [
            'a' => ['u1' => 'a1', 'u2' => 'a1', 'u3' => 'a1', 'u4' => 'a2'],
            'b' => ['u1' => 'b1', 'u2' => 'b1', 'u3' => 'b2', 'u4' => 'b1'],
            'c' => ['u1' => 'c1', 'u2' => 'c2', 'u3' => 'c1', 'u4' => 'c1'],
            'plain' => ['u1' => 'p1'],
        ];
        foreach ($values as $key => $byUser) {
            foreach ($byUser as $user => $value) {
                $this->conn()->executeStatement(
                    'INSERT INTO extra_field_values (field_id, field_value, item_id, comment, created_at, updated_at)
                     VALUES (?, ?, ?, \'\', \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\')',
                    [$this->f[$key], $value, $this->u[$user]]
                );
            }
        }
        foreach ([['t', 'u1', 'js'], ['t', 'u1', 'php'], ['t', 'u2', 'php'], ['t2', 'u2', 'rust'], ['t2', 'u3', 'go']] as [$key, $user, $tag]) {
            $this->tag($key, $this->u[$user], $tag);
        }
    }

    /**
     * Tags are stored in extra_field_rel_tag (as the forms save them); user_rel_tag, the table the former picker
     * read, gets the same rows.
     */
    private function tag(string $key, int $userId, string $tag): void
    {
        $fieldId = $this->f[$key];
        $tagId = $this->conn()->fetchOne('SELECT id FROM tag WHERE field_id = ? AND tag = ?', [$fieldId, $tag]);
        if (false === $tagId) {
            $this->conn()->executeStatement('INSERT INTO tag (field_id, tag, count) VALUES (?, ?, 1)', [$fieldId, $tag]);
            $tagId = (int) $this->conn()->lastInsertId();
        }
        $this->conn()->executeStatement('INSERT INTO extra_field_rel_tag (field_id, tag_id, item_id) VALUES (?, ?, ?)', [$fieldId, $tagId, $userId]);
        $this->conn()->executeStatement('INSERT INTO user_rel_tag (user_id, tag_id) VALUES (?, ?)', [$userId, $tagId]);
    }

    private function field(string $variable, int $valueType, int $order, int $filter): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (1, ?, ?, ?, ?, 1, 1, 1, ?, \'2020-01-01 00:00:00\', 0)',
            [$valueType, $variable, $variable.' label', $order, $filter]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function rawUser(string $key): int
    {
        $name = 'up16'.$this->seq.$key.getmypid();
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, 5, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', 'F'.$key, 'L'.$key, json_encode(['ROLE_USER'])]
        );

        return (int) $this->conn()->lastInsertId();
    }
}
