<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\DocumentRecycleBinEntry;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\DocumentRecycleBinEntryRepository;
use Chamilo\CoreBundle\Repository\Node\PersonalFileRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\TestWith;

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

    /**
     * The name does not matter: "Documents" is also the title of the root node of the documents.
     */
    #[TestWith(['Unit 1'])]
    #[TestWith(['Documents'])]
    public function testNobodyReadsTheFilesOfADeletedFolder(string $title): void
    {
        $course = $this->openCourse('Deleted folder');
        $reader = $this->createUser('deleted_folder_reader');
        $folder = $this->document($course, null, 'folder', $title);
        $document = $this->document($course, $this->document($course, $folder, 'folder'), 'file');

        self::assertSame(200, $this->read($reader, $document->getResourceNode()));

        $this->delete($folder);

        self::assertSame(403, $this->read($reader, $document->getResourceNode()));
        $binned = self::getContainer()->get(DocumentRecycleBinEntryRepository::class)->findOpenForCourse($course->getId());
        self::assertSame([$folder->getTitle()], array_map(static fn (DocumentRecycleBinEntry $entry): string => $entry->getTitle(), $binned));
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
        $document = $this->documentUnder($root, $course);

        self::assertSame($root->getId(), $document->getResourceNode()->getParent()?->getId());
        self::assertSame(200, $this->read($reader, $document->getResourceNode()));
    }

    /**
     * CDocumentRepository may take the node of a deleted document for the "Documents" node of its course.
     */
    public function testDocumentsUnderADeletedDocumentStayReadable(): void
    {
        $course = $this->openCourse('Deleted document as root');
        $reader = $this->createUser('deleted_root_reader');
        $deleted = $this->document($course, null, 'file');
        $this->delete($deleted);
        $course = $this->getCourse($course->getId());
        $root = self::getContainer()->get(CDocumentRepository::class)->ensureCourseDocumentsRootNode($course);
        $document = $this->documentUnder($root, $course);

        self::assertSame(200, $this->read($reader, $document->getResourceNode()));
        self::assertSame(403, $this->read($reader, $deleted->getResourceNode()));
    }

    /**
     * The teacher must know that a lesson loses its content before deleting the folder that holds it.
     */
    public function testAFolderReportsTheLessonsThatUseItsDocuments(): void
    {
        $course = $this->openCourse('Folder in a lesson');
        $folder = $this->document($course, null, 'folder');
        $document = $this->document($course, $this->document($course, $folder, 'folder'), 'file');
        $lp = (new CLp())->setTitle('Lesson')->setParent($course)->setCreator($this->getAdmin())->setLpType(CLp::LP_TYPE);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $item = (new CLpItem())
            ->setTitle('Page')
            ->setLp($lp)
            ->setItemType('document')
            ->setPath((string) $document->getIid())
        ;
        $this->getEntityManager()->persist($item);
        $this->getEntityManager()->flush();

        $usage = $this->createClientWithCredentials($this->getUserToken([], true))
            ->request('GET', '/api/documents/'.$folder->getIid().'/lp-usage')
            ->toArray()
        ;

        self::assertSame([['lpId' => $lp->getIid(), 'lpTitle' => 'Lesson']], $usage['lpList']);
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

    public function testNobodyReadsADeletedPersonalFile(): void
    {
        $owner = $this->createUser('deleted_file_owner');
        $friend = $this->createUser('deleted_file_friend');
        $file = (new PersonalFile())->setTitle('Shared')->setCreator($owner)->setParent($owner)->addUserLink($friend);
        $this->store(self::getContainer()->get(PersonalFileRepository::class), $file);

        self::assertSame(200, $this->read($friend, $file->getResourceNode(), '/r/user/files/'));

        $this->createClientWithCredentials($this->getUserTokenFromUser($owner))->request('DELETE', '/api/personal_files/'.$file->getId());
        self::assertResponseStatusCodeSame(204);

        self::assertSame(403, $this->read($friend, $file->getResourceNode(), '/r/user/files/'));
    }

    private function openCourse(string $title): Course
    {
        $course = $this->createCourse($title);
        $course->setVisibility(Course::OPEN_PLATFORM);
        $this->getEntityManager()->flush();

        return $course;
    }

    private function document(Course $course, ?CDocument $folder, string $filetype, string $title = ''): CDocument
    {
        $document = (new CDocument())
            ->setTitle($title ?: uniqid('document '))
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

    private function documentUnder(ResourceNode $parent, Course $course): CDocument
    {
        $document = (new CDocument())
            ->setTitle('Under the root')
            ->setFiletype('file')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setParentResourceNode($parent->getId())
            ->addCourseLink($course)
        ;
        $this->store(self::getContainer()->get(CDocumentRepository::class), $document);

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
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', $path.$node->getUuid().'/view')
            ->getStatusCode()
        ;
    }
}
