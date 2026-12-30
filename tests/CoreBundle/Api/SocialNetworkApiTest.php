<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The social network endpoints: friends, social groups, their discussions, profiles and legal consent.
 *
 * @psalm-type Result = array{status: int, data: mixed}
 */
final class SocialNetworkApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string BASE = '/social-network';

    public function testMembersDiscussInAGroupAndOutsidersCannot(): void
    {
        $owner = $this->createUser('so_owner');
        $member = $this->createUser('so_member');
        $outsider = $this->createUser('so_outsider');
        $group = $this->group('so_open', $owner);
        $messages = self::BASE.'/group/'.$group.'/discussion/';

        $this->assertSame(403, $this->get($messages.'0/messages', $member)['status']);
        $this->assertSame(200, $this->group_action($member, $group, 'join')['status']);
        $posted = $this->group_action($member, $group, 'add_message_group', ['title' => 'Hello', 'content' => 'First post']);
        $this->assertSame(200, $posted['status'], json_encode($posted['data']));
        $first = $this->lastMessage($group);
        $this->assertSame(200, $this->group_action($owner, $group, 'reply_message_group', ['content' => 'A reply', 'parentId' => $first])['status']);
        $thread = $this->get($messages.$first.'/messages', $member);
        $this->assertSame(200, $thread['status'], json_encode($thread['data']));
        $this->assertStringContainsString('First post', json_encode($thread['data']));
        $this->assertStringContainsString('A reply', json_encode($thread['data']));

        $this->assertSame(403, $this->group_action($outsider, $group, 'add_message_group', ['title' => 't', 'content' => 'c'])['status']);
        $this->assertSame(403, $this->group_action($member, $group, 'delete_message_group', ['messageId' => $first])['status'], 'Only moderators delete.');
        $this->assertSame(400, $this->group_action($owner, $group, 'delete_message_group')['status']);
        $this->assertSame(200, $this->group_action($owner, $group, 'delete_message_group', ['messageId' => $first])['status']);
        $this->assertStringNotContainsString('First post', json_encode($this->get($messages.$first.'/messages', $member)['data']));

        $this->assertSame('Members are not allowed to leave this group', $this->group_action($member, $group, 'leave')['data']['error']);
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE usergroup SET allow_members_leave_group = 1 WHERE id = ?', [$group]);
        $left = $this->group_action($member, $group, 'leave');
        $this->assertSame(200, $left['status'], json_encode($left['data']));
        $this->assertSame(403, $this->get($messages.'0/messages', $member)['status']);
        $this->assertSame(400, $this->group_action($member, $group, 'dance')['status']);
        $this->assertSame(404, $this->group_action($member, 999999999, 'join')['status']);
        $this->assertSame(400, $this->post(self::BASE.'/group-action', ['groupId' => $group], $member)['status']);
        $this->assertSame(404, $this->get(self::BASE.'/group/999999999/discussion/0/messages', $member)['status']);
    }

    public function testAGroupIsDescribedInvitedToAndGivenAPicture(): void
    {
        $this->setting('group.allow_invite_non_friends_to_social_groups', 'false');
        $owner = $this->createUser('so_boss');
        $friend = $this->createUser('so_friend');
        $stranger = $this->createUser('so_stranger');
        $group = $this->group('so_club', $owner);
        $this->befriend($owner, $friend);

        $details = $this->get(self::BASE.'/group-details/'.$group, $owner)['data'];
        $this->assertSame(['so_club', true, true], [$details['title'], $details['isMember'], $details['isModerator']]);
        $this->assertFalse($this->get(self::BASE.'/group-details/'.$group, $stranger)['data']['isMember']);
        $this->assertSame(404, $this->get(self::BASE.'/group-details/999999999', $owner)['status']);

        $friends = $this->get(self::BASE.'/invite-friends/'.$owner->getId().'/'.$group, $owner)['data']['friends'];
        $this->assertSame([$friend->getId()], array_column($friends, 'id'), 'Friends, not oneself nor strangers.');
        $this->assertSame(403, $this->get(self::BASE.'/invite-friends/'.$owner->getId().'/'.$group, $stranger)['status']);
        $this->assertSame(404, $this->get(self::BASE.'/invite-friends/'.$owner->getId().'/999999999', $owner)['status']);

        $add = self::BASE.'/add-users-to-group/'.$group;
        $this->assertSame(403, $this->post($add, ['userIds' => []], $stranger)['status'], 'Only moderators add people.');
        $this->assertSame(403, $this->post($add, ['userIds' => [$stranger->getId()]], $owner)['status'], 'Only friends.');
        $this->assertSame(400, $this->post($add, ['userIds' => 'x'], $owner)['status']);
        $this->assertSame(200, $this->post($add, ['userIds' => [$friend->getId()]], $owner)['status']);
        $this->assertSame([], $this->get(self::BASE.'/invite-friends/'.$owner->getId().'/'.$group, $owner)['data']['friends'], 'Already in the group.');
        $this->assertSame(403, $this->get(self::BASE.'/group/'.$group.'/invited-users', $stranger)['status']);
        $this->assertSame(200, $this->get(self::BASE.'/group/'.$group.'/invited-users', $owner)['status']);

        $png = tempnam(sys_get_temp_dir(), 'pic');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true));
        $text = tempnam(sys_get_temp_dir(), 'pic');
        file_put_contents($text, 'not a picture');
        $this->assertSame(415, $this->upload($group, $text, $owner));
        $this->assertSame(403, $this->upload($group, $png, $stranger));
        $this->assertSame(200, $this->upload($group, $png, $owner));
    }

    public function testAFriendJoinsAGroupOnlyAfterAcceptingTheInvitation(): void
    {
        $this->setting('group.allow_invite_non_friends_to_social_groups', 'false');
        $owner = $this->createUser('so_host');
        $repository = self::getContainer()->get(UsergroupRepository::class);
        foreach (['so_guest1' => Usergroup::GROUP_PERMISSION_OPEN, 'so_guest2' => Usergroup::GROUP_PERMISSION_CLOSED] as $username => $visibility) {
            $guest = $this->createUser($username);
            $this->befriend($owner, $guest);
            $group = $this->group('so_house'.$visibility, $owner);
            $this->getEntityManager()->find(Usergroup::class, $group)->setVisibility((string) $visibility);
            $this->getEntityManager()->flush();
            $add = self::BASE.'/add-users-to-group/'.$group;

            $this->assertSame(200, $this->post($add, ['userIds' => [$guest->getId()]], $owner)['status']);
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION, $repository->getUserGroupRole($group, $guest->getId()));
            $invited = $this->get(self::BASE.'/group/'.$group.'/invited-users', $owner)['data']['invitedUsers'];
            $this->assertSame([$guest->getFullName()], array_column($invited, 'name'));
            $this->assertNotEmpty($invited[0]['avatar']);
            $this->assertNotContains($guest->getId(), $this->getMemberIds($group, $owner), 'Not a member yet.');
            $title = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT m.title FROM message m INNER JOIN message_rel_user r ON r.message_id = m.id WHERE r.user_id = ? ORDER BY m.id DESC',
                [$guest->getId()]
            );
            $this->assertStringEndsWith('so_house'.$visibility, (string) $title, 'The guest is told.');

            $pending = $this->get(self::BASE.'/invitations/'.$guest->getId(), $guest)['data']['pendingGroupInvitations'];
            $this->assertSame([[$group, true]], array_map(static fn (array $item): array => [$item['id'], $item['canAccept']], $pending));
            $this->assertSame(200, $this->group_action($guest, $group, 'accept')['status']);
            $this->assertContains($guest->getId(), $this->getMemberIds($group, $owner));

            $repository->updateUserRole($guest->getId(), $group, Usergroup::GROUP_USER_PERMISSION_MODERATOR);
            $this->post($add, ['userIds' => [$guest->getId()]], $owner);
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_MODERATOR, $repository->getUserGroupRole($group, $guest->getId()), 'A member keeps his role.');
            $this->assertContains($guest->getId(), $this->getMemberIds($group, $owner), 'The moderators are listed.');

            $repository->updateUserRole($guest->getId(), $group, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER);
            $this->post($add, ['userIds' => [$guest->getId()]], $owner);
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $repository->getUserGroupRole($group, $guest->getId()), 'He had asked to join.');
        }
    }

    public function testFriendshipIsAskedAcceptedAndDenied(): void
    {
        $anna = $this->createUser('so_anna');
        $bert = $this->createUser('so_bert');
        $invite = fn (User $from, User $to): array => $this->post(self::BASE.'/user-action', ['targetUserId' => $to->getId(), 'action' => 'send_invitation', 'content' => 'Hi'], $from);
        $count = fn (User $of): int => $this->get(self::BASE.'/invitations/count/'.$of->getId(), $of)['data']['totalInvitationsCount'];

        $sent = $invite($anna, $bert);
        $this->assertSame(200, $sent['status'], json_encode($sent['data']));
        $this->assertArrayHasKey('success', $sent['data']);
        $this->assertArrayHasKey('error', $invite($anna, $bert)['data'], 'Not twice.');
        $this->assertSame(1, $count($bert));
        $received = $this->get(self::BASE.'/invitations/'.$bert->getId(), $bert)['data']['receivedInvitations'];
        $this->assertSame([$anna->getId()], array_column($received, 'itemId'));
        $this->assertSame([$bert->getId()], array_column($this->get(self::BASE.'/invitations/'.$anna->getId(), $anna)['data']['sentInvitations'], 'itemId'));
        $this->assertSame(401, $this->get(self::BASE.'/invitations/'.$bert->getId(), $anna)['status']);
        $this->assertArrayHasKey('error', $this->get(self::BASE.'/invitations/count/'.$bert->getId(), $anna)['data']);

        $accept = ['targetUserId' => $anna->getId(), 'action' => 'add_friend'];
        $this->assertArrayHasKey('success', $this->post(self::BASE.'/user-action', $accept, $bert)['data']);
        $this->assertSame(0, $count($bert));
        $this->assertSame(400, $this->post(self::BASE.'/user-action', $accept, $bert)['status'], 'Nothing left to accept.');

        $carl = $this->createUser('so_carl');
        $invite($carl, $bert);
        $this->post(self::BASE.'/user-action', ['targetUserId' => $carl->getId(), 'action' => 'deny_friend'], $bert);
        $this->assertSame(0, $count($bert));

        foreach (['send_message', 'send_friend_request_message'] as $action) {
            $message = ['targetUserId' => $bert->getId(), 'action' => $action, 'subject' => 'You have a new friend request', 'content' => 'You have received a new friend request. Visit the invitations page to accept or reject the request.'];
            $this->assertArrayHasKey('success', $this->post(self::BASE.'/user-action', $message, $carl)['data'], $action);
        }
        $this->assertArrayHasKey('error', $this->post(self::BASE.'/user-action', ['action' => 'add_friend'], $carl)['data']);
        $this->assertArrayHasKey('error', $this->post(self::BASE.'/user-action', ['targetUserId' => 999999999, 'action' => 'add_friend'], $carl)['data']);
        $this->assertArrayHasKey('error', $this->post(self::BASE.'/user-action', ['targetUserId' => $bert->getId(), 'action' => 'dance'], $carl)['data']);
    }

    public function testATeacherMayNotBefriendALearnerWhenTheyAreNotFriendsOfAll(): void
    {
        $teacher = $this->createUser('so_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('so_learner', '', '', 'ROLE_STUDENT');
        $body = ['targetUserId' => $learner->getId(), 'action' => 'send_invitation', 'content' => 'Hi'];

        $this->setting('social.social_make_teachers_friend_all', 'false');
        $this->assertSame(403, $this->post(self::BASE.'/user-action', $body, $teacher)['status']);
        $this->setting('social.social_make_teachers_friend_all', 'true');
        $this->assertSame(200, $this->post(self::BASE.'/user-action', $body, $teacher)['status']);
    }

    public function testPeopleAndGroupsAreSearchedAndProfilesRead(): void
    {
        $viewer = $this->createUser('so_viewer');
        $other = $this->createUser('so_wanted');
        $this->group('so_findme', $viewer);

        $users = $this->get(self::BASE.'/search?query=so_wanted&type=user', $viewer)['data']['results'];
        $this->assertSame([$other->getId()], array_column($users, 'id'), json_encode($users));
        $this->assertTrue($users[0]['canInvite']);
        $groups = $this->get(self::BASE.'/search?query=so_findme&type=group', $viewer)['data']['results'];
        $this->assertSame(['so_findme'], array_column($groups, 'name'));

        $profile = $this->get(self::BASE.'/user-profile/'.$other->getId(), $viewer);
        $this->assertSame(200, $profile['status'], json_encode($profile['data']));
        $this->assertArrayHasKey('extraFields', $profile['data']);
        $this->assertSame(404, $this->get(self::BASE.'/user-profile/999999999', $viewer)['status']);

        $this->assertArrayHasKey('isAllowed', $this->get(self::BASE.'/user-relation/'.$viewer->getId().'/'.$other->getId(), $viewer)['data']);
        $online = $this->post(self::BASE.'/online-status', ['userIds' => [$other->getId()]], $viewer)['data'];
        $this->assertArrayHasKey($other->getId(), $online);

        $mine = $this->get(self::BASE.'/groups/'.$viewer->getId(), $viewer);
        $this->assertSame(200, $mine['status'], json_encode($mine['data']));
        $this->assertContains('so_findme', array_column($mine['data']['items'], 'name'));
        $this->assertSame(403, $this->get(self::BASE.'/groups/'.$viewer->getId(), $other)['status']);
        $this->assertSame(200, $this->get(self::BASE.'/get-forum-link', $viewer)['status']);
        $this->assertSame(200, $this->get(self::BASE.'/map/config', $viewer)['status']);
        $this->assertContains($this->get(self::BASE.'/map/markers', $viewer)['status'], [200, 403]);
    }

    public function testPersonalDataIsForItsOwnerAndAdministrators(): void
    {
        $owner = $this->createUser('so_data');
        $other = $this->createUser('so_peek');
        $url = self::BASE.'/personal-data/'.$owner->getId();

        $own = $this->get($url, $owner);
        $this->assertSame(200, $own['status'], json_encode($own['data']));
        $this->assertArrayHasKey('officer_data', $own['data']['personalData']);
        $this->assertSame(403, $this->get($url, $other)['status']);
        // Administrators only read the data of others through the GDPR tools (GdprAdministrationVoter).
        $this->setting('privacy.disable_gdpr', 'false');
        $this->assertSame(200, $this->get($url, $this->getAdmin())['status']);
    }

    public function testTermsAreReadAcceptedAndWithdrawn(): void
    {
        $user = $this->createUser('so_legal');
        $other = $this->createUser('so_nosy');
        $status = self::BASE.'/legal-status/'.$user->getId();
        $terms = self::BASE.'/terms-and-conditions/'.$user->getId();

        $this->setting('registration.allow_terms_conditions', 'false');
        $this->assertFalse($this->get($terms, $user)['data']['available']);
        $this->assertFalse($this->get($status, $user)['data']['available']);
        $this->assertSame(400, $this->post(self::BASE.'/send-legal-term', ['userId' => $user->getId()], $user)['status']);

        $this->setting('registration.allow_terms_conditions', 'true');
        $this->assertSame(403, $this->get($status, $other)['status']);
        $this->assertSame(400, $this->post(self::BASE.'/send-legal-term', ['userId' => $user->getId()], $user)['status'], 'No terms written yet.');
        $em = $this->getEntityManager();
        $language = (int) $em->getConnection()->fetchOne('SELECT id FROM language WHERE isocode = ?', [$user->getLocale()]);
        $em->persist((new Legal())->setLanguageId($language)->setVersion(1)->setType(0)->setDate(time())->setContent('<p>Be kind</p>')->setChanges(''));
        $em->flush();

        $shown = $this->get($terms, $user)['data'];
        $this->assertTrue($shown['available'], json_encode($shown));
        $this->assertSame(['<p>Be kind</p>'], array_column($shown['terms'], 'content'));
        $this->assertFalse($this->get($status, $user)['data']['isAccepted']);
        $this->assertFalse($this->get($terms.'?accepted=1', $user)['data']['available']);

        $accepted = $this->post(self::BASE.'/send-legal-term', ['userId' => $other->getId()], $user);
        $this->assertTrue($accepted['data']['success'], json_encode($accepted['data']));
        $this->assertTrue($this->get($status, $user)['data']['isAccepted']);
        $this->assertFalse($this->get(self::BASE.'/legal-status/'.$other->getId(), $other)['data']['isAccepted'], 'A learner only consents for themselves.');
        $this->assertTrue($this->get($terms.'?accepted=1', $user)['data']['showing_accepted']);

        // A learner naming someone else only withdraws their own consent.
        $this->assertTrue($this->post(self::BASE.'/delete-legal', ['userId' => $other->getId()], $user)['data']['success']);
        $this->assertFalse($this->get($status, $user)['data']['isAccepted']);
        $admin = $this->getAdmin();
        foreach (['send-legal-term', 'delete-legal'] as $path) {
            $this->assertSame(400, $this->post(self::BASE.'/'.$path, [], $admin)['status'], $path);
        }
        $this->assertSame(404, $this->post(self::BASE.'/send-legal-term', ['userId' => 999999999], $admin)['status']);

        $restrictions = $this->get(self::BASE.'/terms-restrictions/'.$user->getId(), $user);
        $this->assertArrayHasKey('blockButton', $restrictions['data'], json_encode($restrictions['data']));
        $this->setting('profile.show_terms_if_profile_completed', 'true');
        $this->assertTrue($this->get(self::BASE.'/terms-restrictions/'.$user->getId(), $user)['data']['blockButton']);
        $this->assertSame(403, $this->get(self::BASE.'/terms-restrictions/999999999', $user)['status'], 'Only about oneself.');
    }

    public function testAPrivacyRequestIsRecordedForTheOneWhoAsks(): void
    {
        $this->setting('privacy.disable_gdpr', 'false');
        $user = $this->createUser('so_privacy');
        $other = $this->createUser('so_bystander');
        $url = self::BASE.'/handle-privacy-request';
        $requested = fn (User $of): int => (int) $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM extra_field_values v JOIN extra_field f ON f.id = v.field_id WHERE f.variable IN ('request_for_delete_account', 'request_for_legal_agreement_consent_removal') AND v.item_id = ?",
            [$of->getId()],
        );

        $this->assertSame(400, $this->post($url, ['explanation' => 'x'], $user)['status']);
        $this->assertSame(400, $this->post($url, ['explanation' => 'x', 'requestType' => 'dance'], $user)['status']);
        foreach (['delete_account', 'delete_legal'] as $type) {
            $done = $this->post($url, ['explanation' => 'Please <b>', 'requestType' => $type, 'userId' => $other->getId()], $user);
            $this->assertTrue($done['data']['success'], $type.' '.json_encode($done['data']));
        }
        $this->assertSame(2, $requested($user));
        $this->assertSame(0, $requested($other), 'A learner cannot ask on behalf of another.');

        $this->setting('privacy.disable_gdpr', 'true');
        $this->assertSame(403, $this->post($url, ['explanation' => 'x', 'requestType' => 'delete_legal'], $user)['status']);
    }

    private function group(string $title, User $owner): int
    {
        $repository = self::getContainer()->get(UsergroupRepository::class);
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle($title)
            ->setDescription('about '.$title)
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($em->find(User::class, $owner->getId()))
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $repository->addUserToGroup((int) $owner->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_ADMIN);

        return (int) $group->getId();
    }

    /**
     * @return array<int, int>
     */
    private function getMemberIds(int $group, User $user): array
    {
        return array_column($this->get('/api/usergroups/'.$group.'/members', $user)['data']['hydra:member'], 'id');
    }

    private function befriend(User $a, User $b): void
    {
        $this->post(self::BASE.'/user-action', ['targetUserId' => $b->getId(), 'action' => 'send_invitation', 'content' => 'Hi'], $a);
        $this->post(self::BASE.'/user-action', ['targetUserId' => $a->getId(), 'action' => 'add_friend'], $b);
    }

    private function lastMessage(int $group): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT MAX(id) FROM message WHERE group_id = ?', [$group]);
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return Result
     */
    private function group_action(User $user, int $group, string $action, array $extra = []): array
    {
        $body = ['groupId' => $group, 'action' => $action] + $extra;
        if (!str_ends_with($action, '_message_group') || 'delete_message_group' === $action) {
            return $this->post(self::BASE.'/group-action', $body, $user);
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            self::BASE.'/group-action',
            ['headers' => ['Content-Type' => 'multipart/form-data'], 'extra' => ['parameters' => $body]],
        );

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true)];
    }

    /**
     * @return Result
     */
    private function get(string $url, User $user): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true)];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function post(string $url, array $body, User $user): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            $url,
            ['headers' => ['Content-Type' => 'application/json'], 'body' => json_encode((object) $body, JSON_THROW_ON_ERROR)],
        );
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true)];
    }

    private function upload(int $group, string $path, User $user): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            self::BASE.'/upload-group-picture/'.$group,
            ['headers' => ['Content-Type' => 'multipart/form-data'], 'extra' => ['files' => ['picture' => new UploadedFile($path, 'p.png', null, null, true)]]],
        )->getStatusCode();
    }
}
