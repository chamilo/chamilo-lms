<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class RequestStudentLinkingControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testRequestsAreOwnedByCurrentHrmAndPortalScoped(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = self::getContainer()->get(SettingsManager::class);
        $key = 'admin.show_link_request_hrm_user';
        $original = $settings->getSetting($key, true);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $endpoint = '/social/student-linking-data';
        $db->beginTransaction();

        try {
            $settings->updateSetting($key, 'true');
            $adminId = (int) $this->getAdmin()->getId();
            $hrm = $this->createUser('qarequesthrm'.$suffix, '', '', 'ROLE_HR');
            $otherHrm = $this->createUser('qaotherhrm'.$suffix, '', '', 'ROLE_HR');
            $student = $this->createUser('qarequeststudent'.$suffix, '', '', 'ROLE_STUDENT');
            $linked = $this->createUser('qarequestlinked'.$suffix, '', '', 'ROLE_STUDENT');
            $outside = $this->createUser('qarequestoutside'.$suffix, '', '', 'ROLE_STUDENT');
            $teacher = $this->createUser('qarequestteacher'.$suffix, '', '', 'ROLE_TEACHER');
            // Explicit roles ensure the fixture helper's defaults do not affect this test.
            foreach ([[$hrm, 'ROLE_HR'], [$otherHrm, 'ROLE_HR'], [$student, 'ROLE_STUDENT'], [$linked, 'ROLE_STUDENT'], [$outside, 'ROLE_STUDENT'], [$teacher, 'ROLE_TEACHER']] as [$user, $role]) {
                $user->setRoles([$role]);
            }
            $hrmId = (int) $hrm->getId();
            $otherHrmId = (int) $otherHrm->getId();
            $studentId = (int) $student->getId();
            $linkedId = (int) $linked->getId();
            $outsideId = (int) $outside->getId();
            $teacherId = (int) $teacher->getId();
            $make = static function (User $user, User $friend, int $type) use ($em): UserRelUser {
                $relation = (new UserRelUser())->setUser($user)->setFriend($friend)->setRelationType($type);
                $em->persist($relation);

                return $relation;
            };
            $approved = $make($linked, $hrm, UserRelUser::USER_RELATION_TYPE_HRM);
            $otherRequest = $make($student, $otherHrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $outsideRequest = $make($outside, $hrm, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            $em->flush();
            $approvedId = (int) $approved->getId();
            $otherRequestId = (int) $otherRequest->getId();
            $outsideRequestId = (int) $outsideRequest->getId();
            $db->delete('access_url_rel_user', ['user_id' => $outsideId, 'access_url_id' => $portal->getId()]);

            $login = static function (int $id) use ($client, $em): void {
                $em->clear();
                $client->loginUser($em->find(User::class, $id));
            };
            $request = static function (string $method, string $path, int $status = 200, ?array $payload = null) use ($client, $server): array {
                $client->request($method, $path, [], [], $server, null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));
                self::assertResponseStatusCodeSame($status);

                return 200 === $status ? json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
            };
            $find = static fn (int $userId, int $friendId, int $type) => $db->fetchOne('SELECT id FROM user_rel_user WHERE user_id = ? AND friend_user_id = ? AND relation_type = ?', [$userId, $friendId, $type]);

            $login($hrmId);
            $list = $request('GET', $endpoint.'?hrm='.$otherHrmId);
            self::assertSame($hrmId, $list['hrm']['id']);
            self::assertSame([], $list['pending']);
            self::assertSame([$linkedId], array_column($list['linked'], 'id'));
            $search = $request('GET', $endpoint.'/search?q='.$suffix);
            self::assertSame([$studentId], array_column($search['items'], 'id'));
            foreach ([[], [$hrmId], [$teacherId], [$outsideId], [$studentId, $outsideId], ['12'], [0]] as $invalid) {
                $request('POST', $endpoint, 422, ['studentIds' => $invalid]);
            }
            self::assertFalse($find($studentId, $hrmId, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST));
            $created = $request('POST', $endpoint, 200, ['studentIds' => [$studentId, $studentId], 'hrmId' => $otherHrmId]);
            self::assertSame(1, $created['added']);
            $requestId = (int) $find($studentId, $hrmId, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST);
            self::assertGreaterThan(0, $requestId);
            self::assertSame(0, $request('POST', $endpoint, 200, ['studentIds' => [$studentId, $linkedId]])['added']);
            self::assertSame($requestId, (int) $find($studentId, $hrmId, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST));
            self::assertSame($approvedId, (int) $find($linkedId, $hrmId, UserRelUser::USER_RELATION_TYPE_HRM));
            self::assertSame($otherRequestId, (int) $find($studentId, $otherHrmId, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST));
            self::assertSame($outsideRequestId, (int) $find($outsideId, $hrmId, UserRelUser::USER_RELATION_TYPE_HRM_REQUEST));
            self::assertSame([], $request('GET', $endpoint.'/search?q='.$suffix)['items']);
            self::assertSame([$studentId], array_column($request('GET', $endpoint)['pending'], 'id'));

            foreach ([$adminId, $studentId, $teacherId] as $id) {
                $login($id);
                $request('GET', $endpoint, 403);
                $request('GET', $endpoint.'/search?q='.$suffix, 403);
                $request('POST', $endpoint, 403, ['studentIds' => [$studentId]]);
            }
            $login($hrmId);
            $settings->updateSetting($key, 'false');
            $request('GET', $endpoint, 403);
            $request('GET', $endpoint.'/search?q='.$suffix, 403);
            $request('POST', $endpoint, 403, ['studentIds' => [$studentId]]);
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
