<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Entity\AiDocumentRecommendation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CDocument;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class AiDocumentRecommendationTest extends TestCase
{
    public function testApprovalAndRestoreRetainBothVersions(): void
    {
        $record = $this->record();
        self::assertSame('recommended', $record->getStatus());
        self::assertNull($record->getAppliedAt());
        $file = $this->file($record);
        $record->setPreview($file, '<p>Original</p>', '<p>Improved</p>', ['Add details']);
        self::assertSame('preview', $record->getStatus());
        $record->markApplied();
        self::assertSame('applied', $record->getStatus());
        $record->markRestored();
        self::assertSame('restored', $record->getStatus());
        self::assertSame(['<p>Original</p>', '<p>Improved</p>'], $record->readPreview($file));
        self::assertNotNull($record->getAppliedAt());
        self::assertNotNull($record->getRestoredAt());
    }

    public function testStaleSourceCannotBecomePreview(): void
    {
        $this->expectException(LogicException::class);
        $record = $this->record();
        $record->setPreview($this->file($record), '<p>Changed</p>', '<p>Improved</p>', ['Add details']);
    }

    public function testUnreviewedRecommendationCannotBeApplied(): void
    {
        $this->expectException(LogicException::class);
        $this->record()->markApplied();
    }

    public function testPreviewCannotBeReadThroughAnotherFile(): void
    {
        $record = $this->record();
        $file = $this->file($record);
        $record->setPreview($file, '<p>Original</p>', '<p>Improved</p>', ['Add details']);
        $this->expectException(LogicException::class);
        $record->readPreview(new ResourceFile());
    }

    public function testRegenerationKeepsTheOriginalAndUpdatesTheSelection(): void
    {
        $record = $this->record();
        $file = $this->file($record);
        self::assertSame([null, null], $record->readPreview($file));
        $record->setPreview($file, '<p>Original</p>', '<p>First</p>', ['First']);
        $record->setPreview($file, '<p>Original</p>', '<p>Second</p>', ['Second']);
        self::assertSame(['<p>Original</p>', '<p>Second</p>'], $record->readPreview($file));
        self::assertSame(['Second'], $record->getSelectedRecommendations());
    }

    private function file(AiDocumentRecommendation $record): ResourceFile
    {
        $node = new ResourceNode();
        $file = (new ResourceFile())->setResourceNode($node);
        $record->getDocument()->setResourceNode($node);
        foreach ([$record, $node, $file, $record->getCourse(), $record->getAuthor()] as $entity) {
            (new ReflectionProperty($entity, 'id'))->setValue($entity, 1);
        }
        (new ReflectionProperty($record->getDocument(), 'iid'))->setValue($record->getDocument(), 1);

        return $file;
    }

    private function record(): AiDocumentRecommendation
    {
        return new AiDocumentRecommendation(new CDocument(), new Course(), null, new User(), str_repeat('a', 32), 'content_analyser', 'test', 1, hash('sha256', '<p>Original</p>'), ['Add details']);
    }
}
