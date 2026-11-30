<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use MySpace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const E_WARNING;

/**
 * $this->check() is what the CSV import of my_space/user_import.php runs on the file:
 * for a username that exists on the platform but is not yet in the session, 'create' must hold the id
 * of that user (so the import subscribes the existing account instead of creating a duplicate).
 * Fixtures start with "msp5_".
 */
final class MySpaceUsernameImportTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/myspace.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function subscribe(User $user, int $sessionId, int $courseId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (user_id, session_id, c_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, 0, 1, 0, 0)',
            [$user->getId(), $sessionId, $courseId]
        );
        $this->conn()->executeStatement('UPDATE user SET status = 5 WHERE id = ?', [$user->getId()]);
    }

    /**
     * The existing-user branches leave $desired_username empty and check_user_in_array() then reads an undefined
     * "username" key (a separate, older defect that blanks the UserName): ignore that warning, only 'create' is pinned.
     */
    private function check(array $users, array $courses, int $sessionId): array
    {
        set_error_handler(static fn (): bool => true, E_WARNING);

        try {
            return MySpace::check_all_usernames($users, $courses, $sessionId);
        } finally {
            restore_error_handler();
        }
    }

    private function row(string $username): array
    {
        return ['UserName' => $username, 'FirstName' => 'Msp', 'LastName' => 'Five'];
    }

    public function testExistingUserNotInTheSessionGetsItsIdInCreate(): void
    {
        $course = $this->createCourse('msp5_c1');
        $session = $this->createSession('msp5_s1');
        $user = $this->createUser('msp5_existing');

        $out = $this->check([$this->row('msp5_existing')], [(int) $course->getId()], (int) $session->getId());

        $this->assertSame((int) $user->getId(), (int) $out[0]['create']);
    }

    public function testExistingUserAlreadyInTheSessionGetsItsIdInCreate(): void
    {
        $course = $this->createCourse('msp5_c2');
        $session = $this->createSession('msp5_s2');
        $user = $this->createUser('msp5_insession');
        $this->subscribe($user, (int) $session->getId(), (int) $course->getId());

        $out = $this->check([$this->row('msp5_insession')], [(int) $course->getId()], (int) $session->getId());

        $this->assertSame((int) $user->getId(), (int) $out[0]['create']);
    }

    public function testNewUsernameIsFlaggedForCreation(): void
    {
        $course = $this->createCourse('msp5_c3');
        $session = $this->createSession('msp5_s3');

        $out = $this->check([$this->row('msp5_brandnew')], [(int) $course->getId()], (int) $session->getId());

        $this->assertSame('1', $out[0]['create']);
        $this->assertSame('msp5_brandnew', $out[0]['UserName']);
    }

    public function testAQuoteInTheUsernameDoesNotBreakTheLookup(): void
    {
        $course = $this->createCourse('msp5_c4');
        $session = $this->createSession('msp5_s4');
        $user = $this->createUser("msp5_o'brien");

        $out = $this->check(
            [$this->row("msp5_o'brien"), $this->row("x' OR '1'='1")],
            [(int) $course->getId()],
            (int) $session->getId()
        );

        $this->assertSame((int) $user->getId(), (int) $out[0]['create']);
        $this->assertSame('1', $out[1]['create']);
    }
}
