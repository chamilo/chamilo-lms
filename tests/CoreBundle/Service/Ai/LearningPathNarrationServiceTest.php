<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\LearningPathNarrationService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class LearningPathNarrationServiceTest extends TestCase
{
    public function testNarrationUsesOnlyTextAndRetainsChapterIndexes(): void
    {
        $texts = LearningPathNarrationService::prepareTexts([
            0 => ['title' => 'First', 'content' => '<html><head><title>Metadata</title><style>body{}</style></head><body><h1>Hello</h1><p>Learning &amp; practice.</p><script>alert(1)</script><p>Next<br>line.</p></body></html>'],
            2 => ['title' => 'Third', 'content' => '<p>Bonjour à tous.</p>'],
        ]);
        self::assertSame([0 => 'Hello Learning & practice. Next line.', 2 => 'Bonjour à tous.'], $texts);
    }

    public function testTooManyChaptersAreRejectedBeforeGeneration(): void
    {
        $this->expectException(BadRequestHttpException::class);
        LearningPathNarrationService::prepareTexts(array_fill(0, 6, ['title' => 'Page', 'content' => 'Text']));
    }

    public function testLongChapterIsRejectedRatherThanSilentlyTruncated(): void
    {
        $this->expectException(BadRequestHttpException::class);
        LearningPathNarrationService::prepareTexts([['title' => 'Long page', 'content' => str_repeat('é', 4097)]]);
    }

    public function testEmptyChapterIsRejected(): void
    {
        $this->expectException(BadRequestHttpException::class);
        LearningPathNarrationService::prepareTexts([['title' => 'Empty', 'content' => '<style>p{}</style><img src="picture.png">']]);
    }
}
