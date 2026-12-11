<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SkillProfileModel;
use SkillRelProfileModel;
use SkillRelSkillModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SkillRelSkillModel (parents, direct parents, children), SkillRelProfileModel::getProfileInfo() and
 * SkillProfileModel::getProfiles(): read queries over skill_rel_skill, skill_profile and skill_rel_profile.
 */
final class W25SkillRelModelsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var array<string, int>
     */
    private array $s = [];
    private int $profileA;
    private int $profileB;
    private int $profileEmpty;

    /**
     * @var array<string, int>
     */
    private array $rel = [];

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

        $conn = $this->getEntityManager()->getConnection();
        $url = (int) $this->getAccessUrl()->getId();
        foreach (['root' => 'Root', 'mid' => 'Mid', 'leafB' => 'Beta', 'leafA' => 'Alpha', 'leafC' => 'Gamma', 'lone' => 'Lone', 'other' => 'Aaa other', 'tie1' => 'Same', 'tie2' => 'Same'] as $key => $title) {
            $conn->insert('skill', ['title' => $title, 'short_code' => $key, 'description' => '', 'access_url_id' => $url, 'icon' => '', 'status' => 1, 'acquirable' => 1, 'updated_at' => '2020-01-01 00:00:00']);
            $this->s[$key] = (int) $conn->lastInsertId();
        }
        // Chain root <- mid <- leafA / leafB / leafC. The old child query joins the skill table on the relation row id.
        $this->rel['mid'] = $this->relation($conn, $this->s['mid'], $this->s['root'], $this->s['mid']);
        $this->rel['leafB'] = $this->relation($conn, $this->s['leafB'], $this->s['mid'], $this->s['leafB']);
        $this->rel['leafA'] = $this->relation($conn, $this->s['leafA'], $this->s['mid'], $this->s['leafA']);
        // Its relation row id is the id of the skill 'other' (titled "Aaa other"), so it sorts first, and then leafC is
        // a second row of leafC under a different parent.
        $this->rel['leafC'] = $this->relation($conn, $this->s['leafC'], $this->s['mid'], $this->s['other']);
        $this->relation($conn, $this->s['leafC'], $this->s['root'], 900000000 + $this->s['leafC']);
        // Two children of 'lone' with the same title: the relation row id breaks the tie.
        $this->relation($conn, $this->s['tie1'], $this->s['lone'], $this->s['tie1']);
        $this->relation($conn, $this->s['tie2'], $this->s['lone'], $this->s['tie2']);
        // A root skill with no parent row at all, and a skill whose parent is NULL.
        $this->relation($conn, $this->s['root'], null, $this->s['root']);

        $conn->insert('skill_profile', ['title' => 'Profile A', 'description' => 'dA']);
        $this->profileA = (int) $conn->lastInsertId();
        $conn->insert('skill_profile', ['title' => 'Profile B', 'description' => 'dB']);
        $this->profileB = (int) $conn->lastInsertId();
        $conn->insert('skill_profile', ['title' => 'Profile empty', 'description' => 'dE']);
        $this->profileEmpty = (int) $conn->lastInsertId();
        // A relation row whose profile is NULL belongs to no profile.
        $conn->insert('skill_rel_profile', ['skill_id' => $this->s['lone'], 'profile_id' => null]);
        $conn->insert('skill_rel_profile', ['skill_id' => $this->s['leafA'], 'profile_id' => $this->profileA]);
        $conn->insert('skill_rel_profile', ['skill_id' => $this->s['leafB'], 'profile_id' => $this->profileA]);
        $conn->insert('skill_rel_profile', ['skill_id' => $this->s['leafB'], 'profile_id' => $this->profileB]);
    }

    private function relation($conn, int $skill, ?int $parent, ?int $id): int
    {
        $data = ['skill_id' => $skill, 'parent_id' => $parent, 'relation_type' => 7, 'level' => 3];
        if (null !== $id) {
            $existing = (int) $conn->fetchOne('SELECT COUNT(*) FROM skill_rel_skill WHERE id = ?', [$id]);
            if (0 === $existing) {
                $data['id'] = $id;
            }
        }
        $conn->insert('skill_rel_skill', $data);

        return (int) $conn->lastInsertId();
    }

    public function testGetSkillParentsWalksUpTheChainAndAppendsTheSkillItself(): void
    {
        $model = new SkillRelSkillModel();
        $parents = $model->getSkillParents($this->s['leafA']);
        self::assertSame([$this->s['mid'], $this->s['leafA']], array_map(static fn (array $r): int => (int) $r['skill_id'], \array_slice($parents, -2)));
        self::assertSame($this->s['root'], (int) $parents[0]['skill_id']);
        self::assertCount(3, $parents);
        self::assertSame(['id', 'skill_id', 'parent_id', 'relation_type', 'level'], array_keys($parents[2]));
        self::assertSame(3, (int) $parents[2]['level']);
        self::assertSame(7, (int) $parents[2]['relation_type']);
        self::assertSame($this->s['mid'], (int) $parents[2]['parent_id']);

        $noChild = $model->getSkillParents($this->s['leafA'], false);
        self::assertCount(2, $noChild);
    }

    public function testGetSkillParentsOfARootAndOfAnUnknownSkill(): void
    {
        $model = new SkillRelSkillModel();
        $root = $model->getSkillParents($this->s['root']);
        self::assertCount(1, $root);
        self::assertNull($root[0]['parent_id']);
        self::assertSame([], $model->getSkillParents($this->s['lone']));
        self::assertSame([], $model->getSkillParents($this->s['lone'] + 1000000));
        self::assertSame([], $model->getSkillParents(0));
    }

    public function testGetSkillParentsUsesTheFirstRelationRowOfASkillWithTwoParents(): void
    {
        $model = new SkillRelSkillModel();
        // leafC has two relation rows (under mid first, then under root): the first one decides the chain.
        $parents = $model->getSkillParents($this->s['leafC']);
        self::assertSame($this->s['mid'], (int) $parents[\count($parents) - 1]['parent_id']);
        self::assertCount(3, $parents);
    }

    public function testGetDirectParentsReturnsTheParentIdOfTheFirstRowUnderTheKeySkillId(): void
    {
        $model = new SkillRelSkillModel();
        self::assertSame([['skill_id' => $this->s['mid']]], $this->cast($model->getDirectParents($this->s['leafA'])));
        self::assertSame([['skill_id' => $this->s['mid']]], $this->cast($model->getDirectParents($this->s['leafC'])));
        self::assertSame([['skill_id' => null]], $model->getDirectParents($this->s['root']));
        self::assertSame([], $model->getDirectParents($this->s['lone']));
        self::assertSame([], $model->getDirectParents(0));
    }

    private function cast(array $rows): array
    {
        return array_map(static fn (array $r): array => array_map(static fn ($v) => null === $v ? null : (int) $v, $r), $rows);
    }

    public function testGetChildrenJoinsTheSkillTableOnTheRelationRowIdAndOrdersByThatSkillTitle(): void
    {
        $model = new SkillRelSkillModel();
        $children = $model->getChildren($this->s['mid']);
        // rows: leafA (skill Alpha), leafB (Beta) and leafC whose relation row id is the id of "Aaa other": first.
        self::assertSame(
            [$this->s['leafC'], $this->s['leafA'], $this->s['leafB']],
            array_map(static fn (array $r): int => (int) $r['skill_id'], $children)
        );
        self::assertSame(['id', 'skill_id', 'parent_id', 'relation_type', 'level', 'data'], array_keys($children[0]));
        self::assertSame($this->s['mid'], (int) $children[0]['parent_id']);
        self::assertSame('Gamma', $children[0]['data']['title']);
        // Only the rows whose id is a skill id are returned: the second leafC row (under root) has no skill with its id.
        $underRoot = $model->getChildren($this->s['root']);
        self::assertSame([$this->s['mid']], array_map(static fn (array $r): int => (int) $r['skill_id'], $underRoot));
        self::assertSame(7, (int) $children[0]['relation_type']);
        self::assertSame([$this->s['tie1'], $this->s['tie2']], array_map(static fn (array $r): int => (int) $r['skill_id'], $model->getChildren($this->s['lone'])));
        self::assertSame([], $model->getChildren($this->s['tie1']));
        self::assertSame([], $model->getChildren(0));
    }

    public function testGetProfileInfoJoinsTheProfileOfTheFirstRelationRow(): void
    {
        $model = new SkillRelProfileModel();
        $info = $model->getProfileInfo($this->profileA);
        self::assertSame($this->profileA, (int) $info['id']);
        self::assertSame($this->profileA, (int) $info['profile_id']);
        self::assertSame($this->s['leafA'], (int) $info['skill_id']);
        self::assertSame('Profile A', $info['title']);
        self::assertSame('dA', $info['description']);
        self::assertSame($this->s['leafB'], (int) $model->getProfileInfo($this->profileB)['skill_id']);
        // A profile without any skill is not returned (INNER JOIN), nor an unknown one.
        self::assertFalse($model->getProfileInfo($this->profileEmpty));
        self::assertFalse($model->getProfileInfo(0));
    }

    public function testGetProfilesListsOneRowPerSkillOfProfileInRelationOrder(): void
    {
        $model = new SkillProfileModel();
        $rows = $model->getProfiles();
        $mine = array_values(array_filter($rows, fn (array $r): bool => \in_array((int) $r['profile_id'], [$this->profileA, $this->profileB, $this->profileEmpty], true)));
        self::assertCount(3, $mine);
        self::assertCount(0, array_filter($rows, static fn (array $r): bool => null === $r['profile_id']));
        self::assertSame(
            [[$this->profileA, $this->s['leafA'], 'Profile A'], [$this->profileA, $this->s['leafB'], 'Profile A'], [$this->profileB, $this->s['leafB'], 'Profile B']],
            array_map(static fn (array $r): array => [(int) $r['profile_id'], (int) $r['skill_id'], $r['title']], $mine)
        );
        self::assertSame('dB', $mine[2]['description']);
        // Duplicate column "id": the relation row id wins over the profile id, as in SELECT * with fetch ASSOC.
        self::assertNotSame((int) $mine[0]['id'], (int) $mine[1]['id']);
        self::assertSame(['id', 'title', 'description', 'skill_id', 'profile_id'], array_keys($mine[0]));
    }
}
