<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The dates are saved in UTC. The one that an entity sets itself for a new file must be converted too:
 * otherwise it is wrong by the UTC offset of the server once it is read back.
 */
final class UploadedFileDateTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        // Never UTC, where a missing conversion makes no difference.
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    public function testTheDateOfANewResourceFileIsKept(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('Resource file date');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('dated-logo.png')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $resourceFile = $documentRepo->addFile($document, $this->getUploadedFile());
        $em->flush();
        $id = $resourceFile->getId();
        $em->clear();

        $saved = $em->getRepository(ResourceFile::class)->find($id);
        self::assertInstanceOf(ResourceFile::class, $saved);
        self::assertEqualsWithDelta(time(), $saved->getUpdatedAt()->getTimestamp(), 60);
    }

    public function testTheDateOfANewAssetIsKept(): void
    {
        $em = $this->getEntityManager();
        $asset = (new Asset())
            ->setTitle('dated asset')
            ->setCategory(Asset::WATERMARK)
            ->setFile($this->getUploadedFile())
        ;
        $em->persist($asset);
        $em->flush();

        self::assertEqualsWithDelta(time(), $this->savedAssetDate('dated asset')->getTimestamp(), 60);
    }

    /**
     * Doctrine ignores a date that is the same to the second. Without any other change it saves nothing, and
     * VichUploader never stores the file.
     */
    public function testTwoFilesInTheSameSecondAreBothSaved(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('Two files');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('note.txt')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $resourceFile = $documentRepo->addFile($document, $this->createTextFile('first'));
        $em->flush();

        $asset = (new Asset())
            ->setTitle('note.txt')
            ->setCategory(Asset::WATERMARK)
            ->setFile($this->createTextFile('first'))
        ;
        $em->persist($asset);
        $em->flush();

        // The current second for both, so that the test does not depend on the time that the first save takes.
        $resourceFile->setUpdatedAt(new DateTime());
        $asset->setUpdatedAt(new DateTime());
        $em->flush();
        $resourceFileDate = $resourceFile->getUpdatedAt()->getTimestamp();
        $assetDate = $asset->getUpdatedAt()->getTimestamp();

        $resourceFile->setFile($this->createTextFile('other'));
        $asset->setFile($this->createTextFile('other'));
        $em->flush();

        self::assertGreaterThan($resourceFileDate, $resourceFile->getUpdatedAt()->getTimestamp());
        self::assertGreaterThan($assetDate, $asset->getUpdatedAt()->getTimestamp());
        self::assertSame(
            'other',
            self::getContainer()->get(ResourceNodeRepository::class)
                ->getResourceNodeFileContent($resourceFile->getResourceNode(), $resourceFile)
        );
        self::assertSame('other', self::getContainer()->get(AssetRepository::class)->getAssetContent($asset));
    }

    /**
     * VichUploader gives the stored file to the asset each time that Doctrine loads it: this is not a new file.
     */
    public function testLoadingAnAssetKeepsItsDate(): void
    {
        $em = $this->getEntityManager();
        $asset = (new Asset())
            ->setTitle('old asset')
            ->setCategory(Asset::WATERMARK)
            ->setFile($this->getUploadedFile())
        ;
        $em->persist($asset);
        $em->flush();
        $id = $asset->getId();
        $em->getConnection()->executeStatement("UPDATE asset SET updated_at = '2020-01-02 03:04:05' WHERE title = 'old asset'");
        $em->clear();

        $loaded = $em->getRepository(Asset::class)->find($id);
        self::assertInstanceOf(Asset::class, $loaded);
        self::assertTrue($loaded->hasFile());
        $em->flush();

        self::assertSame('2020-01-02 03:04:05', $this->savedAssetDate('old asset')->format('Y-m-d H:i:s'));
    }

    public function testTheFileOfAnAssetCanBeCleared(): void
    {
        $asset = (new Asset())->setFile($this->getUploadedFile());

        $asset->setFile(null);

        self::assertNull($asset->getFile());
        self::assertFalse($asset->hasFile());
    }

    private function savedAssetDate(string $title): DateTimeImmutable
    {
        $saved = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT updated_at FROM asset WHERE title = :title',
            ['title' => $title]
        );

        return new DateTimeImmutable($saved, new DateTimeZone('UTC'));
    }

    private function createTextFile(string $content): UploadedFile
    {
        return CreateUploadedFileHelper::fromString('note.txt', 'text/plain', $content);
    }
}
