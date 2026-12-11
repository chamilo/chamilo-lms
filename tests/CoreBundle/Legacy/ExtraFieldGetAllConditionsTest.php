<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Persisters\Exception\UnrecognizedField;
use ExtraField;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Pins every shape of the $options argument that the callers of ExtraField::get_all() pass (the
 * Database::parse_conditions() "where" format without the 'where' key), and the optional second argument, which
 * only orders the options attached to each field, never the fields (those are always ordered by field_order).
 *
 * Callers: AnnouncementManager, document.lib, ScheduledAnnouncementHelper, question_pool, user.php, CourseUserManager
 * (scalar and array values), CatalogueController (connector-prefixed keys and a variadic IN), sessionmanager
 * getFilteredExtraFields (variadic IN), Bbb and load_search (a string value).
 */
class ExtraFieldGetAllConditionsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const USER = 1;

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

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function field(string $variable, int $order, int $filter, int $visibleToSelf, int $valueType = 1, int $itemType = self::USER): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self,
                visible_to_others, changeable, filter, created_at, auto_remove)
             VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, \'2020-01-01 00:00:00\', 0)',
            [$itemType, $valueType, 'xg_'.$variable, 'T '.$variable, $order, $visibleToSelf, $filter]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function option(int $fieldId, string $value, string $text, int $order, int $priority): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO extra_field_options (field_id, option_value, display_text, option_order, priority) VALUES (?, ?, ?, ?, ?)',
            [$fieldId, $value, $text, $order, $priority]
        );
    }

    /**
     * @return list<string>
     */
    private function vars(array $fields): array
    {
        $mine = array_filter($fields, static fn ($f) => str_starts_with((string) $f['variable'], 'xg_'));

        return array_map(static fn ($f) => substr((string) $f['variable'], 3), array_values($mine));
    }

    private function fixtures(): void
    {
        $this->field('a', 10, 1, 1);
        $this->field('b', 20, 1, 0);
        $this->field('c', 30, 0, 1);
        $this->field('d', 40, 0, 0);
        $this->field('other_type', 5, 1, 1, 1, 2);
    }

    public function testScalarValueAndTypeScope(): void
    {
        $this->fixtures();

        $this->assertSame(['a', 'b'], $this->vars((new ExtraField('user'))->get_all(['filter = ?' => 1])));
        $this->assertSame(['a', 'c'], $this->vars((new ExtraField('user'))->get_all(['visible_to_self = ?' => 1])));
        $this->assertSame(['other_type'], $this->vars((new ExtraField('course'))->get_all(['filter = ?' => 1])));
    }

    public function testTwoTermsInOneKeyWithAValueList(): void
    {
        $this->fixtures();

        $this->assertSame(['a'], $this->vars((new ExtraField('user'))->get_all(['filter = ? AND visible_to_self = ?' => [1, 1]])));
        $this->assertSame(['b'], $this->vars((new ExtraField('user'))->get_all(['visible_to_self = ? AND filter = ?' => [0, 1]])));
        $this->assertSame(['c'], $this->vars((new ExtraField('user'))->get_all(['visible_to_self = ? AND filter = ?' => [1, 0]])));
    }

    public function testSeveralKeysWithALeadingConnectorAreAnded(): void
    {
        $this->fixtures();

        $this->assertSame(['a'], $this->vars((new ExtraField('user'))->get_all(['filter = ?' => 1, 'AND visible_to_self = ?' => 1])));
        $this->assertSame(['a'], $this->vars((new ExtraField('user'))->get_all(['filter = ?' => 1, ' AND visible_to_self = ?' => 1])));
    }

    public function testVariadicInPlaceholdersTakeOneValueEach(): void
    {
        $this->fixtures();
        $allowed = ['xg_a', 'xg_b', 'xg_d'];
        $conditions = [
            'filter = ?' => 1,
            ' AND visible_to_self = ?' => 1,
            ' AND variable IN (?'.str_repeat(', ?', \count($allowed) - 1).')' => $allowed,
        ];

        $this->assertSame(['a'], $this->vars((new ExtraField('user'))->get_all($conditions, 'option_order')));
        $this->assertSame(
            ['a', 'b', 'd'],
            $this->vars((new ExtraField('user'))->get_all(['variable IN ( ?, ?, ? ) ' => $allowed]))
        );
    }

    public function testInWithASingleValueInAnArray(): void
    {
        $this->fixtures();

        $this->assertSame(['b'], $this->vars((new ExtraField('user'))->get_all(['variable IN ( ? ) ' => ['xg_b']])));
    }

    public function testStringValueAndValueWithQuotesIsJustData(): void
    {
        $this->fixtures();

        $this->assertSame(['c'], $this->vars((new ExtraField('user'))->get_all(['variable = ?' => 'xg_c'])));
        $this->assertSame([], $this->vars((new ExtraField('user'))->get_all(['variable = ?' => "xg_c' OR '1'='1"])));
    }

    public function testAVariableWithAQuoteIsMatchedAsPlainData(): void
    {
        $this->field("q'uote", 10, 0, 1);

        $this->assertSame(["q'uote"], $this->vars((new ExtraField('user'))->get_all(['variable IN (?, ?)' => ["xg_q'uote", 'xg_none']])));
    }

    public function testNoMatchGivesAnEmptyArray(): void
    {
        $this->fixtures();

        $this->assertSame([], (new ExtraField('user'))->get_all(['variable = ?' => 'xg_does_not_exist']));
    }

    public function testFieldsAreAlwaysOrderedByFieldOrderWhateverTheOptionsOrderArgument(): void
    {
        $this->field('z', 30, 0, 1);
        $this->field('y', 20, 0, 1);
        $this->field('x', 10, 0, 1);

        foreach ([null, 'option_order', 'display_text', 'id', 'priority', 'not_a_known_order'] as $order) {
            $this->assertSame(
                ['x', 'y', 'z'],
                $this->vars(null === $order ? (new ExtraField('user'))->get_all() : (new ExtraField('user'))->get_all([], $order)),
                'Order argument '.var_export($order, true)
            );
        }
    }

    public function testSecondArgumentOrdersTheOptionsOfEachField(): void
    {
        $id = $this->field('sel', 10, 0, 1, ExtraField::FIELD_TYPE_SELECT);
        $this->option($id, 'b', 'Alpha', 2, 3);
        $this->option($id, 'a', 'Charlie', 3, 1);
        $this->option($id, 'c', 'Bravo', 1, 2);

        $values = static function (?string $order) {
            $rows = null === $order ? (new ExtraField('user'))->get_all(['variable = ?' => 'xg_sel']) : (new ExtraField('user'))->get_all(['variable = ?' => 'xg_sel'], $order);

            return array_column($rows[0]['options'], 'option_value');
        };

        $this->assertSame(['b', 'a', 'c'], $values(null), 'No order: insertion (id) order.');
        $this->assertSame(['b', 'a', 'c'], $values('id'));
        $this->assertSame(['c', 'b', 'a'], $values('option_order'));
        $this->assertSame(['b', 'c', 'a'], $values('display_text'));
        $this->assertSame(['a', 'c', 'b'], $values('priority'));
        $this->assertSame(['b', 'a', 'c'], $values('unknown_order'), 'An unknown order name is ignored.');
    }

    public function testOptionValueOrderIsAKnownCrashBecauseTheEntityPropertyIsNamedValue(): void
    {
        $id = $this->field('crash', 10, 0, 1, ExtraField::FIELD_TYPE_SELECT);
        $this->option($id, 'a', 'A', 1, 1);

        // PINNED QUIRK: get_field_options_by_fields() maps 'option_value' to a property that does not exist.
        $this->expectException(UnrecognizedField::class);

        (new ExtraField('user'))->get_all(['variable = ?' => 'xg_crash'], 'option_value');
    }

    public function testFieldRowKeepsItsColumnsAndTheOptionsKey(): void
    {
        $this->field('row', 10, 1, 1);
        $row = (new ExtraField('user'))->get_all(['variable = ?' => 'xg_row'])[0];

        foreach (['id', 'value_type', 'variable', 'display_text', 'field_order', 'visible_to_self', 'filter', 'item_type', 'options'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertFalse($row['options']);
    }

    public function testUnsupportedConditionsAreRejectedInsteadOfBeingPassedAsSql(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ExtraField('user'))->get_all(['1 = 1; DROP TABLE extra_field -- ' => 1]);
    }

    public function testColumnsOutsideTheTableAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ExtraField('user'))->get_all(['password = ?' => 'x']);
    }
}
