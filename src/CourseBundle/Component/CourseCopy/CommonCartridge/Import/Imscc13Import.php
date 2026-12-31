<?php

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\RuntimeLimitsHelper;
use Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Base\Validator\ManifestValidator;
use DOMDocument;
use DOMXPath;
use FilesystemIterator;
use PclZip;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

use const DIRECTORY_SEPARATOR;
use const LIBXML_NONET;
use const PCLZIP_OPT_PATH;

class Imscc13Import
{
    public const string FORMAT_IMSCC13 = 'imscc13';

    public function log(string $message, int|string $level = 'info', $a = null, $depth = null, bool $display = false): void
    {
        // Minimal, central logger for importer
        error_log("(imscc13) $message , level: $level , extra: ".json_encode($a));
    }

    /**
     * Quick check to verify an extracted folder looks like CC 1.3.
     * Less strict: accepts manifests whose default NS is plain imscp_v1p1
     * as long as we detect CC 1.3 traits (schemaversion 1.3.x or v1p3 tokens).
     */
    public static function detectFormat(string $extractedDir): ?string
    {
        $manifest = Cc1p3Convert::getManifest($extractedDir);
        if (!$manifest || !is_file($manifest)) {
            return null;
        }

        // Read a small chunk (up to 64 KiB) to detect tokens fast.
        $buf = (string) @file_get_contents($manifest, false, null, 0, 65536);
        if ('' === $buf) {
            return null;
        }
        $lc = strtolower($buf);

        // Heuristics that signal CC 1.3 packages:
        //  - schemaversion 1.3.x
        //  - resource/@type or xmlns entries containing "v1p3"
        //  - lomimscc CC 1.3 LOM namespace
        $has13 = (str_contains($lc, '<schemaversion>1.3') || str_contains($lc, 'schemaversion">1.3'));
        $hasV13Tokens = (str_contains($lc, 'v1p3') || str_contains($lc, 'imsccv1p3'));
        $hasLomImscc = str_contains($lc, 'http://ltsc.ieee.org/xsd/imsccv1p3/lom/manifest');

        if ($has13 || $hasV13Tokens || $hasLomImscc) {
            return self::FORMAT_IMSCC13;
        }

        return null;
    }

    /**
     * Validates the manifest and triggers the converter pipeline that creates
     * Chamilo resources (documents, links, forums, quizzes).
     *
     * @return array{imported: array<string, int>, failures: list<array{type: string, title: string, reason: string}>}
     */
    public function execute(string $extractedDir): array
    {
        $manifest = Cc1p3Convert::getManifest($extractedDir);
        if (!$manifest || !is_file($manifest)) {
            throw new RuntimeException('No imsmanifest.xml detected.');
        }

        // Resolve schema dir inside the component
        $schemaDir = __DIR__.'/Base/Validator/schemas13';
        if (!is_file($schemaDir.'/cc13libxml2validator.xsd')) {
            $alt = __DIR__.'/schemas13';
            if (is_file($alt.'/cc13libxml2validator.xsd')) {
                $schemaDir = $alt;
            } else {
                throw new RuntimeException('Manifest validation error(s): XSD file not found at '.$schemaDir.' nor '.$alt);
            }
        }

        $this->log('imscc13: using schemaDir='.$schemaDir.' skip=0');

        // 1st pass: raw validation
        $validator = new ManifestValidator($schemaDir);
        if (!$validator->validate($manifest)) {
            $this->log('imscc13: first validation failed; retry with normalized schema labels', 'warn');

            // Build a patched copy for validation-only, using DOM (no substr/strpos).
            $manifestForValidation = self::makeManifestValidationCopy($manifest);

            $this->log('imscc13: validating using patched manifest copy', 'info', [
                'original' => $manifest,
                'patched' => $manifestForValidation,
            ]);

            $validator2 = new ManifestValidator($schemaDir);
            if (!$validator2->validate($manifestForValidation)) {
                // Do not block the import anymore; continue best-effort as agreed
                $this->log('imscc13: validation still failing; proceeding in best-effort mode (schema check skipped).', 'warn');
            }
        }

        self::assertResourceFsWritable();

        $cc = new Cc1p3Convert($manifest);
        if ($cc->isAuth()) {
            // CC with basiclti/authorization not supported in this importer
            throw new RuntimeException('Protected Common Cartridge is not supported.');
        }
        $result = $cc->generateImportData();
        $this->log('imscc13: import finished', 'info', $result);

        return $result;
    }

    /**
     * Create a validation-only patched copy of the manifest, normalizing
     * schema label and removing constructs that the CC 1.3 XSD rejects.
     * All changes are applied via DOM to avoid substring pitfalls.
     */
    private static function makeManifestValidationCopy(string $manifestPath): string
    {
        $xml = @file_get_contents($manifestPath);
        if (false === $xml) {
            throw new RuntimeException('Could not read manifest for validation patching.');
        }

        // Normalize <schema> label (1EdTech -> IMS) for v1.3 validator
        $xml = self::normalizeSchemaLabels($xml);

        // Parse with DOM to make safe structural tweaks for validation only
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        // Load as XML (NOT HTML); suppress warnings but we control edits
        if (!@$dom->loadXML($xml, LIBXML_NONET)) {
            // If DOM fails, just write normalized string to a temp file
            return self::writeTempValidatedCopy($xml);
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('ims', 'http://www.imsglobal.org/xsd/imsccv1p3/imscp_v1p1');

        // CC 1.3 XSD: top-level <organizations>/<organization>/<item> does not allow identifierref
        foreach ($xp->query('/ims:manifest/ims:organizations/ims:organization/ims:item[@identifierref]') as $item) {
            $item->removeAttribute('identifierref');
        }

        // CC 1.3 XSD: within that same level, <title> is not allowed directly; expected item|metadata
        foreach ($xp->query('/ims:manifest/ims:organizations/ims:organization/ims:item/ims:title') as $titleNode) {
            $titleNode->parentNode?->removeChild($titleNode);
        }

        $patched = $dom->saveXML();
        if (false === $patched) {
            $patched = $xml;
        }

        return self::writeTempValidatedCopy($patched);
    }

    /**
     * Normalize the <schema> value once (validation copy only).
     * Converts "1EdTech Common Cartridge" or variants to "IMS Common Cartridge".
     */
    private static function normalizeSchemaLabels(string $xml): string
    {
        // Use a plain replacement with backreferences (no closures here).
        $re = '/(<metadata\b[^>]*>\s*<schema>)(.*?)(<\/schema>)/is';

        // Replace only the first occurrence inside <metadata>...</metadata>.
        $patched = preg_replace($re, '$1IMS Common Cartridge$3', $xml, 1);

        // preg_replace can return null on PCRE error; fall back to original.
        return null !== $patched ? $patched : $xml;
    }

    /**
     * Write a patched manifest into a temp folder and return its path.
     */
    private static function writeTempValidatedCopy(string $content): string
    {
        $tmp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'cc13_val_'.bin2hex(random_bytes(3));
        if (!@mkdir($tmp, 0777, true) && !is_dir($tmp)) {
            throw new RuntimeException('Cannot create temp directory for validation copy: '.$tmp);
        }
        $dest = $tmp.DIRECTORY_SEPARATOR.'imsmanifest.xml';
        if (false === @file_put_contents($dest, $content)) {
            throw new RuntimeException('Cannot write validation copy: '.$dest);
        }

        return $dest;
    }

    /**
     * Unzip a file into the specified directory. Throws a RuntimeException if extraction fails.
     * Returns the extraction directory.
     */
    public static function unzip(string $file, ?string $to = null): string
    {
        RuntimeLimitsHelper::raiseMemoryLimit('512M');

        $to = $to ?: (rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'cc13_'.date('Ymd_His').'_'.bin2hex(random_bytes(3)));
        if (!is_dir($to) && !@mkdir($to, 0777, true) && !is_dir($to)) {
            throw new RuntimeException("Cannot create temp directory: $to");
        }

        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            $res = $zip->open($file);
            if (true === $res) {
                // Guard against ZIP Slip: reject entries with path traversal
                for ($zi = 0; $zi < $zip->numFiles; ++$zi) {
                    $entryName = str_replace('\\', '/', (string) $zip->getNameIndex($zi));
                    if (str_contains($entryName, '../') || str_starts_with($entryName, '/')) {
                        $zip->close();

                        throw new RuntimeException('Malicious ZIP entry detected');
                    }
                }
                if (!$zip->extractTo($to)) {
                    $zip->close();

                    throw new RuntimeException('Could not extract zip file using ZipArchive.');
                }
                $zip->close();
            } else {
                throw new RuntimeException('Could not open zip file using ZipArchive.');
            }
        } else {
            if (!class_exists('PclZip')) {
                throw new RuntimeException('Zip support not available (ZipArchive nor PclZip).');
            }
            $zip = new PclZip($file);
            if (0 === $zip->extract(PCLZIP_OPT_PATH, $to)) {
                throw new RuntimeException('Could not extract zip file using PclZip.');
            }
        }

        return $to;
    }

    /**
     * Best-effort recursive delete (used to cleanup temp dirs).
     */
    public static function rrmdir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $fs) {
            $fs->isDir() ? @rmdir($fs->getPathname()) : @unlink($fs->getPathname());
        }
        @rmdir($path);
    }

    private static function assertResourceFsWritable(): void
    {
        $fs = Container::getResourceNodeRepository()->getFileSystem();
        $probe = '.write-test-'.bin2hex(random_bytes(8));

        try {
            $fs->write($probe, '');
            $fs->delete($probe);
        } catch (Throwable $e) {
            throw new RuntimeException('The storage of resource files is not writable: '.$e->getMessage(), 0, $e);
        }
    }
}
