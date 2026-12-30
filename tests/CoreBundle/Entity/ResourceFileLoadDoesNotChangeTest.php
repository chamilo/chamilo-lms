<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * VichUploader injects the stored file into a resource file each time it is loaded. That must not
 * count as a change: otherwise every flush after reading a file (viewing an image, a document)
 * rewrites its updated_at, and its date can no longer say when the file really changed.
 */
final class ResourceFileLoadDoesNotChangeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testLoadingAStoredFileLeavesItUnchanged(): void
    {
        $em = $this->getEntityManager();
        $admin = $this->getUser('admin');
        $course = $this->createCourse('Resource file load');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('stored-logo.png')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $resourceFile = $documentRepo->addFile($document, $this->getUploadedFile());
        $em->flush();
        $id = $resourceFile->getId();
        $connection = $em->getConnection();
        $connection->executeStatement(
            'UPDATE resource_file SET updated_at = :old WHERE id = :id',
            ['old' => '2020-01-01 00:00:00', 'id' => $id]
        );
        $em->clear();

        $loaded = $em->getRepository(ResourceFile::class)->find($id);
        self::assertInstanceOf(ResourceFile::class, $loaded);
        // The file was injected on load.
        self::assertNotNull($loaded->getFile());

        // Any flush of the request, here with nothing else to save.
        $em->flush();

        self::assertSame(
            '2020-01-01 00:00:00',
            $connection->fetchOne('SELECT updated_at FROM resource_file WHERE id = :id', ['id' => $id])
        );
    }
}
