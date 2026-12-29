<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Only the members of a social group read and write its messages. An invitation or a request to join is not a
 * membership.
 */
class SocialGroupPostApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('relations')]
    public function testOnlyMembersReadAndWriteTheMessagesOfAGroup(?int $relationType, bool $isMember): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('social.allow_social_tool', 'true');
        $author = $this->createUser('sgp_author');
        $user = $this->createUser('sgp_user');
        $group = $this->createGroup($author, $user, $relationType);

        $post = (new SocialPost())
            ->setContent('Message of the group')
            ->setType(SocialPost::TYPE_GROUP_MESSAGE)
            ->setSender($author)
            ->setGroupReceiver($group)
        ;
        $em = $this->getEntityManager();
        $em->persist($post);
        $em->flush();

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));

        $posts = $client->request('GET', '/api/social_posts?type='.SocialPost::TYPE_GROUP_MESSAGE)->toArray();
        self::assertCount($isMember ? 1 : 0, $posts['hydra:member']);

        $client->request('GET', '/api/social_posts/'.$post->getId());
        self::assertResponseStatusCodeSame($isMember ? 200 : 403);

        foreach (['like', 'dislike'] as $reaction) {
            $client->request('POST', '/api/social_posts/'.$post->getId().'/'.$reaction, ['json' => []]);
            self::assertResponseStatusCodeSame($isMember ? 201 : 403);
        }

        $client->request('POST', '/api/social_posts', ['json' => [
            'content' => 'New message',
            'type' => SocialPost::TYPE_GROUP_MESSAGE,
            'sender' => '/api/users/'.$user->getId(),
            'groupReceiver' => '/api/usergroup/'.$group->getId(),
        ]]);
        self::assertResponseStatusCodeSame($isMember ? 201 : 403);
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function relations(): iterable
    {
        yield 'reader' => [Usergroup::GROUP_USER_PERMISSION_READER, true];

        yield 'moderator' => [Usergroup::GROUP_USER_PERMISSION_MODERATOR, true];

        yield 'invited user' => [Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION, false];

        yield 'user who asked to join' => [Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER, false];

        yield 'user without relation' => [null, false];
    }

    private function createGroup(User $author, User $user, ?int $relationType): Usergroup
    {
        $group = (new Usergroup())
            ->setTitle('Closed group')
            ->setDescription('Closed group')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_CLOSED)
            ->setCreator($author)
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em = $this->getEntityManager();
        $em->persist($group);

        $relations = [[$author, Usergroup::GROUP_USER_PERMISSION_ADMIN]];
        if (null !== $relationType) {
            $relations[] = [$user, $relationType];
        }
        foreach ($relations as [$member, $type]) {
            $group->addUsers((new UsergroupRelUser())->setUser($member)->setRelationType($type));
        }
        $em->flush();

        return $group;
    }
}
