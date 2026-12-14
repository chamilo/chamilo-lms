<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins the schema work of the ExerciseSignature plugin installer on extra_field_values.field_value, which must be able
 * to hold a whole signature data URL. The scenario shortens the column, runs the installer step and puts the column back
 * as it was, in a child process because DDL breaks the DAMA savepoint.
 */
final class ExerciseSignatureStorageDdlTest extends TestCase
{
    use PluginDdlScenarioTrait;

    public function testTheInstallerWidensAShortValueColumnToLongTextAndLeavesAWideOneAlone(): void
    {
        $result = self::runDdlScenario('exercise_signature_storage');

        $longText = ['type' => 'longtext', 'nullable' => 'YES', 'dflt' => 'NULL', 'comment' => ''];
        $this->assertSame($longText, $result['original'], 'the ORM schema already has a nullable LONGTEXT');
        $this->assertSame('text', $result['short']['type'], 'the scenario really shortened the column');
        $this->assertSame($longText, $result['afterShort'], 'a nullable LONGTEXT again, as before');
        $this->assertSame($longText, $result['afterTwice'], 'running it again changes nothing');
        $this->assertSame($longText, $result['restored']);
    }
}
