<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use BuyCoursesPlugin;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

final class BuyCoursesSalesMessageTest extends BuyCoursesCharacterizationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__.'/../../../public/plugin/BuyCourses/src/sales_message.lib.php';
    }

    public function testSelectedCourseAndSessionSalesDeduplicateBuyers(): void
    {
        $sales = [
            ['id' => 10, 'user_id' => 25, 'product_type' => 1],
            ['id' => 11, 'user_id' => 26, 'product_type' => 2],
            ['id' => 12, 'user_id' => 25, 'product_type' => 1],
            ['id' => 13, 'user_id' => 27, 'product_type' => 2],
        ];
        self::assertSame([25, 26], buycoursesResolveMessageRecipients($sales, '10,11,12,10', false, static fn (): bool => true));
        self::assertSame([26], buycoursesResolveMessageRecipients($sales, '11', false, static fn (): bool => true));
        self::assertNull(buycoursesResolveMessageRecipients($sales, '10,99', false, static fn (): bool => true));
        self::assertNull(buycoursesResolveMessageRecipients($sales, '10,11', false, static fn (array $sale): bool => 10 === $sale['id']));
    }

    public function testServiceSalesUseBuyerIdNotNodeIdOrSubmittedUserId(): void
    {
        $sales = [
            ['id' => 10, 'buyer_id' => 25, 'node_id' => 99],
            ['id' => 11, 'buyer_id' => 26, 'node_id' => 25],
            ['id' => 12, 'buyer_id' => 25, 'node_id' => 99],
        ];
        self::assertSame([25, 26], buycoursesResolveMessageRecipients($sales, '10,11,12', true, static fn (): bool => true));
        self::assertNull(buycoursesResolveMessageRecipients($sales, '25', true, static fn (): bool => true));
        self::assertNull(buycoursesResolveMessageRecipients($sales, '10', false, static fn (): bool => true));
    }

    public function testInvalidAndOversizedSelectionsAreRejected(): void
    {
        $sales = [['id' => 1, 'user_id' => 25]];
        foreach (['', '0', '-1', '1,', '1, 2', '1e2', '1 OR 1=1', '01', implode(',', array_fill(0, 101, '1'))] as $selection) {
            self::assertNull(buycoursesResolveMessageRecipients($sales, $selection, false, static fn (): bool => true), $selection);
        }
        self::assertSame([25], buycoursesResolveMessageRecipients($sales, implode(',', array_fill(0, 100, '1')), false, static fn (): bool => true));
    }

    public function testOnlyPostWithSelectionIsRecognized(): void
    {
        self::assertFalse(buycoursesIsSalesMessageRequest(Request::create('/report?buycourses_message_sale_ids=1')));
        self::assertFalse(buycoursesIsSalesMessageRequest(Request::create('/report', 'POST')));
        self::assertTrue(buycoursesIsSalesMessageRequest(Request::create('/report', 'POST', ['buycourses_message_sale_ids' => '1'])));
    }

    public function testBuyerAndProductMustBelongToCurrentPortal(): void
    {
        $sale = ['product_type' => BuyCoursesPlugin::PRODUCT_TYPE_COURSE, 'product_id' => 51];
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql, array $params) use (&$queries): mixed {
            $queries[] = [$sql, $params];

            return match (true) {
                str_contains($sql, 'FROM user ') => 1,
                str_contains($sql, 'access_url_rel_user') => 1,
                str_contains($sql, 'access_url_rel_course') => 3 === $params[1] ? false : 1,
                default => false,
            };
        });
        self::assertTrue(buycoursesCanMessageBuyer($connection, $sale, 25, false, 1));
        self::assertFalse(buycoursesCanMessageBuyer($connection, $sale, 25, false, 3));
        self::assertSame([25, 3], $queries[4][1]);
        self::assertSame([51, 3], $queries[5][1]);
    }

    public function testInactiveOrForeignBuyerIsRejectedBeforeProductLookup(): void
    {
        $sale = ['node_type' => BuyCoursesPlugin::SERVICE_TYPE_USER, 'node_id' => 25];
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')->willReturn(false);
        self::assertFalse(buycoursesCanMessageBuyer($connection, $sale, 25, true, 1));

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls(1, false);
        self::assertFalse(buycoursesCanMessageBuyer($connection, $sale, 25, true, 1));
    }

    public function testSessionAndGlobalServiceScope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static fn (string $sql, array $params): mixed => str_contains($sql, 'access_url_rel_session') && 3 === $params[1] ? false : 1);
        $sale = ['node_type' => BuyCoursesPlugin::SERVICE_TYPE_SESSION, 'node_id' => 18];
        self::assertTrue(buycoursesCanMessageBuyer($connection, $sale, 25, true, 1));
        self::assertFalse(buycoursesCanMessageBuyer($connection, $sale, 25, true, 3));
        self::assertTrue(buycoursesCanMessageBuyer($connection, ['node_type' => BuyCoursesPlugin::SERVICE_TYPE_USER], 25, true, 1));
        self::assertFalse(buycoursesCanMessageBuyer($connection, ['node_type' => BuyCoursesPlugin::SERVICE_TYPE_LP_FINAL_ITEM], 25, true, 1));
        self::assertTrue(buycoursesCanMessageBuyer($connection, ['node_type' => BuyCoursesPlugin::SERVICE_TYPE_LP_FINAL_ITEM], 25, true, null));
    }
}
