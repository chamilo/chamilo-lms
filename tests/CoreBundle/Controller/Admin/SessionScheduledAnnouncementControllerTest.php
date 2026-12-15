<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionScheduledAnnouncementControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSchedulesAreManagedInTheAuthorizedSessionOnly(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $db = $this->getEntityManager()->getConnection();
        $setting = ['access_url' => $portal->getId(), 'category' => 'announcement', 'variable' => 'allow_scheduled_announcements'];
        $db->beginTransaction();

        try {
            $db->update('settings', ['selected_value' => 'true'], $setting);
            $db->update('settings', ['selected_value' => 'false'], ['access_url' => $portal->getId(), 'category' => 'session', 'variable' => 'allow_session_admins_to_manage_all_sessions']);
            $session = $this->createSession('QA B33 V2 duration');
            $session->setDuration(30)->setAccessStartDate(null)->setAccessEndDate(null);
            $fixed = $this->createSession('QA B33 V2 fixed');
            $fixed->setDuration(0)->setAccessStartDate(new DateTime('2099-01-01 UTC'))->setAccessEndDate(new DateTime('2099-02-01 UTC'));
            $this->getEntityManager()->flush();
            $sessionId = $session->getId();
            $fixedId = $fixed->getId();
            $base = '/admin/session-announcements-data/'.$sessionId;
            $fixedBase = '/admin/session-announcements-data/'.$fixedId;
            $client->loginUser($this->getAdmin());
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
            if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
                $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
                if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                    $server['HTTPS'] = 'on';
                }
            }
            $client->request('GET', $base, [], [], $server);
            self::assertResponseIsSuccessful();
            $payload = ['mode' => 'enrollment', 'days' => '0', 'subject' => 'Welcome', 'message' => '<p>Welcome</p>'];
            $client->request('POST', $base, $payload, [], $server);
            self::assertResponseStatusCodeSame(201);
            $id = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM relative_scheduled_announcement WHERE announcement_id = ?', [$id]));
            $client->request('POST', $fixedBase.'/'.$id, $payload, [], $server);
            self::assertResponseStatusCodeSame(400); // Enrollment schedules are not valid for fixed sessions.
            $client->request('DELETE', $fixedBase.'/'.$id, [], [], $server);
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', $base.'/'.$id, array_replace($payload, ['subject' => 'Updated']), [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame('Updated', $db->fetchOne('SELECT subject FROM scheduled_announcements WHERE id = ?', [$id]));
            $client->request('POST', $base, array_replace($payload, ['days' => '31']), [], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', $fixedBase, ['mode' => 'session', 'reference' => 'start', 'direction' => 'after', 'days' => '2', 'subject' => 'Fixed', 'message' => '<p>Fixed</p>'], [], $server);
            self::assertResponseStatusCodeSame(201);
            $fixedAnnouncement = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame('2099-01-03 00:00:00', $db->fetchOne('SELECT date FROM scheduled_announcements WHERE id = ?', [$fixedAnnouncement]));
            $client->request('POST', $fixedBase.'/'.$id, ['mode' => 'fixed', 'date' => '2099-01-02T00:00:00Z', 'subject' => 'Foreign', 'message' => '<p>Foreign</p>'], [], $server);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([$id], array_column($data['items'], 'id'));
            $client->request('DELETE', $base.'/'.$id, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM relative_scheduled_announcement WHERE announcement_id = ?', [$id]));
            $manager = $this->createUser('b33_v2_manager', '', '', 'ROLE_SESSION_MANAGER');
            $client->loginUser($manager);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $student = $this->createUser('b33_v2_student', '', '', 'ROLE_STUDENT');
            $client->loginUser($student);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/run', [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
