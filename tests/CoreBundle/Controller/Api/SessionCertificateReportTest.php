<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionCertificateReportTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSessionScopeDatesFiltersAndCsv(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $db->beginTransaction();

        try {
            $suffix = bin2hex(random_bytes(4));
            $hr = $this->createUser('hr'.$suffix, '', '', 'ROLE_HR');
            $hr->setTimezone('America/Lima');
            $student = $this->createUser('student'.$suffix, '', '', 'ROLE_STUDENT');
            $admin = $this->getAdmin();
            $course = $this->createCourse('course'.$suffix);
            $session = $this->createSession('session'.$suffix);
            $other = $this->createSession('other'.$suffix);
            foreach ([$session, $other] as $target) {
                $em->persist((new SessionRelCourse())->setCourse($course)->setSession($target));
            }
            $em->persist((new SessionRelUser())->setUser($hr)->setSession($session)->setRelationType(Session::HRM));
            $em->persist((new SessionRelUser())->setUser($hr)->setSession($other)->setRelationType(Session::STUDENT));
            $field = (new ExtraField())->setItemType(ExtraField::USER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)
                ->setVariable('qa'.$suffix)->setDisplayText('QA '.$suffix)->setFilter(true)->setFieldOrder(1)
            ;
            $em->persist($field);
            $em->persist((new ExtraFieldValues())->setField($field)->setItemId($student->getId())->setFieldValue('=Iquitos0'));
            $category = (new GradebookCategory())->setTitle('QA')->setCourse($course)->setSession($session)
                ->setUser($admin)->setWeight(100)->setVisible(true)
            ;
            $em->persist($category);
            $em->flush();
            foreach ([81 => '2026-12-21 04:59:59', 92 => '2026-12-21 05:00:00'] as $score => $time) {
                $certificate = (new GradebookCertificate())->setCategory($category)->setUser($student)
                    ->setCreatedAt(new DateTime($time))->setScoreCertificate($score)->setPathCertificate($suffix.$score.'.html')
                ;
                $certificate->setCreator($admin);
                $em->persist($certificate);
                $em->flush();
                $db->update('gradebook_certificate', ['created_at' => $time], ['id' => $certificate->getId()]);
            }
            $sid = $session->getId();
            $otherId = $other->getId();
            $uid = $student->getId();
            $hrId = $hr->getId();
            $adminId = $admin->getId();
            $path = '/api/global-reporting/session-certificates';
            $read = static function (string $query, int $status = 200) use ($client, $server, $path): array {
                $client->request('GET', $path.'?'.$query, [], [], $server);
                self::assertResponseStatusCodeSame($status);

                return 200 === $status ? json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
            };
            $login = static function (int $id) use ($em, $client): void {
                $em->clear();
                $client->loginUser($em->find(User::class, $id));
            };
            $login($hrId);
            $ids = array_map('intval', array_column($read('')['sessions'], 'sessionId'));
            self::assertContains($sid, $ids);
            self::assertNotContains($otherId, $ids);
            $read('session_id='.$otherId, 403);
            $base = 'session_id='.$sid;
            $read($base.'&date_begin=2026-02-30', 400);
            $read($base.'&date_begin=2026-12-21&date_end=2026-12-20', 400);
            $read($base.'&extra_missing'.$suffix.'=x', 400);
            self::assertSame(2, $read($base)['total']);
            self::assertCount(1, $read($base.'&size=1&page=2')['items']);
            self::assertSame(1, $read($base.'&date_begin=2026-12-21')['total']);
            self::assertSame(1, $read($base.'&date_end=2026-12-20')['total']);
            self::assertSame(0, $read($base.'&extra_qa'.$suffix.'=absent')['total']);
            $filter = $base.'&date_begin=2026-12-20&date_end=2026-12-20&extra_qa'.$suffix.'=iquitos0';
            $data = $read($filter);
            self::assertSame(1, $data['total']);
            self::assertSame(81, (int) $data['items'][0]['score']);
            self::assertSame('2026-12-20 23:59:59', $data['items'][0]['issued']);
            $client->request('GET', $path.'.csv?'.$filter, [], [], $server);
            self::assertResponseIsSuccessful();
            $csv = $client->getInternalResponse()->getContent();
            self::assertStringContainsString("'=Iquitos0", $csv);
            self::assertStringContainsString('2026-12-20 23:59:59', $csv);
            self::assertStringNotContainsString('2026-12-21 00:00:00', $csv);
            $client->request('GET', $path.'.csv?session_id='.$otherId, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $login($uid);
            $read($base, 403);
            $login($adminId);
            self::assertSame(2, $read($base)['total']);
            $db->delete('access_url_rel_user', ['user_id' => $uid, 'access_url_id' => $portal->getId()]);
            self::assertSame(0, $read($base)['total']);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
