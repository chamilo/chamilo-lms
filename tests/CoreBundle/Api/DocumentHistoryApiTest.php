<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

final class DocumentHistoryApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testDocumentPutRecordsChangedHtmlOnly(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $admin = $this->getAdmin();
        $course = $this->createCourse('Editor '.$suffix);
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('History '.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $repo->create($document);
        $file = $repo->addFileFromString($document, $suffix.'.html', 'text/html', '<p>First</p>', true);
        $fileId = $file->getId();
        $url = '/api/documents/'.$document->getIid().'?cid='.$course->getId().'&sid=0&gid=0';
        $token = $this->getUserTokenFromUser($admin);
        foreach ([['contentFile' => '<p>Second</p>'], ['comment' => 'Only metadata']] as $payload) {
            $this->createClientWithCredentials($token)->request('PUT', $url, ['json' => $payload]);
            self::assertResponseIsSuccessful();
            $em = $this->getEntityManager();
            $em->clear();
            $rows = $em->getRepository(ResourceHistory::class)->findBy(['file' => $fileId], ['revision' => 'ASC']);
            self::assertCount(2, $rows);
            self::assertSame(hash('sha256', '<p>First</p>'), $rows[0]->getChecksum());
            self::assertSame(hash('sha256', '<p>Second</p>'), $rows[1]->getChecksum());
        }
    }
}
