<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CatalogueSessionRelAccessUrlRelUsergroup;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionEditControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testGeneralAndCatalogueEditionPreserveMembershipsAndScope(): void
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
            $student = $this->createUser('qa05editstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $teacher = $this->createUser('qa05editteacher'.$suffix, '', '', 'ROLE_TEACHER');
            $hrm = $this->createUser('qa05edithrm'.$suffix, '', '', 'ROLE_HR');
            $course = $this->createCourse('QA05 edit course '.$suffix);
            $session = $this->createSession('QA05 edit '.$suffix);
            $other = $this->createSession('QA05 parent '.$suffix);
            // Resource listeners require an explicit portal before persisting new resources.
            $foreignPortal = (new AccessUrl())
                ->setUrl('https://qa05-edit-'.$suffix.'.example.org/')
                ->setActive(1)
                ->setCreator($admin)
                ->setSuperior($portal)
            ;
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreignSession = (new Session())->setTitle('QA05 foreign '.$suffix)->addAccessUrl($foreignPortal);
            $category = (new SessionCategory())->setTitle('QA05 category '.$suffix)->setUrl($portal);
            $group = (new Usergroup())->setTitle('QA05 class '.$suffix)->setCreator($admin)->addAccessUrl($portal);
            $foreignGroup = (new Usergroup())->setTitle('QA05 foreign class '.$suffix)->setCreator($admin)->addAccessUrl($foreignPortal);
            $utc = new DateTimeZone('UTC');
            $start = new DateTime('2099-01-01 12:00:23', $utc);
            $end = new DateTime('2099-02-01 12:00:45', $utc);
            $individualEnd = new DateTime('2099-03-01 12:00:00', $utc);
            $session->setDuration(0)->setAccessStartDate($start)->setAccessEndDate($end)
                ->setDisplayStartDate($start)->setDisplayEndDate($end)
                ->setCoachAccessStartDate(null)->setCoachAccessEndDate(null)
                ->setDaysToReinscription(5)->setDaysToNewRepetition(7)->setValidityInDays(60)->setLastRepetition(true)
                ->addCourse($course)->setNbrCourses(1)
                ->addUserInSession(Session::STUDENT, $student)->addUserInSession(Session::DRH, $hrm)
            ;
            $session->addUserInCourse(Session::STUDENT, $student, $course);
            $session->addUserInCourse(Session::COURSE_COACH, $teacher, $course);
            $session->getStudentSubscriptions()->first()->setAccessEndDate($individualEnd);
            foreach ([$category, $group, $foreignGroup, $foreignSession] as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $id = (int) $session->getId();
            $otherId = (int) $other->getId();
            $groupId = (int) $group->getId();
            $foreignGroupId = (int) $foreignGroup->getId();
            $foreignSessionId = (int) $foreignSession->getId();
            $studentId = (int) $student->getId();
            $teacherId = (int) $teacher->getId();
            $hrmId = (int) $hrm->getId();
            $categoryId = (int) $category->getId();
            self::assertNotSame($portal->getId(), $foreignPortal->getId());
            self::assertSame([(int) $foreignPortal->getId()], array_map('intval', $db->fetchFirstColumn('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ?', [$foreignSessionId])));
            self::assertCount(1, $foreignGroup->getUrls());
            self::assertSame($foreignPortal->getId(), $foreignGroup->getUrls()->first()->getUrl()->getId());
            $em->persist((new CatalogueSessionRelAccessUrlRelUsergroup())->setSession($session)->setAccessUrl($portal)->setUsergroup(null));
            $em->persist((new CatalogueSessionRelAccessUrlRelUsergroup())->setSession($other)->setAccessUrl($portal)->setUsergroup($group));
            $em->flush();
            $client->loginUser($admin);
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('session.enable_auto_reinscription', 'false');
            $settings->updateSetting('session.enable_session_replication', 'false');
            $query = '?cid=0&sid=0&gid=0';
            $path = '/admin/session-edit-data/'.$id.$query;
            $client->request('GET', $path, [], [], $server);
            self::assertResponseIsSuccessful();
            $state = $this->data($client);
            self::assertFalse($state['extraFields']['legacyRequired']);
            self::assertFalse($state['reinscription']);
            self::assertFalse($state['replication']);
            $payload = $this->formPayload($state);
            $payload['title'] = 'QA05 edited '.$suffix;
            $payload['coach_ids'] = [(string) $teacherId];
            $payload['session_category'] = (string) $categoryId;
            $payload['parent_id'] = (string) $otherId;
            $client->request('POST', $path, $payload, [], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $path, array_replace($payload, ['coach_ids' => [(string) $studentId]]), [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $path, array_replace($payload, ['parent_id' => (string) $id]), [], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', $path, array_replace($payload, ['parent_id' => (string) $foreignSessionId]), [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $path, array_replace($payload, ['title' => $other->getTitle()]), [], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame($payload['title'], $db->fetchOne('SELECT title FROM session WHERE id = ?', [$id]));
            self::assertSame('2099-01-01 12:00:23', $db->fetchOne('SELECT access_start_date FROM session WHERE id = ?', [$id]));
            self::assertSame('2099-02-01 12:00:45', $db->fetchOne('SELECT access_end_date FROM session WHERE id = ?', [$id]));
            self::assertSame('2099-03-01 12:00:00', $db->fetchOne('SELECT access_end_date FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $studentId, Session::STUDENT]));
            self::assertSame($categoryId, (int) $db->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$id]));
            self::assertSame($otherId, (int) $db->fetchOne('SELECT parent_id FROM session WHERE id = ?', [$id]));
            self::assertSame(5, (int) $db->fetchOne('SELECT days_to_reinscription FROM session WHERE id = ?', [$id]));
            self::assertSame(7, (int) $db->fetchOne('SELECT days_to_new_repetition FROM session WHERE id = ?', [$id]));
            self::assertSame(60, (int) $db->fetchOne('SELECT validity_in_days FROM session WHERE id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT last_repetition FROM session WHERE id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $teacherId, Session::GENERAL_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $hrmId, Session::DRH]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $course->getId()]));
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseStatusCodeSame(409);
            $client->request('GET', $path, [], [], $server);
            self::assertResponseIsSuccessful();
            $payload = $this->formPayload($this->data($client));
            $payload['access_mode'] = 'duration';
            $payload['duration'] = '14';
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND duration = 14 AND access_start_date IS NULL AND access_end_date IS NULL AND display_start_date IS NULL AND display_end_date IS NULL AND coach_access_start_date IS NULL AND coach_access_end_date IS NULL', [$id]));
            self::assertSame('2099-03-01 12:00:00', $db->fetchOne('SELECT access_end_date FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $studentId, Session::STUDENT]));
            self::assertSame((int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ?', [$id]), (int) $db->fetchOne('SELECT nbr_users FROM session WHERE id = ?', [$id]));

            $catalogue = '/admin/session-catalogue-access-data/'.$id.$query;
            $client->request('GET', $catalogue, [], [], $server);
            self::assertResponseIsSuccessful();
            $state = $this->data($client);
            self::assertContains($groupId, array_column($state['groups'], 'id'));
            self::assertNotContains($foreignGroupId, array_column($state['groups'], 'id'));
            self::assertSame([], $state['assigned']);
            self::assertTrue($state['unrestricted']);
            $selection = ['ids' => [$groupId], 'revision' => $state['revision'], 'replaceUnrestricted' => true];
            $this->post($client, $catalogue, array_replace($selection, ['replaceUnrestricted' => false]), $server);
            self::assertResponseStatusCodeSame(400);
            $this->post($client, $catalogue, array_replace($selection, ['ids' => [$foreignGroupId]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $catalogue, $selection, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $catalogue, $selection, $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$groupId], $this->data($client)['assigned']);
            self::assertFalse($this->data($client)['unrestricted']);
            $this->post($client, $catalogue, $selection, $server);
            self::assertResponseStatusCodeSame(409);
            $client->request('GET', $catalogue, [], [], $server);
            $this->post($client, $catalogue, ['ids' => [], 'revision' => $this->data($client)['revision']], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->data($client)['assigned']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM catalogue_session_rel_access_url_rel_usergroup WHERE session_id = ?', [$otherId]));
            $client->loginUser($student);
            $client->request('GET', $path, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $catalogue, [], [], $server);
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

    private function formPayload(array $state): array
    {
        $fields = $state['fields'];
        $parent = $fields['parent'];
        $coaches = array_column($fields['coach_ids'], 'id');
        unset($fields['parent'], $fields['coach_ids']);
        $fields = array_map(static fn (mixed $value): string => \is_bool($value) ? ($value ? '1' : '0') : (string) $value, $fields);
        $fields['parent_id'] = (string) ($parent['id'] ?? '');
        $fields['coach_ids'] = array_map('strval', $coaches);
        $fields['revision'] = $state['revision'];

        return $fields;
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
