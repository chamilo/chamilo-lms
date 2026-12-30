<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SkillGradebookAdministration as Administration;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SkillGradebookAdministrationTest extends TestCase
{
    public function testCertificateEligibilityMatchesLegacyAdministration(): void
    {
        self::assertTrue(Administration::hasCertificate(75, 12));
        self::assertFalse(Administration::hasCertificate(0, 12));
        self::assertFalse(Administration::hasCertificate(null, 12));
        self::assertFalse(Administration::hasCertificate(75, null));
        self::assertFalse(Administration::hasCertificate(75, 0));
    }

    public function testRemovingAndAddingLinksDoesNotTouchProtectedOrUnchangedRows(): void
    {
        // 99 is a historical link outside the actor's management scope; 12 has duplicate historical rows.
        self::assertSame(['add' => [15], 'remove' => [12]], Administration::plan([11, 15, 15], [11, 12, 15], [11, 12, 12, 99]));
        self::assertSame(['add' => [], 'remove' => []], Administration::plan([11, 12], [11, 12, 15], [11, 12, 12, 99]));
        self::assertSame(['add' => [], 'remove' => [11, 12]], Administration::plan([], [11, 12, 15], [11, 12, 99]));
        self::assertSame(['add' => [], 'remove' => []], Administration::plan([], [], [99]));
    }

    public function testTamperedSelectionCannotModifyAnOutOfScopeSkill(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Administration::plan([99], [11, 12], [11, 99]);
    }
}
