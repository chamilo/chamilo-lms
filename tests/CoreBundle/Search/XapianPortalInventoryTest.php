<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Search;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Search\Xapian\XapianPortalInventory;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class XapianPortalInventoryTest extends KernelTestCase
{
    public function testQueriesUseMappedPropertiesAndUnknownPortalHasNoInventory(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine')->getManager();
        $inventory = new XapianPortalInventory($em);
        $method = new ReflectionMethod(XapianPortalInventory::class, 'buildQueries');
        $unknownId = 2147483647;
        self::assertNull($em->find(AccessUrl::class, $unknownId));
        // Compile both single- and multi-URL queries using real Doctrine mappings.
        foreach ([null, $unknownId] as $portalId) {
            $queries = $method->invoke($inventory, $portalId);
            self::assertCount(5, $queries);
            foreach ($queries as $qb) {
                self::assertNotEmpty($qb->getQuery()->getSQL());
            }
        }
        // Read-only integration checks against the configured test schema.
        self::assertSame([], $inventory->loadResourceIds($unknownId));
        self::assertSame(['byDoc', 'byNode'], array_keys($inventory->loadReferenceMap()));
    }
}
