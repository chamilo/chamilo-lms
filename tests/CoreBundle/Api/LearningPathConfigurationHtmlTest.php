<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A teacher writes the learning path title and author as HTML, and other users
 * of the course read them. Neither may keep an event handler or a script URL,
 * however the attributes are written.
 */
final class LearningPathConfigurationHtmlTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('unsafePayloads')]
    public function testUnsafeMarkupIsRemoved(string $payload): void
    {
        $lp = $this->saveConfiguration('Title '.$payload, 'Author '.$payload);

        foreach (['title' => $lp->getTitle(), 'author' => $lp->getAuthor()] as $field => $html) {
            self::assertDoesNotMatchRegularExpression('/on[a-z]+\s*=/i', $html, $field);
            self::assertStringNotContainsStringIgnoringCase('javascript:', html_entity_decode($html), $field);
            self::assertStringContainsString(ucfirst($field), $html, $field);
        }
    }

    public static function unsafePayloads(): array
    {
        return [
            'no space after a quoted value' => ['<b title="x"onclick="alert(1)">x</b>'],
            'single quotes, no space' => ["<a href='#'onmouseover='alert(1)'>x</a>"],
            'unquoted script URL' => ['<a href=javascript:alert(1)>x</a>'],
            'entity-encoded script URL' => ['<a href="jav&#x61;script:alert(1)">x</a>'],
        ];
    }

    public function testRegularFormattingIsKept(): void
    {
        $lp = $this->saveConfiguration(
            'Title <strong>bold</strong>',
            '<p>Author <strong>bold</strong> <a href="https://example.com/?a=1&amp;b=2">web</a></p>'
        );

        self::assertStringContainsString('<strong>bold</strong>', $lp->getTitle());
        self::assertStringContainsString('<strong>bold</strong>', (string) $lp->getAuthor());
        self::assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', (string) $lp->getAuthor());
    }

    private function saveConfiguration(string $title, string $author): CLp
    {
        [$course, $teacher, $lp] = $this->bootstrap();

        /** @var SettingsManager $settings */
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('editor.save_titles_as_html', 'true');

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/learning_paths/'.$lp->getIid().'/configuration?cid='.$course->getId(),
            ['json' => ['title' => $title, 'author' => $author, 'activateStartDate' => false]]
        );
        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(CLp::class)->find($lp->getIid());
    }

    /**
     * @return array{0: Course, 1: User, 2: CLp}
     */
    private function bootstrap(): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('LP config html');
        $teacher = $this->createUser('lp_config_html_teacher');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        /** @var CLpRepository $lpRepo */
        $lpRepo = self::getContainer()->get(CLpRepository::class);
        $lp = (new CLp())
            ->setTitle('LP config html')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $lpRepo->createLp($lp);

        return [$course, $teacher, $lp];
    }
}
