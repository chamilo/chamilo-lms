<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\UserMergeHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use Doctrine\DBAL\ArrayParameterType;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Merging user S (source) into T (target): the friend relations pointing at S point at T afterwards, without
 * duplicating a relation T already has with the same person and relation type.
 */
final class UserMergeFriendRelationsTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

    private function relation(int $user, int $friend, int $type): void
    {
        $this->conn()->executeStatement("INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at) VALUES (?, ?, ?, '2020-01-01 00:00:00', '2020-01-01 00:00:00')", [$user, $friend, $type]);
    }

    /**
     * @return list<string> "user>friend:type", sorted
     */
    private function relations(array $users): array
    {
        $rows = $this->conn()->fetchAllAssociative('SELECT user_id, friend_user_id, relation_type FROM user_rel_user WHERE user_id IN (?) OR friend_user_id IN (?)', [$users, $users], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]);
        $out = array_map(static fn (array $r): string => $r['user_id'].'>'.$r['friend_user_id'].':'.$r['relation_type'], $rows);
        sort($out);

        return $out;
    }

    public function testFriendRelationsMoveToTheTargetAndDuplicatesAreDropped(): void
    {
        self::bootKernel();
        $source = $this->rawUser('mergesource');
        $target = $this->rawUser('mergetarget');
        [$a, $b, $c] = [$this->rawUser('mergea'), $this->rawUser('mergeb'), $this->rawUser('mergec')];
        $this->relation($a, $source, 1);   // A knows S and also T with the same type: duplicate, dropped
        $this->relation($a, $target, 1);
        $this->relation($b, $source, 1);   // B only knows S: moves to T
        $this->relation($c, $source, 1);   // C knows S (type 1) and T with another type: both kept
        $this->relation($c, $target, 2);
        $this->relation($source, $target, 3); // between S and T themselves: dropped
        $this->relation($target, $source, 3);

        $helper = self::getContainer()->get(UserMergeHelper::class);
        (new ReflectionMethod($helper, 'repointFriendRelations'))->invoke($helper, $this->conn(), $source, $target);

        $this->assertSame(
            ["$a>$target:1", "$b>$target:1", "$c>$target:1", "$c>$target:2"],
            $this->relations([$source, $target, $a, $b, $c])
        );
    }
}
