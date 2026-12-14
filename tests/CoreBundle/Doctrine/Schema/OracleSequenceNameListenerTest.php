<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Schema\OracleSequenceNameListener;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;

/**
 * Oracle cuts "<table>_id_seq" to 30 characters: for a 30-character table name the cut sequence is named like the
 * table and the table cannot be created.
 */
final class OracleSequenceNameListenerTest extends TestCase
{
    public function testALongTableGetsADistinctSequenceNameOfAtMostThirtyCharacters(): void
    {
        $name = OracleSequenceNameListener::sequenceName($this->metadata('access_url_rel_course_category'));

        self::assertNotNull($name);
        self::assertLessThanOrEqual(30, \strlen($name));
        self::assertNotSame('access_url_rel_course_category', $name, 'It must not be the table name.');
        self::assertStringStartsWith('access_url_rel_cour', $name);
    }

    public function testTwoTablesSharingTheirFirstCharactersStayDistinct(): void
    {
        $a = OracleSequenceNameListener::sequenceName($this->metadata('c_student_publication_rel_user'));
        $b = OracleSequenceNameListener::sequenceName($this->metadata('c_student_publication_rel_users'));

        self::assertNotSame($a, $b);
    }

    public function testAShortTableKeepsTheNameTheOrmGivesIt(): void
    {
        self::assertNull(OracleSequenceNameListener::sequenceName($this->metadata('course')));
    }

    private function metadata(string $table): ClassMetadata
    {
        $metadata = new ClassMetadata('Some\Entity');
        $metadata->setPrimaryTable(['name' => $table]);
        $metadata->mapField(['fieldName' => 'id', 'columnName' => 'id', 'type' => 'integer', 'id' => true]);

        return $metadata;
    }
}
