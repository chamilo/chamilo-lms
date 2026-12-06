<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\PdfTextExtractionException;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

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

        if (!$this->extractor->isAvailable()) {
            self::markTestSkipped('The pdftotext binary (poppler-utils) is not installed.');
        }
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

    public function testMissingBinaryIsReportedAsUnavailable(): void
    {
        (new ReflectionProperty(PdfTextExtractor::class, 'available'))->setValue($this->extractor, false);

        self::assertFalse($this->extractor->isAvailable());
        $this->assertReason(PdfTextExtractionException::REASON_UNAVAILABLE, $this->fixture('text.pdf'));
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
