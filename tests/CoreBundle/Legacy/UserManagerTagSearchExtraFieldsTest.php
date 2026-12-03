<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * UserManager::get_all_user_tags() (tag / name search of the active users of the current access URL) and the user
 * extra field filter of the search form, which reads $_GET["field_<variable>"] for every select field with
 * "filter" enabled (getExtraFilterableFields()). The old get_search_form_where_extra_fields() spliced a
 * "u.id IN (...)" SQL fragment into the query; the filter now goes through ExtraFieldFilterApplier.
 *
 * Fixtures are raw prepared statements; users and fields are tagged "tx".
 */
class UserManagerTagSearchExtraFieldsTest extends AbstractApiTest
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

    private string $key;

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
        $_GET = [];
        $this->key = 'tx'.getmypid().'z';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function rawUser(string $suffix, int $status = 5, int $active = 1, array $names = []): int
    {
        $name = $this->key.$suffix;
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', ?, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [
                $name,
                $name,
                $name.'@example.com',
                $name.'@example.com',
                $names[0] ?? 'First'.$suffix,
                $names[1] ?? 'Last'.$suffix,
                $status,
                $active,
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);
        $this->u[$suffix] = $id;

        return $id;
    }

    /**
     * A user field of type select (4) with the "filter" flag, and its options.
     */
    private function selectField(string $key, array $options, int $filter = 1, int $type = 4): int
    {
        $variable = $this->key.'_'.$key;
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (1, ?, ?, ?, 1, 1, 1, 1, ?, NOW(), 0)',
            [$type, $variable, $variable, $filter]
        );
        $id = (int) $this->conn()->lastInsertId();
        foreach ($options as $order => $option) {
            $this->conn()->executeStatement(
                'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, ?)',
                [$id, $option, $option, $order]
            );
        }
        $this->f[$key] = $id;

        return $id;
    }

    private function value(string $field, string $user, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_values (field_id, field_value, item_id, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())',
            [$this->f[$field], $value, $this->u[$user]]
        );
    }

    private function tag(string $tag, array $users, ?int $fieldId = null): void
    {
        $fieldId ??= (int) $this->conn()->fetchOne('SELECT id FROM extra_field WHERE item_type = 1 LIMIT 1');
        $this->conn()->executeStatement('INSERT INTO tag (tag, field_id, count) VALUES (?, ?, 1)', [$tag, $fieldId]);
        $tagId = (int) $this->conn()->lastInsertId();
        foreach ($users as $user) {
            $this->conn()->executeStatement('INSERT INTO user_rel_tag (user_id, tag_id) VALUES (?, ?)', [$this->u[$user], $tagId]);
        }
    }

    /**
     * @return list<string> the suffixes of the users found, sorted by the username the query orders by
     */
    private function found(array|int|string|false|null $rows): array
    {
        $this->assertIsArray($rows);
        $ids = array_keys($rows);
        $byId = array_flip($this->u);
        $out = [];
        foreach ($ids as $id) {
            $out[] = $byId[$id] ?? 'unknown#'.$id;
        }

        return $out;
    }

    private function search(string $term, int $field = 0, int $from = 0, int $items = 50): array
    {
        return $this->found(UserManager::get_all_user_tags($term, $field, $from, $items));
    }

    /**
     * Four users sharing the name root, spread over two select fields.
     */
    private function fixtures(): void
    {
        $this->selectField('city', ['paris', 'rome', 'oslo']);
        $this->selectField('lang', ['fr', 'it']);
        // a: paris + fr, b: paris + it, c: rome + fr, d: no value, e: paris + fr but inactive
        $this->rawUser('a', 5, 1, ['Zq', 'Alpha']);
        $this->rawUser('b', 5, 1, ['Zq', 'Beta']);
        $this->rawUser('c', 5, 1, ['Zq', 'Gamma']);
        $this->rawUser('d', 5, 1, ['Zq', 'Delta']);
        $this->rawUser('e', 5, 0, ['Zq', 'Eps']);
        $this->value('city', 'a', 'paris');
        $this->value('lang', 'a', 'fr');
        $this->value('city', 'b', 'paris');
        $this->value('lang', 'b', 'it');
        $this->value('city', 'c', 'rome');
        $this->value('lang', 'c', 'fr');
        $this->value('city', 'e', 'paris');
        $this->value('lang', 'e', 'fr');
    }

    private function get(string $field, string $value): void
    {
        $_GET['field_'.$this->key.'_'.$field] = $value;
    }

    // ----------------------------------------------------------------------------------------- the name and tag match

    public function testNameMatchesInBothOrdersAndTagsOnlyByPrefix(): void
    {
        $this->rawUser('n1', 5, 1, ['Marioxy', 'Rossixy']);
        $this->rawUser('n2', 5, 1, ['Luigixy', 'Verdixy']);
        $this->tag($this->key.'tagpre', ['n2']);

        $this->assertSame(['n1'], $this->search('Marioxy'), 'first name');
        $this->assertSame(['n1'], $this->search('Rossixy'), 'last name');
        $this->assertSame(['n1'], $this->search('Marioxy Rossixy'), 'first + last');
        $this->assertSame(['n1'], $this->search('Rossixy Marioxy'), 'last + first');
        $this->assertSame(['n1'], $this->search('arioxy'), 'substring of the first name');
        $this->assertSame(['n2'], $this->search($this->key.'tagpre'), 'tag, prefix');
        $this->assertSame(['n2'], $this->search($this->key.'tagp'), 'tag, shorter prefix');
        $this->assertSame([], $this->search('agpre'), 'a tag is not matched by substring');
        $this->assertSame(['n1'], $this->search($this->key.'n1'), 'username');
    }

    public function testInactiveAnonymousAndOtherUrlUsersAreExcludedFromBothMatches(): void
    {
        $this->rawUser('ok', 5, 1, ['Qwx', 'Ok']);
        $this->rawUser('inactive', 5, 0, ['Qwx', 'Inactive']);
        $this->rawUser('anon', 6, 1, ['Qwx', 'Anon']);
        $this->rawUser('other', 5, 1, ['Qwx', 'Other']);
        $this->conn()->executeStatement(
            'INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, \'\', 1, 1, 2, 0)',
            ['http://tx-second-url.invalid/']
        );
        $this->conn()->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?',
            [(int) $this->conn()->lastInsertId(), $this->u['other']]
        );
        $this->tag($this->key.'tg', ['ok', 'inactive', 'anon', 'other']);

        $this->assertSame(['ok'], $this->search('Qwx'));
        $this->assertSame(['ok'], $this->search($this->key.'tg'));
        $this->assertEquals(1, UserManager::get_all_user_tags('Qwx', 0, 0, 10, true));
    }

    public function testTheFieldIdRestrictsOnlyTheTagBranch(): void
    {
        $this->rawUser('t1', 5, 1, ['Aaa', 'Bbb']);
        $this->rawUser('t2', 5, 1, ['Ccc', 'Ddd']);
        $fieldA = $this->selectField('fa', ['x']);
        $fieldB = $this->selectField('fb', ['x']);
        $this->tag($this->key.'ftag', ['t1'], $fieldA);
        $this->tag($this->key.'gtag', ['t2'], $fieldB);

        $this->assertSame(['t1'], $this->search($this->key.'ftag', $fieldA));
        $this->assertSame([], $this->search($this->key.'ftag', $fieldB));
        // the name branch is not restricted by the field
        $this->assertSame(['t1'], $this->search('Aaa', $fieldB));
        // without field the tag of any field matches
        $this->assertSame(['t2'], $this->search($this->key.'gtag'));
        $this->assertSame(['t2'], $this->search($this->key.'gtag', $fieldB));
    }

    public function testRowShapeKeyedByIdAndOrderedByUsernameWithPagination(): void
    {
        $this->rawUser('o3', 5, 1, ['Pag', 'Three']);
        $this->rawUser('o1', 5, 1, ['Pag', 'One']);
        $this->rawUser('o2', 5, 1, ['Pag', 'Two']);

        $rows = UserManager::get_all_user_tags('Pag', 0, 0, 50);
        $this->assertSame(['o1', 'o2', 'o3'], $this->found($rows), 'ordered by username');
        $row = $rows[$this->u['o1']];
        $this->assertSame(
            ['id', 'username', 'firstname', 'lastname', 'email', 'tag', 'picture_uri'],
            array_keys($row)
        );
        $this->assertSame($this->key.'o1', $row['username']);
        $this->assertNull($row['tag'], 'no tag: the left join gives NULL');
        $this->assertSame(['o2', 'o3'], $this->search('Pag', 0, 1, 50), 'offset');
        $this->assertSame(['o2'], $this->search('Pag', 0, 1, 1), 'offset and rows');
        $this->assertSame(['o1', 'o2'], $this->search('Pag', 0, 0, 2));
        $this->assertSame([], $this->search('Pag', 0, 0, 0), 'zero rows');
        // Negative values were an SQL error; they are clamped to 0
        $this->assertSame(['o1', 'o2'], $this->search('Pag', 0, -4, 2), 'a negative offset is 0');
        $this->assertSame([], $this->search('Pag', 0, 0, -3), 'a negative number of rows is 0');
    }

    public function testCountIsDistinctAndEmptyWhenTheOffsetSkipsTheOnlyRow(): void
    {
        $this->rawUser('c1', 5, 1, ['Cnt', 'One']);
        $this->rawUser('c2', 5, 1, ['Cnt', 'Two']);
        // two tags matching: the list has one entry per user (keyed by id), the count is distinct
        $this->tag($this->key.'cnt1', ['c1']);
        $this->tag($this->key.'cnt2', ['c1']);

        $this->assertEquals(2, UserManager::get_all_user_tags('Cnt', 0, 0, 10, true));
        $this->assertEquals(0, UserManager::get_all_user_tags('NoSuchPersonAnywhere', 0, 0, 10, true));
        // the LIMIT applies to the count row too: an offset past it leaves nothing
        $this->assertSame([], UserManager::get_all_user_tags('Cnt', 0, 5, 10, true));
        $this->assertSame(['c1', 'c2'], $this->search('Cnt'));
    }

    public function testTheTermIsBoundAsALikePatternWithItsWildcardsAndQuotesAreHarmless(): void
    {
        $this->rawUser('w1', 5, 1, ['Wild', 'Card']);
        $this->rawUser('w2', 5, 1, ['Wxld', 'Card2']);

        $this->assertSame(['w1', 'w2'], $this->search('W_ld'), 'underscore stays a wildcard (as before)');
        $this->assertSame(['w1', 'w2'], $this->search('W%ld'));
        $this->assertSame([], $this->search("Wild' OR '1'='1"));
        $this->assertSame([], $this->search('Wild\\'));
        $this->assertSame([], $this->search("x'; DROP TABLE user; --"));
        $this->assertGreaterThan(0, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM user'));
    }

    // ------------------------------------------------------------------------------------------ the extra fields

    public function testNoExtraFieldInTheRequestMeansNoFilter(): void
    {
        $this->fixtures();

        $this->assertSame(['a', 'b', 'c', 'd'], $this->search('Zq'));
    }

    public function testOneSelectFieldKeepsTheUsersWithThatExactValue(): void
    {
        $this->fixtures();

        $this->get('city', 'paris');
        $this->assertSame(['a', 'b'], $this->search('Zq'), 'the inactive user stays out');
        $this->assertEquals(2, UserManager::get_all_user_tags('Zq', 0, 0, 10, true));

        $this->get('city', 'rome');
        $this->assertSame(['c'], $this->search('Zq'));

        $this->get('city', 'oslo');
        $this->assertSame([], $this->search('Zq'), 'a valid option nobody has');
        $this->assertEquals(0, UserManager::get_all_user_tags('Zq', 0, 0, 10, true));

        $this->get('city', 'par');
        $this->assertSame([], $this->search('Zq'), 'exact value, not a substring');

        $this->get('city', 'PARIS');
        $this->assertSame(['a', 'b'], $this->search('Zq'), 'the collation is case insensitive');
    }

    public function testTheValueZeroEmptyAndUnknownFieldsAreHandled(): void
    {
        $this->fixtures();

        $this->get('city', '0');
        $this->assertSame(['a', 'b', 'c', 'd'], $this->search('Zq'), '"0" is the "Select" entry: no filter');

        $this->get('city', '');
        $this->assertSame([], $this->search('Zq'), 'an empty value is a filter on the empty value');

        $this->get('city', 'nowhere');
        $this->assertSame([], $this->search('Zq'), 'a value that is not an option');

        $_GET = ['field_'.$this->key.'_nofield' => 'paris', 'field_other' => 'x'];
        $this->assertSame(['a', 'b', 'c', 'd'], $this->search('Zq'), 'a variable that is not a filterable field is ignored');
    }

    public function testOnlySelectFieldsWithTheFilterFlagAreRead(): void
    {
        $this->fixtures();
        $this->selectField('textf', ['t'], 1, 1);
        $this->selectField('unfiltered', ['u'], 0, 4);
        $this->value('textf', 'a', 't');
        $this->value('unfiltered', 'a', 'u');

        $this->get('textf', 'nomatch');
        $this->assertSame(['a', 'b', 'c', 'd'], $this->search('Zq'), 'a text field is not a filterable field');

        $_GET = [];
        $this->get('unfiltered', 'nomatch');
        $this->assertSame(['a', 'b', 'c', 'd'], $this->search('Zq'), 'filter=0 select field is ignored');
    }

    public function testTwoFieldsAreCombinedWithAnd(): void
    {
        $this->fixtures();

        $this->get('city', 'paris');
        $this->get('lang', 'fr');
        $this->assertSame(['a'], $this->search('Zq'));

        $this->get('lang', 'it');
        $this->assertSame(['b'], $this->search('Zq'));

        $this->get('city', 'oslo');
        $this->assertSame([], $this->search('Zq'));
        $this->assertEquals(0, UserManager::get_all_user_tags('Zq', 0, 0, 10, true));
    }

    public function testThreeFieldsAreAllRequired(): void
    {
        $this->fixtures();
        $this->selectField('kind', ['k1', 'k2']);
        $this->value('kind', 'a', 'k1');
        $this->value('kind', 'b', 'k2');
        $this->value('kind', 'c', 'k2');

        // city=paris: a,b ; lang=fr: a,c ; kind=k2: b,c. The three together match nobody.
        $this->get('city', 'paris');
        $this->get('lang', 'fr');
        $this->get('kind', 'k2');
        // The old code only intersected the last two fields and listed 'c' here: the filter now ANDs them all.
        $this->assertSame([], $this->search('Zq'), 'every field must match');

        $this->get('city', 'rome');
        $this->assertSame(['c'], $this->search('Zq'), 'city, lang and kind all hold for c');
    }

    public function testTheFormFiltersAreBuiltFromTheFilterableFieldsOfTheRequest(): void
    {
        $this->fixtures();
        $this->selectField('textf', ['t'], 1, 1);

        $this->assertSame([], UserManager::getSearchFormExtraFieldFilters());

        $this->get('city', 'paris');
        $this->get('lang', '0');
        $this->get('textf', 'x');
        $filters = UserManager::getSearchFormExtraFieldFilters();
        $this->assertCount(1, $filters);
        $this->assertSame($this->f['city'], $filters[0]->fieldId);
        $this->assertSame(ExtraFieldFilter::VALUE, $filters[0]->kind);
        $this->assertSame('eq', $filters[0]->operator);
        $this->assertSame(['paris'], $filters[0]->values);

        $_GET['field_'.$this->key.'_lang'] = ['fr'];
        $this->assertSame([], $this->search('Zq'), 'an array is not a value: it matches nobody');
        $this->assertFalse(method_exists(UserManager::class, 'get_search_form_where_extra_fields'), 'the SQL fragment builder is gone');
    }

    public function testTheExtraFieldFilterAppliesToTheTagBranchToo(): void
    {
        $this->fixtures();
        $this->tag($this->key.'zt', ['a', 'c', 'd']);

        $this->get('city', 'rome');
        $this->assertSame(['c'], $this->search($this->key.'zt'));
        $this->assertSame(['c'], $this->search('Gamma'));
        $this->assertSame([], $this->search('Alpha'), 'a does not live in rome');
    }

    public function testAUserWithTwoValuesOfTheSameFieldIsListedOnceAndCountedOnce(): void
    {
        $this->fixtures();
        $this->value('city', 'a', 'rome');

        $this->get('city', 'rome');
        $rows = UserManager::get_all_user_tags('Zq', 0, 0, 10);
        $this->assertSame(['a', 'c'], $this->found($rows));
        $this->assertEquals(2, UserManager::get_all_user_tags('Zq', 0, 0, 10, true));
    }

    public function testTheExtraFieldFilterHonoursPagination(): void
    {
        $this->fixtures();

        $this->get('city', 'paris');
        $this->assertSame(['b'], $this->search('Zq', 0, 1, 10));
        $this->assertSame(['a'], $this->search('Zq', 0, 0, 1));
    }

    public function testAValueWithQuotesCannotBreakOutOfTheFilter(): void
    {
        $this->fixtures();

        $this->get('city', "paris') OR 1=1 -- ");
        $this->assertSame([], $this->search('Zq'));
        $this->get('city', "x' OR '1'='1");
        $this->assertSame([], $this->search('Zq'));
    }
}
