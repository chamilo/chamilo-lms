<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\AiDocumentRecommendationPayload as Payload;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AiDocumentRecommendationPayloadTest extends TestCase
{
    public function testLegacyReportsDoNotBecomeActions(): void
    {
        self::assertNull(Payload::decode('A legacy report with no JSON.'));
        self::assertNull(Payload::decode('{"recommendations":'));
        self::assertNull(Payload::decode('["Add an example"]'));
        self::assertSame(['analysis' => 'Report'], Payload::decode("```json\n{\"analysis\":\"Report\"}\n```"));
    }

    public function testRecommendationsMustBeBoundedNonemptyStrings(): void
    {
        self::assertSame(['Add an example', 'Explain cash flow'], Payload::recommendations([' Add an example ', 'Explain cash flow', 'Add an example']));
        self::assertSame([], Payload::recommendations(['Valid', ['invalid']]));
        self::assertSame([], Payload::recommendations([' ']));
        self::assertSame([], Payload::recommendations(array_fill(0, 9, 'Example')));
        self::assertSame([], Payload::recommendations([str_repeat('é', 1001)]));
        self::assertSame([str_repeat('é', 1000)], Payload::recommendations([str_repeat('é', 1000)]));
    }

    public function testCourseRecommendationsRequireExactKnownIds(): void
    {
        $snapshots = [10 => ['title' => 'A'], 11 => ['title' => 'B']];
        $response = [
            ['documentId' => 10, 'recommendations' => ['Improve A']],
            ['documentId' => 99, 'title' => 'B', 'recommendations' => ['Invalid ID']],
            ['documentId' => '11', 'recommendations' => ['String ID']],
            ['title' => 'B', 'recommendations' => ['Missing ID']],
        ];
        self::assertSame([10 => ['Improve A']], Payload::forCourse($response, $snapshots));
        $response[] = ['documentId' => 10, 'recommendations' => ['Ambiguous duplicate']];
        self::assertSame([], Payload::forCourse($response, $snapshots));
    }

    public function testSelectionCanOnlyUseStoredInstructions(): void
    {
        self::assertSame(['Second', 'First'], Payload::select(['First', 'Second'], ['1', '0', '1']));
        $this->expectException(InvalidArgumentException::class);
        Payload::select(['First'], ['99']);
    }

    public function testEmptySelectionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Payload::select(['First'], []);
    }

    public function testArbitraryInstructionCannotBeSubmittedAsAnIndex(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Payload::select(['First'], ['Replace everything']);
    }
}
