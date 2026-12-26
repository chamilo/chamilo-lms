<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\PersonalFileRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Deleting a document keeps its node and its file, so the address of the file must stop working too.
 */
final class DeletedDocumentAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testNobodyReadsTheFileOfADeletedDocument(): void
    {
        $course = $this->openCourse('Deleted document');
        $member = $this->createUser('deleted_doc_member');
        $course->addUserAsStudent($member);
        $this->getEntityManager()->flush();
        $reader = $this->createUser('deleted_doc_reader');
        $document = $this->document($course, null, 'file');
        $kept = $this->document($course, null, 'file');

        self::assertSame(200, $this->read($reader, $document->getResourceNode()));

        $this->delete($document);

        self::assertSame(403, $this->read($reader, $document->getResourceNode()));
        self::assertSame(403, $this->read($member, $document->getResourceNode()));
        self::assertSame(200, $this->read($reader, $kept->getResourceNode()));
    }

    public function testNobodyReadsTheFilesOfADeletedFolder(): void
    {
        $course = $this->openCourse('Deleted folder');
        $reader = $this->createUser('deleted_folder_reader');
        $folder = $this->document($course, null, 'folder');
        $document = $this->document($course, $folder, 'file');

        self::assertSame(200, $this->read($reader, $document->getResourceNode()));

        $this->delete($folder);

        self::assertSame(403, $this->read($reader, $document->getResourceNode()));
    }

    /**
     * Some courses keep their documents under a "Documents" node that has never had a CDocument.
     */
    public function testDocumentsUnderTheRootNodeStayReadable(): void
    {
        $course = $this->openCourse('Documents root');
        $reader = $this->createUser('root_doc_reader');
        $em = $this->getEntityManager();
        $repository = self::getContainer()->get(CDocumentRepository::class);

        $root = (new ResourceNode())
            ->setTitle('Documents')
            ->setResourceType($repository->getResourceType())
            ->setCreator($this->getAdmin())
            ->setParent($course->getResourceNode())
        ;
        $em->persist($root);
        $em->flush();
        $document = (new CDocument())
            ->setTitle('Under the root')
            ->setFiletype('file')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setParentResourceNode($root->getId())
            ->addCourseLink($course)
        ;
        $this->store($repository, $document);

        self::assertSame($root->getId(), $document->getResourceNode()->getParent()?->getId());
        self::assertSame(200, $this->read($reader, $document->getResourceNode()));
    }

    /**
     * Personal files use the same resource type as the documents, without a CDocument.
     */
    public function testTheOwnerStillReadsAPersonalFile(): void
    {
        $owner = $this->createUser('personal_file_owner');
        $file = (new PersonalFile())->setTitle('Mine')->setCreator($owner)->setParent($owner);
        $this->store(self::getContainer()->get(PersonalFileRepository::class), $file);

        self::assertSame(200, $this->read($owner, $file->getResourceNode(), '/r/user/files/'));
    }

    private function openCourse(string $title): Course
    {
        $course = $this->createCourse($title);
        $course->setVisibility(Course::OPEN_PLATFORM);
        $this->getEntityManager()->flush();

        return $course;
    }

    private function document(Course $course, ?CDocument $folder, string $filetype): CDocument
    {
        $document = (new CDocument())
            ->setTitle(uniqid('document '))
            ->setFiletype($filetype)
            ->setCreator($this->getAdmin())
            ->setParent($folder ?? $course)
            ->addCourseLink($course)
        ;
        $repository = self::getContainer()->get(CDocumentRepository::class);
        if ('folder' === $filetype) {
            $repository->create($document);

            return $document;
        }
        $this->store($repository, $document);

        return $document;
    }

    private function store(CDocumentRepository|PersonalFileRepository $repository, CDocument|PersonalFile $resource): void
    {
        $repository->create($resource);
        $repository->addFile($resource, $this->getUploadedFile());
        $repository->update($resource);
    }

    private function delete(CDocument $document): void
    {
        $this->createClientWithCredentials($this->getUserToken([], true))->request('DELETE', '/api/documents/'.$document->getIid());
        self::assertResponseStatusCodeSame(204);
    }

    private function read(User $user, ResourceNode $node, string $path = '/r/document/files/'): int
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername())
            ->request('GET', $path.$node->getUuid().'/view')
            ->getStatusCode()
        ;
    }
}
