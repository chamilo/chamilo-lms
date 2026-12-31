<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserMergeHelper;
use Chamilo\CoreBundle\Helpers\UserMergeRefusedException;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A merge soft-deletes the source and never transfers its roles: it must be refused when the source holds
 * rights the target lacks, or when the actor may not merge accounts.
 */
final class UserMergeHelperHardeningTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testATeacherOrAnAdministratorIsNotMergedIntoAStudent(): void
    {
        $student = $this->createUser('merge_keep');
        $teacher = $this->createUser('merge_teacher', '', '', 'ROLE_TEACHER');
        $admin = $this->createUser('merge_admin', '', '', 'ROLE_ADMIN');
        $helper = $this->helper();

        $this->assertFalse($helper->mergeUsers((int) $student->getId(), (int) $teacher->getId()));
        $this->assertFalse($helper->mergeUsers((int) $student->getId(), (int) $admin->getId()));
    }

    public function testOnlyAnAdministratorMayMergeAndNotTheirOwnAccount(): void
    {
        $keep = $this->createUser('merge_keep2', '', '', 'ROLE_ADMIN');
        $merge = $this->createUser('merge_src2');
        $sessionAdmin = $this->createUser('merge_sess', '', '', 'ROLE_SESSION_MANAGER');
        $admin = $this->createUser('merge_actor', '', '', 'ROLE_ADMIN');
        $helper = $this->helper();

        $this->assertFalse($helper->mergeUsers((int) $keep->getId(), (int) $merge->getId(), null, false, $sessionAdmin));
        $this->assertFalse($helper->mergeUsers((int) $keep->getId(), (int) $admin->getId(), null, false, $admin));
    }

    public function testARefusedBatchExplainsWhy(): void
    {
        $student = $this->createUser('merge_keep3');
        $teacher = $this->createUser('merge_teacher3', '', '', 'ROLE_TEACHER');

        $this->expectException(UserMergeRefusedException::class);
        $this->helper()->mergeUsersBatch((int) $student->getId(), [(int) $teacher->getId()]);
    }

    private function helper(): UserMergeHelper
    {
        return self::getContainer()->get(UserMergeHelper::class);
    }
}
