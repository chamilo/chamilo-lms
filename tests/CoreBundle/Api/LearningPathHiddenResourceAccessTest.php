<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A learning path item opens a hidden document only when it really holds it and the learner may open the path.
 */
final class LearningPathHiddenResourceAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlyTheItemOfAPublishedPathOpensAHiddenDocument(): void
    {
        $course = $this->openCourse('Hidden in path');
        $student = $this->createUser('lp_hidden_reader');
        $course->addUserAsStudent($student);
        $this->getEntityManager()->flush();

        $document = $this->document($course);
        $other = $this->document($course);
        $path = (new CLp())->setTitle('Lesson')->setParent($course)->addCourseLink($course)->setCreator($this->getAdmin())->setLpType(CLp::LP_TYPE);
        self::getContainer()->get(CLpRepository::class)->createLp($path);
        $item = $this->item($path, $document);
        $unrelated = $this->item($path, $other);
        $this->setVisibility($document->getResourceNode(), false);

        $context = '?cid='.$course->getId().'&lp_id='.$path->getIid();

        self::assertSame(403, $this->read($student, $document->getResourceNode(), $context));
        self::assertSame(403, $this->read($student, $document->getResourceNode(), $context.'&lp_item_id='.$unrelated->getIid()));
        self::assertSame(200, $this->read($student, $document->getResourceNode(), $context.'&lp_item_id='.$item->getIid()));

        $this->setVisibility($path->getResourceNode(), false);

        self::assertSame(403, $this->read($student, $document->getResourceNode(), $context.'&lp_item_id='.$item->getIid()));
    }

    private function item(CLp $path, CDocument $document): CLpItem
    {
        $item = (new CLpItem())
            ->setTitle('Page')
            ->setLp($path)
            ->setItemType('document')
            ->setPath((string) $document->getIid())
        ;
        $this->getEntityManager()->persist($item);
        $this->getEntityManager()->flush();

        return $item;
    }

    private function setVisibility(ResourceNode $node, bool $published): void
    {
        $em = $this->getEntityManager();

        foreach ($em->find(ResourceNode::class, $node->getId())->getResourceLinks() as $link) {
            $link->setVisibility($published ? 2 : 0);
        }
        $em->flush();
    }

    private function openCourse(string $title): Course
    {
        $course = $this->createCourse($title);
        $course->setVisibility(Course::OPEN_PLATFORM);
        $this->getEntityManager()->flush();

        return $course;
    }

    private function document(Course $course, ?CDocument $folder = null, string $filetype = 'file', string $title = ''): CDocument
    {
        $document = (new CDocument())
            ->setTitle($title ?: uniqid('document '))
            ->setFiletype($filetype)
            ->setCreator($this->getAdmin())
            ->setParent($folder ?? $course)
            ->addCourseLink($course)
        ;
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFile($document, $this->getUploadedFile());
        $repository->update($document);

        return $document;
    }

    private function read(User $user, ResourceNode $node, string $query = ''): int
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername())
            ->request('GET', '/r/document/files/'.$node->getUuid().'/view'.$query)
            ->getStatusCode()
        ;
    }
}
