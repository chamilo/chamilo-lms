<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\LdapSyncUsersCommand;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Ldap\Adapter\AdapterInterface;
use Symfony\Component\Ldap\Ldap;

/**
 * Users disabled for more than three years (last "user_disable" event older than that) are anonymized by the LDAP
 * sync; only still inactive ones and only once. Test mode lists them without anonymizing.
 */
final class LdapSyncLongDisabledUsersTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

    private function disable(int $userId, string $modifier): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO track_e_default (default_user_id, c_id, default_date, default_event_type, default_value_type, default_value, session_id) VALUES (1, 0, ?, 'user_disable', 'user_id', ?, 0)",
            [(new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($modifier)->format('Y-m-d H:i:s'), (string) $userId]
        );
    }

    /**
     * @return list<string> the ids reported by the test mode
     */
    private function wouldAnonymize(): array
    {
        $c = self::getContainer();
        $command = new LdapSyncUsersCommand(
            $c->get(AuthenticationConfigHelper::class),
            new Ldap($this->createStub(AdapterInterface::class)),
            $c->get(UserRepository::class),
            $this->getEntityManager(),
            $c->get(AccessUrlRepository::class),
            $c->get(UserAnonymizationHelper::class),
            $c->get(ExtraFieldRepository::class),
            $c->get(ExtraFieldValuesRepository::class),
        );
        $output = new BufferedOutput();
        (new ReflectionMethod($command, 'anonymizeLongDisabledUsers'))->invoke($command, new SymfonyStyle(new ArrayInput([]), $output), true);
        preg_match_all('/Would anonymize user ID: (\d+)/', $output->fetch(), $matches);

        return $matches[1];
    }

    public function testOnlyUsersDisabledForMoreThanThreeYearsAreListed(): void
    {
        self::bootKernel();
        $old = $this->rawUser('disabledold', 5, 0);
        $recent = $this->rawUser('disabledrecent', 5, 0);
        $reenabled = $this->rawUser('reenabled', 5, 1);
        $reDisabled = $this->rawUser('redisabled', 5, 0);
        $this->disable($old, '-3 years -1 day');
        $this->disable($recent, '-3 years +1 day');
        $this->disable($reenabled, '-5 years');
        $this->disable($reDisabled, '-5 years');
        $this->disable($reDisabled, '-1 month'); // the latest disabling counts

        $listed = $this->wouldAnonymize();

        $this->assertContains((string) $old, $listed);
        $this->assertNotContains((string) $recent, $listed, 'Disabled for less than three years.');
        $this->assertNotContains((string) $reenabled, $listed, 'Active again.');
        $this->assertNotContains((string) $reDisabled, $listed, 'Its latest disabling is recent.');
    }

    public function testAlreadyAnonymizedUsersAreSkipped(): void
    {
        self::bootKernel();
        $user = $this->rawUser('anonymized', 5, 0);
        $this->disable($user, '-4 years');
        $this->conn()->executeStatement(
            "INSERT INTO track_e_default (default_user_id, c_id, default_date, default_event_type, default_value_type, default_value, session_id) VALUES (1, 0, NOW(), 'user_anonymized', 'user_id', ?, 0)",
            [(string) $user]
        );

        $this->assertNotContains((string) $user, $this->wouldAnonymize());
    }
}
