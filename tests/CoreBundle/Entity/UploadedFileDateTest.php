<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use DateTimeZone;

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

        // Read from the table: loading an asset sets its date again, which would hide a wrong one.
        $saved = $em->getConnection()->fetchOne(
            'SELECT updated_at FROM asset WHERE title = :title',
            ['title' => 'dated asset']
        );
        self::assertEqualsWithDelta(time(), (new DateTimeImmutable($saved, new DateTimeZone('UTC')))->getTimestamp(), 60);
    }
}
