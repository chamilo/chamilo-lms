<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use FillBlanks;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The answer of a learner goes between the separators of a blank, next to the HTML of the teacher. It must stay
 * inside its blank, keep its text, and never reach the correction page as HTML.
 */
final class FillBlanksStudentAnswerTest extends KernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_show.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    #[DataProvider('answersWithSeparators')]
    public function testASavedAnswerKeepsItsTextAndItsBlank(string $answer, int $separator, ?string $expected = null): void
    {
        $saved = $this->save($answer, $separator);
        $info = FillBlanks::getAnswerInfo($saved, true);

        self::assertSame([$expected ?? $answer, 'x'], $info['student_answer']);
        self::assertSame(['1', '0'], $info['student_score']);
        self::assertSame(['<p>One ', ' two ', ' end</p>'], $info['common_words']);
        // Saving the same answer again must not change it.
        self::assertSame($saved, FillBlanks::getAnswerInStudentAttempt($info));
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2?: string}>
     */
    public static function answersWithSeparators(): iterable
    {
        yield 'percentage' => ['50%', 0];

        yield 'percentage between percent signs' => ['50%', 5];

        yield 'function call' => ['f(x)', 2];

        yield 'closing bracket' => ['a][1][b', 0];

        yield 'percentage between hash signs' => ['50%', 4];

        yield 'hash sign' => ['C#', 4];

        yield 'escaped apostrophe' => ['l&#039;eau', 0, "l'eau"];

        yield 'escaped apostrophe between hash signs' => ['l&#039;eau', 4, "l'eau"];
    }

    public function testAnAnswerWithASeparatorIsStillCorrectWhenItIsReadFromTheDatabase(): void
    {
        $info = FillBlanks::getAnswerInfo($this->save('f(x)', 0), true);

        self::assertTrue(FillBlanks::isStudentAnswerGood($info['student_answer'][0], 'f(x)', true));
    }

    /**
     * The score is computed again from the saved answer, so an apostrophe must not depend on how it was written.
     */
    #[DataProvider('rightAnswersWithApostrophe')]
    public function testAnAnswerWithAnApostropheIsCorrectBeforeAndAfterItIsSaved(string $rightAnswer): void
    {
        $submitted = FillBlanks::clearStudentAnswer("l'eau");
        $info = FillBlanks::getAnswerInfo($this->save($submitted, 0), true);

        self::assertTrue(FillBlanks::isStudentAnswerGood($submitted, $rightAnswer));
        self::assertTrue(FillBlanks::isStudentAnswerGood($info['student_answer'][0], $rightAnswer, true));
        self::assertFalse(FillBlanks::isStudentAnswerGood("l'air", $rightAnswer, true));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rightAnswersWithApostrophe(): iterable
    {
        yield 'entity' => ['l&#39;eau'];

        yield 'entity with a leading zero' => ['l&#039;eau'];

        yield 'character' => ["l'eau"];

        yield 'one of several answers' => ['le vin||l&#39;eau'];
    }

    public function testAMenuOptionWithAnApostropheIsCorrectBeforeAndAfterItIsSaved(): void
    {
        $menu = 'l&#39;eau|le vin';
        [$option] = FillBlanks::getFillTheBlankMenuAnswers($menu, false);
        $info = FillBlanks::getAnswerInfo($this->save($option, 0), true);

        self::assertTrue(FillBlanks::isStudentAnswerGood(sha1($option), $menu));
        self::assertTrue(FillBlanks::isStudentAnswerGood($info['student_answer'][0], $menu, true));
        self::assertFalse(FillBlanks::isStudentAnswerGood('le vin', $menu, true));
    }

    public function testTheCaseOfAnAccentedLetterDoesNotCountWhenTheCaseIsIgnored(): void
    {
        self::assertTrue(FillBlanks::isStudentAnswerGood('École', 'école', false, true));
        self::assertTrue(FillBlanks::isStudentAnswerGood('École', 'maison||école', false, true));
        self::assertFalse(FillBlanks::isStudentAnswerGood('École', 'école'));
    }

    public function testAMenuOptionWithCapitalsIsCorrectWhenTheCaseIsIgnored(): void
    {
        // The form sends the hash of the option as it is written.
        self::assertTrue(FillBlanks::isStudentAnswerGood(sha1('Été'), 'Été|Hiver', false, true));
        self::assertFalse(FillBlanks::isStudentAnswerGood(sha1('Hiver'), 'Été|Hiver', false, true));
        self::assertTrue(FillBlanks::isStudentAnswerGood('Été', 'Été|Hiver', true, true));
    }

    public function testTheCorrectionPageShowsTheAnswerAsText(): void
    {
        $payload = '<img src=x onerror=alert(1)>';
        $display = static fn (string $saved): string => FillBlanks::getHtmlDisplayForAnswer($saved, 0);

        $html = $display($this->save($payload, 0));
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
        self::assertStringContainsString('<p>One ', $html);

        // Attempts saved before the separators were encoded.
        $old = '<p>One [Paris]['.$payload.'][0] two [Lima][x][0] end</p>::1,1:200,200:0@';
        self::assertStringNotContainsString('<img', $display($old));
        $oldOutsideItsBlank = '<p>One [Paris][a]'.$payload.'[][0] two [Lima][x][0] end</p>::1,1:200,200:0@';
        self::assertStringNotContainsString('<img', $display($oldOutsideItsBlank));
    }

    private function save(string $answer, int $separator): string
    {
        $start = FillBlanks::getStartSeparator((string) $separator);
        $end = FillBlanks::getEndSeparator((string) $separator);
        $info = FillBlanks::getAnswerInfo(
            '<p>One '.$start.'Paris'.$end.' two '.$start.'Lima'.$end.' end</p>::1,1:200,200:'.$separator.'@'
        );
        $info['student_answer'] = [$answer, 'x'];
        $info['student_score'] = [1, 0];

        return FillBlanks::getAnswerInStudentAttempt($info);
    }
}
