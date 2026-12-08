<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * get_specific_field_suggestions(): the autocompletion of search/search_suggestions.php, which used to read the
 * table search_engine_field_values (it is search_engine_field_value, keyed by resource node) and so never answered.
 */
final class W23SpecificFieldSuggestionsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        if (!\function_exists('get_specific_field_suggestions')) {
            require_once api_get_path(SYS_CODE_PATH).'inc/lib/specific_fields_manager.lib.php';
        }
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function field(string $code): int
    {
        $this->conn()->executeStatement('INSERT INTO search_engine_field (code, title) VALUES (?, ?)', [$code, 'w23-'.$code]);

        return (int) $this->conn()->lastInsertId();
    }

    private function node(string $username): int
    {
        $user = $this->createUser($username);
        $this->getEntityManager()->flush();

        return (int) $user->getResourceNode()->getId();
    }

    private function value(int $node, int $field, string $value): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO search_engine_field_value (resource_node_id, field_id, value) VALUES (?, ?, ?)',
            [$node, $field, $value]
        );
    }

    private function link(int $node, int $courseId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO resource_link (resource_node_id, c_id, visibility, display_order, resource_type_group, created_at, updated_at)
             VALUES (?, ?, 2, 0, 0, NOW(), NOW())',
            [$node, $courseId]
        );
    }

    public function testMatchingValuesAndTheCombinationOfTheSameResourceAreSuggested(): void
    {
        $f1 = $this->field('A');
        $f2 = $this->field('B');
        $n1 = $this->node('w23sf-a');
        $n2 = $this->node('w23sf-b');
        $this->value($n1, $f2, 'Launcher');
        $this->value($n1, $f1, 'Rocket');
        $this->value($n2, $f1, 'Garden');

        $this->assertSame(['Rocket', 'Rocket - Launcher'], get_specific_field_suggestions('rock'), 'fields in field order');
        $this->assertSame(['Launcher', 'Rocket - Launcher'], get_specific_field_suggestions('launch'));
        $this->assertSame([], get_specific_field_suggestions('nothingmatches'));
        $this->assertSame(['Garden'], \array_slice(get_specific_field_suggestions('garden'), 0, 1));
    }

    public function testACombinationNotContainingTheTermIsNotRepeatedAndWildcardsAreLiteral(): void
    {
        $f1 = $this->field('C');
        $n1 = $this->node('w23sf-c');
        $this->value($n1, $f1, '100% sure');

        $this->assertSame(['100% sure', '100% sure'], get_specific_field_suggestions('% s'));
        $this->assertSame([], get_specific_field_suggestions('%zz'));
        $this->assertSame([], get_specific_field_suggestions('1_0'), 'underscore is not a wildcard');
    }

    public function testTwoResourcesWithTheSameCombinationSuggestItOnce(): void
    {
        $f1 = $this->field('E');
        $n1 = $this->node('w23sf-f');
        $n2 = $this->node('w23sf-g');
        $this->value($n1, $f1, 'Twin');
        $this->value($n2, $f1, 'Twin');

        $this->assertSame(['Twin', 'Twin', 'Twin'], get_specific_field_suggestions('twin'));
    }

    public function testACourseRestrictsTheSuggestionsToItsOwnResources(): void
    {
        $f1 = $this->field('D');
        $course = $this->createCourse('w23sf-course');
        $other = $this->createCourse('w23sf-other');
        $inCourse = $this->node('w23sf-d');
        $inOther = $this->node('w23sf-e');
        $this->value($inCourse, $f1, 'Shared term one');
        $this->value($inOther, $f1, 'Shared term two');
        $this->link($inCourse, (int) $course->getId());
        $this->link($inOther, (int) $other->getId());

        $this->assertSame(
            ['Shared term one', 'Shared term one'],
            get_specific_field_suggestions('shared term', (int) $course->getId())
        );
        $this->assertCount(4, get_specific_field_suggestions('shared term'), 'no course: every course');
    }
}
