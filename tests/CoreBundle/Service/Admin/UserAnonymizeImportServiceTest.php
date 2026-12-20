<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Admin\UserAnonymizeImportFile;
use Chamilo\CoreBundle\Service\Admin\UserAnonymizeImportService;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Runs only against the PHPUnit fixture database; all target users are synthetic. */
final class UserAnonymizeImportServiceTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testPreviewBindsIdentityAndOnlyRenamesAReviewedExclusiveSession(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();
        $actor = $this->getAdmin();
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        $username = 'qa_anon_'.bin2hex(random_bytes(6));
        $target = $this->createUser($username, '', '', 'ROLE_STUDENT');
        $other = $this->createUser($username.'_other', '', '', 'ROLE_STUDENT');
        self::assertInstanceOf(User::class, $target);
        self::assertInstanceOf(User::class, $other);
        $target->setStatus(CourseRelUser::STUDENT)->setPhone('123456789');
        $other->setStatus(CourseRelUser::STUDENT);
        $sole = (new Session())->setTitle('QA sole session')->addAccessUrl($url)->addUserInSession(Session::STUDENT, $target);
        $shared = (new Session())->setTitle('QA shared session')->addAccessUrl($url)->addUserInSession(Session::STUDENT, $target)->addUserInSession(Session::STUDENT, $other);
        $changed = (new Session())->setTitle('QA changed session')->addAccessUrl($url)->addUserInSession(Session::STUDENT, $target);
        foreach ([$sole, $shared, $changed] as $session) {
            $em->persist($session);
        }
        $em->flush();
        $id = (int) $target->getId();
        $actorId = (int) $actor->getId();
        $urlId = (int) $url->getId();
        $soleId = (int) $sole->getId();
        $sharedId = (int) $shared->getId();
        $changedId = (int) $changed->getId();
        $otherId = (int) $other->getId();
        $em->clear();
        $actor = $em->find(User::class, $actorId);
        $url = $em->find(AccessUrl::class, $urlId);
        self::assertInstanceOf(User::class, $actor);
        self::assertInstanceOf(AccessUrl::class, $url);
        $service = self::getContainer()->get(UserAnonymizeImportService::class);
        $entries = $service->prepare(UserAnonymizeImportFile::parse($username."\n".$username."\n".$actor->getUsername()."\n".$username.'_missing'), $actor, $url, true);
        self::assertSame(['eligible', 'excluded', 'excluded', 'excluded'], array_column($entries, 'status'));
        self::assertSame($id, $entries[0]['targetId']);
        self::assertEqualsCanonicalizing([$soleId, $changedId], $entries[0]['sessionIds']);
        self::assertSame(1, $entries[0]['sessionsSkipped']);
        self::assertSame('Duplicate', $entries[1]['message']);
        self::assertSame('Protected account.', $entries[2]['message']);
        $conn = $em->getConnection();
        self::assertSame($username, $conn->fetchOne('SELECT username FROM user WHERE id = ?', [$id]));
        $password = $conn->fetchOne('SELECT password FROM user WHERE id = ?', [$id]);
        $stale = $entries[0];
        $stale['username'] .= '_changed';
        self::assertSame('error', $service->execute($stale, $actor, $url, true, true)['status']);
        self::assertSame($username, $conn->fetchOne('SELECT username FROM user WHERE id = ?', [$id]));
        // A second learner joins after the preview. The rename must be skipped.
        $changed = $em->find(Session::class, $changedId);
        $other = $em->find(User::class, $otherId);
        self::assertInstanceOf(Session::class, $changed);
        self::assertInstanceOf(User::class, $other);
        $changed->addUserInSession(Session::STUDENT, $other);
        $em->flush();
        $result = $service->execute($entries[0], $actor, $url, true, true);
        self::assertSame('success', $result['status']);
        self::assertSame(1, $result['sessionsRenamed']);
        self::assertSame(2, $result['sessionsSkipped']);
        self::assertStringStartsWith('anon', (string) $conn->fetchOne('SELECT username FROM user WHERE id = ?', [$id]));
        self::assertSame($password, $conn->fetchOne('SELECT password FROM user WHERE id = ?', [$id]));
        self::assertStringStartsWith('anon_session', (string) $conn->fetchOne('SELECT title FROM session WHERE id = ?', [$soleId]));
        self::assertSame('QA shared session', $conn->fetchOne('SELECT title FROM session WHERE id = ?', [$sharedId]));
        self::assertSame('QA changed session', $conn->fetchOne('SELECT title FROM session WHERE id = ?', [$changedId]));
        self::assertSame(3, (int) $conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE user_id = ?', [$id]));
        self::assertSame(1, (int) $conn->fetchOne("SELECT COUNT(*) FROM track_e_default WHERE default_event_type = 'user_anonymized' AND default_user_id = ? AND default_value = ?", [$actorId, serialize($id)]));
        // Replaying a reviewed entry never creates another pseudonym or event.
        self::assertSame('error', $service->execute($entries[0], $actor, $url, true, true)['status']);
    }
}
