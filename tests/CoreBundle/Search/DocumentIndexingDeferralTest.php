<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Search;

use Chamilo\CoreBundle\Search\Xapian\DocumentIndexingDeferral;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DocumentIndexingDeferralTest extends TestCase
{
    public function testRunsImmediatelyOutsideDeferredScope(): void
    {
        $deferral = new DocumentIndexingDeferral();
        $calls = [];
        $deferral->runOrDefer(static function () use (&$calls): void {
            $calls[] = 'indexed';
        });

        self::assertSame(['indexed'], $calls);
    }

    public function testRunsAllIndexingAfterTheOperationCompletes(): void
    {
        $deferral = new DocumentIndexingDeferral();
        $calls = [];
        $deferral->deferDuring(static function () use ($deferral, &$calls): void {
            foreach (['first', 'second'] as $document) {
                $deferral->runOrDefer(static function () use (&$calls, $document): void {
                    $calls[] = $document;
                });
            }
            self::assertSame([], $calls);
            $calls[] = 'transaction completed';
        });

        self::assertSame(['transaction completed', 'first', 'second'], $calls);
    }

    public function testDiscardsIndexingOnFailureAndRestoresNormalBehavior(): void
    {
        $deferral = new DocumentIndexingDeferral();
        $calls = [];

        try {
            $deferral->deferDuring(static function () use ($deferral, &$calls): void {
                $deferral->runOrDefer(static function () use (&$calls): void {
                    $calls[] = 'rolled back';
                });

                throw new RuntimeException('Transaction failed.');
            });
            self::fail('The transaction exception must propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('Transaction failed.', $exception->getMessage());
        }

        self::assertSame([], $calls);
        $deferral->runOrDefer(static function () use (&$calls): void {
            $calls[] = 'next document';
        });
        self::assertSame(['next document'], $calls);
    }
}
