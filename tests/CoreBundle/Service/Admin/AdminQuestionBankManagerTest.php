<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Admin\AdminQuestionBankManager;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The question bank shows administrators HTML written by any course teacher,
 * so the title, the description and the answers must reach the page without
 * event handlers or script URLs, however the attributes are written.
 */
final class AdminQuestionBankManagerTest extends KernelTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('handlerPayloads')]
    public function testEventHandlersAreRemoved(string $payload): void
    {
        $item = $this->loadQuestion('Question '.$payload);

        foreach ($this->htmlFields($item) as $field => $html) {
            self::assertDoesNotMatchRegularExpression('/on[a-z]+\s*=/i', $html, $field);
            self::assertStringContainsString('Question', $html, $field);
        }
    }

    public static function handlerPayloads(): array
    {
        return [
            'space before the handler' => ['<img src="x" onerror="alert(1)">'],
            'no space after a quoted value' => ['<img src="x"onerror="alert(1)">'],
            'single quotes, no space' => ["<a href='#'onmouseover='alert(1)'>x</a>"],
            'slash as separator' => ['<img/src="x"/onerror="alert(1)">'],
        ];
    }

    #[DataProvider('scriptUrlPayloads')]
    public function testScriptUrlsAreRemoved(string $payload): void
    {
        $item = $this->loadQuestion('Question '.$payload);

        foreach ($this->htmlFields($item) as $field => $html) {
            self::assertStringNotContainsStringIgnoringCase('javascript:', $html, $field);
            self::assertStringNotContainsStringIgnoringCase('vbscript:', $html, $field);
            self::assertStringContainsString('Question', $html, $field);
        }
    }

    public static function scriptUrlPayloads(): array
    {
        return [
            'space before href' => ['<a href="javascript:alert(1)">x</a>'],
            'slash as separator' => ['<a/href="javascript:alert(1)">x</a>'],
            'vbscript scheme' => ['<a href="vbscript:msgbox(1)">x</a>'],
        ];
    }

    public function testEncodedQueryStringsAreNotEncodedTwice(): void
    {
        $item = $this->loadQuestion('<a href="https://example.com/?a=1&amp;b=2">x</a>');

        foreach ($this->htmlFields($item) as $field => $html) {
            self::assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', $html, $field);
        }
    }

    public function testRegularFormattingIsKept(): void
    {
        $item = $this->loadQuestion('<p><strong>Bold</strong> <span lang="fr" class="mce-translatehtml">Bonjour</span></p>');

        foreach ($this->htmlFields($item) as $field => $html) {
            self::assertStringContainsString('<strong>Bold</strong>', $html, $field);
            self::assertStringContainsString('lang="fr"', $html, $field);
            self::assertStringContainsString('class="mce-translatehtml"', $html, $field);
        }
    }

    /**
     * Stores a question whose title, description and answer all hold $html,
     * then reads it back through the admin question bank.
     */
    private function loadQuestion(string $html): array
    {
        self::bootKernel();
        // Security::remove_XSS() reads settings through the static container.
        Container::setContainer(self::getContainer());

        $em = $this->getEntityManager();
        $course = $this->createCourse('question-bank-xss');
        $teacher = $this->createUser('question-bank-teacher');

        $question = (new CQuizQuestion())
            ->setQuestion($html)
            ->setDescription($html)
            ->setType(1)
            ->setLevel(1)
            ->setPonderation(1)
            ->setPosition(1)
            ->setParent($course)
            ->addCourseLink($course)
            ->setCreator($teacher)
        ;
        $em->persist($question);

        $answer = (new CQuizAnswer())
            ->setQuestion($question)
            ->setAnswer($html)
            ->setCorrect(1)
            ->setComment('')
            ->setPonderation(1)
            ->setPosition(1)
        ;
        $em->persist($answer);
        $em->flush();

        $manager = self::getContainer()->get(AdminQuestionBankManager::class);
        $data = $manager->getData(new Request(['form_sent' => 1, 'id' => $question->getIid()]));

        self::assertCount(1, $data['items']);

        return $data['items'][0];
    }

    /**
     * @return array<string, string>
     */
    private function htmlFields(array $item): array
    {
        self::assertCount(1, $item['answers']);

        return [
            'titleHtml' => (string) $item['titleHtml'],
            'descriptionHtml' => (string) $item['descriptionHtml'],
            'answers.html' => (string) $item['answers'][0]['html'],
        ];
    }
}
