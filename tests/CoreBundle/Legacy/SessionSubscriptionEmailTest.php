<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Subscribing a user to a session sends one email and leaves one copy in the inbox. The copy used
 * to send the same email again.
 *
 * Refs #9181.
 */
final class SessionSubscriptionEmailTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        Container::setSession($httpSession);
        // The sender of the inbox copy is the user of the security token, not of the legacy session.
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($this->getAdmin(), 'main', $this->getAdmin()->getRoles())
        );
        Container::$twig = self::getContainer()->get('twig');
        self::getContainer()->get('request_stack')->push($request);
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $settings->updateSetting('mail.mailer_from_email', 'platform@example.com');
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    public function testLearnerGetsOneEmailAndOneInboxMessage(): void
    {
        $learner = $this->createUser('ssmail_learner');
        $session = $this->createSession('ssmail session');
        $session->setSendSubscriptionNotification(true);
        $this->getEntityManager()->flush();

        SessionManager::subscribeUsersToSession((int) $session->getId(), [$learner->getId()]);

        $this->assertSame(1, $this->countEmails($learner));
        $this->assertSame(1, $this->countInboxMessages($learner));
        $this->assertTrue(SessionManager::isUserSubscribedAsStudent((int) $session->getId(), $learner->getId()));
    }

    public function testBossGetsOneEmailAndOneInboxMessage(): void
    {
        $learner = $this->createUser('ssmail_learner2');
        $boss = $this->createUser('ssmail_boss');
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($learner)
                ->setFriend($boss)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS)
        );
        $session = $this->createSession('ssmail boss session');
        $session->setNotifyBoss(true);
        $em->flush();

        SessionManager::subscribeUsersToSession((int) $session->getId(), [$learner->getId()]);

        $this->assertSame(1, $this->countEmails($boss));
        $this->assertSame(1, $this->countInboxMessages($boss));
        $this->assertSame(0, $this->countEmails($learner));
    }

    private function countEmails(User $user): int
    {
        $count = 0;
        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email && $user->getEmail() === $message->getTo()[0]->getAddress()) {
                ++$count;
            }
        }

        return $count;
    }

    private function countInboxMessages(User $user): int
    {
        return (int) Database::getConnection()->fetchOne(
            'SELECT COUNT(*) FROM message_rel_user WHERE user_id = ? AND receiver_type = 1',
            [$user->getId()]
        );
    }
}
