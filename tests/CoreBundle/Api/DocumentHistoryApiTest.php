<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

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

    public function testTeacherListsViewsAndRestoresVersionsOfTheirContextOnly(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $admin = $this->getAdmin();
        $course = $this->createCourse('Versions '.$suffix);
        $other = $this->createCourse('Other '.$suffix);
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())->setFiletype('file')->setTitle('Versions '.$suffix)->setTemplate(false)->setReadonly(false)
            ->setParent($course)->setCreator($admin)->addCourseLink($course)
        ;
        $repo->create($document);
        $repo->addFileFromString($document, $suffix.'.html', 'text/html', '<p>First</p>', true);
        $documentId = $document->getIid();
        $nodeId = $document->getResourceNode()->getId();
        $student = $this->createUser('student'.$suffix);
        $token = $this->getUserTokenFromUser($admin);
        $context = '?cid='.$course->getId().'&sid=0&gid=0';
        $foreign = '?cid='.$other->getId().'&sid=0&gid=0';
        $studentToken = $this->getUserTokenFromUser($student);

        $request = fn (string $method, string $url, array $options = [], ?string $as = null) => $this->createClientWithCredentials($as ?? $token)->request($method, $url, $options);
        $list = static fn (): array => $request('GET', '/api/resource-history/resource/'.$nodeId.$context)->toArray();
        self::assertSame(0, $list()['totalItems']);
        // A document without versions is not listed.
        self::assertSame([], $request('GET', '/api/resource-history'.$context)->toArray()['items']);

        $request('PUT', '/api/documents/'.$documentId.$context, ['json' => ['contentFile' => '<p>Second</p>']]);
        self::assertResponseIsSuccessful();
        $data = $list();
        self::assertSame(2, $data['totalItems']);
        self::assertSame('Versions '.$suffix, $data['title']);
        $documents = $request('GET', '/api/resource-history'.$context)->toArray();
        self::assertSame([1, ['document']], [$documents['totalItems'], $documents['tools']]);
        self::assertSame(
            [$nodeId, 'Versions '.$suffix, 2, $admin->getFullName()],
            [$documents['items'][0]['id'], $documents['items'][0]['title'], $documents['items'][0]['versions'], $documents['items'][0]['author']]
        );
        [$second, $first] = $data['items'];
        self::assertSame([2, true, false], [$second['version'], $second['current'], $second['restorable']]);
        self::assertSame($admin->getFullName(), $second['author']);
        self::assertSame([1, false, true, null], [$first['version'], $first['current'], $first['restorable'], $first['author']]);

        $url = '/api/resource-history/'.$first['id'];
        $view = $request('GET', $url.$context)->toArray();
        self::assertSame(['<p>First</p>', '<p>Second</p>'], [$view['fields'][0]['content'], $view['fields'][0]['currentContent']]);

        // Another course, another session and a student cannot reach it.
        self::assertSame(0, $request('GET', '/api/resource-history'.$foreign)->toArray()['totalItems']);
        $request('GET', '/api/resource-history/resource/'.$nodeId.$foreign);
        self::assertResponseStatusCodeSame(404);
        $request('GET', $url.$foreign);
        self::assertResponseStatusCodeSame(404);
        $request('GET', $url.$context, [], $studentToken);
        self::assertResponseStatusCodeSame(403);
        $request('GET', '/api/resource-history'.$context, [], $studentToken);
        self::assertResponseStatusCodeSame(403);

        $request('POST', $url.'/restore'.$context, ['json' => []]);
        self::assertResponseStatusCodeSame(400);
        // The document changed after it was opened.
        $request('POST', $url.'/restore'.$context, ['json' => ['currentSha256' => str_repeat('0', 64)]]);
        self::assertResponseStatusCodeSame(409);
        $request('POST', $url.'/restore'.$context, ['json' => ['currentSha256' => $view['currentSha256']]]);
        self::assertResponseIsSuccessful();

        $data = $list();
        self::assertSame([3, 'restore'], [$data['totalItems'], $data['items'][0]['operation']]);
        $view = $request('GET', '/api/resource-history/'.$second['id'].$context)->toArray();
        self::assertSame(['<p>Second</p>', '<p>First</p>'], [$view['fields'][0]['content'], $view['fields'][0]['currentContent']]);

        // Replacing the file from the document list is a version too.
        $path = tempnam(sys_get_temp_dir(), 'history').'.html';
        file_put_contents($path, '<p>Uploaded</p>');
        $request('POST', '/api/documents/'.$documentId.'/replace'.$context, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['file' => new UploadedFile($path, 'new.html', 'text/html', null, true)]],
        ]);
        self::assertResponseIsSuccessful();
        $data = $list();
        self::assertSame([4, 'replace', true], [$data['totalItems'], $data['items'][0]['operation'], $data['items'][0]['current']]);
        self::assertTrue($data['items'][1]['restorable']);
    }
}
