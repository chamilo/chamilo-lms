<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionCategoryAdminControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCategoryLifecycleAssignmentAndDeletionRespectScope(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $student = $this->createUser('qa05category'.$suffix, '', '', 'ROLE_STUDENT');
            $manager = $this->createUser('qa05categorymanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $foreignPortal = (new AccessUrl())
                ->setUrl('https://qa05-category-'.$suffix.'.example.org/')
                ->setActive(1)
                ->setCreator($admin)
                ->setSuperior($portal)
            ;
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreignCategory = (new SessionCategory())->setTitle('QA05 foreign '.$suffix)->setUrl($foreignPortal);
            $foreignSession = (new Session())->setTitle('QA05 foreign '.$suffix)->addAccessUrl($foreignPortal)->setCategory($foreignCategory);
            $shared = $this->createSession('QA05 shared '.$suffix);
            $shared->addAccessUrl($foreignPortal);
            $kept = $this->createSession('QA05 kept '.$suffix);
            $moved = $this->createSession('QA05 moved '.$suffix);
            $dropped = $this->createSession('QA05 dropped '.$suffix);
            $kept->addUserInSession(Session::STUDENT, $student)->addSessionAdmin($manager);
            foreach ([$foreignCategory, $foreignSession, $shared, $kept] as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $foreignCategoryId = (int) $foreignCategory->getId();
            $foreignSessionId = (int) $foreignSession->getId();
            $sharedId = (int) $shared->getId();
            $keptId = (int) $kept->getId();
            $movedId = (int) $moved->getId();
            $droppedId = (int) $dropped->getId();
            $studentId = (int) $student->getId();
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM access_url_rel_session WHERE session_id = ?', [$sharedId]));
            self::assertSame([(int) $foreignPortal->getId()], array_map('intval', $db->fetchFirstColumn('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ?', [$foreignSessionId])));
            $client->loginUser($admin);
            $base = '/admin/session-category-data';
            $query = '?cid=0&sid=0&gid=0';
            $form = $base.'/form/0'.$query;
            $client->request('GET', $form, [], [], $server);
            self::assertResponseIsSuccessful();
            $payload = ['title' => 'QA05 A '.$suffix, 'date_start' => '2030-01-01', 'date_end' => '2030-12-31'];
            $this->post($client, $form, array_replace($payload, ['date_start' => '2030-02-30']), $server);
            self::assertResponseStatusCodeSame(400);
            $this->post($client, $form, array_replace($payload, ['date_end' => '2030-01-01']), $server);
            self::assertResponseStatusCodeSame(400);
            $this->post($client, $form, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $form, $payload, $server);
            self::assertResponseIsSuccessful();
            $categoryId = $this->data($client)['id'];
            self::assertSame((int) $portal->getId(), (int) $db->fetchOne('SELECT access_url_id FROM session_category WHERE id = ?', [$categoryId]));
            $this->post($client, $form, array_replace($payload, ['title' => 'QA05 B '.$suffix, 'date_end' => null]), $server);
            self::assertResponseIsSuccessful();
            $otherId = $this->data($client)['id'];
            $client->request('GET', $base.$query.'&q='.$suffix.'&limit=1&sort=title&order=ASC', [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(2, $this->data($client)['total']);
            self::assertSame([$categoryId], array_column($this->data($client)['items'], 'id'));
            $client->request('GET', $base.$query.'&q='.$suffix.'&limit=1&page=2&sort=title&order=ASC', [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$otherId], array_column($this->data($client)['items'], 'id'));
            $edit = $base.'/form/'.$categoryId.$query;
            $client->request('GET', $edit, [], [], $server);
            self::assertResponseIsSuccessful();
            $state = $this->data($client);
            $editPayload = array_replace($payload, ['title' => 'QA05 A renamed '.$suffix, 'date_end' => null, 'revision' => $state['revision']]);
            $this->post($client, $edit, $editPayload, $server);
            self::assertResponseIsSuccessful();
            self::assertSame($editPayload['title'], $db->fetchOne('SELECT title FROM session_category WHERE id = ?', [$categoryId]));
            self::assertNull($db->fetchOne('SELECT date_end FROM session_category WHERE id = ?', [$categoryId]));
            $this->post($client, $edit, $editPayload, $server);
            self::assertResponseStatusCodeSame(409);
            $client->request('GET', $base.'/form/'.$foreignCategoryId.$query, [], [], $server);
            self::assertResponseStatusCodeSame(404);
            $this->post($client, $base.'/form/'.$foreignCategoryId.$query, $editPayload, $server);
            self::assertResponseStatusCodeSame(404);

            $db->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$categoryId, $keptId]);
            $db->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$otherId, $movedId]);
            $assign = $base.'/assignment/'.$categoryId.$query;
            $client->request('GET', $assign, [], [], $server);
            self::assertResponseIsSuccessful();
            $state = $this->data($client);
            self::assertContains($keptId, array_column($state['assigned'], 'id'));
            self::assertContains($movedId, array_column($state['available'], 'id'));
            self::assertNotContains($foreignSessionId, array_column($state['available'], 'id'));
            self::assertNotContains($sharedId, array_column($state['available'], 'id'));
            $selection = ['added' => [['id' => $movedId, 'categoryId' => $otherId]], 'removed' => [], 'revision' => $state['revision']];
            self::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_session_admins_to_manage_all_sessions', 'false');
            $client->loginUser($manager);
            $client->request('GET', $assign, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($keptId, array_column($this->data($client)['assigned'], 'id'));
            self::assertNotContains($movedId, array_column($this->data($client)['available'], 'id'));
            $this->post($client, $assign, $selection, $server);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($admin);
            $this->post($client, $assign, array_replace($selection, ['added' => [['id' => $sharedId, 'categoryId' => null]]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $assign, array_replace($selection, ['added' => [['id' => $movedId, 'categoryId' => null]]]), $server);
            self::assertResponseStatusCodeSame(409);
            $this->post($client, $assign, $selection, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $assign, $selection, $server);
            self::assertResponseIsSuccessful();
            self::assertSame($categoryId, (int) $db->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$movedId]));
            $this->post($client, $assign, $selection, $server);
            self::assertResponseStatusCodeSame(409);
            $client->request('GET', $assign, [], [], $server);
            $this->post($client, $assign, ['added' => [], 'removed' => [$keptId, $movedId], 'revision' => $this->data($client)['revision']], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('GET', $assign, [], [], $server);
            $this->post($client, $assign, ['added' => [], 'removed' => [$movedId], 'revision' => $this->data($client)['revision']], $server);
            self::assertResponseIsSuccessful();
            self::assertNull($db->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$movedId]));

            $db->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$categoryId, $sharedId]);
            $client->request('GET', $base.$query.'&q='.$suffix, [], [], $server);
            $rows = array_column($this->data($client)['items'], null, 'id');
            self::assertFalse($rows[$categoryId]['canDelete']);
            $delete = $base.'/delete'.$query;
            $this->post($client, $delete, ['ids' => [$otherId, $categoryId], 'deleteSessions' => false, 'revisions' => [$categoryId => $rows[$categoryId]['revision'], $otherId => $rows[$otherId]['revision']]], $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_category WHERE id IN (?, ?)', [$categoryId, $otherId]));
            $db->executeStatement('UPDATE session SET session_category_id = NULL WHERE id = ?', [$sharedId]);
            $client->request('GET', $base.$query.'&q='.$suffix, [], [], $server);
            $rows = array_column($this->data($client)['items'], null, 'id');
            $this->post($client, $delete, ['ids' => [$categoryId], 'deleteSessions' => false, 'revisions' => [$categoryId => $rows[$categoryId]['revision']]], $server);
            self::assertResponseIsSuccessful();
            self::assertFalse($db->fetchOne('SELECT id FROM session_category WHERE id = ?', [$categoryId]));
            self::assertNull($db->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$keptId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$keptId, $studentId, Session::STUDENT]));

            $db->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$otherId, $droppedId]);
            $db->executeStatement('UPDATE session SET parent_id = ? WHERE id = ?', [$droppedId, $keptId]);
            $client->request('GET', $base.$query.'&q='.$suffix, [], [], $server);
            $rows = array_column($this->data($client)['items'], null, 'id');
            $cascade = ['ids' => [$otherId], 'deleteSessions' => true, 'revisions' => [$otherId => $rows[$otherId]['revision']]];
            $this->post($client, $delete, $cascade, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame($otherId, (int) $db->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$droppedId]));
            $db->executeStatement('UPDATE session SET parent_id = NULL WHERE id = ?', [$keptId]);
            $this->post($client, $delete, $cascade, $server);
            self::assertResponseIsSuccessful();
            self::assertFalse($db->fetchOne('SELECT id FROM session WHERE id = ?', [$droppedId]));
            self::assertFalse($db->fetchOne('SELECT id FROM session_category WHERE id = ?', [$otherId]));
            self::assertSame($foreignSessionId, (int) $db->fetchOne('SELECT id FROM session WHERE id = ?', [$foreignSessionId]));
            $client->loginUser($student);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $em->clear();
        }
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
