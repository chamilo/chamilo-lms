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
 * GradebookUtils::getCategoryDependencyData(): what the category edit form of admin/gradebook_list.php pre-fills
 * (the courses a gradebook depends on, as a serialized list, and the validation thresholds).
 */
final class W3aGradebookCategoryDependencyDataTest extends KernelTestCase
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
        $request = Request::create('/main/admin/gradebook_list.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
    }

    private function category(string $title, ?string $depends, ?int $minimum, ?int $gradebooks): int
    {
        $course = $this->createCourse('w3a_gb_'.uniqid());
        $this->conn->executeStatement(
            'INSERT INTO gradebook_category (c_id, title, weight, visible, locked, generate_certificates, depends, minimum_to_validate, gradebooks_to_validate_in_dependence)
             VALUES (?, ?, 1, 1, 0, 0, ?, ?, ?)',
            [$course->getId(), $title, $depends, $minimum, $gradebooks]
        );

        return (int) $this->conn->lastInsertId();
    }

    public function testTheDependencyColumnsOfTheCategoryAreReturned(): void
    {
        $id = $this->category('w3a_dep', 'a:2:{i:0;i:3;i:1;i:4;}', 2, 5);
        $this->category('w3a_other', 'a:1:{i:0;i:9;}', 7, 8);

        $data = GradebookUtils::getCategoryDependencyData($id);

        $this->assertSame(['depends', 'minimum_to_validate', 'gradebooks_to_validate_in_dependence'], array_keys($data));
        $this->assertSame('a:2:{i:0;i:3;i:1;i:4;}', $data['depends']);
        $this->assertEquals(2, $data['minimum_to_validate']);
        $this->assertEquals(5, $data['gradebooks_to_validate_in_dependence']);
    }

    public function testACategoryWithoutDependenciesGivesNulls(): void
    {
        $id = $this->category('w3a_nodep', null, null, null);

        $this->assertSame(
            ['depends' => $this->mappedNull(), 'minimum_to_validate' => null, 'gradebooks_to_validate_in_dependence' => null],
            GradebookUtils::getCategoryDependencyData($id)
        );
    }

    public function testAnUnknownCategoryGivesFalse(): void
    {
        $this->assertFalse(GradebookUtils::getCategoryDependencyData(987654321));
    }
}
