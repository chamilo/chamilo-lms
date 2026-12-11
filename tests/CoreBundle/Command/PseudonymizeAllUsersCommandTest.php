<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\PseudonymizeAllUsersCommand;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * user:pseudonymize-all must wipe the personal data of every account of a validation copy, but never of the
 * administrators (the people who run the copy) nor of the technical anonymous/fallback accounts, and it must be
 * safe to re-run. Everything runs inside the DAMA transaction, nothing is committed.
 */
final class PseudonymizeAllUsersCommandTest extends KernelTestCase
{
    use ChamiloTestTrait;

    /**
     * @var array<string, int>
     */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->ids['learner'] = (int) $this->createUser('anon_learner', '', '', 'ROLE_STUDENT')->getId();
        $this->ids['teacher'] = (int) $this->createUser('anon_teacher', '', '', 'ROLE_TEACHER')->getId();
        $this->ids['session_manager'] = (int) $this->createUser('anon_sessmgr', '', '', 'ROLE_SESSION_MANAGER')->getId();
        $this->ids['admin2'] = (int) $this->createUser('anon_admin', '', '', 'ROLE_ADMIN')->getId();
        $this->ids['global_admin'] = (int) $this->createUser('anon_gadmin', '', '', 'ROLE_GLOBAL_ADMIN')->getId();

        // A user pseudonymized earlier by the helper itself: it has to be skipped, not pseudonymized a second time.
        $this->ids['already'] = (int) $this->createUser('anon_already', '', '', 'ROLE_STUDENT')->getId();
        $this->conn()->executeStatement(
            'UPDATE user SET username = ?, username_canonical = ?, email = ?, email_canonical = ? WHERE id = ?',
            [
                'anon6761a2b3c4d5e1.12345678',
                'anon6761a2b3c4d5e1.12345678',
                'anon6761a2b3c4d5e1.12345678@example.com',
                'anon6761a2b3c4d5e1.12345678@example.com',
                $this->ids['already'],
            ]
        );
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(array $options, bool $interactive = false): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize-all'));
        $tester->execute($options, ['interactive' => $interactive]);

        return $tester;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return $this->conn()->fetchAssociative('SELECT username, email, firstname, lastname FROM user WHERE id = ?', [$id]);
    }

    private function assertPseudonymized(int $id): void
    {
        $row = $this->row($id);
        $this->assertMatchesRegularExpression('/^anon[0-9a-f]{13}[0-9]\.[0-9]{8}$/', $row['username']);
        $this->assertSame($row['username'].'@example.com', $row['email']);
        $this->assertSame($row['username'], $row['firstname']);
    }

    private function assertUntouched(int $id, string $username): void
    {
        $row = $this->row($id);
        $this->assertSame($username, $row['username']);
        $this->assertStringNotContainsString('anon0', $row['firstname'] ?? '');
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('skipReasonProvider')]
    public function testSkipReason(array $row, ?string $expected): void
    {
        $this->assertSame($expected, PseudonymizeAllUsersCommand::getSkipReason($row));
    }

    /**
     * @return array<string, array{array<string, mixed>, ?string}>
     */
    public static function skipReasonProvider(): array
    {
        $row = static fn (string $roles, int $status = 5, string $username = 'jdoe', string $email = 'j@x.org'): array => [
            'id' => 10, 'username' => $username, 'email' => $email, 'status' => $status, 'roles' => $roles,
        ];

        return [
            'learner' => [$row('["ROLE_STUDENT"]'), null],
            'teacher' => [$row('["ROLE_TEACHER"]', 1), null],
            'session manager is not a platform admin' => [$row('["ROLE_SESSION_MANAGER"]', 3), null],
            'user without role' => [$row('[]'), null],
            'admin' => [$row('["ROLE_ADMIN"]', 1), PseudonymizeAllUsersCommand::SKIP_ADMIN],
            'global admin' => [$row('["ROLE_GLOBAL_ADMIN"]', 1), PseudonymizeAllUsersCommand::SKIP_ADMIN],
            'admin among other roles' => [$row('["ROLE_TEACHER","ROLE_ADMIN"]', 1), PseudonymizeAllUsersCommand::SKIP_ADMIN],
            'anonymous user' => [$row('[]', 6, 'anon'), PseudonymizeAllUsersCommand::SKIP_TECHNICAL],
            'fallback user' => [$row('[]', 99, 'fallback_user'), PseudonymizeAllUsersCommand::SKIP_TECHNICAL],
            'ROLE_ANONYMOUS' => [$row('["ROLE_ANONYMOUS"]', 5), PseudonymizeAllUsersCommand::SKIP_TECHNICAL],
            'already pseudonymized' => [
                $row('["ROLE_STUDENT"]', 5, 'anon6761a2b3c4d5e1.12345678', 'anon6761a2b3c4d5e1.12345678@example.com'),
                PseudonymizeAllUsersCommand::SKIP_ALREADY_PSEUDONYMIZED,
            ],
            'looks like the pattern but the email differs' => [
                $row('["ROLE_STUDENT"]', 5, 'anon6761a2b3c4d5e1.12345678', 'real@person.org'),
                null,
            ],
            'a real username starting with anon' => [$row('["ROLE_STUDENT"]', 5, 'anonymous_fan'), null],
        ];
    }

    public function testDryRunChangesNothingAndReportsTheCounts(): void
    {
        $before = $this->conn()->fetchAllAssociative('SELECT id, username, email FROM user ORDER BY id');
        $events = (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM track_e_default WHERE default_event_type = 'user_anonymized'");

        $tester = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Dry-run', $tester->getDisplay());
        $this->assertStringContainsString('Users to pseudonymize: 3', $tester->getDisplay());
        $this->assertStringContainsString('Skipped, platform administrators: 3', $tester->getDisplay());
        $this->assertStringContainsString('Skipped, technical accounts (anonymous and fallback users): 2', $tester->getDisplay());
        $this->assertStringContainsString('Skipped, already pseudonymized: 1', $tester->getDisplay());
        $this->assertSame($before, $this->conn()->fetchAllAssociative('SELECT id, username, email FROM user ORDER BY id'));
        $this->assertSame($events, (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM track_e_default WHERE default_event_type = 'user_anonymized'"));
    }

    public function testRefusesToRunNonInteractivelyWithoutForce(): void
    {
        $tester = $this->runCommand([]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--force', $tester->getDisplay());
        $this->assertUntouched($this->ids['learner'], 'anon_learner');
    }

    public function testDecliningTheConfirmationChangesNothing(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize-all'));
        $tester->setInputs(['no']);
        $tester->execute([], ['interactive' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertUntouched($this->ids['learner'], 'anon_learner');
    }

    public function testPseudonymizesEveryoneButAdminsAndTechnicalAccountsAndIsIdempotent(): void
    {
        $admin = $this->row(1);
        $technical = $this->conn()->fetchAllAssociative('SELECT id, username, email, firstname FROM user WHERE id IN (2, 3) ORDER BY id');
        $already = $this->row($this->ids['already']);

        // A small batch size forces several batches.
        $tester = $this->runCommand(['--force' => true, '--batch-size' => '2']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Pseudonymized: 3', $tester->getDisplay());
        $this->assertStringContainsString('Errors: 0', $tester->getDisplay());

        foreach (['learner', 'teacher', 'session_manager'] as $key) {
            $this->assertPseudonymized($this->ids[$key]);
            // The new pseudonyms must never be shown.
            $this->assertStringNotContainsString($this->row($this->ids[$key])['username'], $tester->getDisplay());
        }
        $this->assertSame($admin, $this->row(1));
        $this->assertUntouched($this->ids['admin2'], 'anon_admin');
        $this->assertUntouched($this->ids['global_admin'], 'anon_gadmin');
        $this->assertSame($technical, $this->conn()->fetchAllAssociative('SELECT id, username, email, firstname FROM user WHERE id IN (2, 3) ORDER BY id'));
        $this->assertSame($already, $this->row($this->ids['already']));
        $this->assertSame(
            3,
            (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM track_e_default WHERE default_event_type = 'user_anonymized' AND default_value IN (?, ?, ?)", [
                serialize($this->ids['learner']), serialize($this->ids['teacher']), serialize($this->ids['session_manager']),
            ])
        );

        // Second run: nothing left to do, nothing changes.
        $snapshot = $this->conn()->fetchAllAssociative('SELECT id, username, email FROM user ORDER BY id');
        $second = $this->runCommand(['--force' => true]);
        $this->assertSame(Command::SUCCESS, $second->getStatusCode());
        $this->assertStringContainsString('Nothing to pseudonymize', $second->getDisplay());
        $this->assertSame($snapshot, $this->conn()->fetchAllAssociative('SELECT id, username, email FROM user ORDER BY id'));
    }

    public function testKeepIpLeavesTheIpAddressesOfTheTrackingTables(): void
    {
        $learner = $this->ids['learner'];
        $teacher = $this->ids['teacher'];
        foreach ([$learner, $teacher] as $id) {
            $this->conn()->executeStatement(
                "INSERT INTO track_e_login (login_user_id, login_date, user_ip) VALUES (?, '2026-01-01 10:00:00', '203.0.113.7')",
                [$id]
            );
        }

        $this->runCommand(['--force' => true, '--keep-ip' => true]);
        $this->assertSame(
            ['203.0.113.7', '203.0.113.7'],
            $this->conn()->fetchFirstColumn('SELECT user_ip FROM track_e_login WHERE login_user_id IN (?, ?) ORDER BY login_user_id', [$learner, $teacher])
        );
    }

    public function testIpAddressesAreWipedByDefault(): void
    {
        $id = $this->ids['learner'];
        $this->conn()->executeStatement(
            "INSERT INTO track_e_login (login_user_id, login_date, user_ip) VALUES (?, '2026-01-01 10:00:00', '203.0.113.7')",
            [$id]
        );

        $this->runCommand(['--force' => true]);

        $this->assertSame('127.0.0.1', $this->conn()->fetchOne('SELECT user_ip FROM track_e_login WHERE login_user_id = ?', [$id]));
    }

    public function testInvalidBatchSizeIsRejected(): void
    {
        $tester = $this->runCommand(['--force' => true, '--batch-size' => '0']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertUntouched($this->ids['learner'], 'anon_learner');
    }
}
