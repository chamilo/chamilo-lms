<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use BbbPlugin;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization tests for BbbPlugin::install() and uninstall(): they register the plugin row (re-using the one that
 * exists) and link it, with its default configuration, to every access URL. A plugin row that already exists used to go
 * through EntityManager::merge(), which no longer exists in Doctrine ORM 3.
 */
final class BbbPluginInstallTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/Bbb/index.php');
        $request->setSession($session);
        $request->setLocale('en_US');
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'Bbb/lib/bbb_plugin.class.php';
        $this->em = $container->get('doctrine')->getManager();
    }

    public function testInstallRegistersThePluginAndLinksItToEveryAccessUrl(): void
    {
        $this->assertNull($this->pluginRow(), 'The test database has no Bbb plugin row to begin with');

        BbbPlugin::create()->install();

        $plugin = $this->pluginRow();
        $this->assertNotNull($plugin);
        $this->assertTrue($plugin->isInstalled());
        $this->assertSame(BbbPlugin::create()->get_version(), $plugin->getInstalledVersion());
        $this->assertSame(Plugin::SOURCE_OFFICIAL, $plugin->getSource());
        $urls = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM access_url');
        $this->assertGreaterThan(0, $urls);
        $rels = $this->em->getRepository(AccessUrlRelPlugin::class)->findBy(['plugin' => $plugin]);
        $this->assertCount($urls, $rels);
        $this->assertTrue($rels[0]->isActive());
        $configuration = $rels[0]->getConfiguration();
        $this->assertSame('false', $configuration['webhooks_enabled']);
        $this->assertSame('false', $configuration['big_blue_button_students_start_conference_in_groups']);
        // The webhook settings are plugin fields of a non-boolean type: they start empty (the explicit defaults of install()
        // only apply to a setting that is not a plugin field).
        $this->assertSame('', $configuration['webhooks_scope']);
        $this->assertSame('', $configuration['webhooks_hash_algo']);
        $this->assertSame('', $configuration['webhooks_event_filter']);
    }

    public function testInstallReusesTheExistingPluginRowAndDoesNotLinkTwice(): void
    {
        $existing = new Plugin();
        $existing->setTitle(BbbPlugin::create()->get_name());
        $existing->setInstalled(false);
        $existing->setInstalledVersion('0.0.1');
        $existing->setSource(Plugin::SOURCE_THIRD_PARTY);
        $this->em->persist($existing);
        $this->em->flush();
        $existingId = $existing->getId();

        BbbPlugin::create()->install();
        BbbPlugin::create()->install();

        $this->em->clear();
        $plugin = $this->pluginRow();
        $this->assertSame($existingId, $plugin->getId(), 'The row that existed is the one updated');
        $this->assertTrue($plugin->isInstalled());
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM plugin WHERE title = ?', [BbbPlugin::create()->get_name()]));
        $urls = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM access_url');
        $this->assertCount($urls, $this->em->getRepository(AccessUrlRelPlugin::class)->findBy(['plugin' => $plugin]));
    }

    public function testUninstallUnlinksTheAccessUrlsAndMarksThePluginAsNotInstalled(): void
    {
        BbbPlugin::create()->install();
        BbbPlugin::create()->uninstall();

        $this->em->clear();
        $plugin = $this->pluginRow();
        $this->assertNotNull($plugin, 'The row is kept');
        $this->assertFalse($plugin->isInstalled());
        $this->assertCount(0, $this->em->getRepository(AccessUrlRelPlugin::class)->findBy(['plugin' => $plugin]));
    }

    public function testCourseDefaultsAreOptInAndBulkApplyDoesNotRewriteSharedOrForeignCourses(): void
    {
        $root = Container::getAccessUrlUtil()->getCurrent();
        self::assertNotNull($root);
        $child = (new AccessUrl())
            ->setUrl('https://bbb-defaults-child.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($root)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($child);
        $repo = self::getContainer()->get(CourseRepository::class);
        $courses = [];
        foreach (['exclusive' => [$root], 'shared' => [$root, $child], 'foreign' => [$child]] as $name => $urls) {
            $course = (new Course())
                ->setTitle('BBB defaults '.$name)
                ->setCreator($this->getAdmin())
                ->setVisibility(Course::OPEN_PLATFORM)
            ;
            foreach ($urls as $url) {
                $course->addAccessUrl($url);
            }
            $repo->create($course);
            $courses[$name] = (int) $course->getId();
        }

        $plugin = BbbPlugin::create();
        $plugin->install();
        $this->em->clear();
        $root = Container::getAccessUrlUtil()->getCurrent();
        $relation = $this->pluginRow()->getConfigurationsByAccessUrl($root);
        $configuration = $relation->getConfiguration();
        $configuration['host'] = 'https://bbb.example.org/';
        $configuration['salt'] = 'test-only';
        $relation->setConfiguration($configuration);
        $this->em->flush();
        $plugin->get_settings(true);

        $variable = 'big_blue_button_students_start_conference_in_groups';
        foreach ($courses as $courseId) {
            $plugin->install_course_fields($courseId, false);
            self::assertSame('0', $this->courseFlag($courseId, $variable));
        }

        $defaults = array_fill_keys(array_values($plugin->getCourseDefaultFields()), 'false');
        $defaults[$variable] = 'true';
        self::assertSame(0, $plugin->saveCourseDefaults($defaults, false));
        self::assertSame('true', $relation->getConfiguration()[$variable]);
        self::assertSame('https://bbb.example.org/', $relation->getConfiguration()['host']);
        self::assertSame('test-only', $relation->getConfiguration()['salt']);
        foreach ($courses as $courseId) {
            self::assertSame('0', $this->courseFlag($courseId, $variable));
        }

        // A course created after saving inherits the explicitly enabled default.
        $newCourse = (new Course())
            ->setTitle('BBB defaults new course')
            ->setCreator($this->getAdmin())
            ->addAccessUrl($root)
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        $repo->create($newCourse);
        $plugin->install_course_fields((int) $newCourse->getId(), false);
        self::assertSame('1', $this->courseFlag((int) $newCourse->getId(), $variable));

        // Explicit apply is restricted to exclusive courses. Shared/foreign values stay untouched.
        self::assertGreaterThanOrEqual(1, $plugin->saveCourseDefaults($defaults, true));
        self::assertSame('1', $this->courseFlag($courses['exclusive'], $variable));
        self::assertSame('0', $this->courseFlag($courses['shared'], $variable));
        self::assertSame('0', $this->courseFlag($courses['foreign'], $variable));

        // A subsequent installation does not overwrite existing teacher choices.
        $plugin->install_course_fields($courses['shared'], false);
        self::assertSame('0', $this->courseFlag($courses['shared'], $variable));
        $defaults[$variable] = 'false';
        self::assertGreaterThanOrEqual(1, $plugin->saveCourseDefaults($defaults, true));
        self::assertSame('0', $this->courseFlag($courses['exclusive'], $variable));

        // Tampered values must not alter the persisted configuration.
        $this->expectException(InvalidArgumentException::class);
        $plugin->saveCourseDefaults(array_replace($defaults, [$variable => ['true']]), true);
    }

    private function courseFlag(int $courseId, string $variable): ?string
    {
        return $this->em->getRepository(CCourseSetting::class)->findOneBy([
            'cId' => $courseId,
            'variable' => $variable,
        ])?->getValue();
    }

    private function pluginRow(): ?Plugin
    {
        return $this->em->getRepository(Plugin::class)->findOneBy(['title' => BbbPlugin::create()->get_name()]);
    }
}
