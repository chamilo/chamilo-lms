<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Settings;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use InvalidArgumentException;

class SettingsCourseManagerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCreate(): void
    {
        self::bootKernel();

        $em = $this->getEntityManager();
        $settingsManager = self::getContainer()->get(SettingsCourseManager::class);

        $this->expectException(InvalidArgumentException::class);
        $settingsManager->getSetting('institution');

        $platform = $settingsManager->getSetting('platform.institution');
        $this->assertNotEmpty($platform);
        $this->assertTrue(\count($settingsManager->getSchemas()) > 0);
    }

    /**
     * The same answers as api_get_course_setting(), null standing for its -1.
     */
    public function testTheSettingOfAnyCourseAppliesThePlatformPolicies(): void
    {
        self::bootKernel();
        $course = $this->createCourse('Settings of a course');
        $courseId = (int) $course->getId();
        $settings = self::getContainer()->get(SettingsCourseManager::class);
        $policies = self::getContainer()->get(CourseSettingPolicyManager::class);
        $variables = ['lot50_free', 'lot50_locked', 'lot50_default', 'lot50_missing', 'lot50_zero'];

        $em = $this->getEntityManager();
        Database::setManager($em);
        Container::setContainer(self::getContainer());
        foreach (['lot50_free' => '7', 'lot50_locked' => '1', 'lot50_default' => '-1', 'lot50_zero' => '0'] as $variable => $value) {
            $em->persist((new CCourseSetting())->setCId($courseId)->setVariable($variable)->setTitle($variable)->setCategory('')->setValue($value));
        }
        $em->flush();
        $read = static fn (): array => array_map(static fn (string $name): ?string => $settings->getSettingOfCourse($courseId, $name), $variables);
        $legacy = static function () use ($courseId, $variables): array {
            $values = array_map(static fn (string $name) => api_get_course_setting($name, ['real_id' => $courseId], true), $variables);

            return array_map(static fn ($value): ?string => -1 === $value ? null : (string) $value, $values);
        };

        $this->assertSame(['7', '1', '-1', null, '0'], $read());
        $this->assertSame($legacy(), $read());

        $policies->savePolicies([
            'lot50_locked' => ['editable' => false, 'default' => '0'],
            'lot50_default' => ['editable' => true, 'default' => '5'],
            'lot50_missing' => ['editable' => true, 'default' => '9'],
        ]);
        $this->assertSame(['7', '0', '5', '9', '0'], $read());
        $this->assertSame($legacy(), $read());
    }
}
