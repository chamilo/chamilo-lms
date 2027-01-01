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

        // The friendship also exists from the side of the user who accepted it.
        $this->assertSame(1, $em->getRepository(UserRelUser::class)->count([
            'user' => $friend->getId(),
            'friend' => $user->getId(),
            'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND,
        ]));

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
            $this->createClientWithCredentials($token)->request(
                'PATCH',
                $iri,
                ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => $payload]
            );
            $this->assertResponseStatusCodeSame(403);
        }

        // PUT replaces the whole relation, so it must follow the same rules.
        foreach ([
            [$friend, UserRelUser::USER_RELATION_TYPE_BOSS],
            [$victim, UserRelUser::USER_RELATION_TYPE_FRIEND],
        ] as [$other, $type]) {
            $this->createClientWithCredentials($token)->request('PUT', $friendIri, ['json' => [
                'user' => $user->getIri(),
                'friend' => $other->getIri(),
                'relationType' => $type,
            ]]);
            $this->assertResponseStatusCodeSame(403);
        }

        $this->createClientWithCredentials($token)->request(
            'PATCH',
            $friendIri,
            [
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
                'json' => ['relationType' => UserRelUser::USER_RELATION_TYPE_GOODFRIEND],
            ]
        );
        $this->assertResponseIsSuccessful();
    }

    /**
     * The row of the other user is the proof of consent: without it, a kept row must not bring the friendship back.
     */
    public function testAnEndedFriendshipCannotBeRestoredByOneUser(): void
    {
        foreach ([UserRelUser::USER_RELATION_TYPE_GOODFRIEND, UserRelUser::USER_RELATION_TYPE_DELETED] as $keptType) {
            [$user, $friend] = $this->createTwoUsers();
            $kept = $this->createRelation($user, $friend, $keptType);

            $this->patchRelationType($user, $kept, UserRelUser::USER_RELATION_TYPE_FRIEND);

            $this->assertResponseStatusCodeSame(403);
            $this->assertSame([$keptType], $this->relationTypes($user, $friend));
            $this->assertSame([], $this->relationTypes($friend, $user));

            $this->getEntityManager()->clear();
        }
    }

    public function testAGoodFriendCanBecomeAFriendAgainWhileTheOtherUserKeepsTheFriendship(): void
    {
        [$user, $friend] = $this->createTwoUsers();
        $own = $this->createRelation($user, $friend, UserRelUser::USER_RELATION_TYPE_GOODFRIEND);
        $this->createRelation($friend, $user, UserRelUser::USER_RELATION_TYPE_GOODFRIEND);

        $this->patchRelationType($user, $own, UserRelUser::USER_RELATION_TYPE_FRIEND);

        $this->assertResponseIsSuccessful();
        $this->assertSame([UserRelUser::USER_RELATION_TYPE_GOODFRIEND], $this->relationTypes($friend, $user));
    }

    public function testAcceptingOneOfTwoCrossedRequestsAcceptsBoth(): void
    {
        [$user, $friend] = $this->createTwoUsers();
        $request = $this->createRelation($user, $friend, UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST);
        $this->createRelation($friend, $user, UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST);

        $this->patchRelationType($friend, $request, UserRelUser::USER_RELATION_TYPE_FRIEND);

        $this->assertResponseIsSuccessful();
        $this->assertSame([UserRelUser::USER_RELATION_TYPE_FRIEND], $this->relationTypes($user, $friend));
        $this->assertSame([UserRelUser::USER_RELATION_TYPE_FRIEND], $this->relationTypes($friend, $user));
    }

    public function testEndingAFriendshipRemovesBothSidesWhateverTheirType(): void
    {
        [$user, $friend] = $this->createTwoUsers();
        $own = $this->createRelation($user, $friend, UserRelUser::USER_RELATION_TYPE_GOODFRIEND);
        $this->createRelation($friend, $user, UserRelUser::USER_RELATION_TYPE_FRIEND);
        $this->createRelation($friend, $user, UserRelUser::USER_RELATION_TYPE_BOSS);

        $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('DELETE', '/api/user_rel_users/'.$own)
        ;

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->relationTypes($user, $friend));
        $this->assertSame([UserRelUser::USER_RELATION_TYPE_BOSS], $this->relationTypes($friend, $user));
    }

    /**
     * @return array{User, User}
     */
    private function createTwoUsers(): array
    {
        $suffix = uniqid();

        return [$this->createUser('rel_a_'.$suffix), $this->createUser('rel_b_'.$suffix)];
    }

    private function createRelation(User $user, User $friend, int $type): int
    {
        $em = $this->getEntityManager();
        $relation = (new UserRelUser())
            ->setUser($em->getReference(User::class, $user->getId()))
            ->setFriend($em->getReference(User::class, $friend->getId()))
            ->setRelationType($type)
        ;
        $em->persist($relation);
        $em->flush();

        return (int) $relation->getId();
    }

    private function patchRelationType(User $actor, int $relationId, int $type): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($actor))->request(
            'PATCH',
            '/api/user_rel_users/'.$relationId,
            [
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
                'json' => ['relationType' => $type],
            ]
        );
    }

    /**
     * @return int[]
     */
    private function relationTypes(User $user, User $friend): array
    {
        $types = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT relation_type FROM user_rel_user WHERE user_id = ? AND friend_user_id = ? ORDER BY relation_type',
            [$user->getId(), $friend->getId()]
        );

        return array_map('intval', $types);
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
