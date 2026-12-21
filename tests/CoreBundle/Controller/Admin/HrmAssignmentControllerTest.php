<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const COURSE_RELATION_TYPE_RRHH;
use const DRH;
use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class HrmAssignmentControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testScopedAssignmentsAndIndependentRelations(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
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
            $manager = $this->createUser('qahr'.$suffix, '', '', 'ROLE_HR');
            $boss = $this->createUser('qaboss'.$suffix, '', '', 'ROLE_STUDENT_BOSS');
            $student = $this->createUser('qalearner'.$suffix, '', '', 'ROLE_STUDENT');
            $outside = $this->createUser('qaoutside'.$suffix, '', '', 'ROLE_STUDENT');
            $course = $this->createCourse('qacourse'.$suffix);
            $em->persist((new UserRelUser())->setUser($student)->setFriend($manager)->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND));
            $em->persist((new UserRelUser())->setUser($manager)->setFriend($student)->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM));
            $em->persist((new CourseRelUser())->setCourse($course)->setUser($manager)->setStatus(CourseRelUser::STUDENT));
            $em->flush();
            $db->delete('access_url_rel_user', ['user_id' => $outside->getId(), 'access_url_id' => $portal->getId()]);
            $id = $manager->getId();
            $learner = $student->getId();
            $courseId = $course->getId();
            $users = '/admin/hrm-users-data/'.$id;
            $courses = '/admin/hrm-courses-data/'.$id;
            $get = static function (string $path, int $status = 200) use ($client, $server): array {
                $client->request('GET', $path, [], [], $server);
                self::assertResponseStatusCodeSame($status);

                return 200 === $status ? json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
            };
            $save = static function (string $path, string $revision, array $added, array $removed, int $status = 200) use ($client, $server): void {
                $client->jsonRequest('POST', $path, compact('revision', 'added', 'removed'), $server);
                self::assertResponseStatusCodeSame($status);
            };
            $client->loginUser($admin);
            $get('/admin/hrm-users-data/'.$learner, 403);
            $get('/admin/hrm-courses-data/'.$boss->getId(), 403);
            $data = $get($users.'?username=qalearner'.$suffix);
            self::assertSame([$learner], array_column($data['items'], 'id'));
            $revision = $data['revision'];
            $save($users, $revision, [$learner, $outside->getId()], [], 422);
            $save($users, $revision, [$learner], [$learner], 422);
            $save($users, $revision, [$id], [], 422);
            $save($users, $revision, [$learner], []);
            $save($users, $revision, [], [$learner], 409);
            $data = $get($users.'?q=missing'.$suffix);
            self::assertSame([$learner], array_column($data['assigned'], 'id'));
            $save($users, $data['revision'], [], [$learner]);
            self::assertSame([], $get($users)['assigned']);
            $count = static fn (int $user, int $friend, int $type): int => (int) $db->fetchOne(
                'SELECT COUNT(*) FROM user_rel_user WHERE user_id = ? AND friend_user_id = ? AND relation_type = ?',
                [$user, $friend, $type]
            );
            self::assertSame(1, $count($learner, $id, UserRelUser::USER_RELATION_TYPE_FRIEND));
            self::assertSame(1, $count($id, $learner, UserRelUser::USER_RELATION_TYPE_HRM));
            $path = '/admin/hrm-users-data/'.$boss->getId();
            $save($path, $get($path)['revision'], [$learner], []);
            self::assertSame(1, $count($learner, $boss->getId(), UserRelUser::USER_RELATION_TYPE_BOSS));

            $data = $get($courses.'?q='.$suffix);
            self::assertContains($courseId, array_column($data['items'], 'id'));
            $save($courses, $data['revision'], [$courseId], []);
            self::assertSame(DRH, (int) $db->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ? AND relation_type = ?', [$courseId, $id, COURSE_RELATION_TYPE_RRHH]));
            $data = $get($courses);
            self::assertSame([$courseId], array_column($data['assigned'], 'id'));
            $save($courses, $data['revision'], [], [$courseId]);
            self::assertSame([], $get($courses)['assigned']);
            self::assertSame(CourseRelUser::STUDENT, (int) $db->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ? AND relation_type = 0', [$courseId, $id]));

            $em->clear();
            $client->loginUser($em->find(User::class, $learner));
            $get($users, 403);
            $save($courses, $data['revision'], [], [], 403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
