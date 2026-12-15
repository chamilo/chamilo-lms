<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The "enrolment required" and grace-period rows of user_two_factor_requirement are written once per user and access
 * URL: the first sighting fixes the date, later ones never move it (this was INSERT IGNORE).
 */
final class TwoFactorPolicyRequirementTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

    private TwoFactorPolicy $policy;

    protected function setUp(): void
    {
        self::bootKernel();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('security.2fa_enable', 'true');
        $settings->updateSetting('security.2fa_force_roles', '{"roles":["TEACHER"],"include_inherited_roles":false,"grace_period_days":7}');
        $this->policy = self::getContainer()->get(TwoFactorPolicy::class);
    }

    private function teacher(): User
    {
        $id = $this->rawUser('twofactor', 1);
        $user = $this->entityUser($id);
        $user->addRole('ROLE_TEACHER');

        return $user;
    }

    private function audited(int $userId): int
    {
        return (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM track_e_default WHERE default_event_type = 'user_2fa_enrolment_required' AND default_user_id = ?", [$userId]);
    }

    private function since(int $userId): array
    {
        return $this->conn()->fetchFirstColumn('SELECT required_since FROM user_two_factor_requirement WHERE user_id = ? AND access_url_id = 1', [$userId]);
    }

    public function testRequiredRecordsTheRequirementOnceAndKeepsItsDate(): void
    {
        $user = $this->teacher();
        self::assertSame([], $this->since($user->getId()));

        self::assertTrue($this->policy->required($user));
        $first = $this->since($user->getId());
        self::assertCount(1, $first);
        self::assertSame(1, $this->audited($user->getId()), 'The enrolment requirement is audited when it is created.');

        $this->conn()->executeStatement('UPDATE user_two_factor_requirement SET required_since = 5 WHERE user_id = ?', [$user->getId()]);
        self::assertTrue($this->policy->required($user));
        self::assertSame(['5'], array_map('strval', $this->since($user->getId())), 'A second sighting neither duplicates nor moves the row.');
        self::assertSame(1, $this->audited($user->getId()), 'And is not audited again.');
    }

    public function testGraceDeadlineIsTheFirstSightingPlusTheGracePeriod(): void
    {
        $user = $this->teacher();

        $deadline = $this->policy->graceDeadline($user);
        $since = (int) $this->since($user->getId())[0];
        self::assertSame($since + 7 * 86400, $deadline);

        $this->conn()->executeStatement('UPDATE user_two_factor_requirement SET required_since = 1000 WHERE user_id = ?', [$user->getId()]);
        self::assertSame(1000 + 7 * 86400, $this->policy->graceDeadline($user), 'The stored start of the grace period is not reset.');
        self::assertCount(1, $this->since($user->getId()));
    }
}
