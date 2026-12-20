<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use Security;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * gradebook_edit_all.php writes the weights of a category from a hand-built form. A legacy page has no route for
 * CsrfProtectionListener, so the form carries the session token and GradebookUtils::saveSubmittedWeights() writes
 * nothing without it. Only the links and evaluations of the category of the page are ever written.
 */
final class GradebookSaveSubmittedWeightsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private array $savedPost = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => 1]);
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/gradebook_edit_all.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->savedPost = $_POST;
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = $this->savedPost;
        parent::tearDown();
    }

    public function testNothingIsWrittenWithoutTheTokenOrWithAWrongOne(): void
    {
        $f = $this->fixture();
        $post = ['submitted' => '1', 'link' => [$f['link'] => '9'], 'evaluation' => [$f['eval'] => '8']];

        $_POST = $post;
        $this->assertFalse(GradebookUtils::saveSubmittedWeights($f['cat'], $post), 'no token');

        Security::get_token();
        $_POST = $post + ['sec_token' => 'not-the-token'];
        $this->assertFalse(GradebookUtils::saveSubmittedWeights($f['cat'], $_POST), 'wrong token');

        $this->assertSame(2.0, $this->weight('gradebook_link', $f['link']));
        $this->assertSame(3.0, $this->weight('gradebook_evaluation', $f['eval']));
    }

    public function testWithTheTokenTheWeightsOfTheCategoryAreWrittenAndOnlyThose(): void
    {
        $f = $this->fixture();
        $token = Security::get_token();
        $_POST = [
            'sec_token' => $token,
            'submitted' => '1',
            'link' => [$f['link'] => ' 9,5 ', $f['foreignLink'] => '77'],
            'evaluation' => [$f['eval'] => '8', $f['foreignEval'] => '66'],
        ];

        $this->assertTrue(GradebookUtils::saveSubmittedWeights($f['cat'], $_POST));

        $this->assertSame(9.5, $this->weight('gradebook_link', $f['link']));
        $this->assertSame(8.0, $this->weight('gradebook_evaluation', $f['eval']));
        $this->assertSame(2.0, $this->weight('gradebook_link', $f['foreignLink']), 'a link of another category is not written');
        $this->assertSame(3.0, $this->weight('gradebook_evaluation', $f['foreignEval']), 'an evaluation of another category is not written');
    }

    public function testAnItemMissingFromThePostKeepsItsWeightAndAMalformedPostWritesNothing(): void
    {
        $f = $this->fixture();
        $_POST = ['sec_token' => Security::get_token(), 'link' => 'x', 'evaluation' => [$f['eval'] => ['a']]];

        $this->assertTrue(GradebookUtils::saveSubmittedWeights($f['cat'], $_POST));

        $this->assertSame(2.0, $this->weight('gradebook_link', $f['link']));
        $this->assertSame(3.0, $this->weight('gradebook_evaluation', $f['eval']));
    }

    public function testThePageChecksTheTokenThroughTheMethodAndRendersIt(): void
    {
        $page = (string) file_get_contents(__DIR__.'/../../../public/main/gradebook/gradebook_edit_all.php');

        $this->assertMatchesRegularExpression(
            '/if \(!GradebookUtils::saveSubmittedWeights\(\$my_selectcat, \$_POST\)\) \{\s+api_not_allowed\(true\);/',
            $page,
            'a refused save ends the request'
        );
        $this->assertStringNotContainsString('updateLinkWeight($row', $page, 'the weights are not written while rendering');
        $this->assertStringContainsString('name="sec_token"', $page, 'the hand-built form carries the token');
        $this->assertStringContainsString('$form->protect();', $page, 'the automatic weight form is protected');
        $this->assertLessThan(
            (int) strpos($page, "\$output = '';"),
            (int) strpos($page, 'saveSubmittedWeights('),
            'the save runs before the rows are rendered'
        );
    }

    /**
     * @return array{cat: int, link: int, eval: int, foreignLink: int, foreignEval: int}
     */
    private function fixture(): array
    {
        $courseId = (int) $this->createCourse('gb_weights_'.uniqid())->getId();
        $cat = $this->category($courseId);
        $other = $this->category($courseId);
        $course = $this->getEntityManager()->find(Course::class, $courseId);
        $teacher = $this->createUser('gbweights'.uniqid());

        return [
            'cat' => $cat,
            'link' => $this->link($course, $teacher, $cat),
            'eval' => $this->evaluation($courseId, $cat),
            'foreignLink' => $this->link($course, $teacher, $other),
            'foreignEval' => $this->evaluation($courseId, $other),
        ];
    }

    private function category(int $courseId): int
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_category (c_id, title, weight, visible, locked, generate_certificates, is_requirement, calculation_mode) VALUES (?, 'gb weights cat', 1, 1, 0, 0, 0, 'weighted_average')",
            [$courseId]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function evaluation(int $courseId, int $categoryId): int
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_evaluation (title, c_id, category_id, created_at, weight, max, visible, type, locked) VALUES ('gb eval', ?, ?, '2020-01-01 00:00:00', 3, 10, 1, 'evaluation', 0)",
            [$courseId, $categoryId]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function link(Course $course, User $teacher, int $categoryId): int
    {
        $em = $this->getEntityManager();
        $work = (new CStudentPublication())
            ->setTitle('gb weights work')
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setActive(1)
            ->addCourseLink($course, null)
        ;
        $em->persist($work);
        $em->flush();

        $this->conn->executeStatement(
            "INSERT INTO gradebook_link (ref_id, c_id, category_id, type, created_at, weight, visible, locked) VALUES (?, ?, ?, ?, '2020-01-01 00:00:00', 2, 1, 0)",
            [$work->getResourceNode()->getId(), $course->getId(), $categoryId, LINK_STUDENTPUBLICATION]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function weight(string $table, int $id): float
    {
        return (float) $this->conn->fetchOne('SELECT weight FROM '.$table.' WHERE id = ?', [$id]);
    }
}
