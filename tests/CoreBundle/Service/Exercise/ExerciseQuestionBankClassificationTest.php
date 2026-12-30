<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankClassification;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The question bank is classified through administrator-defined extra fields. The service must never let a teacher
 * write to a field that is not editable, filter on one that is not a filter, or store a select value that is not one
 * of the field's options — and a rejected payload must not have changed anything.
 */
final class ExerciseQuestionBankClassificationTest extends TestCase
{
    public function testGetFieldsKeepsOnlyUsableTypesThatCanFilterOrBeChanged(): void
    {
        $text = $this->field(1, ExtraField::FIELD_TYPE_TEXT, filter: true);
        $selectChangeable = $this->field(2, ExtraField::FIELD_TYPE_SELECT, changeable: true);
        $neither = $this->field(3, ExtraField::FIELD_TYPE_TEXT);
        $wrongType = $this->field(4, ExtraField::FIELD_TYPE_CHECKBOX, filter: true, changeable: true);
        $unsaved = $this->field(null, ExtraField::FIELD_TYPE_TEXT, filter: true);

        $service = new ExerciseQuestionBankClassification(
            $this->entityManager(fields: [$text, $selectChangeable, $neither, $wrongType, $unsaved])
        );

        $this->assertSame([1, 2], array_keys($service->getFields()));
    }

    public function testDefinitionsSkipEmptyOptionsAndFallBackOnValueForTheLabel(): void
    {
        $select = $this->field(7, ExtraField::FIELD_TYPE_SELECT, filter: true, changeable: true, options: [
            ['a', 'Option A'],
            ['b', ''],
            ['', 'Blank'],
        ]);
        $select->setDisplayText('');
        $select->setVariable('level');

        $definitions = (new ExerciseQuestionBankClassification($this->entityManager()))->getDefinitions([7 => $select]);

        $this->assertSame([[
            'id' => 7,
            'label' => 'level',
            'type' => ExtraField::FIELD_TYPE_SELECT,
            'filter' => true,
            'changeable' => true,
            'options' => [['value' => 'a', 'label' => 'Option A'], ['value' => 'b', 'label' => 'b']],
        ]], $definitions);
    }

    public function testGetFiltersReadsOnlyQuestionFieldParametersAndDropsEmptyOnes(): void
    {
        $fields = [3 => $this->field(3, ExtraField::FIELD_TYPE_TEXT, filter: true)];
        $service = new ExerciseQuestionBankClassification($this->entityManager());

        $request = new Request(['questionField_3' => 'algebra', 'page' => '2', 'q' => 'x']);
        $this->assertSame([3 => 'algebra'], $service->getFilters($request, $fields));
        $this->assertSame([], $service->getFilters(new Request(['questionField_3' => '']), $fields));
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidFilterProvider')]
    public function testGetFiltersRejectsInvalidInput(array $query): void
    {
        $fields = [
            3 => $this->field(3, ExtraField::FIELD_TYPE_TEXT, filter: true),
            4 => $this->field(4, ExtraField::FIELD_TYPE_TEXT, changeable: true),
        ];

        $this->expectException(BadRequestHttpException::class);

        (new ExerciseQuestionBankClassification($this->entityManager()))->getFilters(new Request($query), $fields);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'unknown field' => [['questionField_99' => 'x']];

        yield 'field that is not a filter' => [['questionField_4' => 'x']];

        yield 'non numeric id' => [['questionField_3abc' => 'x']];

        yield 'array value' => [['questionField_3' => ['x']]];

        yield 'value too long' => [['questionField_3' => str_repeat('a', 4001)]];
    }

    public function testGetValuesShortCircuitsWithoutIdsOrFields(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('createQueryBuilder');
        $service = new ExerciseQuestionBankClassification($entityManager);

        $this->assertSame([], $service->getValues([], [1 => $this->field(1, ExtraField::FIELD_TYPE_TEXT)]));
        $this->assertSame([], $service->getValues([5], []));
    }

    public function testSaveRejectsAnEmptyPayload(): void
    {
        $this->expectException(BadRequestHttpException::class);

        (new ExerciseQuestionBankClassification($this->entityManager(fields: [])))->save(10, []);
    }

    public function testSaveRejectsAFieldThatIsNotChangeableAndStoresNothing(): void
    {
        $changeable = $this->field(1, ExtraField::FIELD_TYPE_TEXT, filter: true, changeable: true);
        $locked = $this->field(2, ExtraField::FIELD_TYPE_TEXT, filter: true);
        $entityManager = $this->entityManager(fields: [$changeable, $locked], expectations: true);
        $entityManager->expects($this->never())->method('persist');

        try {
            // The valid entry comes first: it must not be written when a later one is refused.
            (new ExerciseQuestionBankClassification($entityManager))->save(10, [1 => 'fine', 2 => 'not allowed']);
            $this->fail('A non-changeable field must be refused.');
        } catch (BadRequestHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testSaveRejectsASelectValueThatIsNotAnOption(): void
    {
        $select = $this->field(1, ExtraField::FIELD_TYPE_SELECT, changeable: true, options: [['easy', 'Easy'], ['hard', 'Hard']]);
        $entityManager = $this->entityManager(fields: [$select], expectations: true);
        $entityManager->expects($this->never())->method('persist');

        $this->expectException(BadRequestHttpException::class);

        (new ExerciseQuestionBankClassification($entityManager))->save(10, [1 => 'medium']);
    }

    public function testSaveAcceptsAnOptionAndAClearedSelect(): void
    {
        $select = $this->field(1, ExtraField::FIELD_TYPE_SELECT, changeable: true, options: [['easy', 'Easy']]);
        $existing = (new ExtraFieldValues())->setItemId(10)->setField($select)->setFieldValue('easy');
        $entityManager = $this->entityManager(fields: [$select], values: [$existing]);

        (new ExerciseQuestionBankClassification($entityManager))->save(10, [1 => '']);

        $this->assertSame('', $existing->getFieldValue());
    }

    public function testSaveCreatesAMissingValueButNotAnEmptyOne(): void
    {
        $text = $this->field(1, ExtraField::FIELD_TYPE_TEXT, changeable: true);
        $other = $this->field(2, ExtraField::FIELD_TYPE_TEXT, changeable: true);
        $persisted = [];
        $entityManager = $this->entityManager(fields: [$text, $other], expectations: true);
        $entityManager->expects($this->once())->method('persist')->willReturnCallback(static function (object $row) use (&$persisted): void {
            $persisted[] = $row;
        });

        (new ExerciseQuestionBankClassification($entityManager))->save(10, [1 => 'topic', 2 => '']);

        $this->assertCount(1, $persisted);
        $this->assertSame(10, $persisted[0]->getItemId());
        $this->assertSame('topic', $persisted[0]->getFieldValue());
        $this->assertSame($text, $persisted[0]->getField());
    }

    public function testSaveUpdatesEveryDuplicateRowInsteadOfDeletingHistory(): void
    {
        $text = $this->field(1, ExtraField::FIELD_TYPE_TEXT, changeable: true);
        $first = (new ExtraFieldValues())->setItemId(10)->setField($text)->setFieldValue('old');
        $second = (new ExtraFieldValues())->setItemId(10)->setField($text)->setFieldValue('older');
        $entityManager = $this->entityManager(fields: [$text], values: [$first, $second], expectations: true);
        $entityManager->expects($this->never())->method('remove');
        $entityManager->expects($this->never())->method('persist');

        (new ExerciseQuestionBankClassification($entityManager))->save(10, [1 => 'new']);

        $this->assertSame('new', $first->getFieldValue());
        $this->assertSame('new', $second->getFieldValue());
    }

    /**
     * @param list<array{string, string}> $options value + display text
     */
    private function field(
        ?int $id,
        int $type,
        bool $filter = false,
        bool $changeable = false,
        array $options = [],
    ): ExtraField {
        $field = new ExtraField();
        $field->setValueType($type)->setFilter($filter)->setChangeable($changeable)->setVariable('field'.$id);
        $field->setDisplayText('Field '.$id);
        $field->setOptions(new ArrayCollection(array_map(
            static fn (array $option): ExtraFieldOptions => (new ExtraFieldOptions())
                ->setField($field)
                ->setValue($option[0])
                ->setDisplayText($option[1]),
            $options
        )));
        (new ReflectionProperty(ExtraField::class, 'id'))->setValue($field, $id);

        return $field;
    }

    /**
     * @param list<ExtraField>       $fields
     * @param list<ExtraFieldValues> $values
     */
    private function entityManager(array $fields = [], array $values = [], bool $expectations = false): EntityManagerInterface
    {
        $fieldRepository = $this->createStub(EntityRepository::class);
        $fieldRepository->method('findBy')->willReturn($fields);
        $valueRepository = $this->createStub(EntityRepository::class);
        $valueRepository->method('findBy')->willReturn($values);

        $entityManager = $expectations
            ? $this->createMock(EntityManagerInterface::class)
            : $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => ExtraFieldValues::class === $class ? $valueRepository : $fieldRepository
        );

        return $entityManager;
    }
}
