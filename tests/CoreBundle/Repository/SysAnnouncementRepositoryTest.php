<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SysAnnouncementRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class SysAnnouncementRepositoryTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * Class SysAnnouncementFixtures created one announcement during installation.
     */
    public function testWelcomeSysAnnouncement(): void
    {
        self::bootKernel();
        $repo = self::getContainer()->get(SysAnnouncementRepository::class);
        $count = $repo->count([]);

        $this->assertSame(1, $count);
    }

    public function testCreate(): void
    {
        self::bootKernel();
        $repo = self::getContainer()->get(SysAnnouncementRepository::class);
        $count = $repo->count([]);
        $this->assertSame(1, $count);

        $em = $this->getEntityManager();

        $sysAnnouncement = (new SysAnnouncement())
            ->setTitle('Welcome to Chamilo!')
            ->setContent('content')
            ->setLang('lang')
            ->setUrl($this->getAccessUrl())
            ->setDateStart(new DateTime())
            ->setDateEnd(new DateTime('now +30 days'))
            ->setRoles(['ROLE_ANOTHER'])
            ->addRole('ROLE_ANONYMOUS')
            ->addRole('ROLE_USER') // connected users
        ;
        $em->persist($sysAnnouncement);
        $em->flush();

        $repo->update($sysAnnouncement);

        $this->assertNotNull($sysAnnouncement->getDateStart());
        $this->assertNotNull($sysAnnouncement->getDateEnd());
        $this->assertNotNull($sysAnnouncement->getLang());
        $this->assertCount(3, $sysAnnouncement->getRoles());
        $this->assertTrue($sysAnnouncement->isVisible());
        $this->assertSame(2, $repo->count([]));

        $repo->delete($sysAnnouncement->getId());
        $this->assertSame(1, $repo->count([]));
    }

    public function testGetVisibilityList(): void
    {
        self::bootKernel();
        $repo = self::getContainer()->get(SysAnnouncementRepository::class);
        $this->assertIsArray($repo->getVisibilityList());
    }

    /**
     * The home page prints the content as HTML to every visitor, so an announcement stored
     * before the form filtered it must not run a script there.
     */
    public function testGetAnnouncementsRemovesScripts(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());

        $em = $this->getEntityManager();
        $em->persist(
            (new SysAnnouncement())
                ->setTitle('News')
                ->setContent('<p>Read <a href="https://example.org">this</a> or <a href="tel:+3212345678">call us</a><img src="x.png" onerror="alert(1)" alt="x" /></p><script>alert(2)</script>')
                ->setUrl($this->getAccessUrl())
                ->setDateStart(new DateTime('-1 day'))
                ->setDateEnd(new DateTime('+30 days'))
                ->addRole('ROLE_ANONYMOUS')
                ->addRole('ROLE_USER')
        );
        $em->flush();

        $items = self::getContainer()->get(SysAnnouncementRepository::class)
            ->getAnnouncements($this->getUser('admin'), $this->getAccessUrl(), '')
        ;
        $content = implode('', array_column($items, 'content'));

        $this->assertStringContainsString('<a href="https://example.org">this</a>', $content);
        $this->assertStringContainsString('<a href="tel:+3212345678">call us</a>', $content);
        $this->assertStringNotContainsString('onerror', $content);
        $this->assertStringNotContainsString('<script', $content);
    }

    public function testGetAnnouncements(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());

        $em = $this->getEntityManager();
        $repo = self::getContainer()->get(SysAnnouncementRepository::class);
        $user = $this->getUser('admin');
        $items = $repo->getAnnouncements($user, $this->getAccessUrl(), '');
        $this->assertCount(1, $items);

        $session = $this->createSession('session');

        $career = (new Career())
            ->setTitle('Doctor')
        ;
        $em->persist($career);

        $sysAnnouncement = (new SysAnnouncement())
            ->setTitle('Welcome to Chamilo!')
            ->setContent('content')
            ->setUrl($this->getAccessUrl())
            ->setDateStart(new DateTime())
            ->setDateEnd(new DateTime('now +30 days'))
            ->setCareer($career)
            ->addRole('ROLE_ANONYMOUS')
            ->addRole('ROLE_USER') // connected users
        ;
        $em->persist($sysAnnouncement);
        $em->flush();

        // Test with no promotions.
        $items = $repo->getAnnouncements($user, $this->getAccessUrl(), '');
        $this->assertCount(1, $items);

        $promotion = (new Promotion())
            ->setTitle('2000')
            ->setDescription('Promotion of 2000')
            ->setCareer($career)
            ->setStatus(1)
        ;
        $em->persist($promotion);
        $em->flush();

        $sysAnnouncement = $repo->find($sysAnnouncement->getId());

        $sysAnnouncement->setPromotion($promotion);
        $em->persist($sysAnnouncement);
        $em->flush();
        $promotion->getSessions()->add($session);

        $em->persist($promotion);
        $em->flush();
        $this->assertSame(1, $promotion->getSessions()->count());

        // Test with promotions.
        $items = $repo->getAnnouncements($user, $this->getAccessUrl(), '');
        $this->assertCount(1, $items);
    }
}
