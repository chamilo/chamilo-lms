<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use ExerciseSignaturePlugin;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Who can see the signature of an attempt: validateSignatureAccess() of the ExerciseSignature plugin.
 */
final class ExerciseSignatureAccessTest extends KernelTestCase
{
    private const OWNER = 970101;
    private const OTHER = 970102;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/ExerciseSignature/index.php');
        $request->setSession($session);
        $request->setLocale('en_US');
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseSignature/lib/ExerciseSignature.php';
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function attempt(array $overrides = []): array
    {
        return array_merge(['exe_id' => 970100, 'exe_user_id' => self::OWNER, 'c_id' => 1, 'status' => ''], $overrides);
    }

    public function testTheOwnerOfAFinishedAttemptWithAnEmptyStatusCanSeeTheSignature(): void
    {
        // The original test player leaves the status of a finished attempt empty.
        $this->assertTrue(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt(['status' => ''])));
        $this->assertTrue(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt()));
        $withoutStatus = $this->attempt();
        unset($withoutStatus['status']);
        $this->assertTrue(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $withoutStatus));
    }

    public function testTheOwnerOfACompletedAttemptCanSeeTheSignature(): void
    {
        $this->assertTrue(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt(['status' => 'completed'])));
    }

    public function testAnUnfinishedAttemptHasNoSignatureToShow(): void
    {
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt(['status' => 'incomplete'])));
    }

    public function testAnotherUserWhoIsNotLoggedInAsAReviewerCannotSeeTheSignature(): void
    {
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OTHER, $this->attempt()));
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OTHER, $this->attempt(['status' => 'completed'])));
    }

    public function testAnAttemptWithoutOwnerOrUserIsRefused(): void
    {
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(0, $this->attempt()));
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt(['exe_user_id' => 0])));
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, $this->attempt(['exe_id' => 0])));
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, []));
        $this->assertFalse(ExerciseSignaturePlugin::validateSignatureAccess(self::OWNER, false));
    }
}
