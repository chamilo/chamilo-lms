<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\TrackEAccessComplete;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TrackEAccessCompleteTest extends KernelTestCase
{
    use ChamiloTestTrait;

    /**
     * The legacy code inserts the rows with SQL. Doctrine must be able to load them,
     * for example through the collection of the user.
     */
    public function testARowIsLoadedAsAnEntity(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();
        $user = $this->createUser('access_complete');

        $em->getConnection()->insert('track_e_access_complete', [
            'user_id' => $user->getId(),
            'date_reg' => '2026-12-31 10:20:30',
            'tool' => 'learnpath',
            'tool_id' => 1,
            'tool_id_detail' => 0,
            'action' => 'view',
            'action_details' => '',
            'current_id' => 0,
            'ip_user' => '127.0.0.1',
            'user_agent' => '',
            'session_id' => 0,
            'c_id' => 1,
            'ch_sid' => '',
            'login_as' => 0,
            'info' => '',
            'url' => '',
        ]);
        $id = (int) $em->getConnection()->lastInsertId();
        $em->clear();

        $row = $em->find(TrackEAccessComplete::class, $id);

        self::assertInstanceOf(TrackEAccessComplete::class, $row);
        $date = $em->getClassMetadata(TrackEAccessComplete::class)->getFieldValue($row, 'dateReg');
        self::assertInstanceOf(DateTime::class, $date);
        self::assertSame('2026-12-31 10:20:30', $date->format('Y-m-d H:i:s'));
    }
}
