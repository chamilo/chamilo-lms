<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageAttachment;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\MessageTag;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Repository\MessageTagRepository;
use Chamilo\CoreBundle\Repository\Node\MessageAttachmentRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Response;

class MessageRepositoryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCreateMessage(): void
    {
        $this->setPlatformSenderAddress();
        $this->allowMessagingAnyPlatformUser();

        $this->createUser('from');
        $senderUserIri = $this->findIriBy(User::class, ['username' => 'from']);
        $fromUserToken = $this->getUserToken(['username' => 'from', 'password' => 'from']);

        $this->createUser('to');
        $receiverUserIri = $this->findIriBy(User::class, ['username' => 'to']);
        $receiverUserToken = $this->getUserToken(['username' => 'to', 'password' => 'to'], true);

        $this->createUser('cc');
        $receiverCopyUserIri = $this->findIriBy(User::class, ['username' => 'cc']);
        $receiverCopyUserToken = $this->getUserToken(['username' => 'cc', 'password' => 'cc'], true);

        $response = $this
            ->createClientWithCredentials($fromUserToken)
            ->request(
                'POST',
                '/api/messages',
                [
                    'json' => [
                        'title' => 'hello',
                        'content' => 'content of hello',
                        'msgType' => Message::MESSAGE_TYPE_INBOX,
                        'sender' => $senderUserIri,
                        'receivers' => [
                            [
                                'receiver' => $receiverUserIri,
                                'receiverType' => MessageRelUser::TYPE_TO,
                            ],
                            [
                                'receiver' => $receiverCopyUserIri,
                                'receiverType' => MessageRelUser::TYPE_CC,
                            ],
                        ],
                    ],
                ]
            )
        ;

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/Message',
                '@type' => 'Message',
                'sender' => [
                    '@id' => $senderUserIri,
                ],
                'msgType' => Message::MESSAGE_TYPE_INBOX,
                'receiversTo' => [
                    0 => [
                        '@type' => 'MessageRelUser',
                        'receiver' => [
                            '@id' => $receiverUserIri,
                        ],
                        'receiverType' => MessageRelUser::TYPE_TO,
                    ],
                ],
                'receiversCc' => [
                    0 => [
                        '@type' => 'MessageRelUser',
                        'receiver' => [
                            '@id' => $receiverCopyUserIri,
                        ],
                        'receiverType' => MessageRelUser::TYPE_CC,
                    ],
                ],
            ]
        );
        $this->assertEmailCount(2);

        $messageArray = $response->toArray();
        $messageRelUserIri = $messageArray['firstReceiver']['@id'];

        // PATCH, not PUT: receiver is not writable and a PUT replaces the whole
        // representation, so it would arrive null. The Vue service does the same.
        $this
            ->createClientWithCredentials($receiverUserToken)
            ->request(
                'PATCH',
                $messageRelUserIri,
                [
                    'json' => [
                        'read' => true,
                        'starred' => true,
                    ],
                    'headers' => ['content-type' => 'application/merge-patch+json'],
                ]
            )
        ;

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertJsonContains(
            [
                '@type' => 'MessageRelUser',
                'read' => true,
                'starred' => true,
            ]
        );
    }

    public function testCreateMessageWithTags(): Message
    {
        $em = $this->getEntityManager();

        $messageTagRepo = self::getContainer()->get(MessageTagRepository::class);
        $messageRepo = self::getContainer()->get(MessageRepository::class);
        $userRepo = self::getContainer()->get(UserRepository::class);
        $messageRelUserRepo = $em->getRepository(MessageRelUser::class);

        $admin = $this->getUser('admin');
        $testUser = $this->createUser('test');

        $message = (new Message())
            ->setTitle('hello')
            ->setContent('content')
            ->setMsgType(Message::MESSAGE_TYPE_INBOX)
            ->setSender($admin)
            ->addReceiverTo($testUser)
        ;

        $this->assertHasNoEntityViolations($message);
        $messageRepo->update($message);

        // 1. Message exists in the inbox.
        $count = $messageRepo->count(['msgType' => Message::MESSAGE_TYPE_INBOX]);
        $this->assertSame(1, $count);

        $em->clear();

        /** @var User $testUser */
        $testUser = $userRepo->find($testUser->getId());

        // Getting message sent.
        /** @var MessageRelUser $receivedMessage */
        $receivedMessage = $testUser->getReceivedMessages()->first();

        // Add tags to the same message.
        $tag = (new MessageTag())
            ->setTag('my tag')
            ->setUser($testUser)
            ->addMessage($receivedMessage)
        ;
        $this->assertHasNoEntityViolations($tag);
        $messageTagRepo->update($tag);

        // 1 tag created.
        $this->assertSame(1, $messageTagRepo->count([]));

        // MessageRelUser has 1 tag
        $this->assertSame(1, $receivedMessage->getTags()->count());

        // Add same tag again, should appear an invalid entity.
        $tag = (new MessageTag())
            ->setTag('my tag')
            ->setUser($testUser)
            ->addMessage($receivedMessage)
        ;
        $this->assertSame(1, $this->getViolations($tag)->count());
        $em->clear();

        /** @var User $testUser */
        $testUser = $userRepo->find($testUser->getId());

        /** @var MessageRelUser $receivedMessage */
        $receivedMessage = $testUser->getReceivedMessages()->first();

        // Add second tag.
        $tag = (new MessageTag())
            ->setTag('my tag 2')
            ->setUser($testUser)
            ->addMessage($receivedMessage)
        ;

        $this->assertHasNoEntityViolations($tag);
        $messageTagRepo->update($tag);

        $this->assertSame(2, $receivedMessage->getTags()->count());
        $this->assertSame(1, $messageRepo->count([]));
        $this->assertSame(1, $messageRelUserRepo->count([]));
        $this->assertSame(2, $messageTagRepo->count([]));

        return $message;
    }

    public function testDeleteMessageTag(): void
    {
        $em = $this->getEntityManager();
        $messageTagRepo = self::getContainer()->get(MessageTagRepository::class);
        $messageRepo = self::getContainer()->get(MessageRepository::class);
        $messageRelUserRepo = $em->getRepository(MessageRelUser::class);

        $message = $this->testCreateMessageWithTags();

        /** @var Message $message */
        $message = $messageRepo->find($message->getId());
        $this->assertSame(1, $message->getReceivers()->count());

        /** @var MessageRelUser $messageRelUser */
        $messageRelUser = $message->getReceivers()->first();
        $tag = $messageTagRepo->find($messageRelUser->getTags()->first());

        $messageTagRepo->delete($tag);

        /** @var Message $message */
        $message = $messageRepo->find($message->getId());

        $this->assertSame(1, $message->getReceivers()->count());
        $this->assertSame(1, $messageRepo->count([]));
        $this->assertSame(1, $messageRelUserRepo->count([]));
        $this->assertSame(1, $messageTagRepo->count([]));
    }

    public function testDeleteMessageWithTag(): void
    {
        $em = $this->getEntityManager();
        $messageTagRepo = self::getContainer()->get(MessageTagRepository::class);
        $messageRepo = self::getContainer()->get(MessageRepository::class);
        $messageRelUserRepo = $em->getRepository(MessageRelUser::class);

        $message = $this->testCreateMessageWithTags();

        /** @var Message $message */
        $message = $messageRepo->find($message->getId());

        $messageRepo->delete($message);

        $this->assertSame(1, $messageRepo->count([]));
        $this->assertSame(1, $messageRelUserRepo->count([]));
        $this->assertSame(2, $messageTagRepo->count([]));

        $this->assertNotNull($this->getUser('admin'));
        $this->assertNotNull($this->getUser('test'));
    }

    public function testCreateMessageWithAttachment(): void
    {
        $user1 = $this->getUser('admin');
        $user2 = $this->createUser('user2');

        $user1Token = $this->getUserTokenFromUser($user1);

        $client = $this->createClientWithCredentials($user1Token);

        $file = $this->getUploadedFile();

        $resourceFile = $client->request(
            'POST',
            '/api/resource_files',
            [
                'headers' => [
                    'Content-Type' => 'multipart/form-data',
                ],
                'extra' => [
                    'files' => [
                        'file' => $file,
                    ],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/ResourceFile',
                '@type' => 'http://schema.org/MediaObject',
            ]
        );

        $resourceFileId = $resourceFile->toArray()['@id'];

        $client->request(
            'POST',
            '/api/messages',
            [
                'json' => [
                    'msgType' => Message::MESSAGE_TYPE_INBOX,
                    'title' => 'Message title',
                    'content' => 'Message content',
                    'receivers' => [
                        [
                            'receiver' => "/api/users/{$user2->getId()}",
                            'receiverType' => MessageRelUser::TYPE_TO,
                        ],
                    ],
                    'sender' => "/api/users/{$user1->getId()}",
                    'attachments' => [
                        [
                            'resourceFileToAttach' => $resourceFileId,
                        ],
                    ],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        $this->assertJsonContains(
            [
                '@context' => '/api/contexts/Message',
                '@type' => 'Message',
                'sender' => [
                    '@id' => "/api/users/{$user1->getId()}",
                ],
                'receiversTo' => [
                    [
                        '@type' => 'MessageRelUser',
                        'receiver' => [
                            '@id' => "/api/users/{$user2->getId()}",
                        ],
                        'receiverType' => MessageRelUser::TYPE_TO,
                    ],
                ],
                'msgType' => Message::MESSAGE_TYPE_INBOX,
                'title' => 'Message title',
                'content' => 'Message content',
                'attachments' => [
                    [
                        '@type' => 'http://schema.org/MediaObject',
                        'resourceNode' => [
                            '@type' => 'ResourceNode',
                            'resourceFiles' => [
                                [
                                    '@type' => 'http://schema.org/MediaObject',
                                    '@id' => $resourceFileId,
                                ],
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    public function testDeleteMessage(): void
    {
        $em = $this->getEntityManager();

        $messageAttachmentRepo = self::getContainer()->get(MessageAttachmentRepository::class);
        $messageTagRepo = self::getContainer()->get(MessageTagRepository::class);
        $messageRepo = self::getContainer()->get(MessageRepository::class);
        $userRepo = self::getContainer()->get(UserRepository::class);
        $messageRelUserRepo = $em->getRepository(MessageRelUser::class);

        $admin = $this->getUser('admin');
        $testUser = $this->createUser('test');

        // 1. Create message.
        $message = (new Message())
            ->setTitle('hello')
            ->setContent('content')
            ->setMsgType(Message::MESSAGE_TYPE_INBOX)
            ->setSender($admin)
            ->addReceiverTo($testUser)
        ;

        $messageRelUserSender = new MessageRelUser();
        $messageRelUserSender->setMessage($message)
            ->setReceiver($admin)
            ->setReceiverType(MessageRelUser::TYPE_SENDER)
        ;

        $em->persist($messageRelUserSender);
        $em->flush();

        $this->assertHasNoEntityViolations($message);
        $messageRepo->update($message);

        $file = $this->getUploadedFile();

        // 2. Create attachment.
        $attachment = (new MessageAttachment())
            ->setFilename($file->getFilename())
            ->setMessage($message)
            ->setParent($message->getSender())
            ->setCreator($message->getSender())
        ;
        $em->persist($attachment);
        $messageAttachmentRepo->addFile($attachment, $file);
        $em->flush();
        $em->clear();

        $url = $messageAttachmentRepo->getResourceFileUrl($attachment);
        $this->assertNotEmpty($url);

        // Create tag.
        /** @var User $testUser */
        $testUser = $userRepo->find($testUser->getId());

        /** @var MessageRelUser $receivedMessage */
        $receivedMessage = $testUser->getReceivedMessages()->first();

        $tag = (new MessageTag())
            ->setTag('my tag')
            ->setUser($testUser)
            ->addMessage($receivedMessage)
        ;
        $this->assertHasNoEntityViolations($tag);
        $messageTagRepo->update($tag);

        $em->clear();

        /** @var Message $message */
        $message = $messageRepo->find($message->getId());
        $messageRepo->delete($message);

        // Message is not deleted.
        $this->assertSame(1, $messageRepo->count([]));
        // Message has 2 message_rel_user (sender and receiver).
        $this->assertSame(2, $messageRelUserRepo->count([]));
        // No attachments.
        $this->assertSame(1, $messageAttachmentRepo->count([]));
        // 2 tags still exists.
        $this->assertSame(1, $messageTagRepo->count([]));

        /** @var Message $message */
        $message = $messageRepo->find($message->getId());

        $em->remove($message->getReceiversSender()[0]);
        $em->flush();

        $this->assertSame(1, $message->getReceivers()->count());
    }

    public function testCreateMessageWithApiAsOtherUser(): void
    {
        $fromUser = $this->createUser('from');
        $toUser = $this->createUser('to');

        // Try to send a message as another user.
        $this->createUser('bad');
        $tokenFromBadUser = $this->getUserToken(
            [
                'username' => 'bad',
                'password' => 'bad',
            ],
            true
        );

        $this->createClientWithCredentials($tokenFromBadUser)->request(
            'POST',
            '/api/messages',
            [
                'json' => [
                    'title' => 'hello',
                    'content' => 'content of hello',
                    'msgType' => Message::MESSAGE_TYPE_INBOX,
                    'sender' => $fromUser->getIri(),
                    'receiversTo' => [
                        [
                            'receiver' => $toUser->getIri(),
                        ],
                    ],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);

        // Try to send a message as another user.
        $this->createClientWithCredentials($tokenFromBadUser)->request(
            'POST',
            '/api/messages',
            [
                'json' => [
                    'title' => 'hello',
                    'content' => 'content of hello',
                    'msgType' => Message::MESSAGE_TYPE_INBOX,
                    'sender' => $toUser->getIri(),
                    'receivers' => [
                        [
                            'receiver' => $fromUser->getIri(),
                        ],
                    ],
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteMessageWithApi(): void
    {
        $this->allowMessagingAnyPlatformUser();

        /** @var MessageRepository $messageRepo */
        $messageRepo = self::getContainer()->get(MessageRepository::class);

        $fromUser = $this->createUser('from');
        $toUser = $this->createUser('to');

        $tokenFrom = $this->getUserToken(
            [
                'username' => 'from',
                'password' => 'from',
            ]
        );

        $response = $this->createClientWithCredentials($tokenFrom)->request(
            'POST',
            '/api/messages',
            [
                'json' => [
                    'title' => 'hello',
                    'content' => 'content of hello',
                    'msgType' => Message::MESSAGE_TYPE_INBOX,
                    'sender' => $fromUser->getIri(),
                    'receivers' => [
                        [
                            'receiver' => $toUser->getIri(),
                        ],
                    ],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);

        $messageIri = $response->toArray()['@id'];
        $messageId = $response->toArray()['id'];

        // Sender cannot delete a message already sent.
        $this->createClientWithCredentials($tokenFrom)->request(
            'DELETE',
            $messageIri,
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        /** @var Message $message */
        $message = $messageRepo->find($messageId);

        $senderRelation = $message->getReceiversSender()[0];
        $senderRelationIri = $this->findIriBy(
            MessageRelUser::class,
            ['id' => $senderRelation->getId()]
        );

        $this
            ->createClientWithCredentials($tokenFrom)
            ->request('DELETE', $senderRelationIri)
        ;

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        /** @var Message $message */
        $message = $messageRepo->find($messageId);

        // Receiver deletes the message.
        $tokenTo = $this->getUserToken(
            [
                'username' => 'to',
                'password' => 'to',
            ],
            true
        );

        // getFirstReceiver() is receivers->first() over an unordered collection
        // that still holds the sender relation deleted above, so which one comes
        // back depends on the row order the database happens to return -- it is
        // the TO relation on MariaDB and the stale sender one on MySQL, whose id
        // no longer resolves to an IRI. Ask for the TO relation by type, the way
        // the sender relation is asked for above.
        $receiverRelation = $message->getReceiversTo()[0];
        $receiverRelationIri = $this->findIriBy(
            MessageRelUser::class,
            ['id' => $receiverRelation->getId()]
        );

        $this->createClientWithCredentials($tokenTo)->request(
            'DELETE',
            $receiverRelationIri,
        );
        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testGetMessageByUser(): void
    {
        $messageRepo = self::getContainer()->get(MessageRepository::class);

        $admin = $this->getUser('admin');
        $testUser = $this->createUser('test');

        $message = (new Message())
            ->setTitle('hello')
            ->setContent('content')
            ->setMsgType(Message::MESSAGE_TYPE_INBOX)
            ->setSender($admin)
            ->addReceiverTo($testUser)
        ;

        $this->assertHasNoEntityViolations($message);
        $messageRepo->update($message);

        $messages = $messageRepo->getMessageByUser($testUser, Message::MESSAGE_TYPE_INBOX);
        $this->assertSame(1, \count($messages));
    }

    /**
     * Once the message is sent, its rows are the mailbox of each receiver: the sender may
     * still edit the message, but not the rows nested in it.
     */
    public function testReceiversAreOnlyWritableOnCreation(): void
    {
        // An edit is refused when a receiver of the message is no longer reachable by the sender.
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;
        $sender = $this->createUser('rowsender');
        $receiver = $this->createUser('rowreceiver');
        $other = $this->createUser('rowother');
        $row = $this->createReceivedMessage($sender, $receiver);
        $rowId = $row->getId();

        $data = $this->createClientWithCredentials($this->getUserTokenFromUser($sender))->request(
            'PATCH',
            '/api/messages/'.$row->getMessage()->getId(),
            [
                'headers' => ['content-type' => 'application/merge-patch+json'],
                'json' => [
                    'title' => 'edited',
                    'receivers' => [
                        ['id' => '/api/message_rel_users/'.$rowId, 'read' => true, 'starred' => true],
                        ['receiver' => $other->getIri(), 'receiverType' => MessageRelUser::TYPE_TO],
                    ],
                ],
            ]
        )->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertSame('edited', $data['title']);
        $this->assertSame(
            [$receiver->getIri()],
            array_map(static fn (array $item) => $item['receiver']['@id'], $data['receiversTo'])
        );

        $em = $this->getEntityManager();
        $em->clear();
        $row = $em->find(MessageRelUser::class, $rowId);
        $this->assertFalse($row->isRead());
        $this->assertFalse($row->isStarred());
    }

    /**
     * Whether a receiver read, starred or tagged the message is private to that receiver.
     */
    public function testMailboxStateIsOnlyReturnedToItsReceiver(): void
    {
        $sender = $this->createUser('statesender');
        $receiver = $this->createUser('statereceiver');
        $copyReceiver = $this->createUser('statecopy');
        $row = $this->createReceivedMessage($sender, $receiver, $copyReceiver);
        $messageIri = '/api/messages/'.$row->getMessage()->getId();

        $em = $this->getEntityManager();
        $row
            ->setRead(true)
            ->addTag((new MessageTag())->setTag('private')->setUser($receiver))
        ;
        $em->flush();

        foreach ([$sender, $copyReceiver] as $otherUser) {
            $data = $this->createClientWithCredentials($this->getUserTokenFromUser($otherUser))
                ->request('GET', $messageIri)
                ->toArray()
            ;

            // The recipients themselves stay visible.
            $this->assertSame($receiver->getIri(), $data['receiversTo'][0]['receiver']['@id']);
            foreach (['read', 'starred', 'tags'] as $field) {
                $this->assertArrayNotHasKey($field, $data['receiversTo'][0]);
            }
        }

        // The last user of the loop is the copy receiver, who still gets their own state.
        $this->assertFalse($data['receiversCc'][0]['read']);

        $data = $this->createClientWithCredentials($this->getUserTokenFromUser($receiver))
            ->request('GET', $messageIri)
            ->toArray()
        ;
        $this->assertTrue($data['receiversTo'][0]['read']);
        $this->assertSame('private', $data['receiversTo'][0]['tags'][0]['tag']);
        $this->assertArrayNotHasKey('read', $data['receiversCc'][0]);
    }

    /**
     * Tags are personal: a user can neither put the tag of someone else on their own row,
     * where they would read it, nor create one in the name of someone else.
     */
    public function testReceiverOnlyUsesOwnTags(): void
    {
        $owner = $this->createUser('tagowner');
        $receiver = $this->createUser('tagreceiver');
        $rowId = $this->createReceivedMessage($owner, $receiver)->getId();

        $em = $this->getEntityManager();
        $foreignTag = (new MessageTag())->setTag('foreign')->setUser($owner);
        $em->persist($foreignTag);
        $em->flush();

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($receiver));
        $patchTags = static fn (array $tags) => $client->request(
            'PATCH',
            '/api/message_rel_users/'.$rowId,
            [
                'headers' => ['content-type' => 'application/merge-patch+json'],
                'json' => ['tags' => $tags],
            ]
        );

        $patchTags(['/api/message_tags/'.$foreignTag->getId()]);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $em = $this->getEntityManager();
        $em->clear();
        $this->assertCount(0, $em->find(MessageRelUser::class, $rowId)->getTags());

        $data = $patchTags([['tag' => 'mine', 'user' => $owner->getIri()]])->toArray();
        $this->assertSame('mine', $data['tags'][0]['tag']);

        $newTag = $this->getEntityManager()->getRepository(MessageTag::class)->findOneBy(['tag' => 'mine']);
        $this->assertSame($receiver->getId(), $newTag->getUser()->getId());

        // The own tags are still accepted by reference.
        $patchTags(['/api/message_tags/'.$newTag->getId(), ['tag' => 'second']]);
        $this->assertResponseIsSuccessful();
    }

    private function createReceivedMessage(User $sender, User $receiver, ?User $copyReceiver = null): MessageRelUser
    {
        $message = (new Message())
            ->setTitle('hello')
            ->setContent('content')
            ->setMsgType(Message::MESSAGE_TYPE_INBOX)
            ->setSender($sender)
            ->addReceiverTo($receiver)
        ;

        if (null !== $copyReceiver) {
            $message->addReceiverCc($copyReceiver);
        }

        self::getContainer()->get(MessageRepository::class)->update($message);

        return $message->getReceiversTo()[0];
    }

    /**
     * MailHelper gives up without a sender address, and the fixtures leave it
     * empty because a real install takes it from the installer.
     */
    private function setPlatformSenderAddress(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('mail.mailer_from_email', 'noreply@example.com')
        ;
    }

    /**
     * MessageVoter::CREATE now re-checks the TO/CC receivers (fixing the receiver-scoping gap
     * legacy-ajax-02's security review also found on this API route): the freshly created,
     * otherwise-unrelated users these tests send between is exactly the case that gap used to
     * leave open, so tests whose point is the message/attachment/notification mechanics -- not
     * authorization -- opt into the platform-wide setting instead of fabricating a relation.
     */
    private function allowMessagingAnyPlatformUser(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;
    }

    /**
     * Attaching a file that already belongs to another resource would move it
     * into the attachment, where the sender and the receivers can read it.
     */
    public function testCannotAttachFileOfAnotherResource(): void
    {
        $owner = $this->createUser('attachowner', 'attachowner');
        $ownerToken = $this->getUserToken(['username' => 'attachowner', 'password' => 'attachowner'], true);
        $file = $this->getUploadedFile();

        $response = $this->createClientWithCredentials($ownerToken)->request(
            'POST',
            '/api/personal_files',
            [
                'headers' => [
                    'Accept' => 'application/ld+json',
                    'Content-Type' => 'multipart/form-data',
                ],
                'extra' => [
                    'files' => [
                        'uploadFile' => $file,
                    ],
                ],
                'json' => [
                    'filetype' => 'file',
                    'size' => $file->getSize(),
                    'parentResourceNodeId' => $owner->getResourceNode()->getId(),
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
        $ownerNode = $response->toArray()['resourceNode'];
        $ownerFileIri = $ownerNode['resourceFiles'][0]['@id'];

        $sender = $this->createUser('attachsender', 'attachsender');
        $receiver = $this->createUser('attachreceiver');
        $senderToken = $this->getUserToken(['username' => 'attachsender', 'password' => 'attachsender'], true);

        $this->createClientWithCredentials($senderToken)->request(
            'POST',
            '/api/messages',
            [
                'json' => [
                    'msgType' => Message::MESSAGE_TYPE_INBOX,
                    'title' => 'Message title',
                    'content' => 'Message content',
                    'receivers' => [
                        [
                            'receiver' => "/api/users/{$receiver->getId()}",
                            'receiverType' => MessageRelUser::TYPE_TO,
                        ],
                    ],
                    'sender' => "/api/users/{$sender->getId()}",
                    'attachments' => [
                        [
                            'resourceFileToAttach' => $ownerFileIri,
                        ],
                    ],
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(403);

        $ownerFile = $this->getEntityManager()
            ->getRepository(ResourceFile::class)
            ->find((int) basename($ownerFileIri))
        ;
        $this->getEntityManager()->refresh($ownerFile);

        $this->assertSame($ownerNode['@id'], '/api/resource_nodes/'.$ownerFile->getResourceNode()->getId());
    }
}
