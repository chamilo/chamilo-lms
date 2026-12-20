<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class StudentLinkingRequestsControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdminWorkflowAndPortalScope(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = self::getContainer()->get(SettingsManager::class);
        $key = 'admin.show_link_request_hrm_user';
        $original = $settings->getSetting($key, true);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $endpoint = '/admin/student-linking-requests-data';
        $db->beginTransaction();

        try {
            $settings->updateSetting($key, 'true');
            $adminId = (int) $this->getAdmin()->getId();
            $hrm = $this->createUser('qalinkhrm'.$suffix, '', '', 'ROLE_HR');
            $otherHrm = $this->createUser('qalinkotherhrm'.$suffix, '', '', 'ROLE_HR');
            $outsideHrm = $this->createUser('qalinkoutsidehrm'.$suffix, '', '', 'ROLE_HR');
            $student = $this->createUser('qalinkstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $rejectStudent = $this->createUser('qalinkreject'.$suffix, '', '', 'ROLE_STUDENT');
            $outsideStudent = $this->createUser('qalinkoutside'.$suffix, '', '', 'ROLE_STUDENT');
            $teacher = $this->createUser('qalinkteacher'.$suffix, '', '', 'ROLE_TEACHER');
            $sessionAdmin = $this->createUser('qalinksession'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $hrmId = (int) $hrm->getId();
            $otherHrmId = (int) $otherHrm->getId();
            $outsideHrmId = (int) $outsideHrm->getId();
            $studentId = (int) $student->getId();
            $roles = [$hrmId, $studentId, (int) $teacher->getId(), (int) $sessionAdmin->getId()];
            $make = static function (User $user, User $friend, int $type) use ($em): UserRelUser {
                $relation = (new UserRelUser())->setUser($user)->setFriend($friend)->setRelationType($type);
                $em->persist($relation);

                return $relation;
            };
            $pending = $make($student, $hrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $reject = $make($rejectStudent, $hrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $foreign = $make($outsideStudent, $hrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $other = $make($student, $otherHrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $social = $make($student, $hrm, UserRelUser::USER_RELATION_TYPE_FRIEND);
            // Independent directional HR manager links must not be removed together.
            $linked = $make($otherHrm, $hrm, UserRelUser::USER_RELATION_TYPE_HRM);
            $inverse = $make($hrm, $otherHrm, UserRelUser::USER_RELATION_TYPE_HRM);
            $duplicate = $make($otherHrm, $hrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $em->flush();
            $pendingId = (int) $pending->getId();
            $rejectId = (int) $reject->getId();
            $foreignId = (int) $foreign->getId();
            $otherId = (int) $other->getId();
            $socialId = (int) $social->getId();
            $linkedId = (int) $linked->getId();
            $inverseId = (int) $inverse->getId();
            $duplicateId = (int) $duplicate->getId();
            foreach ([$outsideHrmId, (int) $outsideStudent->getId()] as $id) {
                $db->delete('access_url_rel_user', ['user_id' => $id, 'access_url_id' => $portal->getId()]);
            }
            $login = static function (int $id) use ($client, $em): void {
                $em->clear();
                $client->loginUser($em->find(User::class, $id));
            };
            $request = static function (string $method, string $path, int $status = 200) use ($client, $server): array {
                $client->request($method, $path, [], [], $server);
                self::assertResponseStatusCodeSame($status);

                return 200 === $status ? json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
            };
            $type = static fn (int $id) => $db->fetchOne('SELECT relation_type FROM user_rel_user WHERE id = ?', [$id]);

            $login($adminId);
            self::assertTrue($request('GET', $endpoint)['enabled']);
            $search = $request('GET', $endpoint.'/search?q='.$suffix);
            $ids = array_column($search['items'], 'id');
            self::assertContains($hrmId, $ids);
            self::assertContains($otherHrmId, $ids);
            self::assertNotContains($outsideHrmId, $ids);
            self::assertNotContains($studentId, $ids);
            $list = $request('GET', $endpoint.'/'.$hrmId);
            self::assertEqualsCanonicalizing([$pendingId, $rejectId, $duplicateId], array_column($list['pending'], 'id'));
            self::assertSame([$linkedId], array_column($list['linked'], 'id'));
            $request('GET', $endpoint.'/'.$outsideHrmId, 404);
            $request('GET', $endpoint.'/'.$studentId, 404);

            foreach ([$foreignId, $otherId, $socialId] as $id) {
                $request('POST', "$endpoint/$hrmId/$id/accept", 404);
            }
            $request('POST', "$endpoint/$hrmId/$pendingId/remove", 409);
            $request('POST', "$endpoint/$hrmId/$linkedId/reject", 409);
            $request('POST', "$endpoint/$hrmId/$duplicateId/accept", 409);
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, (int) $type($duplicateId));
            $request('POST', "$endpoint/$hrmId/$duplicateId/reject");
            self::assertFalse($type($duplicateId));
            // The generic SPA shell may handle this GET, but it must never mutate data.
            $client->request('GET', "$endpoint/$hrmId/$pendingId/accept", [], [], $server);
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, (int) $type($pendingId));

            $request('POST', "$endpoint/$hrmId/$pendingId/accept");
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM, (int) $type($pendingId));
            $request('POST', "$endpoint/$hrmId/$pendingId/accept", 409);
            $request('POST', "$endpoint/$hrmId/$rejectId/reject");
            self::assertFalse($type($rejectId));
            $request('POST', "$endpoint/$hrmId/$linkedId/remove");
            self::assertFalse($type($linkedId));
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM, (int) $type($inverseId));
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, (int) $type($foreignId));
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, (int) $type($otherId));
            self::assertSame(UserRelUser::USER_RELATION_TYPE_FRIEND, (int) $type($socialId));

            foreach ($roles as $id) {
                $login($id);
                $request('GET', $endpoint, 403);
                $request('GET', $endpoint.'/search?q='.$suffix, 403);
                $request('GET', $endpoint.'/'.$hrmId, 403);
                $request('POST', "$endpoint/$hrmId/$pendingId/remove", 403);
            }
            $login($adminId);
            $settings->updateSetting($key, 'false');
            $request('GET', $endpoint, 403);
            $request('GET', $endpoint.'/search?q='.$suffix, 403);
            $request('GET', $endpoint.'/'.$hrmId, 403);
            $request('POST', "$endpoint/$hrmId/$pendingId/remove", 403);
            self::assertSame(UserRelUser::USER_RELATION_TYPE_HRM, (int) $type($pendingId));
        } finally {
            try {
                $settings->updateSetting($key, $original);
            } finally {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
            }
        }
    }
}
