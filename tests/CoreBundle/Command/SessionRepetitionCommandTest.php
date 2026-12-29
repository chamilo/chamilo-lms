<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A repetition that lost the request settings would let learners in without approval or seat limit.
 */
final class SessionRepetitionCommandTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testARepeatedSessionIsRequestedLikeTheOriginal(): void
    {
        self::bootKernel();
        $induction = $this->createSession('repetition induction '.bin2hex(random_bytes(4)));
        $session = $this->createSession('repetition source '.bin2hex(random_bytes(4)));
        $session
            ->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN)
            ->setSeats(7)
            ->setTeachingHours(12)
            ->setCost(15.25)
            ->setSubscriptionTerms('Terms of the source')
            ->setInductionSession($induction)
            ->setAccessStartDate(new DateTime('-10 days'))
            ->setAccessEndDate(new DateTime('+1 day'))
            ->setDaysToNewRepetition(5)
        ;
        $this->getEntityManager()->flush();
        $sourceId = (int) $session->getId();
        $inductionId = (int) $induction->getId();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:session-repetition'));
        $tester->execute(['--base-url' => 'http://localhost']);
        $tester->assertCommandIsSuccessful();

        $this->getEntityManager()->clear();
        $repetition = $this->getEntityManager()->getRepository(Session::class)->findOneBy(['parentId' => $sourceId]);
        self::assertNotNull($repetition);
        self::assertSame(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN, $repetition->getSubscriptionRequestMode());
        self::assertSame(7, $repetition->getSeats());
        self::assertSame(12, $repetition->getTeachingHours());
        self::assertSame(15.25, $repetition->getCost());
        self::assertSame('Terms of the source', $repetition->getSubscriptionTerms());
        self::assertSame($inductionId, $repetition->getInductionSession()?->getId());
    }
}
