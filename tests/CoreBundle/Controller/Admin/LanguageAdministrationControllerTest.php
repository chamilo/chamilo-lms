<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class LanguageAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdministrativeLanguagePermissionsAndProtectedDefault(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $db = $this->getEntityManager()->getConnection();
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $student = $this->createUser('qa07lang'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT');
            self::assertInstanceOf(User::class, $student);
            $base = '/admin/language-data';
            $query = '?cid=0&sid=0&gid=0';
            $client->loginUser($admin);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotEmpty($data['items']);
            self::assertArrayHasKey('canManage', $data);
            $defaults = array_values(array_filter($data['items'], static fn (array $row): bool => $row['iso'] === $data['default']));
            self::assertNotEmpty($defaults);
            self::assertTrue($defaults[0]['protected']);
            $id = $defaults[0]['id'];
            $client->request('POST', $base.'/availability'.$query, [], [], $server, '{"ids":["invalid"],"available":false}');
            self::assertResponseStatusCodeSame($data['canManage'] ? 400 : 403);
            $client->request('POST', $base.'/availability'.$query, [], [], $server, json_encode(['ids' => [$id], 'available' => false, 'force' => true], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame($data['canManage'] ? 200 : 403);
            if ($data['canManage']) {
                $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(0, $result['updated']);
                $iso = 'qa'.bin2hex(random_bytes(3));
                $language = (new Language())->setOriginalName($iso)->setEnglishName($iso)->setIsocode($iso)->setAvailable(true);
                $em = $this->getEntityManager();
                $em->persist($language);
                $em->flush();
                $course = $this->createCourse('QA language '.$iso);
                self::assertInstanceOf(Course::class, $course);
                $course->setCourseLanguageEntity($language);
                $em->flush();
                $languageId = (int) $language->getId();
                $courseId = (int) $course->getId();
                $client->request('GET', $base.$query, [], [], $server);
                self::assertResponseIsSuccessful();
                $list = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $rows = array_values(array_filter($list['items'], static fn (array $row): bool => $row['id'] === $languageId));
                self::assertTrue($rows[0]['used']);
                $client->request('POST', $base.'/availability'.$query, [], [], $server, json_encode(['ids' => [$languageId], 'available' => false], JSON_THROW_ON_ERROR));
                self::assertResponseIsSuccessful();
                $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(0, $result['updated']);
                self::assertSame($languageId, (int) $db->fetchOne('SELECT language_id FROM course WHERE id = ?', [$courseId]));
                $db->executeStatement('UPDATE user SET locale = ? WHERE id = ?', [$iso, (int) $student->getId()]);
                $client->request('POST', $base.'/availability'.$query, [], [], $server, json_encode(['ids' => [$languageId], 'available' => false, 'force' => true], JSON_THROW_ON_ERROR));
                self::assertResponseIsSuccessful();
                $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(1, $result['updated']);
                self::assertSame((int) $id, (int) $db->fetchOne('SELECT language_id FROM course WHERE id = ?', [$courseId]));
                self::assertSame($data['default'], $db->fetchOne('SELECT locale FROM user WHERE id = ?', [(int) $student->getId()]));
                self::assertSame(0, (int) $db->fetchOne('SELECT available FROM language WHERE id = ?', [$languageId]));
            }
            $client->request('POST', $base.'/availability'.$query, [], [], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']), '{}');
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($student);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/'.$id.'/name'.$query, [], [], $server, '{}');
            self::assertResponseStatusCodeSame(403);
        } finally {
            $db->rollBack();
        }
    }
}
