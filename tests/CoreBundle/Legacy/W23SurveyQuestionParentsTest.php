<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use survey_question;

/**
 * survey_question::getParents(): the chain of parent questions that survey/preview.php uses to hide the dependent
 * questions. It used to select c_survey_question.question_id/c_id, which no longer exist (the key is iid).
 */
final class W23SurveyQuestionParentsTest extends KernelTestCase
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
        $request = Request::create('/main/survey/preview.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function question(?int $parentId): int
    {
        $this->conn->insert('c_survey_question', [
            'parent_id' => $parentId,
            'survey_question' => 'w23 q',
            'survey_question_comment' => '',
            'type' => 'yesno',
            'display' => 'vertical',
            'sort' => 1,
            'shared_question_id' => 0,
            'max_value' => 0,
            'survey_group_pri' => 0,
            'survey_group_sec1' => 0,
            'survey_group_sec2' => 0,
            'is_required' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testTheParentsAreListedFromTheNearestToTheRoot(): void
    {
        $root = $this->question(null);
        $mid = $this->question($root);
        $leaf = $this->question($mid);
        $unrelated = $this->question(null);

        $this->assertSame([$mid, $root], survey_question::getParents($leaf));
        $this->assertSame([$root], survey_question::getParents($mid));
        $this->assertSame([], survey_question::getParents($root));
        $this->assertSame([], survey_question::getParents($unrelated));
        $this->assertSame([], survey_question::getParents(987654321));
    }

    public function testACycleInTheParentsDoesNotLoopForever(): void
    {
        $a = $this->question(null);
        $b = $this->question($a);
        $this->conn->update('c_survey_question', ['parent_id' => $b], ['iid' => $a]);
        Container::getEntityManager()->clear();

        $this->assertSame([$b, $a], survey_question::getParents($a));
    }
}
