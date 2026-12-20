<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CourseEnrollmentControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/admin/course-enrollment-data?cid=0&sid=0&gid=0';
    private const string LIMIT = 'platform.hosting_limit_users_per_course';

    public function testBulkEnrollmentDoesNotDuplicateOrEnrollHrManagers(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = bin2hex(random_bytes(4));
        $first = $this->createUser('qa04cu1_'.$suffix, '', '', 'ROLE_STUDENT');
        $second = $this->createUser('qa04cu2_'.$suffix, '', '', 'ROLE_STUDENT');
        $hr = $this->createUser('qa04chr_'.$suffix);
        $courseA = $this->createCourse('QA04CA'.$suffix);
        $courseB = $this->createCourse('QA04CB'.$suffix);
        $ids = [(int) $first->getId(), (int) $second->getId()];
        $hrId = (int) $hr->getId();
        $codes = [$courseA->getCode(), $courseB->getCode()];
        $courseIds = [(int) $courseA->getId(), (int) $courseB->getId()];
        $this->connection()->executeStatement('UPDATE user SET status = ? WHERE id = ?', [DRH, $hrId]);
        $client->loginUser($admin);
        $data = $this->post($client, [...$ids, $hrId, $ids[0]], $codes);
        self::assertResponseIsSuccessful();
        self::assertCount(4, array_filter($data['results'], static fn (array $row): bool => 'enrolled' === $row['status']), json_encode($data));
        self::assertCount(2, array_filter($data['results'], static fn (array $row): bool => 'skipped' === $row['status']));
        foreach ($courseIds as $courseId) {
            foreach ($ids as $userId) {
                self::assertSame(CourseRelUser::STUDENT, (int) $this->connection()->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $userId]));
            }
            self::assertSame(0, $this->countMemberships($courseId, $hrId));
        }
        $data = $this->post($client, $ids, $codes);
        self::assertResponseIsSuccessful();
        self::assertSame(array_fill(0, 4, 'existing'), array_column($data['results'], 'status'));
        foreach ($courseIds as $courseId) {
            foreach ($ids as $userId) {
                self::assertSame(1, $this->countMemberships($courseId, $userId));
            }
        }
    }

    public function testInvalidScopeLimitAndUnauthorizedRequestsCannotEnrollUsers(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = bin2hex(random_bytes(4));
        $first = $this->createUser('qa04cv1_'.$suffix, '', '', 'ROLE_STUDENT');
        $second = $this->createUser('qa04cv2_'.$suffix, '', '', 'ROLE_STUDENT');
        $foreign = $this->createUser('qa04cforeign_'.$suffix);
        $existing = $this->createUser('qa04cexisting_'.$suffix, '', '', 'ROLE_STUDENT');
        $existingId = (int) $existing->getId();
        $courseA = $this->createCourse('QA04CVA'.$suffix);
        $courseB = $this->createCourse('QA04CVB'.$suffix);
        $foreignCourse = $this->createCourse('QA04CFOREIGN'.$suffix);
        $foreignCode = $foreignCourse->getCode();
        $this->connection()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$foreignCourse->getId()]);
        $ids = [(int) $first->getId(), (int) $second->getId()];
        $foreignId = (int) $foreign->getId();
        $codes = [$courseA->getCode(), $courseB->getCode()];
        $courseIds = [(int) $courseA->getId(), (int) $courseB->getId()];
        $this->connection()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreignId]);
        // The profile picker must read the relation used by the forms, not the social tag relation.
        $variable = 'qa04ctag'.$suffix;
        $conn = $this->connection();
        $conn->executeStatement("INSERT INTO extra_field (item_type, value_type, variable, display_text, field_order, visible_to_self, visible_to_others, changeable, filter, created_at, auto_remove) VALUES (1, 10, ?, ?, 1, 1, 1, 1, 1, '2020-01-01 00:00:00', 0)", [$variable, $variable]);
        $fieldId = (int) $conn->lastInsertId();
        foreach ([[$ids[0], 'localtag'], [$foreignId, 'foreigntag']] as [$userId, $tag]) {
            $conn->executeStatement('INSERT INTO tag (field_id, tag, count) VALUES (?, ?, 1)', [$fieldId, $tag]);
            $tagId = (int) $conn->lastInsertId();
            $conn->executeStatement('INSERT INTO extra_field_rel_tag (field_id, tag_id, item_id) VALUES (?, ?, ?)', [$fieldId, $tagId, $userId]);
        }
        $client->loginUser($admin);
        $client->request('GET', $this->url().'&userLetter=&courseLetter=');
        self::assertResponseIsSuccessful();
        $options = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertContains($ids[0], array_column($options['users'], 'id'));
        self::assertNotContains($foreignId, array_column($options['users'], 'id'));
        self::assertContains($codes[0], array_column($options['courses'], 'code'));
        self::assertNotContains($foreignCode, array_column($options['courses'], 'code'));
        $fields = array_column($options['fields'], null, 'key');
        self::assertSame(['localtag'], array_column($fields['field_'.$variable]['options'], 'value'));
        $client->request('GET', $this->url().'&userLetter=&field_'.$variable.'=localtag');
        self::assertResponseIsSuccessful();
        $filtered = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame([$ids[0]], array_column($filtered['users'], 'id'));

        $this->post($client, $ids, [$codes[0], $foreignCode]);
        self::assertResponseStatusCodeSame(404);
        $this->post($client, [$ids[0], $foreignId], $codes);
        self::assertResponseStatusCodeSame(404);
        $this->post($client, $ids, [$codes[0], 'QA04CMISSING'.$suffix]);
        self::assertResponseStatusCodeSame(404);
        $this->post($client, [], $codes);
        self::assertResponseStatusCodeSame(400);
        $this->post($client, $ids, $codes, 'cross-site');
        self::assertResponseStatusCodeSame(403);
        $seed = $this->post($client, [$existingId], [$codes[1]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['enrolled'], array_column($seed['results'], 'status'));
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::LIMIT, true);

        try {
            $settings->updateSetting(self::LIMIT, '2');
            $this->post($client, $ids, $codes);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, $this->countMemberships($courseIds[1], $existingId));
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::LIMIT, $original);
        }
        foreach ($courseIds as $courseId) {
            foreach ($ids as $userId) {
                self::assertSame(0, $this->countMemberships($courseId, $userId));
            }
        }
        $student = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $ids[0]);
        self::assertInstanceOf(User::class, $student);
        $client->loginUser($student);
        $this->post($client, $ids, $codes);
        self::assertResponseStatusCodeSame(403);
    }

    private function url(): string
    {
        return rtrim($this->getAccessUrl()->getUrl(), '/').self::ENDPOINT;
    }

    private function post(KernelBrowser $client, array $ids, array $codes, string $site = 'same-origin'): array
    {
        $client->request('POST', $this->url(), ['userIds' => json_encode($ids), 'courseCodes' => json_encode($codes)], [], ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ACCEPT' => 'application/json']);

        return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function countMemberships(int $courseId, int $userId): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$courseId, $userId]);
    }
}
