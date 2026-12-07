<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\LearningPath;

use Chamilo\CoreBundle\Service\LearningPath\ScormManifestParser;
use Chamilo\CoreBundle\Service\LearningPath\ScormOfflinePackageBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class ScormOfflinePackageBuilderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testItAddsNavigationWithoutChangingTheManifestOrOriginalPackage(): void
    {
        $manifest = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <metadata><schemaversion>1.2</schemaversion></metadata>
  <organizations default="main">
    <organization identifier="other"><title>Other organization</title><item identifierref="second"><title>Other item</title></item></organization>
    <organization identifier="main"><title>Training &amp; &lt;script&gt;</title>
      <item identifier="chapter"><title>Chapter 1</title>
        <item identifier="intro" identifierref="intro" parameters="lang=en"><title>Introduction &lt;img src=x&gt;</title></item>
        <item identifier="second" identifierref="second"><title>Second page</title></item>
        <item identifier="hidden" identifierref="second" isvisible="false"><title>Hidden item</title></item>
        <item identifier="external" identifierref="remote"><title>External material</title></item>
        <item identifier="missing" identifierref="missing"><title>Missing material</title></item>
        <item identifier="unsafe" identifierref="unsafe"><title>Unsafe material</title></item>
      </item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="intro" href="pages/First%20lesson.html?mode=read#start" adlcp:scormtype="asset"/>
    <resource identifier="second" href="pages/Deuxi%C3%A8me.html" adlcp:scormtype="sco"/>
    <resource identifier="remote" href="https://example.invalid/lesson"/>
    <resource identifier="missing" href="missing.html"/>
    <resource identifier="unsafe" href="%2e%2e/%2e%2e/outside.html"/>
  </resources>
</manifest>
XML;
        $entries = [
            'imsmanifest.xml' => $manifest,
            'pages/First lesson.html' => '<h1 id="start">First lesson</h1>',
            'pages/Deuxième.html' => '<h1>Second lesson</h1>',
            'pages/assets/diagram.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ];
        $source = $this->createArchive($entries);
        $originalHash = hash_file('sha256', $source);
        $result = $this->build($source);
        self::assertSame('index.html', $result['entry']);
        self::assertSame($originalHash, hash_file('sha256', $source));

        $zip = new ZipArchive();
        self::assertTrue($zip->open($result['path']));

        try {
            self::assertSame(\count($entries) + 1, $zip->numFiles);
            foreach ($entries as $name => $contents) {
                self::assertSame($contents, $zip->getFromName($name), $name);
            }
            $html = $zip->getFromName($result['entry']);
            self::assertIsString($html);
            self::assertStringContainsString('Training &amp; &lt;script&gt;', $html);
            self::assertStringContainsString('Introduction &lt;img src=x&gt;', $html);
            self::assertStringContainsString('href="pages/First%20lesson.html?mode=read&amp;lang=en#start"', $html);
            self::assertStringContainsString('src="pages/First%20lesson.html?mode=read&amp;lang=en#start"', $html);
            self::assertStringContainsString('href="pages/Deuxi%C3%A8me.html"', $html);
            self::assertStringContainsString('<li><span>Chapter 1</span><ul>', $html);
            self::assertStringContainsString('External material (not available offline)', $html);
            self::assertStringContainsString('Missing material (not available offline)', $html);
            self::assertStringContainsString('Unsafe material (not available offline)', $html);
            self::assertStringNotContainsString('https://example.invalid', $html);
            self::assertStringNotContainsString('Hidden item', $html);
            self::assertStringNotContainsString('Other item', $html);
            // Local file resources must load without allowing package scripts to escape the frame.
            self::assertStringContainsString('sandbox="allow-same-origin"', $html);
            self::assertStringNotContainsString('allow-scripts', $html);
            self::assertStringContainsString('Scripts are disabled in this preview.', $html);
        } finally {
            $zip->close();
        }

        // A package can be imported as more than one learning path.
        $other = $this->build($source, 'other');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($other['path']));

        try {
            $html = $zip->getFromName($other['entry']);
            self::assertIsString($html);
            self::assertStringContainsString('Other item', $html);
            self::assertStringNotContainsString('Chapter 1', $html);
        } finally {
            $zip->close();
        }
    }

    public function testItPreservesAnExistingIndexAndAllCaseInsensitiveLauncherCollisions(): void
    {
        $manifest = $this->manifest('index.html');
        $entries = [
            'imsmanifest.xml' => $manifest,
            'index.html' => '<h1>Original SCO</h1>',
            'CHAMILO-OFFLINE.HTML' => 'Original unrelated file',
            'chamilo-offline-2.html/inside.txt' => 'Existing directory',
        ];
        $source = $this->createArchive($entries);
        $result = $this->build($source);
        self::assertSame('chamilo-offline-3.html', $result['entry']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($result['path']));

        try {
            foreach ($entries as $name => $contents) {
                self::assertSame($contents, $zip->getFromName($name));
            }
            $html = $zip->getFromName($result['entry']);
            self::assertIsString($html);
            self::assertStringContainsString('src="index.html"', $html);
            $parsed = (new ScormManifestParser())->parse($manifest);
            self::assertSame('index.html', $parsed['resources']['r']['href']);
        } finally {
            $zip->close();
        }
    }

    public function testItResolvesNestedManifestAndLocalXmlBase(): void
    {
        $manifest = str_replace('<resources>', '<resources xml:base="../content/">', $this->manifest('lessons/one.html'));
        $source = $this->createArchive([
            'package/imsmanifest.xml' => $manifest,
            'content/lessons/one.html' => '<h1>One</h1>',
        ]);
        $result = $this->build($source);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($result['path']));

        try {
            $html = $zip->getFromName($result['entry']);
            self::assertIsString($html);
            self::assertStringContainsString('src="content/lessons/one.html"', $html);
            self::assertSame($manifest, $zip->getFromName('package/imsmanifest.xml'));
        } finally {
            $zip->close();
        }
    }

    public function testItRejectsArchiveTraversal(): void
    {
        $source = $this->createArchive([
            'imsmanifest.xml' => $this->manifest('lesson.html'),
            'lesson.html' => '<h1>Lesson</h1>',
            '../outside.html' => 'Unsafe',
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe or duplicate path');
        $this->build($source);
    }

    public function testItRejectsSymbolicLinks(): void
    {
        $source = $this->createArchive([
            'imsmanifest.xml' => $this->manifest('lesson.html'),
            'lesson.html' => '../outside.html',
        ]);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($source));
        self::assertTrue($zip->setExternalAttributesName('lesson.html', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        self::assertTrue($zip->close());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        $this->build($source);
    }

    public function testItRejectsDocumentTypesAndDoesNotResolveExternalEntities(): void
    {
        $manifest = '<!DOCTYPE manifest [<!ENTITY remote SYSTEM "file:///etc/passwd">]>'.$this->manifest('lesson.html');
        $source = $this->createArchive(['imsmanifest.xml' => $manifest, 'lesson.html' => 'Lesson']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('document type');
        $this->build($source);
    }

    public function testItDoesNotCreateAnEmptyOfflinePreviewForRemoteOnlyPackages(): void
    {
        $source = $this->createArchive(['imsmanifest.xml' => $this->manifest('https://example.invalid/lesson.html')]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('visible local launch resource');
        $this->build($source);
    }

    private function manifest(string $href): string
    {
        return <<<XML
<manifest xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2">
  <organizations default="org"><organization identifier="org"><title>Lesson</title><item identifierref="r"><title>Page</title></item></organization></organizations>
  <resources><resource identifier="r" href="{$href}"/></resources>
</manifest>
XML;
    }

    /**
     * @param array<string, string> $entries
     */
    private function createArchive(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'scorm_offline_test_');
        self::assertNotFalse($path);
        $this->temporaryFiles[] = $path;
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $contents) {
            self::assertTrue($zip->addFromString($name, $contents));
        }
        self::assertTrue($zip->close());

        return $path;
    }

    /**
     * @return array{path: string, entry: string}
     */
    private function build(string $source, ?string $organizationReference = null): array
    {
        $stream = fopen($source, 'rb');
        self::assertIsResource($stream);

        try {
            $result = (new ScormOfflinePackageBuilder())->build($stream, $organizationReference);
            $this->temporaryFiles[] = $result['path'];

            return $result;
        } finally {
            fclose($stream);
        }
    }
}
