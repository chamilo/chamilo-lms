<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Service\Document\DocumentRecycleAccess;
use PHPUnit\Framework\TestCase;

/**
 * A file still used by another resource must survive a purge, and a purge must not leave the resource directory.
 */
final class DocumentRecycleAccessTest extends TestCase
{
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
