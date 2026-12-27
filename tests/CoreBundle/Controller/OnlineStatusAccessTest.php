<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\TrackEOnline;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Who is online is private data: the administrator chooses who sees it with "showonline" and
 * "allow_online_users_by_status". A user always sees their own status and the one of their friends.
 */
final class OnlineStatusAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;
    private User $stranger;
    private User $friend;
    private User $reverseFriend;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->learner = $this->createUser('online_learner');
        $this->stranger = $this->createUser('online_stranger');
        $this->friend = $this->createUser('online_friend');
        $this->reverseFriend = $this->createUser('online_reverse_friend');

        $this->learner->setStatus(CourseRelUser::STUDENT);
        $em = $this->getEntityManager();
        $rows = [[$this->learner, $this->friend], [$this->reverseFriend, $this->learner]];
        foreach ($rows as [$user, $friend]) {
            $em->persist(
                (new UserRelUser())
                    ->setUser($user)
                    ->setFriend($friend)
                    ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND)
            );
        }
        foreach ([$this->stranger, $this->friend, $this->reverseFriend] as $user) {
            $em->persist(
                (new TrackEOnline())
                    ->setLoginUserId((int) $user->getId())
                    ->setLoginDate(new DateTime('now', new DateTimeZone('UTC')))
                    ->setUserIp('127.0.0.1')
                    ->setCId(0)
                    ->setSessionId(0)
                    ->setAccessUrlId(1)
            );
        }
        $em->flush();
        $this->policy('no');
    }

    public function testOnlyTheFriendsAreVisibleWhenThePolicyRefuses(): void
    {
        $this->client->loginUser($this->learner);

        $expected = [
            (int) $this->stranger->getId() => false,
            (int) $this->friend->getId() => true,
            (int) $this->reverseFriend->getId() => true,
        ];
        self::assertSame($expected, $this->statuses());
        // The same answer from the other pages that show the status of a user.
        self::assertFalse($this->json('GET', '/social-network/user-profile/'.$this->stranger->getId())['isUserOnline']);
        self::assertTrue($this->json('GET', '/social-network/user-profile/'.$this->friend->getId())['isUserOnline']);
        $found = array_column($this->json('GET', '/social-network/search?query=online_')['results'], 'status', 'id');
        self::assertSame('offline', $found[$this->stranger->getId()]);
        self::assertSame('online', $found[$this->friend->getId()]);

        $this->client->request('GET', '/online/');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheCourseLevelOnlyOpensTheListOfTheCourse(): void
    {
        $course = $this->createCourse('Online course');
        $course->addUserAsStudent($this->learner);
        $this->getEntityManager()->flush();
        $this->client->loginUser($this->learner);
        $page = '/online/in_course/'.$course->getCode();

        $this->client->request('GET', $page);
        self::assertResponseStatusCodeSame(403);

        $this->policy('course');
        $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'cidReq: "'.$course->getCode().'"',
            (string) $this->client->getResponse()->getContent(),
            'the "More" button stays in the course'
        );

        // A course in the request does not open the status of the rest of the platform.
        $this->client->request('GET', '/online/?cid='.$course->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->statuses('?cid='.$course->getId())[$this->stranger->getId()]);
    }

    public function testTheProfilesSettingLimitsThePolicy(): void
    {
        $this->client->loginUser($this->learner);
        // An upgraded platform keeps its levels as a list.
        $this->policy('world,users,course');
        self::assertTrue($this->statuses()[$this->stranger->getId()]);
        $this->client->request('GET', '/online/');
        self::assertResponseIsSuccessful();

        foreach (['{"status": [1]}', '{"status": 1}'] as $teachersOnly) {
            $this->policy('users', $teachersOnly);
            self::assertFalse($this->statuses()[$this->stranger->getId()]);
        }
        $this->policy('users', '{"status": [1, 5]}');
        self::assertTrue($this->statuses()[$this->stranger->getId()]);

        // An administrator has a user status too, so the example of the setting includes them.
        $this->client->loginUser($this->getAdmin());
        self::assertTrue($this->statuses()[$this->stranger->getId()]);
    }

    private function policy(string $showOnline, string $profiles = ''): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('security.showonline', $showOnline);
        $settings->updateSetting('security.allow_online_users_by_status', $profiles);
    }

    /**
     * @return array<int, bool>
     */
    private function statuses(string $query = ''): array
    {
        return $this->json('POST', '/social-network/online-status'.$query, [
            'userIds' => [$this->stranger->getId(), $this->friend->getId(), $this->reverseFriend->getId()],
        ]);
    }

    private function json(string $method, string $url, array $body = []): array
    {
        $this->client->request(
            $method,
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
