<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AnnouncementRelGroup;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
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

    public function testGetAnnouncements(): void
    {
        self::bootKernel();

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
    public function testGroupAndCareerRestrictionsAreIntersected(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $repo = self::getContainer()->get(SysAnnouncementRepository::class);
        $db->beginTransaction();

        try {
            $portal = $this->getAccessUrl();
            $admin = $this->getAdmin();
            $member = $this->createUser('qa08a_member_'.bin2hex(random_bytes(4)), role: 'ROLE_STUDENT');
            $pending = $this->createUser('qa08a_pending_'.bin2hex(random_bytes(4)), role: 'ROLE_STUDENT');
            $group = (new Usergroup())->setTitle('QA08A audience')->setDescription('QA')->setCreator($admin)->addAccessUrl($portal);
            $group->addUsers((new UsergroupRelUser())->setUser($member)->setRelationType(0));
            $group->addUsers((new UsergroupRelUser())->setUser($pending)->setRelationType(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION));
            $em->persist($group);
            $announcement = (new SysAnnouncement())->setTitle('QA08A restricted')->setContent('<p>Restricted</p>')
                ->setUrl($portal)->setLang('')->setRoles(['ROLE_ANONYMOUS', 'ROLE_STUDENT'])
                ->setDateStart(new DateTime('-1 day'))->setDateEnd(new DateTime('+1 day'))
            ;
            $em->persist($announcement);
            $em->flush();
            $em->persist((new AnnouncementRelGroup())->setAnnouncementId($announcement->getId())->setGroupId($group->getId()));
            $em->flush();
            self::assertTrue($repo->matchesAudience($announcement, $member));
            self::assertFalse($repo->matchesAudience($announcement, $pending));
            self::assertFalse($repo->matchesAudience($announcement, $admin));
            self::assertFalse($repo->matchesAudience($announcement, (new User())->setRoles(['ROLE_ANONYMOUS'])));
            self::assertContains($announcement->getId(), array_column($repo->getAnnouncements($member, $portal, ''), 'id'));
            self::assertNotContains($announcement->getId(), array_column($repo->getAnnouncements($pending, $portal, ''), 'id'));
            $career = (new Career())->setTitle('QA08A career');
            $promotion = (new Promotion())->setTitle('QA08A promotion')->setDescription('QA')->setCareer($career);
            $em->persist($career);
            $em->persist($promotion);
            $announcement->setCareer($career)->setPromotion($promotion);
            $em->flush();
            self::assertFalse($repo->matchesAudience($announcement, $member));
            $session = $this->createSession('QA08A audience session');
            $session->setPromotion($promotion)->addUserInSession(Session::STUDENT, $member)->addUserInSession(Session::STUDENT, $pending);
            $em->flush();
            self::assertTrue($repo->matchesAudience($announcement, $member));
            self::assertFalse($repo->matchesAudience($announcement, $pending));
            // The same constraints are used by the mass mailing recipient query.
            $qb = $em->createQueryBuilder()->select('u.id')->from(User::class, 'u');
            $repo->restrictAudience($qb, $announcement);
            self::assertSame([(int) $member->getId()], array_map('intval', $qb->getQuery()->getSingleColumnResult()));
        } finally {
            $db->rollBack();
        }
    }
}
