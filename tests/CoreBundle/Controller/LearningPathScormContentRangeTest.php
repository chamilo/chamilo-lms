<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\LearningPathScormContentController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Safari plays a video of a SCORM package only when the server answers its byte range requests
 * (it starts with "bytes=0-1") and sends a video type: these rules decide what it receives.
 */
final class LearningPathScormContentRangeTest extends TestCase
{
    private const int SIZE = 1000;

    public function testTheRangesThatBrowsersRequestAreServed(): void
    {
        $this->assertSame([0, 1], $this->parse('bytes=0-1'), 'The first request of Safari.');
        $this->assertSame([100, 199], $this->parse('bytes=100-199'));
        $this->assertSame([500, 999], $this->parse('bytes=500-'), 'Up to the end of the file.');
        $this->assertSame([900, 999], $this->parse('bytes=-100'), 'The last bytes of the file.');
        $this->assertSame([0, 999], $this->parse('bytes=-5000'), 'A suffix longer than the file is the whole file.');
        $this->assertSame([990, 999], $this->parse('bytes=990-5000'), 'The end is cut to the file.');
    }

    public function testWithoutAUsableRangeTheWholeFileIsSent(): void
    {
        $this->assertNull($this->parse(''));
        $this->assertNull($this->parse('bytes=0-1,5-6'), 'Several ranges are not needed by the media players.');
        $this->assertNull($this->parse('items=0-1'));
        $this->assertNull($this->parse('bytes=-'));
        // As for the documents, a range outside of the file gives the whole file, not an error.
        $this->assertNull($this->parse('bytes=1000-'), 'The first byte is after the end.');
        $this->assertNull($this->parse('bytes=200-100'));
        $this->assertNull($this->parse('bytes=-0'));
    }

    public function testTheVideosAndTheSoundsGetTheirMediaType(): void
    {
        // The first type of "mp4" is "application/mp4", which Safari does not play.
        $this->assertSame('video/mp4', $this->mimeType('mp4'));
        $this->assertSame('audio/mpeg', $this->mimeType('mp3'));
        $this->assertSame('text/html', $this->mimeType('html'));
        $this->assertSame('text/javascript', $this->mimeType('js'));
        $this->assertSame('application/octet-stream', $this->mimeType('unknownextension'));
    }

    private function parse(string $header): ?array
    {
        return (new ReflectionMethod(LearningPathScormContentController::class, 'parseRange'))
            ->invoke($this->controller(), $header, self::SIZE)
        ;
    }

    private function mimeType(string $extension): string
    {
        return (new ReflectionMethod(LearningPathScormContentController::class, 'getMimeType'))
            ->invoke($this->controller(), $extension)
        ;
    }

    private function controller(): LearningPathScormContentController
    {
        return (new ReflectionClass(LearningPathScormContentController::class))->newInstanceWithoutConstructor();
    }
}
