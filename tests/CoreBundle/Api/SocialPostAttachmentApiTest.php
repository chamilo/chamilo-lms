<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The attachment list of a post reveals file names and URLs, so it must follow
 * the visibility of the post itself, not only require a logged-in user.
 */
class SocialPostAttachmentApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSenderListsAttachmentsOfOwnPost(): void
    {
        $sender = $this->createUser('spal_sender');
        $post = $this->createPostWithAttachment($sender);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($sender))
            ->request('GET', '/api/social_posts/'.$post->getId().'/attachments')
        ;

        $this->assertResponseIsSuccessful();

        $members = $response->toArray()['hydra:member'];
        $this->assertCount(1, $members);
        $this->assertSame('logo.png', $members[0]['filename']);
        $this->assertNotEmpty($members[0]['contentUrl']);
        // The stored path is internal; only the public URL may leave the server.
        $this->assertArrayNotHasKey('path', $members[0]);
    }

    public function testUnrelatedUserCannotListAttachments(): void
    {
        $sender = $this->createUser('spal_sender');
        $stranger = $this->createUser('spal_stranger');
        $post = $this->createPostWithAttachment($sender);

        $this->createClientWithCredentials($this->getUserTokenFromUser($stranger))
            ->request('GET', '/api/social_posts/'.$post->getId().'/attachments')
        ;

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnonymousCannotListAttachments(): void
    {
        $sender = $this->createUser('spal_sender');
        $post = $this->createPostWithAttachment($sender);

        $response = static::createClient()->request('GET', '/api/social_posts/'.$post->getId().'/attachments');

        // The web firewall answers 401 and the test kernel 403: both deny access.
        $this->assertContains($response->getStatusCode(), [401, 403]);
    }

    private function createPostWithAttachment(User $sender): SocialPost
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('social.allow_social_tool', 'true');

        $post = (new SocialPost())
            ->setContent('Private post')
            ->setType(SocialPost::TYPE_WALL_POST)
            ->setSender($sender)
        ;

        $em = $this->getEntityManager();
        $em->persist($post);
        $em->flush();

        $this->createClientWithCredentials($this->getUserTokenFromUser($sender))->request(
            'POST',
            '/api/social_post_attachments',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => ['messageId' => (string) $post->getId()],
                    'files' => ['file' => $this->getUploadedFile()],
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);

        return $post;
    }
}
