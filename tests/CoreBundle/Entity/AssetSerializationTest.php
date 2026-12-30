<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\Asset;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\File;

final class AssetSerializationTest extends TestCase
{
    public function testNativeSerializationOmitsOnlyTransientFile(): void
    {
        $asset = (new Asset())
            ->setCategory(Asset::SESSION)
            ->setTitle('session-picture.png')
            ->setOriginalName('picture.png')
            ->setMimeType('image/png')
            ->setSize(123)
            ->setDimensions([120, 80])
            ->setMetadata(['test' => true])
            ->setCrop('1,2,3,4')
            ->setFile(new File(__FILE__))
        ;
        $copy = unserialize(serialize($asset));

        self::assertInstanceOf(Asset::class, $copy);
        self::assertFalse($copy->hasFile());
        self::assertTrue($asset->hasFile());
        self::assertSame((string) $asset->getId(), (string) $copy->getId());
        self::assertSame($asset->getTitle(), $copy->getTitle());
        self::assertSame($asset->getCategory(), $copy->getCategory());
        self::assertSame($asset->getOriginalName(), $copy->getOriginalName());
        self::assertSame($asset->getMimeType(), $copy->getMimeType());
        self::assertSame($asset->getSize(), $copy->getSize());
        self::assertSame($asset->getDimensions(), $copy->getDimensions());
        self::assertSame($asset->getMetadata(), $copy->getMetadata());
        self::assertSame($asset->getCrop(), $copy->getCrop());
        self::assertEquals($asset->getUpdatedAt(), $copy->getUpdatedAt());
    }

    public function testLegacyProtectedPropertyNamesRemainReadable(): void
    {
        $asset = new Asset();
        $data = $asset->__serialize();
        $data['title'] = 'Legacy title';
        $legacy = [];
        foreach ($data as $name => $value) {
            $legacy["\0*\0".$name] = $value;
        }
        $copy = new Asset();
        $copy->__unserialize($legacy);

        self::assertSame((string) $asset->getId(), (string) $copy->getId());
        self::assertSame('Legacy title', $copy->getTitle());
        self::assertFalse($copy->hasFile());
    }
}
