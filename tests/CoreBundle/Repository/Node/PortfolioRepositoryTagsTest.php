<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\PortfolioRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Filtering the course portfolio by tag joins the tag rows through the ExtraField entity: its type property is
 * "itemType" (not "extraFieldType") and the tag relation properties are "field" and "tag" (not "fieldId"/"tagId"),
 * so the filter used to fail with a DQL error.
 */
class PortfolioRepositoryTagsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTagFilterReturnsOnlyTheItemsCarryingTheTag(): void
    {
        $request = new Request();
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());

        $em = $this->getEntityManager();
        $owner = $this->createUser('portftags1');
        $course = $this->createCourse('Portfolio tags course');

        $field = (new ExtraField())
            ->setItemType(ExtraField::PORTFOLIO_TYPE)
            ->setVariable('tags')
            ->setDisplayText('Tags')
            ->setValueType(ExtraField::FIELD_TYPE_TAG)
        ;
        $em->persist($field);
        $wanted = (new Tag())->setField($field)->setTag('wanted')->setCount(1);
        $other = (new Tag())->setField($field)->setTag('other')->setCount(1);
        $em->persist($wanted);
        $em->persist($other);

        $tagged = $this->item($owner, $course, 'tagged');
        $untagged = $this->item($owner, $course, 'untagged');
        $otherTagged = $this->item($owner, $course, 'other tagged');
        $em->flush();
        foreach ([[$tagged, $wanted], [$otherTagged, $other]] as [$item, $tag]) {
            $em->persist((new ExtraFieldRelTag())->setField($field)->setItemId($item->getId())->setTag($tag));
        }
        $em->flush();

        $repo = self::getContainer()->get(PortfolioRepository::class);
        $found = $repo->getIndexCourseItems($owner, $owner, $course, null, false, false, null, [$wanted->getId()]);

        $this->assertSame([$tagged->getId()], array_map(static fn (Portfolio $p): int => $p->getId(), $found));
        $this->assertNotContains($untagged->getId(), array_map(static fn (Portfolio $p): int => $p->getId(), $found));
    }

    private function item(User $owner, Course $course, string $title): Portfolio
    {
        $item = (new Portfolio())
            ->setTitle($title)
            ->setContent($title)
            ->setCreator($owner)
            ->setParent($owner)
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($item);

        return $item;
    }
}
