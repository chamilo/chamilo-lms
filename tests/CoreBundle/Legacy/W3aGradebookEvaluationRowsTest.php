<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GradebookUtils::getEvaluationRowsOfCategory(): the evaluations listed (and weighted) by gradebook_edit_all.php.
 */
final class W3aGradebookEvaluationRowsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/gradebook_edit_all.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
    }

    private function category(int $courseId): int
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_category (c_id, title, weight, visible, locked, generate_certificates, is_requirement, calculation_mode) VALUES (?, 'w3a cat', 1, 1, 0, 0, 0, 'weighted')",
            [$courseId]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function evaluation(int $courseId, int $categoryId, string $title, float $weight): int
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_evaluation (title, c_id, category_id, created_at, weight, max, visible, type, locked) VALUES (?, ?, ?, '2020-01-01 00:00:00', ?, 10, 1, 'evaluation', 0)",
            [$title, $courseId, $categoryId, $weight]
        );

        return (int) $this->conn->lastInsertId();
    }

    public function testOnlyTheEvaluationsOfTheCategoryAreListedInTitleOrder(): void
    {
        $courseId = (int) $this->createCourse('w3a_gb_eval')->getId();
        $cat = $this->category($courseId);
        $other = $this->category($courseId);
        $zulu = $this->evaluation($courseId, $cat, 'zulu', 30);
        $alpha = $this->evaluation($courseId, $cat, 'alpha', 20);
        $this->evaluation($courseId, $other, 'foreign', 50);

        $rows = GradebookUtils::getEvaluationRowsOfCategory($cat);

        $this->assertSame([$alpha, $zulu], array_map('intval', array_column($rows, 'id')));
        $this->assertSame(['alpha', 'zulu'], array_column($rows, 'title'));
        $this->assertEquals([20, 30], array_column($rows, 'weight'));
        $this->assertSame([], GradebookUtils::getEvaluationRowsOfCategory($cat + 99999));
    }
}
