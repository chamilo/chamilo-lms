<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\Tests\ChamiloTestTrait;
use ExtraField;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class ExtraFieldAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testUserAndCourseDefinitionsAreSeparatedAndProtected(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $request = static function (string $method, string $path, ?array $payload = null, array $headers = []) use ($client, $server): array {
            $client->request($method, $path.'?cid=0&sid=0&gid=0', [], [], array_replace($server, $headers), null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));

            return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        };
        $userPath = '/admin/user-extra-field-data';
        $coursePath = '/admin/course-extra-field-data';
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa07bmanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $student = $this->createUser('qa07bstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $client->loginUser($admin);
            $payload = [
                'displayText' => 'QA department', 'variable' => 'qa07b_'.$suffix, 'valueType' => 4,
                'description' => '<p>Department</p>', 'helperText' => 'Choose a department', 'defaultValue' => '',
                'fieldOrder' => 45, 'visibleToSelf' => true, 'visibleToOthers' => false, 'changeable' => true,
                'filter' => true, 'autoRemove' => true, 'possibleValues' => 'Sales;Support',
            ];
            $list = $request('GET', $userPath);
            self::assertResponseIsSuccessful();
            self::assertCount(28, $list['types']);
            $user = (int) $request('POST', $userPath.'/0', $payload)['id'];
            self::assertResponseStatusCodeSame(201);
            $course = (int) $request('POST', $coursePath.'/0', $payload)['id'];
            self::assertResponseStatusCodeSame(201);
            $u = $userPath.'/'.$user;
            $c = $coursePath.'/'.$course;
            $userDetail = $request('GET', $u);
            self::assertResponseIsSuccessful();
            self::assertTrue($userDetail['field']['autoRemove']);
            self::assertSame(1, (int) $db->fetchOne('SELECT auto_remove FROM extra_field WHERE id = ?', [$user]));
            self::assertCount(2, $userDetail['options']);
            $courseDetail = $request('GET', $c);
            self::assertResponseIsSuccessful();
            self::assertArrayNotHasKey('autoRemove', $courseDetail['field']);
            self::assertSame(0, (int) $db->fetchOne('SELECT auto_remove FROM extra_field WHERE id = ?', [$course]));
            self::assertSame($payload['variable'], $courseDetail['field']['variable']);
            self::assertNotContains($course, array_column($request('GET', $userPath)['items'], 'id'));
            self::assertNotContains($user, array_column($request('GET', $coursePath)['items'], 'id'));
            $request('POST', $userPath.'/0', $payload);
            self::assertResponseStatusCodeSame(422);
            $request('GET', $userPath.'/'.$course);
            self::assertResponseStatusCodeSame(404);
            $request('GET', $coursePath.'/'.$user);
            self::assertResponseStatusCodeSame(404);
            $request('GET', '/admin/session-extra-field-data/'.$user);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $coursePath.'/'.$user, $payload);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $coursePath.'/'.$user.'/delete', ['confirmed' => true]);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $u, array_replace($payload, ['revision' => $userDetail['revision'], 'autoRemove' => 'true']));
            self::assertResponseStatusCodeSame(422);
            $request('POST', $u, array_replace($payload, ['revision' => $userDetail['revision'], 'autoRemove' => false]));
            self::assertResponseIsSuccessful();
            $request('POST', $u, array_replace($payload, ['revision' => $userDetail['revision']]));
            self::assertResponseStatusCodeSame(409);
            $userDetail = $request('GET', $u);
            self::assertFalse($userDetail['field']['autoRemove']);
            $request('POST', $u, array_replace($payload, ['revision' => $userDetail['revision']]), ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $foreignOption = $courseDetail['options'][0]['id'];
            $request('GET', $u.'/translations/'.$foreignOption);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $u.'/options/'.$foreignOption, ['revision' => $userDetail['revision']]);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $c.'/options/0', [
                'revision' => $courseDetail['revision'], 'displayText' => 'Operations', 'value' => 'operations',
                'optionOrder' => 3, 'priority' => '2', 'priorityMessage' => 'Info',
            ]);
            self::assertResponseStatusCodeSame(201);
            $courseDetail = $request('GET', $c);
            self::assertCount(3, $courseDetail['options']);
            $language = $em->getRepository(Language::class)->createQueryBuilder('l')
                ->where('l.isocode <> :locale')->setParameter('locale', self::getContainer()->getParameter('locale'))
                ->orderBy('l.id', 'ASC')->setMaxResults(1)->getQuery()->getOneOrNullResult()
            ;
            self::assertInstanceOf(Language::class, $language);
            $db->update('language', ['available' => 1], ['id' => $language->getId()]);
            $em->refresh($language);
            foreach ([$u.'/translations/0', $c.'/translations/'.$foreignOption] as $path) {
                $state = $request('GET', $path);
                self::assertResponseIsSuccessful();
                $saved = $request('POST', $path, ['revision' => $state['revision'], 'translations' => [['id' => $language->getId(), 'value' => 'Translated QA']]]);
                self::assertResponseIsSuccessful();
                self::assertSame('Translated QA', array_column($saved['translations'], 'value', 'id')[$language->getId()]);
            }
            $from = $courseDetail['options'][0]['id'];
            $to = $courseDetail['options'][1]['id'];
            $workflowPath = $c.'/workflow/'.STUDENT;
            $matrix = $request('GET', $workflowPath);
            self::assertResponseIsSuccessful();
            $request('POST', $workflowPath, ['revision' => $matrix['revision'], 'transitions' => [$from.':'.$userDetail['options'][0]['id']]]);
            self::assertResponseStatusCodeSame(422);
            $saved = $request('POST', $workflowPath, ['revision' => $matrix['revision'], 'transitions' => [$from.':'.$to]]);
            self::assertResponseIsSuccessful();
            self::assertSame([$from.':'.$to], $saved['transitions']);
            $request('POST', $workflowPath, ['revision' => $saved['revision'], 'transitions' => []]);
            self::assertResponseIsSuccessful();
            foreach ([$student, $manager] as $actor) {
                $client->loginUser($actor);
                foreach ([$u, $c] as $path) {
                    $request('GET', $path);
                    self::assertResponseStatusCodeSame(403);
                    $request('POST', $path.'/delete', ['confirmed' => true]);
                    self::assertResponseStatusCodeSame(403);
                }
            }
            $client->loginUser($admin);
            foreach ([$u, $c] as $path) {
                $state = $request('GET', $path);
                self::assertResponseIsSuccessful();
                $request('POST', $path.'/delete', ['revision' => $state['revision'], 'confirmed' => true]);
                self::assertResponseIsSuccessful();
            }
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field WHERE id IN (?, ?)', [$user, $course]));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    public function testTheFieldsOfEveryItemCanBeManaged(): void
    {
        $client = self::createClient();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $request = static function (string $method, string $path, ?array $payload = null) use ($client, $server): array {
            $client->request($method, $path.'?cid=0&sid=0&gid=0', [], [], $server, null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));

            return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        };
        $variable = 'every_'.bin2hex(random_bytes(4));
        $payload = [
            'displayText' => 'Every item', 'variable' => $variable, 'valueType' => 4, 'description' => '', 'helperText' => '',
            'defaultValue' => '', 'fieldOrder' => 1, 'visibleToSelf' => false, 'visibleToOthers' => false, 'changeable' => false,
            'filter' => false, 'possibleValues' => 'One;Two',
        ];
        $db = $this->getEntityManager()->getConnection();
        $admin = $this->getAdmin();
        $client->loginUser($admin);

        // The same name can be used once per type of item.
        $types = ExtraField::getTypeList();
        $handlers = array_diff($request('GET', '/admin/extra-field-directory-data')['types'], ['user']);
        self::assertGreaterThan(20, \count($handlers));
        foreach ($handlers as $handler) {
            $id = (int) ($request('POST', '/admin/'.$handler.'-extra-field-data/0', $payload)['id'] ?? 0);
            self::assertResponseStatusCodeSame(201, $handler);
            self::assertSame((int) $types[$handler], (int) $db->fetchOne('SELECT item_type FROM extra_field WHERE id = ?', [$id]), $handler);
            self::assertContains($id, array_column($request('GET', '/admin/'.$handler.'-extra-field-data')['items'], 'id'), $handler);
        }

        $path = '/admin/work-extra-field-data';
        $id = (int) $db->fetchOne('SELECT id FROM extra_field WHERE variable = ? AND item_type = ?', [$variable, $types['work']]);
        $request('GET', '/admin/lp-extra-field-data/'.$id);
        self::assertResponseStatusCodeSame(404);

        $detail = $request('GET', $path.'/'.$id);
        self::assertSame(['One', 'Two'], array_column($detail['options'], 'displayText'));
        self::assertArrayNotHasKey('autoRemove', $detail['field']);
        $request('POST', $path.'/'.$id, array_replace($payload, ['revision' => $detail['revision'], 'visibleToSelf' => true, 'changeable' => true]));
        self::assertResponseIsSuccessful();
        self::assertSame([1, 1, 0], array_map('intval', (array) $db->fetchNumeric('SELECT visible_to_self, changeable, visible_to_others FROM extra_field WHERE id = ?', [$id])));

        $request('GET', '/admin/unknown-extra-field-data');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($this->createUser('every_'.$variable, '', '', 'ROLE_TEACHER'));
        $request('GET', $path.'/'.$id);
        self::assertResponseStatusCodeSame(403);
        $request('POST', $path.'/'.$id.'/delete', ['revision' => $detail['revision'], 'confirmed' => true]);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($admin);
        $detail = $request('GET', $path.'/'.$id);
        $request('POST', $path.'/'.$id.'/delete', ['revision' => $detail['revision'], 'confirmed' => true]);
        self::assertResponseIsSuccessful();
        self::assertFalse($db->fetchOne('SELECT id FROM extra_field WHERE id = ?', [$id]));
    }
}
