<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * user:pseudonymize pseudonymizes exactly one account, found by username or by ID, and never reveals the pseudonym.
 * Everything runs inside the DAMA transaction, nothing is committed.
 */
final class PseudonymizeUserCommandTest extends KernelTestCase
{
    use ChamiloTestTrait;

    /**
     * @var array<string, int>
     */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->ids['learner'] = (int) $this->createUser('pseudo_learner', '', '', 'ROLE_STUDENT')->getId();
        $this->ids['other'] = (int) $this->createUser('pseudo_other', '', '', 'ROLE_STUDENT')->getId();
        $this->ids['admin'] = (int) $this->createUser('pseudo_admin', '', '', 'ROLE_ADMIN')->getId();

        $this->ids['already'] = (int) $this->createUser('pseudo_already', '', '', 'ROLE_STUDENT')->getId();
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
     * @param array<string, mixed> $input
     */
    private function runCommand(array $input, bool $interactive = false): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize'));
        $tester->execute($input, ['interactive' => $interactive, 'verbosity' => OutputInterface::VERBOSITY_DEBUG]);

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
    }

    private function assertUntouched(int $id, string $username): void
    {
        $this->assertSame($username, $this->row($id)['username']);
    }

    public function testPseudonymizesByUsernameAndNeverShowsThePseudonym(): void
    {
        $tester = $this->runCommand(['identifier' => 'pseudo_learner', '--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString(\sprintf('User #%d pseudonymized.', $this->ids['learner']), $tester->getDisplay());
        $this->assertPseudonymized($this->ids['learner']);
        $this->assertUntouched($this->ids['other'], 'pseudo_other');

        $row = $this->row($this->ids['learner']);
        $display = $tester->getDisplay();
        $this->assertStringNotContainsString($row['username'], $display);
        $this->assertStringNotContainsString($row['email'], $display);
        $this->assertStringNotContainsString('anon', $display);
        // The original identity is not echoed either.
        $this->assertStringNotContainsString('pseudo_learner', $display);
    }

    public function testPseudonymizesById(): void
    {
        $tester = $this->runCommand(['identifier' => (string) $this->ids['other'], '--by-id' => true, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertPseudonymized($this->ids['other']);
        $this->assertUntouched($this->ids['learner'], 'pseudo_learner');
    }

    public function testWithoutByIdANumericArgumentIsAUsername(): void
    {
        $tester = $this->runCommand(['identifier' => (string) $this->ids['learner'], '--force' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertUntouched($this->ids['learner'], 'pseudo_learner');
    }

    public function testInvalidIdIsRejected(): void
    {
        $tester = $this->runCommand(['identifier' => 'pseudo_learner', '--by-id' => true, '--force' => true]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertUntouched($this->ids['learner'], 'pseudo_learner');
    }

    public function testUnknownUserFails(): void
    {
        $tester = $this->runCommand(['identifier' => 'nobody_has_this_username', '--force' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('No user found', $tester->getDisplay());

        $tester = $this->runCommand(['identifier' => '999999999', '--by-id' => true, '--force' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    public function testTechnicalAccountsAreRefused(): void
    {
        foreach ([2, 3] as $id) {
            $before = $this->row($id);
            $tester = $this->runCommand(['identifier' => (string) $id, '--by-id' => true, '--force' => true]);

            $this->assertSame(Command::FAILURE, $tester->getStatusCode());
            $this->assertStringContainsString('technical account', $tester->getDisplay());
            $this->assertSame($before, $this->row($id));
        }
    }

    public function testAlreadyPseudonymizedIsRefused(): void
    {
        $before = $this->row($this->ids['already']);
        $tester = $this->runCommand(['identifier' => (string) $this->ids['already'], '--by-id' => true, '--force' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('already pseudonymized', $tester->getDisplay());
        $this->assertSame($before, $this->row($this->ids['already']));
    }

    public function testRefusesToRunNonInteractivelyWithoutForce(): void
    {
        $tester = $this->runCommand(['identifier' => 'pseudo_learner']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--force', $tester->getDisplay());
        $this->assertUntouched($this->ids['learner'], 'pseudo_learner');
    }

    public function testDecliningTheConfirmationChangesNothing(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize'));
        $tester->setInputs(['no']);
        $tester->execute(['identifier' => 'pseudo_learner'], ['interactive' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertUntouched($this->ids['learner'], 'pseudo_learner');
    }

    public function testConfirmingInteractivelyPseudonymizes(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize'));
        $tester->setInputs(['yes']);
        $tester->execute(['identifier' => 'pseudo_learner'], ['interactive' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertPseudonymized($this->ids['learner']);
    }

    public function testAdministratorIsAllowedWithAnExplicitWarning(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('user:pseudonymize'));
        $tester->setInputs(['yes']);
        $tester->execute(['identifier' => 'pseudo_admin'], ['interactive' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('platform administrator', $tester->getDisplay());
        $this->assertPseudonymized($this->ids['admin']);
    }

    public function testAdministratorWarningIsAlsoShownWithForce(): void
    {
        $tester = $this->runCommand(['identifier' => 'pseudo_admin', '--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('platform administrator', $tester->getDisplay());
    }

    public function testKeepIpLeavesTheIpAddressesAndDefaultWipesThem(): void
    {
        foreach (['learner', 'other'] as $key) {
            $this->conn()->executeStatement(
                "INSERT INTO track_e_login (login_user_id, login_date, user_ip) VALUES (?, '2026-01-01 10:00:00', '203.0.113.7')",
                [$this->ids[$key]]
            );
        }

        $this->runCommand(['identifier' => 'pseudo_learner', '--force' => true, '--keep-ip' => true]);
        $this->runCommand(['identifier' => 'pseudo_other', '--force' => true]);

        $this->assertSame('203.0.113.7', $this->conn()->fetchOne('SELECT user_ip FROM track_e_login WHERE login_user_id = ?', [$this->ids['learner']]));
        $this->assertSame('127.0.0.1', $this->conn()->fetchOne('SELECT user_ip FROM track_e_login WHERE login_user_id = ?', [$this->ids['other']]));
    }
}
