<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\CourseBundle\Repository\CLinkRepository;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

/**
 * The learning path builder is where a teacher assembles a learning path: sections, the resources of the course,
 * the order, the prerequisites and the final certificate. Every write must stay inside the learning path of the
 * course the teacher manages, and must leave a tree that the learner side can still walk.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, lp: CLp, root: CLpItem}
 */
final class LearningPathBuilderApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheTeacherReadsTheTreeAndTheResourcesThatCanBeAdded(): void
    {
        $f = $this->context('read');
        $section = $this->item($f, 'dir', 'Week 1', '0');
        $document = $this->document($f, 'Lesson one');
        $this->item($f, 'document', 'Lesson one', (string) $document->getIid(), $section);
        $this->item($f, 'document', 'Lesson two', '0');
        $quiz = $this->quiz($f, 'Final test');
        $this->link($f, 'Reference');
        $this->forum($f, 'Debate');

        $result = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $data = $result['data'];
        $this->assertSame((int) $f['lp']->getIid(), $data['lpId']);
        $this->assertSame('LP read', $data['title']);
        $this->assertTrue($data['canManageStructure']);
        $this->assertSame(['Week 1', 'Lesson two'], array_column($data['items'], 'title'), 'Items at the top level.');
        $this->assertTrue($data['items'][0]['isSection']);
        $this->assertSame(['Lesson one'], array_column($data['items'][0]['children'], 'title'), 'The document sits inside the section.');
        $this->assertSame((int) $document->getIid(), $data['items'][0]['children'][0]['resourceId']);
        $this->assertTrue($data['items'][0]['children'][0]['editableContent'], 'An HTML page can be edited in place.');
        $this->assertStringContainsString('Lesson one', $data['items'][0]['children'][0]['content']);
        $this->assertSame((int) $section->getIid(), $data['items'][0]['children'][0]['parentId']);
        $this->assertGreaterThan(0, $data['documentsRootNodeId']);
        $this->assertGreaterThan(0, $data['defaultDocumentParentNodeId']);
        $this->assertSame([], $data['aiQuickTestProviders']);
        $this->assertFalse($data['aiQuickTestEnabled']);
        $this->assertNotNull($data['resources']);
        $this->assertStringContainsString('Final test', json_encode($data['resources']), 'The quiz can be added to the learning path.');
        $this->assertStringContainsString('Reference', json_encode($data['resources']));
        $this->assertStringContainsString('Debate', json_encode($data['resources']));
        $this->assertNotNull($quiz->getIid());
    }

    public function testTheCatalogAloneIsReturnedWithoutTheTreeAndCanCarryLaunchUrls(): void
    {
        $f = $this->context('catalog');
        $this->item($f, 'dir', 'Hidden from the catalog', '0');
        $this->quiz($f, 'Catalog quiz');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder';

        $plain = $this->call('GET', $uri.'?catalogOnly=1', $f['teacher'], $f['course'])['data'];
        $withUrls = $this->call('GET', $uri.'?catalogOnly=true&includeLaunchUrls=yes', $f['teacher'], $f['course'])['data'];

        $this->assertSame([], $plain['items'], 'Only the catalog is asked for.');
        $this->assertStringContainsString('Catalog quiz', json_encode($plain['resources']));
        $this->assertStringNotContainsString('exercise_submit', json_encode($plain['resources']), 'No launch URL unless asked for.');
        $this->assertStringContainsString('Catalog quiz', json_encode($withUrls['resources']));
        $this->assertNotSame(json_encode($plain['resources']), json_encode($withUrls['resources']), 'Launch URLs are added to the catalog.');
    }

    public function testOnlyATeacherOfTheCourseCanReadOrChangeTheBuilder(): void
    {
        $f = $this->context('access');
        $other = $this->context('access_other');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder';

        $this->assertSame(403, $this->call('GET', $uri, $f['learner'], $f['course'])['status'], 'A learner is refused.');
        $this->assertSame(403, $this->call('POST', $uri.'/sections', $f['learner'], $f['course'], ['title' => 'Nope'])['status']);
        $this->assertSame(403, $this->call('GET', $uri, $other['teacher'], $f['course'])['status'], 'A teacher of another course is refused.');
        $this->assertSame(403, $this->call('GET', $uri, $other['teacher'], $other['course'])['status'], 'The learning path is not linked to that course.');
        $this->assertSame(404, $this->call('GET', '/learning_paths/99999999/builder', $f['teacher'], $f['course'])['status']);
        $this->assertSame(0, $this->countItems($f, 'dir'), 'Nothing was created.');
    }

    public function testATeacherOfAnotherCourseCannotWriteInThisLearningPathEvenWithTheirOwnCourseContext(): void
    {
        $f = $this->context('foreign_write');
        $other = $this->context('foreign_write_other');
        $item = $this->item($f, 'document', 'Mine', '0');
        $base = '/learning_paths/'.$f['lp']->getIid().'/builder';

        $section = $this->call('POST', $base.'/sections', $other['teacher'], $other['course'], ['title' => 'Intruder']);
        $rename = $this->call('PATCH', '/learning_path_builder_items/'.$item->getIid(), $other['teacher'], $other['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Hijacked']);
        $delete = $this->call('POST', '/learning_path_builder_items/'.$item->getIid().'/delete', $other['teacher'], $other['course'], ['lpId' => (int) $f['lp']->getIid()]);
        $clear = $this->call('POST', $base.'/prerequisites', $other['teacher'], $other['course'], ['action' => 'clear']);

        foreach ([$section, $rename, $delete, $clear] as $result) {
            $this->assertSame(403, $result['status'], json_encode($result['data']));
        }
        $this->assertSame(0, $this->countItems($f, 'dir'));
        $this->assertSame('Mine', $this->freshItem($item->getIid())->getTitle());
    }

    public function testASectionIsCreatedAtTheEndAndCanBeNestedInAnotherSection(): void
    {
        $f = $this->context('section');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/sections';
        $this->item($f, 'document', 'Existing', '0');

        $first = $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => '  <b>Week</b> 1  ']);
        $second = $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => 'Day 1', 'parentId' => $first['data']['id'] ?? 0]);

        $this->assertSame(201, $first['status'], json_encode($first['data']));
        $this->assertSame('Week 1', $first['data']['title'], 'Markup is stripped from the title.');
        $this->assertNull($first['data']['parentId'] ?? null);
        $this->assertSame(201, $second['status']);
        $this->assertSame($first['data']['id'], $second['data']['parentId']);
        $stored = $this->freshItem($second['data']['id']);
        $this->assertSame('dir', $stored->getItemType());
        $this->assertSame($first['data']['id'], $stored->getParent()->getIid());
        $this->assertGreaterThan(1, $stored->getDisplayOrder(), 'It comes after the existing item.');
    }

    public function testASectionCannotHaveAnEmptyTitleOrALessonAsItsParent(): void
    {
        $f = $this->context('section_bad');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/sections';
        $lesson = $this->item($f, 'document', 'Lesson', '0');

        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => '   '])['status']);
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => '<i></i>'])['status'], 'A title made only of markup is empty.');
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => 'Child', 'parentId' => $lesson->getIid()])['status'], 'Only a section can hold other items.');
        $this->assertSame(404, $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => 'Child', 'parentId' => 99999999])['status']);
        $this->assertSame(0, $this->countItems($f, 'dir'));
    }

    public function testTitlesKeepTheirMarkupOnlyWhenThePlatformSavesTitlesAsHtml(): void
    {
        $f = $this->context('title_html');
        self::getContainer()->get(SettingsManager::class)->updateSetting('editor.save_titles_as_html', 'true');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/sections';

        $result = $this->call('POST', $uri, $f['teacher'], $f['course'], ['title' => '<b>Bold</b> <script>x()</script><em>idea</em>']);
        $read = $this->call('GET', '' === $uri ? '' : '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];

        $this->assertSame('<b>Bold</b> x()<em>idea</em>', $result['data']['title'], 'Allowed formatting stays, scripts do not.');
        $this->assertTrue($read['titleAsHtml']);
        $this->assertSame('Bold x()idea', $read['items'][0]['displayTitle'], 'The plain title has no markup at all.');
    }

    #[DataProvider('resourceTypes')]
    public function testEveryKindOfCourseResourceCanBeAddedAsAnItemWithItsOwnTitle(string $type, string $expectedItemType): void
    {
        $f = $this->context('add_'.$type);
        $resource = match ($type) {
            'document' => $this->document($f, 'The document'),
            'quiz' => $this->quiz($f, 'The quiz'),
            'link' => $this->link($f, 'The link'),
            'forum' => $this->forum($f, 'The forum'),
            'thread' => $this->thread($f, 'The thread'),
            'student_publication' => $this->assignment($f, 'The assignment'),
            'survey' => $this->survey($f, 'The survey', true),
        };

        $result = $this->call('POST', '/learning_paths/'.$f['lp']->getIid().'/builder/resources', $f['teacher'], $f['course'], [
            'resourceType' => $type,
            'resourceId' => (int) $resource->getIid(),
        ]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame($expectedItemType, $result['data']['itemType']);
        $this->assertSame('The '.str_replace('student_publication', 'assignment', 'thread' === $type ? 'thread' : $type), $result['data']['title']);
        $stored = $this->freshItem($result['data']['id']);
        $this->assertSame((string) $resource->getIid(), $stored->getPath());
        $this->assertSame($expectedItemType, $stored->getItemType());
        $this->assertSame((int) $f['lp']->getIid(), (int) $stored->getLp()->getIid());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function resourceTypes(): iterable
    {
        yield 'a document' => ['document', 'document'];

        yield 'a quiz' => ['quiz', 'quiz'];

        yield 'a link' => ['link', 'link'];

        yield 'a forum' => ['forum', 'forum'];

        yield 'a forum thread' => ['thread', 'thread'];

        yield 'an assignment' => ['student_publication', 'student_publication'];

        yield 'a survey' => ['survey', 'survey'];
    }

    public function testAQuizAddedToALearningPathIsHiddenFromTheExerciseListAndKeepsItsScore(): void
    {
        $f = $this->context('add_quiz');
        $quiz = $this->quiz($f, 'Quiz for the path');

        $result = $this->call('POST', '/learning_paths/'.$f['lp']->getIid().'/builder/resources', $f['teacher'], $f['course'], [
            'resourceType' => 'quiz',
            'resourceId' => (int) $quiz->getIid(),
        ]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $link = $this->getEntityManager()->find(CQuiz::class, $quiz->getIid())->getResourceNode()->getResourceLinkByContext($this->course($f));
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $link->getVisibility(), 'The quiz is only reachable through the learning path.');
        $this->assertEquals($quiz->getMaxScore(), $this->freshItem($result['data']['id'])->getMaxScore());
    }

    public function testAnHtmlDocumentCanBeOfferedForPdfExportButAFileCannot(): void
    {
        $f = $this->context('add_export');
        $page = $this->document($f, 'A page');
        $image = $this->document($f, 'A picture', false);
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/resources';

        $first = $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'document', 'resourceId' => (int) $page->getIid(), 'exportAllowed' => true]);
        $second = $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'document', 'resourceId' => (int) $image->getIid(), 'exportAllowed' => true]);

        $this->assertTrue($first['data']['exportAllowed']);
        $this->assertFalse($second['data']['exportAllowed'], 'A document without editable text cannot be exported.');
    }

    public function testResourcesThatCannotBePartOfALearningPathAreRefused(): void
    {
        $f = $this->context('add_bad');
        $other = $this->context('add_bad_other');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/resources';
        $emptySurvey = $this->survey($f, 'Empty survey', false);
        $file = $this->assignment($f, 'A submission', 'file');
        $certificate = $this->document($f, 'Certificate', true, 'certificate');
        $foreign = $this->quiz($other, 'Foreign quiz');
        $page = $this->document($f, 'Ordinary page');

        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'wiki', 'resourceId' => 1])['status'], 'Unknown kind of resource.');
        $this->assertSame(404, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'quiz', 'resourceId' => 99999999])['status']);
        $this->assertSame(403, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'quiz', 'resourceId' => (int) $foreign->getIid()])['status'], 'A resource of another course.');
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'survey', 'resourceId' => (int) $emptySurvey->getIid()])['status'], 'A survey needs at least one question.');
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'student_publication', 'resourceId' => (int) $file->getIid()])['status'], 'Only an assignment, not a submission.');
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'document', 'resourceId' => (int) $certificate->getIid()])['status'], 'The certificate is the final item.');
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'hotpotatoes', 'resourceId' => (int) $page->getIid()])['status'], 'An ordinary page is not a Hot Potatoes archive.');
        $this->assertSame(404, $this->call('POST', $uri, $f['teacher'], $f['course'], ['resourceType' => 'toolbox', 'resourceId' => 99999999])['status']);
        $this->assertSame(0, $this->countItems($f, 'quiz') + $this->countItems($f, 'survey') + $this->countItems($f, 'document'));
    }

    public function testAnItemCanBeRenamedAndMovedIntoASectionButNotIntoItself(): void
    {
        $f = $this->context('update');
        $section = $this->item($f, 'dir', 'Section', '0');
        $inner = $this->item($f, 'dir', 'Inner', '0', $section);
        $lesson = $this->item($f, 'link', 'Old title', '0');
        $uri = fn (CLpItem $item): string => '/learning_path_builder_items/'.$item->getIid();

        $renamed = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => ' <u>New</u> title ', 'parentId' => (int) $section->getIid()]);
        $intoItself = $this->call('PATCH', $uri($section), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Section', 'parentId' => (int) $inner->getIid()]);
        $emptyTitle = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => '']);
        $unknown = $this->call('PATCH', '/learning_path_builder_items/99999999', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => 'x']);

        $this->assertSame(204, $renamed['status'], json_encode($renamed['data']));
        $stored = $this->freshItem($lesson->getIid());
        $this->assertSame('New title', $stored->getTitle());
        $this->assertSame($section->getIid(), $stored->getParent()->getIid());
        $this->assertSame(400, $intoItself['status'], 'A section cannot move inside its own descendant.');
        $this->assertSame(400, $emptyTitle['status']);
        $this->assertSame(404, $unknown['status']);
        $this->assertSame('Section', $this->freshItem($section->getIid())->getTitle());
    }

    public function testTheFinalItemAndTheRootCannotBeEditedFromTheBuilder(): void
    {
        $f = $this->context('update_final');
        $final = $this->item($f, 'final_item', 'Certificate', '0');

        $result = $this->call('PATCH', '/learning_path_builder_items/'.$final->getIid(), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Changed']);
        $root = $this->call('PATCH', '/learning_path_builder_items/'.$f['root']->getIid(), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Changed']);

        $this->assertSame(400, $result['status']);
        $this->assertSame(400, $root['status']);
        $this->assertSame('Certificate', $this->freshItem($final->getIid())->getTitle());
    }

    public function testTheContentOfAnHtmlPageIsEditedThroughTheFormEndpointWithItsExtraFields(): void
    {
        $f = $this->context('update_form');
        $page = $this->document($f, 'Editable page');
        $lesson = $this->item($f, 'document', 'Editable page', (string) $page->getIid());
        $payload = ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Edited page', 'content' => '<p>Brand new text</p>', 'exportAllowed' => true];

        $result = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $missing = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, []);
        $broken = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => '{not json']);

        $this->assertSame(204, $result['status'], json_encode($result['data']));
        $this->assertSame(400, $missing['status'], 'The payload is required.');
        $this->assertSame(400, $broken['status']);
        $this->assertSame('Edited page', $this->freshItem($lesson->getIid())->getTitle());
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $this->assertStringContainsString('Brand new text', $read['items'][0]['content'], 'The document itself was rewritten.');
        $this->assertTrue($read['items'][0]['exportAllowed']);
    }

    public function testAudioCanBeAttachedToAnItemAndRemovedButOnlyFromAnAudioFile(): void
    {
        $f = $this->context('audio');
        $lesson = $this->item($f, 'document', 'Lesson', '0');
        $section = $this->item($f, 'dir', 'Section', '0');
        $audio = $this->document($f, 'narration.mp3', false, 'file', 'audio');
        $text = $this->document($f, 'notes.html');
        $uri = fn (CLpItem $item): string => '/learning_path_builder_items/'.$item->getIid().'/audio';
        $body = fn (?int $id): array => ['lpId' => (int) $f['lp']->getIid(), 'documentId' => $id];

        $attached = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], $body((int) $audio->getIid()));
        $withAudio = $this->freshItem($lesson->getIid())->getAudio();
        $notAudio = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], $body((int) $text->getIid()));
        $onSection = $this->call('PATCH', $uri($section), $f['teacher'], $f['course'], $body((int) $audio->getIid()));
        $unknown = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], $body(99999999));
        $removed = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], $body(null));

        $this->assertSame(204, $attached['status'], json_encode($attached['data']));
        $this->assertNotSame('', (string) $withAudio, 'The path of the audio file is stored on the item.');
        $this->assertSame(400, $notAudio['status'], 'An HTML page is not audio.');
        $this->assertSame(400, $onSection['status'], 'A section has no audio.');
        $this->assertSame(404, $unknown['status']);
        $this->assertSame(204, $removed['status']);
        $this->assertSame('', (string) $this->freshItem($lesson->getIid())->getAudio());
    }

    public function testADocumentItemCanBeMarkedForManualValidationAndBack(): void
    {
        $f = $this->context('manual');
        $document = $this->document($f, 'Read me');
        $lesson = $this->item($f, 'document', 'Read me', (string) $document->getIid());
        $quiz = $this->item($f, 'quiz', 'A quiz', '0');
        $uri = fn (CLpItem $item): string => '/learning_path_builder_items/'.$item->getIid().'/manual-validation';

        $on = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'manualValidation' => true]);
        $typeOn = $this->freshItem($lesson->getIid())->getItemType();
        $off = $this->call('PATCH', $uri($lesson), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'manualValidation' => false]);
        $notADocument = $this->call('PATCH', $uri($quiz), $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'manualValidation' => true]);

        $this->assertSame(204, $on['status'], json_encode($on['data']));
        $this->assertSame(CLpItem::TYPE_MANUAL_VALIDATION, $typeOn);
        $this->assertSame(204, $off['status']);
        $this->assertSame('document', $this->freshItem($lesson->getIid())->getItemType());
        $this->assertSame(400, $notADocument['status'], 'Only a document can be validated by hand.');
        $this->assertSame('quiz', $this->freshItem($quiz->getIid())->getItemType());
    }

    public function testDeletingAnItemClearsThePrerequisitesThatPointedAtIt(): void
    {
        $f = $this->context('delete');
        $first = $this->item($f, 'document', 'First', '0');
        $second = $this->item($f, 'document', 'Second', '0');
        $second->setPrerequisite((string) $first->getIid());
        $this->getEntityManager()->flush();
        $other = $this->context('delete_other');
        $foreign = $this->item($other, 'document', 'Foreign', '0');

        $result = $this->call('POST', '/learning_path_builder_items/'.$first->getIid().'/delete', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid()]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['deleted']);
        $this->assertNull($this->getEntityManager()->find(CLpItem::class, $first->getIid()), 'The item is gone.');
        $this->assertSame('', (string) $this->freshItem($second->getIid())->getPrerequisite(), 'The second item no longer waits for a deleted one.');
        $this->assertSame(404, $this->call('POST', '/learning_path_builder_items/'.$foreign->getIid().'/delete', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid()])['status'], 'An item of another learning path.');
        $this->assertSame(404, $this->call('POST', '/learning_path_builder_items/99999999/delete', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid()])['status']);
        $this->assertNotNull($this->getEntityManager()->find(CLpItem::class, $foreign->getIid()));
    }

    public function testTheRootOfALearningPathCannotBeDeleted(): void
    {
        $f = $this->context('delete_root');

        $result = $this->call('POST', '/learning_path_builder_items/'.$f['root']->getIid().'/delete', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid()]);

        $this->assertSame(400, $result['status']);
        $this->assertNotNull($this->getEntityManager()->find(CLpItem::class, $f['root']->getIid()));
    }

    public function testTheWholeOrderCanBeRewrittenIncludingNestingItemsInSections(): void
    {
        $f = $this->context('reorder');
        $a = $this->item($f, 'document', 'A', '0');
        $b = $this->item($f, 'document', 'B', '0');
        $section = $this->item($f, 'dir', 'S', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/reorder';

        $result = $this->call('POST', $uri, $f['teacher'], $f['course'], ['order' => [
            ['id' => (int) $section->getIid(), 'parentId' => null],
            ['id' => (int) $b->getIid(), 'parentId' => (int) $section->getIid()],
            ['id' => (int) $a->getIid(), 'parentId' => null],
        ]]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['saved']);
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $this->assertSame(['S', 'A'], array_column($read['items'], 'title'));
        $this->assertSame(['B'], array_column($read['items'][0]['children'], 'title'), 'B moved into the section.');
    }

    #[DataProvider('brokenOrders')]
    public function testAnOrderThatWouldBreakTheTreeIsRefusedAndNothingMoves(string $case): void
    {
        $f = $this->context('order_'.$case);
        $a = (int) $this->item($f, 'document', 'A', '0')->getIid();
        $s1 = (int) $this->item($f, 'dir', 'S1', '0')->getIid();
        $s2 = (int) $this->item($f, 'dir', 'S2', '0', $this->getEntityManager()->find(CLpItem::class, $s1))->getIid();
        $final = (int) $this->item($f, 'final_item', 'Certificate', '0')->getIid();
        $full = [['id' => $a, 'parentId' => null], ['id' => $s1, 'parentId' => null], ['id' => $s2, 'parentId' => $s1], ['id' => $final, 'parentId' => null]];
        $order = match ($case) {
            'empty' => [],
            'incomplete' => \array_slice($full, 0, 3),
            'duplicated' => [$full[0], $full[0], $full[2], $full[3]],
            'unknown' => [$full[0], ['id' => 99999999, 'parentId' => null], $full[2], $full[3]],
            'unknown_parent' => [$full[0], $full[1], ['id' => $s2, 'parentId' => 99999999], $full[3]],
            'self' => [$full[0], ['id' => $s1, 'parentId' => $s1], $full[2], $full[3]],
            'lesson_parent' => [$full[0], $full[1], ['id' => $s2, 'parentId' => $a], $full[3]],
            'cycle' => [$full[0], ['id' => $s1, 'parentId' => $s2], $full[2], $full[3]],
            'not_entry' => [$full[0], 'oops', $full[2], $full[3]],
            'no_id' => [$full[0], ['parentId' => null], $full[2], $full[3]],
            'final_not_last' => [$full[3], $full[0], $full[1], $full[2]],
            'final_nested' => [$full[0], $full[1], $full[2], ['id' => $final, 'parentId' => $s1]],
        };

        $result = $this->call('POST', '/learning_paths/'.$f['lp']->getIid().'/builder/reorder', $f['teacher'], $f['course'], ['order' => $order]);

        $this->assertSame(400, $result['status'], $case.' '.json_encode($result['data']));
        $this->assertSame($s1, (int) $this->freshItem($s2)->getParent()->getIid(), 'The tree is unchanged.');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function brokenOrders(): iterable
    {
        yield 'empty' => ['empty'];

        yield 'incomplete' => ['incomplete'];

        yield 'duplicated' => ['duplicated'];

        yield 'unknown item' => ['unknown'];

        yield 'unknown parent' => ['unknown_parent'];

        yield 'own parent' => ['self'];

        yield 'a lesson as parent' => ['lesson_parent'];

        yield 'a cycle' => ['cycle'];

        yield 'not an entry' => ['not_entry'];

        yield 'no id' => ['no_id'];

        yield 'final item not last' => ['final_not_last'];

        yield 'final item nested' => ['final_nested'];
    }

    public function testTheFinalItemIsCreatedFromACertificateDocumentAndReplacedNotDuplicated(): void
    {
        $f = $this->context('final');
        $certificate = $this->document($f, 'Certificate', true, 'certificate');
        $other = $this->document($f, 'Another certificate', true, 'certificate');
        $page = $this->document($f, 'Not a certificate');
        $this->item($f, 'document', 'Lesson', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/final-item';

        $first = $this->call('POST', $uri, $f['teacher'], $f['course'], ['documentId' => (int) $certificate->getIid(), 'title' => 'Your certificate']);
        $second = $this->call('POST', $uri, $f['teacher'], $f['course'], ['documentId' => (int) $other->getIid(), 'title' => 'Replaced']);
        $notCertificate = $this->call('POST', $uri, $f['teacher'], $f['course'], ['documentId' => (int) $page->getIid(), 'title' => 'Nope']);
        $noTitle = $this->call('POST', $uri, $f['teacher'], $f['course'], ['documentId' => (int) $certificate->getIid(), 'title' => ' ']);
        $badCategory = $this->call('POST', $uri, $f['teacher'], $f['course'], ['documentId' => (int) $certificate->getIid(), 'title' => 'x', 'gradebookCategoryId' => 99999999]);

        $this->assertSame(201, $first['status'], json_encode($first['data']));
        $this->assertTrue($first['data']['saved']);
        $this->assertSame(201, $second['status']);
        $this->assertSame($first['data']['itemId'], $second['data']['itemId'], 'There is one final item per learning path.');
        $this->assertSame(1, $this->countItems($f, 'final_item'));
        $stored = $this->freshItem($second['data']['itemId']);
        $this->assertSame('Replaced', $stored->getTitle());
        $this->assertSame((string) $other->getIid(), $stored->getPath());
        $this->assertSame(400, $notCertificate['status']);
        $this->assertSame(400, $noTitle['status']);
        $this->assertContains($badCategory['status'], [403, 404], 'An unknown gradebook category is refused.');
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $this->assertSame('Lesson', $read['items'][0]['title']);
        $this->assertTrue(end($read['items'])['isFinal'], 'The final item stays at the end.');
    }

    public function testEachItemCanRequireThePreviousOneInOneStepAndAllPrerequisitesCanBeCleared(): void
    {
        $f = $this->context('prereq');
        $section = $this->item($f, 'dir', 'Section', '0');
        $first = $this->item($f, 'document', 'First', '0');
        $quiz = $this->item($f, 'quiz', 'Quiz', '0');
        $third = $this->item($f, 'document', 'Third', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/prerequisites';

        $set = $this->call('POST', $uri, $f['teacher'], $f['course'], ['action' => 'set_previous']);

        $this->assertSame(204, $set['status'], json_encode($set['data']));
        $this->assertSame('', (string) $this->freshItem($first->getIid())->getPrerequisite(), 'The first lesson has nothing before it, and a section is skipped.');
        $this->assertSame((string) $first->getIid(), $this->freshItem($quiz->getIid())->getPrerequisite());
        $this->assertSame((string) $quiz->getIid(), $this->freshItem($third->getIid())->getPrerequisite());
        $this->assertSame('', (string) $this->freshItem($section->getIid())->getPrerequisite());
        $this->assertNotNull($this->freshItem($quiz->getIid())->getMasteryScore(), 'A quiz that must be passed gets a mastery score.');

        $clear = $this->call('POST', $uri, $f['teacher'], $f['course'], ['action' => 'clear']);

        $this->assertSame(204, $clear['status']);
        foreach ([$first, $quiz, $third] as $item) {
            $this->assertSame('', (string) $this->freshItem($item->getIid())->getPrerequisite());
        }
        $this->assertNull($this->freshItem($quiz->getIid())->getMasteryScore());
        $this->assertSame(400, $this->call('POST', $uri, $f['teacher'], $f['course'], ['action' => 'invert'])['status']);
    }

    public function testAnImportedLearningPathCannotBeRestructuredButAScormOneOfTheTeacherCanNot(): void
    {
        $f = $this->context('imported');
        $f['lp']->setLpType(CLp::SCORM_TYPE)->setPath('imported-package/index.html');
        $this->getEntityManager()->flush();
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder';

        $read = $this->call('GET', $uri, $f['teacher'], $f['course']);
        $write = $this->call('POST', $uri.'/sections', $f['teacher'], $f['course'], ['title' => 'New']);

        $this->assertSame(200, $read['status']);
        $this->assertTrue($read['data']['canManageStructure'], 'A SCORM package that was imported can still be organised.');
        $this->assertSame(201, $write['status'], json_encode($write['data']));

        $this->getEntityManager()->find(CLp::class, $f['lp']->getIid())->setPath('teachcs-generated');
        $this->getEntityManager()->flush();
        $read = $this->call('GET', $uri, $f['teacher'], $f['course']);
        $write = $this->call('POST', $uri.'/sections', $f['teacher'], $f['course'], ['title' => 'Other']);

        $this->assertFalse($read['data']['canManageStructure'], 'A generated application is not edited here.');
        $this->assertSame(400, $write['status']);
    }

    public function testOnlyAnAdministratorCanSetTheAuthorsAndThePriceOfSeveralItems(): void
    {
        $f = $this->context('price');
        $item = $this->item($f, 'document', 'Priced', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/author-price';
        $admin = $this->createUser('lpb_admin_price', '', '', 'ROLE_ADMIN');

        $teacher = $this->call('POST', $uri, $f['teacher'], $f['course'], ['itemIds' => [(int) $item->getIid()], 'price' => 9.5]);
        $noItems = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [], 'price' => 9.5]);
        $unknownItems = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [99999999], 'price' => 9.5]);
        $nothingToDo = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [(int) $item->getIid()]]);
        $zeroPrice = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [(int) $item->getIid()], 'price' => 0]);

        $this->assertSame(403, $teacher['status'], 'A teacher cannot price a learning path.');
        $this->assertSame(400, $noItems['status']);
        $this->assertSame(400, $unknownItems['status']);
        $this->assertSame(400, $nothingToDo['status'], 'Select authors, remove them, or give a price.');
        $this->assertSame(400, $zeroPrice['status'], 'A price must be above zero.');
    }

    public function testTheCatalogGroupsEveryKindOfResourceWithItsLaunchUrl(): void
    {
        $f = $this->context('catalog_all');
        $folder = $this->document($f, 'Folder of pages', false, 'folder');
        $page = $this->document($f, 'Page in the root');
        $video = $this->document($f, 'Lecture', false, 'video');
        $audio = $this->document($f, 'Narration', false, 'file', 'audio');
        $quiz = $this->quiz($f, 'Visible quiz');
        $link = $this->link($f, 'A link');
        $assignment = $this->assignment($f, 'An assignment');
        $this->assignment($f, 'Only a submission', 'file');
        $thread = $this->thread($f, 'A thread');
        $ready = $this->survey($f, 'Ready survey', true);
        $empty = $this->survey($f, 'Empty survey', false);

        $data = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder?catalogOnly=1&includeLaunchUrls=1', $f['teacher'], $f['course'])['data'];

        $resources = $data['resources'];
        $titles = fn (array $rows): array => array_column($rows, 'title');
        $this->assertContains('Page in the root', $titles($resources['documents']['files']));
        $this->assertContains('Folder of pages', $titles($resources['documents']['files']));
        $this->assertFalse(\in_array('Lecture', $titles($resources['documents']['files']), true), 'A video is listed with the videos, not the files.');
        $this->assertSame(['Lecture'], $titles($resources['documents']['videos']));
        $this->assertSame(['Narration'], $titles($resources['audio']['items']));
        $this->assertSame('audio/mpeg', $resources['audio']['items'][0]['mimeType']);
        $this->assertNotSame('', $resources['audio']['items'][0]['audioUrl']);
        $this->assertSame(['Visible quiz'], $titles($resources['tests']['items']));
        $this->assertStringContainsString('/resources/exercise/', $resources['tests']['items'][0]['launchUrl']);
        $this->assertStringContainsString('/player', $resources['tests']['items'][0]['launchUrl']);
        $this->assertSame(['A link'], $titles($resources['links']['items'][0]['children']));
        $this->assertStringContainsString('link_goto.php', $resources['links']['items'][0]['children'][0]['launchUrl']);
        $this->assertSame(['An assignment'], $titles($resources['assignments']['items']), 'A submission is not an assignment.');
        $this->assertStringContainsString('/submission/', $resources['assignments']['items'][0]['launchUrl']);
        $this->assertSame(['Forum of A thread'], $titles($resources['forums']['items']));
        $this->assertSame(['A thread'], $titles($resources['forums']['items'][0]['threads']));
        $this->assertStringContainsString('/thread/', $resources['forums']['items'][0]['threads'][0]['launchUrl']);
        $surveys = array_column($resources['surveys']['items'], null, 'title');
        $this->assertTrue($surveys['Ready survey']['canAdd']);
        $this->assertFalse($surveys['Empty survey']['canAdd'], 'A survey without questions cannot be added.');
        $this->assertSame(1, $surveys['Ready survey']['questionCount']);
        $this->assertStringContainsString('/answer', $surveys['Ready survey']['launchUrl']);
        $this->assertSame([], $resources['toolbox']['items']);
        foreach ([$folder, $page, $video, $audio, $quiz, $link, $assignment, $thread, $ready, $empty] as $resource) {
            $this->assertNotNull($resource->getIid());
        }
    }

    public function testAnItemWithAnAudioFileNamesItAndAnInvisibleQuizStaysOutOfTheCatalog(): void
    {
        $f = $this->context('audio_read');
        $audio = $this->document($f, 'narration.mp3', false, 'file', 'audio');
        $lesson = $this->item($f, 'document', 'Lesson', '0');
        $quiz = $this->quiz($f, 'Hidden quiz');
        foreach ($this->getEntityManager()->find(CQuiz::class, $quiz->getIid())->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        }
        $this->getEntityManager()->flush();
        $this->call('PATCH', '/learning_path_builder_items/'.$lesson->getIid().'/audio', $f['teacher'], $f['course'], ['lpId' => (int) $f['lp']->getIid(), 'documentId' => (int) $audio->getIid()]);

        $data = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];

        $this->assertTrue($data['items'][0]['hasAudio']);
        $this->assertSame((int) $audio->getIid(), $data['items'][0]['audioDocumentId']);
        $this->assertSame('narration.mp3', $data['items'][0]['audioTitle']);
        $this->assertNotSame('', $data['items'][0]['audioUrl']);
        $this->assertSame([], $data['resources']['tests']['items'], 'A quiz that is hidden is not offered.');
        self::getContainer()->get(SettingsManager::class)->updateSetting('lp.show_invisible_exercise_in_lp_toc', 'true');
        $shown = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $this->assertSame(['Hidden quiz'], array_column($shown['resources']['tests']['items'], 'title'), 'Unless the platform lists hidden exercises.');
        $this->assertFalse($shown['resources']['tests']['items'][0]['visible']);
    }

    public function testTheCertificateOfThePathIsReadBackWithItsDocumentAndGradebookCategory(): void
    {
        $f = $this->context('certificate_read');
        $before = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data']['certificate'];
        $document = $this->document($f, 'Certificate', true, 'certificate');
        $this->call('POST', '/learning_paths/'.$f['lp']->getIid().'/builder/final-item', $f['teacher'], $f['course'], ['documentId' => (int) $document->getIid(), 'title' => 'Congratulations']);

        $after = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data']['certificate'];

        $this->assertFalse($before['exists']);
        $this->assertSame('', $before['title']);
        $this->assertSame($before['defaultContent'], $before['content'], 'Without a certificate the default text is offered.');
        $this->assertTrue($after['exists']);
        $this->assertSame('Congratulations', $after['title']);
        $this->assertSame((int) $document->getIid(), $after['documentId']);
        $this->assertStringContainsString('Certificate', $after['content'], 'The saved certificate text is returned.');
        $this->assertNull($after['gradebookCategoryId'] ?? null);
    }

    public function testExtraFieldsOfAnItemAreSavedWithTheirTypeAndRestrictedFieldsAreForAdministrators(): void
    {
        $f = $this->context('extra');
        $fields = $this->extraFields();
        $document = $this->document($f, 'Extra page');
        $lesson = $this->item($f, 'document', 'Extra page', (string) $document->getIid());
        $admin = $this->createUser('lpb_admin_extra', '', '', 'ROLE_ADMIN');
        $payload = ['lpId' => (int) $f['lp']->getIid(), 'title' => 'Extra page', 'extraFields' => [
            (string) $fields['text']->getId() => '  free text  ',
            (string) $fields['check']->getId() => 'true',
            (string) $fields['int']->getId() => '12.9abc',
            (string) $fields['float']->getId() => '3.5',
            (string) $fields['multi']->getId() => ['a', ' b '],
            (string) $fields['price']->getId() => '99',
        ]];

        $byTeacher = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

        $this->assertSame(204, $byTeacher['status'], json_encode($byTeacher['data']));
        $stored = fn (string $key): ?string => $this->getEntityManager()->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $fields[$key]->getId(), 'itemId' => $lesson->getIid()])?->getFieldValue();
        $this->getEntityManager()->clear();
        $this->assertSame('free text', $stored('text'));
        $this->assertSame('1', $stored('check'));
        $payload['extraFields'][(string) $fields['check']->getId()] = '0';
        $unchecked = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->assertSame(204, $unchecked['status']);
        $this->getEntityManager()->clear();
        $this->assertSame('0', $stored('check'), 'Unticking the box is saved.');
        $payload['extraFields'][(string) $fields['check']->getId()] = 'true';
        $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->getEntityManager()->clear();
        $this->assertSame('12', $stored('int'));
        $this->assertSame('3.5', $stored('float'));
        $this->assertSame('a;b', $stored('multi'));
        $this->assertNull($stored('price'), 'A teacher cannot set the price of an item.');

        $teacherRead = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $variables = array_column($teacherRead['items'][0]['extraFields'], 'variable');
        $this->assertContains('lpb_text', $variables);
        $this->assertNotContains('price', $variables, 'The price field is hidden from a teacher.');
        $this->assertNotContains('authorlpitem', $variables);
        $byVariable = array_column($teacherRead['items'][0]['extraFields'], null, 'variable');
        $this->assertSame('free text', $byVariable['lpb_text']['value']);
        $this->assertSame(['a', 'b'], $byVariable['lpb_multi']['value'], 'A multiple choice comes back as a list.');
        $this->assertSame([['label' => 'Option A', 'value' => 'a'], ['label' => 'b', 'value' => 'b']], $byVariable['lpb_multi']['options']);
        $this->assertSame('Free text', $byVariable['lpb_text']['label']);
        $this->assertSame('Say something', $byVariable['lpb_text']['helpText']);
        $this->assertFalse($teacherRead['bulkAuthorPrice']['enabled'], 'Authors and prices are for administrators.');

        $byAdmin = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $admin, $f['course'], null, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->assertSame(204, $byAdmin['status'], json_encode($byAdmin['data']));
        $this->getEntityManager()->clear();
        $this->assertSame('99', $stored('price'), 'An administrator can.');
        $adminRead = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $admin, $f['course'])['data'];
        $this->assertContains('price', array_column($adminRead['items'][0]['extraFields'], 'variable'));
    }

    public function testAnImageExtraFieldAcceptsOnlyAnImage(): void
    {
        $f = $this->context('extra_file');
        $fields = $this->extraFields();
        $document = $this->document($f, 'File page');
        $lesson = $this->item($f, 'document', 'File page', (string) $document->getIid());
        $payload = json_encode(['lpId' => (int) $f['lp']->getIid(), 'title' => 'File page', 'extraFields' => []], JSON_THROW_ON_ERROR);
        $key = 'extraFile_'.$fields['image']->getId();
        $png = tempnam(sys_get_temp_dir(), 'lpb-img-');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $text = tempnam(sys_get_temp_dir(), 'lpb-txt-');
        file_put_contents($text, 'not an image');

        $ok = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => $payload], [$key => new UploadedFile($png, 'my picture!.png', 'image/png', null, true)]);
        $bad = $this->call('POST', '/learning_path_builder_items/'.$lesson->getIid().'/edit', $f['teacher'], $f['course'], null, ['payload' => $payload], [$key => new UploadedFile($text, 'notes.txt', 'text/plain', null, true)]);

        $this->assertSame(204, $ok['status'], json_encode($ok['data']));
        $stored = $this->getEntityManager()->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $fields['image']->getId(), 'itemId' => $lesson->getIid()]);
        $this->assertSame('1', $stored?->getFieldValue());
        $this->assertStringContainsString('my_picture_.png', (string) $stored?->getAsset()?->getTitle(), 'The file name is made safe.');
        $this->assertSame(400, $bad['status'], 'Only PNG, JPG or GIF images are allowed.');
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $f['teacher'], $f['course'])['data'];
        $this->assertNotNull(array_column($read['items'][0]['extraFields'], null, 'variable')['lpb_image']['assetName']);
        @unlink($png);
        @unlink($text);
    }

    public function testAdministratorsSeeTheAuthorsAndPricesOfEveryItemAndCanSetThem(): void
    {
        $f = $this->context('author');
        $fields = $this->extraFields();
        $admin = $this->createUser('lpb_admin_author', '', '', 'ROLE_ADMIN');
        $author = $this->createUser('lpb_author_one');
        $second = $this->createUser('lpb_author_two');
        $notAuthor = $this->createUser('lpb_not_author');
        foreach ([$author, $second] as $user) {
            $this->getEntityManager()->persist((new ExtraFieldValues())->setField($fields['authorlp'])->setItemId($user->getId())->setFieldValue('1'));
        }
        $this->getEntityManager()->flush();
        $one = $this->item($f, 'document', 'One', '0');
        $two = $this->item($f, 'document', 'Two', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/author-price';
        $itemIds = [(int) $one->getIid(), (int) $two->getIid()];

        $initial = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $admin, $f['course'])['data']['bulkAuthorPrice'];
        $set = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => $itemIds, 'authorIds' => [(int) $author->getId(), (int) $second->getId()], 'price' => 12.5]);
        $invalid = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => $itemIds, 'authorIds' => [(int) $notAuthor->getId()]]);
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $admin, $f['course'])['data']['bulkAuthorPrice'];
        $removed = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [(int) $one->getIid()], 'removeAuthors' => true]);
        $after = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $admin, $f['course'])['data']['bulkAuthorPrice'];

        $this->assertTrue($initial['enabled']);
        $this->assertTrue($initial['authorsEnabled']);
        $this->assertTrue($initial['priceEnabled']);
        $this->assertSame([$author->getFullName(), $second->getFullName()], array_column($initial['authors'], 'label'), 'The people who may be authors, sorted by name.');
        $this->assertNotContains($notAuthor->getFullName(), array_column($initial['authors'], 'label'));
        $this->assertSame(204, $set['status'], json_encode($set['data']));
        $this->assertSame(400, $invalid['status'], 'Somebody who is not an author cannot be assigned.');
        $this->assertSame([(int) $author->getId(), (int) $second->getId()], $read['values'][(int) $one->getIid()]['authorIds']);
        $this->assertSame([$author->getFullName(), $second->getFullName()], $read['values'][(int) $one->getIid()]['authorNames']);
        $this->assertSame('12.5', $read['values'][(int) $two->getIid()]['price']);
        $zero = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => $itemIds, 'price' => 0]);
        $this->assertSame(400, $zero['status'], 'A price of zero alone changes nothing, so it is refused.');
        $this->assertSame(204, $removed['status']);
        $this->assertSame([], $after['values'][(int) $one->getIid()]['authorIds'], 'The authors were removed from the first item.');
        $this->assertCount(2, $after['values'][(int) $two->getIid()]['authorIds'], 'The second item keeps them.');
        $this->assertSame('12.5', $after['values'][(int) $one->getIid()]['price'], 'The price is unchanged by removing authors.');
    }

    public function testSettingAuthorsOrAPriceNeedsTheirExtraFieldsToExist(): void
    {
        $f = $this->context('author_missing');
        $admin = $this->createUser('lpb_admin_missing', '', '', 'ROLE_ADMIN');
        $item = $this->item($f, 'document', 'Item', '0');
        $uri = '/learning_paths/'.$f['lp']->getIid().'/builder/author-price';

        $price = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [(int) $item->getIid()], 'price' => 5]);
        $removal = $this->call('POST', $uri, $admin, $f['course'], ['itemIds' => [(int) $item->getIid()], 'removeAuthors' => true]);
        $read = $this->call('GET', '/learning_paths/'.$f['lp']->getIid().'/builder', $admin, $f['course'])['data']['bulkAuthorPrice'];

        $this->assertSame(400, $price['status'], 'There is no price field on this platform.');
        $this->assertSame(400, $removal['status'], 'There are no author fields on this platform.');
        $this->assertFalse($read['enabled']);
    }

    /**
     * @return Context
     */
    private function context(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('LPB '.$prefix);
        $teacher = $this->createUser('lpb_teacher_'.$prefix);
        $learner = $this->createUser('lpb_learner_'.$prefix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $courseRepo->update($course);

        $lp = (new CLp())
            ->setTitle('LP '.$prefix)
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $root = self::getContainer()->get(CLpItemRepository::class)->getRootItem((int) $lp->getIid());

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'lp' => $lp, 'root' => $root];
    }

    /**
     * @return array<string, ExtraField>
     */
    private function extraFields(): array
    {
        $em = $this->getEntityManager();
        $make = function (string $key, int $itemType, int $valueType, string $variable, string $label, string $help = '') use ($em): ExtraField {
            $field = (new ExtraField())
                ->setItemType($itemType)
                ->setValueType($valueType)
                ->setVariable($variable)
                ->setDisplayText($label)
                ->setHelperText($help)
                ->setDefaultValue('')
                ->setFieldOrder(0)
                ->setVisibleToSelf(true)
                ->setChangeable(true)
            ;
            $em->persist($field);

            return $field;
        };
        $fields = [
            'text' => $make('text', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_TEXT, 'lpb_text', 'Free text', 'Say something'),
            'check' => $make('check', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_CHECKBOX, 'lpb_check', 'A box'),
            'int' => $make('int', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_INTEGER, 'lpb_int', 'A number'),
            'float' => $make('float', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_FLOAT, 'lpb_float', 'A decimal'),
            'multi' => $make('multi', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_SELECT_MULTIPLE, 'lpb_multi', 'Several'),
            'image' => $make('image', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_FILE_IMAGE, 'lpb_image', 'A picture'),
            'price' => $make('price', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_FLOAT, 'price', 'Price'),
            'authorlpitem' => $make('authorlpitem', ExtraField::LP_ITEM_FIELD_TYPE, ExtraField::FIELD_TYPE_TEXT, 'authorlpitem', 'Authors of the item'),
            'authorlp' => $make('authorlp', ExtraField::USER_FIELD_TYPE, ExtraField::FIELD_TYPE_CHECKBOX, 'authorlp', 'Author'),
        ];
        $em->flush();
        foreach ([['a', 'Option A'], ['b', '']] as $position => [$value, $text]) {
            $option = (new ExtraFieldOptions())->setField($fields['multi'])->setValue($value)->setDisplayText($text)->setOptionOrder($position + 1);
            $em->persist($option);
        }
        $em->flush();

        return $fields;
    }

    /**
     * @param Context $f
     */
    private function course(array $f): Course
    {
        return $this->getEntityManager()->find(Course::class, $f['course']->getId());
    }

    /**
     * @param Context $f
     */
    private function item(array $f, string $type, string $title, string $path, ?CLpItem $parent = null): CLpItem
    {
        $em = $this->getEntityManager();
        $lp = $em->find(CLp::class, $f['lp']->getIid());
        $root = $em->find(CLpItem::class, $f['root']->getIid());
        $count = (int) $em->getRepository(CLpItem::class)->count(['lp' => $lp->getIid()]);
        $item = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent(null !== $parent ? $em->find(CLpItem::class, $parent->getIid()) : $root)
            ->setItemType($type)
            ->setTitle($title)
            ->setPath($path)
            ->setRef('')
            ->setDisplayOrder($count + 1)
            ->setPrerequisite('')
        ;
        self::getContainer()->get(CLpItemRepository::class)->create($item);

        return $item;
    }

    /**
     * @param Context $f
     */
    private function countItems(array $f, string $type): int
    {
        return (int) $this->getEntityManager()->getRepository(CLpItem::class)->count(['lp' => $f['lp']->getIid(), 'itemType' => $type]);
    }

    private function freshItem(int|string|null $id): CLpItem
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(CLpItem::class, $id);
    }

    /**
     * @param Context $f
     */
    private function document(array $f, string $title, bool $html = true, string $filetype = 'file', string $kind = ''): CDocument
    {
        $file = tempnam(sys_get_temp_dir(), 'lpb-');
        if ('audio' === $kind) {
            file_put_contents($file, "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00", 64));
            $upload = new UploadedFile($file, $title, 'audio/mpeg', null, true);
        } elseif ($html) {
            file_put_contents($file, '<html><body><p>'.$title.'</p></body></html>');
            $upload = new UploadedFile($file, $title.'.html', 'text/html', null, true);
        } else {
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
            $upload = new UploadedFile($file, $title.'.png', 'image/png', null, true);
        }
        $course = $this->course($f);
        $document = (new CDocument())
            ->setTitle($title)
            ->setFiletype($filetype)
            ->setParent($course)
            ->setCreator($this->getEntityManager()->find(User::class, $f['teacher']->getId()))
            ->setUploadFile($upload)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($document);
        @unlink($file);

        return $document;
    }

    /**
     * @param Context $f
     */
    private function quiz(array $f, string $title): CQuiz
    {
        $course = $this->course($f);
        $quiz = (new CQuiz())->setTitle($title)->setCreator($this->getAdmin())->setParent($course)->addCourseLink($course);
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    /**
     * @param Context $f
     */
    private function link(array $f, string $title): CLink
    {
        $course = $this->course($f);
        $link = (new CLink())->setTitle($title)->setUrl('https://example.com/'.rawurlencode($title))->setParent($course)->setCreator($this->getAdmin())->addCourseLink($course);
        self::getContainer()->get(CLinkRepository::class)->create($link);

        return $link;
    }

    /**
     * @param Context $f
     */
    private function forum(array $f, string $title): CForum
    {
        $course = $this->course($f);
        $forum = (new CForum())->setTitle($title)->setParent($course)->setCreator($this->getAdmin())->addCourseLink($course);
        self::getContainer()->get(CForumRepository::class)->create($forum);

        return $forum;
    }

    /**
     * @param Context $f
     */
    private function thread(array $f, string $title): CForumThread
    {
        $course = $this->course($f);
        $forum = $this->forum($f, 'Forum of '.$title);
        $thread = (new CForumThread())
            ->setTitle($title)
            ->setForum($forum)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($thread);
        $this->getEntityManager()->flush();

        return $thread;
    }

    /**
     * @param Context $f
     */
    private function assignment(array $f, string $title, string $filetype = 'folder'): CStudentPublication
    {
        $course = $this->course($f);
        $assignment = (new CStudentPublication())
            ->setTitle($title)
            ->setParent($course)
            ->setFiletype($filetype)
            ->setWeight(10)
            ->setQualification(10.0)
            ->setCreator($this->getAdmin())
            ->setUser($this->getAdmin())
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($assignment);
        $this->getEntityManager()->flush();

        return $assignment;
    }

    /**
     * @param Context $f
     */
    private function survey(array $f, string $title, bool $withQuestion): CSurvey
    {
        $course = $this->course($f);
        $survey = (new CSurvey())
            ->setCode(substr(md5($title.random_int(0, PHP_INT_MAX)), 0, 20))
            ->setTitle($title)
            ->setLang('en_US')
            ->setAvailFrom(new DateTime('-1 day'))
            ->setAvailTill(new DateTime('+1 day'))
            ->setSurveythanks('')
            ->setAnonymous('0')
            ->setVisibleResults(0)
            ->setIsShared('0')
            ->setTemplate('template')
            ->setSurveyType(0)
            ->setSurveyVersion('')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($survey);
        $em->flush();
        if ($withQuestion) {
            $question = (new CSurveyQuestion())
                ->setSurvey($survey)
                ->setSurveyQuestion('Happy?')
                ->setType('yesno')
                ->setSort(1)
                ->setSurveyQuestionComment('')
                ->setDisplay('horizontal')
                ->setSharedQuestionId(0)
                ->setMaxValue(0)
                ->setIsMandatory(false)
            ;
            $em->persist($question);
            $em->flush();
            $em->refresh($survey);
        }

        return $survey;
    }

    /**
     * @param array<string, mixed>|null   $json
     * @param array<string, string>|null  $form
     * @param array<string, UploadedFile> $files
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function call(string $method, string $uri, User $as, Course $course, ?array $json = null, ?array $form = null, array $files = []): array
    {
        $options = ['headers' => []];
        if (null !== $json) {
            $options['json'] = $json;
            if ('PATCH' === $method) {
                $options['headers']['Content-Type'] = 'application/merge-patch+json';
            }
        }
        if (null !== $form) {
            $options['extra']['parameters'] = $form;
        }
        if ([] !== $files) {
            $options['extra']['files'] = $files;
        }
        $uri .= (str_contains($uri, '?') ? '&' : '?').'cid='.$course->getId().'&sid=0&gid=0';
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request($method, '/api'.$uri, $options);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
