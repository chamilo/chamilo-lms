<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\GenericizeLegacyRuleSourcesCommand;
use Chamilo\CoreBundle\Command\RepairGradebookStructureCommand;
use Chamilo\CoreBundle\Component\Gradebook\CourseCompletionRuleEvaluator;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use ReflectionClassConstant;
use ReflectionMethod;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rule documents stored as JSON in extra_field_values are inspected and rewritten by two maintenance commands;
 * rows that are not JSON, have no "source" or a blank one are left alone, and rewriting a document keeps the rest of it.
 */
final class RuleSourceJsonCommandsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const ITEM_TYPE = 998;

    private string $variable;

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function field(int $itemType, string $variable): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO extra_field (item_type, value_type, variable, visible_to_self, visible_to_others, changeable, filter, created_at, auto_remove) VALUES (?, 1, ?, 0, 0, 0, 0, '2020-01-01 00:00:00', 0)",
            [$itemType, $variable]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function value(int $field, int $item, string $json): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO extra_field_values (field_id, field_value, item_id, created_at, updated_at) VALUES (?, ?, ?, '2020-01-01 00:00:00', '2020-01-01 00:00:00')",
            [$field, $json, $item]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function call(object $command, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($command, $method))->invoke($command, ...$args);
    }

    public function testGenericizeListsCountsAndRewritesOnlyTheLegacySources(): void
    {
        self::bootKernel();
        $this->variable = 'qa_rule_'.getmypid();
        $field = $this->field(self::ITEM_TYPE, $this->variable);
        $first = $this->value($field, 1, '{"source":"cust_a","nested":{},"n":[1,2]}');
        $second = $this->value($field, 2, '{"source":"cust_a"}');
        $this->value($field, 3, '{"source":"cust_b"}');
        $this->value($field, 4, '{"source":"generic"}');
        $this->value($field, 5, 'not json');
        $this->value($field, 6, '{"source":"   "}');
        $this->value($field, 7, '{"other":1}');
        $other = $this->field(self::ITEM_TYPE, $this->variable.'_x');
        $this->value($other, 8, '{"source":"cust_z"}'); // another field: ignored
        $mapping = ['item_type' => self::ITEM_TYPE, 'variable' => $this->variable, 'generic_source' => 'generic', 'label' => 'x'];
        $command = new GenericizeLegacyRuleSourcesCommand($this->conn());

        $this->assertSame(['cust_a', 'cust_b'], $this->call($command, 'findNonGenericSources', $mapping));
        $this->assertSame(2, $this->call($command, 'countRows', $mapping, 'cust_a'));
        $this->assertSame(0, $this->call($command, 'countRows', $mapping, 'cust_z'));

        $this->assertSame(2, $this->call($command, 'updateRows', $mapping, 'cust_a'));

        $this->assertSame(['cust_b'], $this->call($command, 'findNonGenericSources', $mapping));
        $document = json_decode((string) $this->conn()->fetchOne('SELECT field_value FROM extra_field_values WHERE id = ?', [$first]));
        $this->assertSame('generic', $document->source);
        $this->assertInstanceOf(stdClass::class, $document->nested, 'The rest of the document is kept as it was');
        $this->assertSame([1, 2], $document->n);
        $this->assertSame('generic', json_decode((string) $this->conn()->fetchOne('SELECT field_value FROM extra_field_values WHERE id = ?', [$second]))->source);
        $this->assertNotSame('2020-01-01 00:00:00', $this->conn()->fetchOne('SELECT updated_at FROM extra_field_values WHERE id = ?', [$first]));
        $this->assertSame('not json', $this->conn()->fetchOne("SELECT field_value FROM extra_field_values WHERE item_id = 5 AND field_id = $field"));
        $this->assertSame('{"source":"cust_z"}', $this->conn()->fetchOne("SELECT field_value FROM extra_field_values WHERE field_id = $other"));
    }

    public function testRepairGradebookStructureLoadsOnlyTheRulesOfThePackagedSource(): void
    {
        self::bootKernel();
        $source = (new ReflectionClassConstant(RepairGradebookStructureCommand::class, 'SOURCE'))->getValue();
        $sha = (new ReflectionClassConstant(RepairGradebookStructureCommand::class, 'SOURCE_DATA_SHA256'))->getValue();
        $field = $this->field(ExtraField::COURSE_FIELD_TYPE, CourseCompletionRuleEvaluator::COURSE_RULE_FIELD_VARIABLE.'_qa');
        // The command reads the real rule field: use it (it may exist already) and tell our rows apart by course.
        $real = (int) $this->conn()->fetchOne('SELECT id FROM extra_field WHERE item_type = ? AND variable = ?', [ExtraField::COURSE_FIELD_TYPE, CourseCompletionRuleEvaluator::COURSE_RULE_FIELD_VARIABLE]);
        if (0 === $real) {
            $real = $this->field(ExtraField::COURSE_FIELD_TYPE, CourseCompletionRuleEvaluator::COURSE_RULE_FIELD_VARIABLE);
        }
        $this->conn()->executeStatement('DELETE FROM extra_field_values WHERE field_id = ?', [$real]);
        $this->value($real, 1, json_encode(['source' => $source]));
        $this->value($real, 2, json_encode(['legacy_source_sha256' => $sha, 'source' => 'other']));
        $this->value($real, 2, json_encode(['source' => 'other']));
        $this->value($real, 1, 'not json');
        $this->value($field, 1, json_encode(['source' => $source])); // another field: ignored
        $command = new RepairGradebookStructureCommand($this->conn());

        $rows = $this->call($command, 'loadRules', []);

        $this->assertSame([1, 2], array_map(static fn (array $row): int => (int) $row['course_id'], $rows));
        $this->assertSame([1], array_map(static fn (array $row): int => (int) $row['course_id'], $this->call($command, 'loadRules', [1])));
    }
}
