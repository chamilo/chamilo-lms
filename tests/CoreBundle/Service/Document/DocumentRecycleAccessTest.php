<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Service\Document\DocumentRecycleAccess;
use PHPUnit\Framework\TestCase;

/**
 * A deleted document must come back somewhere visible, and a file still used by
 * another resource must survive a purge.
 */
final class DocumentRecycleAccessTest extends TestCase
{
    public function testRestoreKeepsTheOriginalFolderWhenItIsStillAvailable(): void
    {
        self::assertSame(40, DocumentRecycleAccess::chooseRestoreParentId(40, true, false, true, 7));
    }

    public function testRestoreUsesTheCourseRootWhenTheParentFolderIsGone(): void
    {
        self::assertSame(7, DocumentRecycleAccess::chooseRestoreParentId(null, false, false, false, 7));
        self::assertSame(7, DocumentRecycleAccess::chooseRestoreParentId(40, false, false, false, 7));
    }

    public function testRestoreUsesTheCourseRootWhenTheParentIsStillInTheBin(): void
    {
        self::assertSame(7, DocumentRecycleAccess::chooseRestoreParentId(40, true, true, false, 7));
    }

    public function testPurgeDeletesBytesOnlyWhenNoOtherResourceUsesThem(): void
    {
        self::assertTrue(DocumentRecycleAccess::shouldDeleteStoredFile(0));
        self::assertFalse(DocumentRecycleAccess::shouldDeleteStoredFile(1));
    }

    public function testPurgeRefusesAStoragePathThatLeavesTheResourceDirectory(): void
    {
        self::assertTrue(DocumentRecycleAccess::isSafeRelativeStoragePath('a/b/c/lesson.pdf'));
        self::assertFalse(DocumentRecycleAccess::isSafeRelativeStoragePath('../lesson.pdf'));
        self::assertFalse(DocumentRecycleAccess::isSafeRelativeStoragePath('/etc/passwd'));
        self::assertFalse(DocumentRecycleAccess::isSafeRelativeStoragePath('a/../../secret'));
        self::assertFalse(DocumentRecycleAccess::isSafeRelativeStoragePath("a/\0.pdf"));
    }
}
