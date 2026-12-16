<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Service\StudentSuccess\LearnerCoachResultNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class LearnerCoachResultNormalizerTest extends TestCase
{
    public function testRemovesUnsafeItemsAndAllUnverifiedReferences(): void
    {
        $result = LearnerCoachResultNormalizer::normalize([
            'summary' => '<b>Keep practising.</b>',
            'strengths' => ['You have started studying.', 'Email name@example.com', 'You outrank other students.', 'Estás por encima de tus compañeros.', 'La moyenne de la classe est basse.'],
            'topicsToReinforce' => [['topic' => 'Study habits', 'why' => 'Build a routine.', 'priority' => 'medium', 'resourceRefs' => ['R99']]],
            'nextSteps' => [['action' => 'Review one activity.', 'url' => 'https://example.com'], ['action' => 'Go to https://example.com']],
            'studyTips' => [['tip' => 'Recall what you learned.', 'sourceIds' => ['UNKNOWN']]],
            'encouragement' => 'Keep going!',
            '_provider' => 'internal',
        ], false);
        self::assertSame('Keep practising.', $result['summary']);
        self::assertSame(['You have started studying.'], $result['strengths']);
        self::assertSame([['topic' => 'Study habits', 'why' => 'Build a routine.', 'priority' => 'medium']], $result['topicsToReinforce']);
        self::assertSame([['action' => 'Review one activity.']], $result['nextSteps']);
        self::assertSame([['tip' => 'Recall what you learned.']], $result['studyTips']);
        self::assertArrayNotHasKey('_provider', $result);
    }

    public function testYoungLearnerLimits(): void
    {
        $result = LearnerCoachResultNormalizer::normalize([
            'summary' => str_repeat('á', 700),
            'strengths' => array_fill(0, 8, 'Keep practising.'),
        ], true);
        self::assertSame(str_repeat('á', 500), $result['summary']);
        self::assertCount(3, $result['strengths']);
    }

    #[DataProvider('unsafeSummaries')]
    public function testUnsafeSummaryFails(string $summary): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('unsafe_or_empty_output');
        LearnerCoachResultNormalizer::normalize(['summary' => $summary, 'strengths' => ['Keep practising.']], false);
    }

    public static function unsafeSummaries(): iterable
    {
        yield ['<script>alert(1)</script>'];

        yield ['&lt;a href="https://example.com"&gt;Click&lt;/a&gt;'];

        yield ['Call +51 999 123 456'];

        yield ['Your email is [redacted].'];

        yield ['You are better than your classmates.'];

        yield ['La respuesta correcta es A.'];

        yield [''];
    }

    public function testNoUsableRecommendationsFails(): void
    {
        $this->expectException(UnexpectedValueException::class);
        LearnerCoachResultNormalizer::normalize(['summary' => 'Keep practising.', 'nextSteps' => [['action' => 'https://example.com']]], false);
    }
}
