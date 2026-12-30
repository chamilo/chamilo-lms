<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use ExtraField;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * ExtraFieldFilterApplier must select the same items as the SQL fragments of ExtraField::parseConditions() (joins +
 * where built with get_where_clause(), the way getExtraFieldRules() and the callers build them), for the three item
 * types that have extra fields on a list (session, course, user). The old fragments are EXECUTED, not compared as text.
 *
 * Quirks of the old code that the applier reproduces on purpose are pinned here with a comment.
 */
class ExtraFieldFilterApplierTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const TYPES = [
        'session' => ['table' => 'session', 'itemType' => 3],
        'course' => ['table' => 'course', 'itemType' => 2],
        'user' => ['table' => '`user`', 'itemType' => 1],
    ];

    private int $seq = 0;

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
    }

    #[DataProvider('itemTypes')]
    public function testEveryOperatorOnATextFieldSelectsTheSameItemsAsParseConditions(string $type): void
    {
        $this->fixtures($type);

        foreach (['eq', 'ne', 'lt', 'le', 'gt', 'ge', 'bw', 'bn', 'in', 'ni', 'ew', 'en', 'cn', 'nc'] as $op) {
            foreach (['red', '1', '10', 'ed', ''] as $value) {
                $this->assertSame(
                    $this->old($type, [['text', $op, $value]]),
                    $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, $op, [$value])]),
                    "text $op '$value'"
                );
            }
        }

        $this->assertSame([$this->i[0], $this->i[1]], $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red'])]));
        $this->assertSame([$this->i[0]], $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'eq', ['red'])]));
        $this->assertSame([$this->i[0], $this->i[1]], $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'bn', ['1'])]), 'Items 3 and 4 start with 1; items without a value are dropped by the INNER JOIN');
    }

    #[DataProvider('itemTypes')]
    public function testSeveralValuesKeepTheSubstringSemanticsAndTheLikeOnTheLaterOnes(string $type): void
    {
        $this->fixtures($type);

        foreach (['cn', 'nc', 'in', 'ni'] as $op) {
            foreach ([['red', 'blue'], ['red ', ' blue'], ['1', 'zzz'], ['dark red', 'blue']] as $values) {
                $this->assertSame(
                    $this->old($type, [['text', $op, $values]]),
                    $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, $op, $values)]),
                    "text $op ".json_encode($values)
                );
            }
        }

        // Decision of 2026-12-02: the LIKE '%1%' substring match stays ("1" matches "10" and "1")
        $this->assertSame(
            [$this->i[2], $this->i[3]],
            $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['1', 'zzz'])])
        );
        // The "not" operators: only the first clause is NOT LIKE, the following ones are LIKE (get_where_clause())
        $nc = $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'nc', ['red', 'blue'])]);
        $this->assertSame($this->old($type, [['text', 'nc', ['red', 'blue']]]), $nc);
        $this->assertContains($this->i[0], $nc, 'nc with several values still returns the items that contain "red": the later clauses are "OR LIKE"');
    }

    #[DataProvider('itemTypes')]
    public function testSelectAndDoubleSelectAreComparedThroughTheOptionsTable(string $type): void
    {
        $this->fixtures($type);

        foreach (['eq', 'ne', 'bw', 'bn', 'ew', 'en', 'cn', 'nc', 'gt', 'le'] as $op) {
            foreach (['o1', 'o', '1', 'zz'] as $value) {
                $this->assertSame(
                    $this->old($type, [['select', $op, $value]]),
                    $this->join($type, [new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, $op, [$value])]),
                    "select $op '$value'"
                );
            }
            foreach (['a::x', 'a::', 'b', '::z'] as $value) {
                $this->assertSame(
                    $this->old($type, [['double', $op, $value]]),
                    $this->join($type, [new ExtraFieldFilter($this->f['double'], ExtraFieldFilter::OPTION, $op, [$value])]),
                    "double $op '$value'"
                );
            }
        }
        $this->assertSame([$this->i[0], $this->i[2]], $this->join($type, [new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'eq', ['o1'])]));
        $this->assertSame([$this->i[0]], $this->join($type, [new ExtraFieldFilter($this->f['double'], ExtraFieldFilter::OPTION, 'eq', ['a::x'])]));
        $this->assertSame(
            $this->old($type, [['select', 'cn', ['o1', 'o2']]]),
            $this->join($type, [new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'cn', ['o1', 'o2'])])
        );
        // A stored value that is not an option of the field is invisible to a select rule (the join on the options table)
        $this->assertNotContains($this->i[3], $this->join($type, [new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'ne', ['o1'])]));
    }

    #[DataProvider('itemTypes')]
    public function testTagsAreMatchedWithOrAndSubstringLike(string $type): void
    {
        $this->fixtures($type);

        foreach ([['js'], ['ph'], ['js', 'java'], ['zzz'], ['php', 'zzz'], ['a'], ['']] as $tags) {
            $this->assertSame(
                $this->oldTags($type, $tags),
                $this->join($type, [new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', $tags)]),
                'tags '.json_encode($tags)
            );
        }
        // Decision of 2026-12-02: OR across tags
        $this->assertSame([$this->i[0], $this->i[3]], $this->join($type, [new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js', 'java'])]));
        $this->assertSame([$this->i[0], $this->i[1]], $this->join($type, [new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['ph'])]));
        // The tags of another field are not looked at (item 3 has "js" on the other tag field only)
        $this->assertNotContains($this->i[2], $this->join($type, [new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js'])]));
        $this->assertSame([$this->i[2]], $this->join($type, [new ExtraFieldFilter($this->f['tag2'], ExtraFieldFilter::TAG, 'cn', ['js'])]));
        $this->assertSame([], $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::TAG, 'cn', ['js'])]));
    }

    #[DataProvider('itemTypes')]
    public function testSeveralRulesAreAndedAsParseConditionsDoes(string $type): void
    {
        $this->fixtures($type);

        $new = $this->join($type, [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'eq', ['o1']),
        ]);
        $this->assertSame($this->old($type, [['text', 'cn', 'red'], ['select', 'eq', 'o1']]), $new);
        $this->assertSame([$this->i[0]], $new);

        $new = $this->join($type, [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'eq', ['o1']),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js']),
        ]);
        $this->assertSame($this->oldWithTags($type, [['text', 'cn', 'red'], ['select', 'eq', 'o1']], ['js']), $new);

        // Two rules on different fields of the same item type, one of them a tag
        $new = $this->join($type, [
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['php']),
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['dark']),
        ]);
        $this->assertSame($this->oldWithTags($type, [['text', 'cn', 'dark']], ['php']), $new);
        $this->assertSame([$this->i[1]], $new);
    }

    #[DataProvider('itemTypes')]
    public function testOrBetweenRulesKeepsTheInnerJoinOnEveryRule(string $type): void
    {
        $this->fixtures($type);

        $filters = [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'eq', ['red']),
            new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'eq', ['o2']),
        ];
        $new = $this->join($type, $filters, 'OR');
        $this->assertSame($this->old($type, [['text', 'eq', 'red'], ['select', 'eq', 'o2']], 'OR'), $new);
        // Item 1 matches the text rule only, item 2 the select rule only; item 4 has no select option: the INNER JOIN on
        // the options drops it even if a text rule would match it. The join is on the item only (no field in the ON), so
        // the old SQL is reproduced: an item needs value rows, whichever the field.
        $this->assertSame([$this->i[0], $this->i[1]], $new);
    }

    #[DataProvider('itemTypes')]
    public function testPredicateGivesTheSameItemsAsTheJoinForOneRule(string $type): void
    {
        $this->fixtures($type);

        $cases = [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['1', 'zzz']),
            new ExtraFieldFilter($this->f['select'], ExtraFieldFilter::OPTION, 'ne', ['o1']),
            new ExtraFieldFilter($this->f['double'], ExtraFieldFilter::OPTION, 'bw', ['a']),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js', 'java']),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['js']),
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::ANY),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::ANY),
        ];
        foreach ($cases as $index => $filter) {
            $qb = $this->qb($type);
            $qb->andWhere(ExtraFieldFilterApplier::predicate($qb, $filter, 's.id', 'p'));
            $byPredicate = $this->ids($qb);
            if (ExtraFieldFilter::ANY === $filter->kind && $filter->fieldId === $this->f['tag']) {
                $this->assertSame([], $byPredicate, 'ANY looks at extra_field_values only, a tag field has none');

                continue;
            }
            $this->assertSame($this->join($type, [$filter]), $byPredicate, 'case '.$index);
        }
    }

    #[DataProvider('itemTypes')]
    public function testAnyAsksForAValueOfTheFieldOnly(string $type): void
    {
        $this->fixtures($type);

        $this->assertSame([$this->i[0], $this->i[1], $this->i[2], $this->i[3]], $this->join($type, [new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::ANY)]));
        $this->assertSame([$this->i[0], $this->i[1]], $this->join($type, [new ExtraFieldFilter($this->f['double'], ExtraFieldFilter::ANY)]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function itemTypes(): iterable
    {
        foreach (array_keys(self::TYPES) as $type) {
            yield $type => [$type];
        }
    }

    public function testTheSameFieldTwiceGivesTheSameItemsAsParseConditions(): void
    {
        $this->fixtures('session');

        // parseConditions() rewrites both rules onto the first join (str_replace replaces every occurrence of the field
        // name), the applier gives each rule its own join. An item has one value row per field, so the items agree.
        $filters = [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['red']),
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ['blue']),
        ];
        $this->assertSame($this->old('session', [['text', 'cn', 'red'], ['text', 'cn', 'blue']]), $this->join('session', $filters));
        $this->assertSame([$this->i[1]], $this->join('session', $filters));
    }

    public function testOneFieldNameThatContainsAnotherIsCorruptedByTheOldStrReplace(): void
    {
        $this->fixtures('session');

        // Quirk of the old code, NOT reproduced: str_replace of "extra_textsession" also rewrites the start of
        // "extra_textsession2" (it becomes "fv1.field_id = X AND fv1.field_value2"). The applier binds each field by its
        // id and has no such problem. Pinned here as the new behaviour.
        $new = $this->join('session', [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'eq', ['red']),
            new ExtraFieldFilter($this->f['text2'], ExtraFieldFilter::VALUE, 'eq', ['two']),
        ]);
        $this->assertSame([$this->i[0]], $new);

        try {
            $this->old('session', [['text', 'eq', 'red'], ['text2', 'eq', 'two']]);
            $this->fail('The old SQL is expected to fail: "fv1.field_value2" does not exist');
        } catch (InvalidFieldNameException $e) {
            // MySQL names the table in the message, SQL Server and Oracle only the column.
            $this->assertStringContainsString('field_value2', strtolower($e->getMessage()));
        }
    }

    public function testJoinParametersAreBoundAndValuesNeverReachTheSql(): void
    {
        $this->fixtures('session');
        $qb = $this->qb('session');
        ExtraFieldFilterApplier::applyJoins($qb, 's', [
            new ExtraFieldFilter($this->f['text'], ExtraFieldFilter::VALUE, 'cn', ["x' OR 1=1 -- "]),
            new ExtraFieldFilter($this->f['tag'], ExtraFieldFilter::TAG, 'cn', ['"; DROP TABLE tag; --']),
        ]);
        $sql = $qb->getSQL();
        $this->assertStringNotContainsString('DROP', $sql);
        $this->assertStringNotContainsString('1=1', $sql);
        $this->assertSame([], $this->ids($qb));
    }

    public function testNoFilterAddsNothingAndAnUnknownGroupOperatorIsRejected(): void
    {
        $qb = $this->qb('session');
        $sql = $qb->getSQL();
        ExtraFieldFilterApplier::applyJoins($qb, 's', []);
        $this->assertSame($sql, $qb->getSQL());

        $this->expectException(InvalidArgumentException::class);
        ExtraFieldFilterApplier::applyJoins($qb, 's', [new ExtraFieldFilter(1, ExtraFieldFilter::ANY)], 'XOR');
    }

    // ---------------------------------------------------------------------------------------------------------

    /**
     * @var array<string, int>
     */
    private array $f = [];

    /**
     * @var list<int>
     */
    private array $i = [];

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function qb(string $type)
    {
        return $this->conn()->createQueryBuilder()->select('DISTINCT s.id')->from(self::TYPES[$type]['table'], 's')->orderBy('s.id');
    }

    /**
     * @param mixed $qb
     *
     * @return list<int>
     */
    private function ids($qb): array
    {
        return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * @param list<ExtraFieldFilter> $filters
     *
     * @return list<int>
     */
    private function join(string $type, array $filters, string $group = 'AND'): array
    {
        $qb = $this->qb($type);
        ExtraFieldFilterApplier::applyJoins($qb, 's', $filters, $group);

        // only the items of this test (the database may hold others)
        return array_values(array_intersect($this->ids($qb), $this->i));
    }

    /**
     * The old SQL, as getExtraFieldRules() + parseConditions() build it. $rules: [fieldKey, operator, value|list].
     *
     * @return list<int>
     */
    private function old(string $type, array $rules, string $group = 'AND'): array
    {
        return $this->runOld($type, $rules, [], $group);
    }

    private function oldTags(string $type, array $tags): array
    {
        return $this->runOld($type, [], $tags, 'AND');
    }

    private function oldWithTags(string $type, array $rules, array $tags): array
    {
        return $this->runOld($type, $rules, $tags, 'AND');
    }

    private function runOld(string $type, array $rules, array $tags, string $group): array
    {
        $extraField = new ExtraField($type);
        $extra = [];
        $conditions = [];
        foreach ($rules as [$key, $op, $value]) {
            $name = Database::escapeField('extra_'.$this->variable($key, $type));
            $conditions[] = ' ( '.$extraField->get_where_clause($name, $op, $value, 'OR').' ) ';
            $extra[] = ['field' => $name, 'id' => $this->f[$key], 'data' => $value];
        }
        if ([] !== $tags) {
            $extra[] = ['field' => Database::escapeField('extra_tag'.$type), 'id' => $this->f['tag'], 'data' => $tags];
        }
        $where = [] === $conditions ? '' : ' ( '.implode(' '.$group.' ', $conditions).' ) ';
        $parsed = $extraField->parseConditions(['where' => $where, 'extra' => $extra], 's');

        $table = self::TYPES[$type]['table'];
        $sql = 'SELECT DISTINCT s.id FROM '.$table.' s '.$parsed['inject_joins'].' WHERE 1 = 1 '.$parsed['where'].' ORDER BY s.id';
        $ids = array_map('intval', $this->conn()->executeQuery($sql)->fetchFirstColumn());

        return array_values(array_intersect($ids, $this->i));
    }

    private function fixtures(string $type): void
    {
        $this->seq++;
        $itemType = self::TYPES[$type]['itemType'];
        $this->i = [];
        for ($n = 1; $n <= 4; $n++) {
            $this->i[] = $this->item($type, $n);
        }
        $names = ['text' => 1, 'text2' => 1, 'select' => 4, 'double' => 8, 'tag' => 10, 'tag2' => 10];
        foreach ($names as $key => $valueType) {
            // the variable is what getExtraFieldRules() puts after "extra_"
            $this->f[$key] = $this->field($this->variable($key, $type), $valueType, $itemType);
        }
        [$a, $b, $c, $d] = $this->i;

        foreach ([[$a, 'red'], [$b, 'dark red;blue'], [$c, '10'], [$d, '1']] as [$id, $v]) {
            $this->value($this->f['text'], $id, $v);
        }
        $this->value($this->f['text2'], $a, 'two');

        foreach (['o1', 'o2', 'o3'] as $o) {
            $this->option($this->f['select'], $o);
        }
        $this->value($this->f['select'], $a, 'o1');
        $this->value($this->f['select'], $b, 'o2');
        $this->value($this->f['select'], $c, 'o1');
        $this->value($this->f['select'], $d, 'not-an-option');

        foreach (['a', 'a::x', 'a::y', 'b::z'] as $o) {
            $this->option($this->f['double'], $o);
        }
        $this->value($this->f['double'], $a, 'a::x');
        $this->value($this->f['double'], $b, 'b::z');

        $this->tag($this->f['tag'], $a, 'js');
        $this->tag($this->f['tag'], $a, 'php');
        $this->tag($this->f['tag'], $b, 'php');
        $this->tag($this->f['tag'], $d, 'java');
        // the same tag name on another field of the item c: a rule on the first tag field must not see it
        $this->tag($this->f['tag2'], $c, 'js');
    }

    /**
     * "text2" is named so that its variable contains the one of "text" (the str_replace quirk of parseConditions).
     */
    private function variable(string $key, string $type): string
    {
        return 'text2' === $key ? 'text'.$type.'2' : $key.$type;
    }

    private function item(string $type, int $n): int
    {
        $name = 'efa_'.getmypid().'_'.$this->seq.'_'.$n;
        if ('session' === $type) {
            $this->conn()->executeStatement(
                'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position, description)
                 VALUES (?, 0, 0, 0, 1, 0, 0, \'\')',
                [$name]
            );
        } elseif ('course' === $type) {
            $this->conn()->executeStatement(
                'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
                 VALUES (?, ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
                [$this->conn()->fetchOne('SELECT MIN(id) FROM language') ?: null, $name, strtoupper($name), strtoupper($name), strtoupper($name)]
            );
        } else {
            $this->conn()->executeStatement(
                'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                    password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                    mfa_enabled, created_at, updated_at, official_code)
                 VALUES (?, ?, ?, ?, \'F\', \'L\', \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', 5, 1,
                    UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
                [$name, $name, $name.'@example.com', $name.'@example.com']
            );
        }

        return (int) $this->conn()->lastInsertId();
    }

    private function field(string $variable, int $valueType, int $itemType): int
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

    private function option(int $fieldId, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order) VALUES (?, ?, ?, 0)',
            [$fieldId, $value, $value]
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
}
