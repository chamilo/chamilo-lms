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
                'json' => [
                    'user' => $user->getIri(),
                    'friend' => $friend->getIri(),
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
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
            'PUT',
            $user_iri,
            [
                'json' => [
                    'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');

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
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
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

    /**
     * An owned relation must not become a relation that only administrators may set,
     * nor point at another user.
     */
    public function testAFriendshipCannotBecomeAnotherRelation(): void
    {
        $suffix = uniqid();
        $user = $this->createUser('rel_user_'.$suffix);
        $friend = $this->createUser('rel_friend_'.$suffix);
        $boss = $this->createUser('rel_boss_'.$suffix);
        $victim = $this->createUser('rel_victim_'.$suffix);

        $em = $this->getEntityManager();
        $relations = [];
        foreach ([
            UserRelUser::USER_RELATION_TYPE_FRIEND => $friend,
            UserRelUser::USER_RELATION_TYPE_BOSS => $boss,
        ] as $type => $other) {
            $relations[$type] = (new UserRelUser())->setUser($user)->setFriend($other)->setRelationType($type);
            $em->persist($relations[$type]);
        }
        $em->flush();

        $friendIri = '/api/user_rel_users/'.$relations[UserRelUser::USER_RELATION_TYPE_FRIEND]->getId();
        $bossIri = '/api/user_rel_users/'.$relations[UserRelUser::USER_RELATION_TYPE_BOSS]->getId();
        $token = $this->getUserTokenFromUser($user);

        foreach ([
            [$friendIri, ['relationType' => UserRelUser::USER_RELATION_TYPE_BOSS]],
            [$friendIri, ['relationType' => UserRelUser::USER_RELATION_TYPE_RRHH]],
            [$friendIri, ['friend' => $victim->getIri(), 'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND]],
            [$bossIri, ['relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND]],
        ] as [$iri, $payload]) {
            $this->createClientWithCredentials($token)->request('PUT', $iri, ['json' => $payload]);
            $this->assertResponseStatusCodeSame(403);
        }

        // Neither side of the boss relation may remove it: the boss would lose the reports of the learner.
        foreach ([$user, $boss] as $member) {
            $this->createClientWithCredentials($this->getUserTokenFromUser($member))->request('DELETE', $bossIri);
            $this->assertResponseStatusCodeSame(403);
        }

        $this->createClientWithCredentials($token)->request(
            'PUT',
            $friendIri,
            ['json' => ['relationType' => UserRelUser::USER_RELATION_TYPE_GOODFRIEND]]
        );
        $this->assertResponseIsSuccessful();
    }

    public function testAFriendshipIsEndedForBothSidesAndNeedsBothToComeBack(): void
    {
        $suffix = uniqid();
        $user = $this->createUser('pair_user_'.$suffix);
        $friend = $this->createUser('pair_friend_'.$suffix);
        $other = $this->createUser('pair_other_'.$suffix);

        $em = $this->getEntityManager();
        $relation = (new UserRelUser())->setUser($user)->setFriend($friend)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_GOODFRIEND)
        ;
        $inverse = (new UserRelUser())->setUser($friend)->setFriend($user)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND)
        ;
        // Only one side is stored: the other user no longer holds this friendship.
        $leftover = (new UserRelUser())->setUser($user)->setFriend($other)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_GOODFRIEND)
        ;
        $em->persist($relation);
        $em->persist($inverse);
        $em->persist($leftover);
        $em->flush();

        $relationId = $relation->getId();
        $inverseId = $inverse->getId();
        $leftoverId = $leftover->getId();
        $token = $this->getUserTokenFromUser($user);

        $this->createClientWithCredentials($token)->request(
            'PUT',
            '/api/user_rel_users/'.$leftoverId,
            ['json' => ['relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND]]
        );
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('DELETE', '/api/user_rel_users/'.$relationId);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->getEntityManager()->find(UserRelUser::class, $inverseId));
    }

    public function testSupervisionRelationCannotBeChangedByItsParties(): void
    {
        $learner = $this->createUser('learner_supervised');
        $boss = $this->createUser('learner_boss');
        $learnerId = $learner->getId();
        $bossId = $boss->getId();

        $token = $this->getUserToken(['username' => 'learner_supervised', 'password' => 'learner_supervised']);

        foreach ([UserRelUser::USER_RELATION_TYPE_BOSS, UserRelUser::USER_RELATION_TYPE_RRHH] as $type) {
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
                'PUT',
                $iri,
                [
                    'headers' => ['content-type' => ['application/ld+json']],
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
