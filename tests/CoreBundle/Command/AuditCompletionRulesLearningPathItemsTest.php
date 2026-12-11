<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\AuditCompletionRulesCommand;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\GenericRowInsertTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The audit counts, per exercise of a course, the quiz items of its learning paths that point at it (path made of
 * digits, spaces around it ignored, leading zeros allowed) and how many mention "midterm"/"mid term" or "final".
 * Raw rows in made-up ids; the parents of the foreign keys do not matter here.
 */
final class AuditCompletionRulesLearningPathItemsTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use GenericRowInsertTrait;
    use RawReportingFixturesTrait;

    private const COURSE = 777001;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function link(int $node, int $course = self::COURSE, array $over = []): void
    {
        $this->insert('resource_link', $over + ['resource_node_id' => $node, 'c_id' => $course, 'visibility' => 2, 'display_order' => 3]);
    }

    private function quiz(int $node, string $title): int
    {
        $this->insert('c_quiz', ['resource_node_id' => $node, 'title' => $title, 'page_result_configuration' => '[]']);
        $id = (int) $this->conn()->lastInsertId();
        $this->link($node);

        return $id;
    }

    private function learningPath(int $node, string $title, int $course = self::COURSE, array $linkOver = []): int
    {
        $this->insert('c_lp', ['resource_node_id' => $node, 'title' => $title]);
        $id = (int) $this->conn()->lastInsertId();
        $this->link($node, $course, $linkOver);

        return $id;
    }

    private function item(int $lp, string $path, string $title, string $type = 'quiz'): void
    {
        $this->insert('c_lp_item', ['lp_id' => $lp, 'item_type' => $type, 'path' => $path, 'title' => $title]);
    }

    public function testQuizItemsAreCountedPerExerciseWithTheirTitleMatches(): void
    {
        $quiz = $this->quiz(770001, 'Exam');
        $other = $this->quiz(770002, 'Other');
        $plain = $this->learningPath(770011, 'Module 1');
        $final = $this->learningPath(770012, 'FINAL assessment');
        $this->item($plain, (string) $quiz, 'Quiz');
        $this->item($plain, '  '.$quiz.' ', 'Mid Term check');          // spaces around the path are ignored
        $this->item($plain, '000'.$quiz, 'Midterm');                      // leading zeros: same number
        $this->item($plain, $quiz.'a', 'Midterm');                        // not digits only: ignored
        $this->item($plain, (string) $quiz, 'Quiz', 'document');          // not a quiz item: ignored
        $this->item($final, (string) $quiz, 'Anything');                  // the learning path title mentions final
        $this->item($final, (string) $other, 'Last FINAL');               // another exercise
        $hidden = $this->learningPath(770013, 'Hidden midterm', self::COURSE, ['deleted_at' => '2021-01-01 00:00:00']);
        $this->item($hidden, (string) $quiz, 'x');                        // deleted link: ignored
        $elsewhere = $this->learningPath(770014, 'Elsewhere', 777002);
        $this->item($elsewhere, (string) $quiz, 'x');                     // other course: ignored

        $rows = (new ReflectionMethod(AuditCompletionRulesCommand::class, 'findCourseExerciseCandidates'))
            ->invoke(new AuditCompletionRulesCommand($this->conn()), self::COURSE)
        ;
        $byId = array_column($rows, null, 'exercise_id');

        $this->assertSame([$quiz, $other], array_keys($byId));
        $this->assertSame([4, 2, 1], [$byId[$quiz]['learning_path_items'], $byId[$quiz]['midterm_lp_matches'], $byId[$quiz]['final_lp_matches']]);
        $this->assertSame([1, 0, 1], [$byId[$other]['learning_path_items'], $byId[$other]['midterm_lp_matches'], $byId[$other]['final_lp_matches']]);
        $this->assertSame('Exam', $byId[$quiz]['title']);
    }
}
