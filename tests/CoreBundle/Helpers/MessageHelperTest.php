<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Service\User\UserAccountNotifier;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use MessageManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class MessageHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use MailerAssertionsTrait;

    private MessageHelper $helper;
    private SettingsManager $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        Container::setContainer($container);
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $session = new HttpSession(new MockArraySessionStorage());
        $session->set('access_url_id', $this->getAccessUrl()->getId());
        $request = Request::create('/');
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        Container::setRequest($request);
        Container::setSession($session);
        Container::$twig = $container->get('twig');
        $this->settings = $container->get(SettingsManager::class);
        $this->settings->setUrl($this->getAccessUrl());
        $this->settings->updateSetting('mail.mailer_from_email', 'platform@example.com');
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';

        $this->logInAs($this->getUser('admin'));
        $this->helper = $container->get(MessageHelper::class);
    }

    public function testAMessageStaysInBothBoxesAndIsSentByEmail(): void
    {
        $recipient = $this->createUser('msg_recipient');
        $id = $this->helper->send(new OutgoingMessage(
            $recipient->getId(),
            'Hello there',
            '<a href="/courses">Courses</a>',
            isDirect: true
        ));

        $message = $this->getMessage($id);
        self::assertSame('Hello there', $message->getTitle());
        self::assertSame($this->getUser('admin')->getId(), $message->getSender()->getId());
        self::assertSame(
            [(int) $recipient->getId() => MessageRelUser::TYPE_TO, (int) $this->getUser('admin')->getId() => MessageRelUser::TYPE_SENDER],
            $this->getBoxes($id)
        );

        $emails = $this->getEmails();
        self::assertCount(1, $emails);
        self::assertSame('Hello there', $emails[0]->getSubject());
        self::assertMatchesRegularExpression('#href="https?://[^"]+/courses"#', (string) $emails[0]->getHtmlBody());
    }

    public function testTheSubjectOfTheEmailNamesTheSenderUnlessTheMessageIsDirect(): void
    {
        $this->helper->send(new OutgoingMessage($this->createUser('msg_named')->getId(), 'Secret', 'Text'));

        self::assertNotSame('Secret', $this->getEmails()[0]->getSubject());
    }

    public function testItCanBeLeftOnlyInTheInbox(): void
    {
        $id = $this->helper->send(new OutgoingMessage($this->createUser('msg_quiet')->getId(), 'Hi', 'Text', byEmail: false));

        self::assertGreaterThan(0, $id);
        self::assertSame([], $this->getEmails());
    }

    public function testSomeMessagesAreRefused(): void
    {
        $user = $this->createUser('msg_refused');
        self::assertSame(0, $this->helper->send(new OutgoingMessage($user->getId(), '', 'No subject')));
        self::assertSame(0, $this->helper->send(new OutgoingMessage(999999999, 'Hi', 'Nobody')));
        self::assertSame(0, $this->helper->send(new OutgoingMessage($user->getId(), 'Hi', 'From nobody', 999999999)));

        $this->settings->updateSetting('message.message_max_upload_filesize', '1');
        self::assertSame(0, $this->helper->send(
            new OutgoingMessage($user->getId(), 'Hi', 'Too big', files: [$this->getUploadedFile()])
        ));
        $this->settings->updateSetting('message.message_max_upload_filesize', '20971520');

        $user->setActive(User::INACTIVE);
        $this->getEntityManager()->flush();
        self::assertSame(0, $this->helper->send(new OutgoingMessage($user->getId(), 'Hi', 'Inactive')));
        self::assertSame([], $this->getEmails());
        self::assertFalse(MessageManager::send_message_simple($user->getId(), 'Hi', 'Inactive'));
    }

    public function testTheFilesAreKeptAndGoWithTheEmail(): void
    {
        $file = $this->getUploadedFile();
        $id = $this->helper->send(new OutgoingMessage(
            $this->createUser('msg_files')->getId(),
            'With a file',
            'Text',
            files: [$file],
            fileComments: ['A comment']
        ));

        $attachments = $this->getMessage($id)->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame($file->getClientOriginalName(), $attachments[0]->getFilename());
        self::assertSame('A comment', $attachments[0]->getComment());
        self::assertTrue($attachments[0]->getResourceNode()->hasResourceFile());
        self::assertCount(1, $this->getEmails()[0]->getAttachments());
    }

    public function testEachMemberOfAGroupReceivesTheSameEmail(): void
    {
        $group = $this->createGroupOf('msg_member1', 'msg_member2', 'msg_member3');
        $this->helper->send($this->post($group, 'UNIQUE-BODY'));

        $bodies = array_map(static fn (Email $email): string => (string) $email->getHtmlBody(), $this->getEmails());
        self::assertCount(3, $bodies);
        self::assertStringContainsString('UNIQUE-BODY', $bodies[0]);
        self::assertCount(1, array_unique(array_map(strlen(...), $bodies)), 'The heading is not repeated.');
    }

    public function testTheEmailOfAGroupSaysWhoWrote(): void
    {
        $group = $this->createGroupOf('msg_author', 'msg_member');
        $author = $this->getUser('msg_author');
        $author->setFirstname('Jane')->setLastname('Writer');
        $this->getEntityManager()->flush();
        $this->logInAs($author);
        $this->helper->send($this->post($group, 'Text', $author));

        self::assertCount(1, $this->getEmails(), 'The author does not receive his own post.');
        $email = $this->getEmails()[0];
        self::assertStringEndsWith('in group Senders - Jane Writer', (string) $email->getSubject());
        self::assertStringContainsString('/social?uid='.$author->getId().'"  >Jane Writer</a>', (string) $email->getHtmlBody());
    }

    public function testOnlyTheMembersOfTheGroupReceiveItsPosts(): void
    {
        $relationTypes = [
            'msg_invited' => Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION,
            'msg_requester' => Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
            'msg_admin' => Usergroup::GROUP_USER_PERMISSION_ADMIN,
            'msg_moderator' => Usergroup::GROUP_USER_PERMISSION_MODERATOR,
            'msg_reader' => Usergroup::GROUP_USER_PERMISSION_READER,
            'msg_legacy_reader' => 0,
        ];
        $group = $this->createGroupOf(...array_keys($relationTypes));
        $relations = $this->getEntityManager()->getRepository(UsergroupRelUser::class);
        foreach ($relationTypes as $username => $relationType) {
            $relations->findOneBy(['usergroup' => $group, 'user' => $this->getUser($username)])->setRelationType($relationType);
        }
        $this->getEntityManager()->flush();
        $this->helper->send($this->post($group, 'Text'));

        $recipients = array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), $this->getEmails());
        $members = array_map(
            fn (string $username): string => (string) $this->getUser($username)->getEmail(),
            ['msg_admin', 'msg_moderator', 'msg_reader', 'msg_legacy_reader']
        );
        self::assertEqualsCanonicalizing($members, $recipients);
    }

    public function testAPostIsChangedOnlyByItsAuthorAModeratorOrAnAdministrator(): void
    {
        $group = $this->createGroupOf('msg_author', 'msg_other');
        $author = $this->getUser('msg_author');
        $other = $this->getUser('msg_other');
        $this->logInAs($author);
        $id = $this->helper->send($this->post($group, 'First', $author));

        $this->logInAs($other);
        self::assertSame(0, $this->helper->send($this->post($group, 'By other', $other, $id)));
        self::assertSame('First', $this->getMessage($id)->getContent());

        $this->logInAs($author);
        self::assertSame($id, $this->helper->send($this->post($group, 'Second', $author, $id)));
        self::assertSame('Second', $this->getMessage($id)->getContent());

        $inbox = $this->helper->send(new OutgoingMessage($other->getId(), 'Inbox', 'Text', $author->getId()));
        self::assertSame(0, $this->helper->send($this->post($group, 'Not a post', $author, $inbox)));
    }

    public function testTheAdministratorsAreAskedToApproveAnAccount(): void
    {
        $user = $this->createUser('msg_pending');
        $administrators = self::getContainer()->get(UserRepository::class)->getAdministratorIds();
        self::getContainer()->get(UserAccountNotifier::class)->askApproval($user);

        $messages = $this->getEntityManager()->getRepository(Message::class)->findBy(['sender' => $user]);
        self::assertCount(\count($administrators), $messages);
        self::assertStringContainsString('msg_pending', $messages[0]->getTitle());
        self::assertStringContainsString('/admin/user-edit/'.$user->getId(), $messages[0]->getContent());
        self::assertStringContainsString('Last name', $messages[0]->getContent());
    }

    public function testOnlyTheGeneralAdministratorIsAskedWhenThePlatformSaysSo(): void
    {
        $this->settings->updateSetting('admin.send_inscription_notification_to_general_admin_only', 'true');
        $this->settings->updateSetting('admin.administrator_email', 'general@example.com');
        $user = $this->createUser('msg_pending2');
        self::getContainer()->get(UserAccountNotifier::class)->askApproval($user);

        self::assertCount(0, $this->getEntityManager()->getRepository(Message::class)->findBy(['sender' => $user]));
        self::assertSame('general@example.com', $this->getEmails()[0]->getTo()[0]->getAddress());
    }

    public function testTheFormerMethodsOnlySendAnEmailWhenItIsForced(): void
    {
        $user = $this->createUser('msg_former');
        $senderId = (int) $this->getUser('admin')->getId();

        self::assertNull($this->helper->sendMessageSimple($user->getId(), 'Without a sender', 'Text'));
        $id = $this->helper->sendMessageSimple($user->getId(), 'Simple', 'Text', $senderId);
        self::assertSame('Simple', $this->getMessage((int) $id)->getTitle());
        self::assertSame([], $this->getEmails());

        self::assertNotNull(
            $this->helper->sendMessage($user->getId(), 'Forced', 'Text', senderId: $senderId, forceTitleWhenSendingEmail: true)
        );
        self::assertCount(1, $this->getEmails());
        self::assertSame('Forced', $this->getEmails()[0]->getSubject());
    }

    public function testTheLegacyFunctionsStillWork(): void
    {
        $user = $this->createUser('msg_legacy');
        $path = (string) tempnam(sys_get_temp_dir(), 'msg');
        file_put_contents($path, 'abc');
        $id = MessageManager::send_message(
            $user->getId(),
            'Legacy',
            'Text',
            [['name' => 'notes.txt', 'tmp_name' => $path, 'size' => 3, 'content' => 'abc', 'type' => 'text/plain']],
            ['Legacy comment'],
            sender_id: $this->getUser('admin')->getId()
        );

        self::assertIsInt($id);
        $attachment = $this->getMessage($id)->getAttachments()[0];
        self::assertSame('notes.txt', $attachment->getFilename());
        self::assertSame('Legacy comment', $attachment->getComment());
        self::assertFalse(MessageManager::send_message($user->getId(), '', 'Text'));
    }

    private function post(Usergroup $group, string $content, ?User $author = null, int $editedId = 0): OutgoingMessage
    {
        $author ??= $this->getUser('admin');

        return new OutgoingMessage(
            $author->getId(),
            'Topic',
            $content,
            $author->getId(),
            type: Message::MESSAGE_TYPE_GROUP,
            groupId: (int) $group->getId(),
            editedId: $editedId
        );
    }

    private function createGroupOf(string ...$usernames): Usergroup
    {
        $em = $this->getEntityManager();
        $group = $this->createUserGroup('Senders');
        $group->setGroupType(Usergroup::SOCIAL_CLASS);
        foreach ($usernames as $username) {
            $em->persist(
                (new UsergroupRelUser())
                    ->setUsergroup($group)
                    ->setUser($this->createUser($username))
                    ->setRelationType(Usergroup::GROUP_USER_PERMISSION_READER)
            );
        }
        $em->flush();

        return $group;
    }

    private function getMessage(int $id): Message
    {
        $message = $this->getEntityManager()->find(Message::class, $id);
        self::assertNotNull($message);
        $this->getEntityManager()->refresh($message);

        return $message;
    }

    /**
     * @return array<int, int>
     */
    private function getBoxes(int $messageId): array
    {
        $boxes = [];
        foreach ($this->getEntityManager()->getRepository(MessageRelUser::class)->findBy(['message' => $messageId], ['id' => 'ASC']) as $relation) {
            $boxes[(int) $relation->getReceiver()->getId()] = $relation->getReceiverType();
        }

        return $boxes;
    }

    /**
     * @return list<Email>
     */
    private function getEmails(): array
    {
        $emails = [];
        foreach (self::getMailerEvents() as $event) {
            if (!$event->isQueued() && $event->getMessage() instanceof Email) {
                $emails[] = $event->getMessage();
            }
        }

        return $emails;
    }

    private function logInAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }
}
