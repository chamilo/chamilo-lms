<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

class UserRelUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAddFriend(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');

        $em = $this->getEntityManager();
        $userRepo = self::getContainer()->get(UserRepository::class);

        $tokenTest = $this->getUserToken(
            [
                'username' => 'user',
                'password' => 'user',
            ]
        );

        // 1. user sends request to friend.
        $response = $this->createClientWithCredentials($tokenTest)->request(
            'POST',
            '/api/user_rel_users',
            [
                'headers' => ['content-type' => ['application/ld+json']],
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/UserRelUser',
                '@type' => 'UserRelUser',
                'user' => [
                    '@id' => $user->getIri(),
                ],
                'friend' => [
                    '@id' => $friend->getIri(),
                ],
                'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
            ]
        );

        $user_iri = $response->toArray()['@id'];

        // 2. friend accepts request from user
        $tokenFriend = $this->getUserToken(
            [
                'username' => 'friend',
                'password' => 'friend',
            ],
            true
        );

        $this->createClientWithCredentials($tokenFriend)->request(
            'PATCH',
            $user_iri,
            [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => [
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');

        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/UserRelUser',
                '@type' => 'UserRelUser',
                'user' => [
                    '@id' => $user->getIri(),
                ],
                'friend' => [
                    '@id' => $friend->getIri(),
                ],
                'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
            ]
        );

        // User has a new friend.
        /** @var User $user */
        $user = $userRepo->find($user->getId());
        $this->assertSame(1, $user->getFriends()->count());

        /** @var UserRelUser $userRelUser */
        $userRelUser = $user->getFriends()->first();
        $this->assertSame(UserRelUser::USER_RELATION_TYPE_FRIEND, $userRelUser->getRelationType());

        // friend has a new friend
        /** @var User $friend */
        $friend_id = $friend->getId();
        $friend = $userRepo->find($friend->getId());
        $this->assertSame($friend_id, $friend->getId());

        /** @var UserRelUser $userRelUser */
        $this->assertSame(1, $friend->getFriendsWithMe()->count());
        $userRelUser = $friend->getFriendsWithMe()->first();
        $this->assertSame(UserRelUser::USER_RELATION_TYPE_FRIEND, $userRelUser->getRelationType());

        $em->clear();

        // 3. friend removes user :(
        $this->createClientWithCredentials($tokenFriend)->request(
            'DELETE',
            $user_iri,
        );
        $this->assertResponseIsSuccessful();

        // 4. user has no friends :(
        /** @var User $user */
        $user = $userRepo->find($user->getId());
        $this->assertSame(0, $user->getFriends()->count());
        $this->assertSame(0, $user->getFriendsWithMe()->count());
    }

    public function testAddFriendAccess(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');
        $friend2 = $this->createUser('friend2');

        $userRepo = self::getContainer()->get(UserRepository::class);

        // user adds friend
        $user->addFriend($friend);
        $userRepo->update($user);
        $userRelUser = $user->getFriends()->first();

        $this->assertSame(1, $user->getFriends()->count());

        // friend2 cannot read somebody else's relations: UserRelUserExtension keeps
        // the collection to the ones the caller takes part in, which is the same
        // rule UserRelUserVoter applies to a single relation.
        $tokenFriend2 = $this->getUserToken(
            [
                'username' => 'friend2',
                'password' => 'friend2',
            ]
        );

        $this->createClientWithCredentials($tokenFriend2)->request(
            'GET',
            '/api/user_rel_users',
            [
                'query' => [
                    'user' => $user->getIri(),
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/UserRelUser',
                '@type' => 'hydra:Collection',
                'hydra:totalItems' => 0,
            ]
        );

        // friend2 tries to add a friend to user, this should not be possible!
        $this->createClientWithCredentials($tokenFriend2)->request(
            'POST',
            '/api/user_rel_users',
            [
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);

        // friend2 tries to delete the relation with  friend :(
        $this->createClientWithCredentials($tokenFriend2)->request(
            'DELETE',
            '/api/user_rel_users/'.$userRelUser->getId()
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCannotCreatePrivilegedRelationType(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');

        $token = $this->getUserToken(['username' => 'user', 'password' => 'user']);

        // A user owns the relation, yet HR-manager/boss links are assigned by
        // administrators only, so this must not grant the attacker that power.
        $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/user_rel_users',
            [
                'headers' => ['content-type' => ['application/ld+json']],
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_HRM,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCannotCreateFriendshipWithoutRequest(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');

        $token = $this->getUserToken(['username' => 'user', 'password' => 'user']);

        // A friendship must come from an accepted request, never be created
        // directly, which would bypass the friend's consent.
        $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/user_rel_users',
            [
                'headers' => ['content-type' => ['application/ld+json']],
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCannotRepointRelationParties(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');

        $token = $this->getUserToken(['username' => 'user', 'password' => 'user']);

        $response = $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/user_rel_users',
            [
                'headers' => ['content-type' => ['application/ld+json']],
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
        $relationIri = $response->toArray()['@id'];

        // Re-pointing an owned row at other users would fabricate a relationship
        // (and a friends-list entry) without their consent.
        $this->createClientWithCredentials($token)->request(
            'PATCH',
            $relationIri,
            [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => [
                    'user' => $friend->getIri(),
                    'friend' => $user->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCannotEscalateRelationTypeOnUpdate(): void
    {
        $user = $this->createUser('user');
        $friend = $this->createUser('friend');

        $token = $this->getUserToken(['username' => 'user', 'password' => 'user']);

        $response = $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/user_rel_users',
            [
                'headers' => ['content-type' => ['application/ld+json']],
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
        $relationIri = $response->toArray()['@id'];

        // Turning an owned request into an HR-manager link would make the user
        // the friend's HR manager, which only an administrator may assign.
        $this->createClientWithCredentials($token)->request(
            'PATCH',
            $relationIri,
            [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => [
                    'relationType' => UserRelUser::USER_RELATION_TYPE_HRM,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSupervisionRelationCannotBeChangedByItsParties(): void
    {
        $learner = $this->createUser('learner_supervised');
        $boss = $this->createUser('learner_boss');
        $learnerId = $learner->getId();
        $bossId = $boss->getId();

        $token = $this->getUserToken(['username' => 'learner_supervised', 'password' => 'learner_supervised']);

        foreach ([UserRelUser::USER_RELATION_TYPE_BOSS, UserRelUser::USER_RELATION_TYPE_HRM] as $type) {
            // Each request reboots the kernel, so the users are loaded again.
            $em = $this->getEntityManager();
            $relation = (new UserRelUser())
                ->setUser($em->find(User::class, $learnerId))
                ->setFriend($em->find(User::class, $bossId))
                ->setRelationType($type)
            ;
            $em->persist($relation);
            $em->flush();
            $iri = '/api/user_rel_users/'.$relation->getId();

            $this->createClientWithCredentials($token)->request('DELETE', $iri);
            $this->assertResponseStatusCodeSame(403);

            $this->createClientWithCredentials($token)->request(
                'PATCH',
                $iri,
                [
                    'headers' => ['content-type' => ['application/merge-patch+json']],
                    'json' => ['relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND],
                ]
            );
            $this->assertResponseStatusCodeSame(403);
        }

        // A social relation stays in the hands of its parties.
        $em = $this->getEntityManager();
        $friendship = (new UserRelUser())
            ->setUser($em->find(User::class, $learnerId))
            ->setFriend($em->find(User::class, $bossId))
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND)
        ;
        $em->persist($friendship);
        $em->flush();

        $this->createClientWithCredentials($token)->request('DELETE', '/api/user_rel_users/'.$friendship->getId());
        $this->assertResponseStatusCodeSame(204);
    }
}
