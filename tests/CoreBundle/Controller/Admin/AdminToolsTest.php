<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use const ENT_QUOTES;

/**
 * The administration pages about stored files and resources, and the small maintenance actions.
 */
final class AdminToolsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private ?KernelBrowser $client = null;

    public function testOnlyAdministratorsUseTheTools(): void
    {
        $this->login($this->createUser('tools_teacher', '', '', 'ROLE_TEACHER'));

        $pages = ['/admin/files_info', '/admin/resources_info', '/admin/cleanup-temp-uploads', '/admin/email_tester', '/admin/test-cache-all-users'];
        foreach ($pages as $url) {
            $this->assertSame(403, $this->request('GET', $url)[0], $url);
        }
        $posts = ['/admin/files_info/attach', '/admin/files_info/detach', '/admin/files_info/delete', '/admin/cleanup-temp-uploads', '/admin/register-campus'];
        foreach ($posts as $url) {
            $this->assertSame(403, $this->request('POST', $url)[0], $url);
        }
    }

    public function testAFileIsAttachedToACourseDetachedAndDeleted(): void
    {
        $source = $this->createCourse('Files source');
        $target = $this->createCourse('Files target');
        [$fileId, $documentId] = $this->document($source, 'tools-orphan-report.txt');
        $this->login($this->getUser('admin'));
        $page = $this->request('GET', '/admin/files_info?search=tools-orphan-report');
        $this->assertSame(200, $page[0]);
        $this->assertStringContainsString('tools-orphan-report.txt', $page[1]);
        $tokens = [];
        foreach (['attach' => 'attach-resource-file-id', 'detach' => 'detach-resource-file-id', 'delete' => 'delete-resource-file-id'] as $action => $field) {
            $pattern = '/name="_token" value="([^"]+)">\s*<input type="hidden" name="resource_file_id" id="'.$field.'"/';
            $this->assertSame(1, preg_match($pattern, $page[1], $match), $action);
            $tokens[$action] = $match[1];
        }
        $post = fn (string $action, array $body): string => $this->act($action, $body + ['_token' => $tokens[$action] ?? '']);

        foreach (['attach', 'detach', 'delete'] as $action) {
            $this->assertSame(403, $this->request('POST', '/admin/files_info/'.$action, ['_token' => 'wrong'])[0], $action);
            $this->assertStringContainsString('Missing', $post($action, []), $action);
        }
        $this->assertStringContainsString('at least one course', $post('attach', ['resource_file_id' => $fileId]));
        $this->assertStringContainsString('not found', $post('attach', ['resource_file_id' => 999999999, 'course_code' => 'X']));
        $this->assertStringContainsString('not found', $post('detach', ['resource_file_id' => 999999999, 'course_id' => 1]));
        $this->assertStringContainsString('not found', $post('delete', ['resource_file_id' => 999999999]));
        $this->assertStringContainsString('still used', $post('delete', ['resource_file_id' => $fileId]));

        $attached = $post('attach', ['resource_file_id' => $fileId, 'course_codes' => [$target->getCode(), $source->getCode(), 'NOPE'], 'create_documents' => '1']);
        $this->assertStringContainsString('has been attached to 1 course', $attached);
        $this->assertStringContainsString('already attached', $attached);
        $this->assertStringContainsString('NOPE (not found)', $attached);

        $detach = ['resource_file_id' => $fileId, 'course_id' => $target->getId()];
        $this->assertStringContainsString('detached from 1', $post('detach', $detach));
        $this->assertStringContainsString('not attached to the selected course', $post('detach', $detach));
        $post('detach', ['resource_file_id' => $fileId, 'course_id' => $source->getId()]);

        // Without any link left, the file and its content go for good.
        $em = $this->getEntityManager();
        $em->getConnection()->executeStatement('DELETE FROM c_document WHERE iid = ?', [$documentId]);
        $this->assertStringContainsString('deleted definitively', $post('delete', ['resource_file_id' => $fileId]));
        $this->assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM resource_file WHERE id = ?', [$fileId]));
    }

    public function testResourcesAreCountedByCourse(): void
    {
        $course = $this->createCourse('Resources report');
        $this->document($course, 'tools-counted.txt');
        $this->login($this->getUser('admin'));
        $type = (int) $this->getEntityManager()->getConnection()->fetchOne("SELECT id FROM resource_type WHERE title = 'files'");

        $this->assertSame(200, $this->request('GET', '/admin/resources_info')[0]);
        $report = $this->request('GET', '/admin/resources_info?type='.$type);
        $this->assertSame(200, $report[0]);
        $this->assertStringContainsString('Resources report', $report[1]);
        $this->assertStringContainsString('tools-counted.txt', $report[1]);
    }

    public function testTheMaintenanceActionsAnswer(): void
    {
        $this->login($this->getUser('admin'));

        $cache = $this->request('GET', '/admin/test-cache-all-users');
        $this->assertSame(200, $cache[0]);
        $this->assertStringContainsString('without_cache', $cache[1]);
        $this->assertSame(200, $this->request('GET', '/admin/test-cache-all-users/invalidate')[0]);

        $this->client->request('POST', '/admin/register-campus', [], [], ['CONTENT_TYPE' => 'application/json'], '{"donotlistcampus":true}');
        $this->assertSame(204, $this->client->getResponse()->getStatusCode());

        $page = $this->request('GET', '/admin/cleanup-temp-uploads');
        $this->assertSame(200, $page[0]);
        $this->assertSame(403, $this->request('POST', '/admin/cleanup-temp-uploads', ['_token' => 'wrong'])[0]);

        $this->assertSame(200, $this->request('GET', '/admin/email_tester')[0]);
    }

    private function act(string $action, array $body): string
    {
        $this->client->request('POST', '/admin/files_info/'.$action, $body);
        $this->assertSame(302, $this->client->getResponse()->getStatusCode(), $action);
        $flashes = $this->client->getRequest()->getSession()->getFlashBag()->all();

        return html_entity_decode(implode(' ', array_merge(...array_values($flashes ?: [[]]))), ENT_QUOTES);
    }

    /**
     * @return array{int, int} the file and the document
     */
    private function document(Course $course, string $title): array
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $course->getId());
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFileFromString($document, $title, 'text/plain', 'content of '.$title, true);

        return [(int) $document->getResourceNode()->getFirstResourceFile()->getId(), (int) $document->getIid()];
    }

    private function login(User $user): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient()->getKernelBrowser();
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $this->client->disableReboot();
        $this->client->loginUser($this->client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{int, string}
     */
    private function request(string $method, string $url, array $body = []): array
    {
        $this->client->request($method, $url, $body);
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), (string) $response->getContent()];
    }
}
