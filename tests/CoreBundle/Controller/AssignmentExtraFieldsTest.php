<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The extra fields of the assignments, and the time that an assignment is worth (work.considered_working_time).
 */
final class AssignmentExtraFieldsTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;
    private User $learner;
    private CAssignment $assignment;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->teacher = $this->createUser('aefteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('aeflearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->course = $this->createCourse('AEF '.$suffix);
        $this->course->addUserAsTeacher($this->teacher)->addUserAsStudent($this->learner);
        $this->assignment = (new CAssignment())
            ->setTitle('Essay')
            ->setUser($this->teacher)
            ->setCreator($this->teacher)
            ->setParent($this->course)
            ->addCourseLink($this->course)
            ->setFiletype('folder')
            ->setAllowTextAssignment(0)
            ->setActive(1)
            ->setAccepted(true)
            ->setSentDate(new DateTime())
        ;
        $settings = (new CAssignmentSettings())->setPublication($this->assignment);
        $this->assignment->setAssignment($settings);
        $em = $this->getEntityManager();
        $em->persist($this->assignment);
        $em->persist($settings);
        $em->flush();
    }

    public function testTheTeacherFillsTheVisibleFieldsAndTheLearnerSeesThem(): void
    {
        $this->field('aef_text', ExtraField::FIELD_TYPE_TEXT);
        $this->field('aef_day', ExtraField::FIELD_TYPE_DATE);
        $this->field('aef_tags', ExtraField::FIELD_TYPE_TAG);
        $this->field('aef_frozen', ExtraField::FIELD_TYPE_TEXT, changeable: false);
        $this->field('aef_hidden', ExtraField::FIELD_TYPE_TEXT, visible: false);
        $level = $this->field('aef_level', ExtraField::FIELD_TYPE_SELECT);
        $this->getEntityManager()->persist((new ExtraFieldOptions())->setField($level)->setValue('b')->setDisplayText('Basic')->setOptionOrder(1));
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $this->client->loginUser($this->teacher);
        $this->assertSame(200, $this->save([
            'extra_aef_text' => 'Read <b>first</b>',
            'extra_aef_day' => '2026-05-01',
            'extra_aef_tags' => ['one', 'two'],
            'extra_aef_level' => 'b',
            'extra_aef_frozen' => 'changed',
            'extra_aef_hidden' => 'changed',
        ]));
        $this->assertSame(400, $this->save(['extra_aef_level' => 'unknown']));

        $fields = array_column($this->json('GET', '/assignments/extra-field-options', ['assignment' => $this->assignment->getIid()])['fields'], null, 'variable');
        $this->assertSame(['one', 'two'], $fields['aef_tags']['initialValue']);
        $this->assertTrue($fields['aef_frozen']['readOnly']);
        $this->assertArrayNotHasKey('aef_hidden', $fields);

        $this->client->loginUser($this->learner);
        $shown = array_column($this->shown()['items'], 'value', 'variable');
        $this->assertEquals(['aef_text' => 'Read first', 'aef_day' => '2026-05-01', 'aef_tags' => 'one, two', 'aef_level' => 'Basic'], $shown);
        $this->json('GET', '/assignments/extra-field-options', status: 403);

        $this->client->loginUser($this->teacher);
        $this->assertSame(200, $this->save(['extra_aef_text' => 'Again']));
        $this->assertSame(['aef_text' => 'Again'], array_column($this->shown()['items'], 'value', 'variable'), 'the other ones are emptied');

        $this->client->loginUser($this->createUser('aefstranger'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT'));
        $this->json('GET', '/assignments/'.$this->assignment->getIid().'/extra-fields', status: 403);
    }

    public function testTheFileOfAnAssignmentIsDownloadedBeforeSubmitting(): void
    {
        $this->field('aef_guide', ExtraField::FIELD_TYPE_FILE);
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('work.force_download_doc_before_upload_work', 'true');

        $this->client->loginUser($this->learner);
        $this->assertSame(403, $this->sendFile('guide.txt'));
        $this->client->loginUser($this->teacher);
        $this->assertFalse($this->shown()['downloadFirst'], 'nothing to download');
        $this->assertSame(400, $this->sendFile('guide.php'));
        $this->assertSame(204, $this->sendFile('guide.txt'));
        $this->assertSame(204, $this->sendFile('guide2.txt'));

        $this->client->loginUser($this->learner);
        $shown = $this->shown();
        $this->assertTrue($shown['downloadFirst']);
        $this->assertCount(1, $shown['items']);
        $this->assertSame('guide2.txt', $shown['items'][0]['value']);
        $this->assertNotEmpty($shown['items'][0]['url']);

        $this->client->loginUser($this->teacher);
        $this->client->request('POST', $this->url('/assignments/'.$this->assignment->getIid().'/extra-files'), ['extra_aef_guide_remove' => '1'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(204);
        $this->assertSame([], $this->shown()['items']);
    }

    public function testTheWorkTimeIsAddedWithTheFirstSubmissionAndRemovedWithTheLastOne(): void
    {
        $this->field('aef_time', ExtraField::FIELD_TYPE_DURATION);
        self::getContainer()->get(SettingsManager::class)->updateSetting('work.considered_working_time', 'aef_time');
        $this->client->loginUser($this->teacher);
        $this->assertSame(200, $this->save(['extra_aef_time' => '01:30:00']));

        $this->client->loginUser($this->learner);
        $first = $this->submit('first.txt');
        $this->assertSame([5400], $this->times());
        $second = $this->submit('second.txt');
        $this->assertSame([5400], $this->times(), 'only once for each assignment');

        $this->client->loginUser($this->teacher);
        $this->deleteSubmission($first);
        $this->assertSame([5400], $this->times());
        $this->deleteSubmission($second);
        $this->assertSame([], $this->times());

        $this->client->loginUser($this->learner);
        $this->submit('first.txt');
        $this->submit('second.txt');
        $this->assertSame([5400], $this->times());
        $this->client->loginUser($this->teacher);
        $this->client->request('DELETE', $this->url('/api/c_assignments/'.$this->assignment->getIid()), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(204);
        $this->assertSame([], $this->times(), 'the assignment is deleted with its submissions');
    }

    private function field(string $variable, int $type, bool $visible = true, bool $changeable = true): ExtraField
    {
        $field = (new ExtraField())
            ->setItemType(ExtraField::WORK_FIELD_TYPE)
            ->setValueType($type)
            ->setVariable($variable)
            ->setDisplayText($variable)
            ->setVisibleToSelf($visible)
            ->setVisibleToOthers($visible)
            ->setChangeable($changeable)
            ->setFilter(false)
        ;
        $this->getEntityManager()->persist($field);
        $this->getEntityManager()->flush();

        return $field;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function save(array $values): int
    {
        $this->client->request('PATCH', $this->url('/api/c_assignments/'.$this->assignment->getIid()), server: [
            'CONTENT_TYPE' => 'application/merge-patch+json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ], content: json_encode(['title' => 'Essay', 'extraFields' => $values], JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    private function sendFile(string $name): int
    {
        $this->client->request('POST', $this->url('/assignments/'.$this->assignment->getIid().'/extra-files'), files: ['extra_aef_guide' => $this->upload($name)], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        return $this->client->getResponse()->getStatusCode();
    }

    private function submit(string $name): int
    {
        $this->client->request(
            'POST',
            $this->url('/api/c_assignments/upload'),
            ['title' => $name, 'filetype' => 'file', 'parentId' => (string) $this->assignment->getIid()],
            ['uploadFile' => $this->upload($name)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/ld+json'],
        );
        self::assertResponseStatusCodeSame(201);

        return (int) json_decode((string) $this->client->getResponse()->getContent(), true)['iid'];
    }

    private function deleteSubmission(int $id): void
    {
        $this->client->request('DELETE', $this->url('/assignments/submissions/'.$id), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(204);
    }

    private function upload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'aef');
        file_put_contents($path, 'Some plain text');

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @return list<int>
     */
    private function times(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT login_course_date, logout_course_date FROM track_e_course_access WHERE user_id = ? AND c_id = ?',
            [(int) $this->learner->getId(), (int) $this->course->getId()],
        );
        $times = array_map(static fn (array $row): int => (int) strtotime((string) $row['logout_course_date']) - (int) strtotime((string) $row['login_course_date']), $rows);

        return array_values(array_filter($times, static fn (int $time): bool => $time >= 3600));
    }

    /**
     * @return array{items: list<array<string, mixed>>, downloadFirst: bool}
     */
    private function shown(): array
    {
        return $this->json('GET', '/assignments/'.$this->assignment->getIid().'/extra-fields');
    }

    private function json(string $method, string $path, array $query = [], int $status = 200): array
    {
        $this->client->request($method, $this->url($path, $query));
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function url(string $path, array $query = []): string
    {
        return $path.'?'.http_build_query(['cid' => $this->course->getId()] + $query);
    }
}
