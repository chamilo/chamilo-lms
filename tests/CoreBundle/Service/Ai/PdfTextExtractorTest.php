<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\PdfTextExtractionException;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The AI test generator reads a PDF as text when the provider cannot take a PDF upload. A teacher can pick
 * any PDF of the course, so unreadable and oversized files must end in a clear reason, never in a crash.
 */
final class PdfTextExtractorTest extends TestCase
{
    private PdfTextExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new PdfTextExtractor();
    }

    public function testTextOfAPdfIsExtracted(): void
    {
        $result = $this->extractor->extract($this->fixture('text.pdf'), 20000);

        self::assertStringContainsString('Venus is the hottest planet', $result['text']);
        self::assertFalse($result['truncated']);
    }

    public function testTextIsTruncatedToTheRequestedLength(): void
    {
        $result = $this->extractor->extract($this->fixture('text.pdf'), 40);

        self::assertSame(40, mb_strlen($result['text']));
        self::assertTrue($result['truncated']);
    }

    public function testOnlyTheFirstPagesAreRead(): void
    {
        $result = $this->extractor->extract($this->fixture('long.pdf'), 1_000_000);

        self::assertStringContainsString(\sprintf('PAGE-%03d', PdfTextExtractor::MAX_PAGES), $result['text']);
        self::assertStringNotContainsString(\sprintf('PAGE-%03d', PdfTextExtractor::MAX_PAGES + 1), $result['text']);
    }

    public function testEncryptedPdfIsReportedAsEncrypted(): void
    {
        $this->assertReason(PdfTextExtractionException::REASON_ENCRYPTED, $this->fixture('encrypted.pdf'));
    }

    public function testScannedPdfWithoutTextIsReportedAsHavingNoText(): void
    {
        $this->assertReason(PdfTextExtractionException::REASON_NO_TEXT, $this->fixture('scanned.pdf'));
    }

    public function testFileThatIsNotAPdfIsRejected(): void
    {
        $this->assertReason(PdfTextExtractionException::REASON_INVALID, "<?php echo 'not a pdf';");
    }

    public function testCorruptedPdfIsReportedAsFailureNotCrash(): void
    {
        $this->assertReason(PdfTextExtractionException::REASON_FAILED, "%PDF-1.4\n1 0 obj\n<< /Broken");
    }

    public function testAllPagesCanBeRequestedForIndexing(): void
    {
        $result = $this->extractor->extract($this->fixture('long.pdf'), 1_000_000, 0);

        self::assertStringContainsString(\sprintf('PAGE-%03d', PdfTextExtractor::MAX_PAGES + 1), $result['text']);
        self::assertFalse($result['truncated']);
    }

    public function testMemoryAndTimeLimitsAreRestoredAfterwards(): void
    {
        $memory = \ini_get('memory_limit');
        $time = \ini_get('max_execution_time');

        $this->extractor->extract($this->fixture('text.pdf'), 20000);
        self::assertSame($memory, \ini_get('memory_limit'));
        self::assertSame($time, \ini_get('max_execution_time'));

        // They are restored when the PDF is refused, too.
        try {
            $this->extractor->extract($this->fixture('encrypted.pdf'), 20000);
        } catch (PdfTextExtractionException) {
        }
        self::assertSame($memory, \ini_get('memory_limit'));
        self::assertSame($time, \ini_get('max_execution_time'));
    }

    public function testMemoryCapLowersAnUnlimitedLimitButNeverRaisesALowerOne(): void
    {
        $before = \ini_get('memory_limit');
        $cap = new ReflectionMethod(PdfTextExtractor::class, 'capMemory');

        try {
            ini_set('memory_limit', '-1');
            $cap->invoke($this->extractor, '-1');
            self::assertNotSame('-1', \ini_get('memory_limit'), 'An unlimited process must get a bound.');

            // Relative to the memory in use: late in the full suite the process already holds more than 1G.
            $high = memory_get_usage(true) + 1024 ** 3;
            ini_set('memory_limit', (string) $high);
            $cap->invoke($this->extractor, (string) $high);
            self::assertLessThan($high, (int) \ini_get('memory_limit'), 'A higher limit is lowered to used + budget.');

            $lowered = (int) \ini_get('memory_limit');
            $cap->invoke($this->extractor, (string) $lowered);
            self::assertSame($lowered, (int) \ini_get('memory_limit'));

            $tight = memory_get_usage(true) + 1024 * 1024;
            ini_set('memory_limit', (string) $tight);
            $cap->invoke($this->extractor, (string) $tight);
            self::assertSame($tight, (int) \ini_get('memory_limit'), 'A limit below the budget is never raised.');
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    private function assertReason(string $reason, string $binary): void
    {
        try {
            $this->extractor->extract($binary, 20000);
        } catch (PdfTextExtractionException $e) {
            self::assertSame($reason, $e->reason);

            return;
        }

        self::fail('Expected a PdfTextExtractionException with reason "'.$reason.'".');
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/pdf/'.$name);
    }
}
