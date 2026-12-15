<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CShortcut;
use Chamilo\LtiBundle\Entity\ExternalTool;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use ImsLtiPlugin;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * ImsLtiPlugin::removeTools() (plugin uninstall): the course tools of the plugin are shortcuts (CShortcut) to the
 * external tools now. It used to DELETE FROM c_tool WHERE link/category, columns that no longer exist, so the
 * uninstall failed and left the shortcuts of the courses behind.
 */
final class W23ImsLtiRemoveToolsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $teacher = $this->createUser('w23lti-teacher');
        $this->getEntityManager()->flush();
        ChamiloSession::write('_user', ['id' => $teacher->getId()]);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($teacher, 'main', $teacher->getRoles())
        );
    }

    private function tool(string $title): ExternalTool
    {
        $tool = new ExternalTool();
        $tool
            ->setTitle($title)
            ->setLaunchUrl('https://lti.example.com/'.$title)
            ->setVersion('1.1')
            ->setCreator($this->createUser('w23lti-c-'.$title))
        ;
        $this->getEntityManager()->persist($tool);
        $this->getEntityManager()->flush();

        return $tool;
    }

    private function shortcutCount(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM c_shortcut');
    }

    public function testTheShortcutsOfEveryExternalToolInEveryCourseAreRemovedAndOtherShortcutsKept(): void
    {
        $plugin = ImsLtiPlugin::create();
        $courseA = $this->createCourse('w23lti-a');
        $courseB = $this->createCourse('w23lti-b');
        $toolOne = $this->tool('one');
        $toolTwo = $this->tool('two');
        $plugin->addCourseTool($courseA, $toolOne);
        $plugin->addCourseTool($courseB, $toolOne);
        $plugin->addCourseTool($courseA, $toolTwo);
        $before = $this->shortcutCount();
        $this->assertGreaterThanOrEqual(3, $before);
        $this->assertCount(2, $this->getEntityManager()->getRepository(CShortcut::class)->getShortcutsFromResource($toolOne));

        (new ReflectionMethod(ImsLtiPlugin::class, 'removeTools'))->invoke($plugin);

        $this->getEntityManager()->clear();
        $this->assertSame($before - 3, $this->shortcutCount());
        $this->assertCount(0, $this->getEntityManager()->getRepository(CShortcut::class)->getShortcutsFromResource(
            $this->getEntityManager()->find(ExternalTool::class, $toolOne->getId())
        ));
        $this->assertNotNull($this->getEntityManager()->find(ExternalTool::class, $toolTwo->getId()), 'the tools themselves are dropped with the tables, not here');
    }
}
