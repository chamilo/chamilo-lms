<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AdminGradebookRulesTest extends TestCase
{
    private const FORM = ['id' => null, 'courseId' => 7, 'title' => ' Test ', 'weight' => '12.5', 'depends' => [8, 9], 'minimum' => 3, 'required' => 2];

    public function testMinimumCanIncludeOtherCourses(): void
    {
        $data = AdminGradebookRules::validate(self::FORM);
        self::assertSame('Test', $data['title']);
        self::assertSame(12.5, $data['weight']);
        self::assertSame(3, $data['minimum']);
    }

    public function testClearingDependenciesAlsoClearsZeroThresholds(): void
    {
        $data = AdminGradebookRules::validate(['id' => 2, 'depends' => [], 'required' => 0, 'minimum' => null] + self::FORM);
        self::assertSame([], $data['depends']);
        self::assertNull($data['required']);
        self::assertNull($data['minimum']);
    }

    #[DataProvider('invalidForms')]
    public function testInvalidFormsAreRejected(array $changes): void
    {
        $this->expectException(BadRequestHttpException::class);
        AdminGradebookRules::validate($changes + self::FORM);
    }

    public static function invalidForms(): iterable
    {
        yield 'invalid id cannot create a new gradebook' => [['id' => 0]];

        yield 'course required' => [['courseId' => null]];

        yield 'empty title' => [['title' => ' ']];

        yield 'infinite weight' => [['weight' => '1e500']];

        yield 'negative weight' => [['weight' => -1]];

        yield 'duplicate dependencies' => [['depends' => [2, 2]]];

        yield 'invalid course identifier' => [['depends' => [2, '3x']]];

        yield 'impossible dependency threshold' => [['required' => 3]];

        yield 'negative threshold' => [['minimum' => -1]];
    }

    public function testOldCourseIdsAreReadWithoutDoubleCounting(): void
    {
        self::assertSame([], AdminGradebookRules::dependencies(null));
        self::assertSame([8, 9], AdminGradebookRules::dependencies(serialize([8, '9', 8])));
    }

    public function testMalformedDataCannotBeSilentlyOverwritten(): void
    {
        $this->expectException(ConflictHttpException::class);
        AdminGradebookRules::dependencies(serialize([[8], 9]));
    }

    public function testBothThresholdsAreRequiredIndependentlyOfPoints(): void
    {
        $inside = [7 => true, 8 => false];
        $outside = [9 => true, 10 => false];
        self::assertFalse(AdminGradebookRules::progress($inside, $outside, [], 2, 2)['passed']);
        self::assertFalse(AdminGradebookRules::progress($inside, $outside, [], 3, 1)['passed']);
        $row = AdminGradebookRules::progress($inside, $outside, [7], 2, 1);
        self::assertTrue($row['passed']);
        self::assertSame(1, $row['outsidePassed']);
        self::assertSame(2, $row['outsideTotal']);
        self::assertSame(10, $row['mandatoryPoints']);
        self::assertSame(10, $row['otherPoints']);
    }

    public function testProgressIsCappedInBothGroups(): void
    {
        $row = AdminGradebookRules::progress([1 => true], array_fill(2, 12, true), [1, 2, 3], 0, 0);
        self::assertSame(20, $row['mandatoryPoints']);
        self::assertSame(80, $row['otherPoints']);
    }
}
