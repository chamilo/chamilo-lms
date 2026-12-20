<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use MultipleAnswerTrueFalseDegreeCertainty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * MultipleAnswerTrueFalseDegreeCertainty::getPercentagePosition(): the position of the certainty option picked by the
 * student, used to compute the score of the question. It selected c_quiz_question_option.id and c_id, which do not
 * exist any more (the key is iid), so the position was never found.
 */
final class W23DegreeCertaintyPercentagePositionTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/exercise/exercise_show.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function option(int $position): int
    {
        $this->conn->insert('c_quiz_question_option', ['title' => 'w23 option', 'position' => $position]);

        return (int) $this->conn->lastInsertId();
    }

    public function testThePositionOfTheGivenOptionIsReturned(): void
    {
        $first = $this->option(3);
        $second = $this->option(5);

        $this->assertSame(3, (int) MultipleAnswerTrueFalseDegreeCertainty::getPercentagePosition($first));
        $this->assertSame(5, (int) MultipleAnswerTrueFalseDegreeCertainty::getPercentagePosition((string) $second));
    }

    public function testAnUnknownOptionHasPositionZero(): void
    {
        $this->assertSame(0, MultipleAnswerTrueFalseDegreeCertainty::getPercentagePosition(987654321));
    }
}
