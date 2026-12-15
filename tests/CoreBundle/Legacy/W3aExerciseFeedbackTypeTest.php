<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Exercise;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Exercise::getFeedbackTypeById(): the feedback type question_create.php reads to refuse a question type that does
 * not fit the test.
 */
final class W3aExerciseFeedbackTypeTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/question_create.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function quiz(int $feedbackType): int
    {
        $this->conn->insert('c_quiz', [
            'title' => 'w3a quiz', 'type' => 1, 'random' => 0, 'random_answers' => 0, 'results_disabled' => 0,
            'max_attempt' => 0, 'feedback_type' => $feedbackType, 'expired_time' => 0, 'propagate_neg' => 0,
            'review_answers' => 0, 'random_by_category' => 0, 'display_category_name' => 0, 'prevent_backwards' => 0,
            'hide_question_number' => 0, 'hide_question_title' => 0, 'show_question_max_score' => 0,
            'show_previous_button' => 0, 'hide_attempts_table' => 0, 'allow_question_feedback_reports' => 0,
            'page_result_configuration' => '[]', 'display_chart_degree_certainty' => 0,
            'send_email_chart_degree_certainty' => 0, 'not_display_balance_percentage_categorie_question' => 0,
            'display_chart_degree_certainty_category' => 0, 'gather_questions_categories' => 0, 'hide_question_type' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testTheFeedbackTypeOfTheGivenTestIsReturned(): void
    {
        $immediate = $this->quiz(1);
        $adaptative = $this->quiz(3);

        $this->assertEquals(1, Exercise::getFeedbackTypeById($immediate));
        $this->assertEquals(3, Exercise::getFeedbackTypeById($adaptative));
    }

    public function testAnUnknownTestGivesNull(): void
    {
        $this->quiz(1);

        $this->assertNull(Exercise::getFeedbackTypeById(987654321));
    }

    public function testTheZeroFeedbackTypeIsNotNull(): void
    {
        $id = $this->quiz(0);

        $this->assertEquals(0, Exercise::getFeedbackTypeById($id));
        $this->assertNotNull(Exercise::getFeedbackTypeById($id));
    }
}
