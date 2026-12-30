<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\CourseRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class CourseRequestAdminControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/admin/course-request-data';
    private const string SETTING = 'course.course_validation';

    public function testTeacherExamplesRequireTheSettingAndAnExplicitChoice(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $teacher = $this->createUser('qa_p2h_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        self::assertNotNull($teacher);
        $teacher->setEmail('qa-p2h-'.strtolower($suffix).'@example.com');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($teacher);
        $settings = self::getContainer()->get(SettingsManager::class);
        $examples = 'course.example_material_course_creation';
        $original = [];
        foreach ([self::SETTING, $examples, 'workflows.allow_users_to_create_courses', 'admin.administrator_email'] as $key) {
            $original[$key] = $settings->getSetting($key, true);
        }

        try {
            $settings->updateSetting(self::SETTING, 'true');
            $settings->updateSetting('workflows.allow_users_to_create_courses', 'true');
            $settings->updateSetting('admin.administrator_email', 'qa-course-request@example.com');
            foreach ([['true', true, 1], ['true', false, 0], ['false', true, 0]] as $index => [$enabled, $choice, $expected]) {
                self::getContainer()->get(SettingsManager::class)->updateSetting($examples, $enabled);
                $client->request('GET', '/course/create-capability');
                self::assertResponseIsSuccessful();
                $capability = $this->decode($client);
                self::assertTrue($capability['requiresApproval']);
                self::assertSame('true' === $enabled, $capability['allowRequestExamples']);
                $code = 'QP2H'.$index.$suffix;
                $client->jsonRequest('POST', '/course/create', [
                    'name' => 'QA request '.$code,
                    'code' => $code,
                    'language' => 'en_US',
                    'fillDemoContent' => $choice,
                    'acceptedTerms' => true,
                    'description' => 'QA description',
                    'objectives' => 'QA objectives',
                    'targetAudience' => 'QA learners',
                ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
                self::assertResponseStatusCodeSame(201);
                $result = $this->decode($client);
                self::assertTrue($result['requiresApproval']);
                $row = $this->connection()->fetchAssociative('SELECT user_id, status, exemplary_content FROM course_request WHERE id = ?', [$result['requestId']]);
                self::assertNotFalse($row);
                self::assertSame((int) $teacher->getId(), (int) $row['user_id']);
                self::assertSame(0, (int) $row['status']);
                self::assertSame($expected, (int) $row['exemplary_content']);
                self::assertFalse($this->connection()->fetchOne('SELECT id FROM course WHERE code = ?', [$code]));
            }
        } finally {
            foreach ($original as $key => $value) {
                self::getContainer()->get(SettingsManager::class)->updateSetting($key, $value);
            }
        }
    }

    public function testWorkflowPreservesTheRequesterAndCreatesOnlyOneCourse(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $teacher = $this->createUser('qa_request_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        self::assertNotNull($teacher);
        $teacher->setEmail('qa-request-'.strtolower($suffix).'@example.com');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $teacherId = (int) $teacher->getId();
        $language = 'en_US';
        $code = 'QA03'.$suffix;
        $id = $this->fixture($teacher, $code, $language);
        $client->loginUser($admin);
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::SETTING, true);
        $originalMail = $settings->getSetting('admin.administrator_email', true);

        try {
            $settings->updateSetting(self::SETTING, 'true');
            $settings->updateSetting('admin.administrator_email', 'qa-course-request@example.com');
            $pending = $this->read($client, '?status=0&keyword='.$code.'&sort=code&direction=asc');
            self::assertTrue($pending['enabled']);
            self::assertSame([$id], array_column($pending['items'], 'id'));
            self::assertFalse($pending['canDelete']);
            self::assertSame(1, $pending['total']);
            $before = $this->read($client, '/'.$id)['item'];
            self::assertSame($code, $before['code']);
            $this->action($client, 'delete', 0, [$id]);
            self::assertResponseStatusCodeSame(409);
            $this->action($client, 'save', 0, [$id], [...$before, 'edit' => true, 'title' => 'QA edited '.$suffix, 'description' => 'Updated description', 'demo' => true, 'userId' => (int) $admin->getId()]);
            self::assertResponseIsSuccessful();
            $row = $this->connection()->fetchAssociative('SELECT * FROM course_request WHERE id = ?', [$id]);
            self::assertSame($teacherId, (int) $row['user_id']);
            self::assertSame('QA edited '.$suffix, $row['title']);
            self::assertSame('Updated description', $row['description']);
            self::assertSame(1, (int) $row['exemplary_content']);
            self::assertSame(0, (int) $row['status']);

            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('admin.administrator_email', 'invalid-address');
            $this->action($client, 'info', 0, [$id]);
            self::assertResponseStatusCodeSame(409);
            self::assertSame('course_request_email_failed', $this->decode($client)['code']);
            self::assertFalse($this->decode($client)['notificationSent']);
            self::assertSame(0, $this->read($client, '/'.$id)['item']['info']);
            self::getContainer()->get(SettingsManager::class)->updateSetting('admin.administrator_email', 'qa-course-request@example.com');

            $this->action($client, 'info', 0, [$id]);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->decode($client)['notificationSent']);
            self::assertSame(1, $this->read($client, '/'.$id)['item']['info']);
            $this->action($client, 'info', 0, [$id]);
            self::assertResponseStatusCodeSame(409);
            $this->action($client, 'reject', 0, [$id]);
            self::assertResponseIsSuccessful();
            self::assertSame([$id], array_column($this->read($client, '?status=2&keyword='.$code)['items'], 'id'));
            $this->action($client, 'reject', 2, [$id]);
            self::assertResponseStatusCodeSame(409);

            $this->action($client, 'accept', 2, [$id]);
            self::assertResponseIsSuccessful();
            $created = $this->decode($client)['createdCode'];
            $courseId = (int) $this->connection()->fetchOne('SELECT id FROM course WHERE code = ?', [$created]);
            self::assertGreaterThan(0, $courseId);
            self::assertSame(1, (int) $this->connection()->fetchOne('SELECT is_tutor FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $teacherId]));
            self::assertFalse($this->connection()->fetchOne('SELECT id FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $admin->getId()]));
            self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM c_quiz q INNER JOIN resource_link l ON l.resource_node_id = q.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL', [$courseId]));
            self::assertSame(CourseRelUser::TEACHER, (int) $this->connection()->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $teacherId]));
            self::assertSame([$id], array_column($this->read($client, '?status=1&keyword='.$code)['items'], 'id'));
            $this->action($client, 'accept', 2, [$id]);
            self::assertResponseStatusCodeSame(409);
            $this->action($client, 'accept', 1, [$id]);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course WHERE code = ?', [$created]));
            $this->action($client, 'delete', 1, [$id]);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->connection()->fetchOne('SELECT id FROM course_request WHERE id = ?', [$id]));
            self::assertSame($courseId, (int) $this->connection()->fetchOne('SELECT id FROM course WHERE code = ?', [$created]));
        } finally {
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting(self::SETTING, $original);
            $settings->updateSetting('admin.administrator_email', $originalMail);
        }
    }

    public function testSettingAccessPortalScopeAndBulkSelectionAreEnforced(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $local = $this->createUser('qa_request_local_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        $foreign = $this->createUser('qa_request_foreign_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        $student = $this->createUser('qa_request_student_'.strtolower($suffix), '', '', 'ROLE_STUDENT');
        self::assertNotNull($local);
        self::assertNotNull($foreign);
        self::assertNotNull($student);
        $language = 'en_US';
        $localId = $this->fixture($local, 'QA03'.$suffix.'A', $language, 2);
        $localId2 = $this->fixture($local, 'QA03'.$suffix.'B', $language, 2);
        $foreignId = $this->fixture($foreign, 'QA03'.$suffix.'C', $language, 2);
        $this->connection()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
        $client->loginUser($admin);
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::SETTING, true);

        try {
            $settings->updateSetting(self::SETTING, 'false');
            self::assertSame(['enabled' => false], $this->read($client));
            self::assertSame(['enabled' => false], $this->read($client, '/'.$localId));
            $this->action($client, 'delete', 2, [$localId]);
            self::assertResponseStatusCodeSame(403);
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SETTING, 'true');
            $result = $this->read($client, '?status=2&keyword=QA03'.$suffix.'&sort=code&direction=asc&limit=1');
            self::assertSame([$localId], array_column($result['items'], 'id'));
            self::assertSame(2, $result['total']);
            self::assertSame([$localId2], array_column($this->read($client, '?status=2&keyword=QA03'.$suffix.'&sort=code&direction=asc&limit=1&page=2')['items'], 'id'));
            $client->request('GET', self::ENDPOINT.'/'.$foreignId);
            self::assertResponseStatusCodeSame(404);
            $this->action($client, 'delete', 2, [$localId, $foreignId]);
            self::assertResponseStatusCodeSame(404);
            self::assertNotFalse($this->connection()->fetchOne('SELECT id FROM course_request WHERE id = ?', [$localId]));
            $client->jsonRequest('POST', self::ENDPOINT.'/action', ['action' => 'delete', 'status' => 2, 'ids' => [$localId]], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $this->action($client, 'delete', 2, [$localId, $localId2]);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->read($client, '?status=2&keyword=QA03'.$suffix)['total']);
            $client->loginUser($student);
            $client->request('GET', self::ENDPOINT);
            self::assertResponseStatusCodeSame(403);
            $this->action($client, 'accept', 2, [$foreignId]);
            self::assertResponseStatusCodeSame(403);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SETTING, $original);
        }
    }

    private function fixture(User $user, string $code, string $language, int $status = 0): int
    {
        $item = (new CourseRequest())->setUser($user)->setCode($code)->setVisualCode($code)
            ->setTitle('QA request '.$code)->setCourseLanguage($language)->setTutorName('QA teacher')
            ->setDescription('QA description')->setObjetives('QA objectives')->setTargetAudience('QA learners')
            ->setStatus($status)->setInfo(0)->setExemplaryContent(0)
        ;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($item);
        $em->flush();

        return (int) $item->getId();
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function action(KernelBrowser $client, string $action, int $status, array $ids, array $fields = []): void
    {
        $client->jsonRequest('POST', self::ENDPOINT.'/action', [...$fields, 'action' => $action, 'status' => $status, 'ids' => $ids], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
    }

    private function read(KernelBrowser $client, string $suffix = ''): array
    {
        $client->request('GET', self::ENDPOINT.$suffix, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return $this->decode($client);
    }

    private function decode(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
