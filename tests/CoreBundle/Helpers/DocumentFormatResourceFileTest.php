<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Helpers\ResourceFileHelper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class DocumentFormatResourceFileTest extends TestCase
{
    public function testAlternativeNeverBecomesDefaultAndIsBoundToItsSourceAndNode(): void
    {
        $node = $this->node(100);
        $other = $this->node(101);
        $source = $this->file(10, 'video/mp4', 'original.mp4');
        $format = $this->file(11, 'video/webm', 'small.webm')->markAsDocumentAlternativeFormat(10, 'SD');
        $node->addResourceFile($format)->addResourceFile($source);
        $helper = $this->helper();

        self::assertSame($source, $node->getFirstResourceFile());
        self::assertSame($source, $helper->resolveResourceFileByAccessUrl($node));
        self::assertTrue($node->hasDocumentAlternativeFormats());
        self::assertTrue($helper->isDocumentFormatAvailable($node, $format));
        self::assertFalse($helper->isDocumentFormatAvailable($other, $format));
        self::assertFalse($helper->isDocumentFormatAvailable($node, $source));

        $node->removeResourceFile($source);
        self::assertNull($node->getFirstResourceFile());
        self::assertNull($helper->resolveResourceFileByAccessUrl($node));
        self::assertFalse($helper->isDocumentFormatAvailable($node, $format));
    }

    public function testPortalVariantRemainsSeparateAndCannotExposeFormatsOfAnotherSource(): void
    {
        $node = $this->node(100);
        $source = $this->file(10, 'video/mp4', 'original.mp4');
        $format = $this->file(11, 'video/mp4', 'small.mp4')->markAsDocumentAlternativeFormat(10, 'SD');
        $url = (new AccessUrl())->setUrl('https://portal.example.invalid/');
        $portalFile = $this->file(12, 'video/mp4', 'portal.mp4')->setAccessUrl($url);
        $node->addResourceFile($source)->addResourceFile($format)->addResourceFile($portalFile);

        $helper = $this->helper($url);
        self::assertSame($portalFile, $helper->resolveResourceFileByAccessUrl($node));
        self::assertFalse($helper->isDocumentFormatAvailable($node, $format));
        self::assertSame($source, $this->helper()->resolveResourceFileByAccessUrl($node));
        self::assertTrue($this->helper()->isDocumentFormatAvailable($node, $format));
    }

    public function testFormatMarkerPreservesOtherMetadataAndDoesNotGrantAccessToDifferentMime(): void
    {
        $node = $this->node(100);
        $source = $this->file(10, 'image/png', 'source.png');
        $format = $this->file(11, 'text/html', 'unsafe.html')
            ->setMetadata(['existing' => 'keep'])
            ->markAsDocumentAlternativeFormat(10, 'SD')
        ;
        $node->addResourceFile($source)->addResourceFile($format);
        self::assertSame('keep', $format->getMetadata()['existing']);
        self::assertSame('SD', $format->getDocumentFormatLabel());
        self::assertFalse($this->helper()->isDocumentFormatAvailable($node, $format));
    }

    private function helper(?AccessUrl $url = null): ResourceFileHelper
    {
        $helper = (new ReflectionClass(ResourceFileHelper::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ResourceFileHelper::class, 'accessUrlSpecificFiles'))->setValue($helper, null !== $url);
        (new ReflectionProperty(ResourceFileHelper::class, 'currentAccessUrl'))->setValue($helper, $url);

        return $helper;
    }

    private function node(int $id): ResourceNode
    {
        $node = new ResourceNode();
        (new ReflectionProperty(ResourceNode::class, 'id'))->setValue($node, $id);

        return $node;
    }

    private function file(int $id, string $mime, string $name): ResourceFile
    {
        $file = (new ResourceFile())->setMimeType($mime)->setOriginalName($name);
        (new ReflectionProperty(ResourceFile::class, 'id'))->setValue($file, $id);

        return $file;
    }
}
