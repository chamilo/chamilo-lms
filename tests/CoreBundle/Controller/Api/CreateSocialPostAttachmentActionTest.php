<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CoreBundle\Entity\SocialPostAttachment;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An attachment becomes part of the post its sender and recipients see, so only
 * someone allowed to edit that post may add one.
 */
class CreateSocialPostAttachmentActionTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSenderCanAttachToOwnPost(): void
    {
        $sender = $this->createUser('spa_sender');
        $post = $this->createPost($sender);

        $this->uploadAttachment($sender, $post);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(1, $this->countAttachments($post));
    }

    public function testUnrelatedUserCannotAttachToSomeoneElsesPost(): void
    {
        $sender = $this->createUser('spa_sender');
        $stranger = $this->createUser('spa_stranger');
        $post = $this->createPost($sender);

        $this->uploadAttachment($stranger, $post);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countAttachments($post));
    }

    public function testRecipientCannotAttachToPostAddressedToThem(): void
    {
        $sender = $this->createUser('spa_sender');
        $recipient = $this->createUser('spa_recipient');
        $post = $this->createPost($sender, $recipient);

        // The recipient can read the post, but it is still the sender's message.
        $this->uploadAttachment($recipient, $post);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countAttachments($post));
    }

    private function createPost(User $sender, ?User $recipient = null): SocialPost
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('social.allow_social_tool', 'true');

        $post = (new SocialPost())
            ->setContent('Private post')
            ->setType(SocialPost::TYPE_WALL_POST)
            ->setSender($sender)
            ->setUserReceiver($recipient)
        ;

        $em = $this->getEntityManager();
        $em->persist($post);
        $em->flush();

        return $post;
    }

    private function uploadAttachment(User $user, SocialPost $post): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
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
    }

    private function countAttachments(SocialPost $post): int
    {
        return $this->getEntityManager()
            ->getRepository(SocialPostAttachment::class)
            ->count(['socialPost' => $post->getId()])
        ;
    }
}
