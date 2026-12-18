<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Entity\AiDocumentRecommendation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CDocument;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AiDocumentRecommendationTest extends TestCase
{
    public function testApprovalAndRestoreRetainBothVersions(): void
    {
        $record = $this->record();
        self::assertSame('recommended', $record->getStatus());
        self::assertNull($record->getAppliedAt());
        $record->setPreview('<p>Original</p>', '<p>Improved</p>', ['Add details']);
        self::assertSame('preview', $record->getStatus());
        $record->markApplied();
        self::assertSame('applied', $record->getStatus());
        $record->markRestored();
        self::assertSame('restored', $record->getStatus());
        self::assertSame('<p>Original</p>', $record->getOriginalHtml());
        self::assertSame('<p>Improved</p>', $record->getProposedHtml());
        self::assertNotNull($record->getAppliedAt());
        self::assertNotNull($record->getRestoredAt());
    }

    public function testStaleSourceCannotBecomePreview(): void
    {
        $this->expectException(LogicException::class);
        $this->record()->setPreview('<p>Changed</p>', '<p>Improved</p>', ['Add details']);
    }

    public function testUnreviewedRecommendationCannotBeApplied(): void
    {
        $this->expectException(LogicException::class);
        $this->record()->markApplied();
    }

    private function record(): AiDocumentRecommendation
    {
        return new AiDocumentRecommendation(new CDocument(), new Course(), null, new User(), str_repeat('a', 32), 'content_analyser', 'test', 1, hash('sha256', '<p>Original</p>'), ['Add details']);
    }
}
