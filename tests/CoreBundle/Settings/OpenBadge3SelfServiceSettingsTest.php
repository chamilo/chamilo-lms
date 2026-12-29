<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Settings;

use Chamilo\CoreBundle\DataFixtures\SettingsCurrentFixtures;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Settings\SecuritySettingsSchema;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Sylius\Bundle\SettingsBundle\Schema\SettingsBuilder;

final class OpenBadge3SelfServiceSettingsTest extends TestCase
{
    public function testSettingIsRegisteredAndDisabledByDefault(): void
    {
        $builder = new SettingsBuilder();
        (new SecuritySettingsSchema())->buildSettings($builder);
        self::assertSame('false', $builder->resolve([])['open_badges3_self_service']);
        self::assertContains('open_badges3_self_service', array_column(SettingsCurrentFixtures::getNewConfigurationSettings()['security'], 'name'));
    }

    public function testPortalMustOptInWithoutInheritingMainValue(): void
    {
        $main = $this->portal(1);
        $child = $this->portal(3);
        $row = $this->row($main, 'open_badges3_self_service', 'true');
        $manager = $this->manager($main, $child, [$row], []);
        $this->assertEffective($manager, ['open_badges3_self_service' => 'false']);
        $manager->setUrl($main);
        $this->assertEffective($manager, ['open_badges3_self_service' => 'true']);

        $childRow = $this->row($child, 'open_badges3_self_service', 'true');
        $manager = $this->manager($main, $child, [$row], [$childRow]);
        $this->assertEffective($manager, ['open_badges3_self_service' => 'true']);
        $row->setAccessUrlLocked(1);
        $this->assertEffective($manager, ['open_badges3_self_service' => 'false']);
    }

    private function portal(int $id): AccessUrl
    {
        $portal = $this->createStub(AccessUrl::class);
        $portal->method('getId')->willReturn($id);

        return $portal;
    }

    private function row(AccessUrl $portal, string $variable, string $value): SettingsCurrent
    {
        return (new SettingsCurrent())
            ->setUrl($portal)
            ->setCategory('security')
            ->setVariable($variable)
            ->setSelectedValue($value)
            ->setAccessUrlChangeable(1)
        ;
    }

    private function manager(AccessUrl $main, AccessUrl $child, array $mainRows, array $childRows): SettingsManager
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturnCallback(
            fn (): QueryBuilder => $this->queryBuilder([$main->getId() => $mainRows, $child->getId() => $childRows]),
        );
        $manager = (new ReflectionClass(SettingsManager::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(SettingsManager::class, 'repository'))->setValue($manager, $repository);
        (new ReflectionProperty(SettingsManager::class, 'mainUrlCache'))->setValue($manager, $main);
        $manager->setUrl($child);

        return $manager;
    }

    /**
     * @param array<int, list<SettingsCurrent>> $rowsByPortal
     */
    private function queryBuilder(array $rowsByPortal): QueryBuilder
    {
        $portalId = 0;
        $query = $this->createStub(Query::class);
        $query->method('getArrayResult')->willReturnCallback(
            static function () use (&$portalId, $rowsByPortal): array {
                return array_map(static fn (SettingsCurrent $row): array => [
                    'variable' => $row->getVariable(),
                    'category' => $row->getCategory(),
                    'selectedValue' => $row->getSelectedValue(),
                    'accessUrlChangeable' => $row->getAccessUrlChangeable(),
                    'accessUrlLocked' => $row->getAccessUrlLocked(),
                ], $rowsByPortal[$portalId]);
            },
        );
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setParameter')->willReturnCallback(
            static function (string $name, mixed $value) use (&$portalId, $queryBuilder): QueryBuilder {
                if ('url' === $name) {
                    $portalId = $value;
                }

                return $queryBuilder;
            },
        );
        $queryBuilder->method('getQuery')->willReturn($query);

        return $queryBuilder;
    }

    private function assertEffective(SettingsManager $manager, array $expected): void
    {
        $category = new ReflectionMethod(SettingsManager::class, 'getParameters');
        $all = new ReflectionMethod(SettingsManager::class, 'getAllParametersByCategory');
        self::assertSame($expected, $category->invoke($manager, 'security'));
        self::assertSame($expected, $all->invoke($manager)['security']);
    }
}
