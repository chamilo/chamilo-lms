<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CatalogueCourseRelAccessUrlRelUsergroup;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

use const JSON_THROW_ON_ERROR;

final class CourseEditControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTitleOnlyPreservesExistingDataAndRejectsStaleUpdates(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $url = $this->getAccessUrl();
        self::assertNotNull($url);
        $teacher = $this->createUser('qa_edit_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('qa_edit_learner_'.$suffix, '', '', 'ROLE_STUDENT');
        self::assertNotNull($teacher);
        self::assertNotNull($learner);
        $learnerId = $learner->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $category = (new CourseCategory())->setTitle('QA edit '.$suffix)->setCode('QAEDIT'.$suffix)->setTreePos(1)->addUrl($url);
        $variable = 'qa_edit_'.strtolower($suffix);
        $field = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType(1)->setVariable($variable)->setDisplayText('QA edit value')->setDefaultValue('')->setFieldOrder(1)->setVisibleToSelf(true)->setChangeable(true);
        $em->persist($category);
        $em->persist($field);
        $em->flush();
        $fieldId = $field->getId();
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.$suffix, [
            'course_categories' => [$category->getId()],
            'course_teachers' => [$teacher->getId()],
            'extra_'.$variable => 'Keep this value',
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $course = $em->find(Course::class, $id);
        self::assertInstanceOf(Course::class, $course);
        $course->addUserAsStudent($em->find(User::class, $learnerId));
        $em->flush();
        $before = $this->readCourse($client, $id);
        $title = 'QA edited '.$suffix;
        $this->update($client, $id, ['title' => $title], ['title' => $before['course']['title']]);
        self::assertResponseIsSuccessful();
        $after = $this->readCourse($client, $id);
        $expected = $before['course'];
        $expected['title'] = $title;
        self::assertSame($expected, $after['course']);
        self::assertSame($before['code'], $after['code']);
        self::assertSame($before['selectedGroups'], $after['selectedGroups']);
        self::assertSame($before['pictureRevision'], $after['pictureRevision']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('Keep this value', $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $fieldId, 'itemId' => $id])->getFieldValue());
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$id, $learnerId]));
        $this->update($client, $id, ['title' => 'Stale title'], ['title' => $before['course']['title']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame($title, $this->readCourse($client, $id)['course']['title']);
        $client->request('POST', '/admin/course-edit-extra-action/'.$id.'?cid=0&sid=0&gid=0', [
            'changed_fields' => [$variable],
            'original' => json_encode([$variable => 'Keep this value'], JSON_THROW_ON_ERROR),
            'extra_'.$variable => 'Updated QA value',
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // Read the persisted rows independently of the identity map.
        $em->clear();
        $rows = $em->getRepository(ExtraFieldValues::class)->findBy(['field' => $fieldId, 'itemId' => $id]);
        self::assertCount(1, $rows);
        self::assertSame('Updated QA value', $rows[0]->getFieldValue(), 'The extra field update must be persisted in the database.');

        $updatedFields = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable');
        self::assertSame('Updated QA value', $updatedFields[$variable]['initialValue']);
    }

    public function testVisualCodeLimitAndCourseLanguageSelection(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $id = $this->createSyntheticCourse($client, 'QACODE'.$suffix);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $iso = 'qa'.strtolower(substr($suffix, 0, 6));
        $language = (new Language())->setIsocode($iso)->setEnglishName('QA '.$suffix)->setOriginalName('QA '.$suffix)->setAvailable(true);
        $em->persist($language);
        $em->flush();

        $before = $this->readCourse($client, $id);
        self::assertSame(40, $before['codeMaxLength']);
        self::assertContains($iso, array_column($before['languages'], 'value'));
        $code = str_repeat('x', 32).$suffix;
        $this->update($client, $id, ['visual_code' => $code.'1'], ['visual_code' => $before['course']['visual_code']]);
        self::assertResponseStatusCodeSame(400);
        $this->update($client, $id, ['visual_code' => $code, 'course_language' => $iso], [
            'visual_code' => $before['course']['visual_code'],
            'course_language' => $before['course']['course_language'],
        ]);
        self::assertResponseIsSuccessful();
        $after = $this->readCourse($client, $id);
        self::assertSame(strtoupper($code), $after['course']['visual_code']);
        self::assertSame($before['code'], $after['code']);
        self::assertSame($iso, $after['course']['course_language']);

        // An inactive current language remains visible but cannot be selected again.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $language = $em->getRepository(Language::class)->findOneBy(['isocode' => $iso]);
        self::assertInstanceOf(Language::class, $language);
        $language->setAvailable(false);
        $em->flush();
        $inactive = $this->readCourse($client, $id);
        self::assertContains($iso, array_column($inactive['languages'], 'value'));
        $this->update($client, $id, ['title' => 'Keep language '.$suffix], ['title' => $inactive['course']['title']]);
        self::assertResponseIsSuccessful();
        self::assertSame($iso, $this->readCourse($client, $id)['course']['course_language']);
        $this->update($client, $id, ['course_language' => $iso], ['course_language' => $iso]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testCourseChangesAndPictureReplacementSurviveReload(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $id = $this->createSyntheticCourse($client, 'QACOVER'.$suffix);
        $before = $this->readCourse($client, $id);
        $code = 'QAEDIT'.$suffix;
        $this->update($client, $id, ['visual_code' => $code], ['visual_code' => $before['course']['visual_code']]);
        self::assertResponseIsSuccessful();

        $url = '/admin/course-edit-picture-action/'.$id.'?cid=0&sid=0&gid=0';
        $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json'];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAALUlEQVR4nGNUaHBgoCVgoqnpoxaMWjBqwagFoxaMWjBqwagFoxaMWjBqARUBACr0ASCdAvrgAAAAAElFTkSuQmCC', true);
        self::assertIsString($png);
        $revision = $before['pictureRevision'];
        foreach (['first.png', 'replacement.png'] as $name) {
            $path = tempnam(sys_get_temp_dir(), 'qa-cover-');
            self::assertIsString($path);

            try {
                self::assertNotFalse(file_put_contents($path, $png));
                $client->request('POST', $url, [
                    'original' => json_encode($revision, JSON_THROW_ON_ERROR),
                ], ['picture' => new UploadedFile($path, $name, null, null, true)], $headers);
                self::assertResponseIsSuccessful();
                $saved = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertCount(1, $saved['pictureRevision']);
                self::assertNotSame($revision, $saved['pictureRevision']);
                $revision = $saved['pictureRevision'];
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            $fresh = $this->readCourse($client, $id);
            self::assertSame($revision, $fresh['pictureRevision']);
            self::assertSame($code, $fresh['course']['visual_code']);
            self::assertSame($before['code'], $fresh['code']);
        }
        $client->request('POST', $url, ['delete' => '1', 'original' => json_encode($before['pictureRevision'], JSON_THROW_ON_ERROR)], [], $headers);
        self::assertResponseStatusCodeSame(409);
        self::assertSame($revision, $this->readCourse($client, $id)['pictureRevision']);
        $client->request('POST', $url, ['delete' => '1', 'original' => json_encode($revision, JSON_THROW_ON_ERROR)], [], $headers);
        self::assertResponseIsSuccessful();
        $fresh = $this->readCourse($client, $id);
        self::assertSame([], $fresh['pictureRevision']);
        self::assertSame($code, $fresh['course']['visual_code']);
    }

    public function testCoursePictureRejectsVectorExtensionAndInvalidImageData(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAPIC'.strtoupper(bin2hex(random_bytes(4))));
        $before = $this->readCourse($client, $id);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAALUlEQVR4nGNUaHBgoCVgoqnpoxaMWjBqwagFoxaMWjBqwagFoxaMWjBqARUBACr0ASCdAvrgAAAAAElFTkSuQmCC', true);
        self::assertIsString($png);
        foreach (['qa.png' => 'Invalid image', 'qa.svg' => $png] as $name => $content) {
            $path = tempnam(sys_get_temp_dir(), 'qa-picture-');
            self::assertIsString($path);

            try {
                self::assertNotFalse(file_put_contents($path, $content));
                // The global extension policy may reject SVG before the controller runs.
                $client->catchExceptions('qa.svg' !== $name);
                $client->request('POST', '/admin/course-edit-picture-action/'.$id.'?cid=0&sid=0&gid=0', [
                    'original' => json_encode($before['pictureRevision'], JSON_THROW_ON_ERROR),
                ], ['picture' => new UploadedFile($path, $name, null, null, true)], [
                    'HTTP_SEC_FETCH_SITE' => 'same-origin',
                    'HTTP_ACCEPT' => 'application/json',
                ]);
                self::assertResponseStatusCodeSame(400);
            } catch (BadRequestHttpException $exception) {
                self::assertSame('qa.svg', $name);
                self::assertSame(400, $exception->getStatusCode());
                self::assertSame('File upload rejected by extension policy.', $exception->getMessage());
            } finally {
                $client->catchExceptions(true);
                if (is_file($path)) {
                    unlink($path);
                }
            }
            self::assertSame($before['pictureRevision'], $this->readCourse($client, $id)['pictureRevision']);
        }
    }

    public function testInvalidFieldsAndForeignSelectionsDoNotChangeCourse(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.strtoupper(bin2hex(random_bytes(4))));
        $before = $this->readCourse($client, $id)['course'];
        foreach ([
            [400, ['code' => 'REPLACED'], ['code' => '']],
            [400, ['video_url' => 'javascript:alert(1)'], ['video_url' => $before['video_url']]],
            [403, ['room_id' => 2147483647], ['room_id' => $before['room_id']]],
            [403, ['course_categories' => [2147483647]], ['course_categories' => $before['course_categories']]],
        ] as [$status, $changes, $original]) {
            $this->update($client, $id, $changes, $original);
            self::assertResponseStatusCodeSame($status);
            self::assertSame($before, $this->readCourse($client, $id)['course']);
        }
    }

    public function testTeacherAndLearnerCannotUseAdministrativeEditor(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.$suffix);
        foreach (['ROLE_TEACHER', 'ROLE_STUDENT'] as $index => $role) {
            $user = $this->createUser('qa_edit_denied_'.$suffix.$index, '', '', $role);
            self::assertNotNull($user);
            $client->loginUser($user);
            $client->request('GET', '/admin/course-edit-data/'.$id);
            self::assertResponseStatusCodeSame(403);
            $this->update($client, $id, ['title' => 'Denied'], ['title' => '']);
            self::assertResponseStatusCodeSame(403);
            foreach (['extra-action', 'coaches-action', 'catalogue-action', 'picture-action'] as $section) {
                $client->request('POST', '/admin/course-edit-'.$section.'/'.$id.'?cid=0&sid=0&gid=0', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
                self::assertResponseStatusCodeSame(403);
            }
        }
    }

    public function testPropagationSkipsAdministratorsWithoutTeacherRoleAndPreservesSessionMembers(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.disabled_edit_session_coaches_course_editing_course', 'false');
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $teacher = $this->createUser('qa_propagate_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $administrator = $this->createUser('qa_propagate_admin_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('qa_propagate_learner_'.$suffix, '', '', 'ROLE_STUDENT');
        self::assertNotNull($teacher);
        self::assertNotNull($administrator);
        self::assertNotNull($learner);
        $administrator->setRoles(['ROLE_ADMIN']);
        self::assertFalse($administrator->isTeacher());
        $teacherId = (int) $teacher->getId();
        $administratorId = (int) $administrator->getId();
        $learnerId = (int) $learner->getId();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.$suffix, ['course_teachers' => [$teacherId]]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $course = $em->find(Course::class, $id);
        $teacher = $em->find(User::class, $teacherId);
        $administrator = $em->find(User::class, $administratorId);
        $learner = $em->find(User::class, $learnerId);
        $url = $this->getAccessUrl();
        self::assertInstanceOf(Course::class, $course);
        self::assertInstanceOf(User::class, $teacher);
        self::assertInstanceOf(User::class, $administrator);
        self::assertInstanceOf(User::class, $learner);
        self::assertNotNull($url);
        self::assertFalse($administrator->isTeacher());
        $course->addUserAsTeacher($administrator);
        $course->addUserAsStudent($learner);
        $sessions = [];
        foreach (['A', 'B'] as $label) {
            $session = (new Session())->setTitle('QA propagation '.$suffix.' '.$label)->addAccessUrl($url)->addCourse($course);
            $session->addUserInSession(Session::GENERAL_COACH, $administrator);
            $session->addUserInSession(Session::STUDENT, $learner);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            if ('B' === $label) {
                $session->addUserInSession(Session::COURSE_COACH, $teacher);
                $session->addUserInCourse(Session::COURSE_COACH, $teacher, $course);
            }
            $em->persist($session);
            $sessions[] = $session;
        }
        $em->flush();
        $sessionIds = array_map(static fn (Session $session): int => (int) $session->getId(), $sessions);
        $before = $this->readCourse($client, $id);
        self::assertContains($administratorId, $before['course']['course_teachers']);
        self::assertFalse($before['course']['add_teachers_to_sessions_courses']);

        $initialSessions = array_column($before['sessions'], null, 'id');
        self::assertSame([], $initialSessions[$sessionIds[0]]['coaches']);
        self::assertSame([$teacherId], array_column($initialSessions[$sessionIds[1]]['coaches'], 'id'));

        $after = $before;
        foreach ([true, false, true] as $propagate) {
            $this->update($client, $id, ['add_teachers_to_sessions_courses' => $propagate], ['add_teachers_to_sessions_courses' => !$propagate]);
            self::assertResponseIsSuccessful();
            $after = $this->readCourse($client, $id);
            self::assertSame($propagate, $after['course']['add_teachers_to_sessions_courses']);
            self::assertSame($before['course']['course_teachers'], $after['course']['course_teachers']);
            $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            foreach ($sessionIds as $sessionId) {
                foreach ([[$teacherId, Session::COURSE_COACH, 1], [$administratorId, Session::COURSE_COACH, 0], [$learnerId, Session::STUDENT, 1]] as [$userId, $status, $count]) {
                    self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sessionId, $id, $userId, $status]));
                }
                foreach ([[$teacherId, Session::COURSE_COACH, 1], [$administratorId, Session::GENERAL_COACH, 1], [$administratorId, Session::COURSE_COACH, 0], [$learnerId, Session::STUDENT, 1]] as [$userId, $relationType, $count]) {
                    self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sessionId, $userId, $relationType]));
                }
            }
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$id, $learnerId]));
        }

        $sessionData = array_column($after['sessions'], null, 'id');
        $current = array_column($sessionData[$sessionIds[0]]['coaches'], 'id');
        $client->jsonRequest('POST', '/admin/course-edit-coaches-action/'.$id.'?cid=0&sid=0&gid=0', [
            'sessionId' => $sessionIds[0],
            'coaches' => [...$current, $administratorId],
            'original' => $current,
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDurationRemainsStoredWhenSettingIsDisabled(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.strtoupper(bin2hex(random_bytes(4))));
        $before = $this->readCourse($client, $id);
        self::assertTrue($before['showDuration']);
        $this->update($client, $id, ['duration' => 5400], ['duration' => $before['course']['duration']]);
        self::assertResponseIsSuccessful();
        self::assertSame(5400, $this->readCourse($client, $id)['course']['duration']);

        self::getContainer()->get(SettingsManager::class)->updateSetting('course.show_course_duration', 'false');

        try {
            $hidden = $this->readCourse($client, $id);
            self::assertFalse($hidden['showDuration']);
            self::assertArrayNotHasKey('duration', $hidden['course']);
            $this->update($client, $id, ['duration' => 60], ['duration' => 5400]);
            self::assertResponseStatusCodeSame(400);
            $this->update($client, $id, ['title' => 'QA hidden duration'], ['title' => $hidden['course']['title']]);
            self::assertResponseIsSuccessful();
            self::assertSame(5400, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT duration FROM course WHERE id = ?', [$id]));
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting('course.show_course_duration', 'true');
        }
        self::assertSame(5400, $this->readCourse($client, $id)['course']['duration']);
    }

    public function testMultipleLanguagesUseEnabledPlatformLocalesAndPreserveValues(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $setting = 'language.allow_course_multiple_languages';
        $settings = self::getContainer()->get(SettingsManager::class);
        $previous = $settings->getSetting($setting, true);
        $settings->updateSetting($setting, 'true');

        try {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $variable = 'multiple_language';
            $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::COURSE_FIELD_TYPE, 'variable' => $variable]);
            if (null === $field) {
                $field = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_SELECT_MULTIPLE)->setVariable($variable)->setDisplayText('In multiple languages')->setDefaultValue('')->setFieldOrder(1)->setVisibleToSelf(true)->setChangeable(true);
                $em->persist($field);
                $em->flush();
            }
            self::assertSame(ExtraField::FIELD_TYPE_SELECT_MULTIPLE, $field->getValueType());
            $client->loginUser($this->getAdmin());
            $id = $this->createSyntheticCourse($client, 'QAEDIT'.strtoupper(bin2hex(random_bytes(4))));
            $before = $this->readCourse($client, $id);
            $definition = array_column($before['extraFields'], null, 'variable')[$variable];
            self::assertFalse($definition['readOnly']);
            self::assertNotEmpty($definition['options']);
            $locales = \array_slice(array_column($definition['options'], 'value'), 0, 2);
            $this->saveExtra($client, $id, $variable, $definition['initialValue'], ['extra_'.$variable => $locales]);
            self::assertResponseIsSuccessful();
            $updated = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
            self::assertSame($locales, $updated['initialValue']);
            $this->saveExtra($client, $id, $variable, $locales, ['extra_'.$variable => ['invalid_qa_locale']]);
            self::assertResponseStatusCodeSame(400);
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, 'false');
            $current = $this->readCourse($client, $id);
            $this->update($client, $id, ['title' => 'QA languages retained'], ['title' => $current['course']['title']]);
            self::assertResponseIsSuccessful();
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, 'true');
            self::assertSame($locales, array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable]['initialValue']);
            $this->saveExtra($client, $id, $variable, $locales, []);
            self::assertResponseIsSuccessful();
            self::assertSame([], array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable]['initialValue']);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, $previous);
        }
    }

    public function testExtraFileReplacementAndRemovalAreScopedAndRejectStaleChanges(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $suffix = strtolower(bin2hex(random_bytes(4)));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $fileVariable = 'qa_file_'.$suffix;
        $imageVariable = 'qa_image_'.$suffix;
        $textVariable = 'qa_text_'.$suffix;
        foreach ([$fileVariable => ExtraField::FIELD_TYPE_FILE, $imageVariable => ExtraField::FIELD_TYPE_FILE_IMAGE, $textVariable => ExtraField::FIELD_TYPE_TEXT] as $variable => $type) {
            $em->persist((new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType($type)->setVariable($variable)->setDisplayText($variable)->setDefaultValue('')->setFieldOrder(1)->setVisibleToSelf(true)->setChangeable(true));
        }
        $em->flush();
        $client->loginUser($this->getAdmin());
        $id = $this->createSyntheticCourse($client, 'QAEDIT'.strtoupper($suffix), ['extra_'.$textVariable => 'Keep unrelated text']);
        $initial = $this->readCourse($client, $id);
        $fields = array_column($initial['extraFields'], null, 'variable');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAALUlEQVR4nGNUaHBgoCVgoqnpoxaMWjBqwagFoxaMWjBqwagFoxaMWjBqARUBACr0ASCdAvrgAAAAAElFTkSuQmCC', true);
        self::assertIsString($png);
        foreach ([$fileVariable => ['qa.txt', 'First QA text', 'Second QA text'], $imageVariable => ['qa.png', $png, $png]] as $variable => [$name, $first, $second]) {
            self::assertFalse($fields[$variable]['readOnly']);
            self::assertSame([], $fields[$variable]['fileRevision']);
            $this->uploadExtra($client, $id, $variable, [], $name, $first);
            self::assertResponseIsSuccessful();
            $created = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
            self::assertCount(1, $created['fileRevision']);
            self::assertIsString($created['fileRevision'][0][1]);
            self::assertTrue($created['fileExists']);
            self::assertNotEmpty($created['initialValue']);
            $oldRevision = $created['fileRevision'];
            $this->saveExtra($client, $id, $variable, $oldRevision, ['extra_'.$variable.'_remove' => '1', 'extra_'.$textVariable => 'Unexpected write']);
            self::assertResponseStatusCodeSame(400);
            $this->uploadExtra($client, $id, $variable, $oldRevision, 'qa.pdf', '<html><script>alert(1)</script></html>');
            self::assertResponseStatusCodeSame(400);
            self::assertSame($oldRevision, array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable]['fileRevision']);
            $this->uploadExtra($client, $id, $variable, $oldRevision, $name, $second);
            self::assertResponseIsSuccessful();
            $replaced = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
            self::assertCount(1, $replaced['fileRevision']);
            self::assertSame($oldRevision[0][0], $replaced['fileRevision'][0][0]);
            self::assertNotSame($oldRevision[0][1], $replaced['fileRevision'][0][1]);
            self::assertTrue($replaced['fileExists']);
            $this->saveExtra($client, $id, $variable, $oldRevision, ['extra_'.$variable.'_remove' => '1']);
            self::assertResponseStatusCodeSame(409);
            self::assertSame($replaced['fileRevision'], array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable]['fileRevision']);
            $this->saveExtra($client, $id, $variable, $replaced['fileRevision'], ['extra_'.$variable.'_remove' => '1']);
            self::assertResponseIsSuccessful();
            $removed = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
            self::assertSame([], $removed['fileRevision']);
            self::assertFalse($removed['fileExists']);
            self::assertSame('', $removed['initialValue']);
        }
        $after = $this->readCourse($client, $id);
        self::assertSame($initial['course'], $after['course']);
        self::assertSame($initial['pictureRevision'], $after['pictureRevision']);
        self::assertSame('Keep unrelated text', array_column($after['extraFields'], null, 'variable')[$textVariable]['initialValue']);
    }

    public function testCoachEditsPreserveHiddenAssignmentsAndRejectConflictingRoles(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $setting = 'workflows.disabled_edit_session_coaches_course_editing_course';
        $settings = self::getContainer()->get(SettingsManager::class);
        $previous = $settings->getSetting($setting, true);
        $settings->updateSetting($setting, 'false');

        try {
            $suffix = strtoupper(bin2hex(random_bytes(4)));
            $client->loginUser($this->getAdmin());
            $id = $this->createSyntheticCourse($client, 'QACOACH'.$suffix);
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $course = $em->find(Course::class, $id);
            $url = $this->getAccessUrl();
            self::assertInstanceOf(Course::class, $course);
            self::assertInstanceOf(AccessUrl::class, $url);
            $other = (new AccessUrl())->setUrl('https://qa-coach-'.strtolower($suffix).'.example.org/')->setActive(1)->setCreator($this->getAdmin())->setSuperior($url);
            self::getContainer()->get(AccessUrlRepository::class)->create($other);
            $foreign = $this->createUser('qa_outside_'.$suffix, '', '', 'ROLE_TEACHER');
            $local = $this->createUser('qa_local_'.$suffix, '', '', 'ROLE_TEACHER');
            $student = $this->createUser('qa_member_'.$suffix, '', '', 'ROLE_TEACHER');
            self::assertInstanceOf(User::class, $foreign);
            self::assertInstanceOf(User::class, $local);
            self::assertInstanceOf(User::class, $student);
            $foreign->getPortals()->clear();
            $foreign->setCurrentUrl($other);
            $session = (new Session())->setTitle('QA scoped coaches '.$suffix)->addAccessUrl($url)->addCourse($course);
            $session->addUserInSession(Session::COURSE_COACH, $foreign);
            $session->addUserInCourse(Session::COURSE_COACH, $foreign, $course);
            $session->addUserInSession(Session::STUDENT, $student);
            $session->addUserInCourse(Session::STUDENT, $student, $course);
            $em->persist($session);
            $em->flush();
            $sessionId = (int) $session->getId();
            $localId = (int) $local->getId();
            $foreignId = (int) $foreign->getId();
            $studentId = (int) $student->getId();

            $sessions = array_column($this->readCourse($client, $id)['sessions'], null, 'id');
            self::assertSame([], $sessions[$sessionId]['coaches']);
            $this->saveCoaches($client, $id, $sessionId, [$foreignId], []);
            self::assertResponseStatusCodeSame(403);
            $this->saveCoaches($client, $id, $sessionId, [$localId], []);
            self::assertResponseIsSuccessful();
            $this->saveCoaches($client, $id, $sessionId, [], []);
            self::assertResponseStatusCodeSame(409);
            $this->saveCoaches($client, $id, $sessionId, [$studentId], [$localId]);
            self::assertResponseStatusCodeSame(409);
            $sessions = array_column($this->readCourse($client, $id)['sessions'], null, 'id');
            self::assertSame([$localId], array_column($sessions[$sessionId]['coaches'], 'id'));
            $this->saveCoaches($client, $id, $sessionId, [], [$localId]);
            self::assertResponseIsSuccessful();
            $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            foreach ([[$foreignId, Session::COURSE_COACH], [$studentId, Session::STUDENT]] as [$userId, $status]) {
                self::assertSame(1, (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?',
                    [$sessionId, $id, $userId, $status]
                ));
            }
            $sessions = array_column($this->readCourse($client, $id)['sessions'], null, 'id');
            self::assertSame([], $sessions[$sessionId]['coaches']);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, $previous);
        }
    }

    public function testRemovingSharedCoachPreservesOtherCourseAndGeneralRole(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $setting = 'workflows.disabled_edit_session_coaches_course_editing_course';
        $settings = self::getContainer()->get(SettingsManager::class);
        $previous = $settings->getSetting($setting, true);
        $settings->updateSetting($setting, 'false');

        try {
            $suffix = strtoupper(bin2hex(random_bytes(4)));
            $teacher = $this->createUser('qa_shared_coach_'.$suffix, '', '', 'ROLE_TEACHER');
            self::assertNotNull($teacher);
            $teacherId = (int) $teacher->getId();
            $client->loginUser($this->getAdmin());
            $first = $this->createSyntheticCourse($client, 'QAEDITA'.$suffix);
            $second = $this->createSyntheticCourse($client, 'QAEDITB'.$suffix);
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $teacher = $em->find(User::class, $teacherId);
            $courseA = $em->find(Course::class, $first);
            $courseB = $em->find(Course::class, $second);
            $url = $this->getAccessUrl();
            self::assertInstanceOf(User::class, $teacher);
            self::assertInstanceOf(Course::class, $courseA);
            self::assertInstanceOf(Course::class, $courseB);
            self::assertNotNull($url);
            $session = (new Session())->setTitle('QA shared coach '.$suffix)->addAccessUrl($url)->addCourse($courseA)->addCourse($courseB);
            $session->addUserInSession(Session::GENERAL_COACH, $teacher);
            $session->addUserInSession(Session::COURSE_COACH, $teacher);
            $session->addUserInCourse(Session::COURSE_COACH, $teacher, $courseA);
            $session->addUserInCourse(Session::COURSE_COACH, $teacher, $courseB);
            $em->persist($session);
            $em->flush();
            $sessionId = (int) $session->getId();

            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, 'true');
            self::assertSame([], $this->readCourse($client, $first)['sessions']);
            $this->saveCoaches($client, $first, $sessionId, [], [$teacherId]);
            self::assertResponseStatusCodeSame(403);
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, 'false');
            foreach ([$first => 1, $second => 0] as $id => $remaining) {
                $this->saveCoaches($client, $id, $sessionId, [], [$teacherId]);
                self::assertResponseIsSuccessful();
                $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
                self::assertSame($remaining, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$sessionId, $teacherId, Session::COURSE_COACH]));
                self::assertSame($remaining, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sessionId, $teacherId, Session::COURSE_COACH]));
                self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sessionId, $teacherId, Session::GENERAL_COACH]));
                self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sessionId, $id, $teacherId, Session::COURSE_COACH]));
            }
            $this->saveCoaches($client, $second, $sessionId, [], [$teacherId]);
            self::assertResponseStatusCodeSame(409);
            // A rejected transaction closes the entity manager. Read again before restoring settings.
            $sessions = array_column($this->readCourse($client, $second)['sessions'], null, 'id');
            self::assertSame([], $sessions[$sessionId]['coaches']);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, $previous);
        }
    }

    public function testCourseTagsAreSharedAndClearedOnlyForTheSelectedCourse(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $first = $this->createSyntheticCourse($client, 'QATAGA'.$suffix);
        $second = $this->createSyntheticCourse($client, 'QATAGB'.$suffix);
        $variable = 'qa_tags_'.strtolower($suffix);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $field = (new ExtraField())
            ->setItemType(ExtraField::COURSE_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_TAG)
            ->setVariable($variable)
            ->setDisplayText('QA tags')
            ->setDefaultValue('')
            ->setFieldOrder(1)
            ->setVisibleToSelf(false)
            ->setChangeable(true)
        ;
        $em->persist($field);
        $em->flush();
        $fieldId = $field->getId();
        $key = 'extra_'.$variable;
        foreach ([$first, $second] as $courseId) {
            $this->saveExtra($client, $courseId, $variable, [], [$key => ['Shared', 'Shared']]);
            self::assertResponseIsSuccessful();
            self::assertSame(['Shared'], array_column($this->readCourse($client, $courseId)['extraFields'], 'initialValue', 'variable')[$variable]);
        }
        $this->saveExtra($client, $first, $variable, [], []);
        self::assertResponseStatusCodeSame(409);
        $this->saveExtra($client, $first, $variable, ['Shared'], [$key => [str_repeat('x', 256)]]);
        self::assertResponseStatusCodeSame(400);
        $this->saveExtra($client, $first, $variable, ['Shared'], []);
        self::assertResponseIsSuccessful();
        self::assertSame([], array_column($this->readCourse($client, $first)['extraFields'], 'initialValue', 'variable')[$variable]);
        self::assertSame(['Shared'], array_column($this->readCourse($client, $second)['extraFields'], 'initialValue', 'variable')[$variable]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $tags = $em->getRepository(Tag::class)->findBy(['field' => $fieldId]);
        self::assertCount(1, $tags);
        self::assertSame(1, $tags[0]->getCount());
    }

    public function testCourseExtraValuesPreserveCommentsAndRejectPartialWrites(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $id = $this->createSyntheticCourse($client, 'QABATCH'.$suffix);
        $geo = 'qa_geo_'.strtolower($suffix);
        $flag = 'qa_flag_'.strtolower($suffix);
        $date = 'qa_date_'.strtolower($suffix);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $fields = [];
        foreach ([$geo => ExtraField::FIELD_TYPE_GEOLOCALIZATION, $flag => ExtraField::FIELD_TYPE_CHECKBOX, $date => ExtraField::FIELD_TYPE_DATE] as $variable => $type) {
            $field = (new ExtraField())
                ->setItemType(ExtraField::COURSE_FIELD_TYPE)
                ->setValueType($type)
                ->setVariable($variable)
                ->setDisplayText($variable)
                ->setDefaultValue('')
                ->setFieldOrder(1)
                ->setChangeable(true)
            ;
            $em->persist($field);
            $fields[$variable] = $field;
        }
        $row = (new ExtraFieldValues())->setField($fields[$geo])->setItemId($id)->setFieldValue('Lima')->setComment('Keep me');
        $em->persist($row);
        $em->flush();
        $rowId = $row->getId();
        $payload = [
            'changed_fields' => [$geo, $flag, $date],
            'original' => json_encode([$geo => ['Lima'], $flag => '', $date => ''], JSON_THROW_ON_ERROR),
            'extra_'.$geo => 'Iquitos',
            'extra_'.$geo.'_coordinates' => '-3.75,-73.25',
            'extra_'.$flag => '1',
            'extra_'.$date => '2026-02-30',
        ];
        $url = '/admin/course-edit-extra-action/'.$id.'?cid=0&sid=0&gid=0';
        $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json'];
        $client->request('POST', $url, $payload, [], $headers);
        self::assertResponseStatusCodeSame(400);
        $payload['extra_'.$date] = '2026-02-28';
        $client->request('POST', $url, $payload, [], $headers);
        self::assertResponseIsSuccessful();
        $this->saveExtra($client, $id, $date, '2026-02-28', []);
        self::assertResponseIsSuccessful();
        $this->saveExtra($client, $id, $flag, '1', ['extra_'.$flag => '0']);
        self::assertResponseIsSuccessful();
        $values = array_column($this->readCourse($client, $id)['extraFields'], 'initialValue', 'variable');
        self::assertSame(['Iquitos', '-3.75,-73.25'], $values[$geo]);
        self::assertSame('0', $values[$flag]);
        self::assertSame('', $values[$date]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->find(ExtraFieldValues::class, $rowId);
        self::assertNotNull($stored);
        self::assertSame('Iquitos::-3.75,-73.25', $stored->getFieldValue());
        self::assertSame('Keep me', $stored->getComment());
    }

    public function testMissingChoicesKeepStoredCourseValuesReadOnly(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $id = $this->createSyntheticCourse($client, 'QAFIELD'.$suffix);
        $variable = 'qa_choices_'.strtolower($suffix);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $field = (new ExtraField())
            ->setItemType(ExtraField::COURSE_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_SELECT_MULTIPLE)
            ->setVariable($variable)
            ->setDisplayText('QA choices')
            ->setDefaultValue('')
            ->setFieldOrder(1)
            ->setVisibleToSelf(true)
            ->setChangeable(true)
        ;
        $em->persist($field);
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId($id)->setFieldValue('old'));
        $em->flush();

        $before = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
        self::assertTrue($before['readOnly']);
        self::assertSame('missing_options', $before['readOnlyReason']);
        self::assertSame(['old'], $before['initialValue']);
        $this->saveExtra($client, $id, $variable, $before['initialValue'], []);
        self::assertResponseStatusCodeSame(400);
        $after = array_column($this->readCourse($client, $id)['extraFields'], null, 'variable')[$variable];
        self::assertSame($before['initialValue'], $after['initialValue']);
    }

    public function testCatalogueShowsOnlyLocalClassesAndPreservesOutOfScopeLinks(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $id = $this->createSyntheticCourse($client, 'QACAT'.$suffix);
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $admin = $this->getAdmin();
        $other = (new AccessUrl())->setUrl('https://qa-cat-'.strtolower($suffix).'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($portal);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $course = $em->find(Course::class, $id);
        self::assertInstanceOf(Course::class, $course);
        $local = (new Usergroup())->setTitle('Local '.$suffix)->setCreator($admin)->addAccessUrl($portal);
        $foreign = (new Usergroup())->setTitle('Foreign '.$suffix)->setCreator($admin)->addAccessUrl($other);
        foreach ([$local, $foreign] as $group) {
            $em->persist($group);
            $em->persist((new CatalogueCourseRelAccessUrlRelUsergroup())->setCourse($course)->setAccessUrl($portal)->setUsergroup($group));
        }
        $em->flush();
        $localId = (int) $local->getId();
        $foreignId = (int) $foreign->getId();
        $data = $this->readCourse($client, $id);
        self::assertFalse($data['canEditCatalogue']);
        self::assertSame([$localId], $data['selectedGroups']);
        self::assertNotContains($foreignId, array_column($data['groups'], 'value'));

        $client->jsonRequest('POST', '/admin/course-edit-catalogue-action/'.$id.'?cid=0&sid=0&gid=0', [
            'groups' => [],
            'original' => [$localId],
            'global' => true,
            'originalGlobal' => $data['globalCatalogueEntry'],
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(403);
        $after = $this->readCourse($client, $id);
        self::assertFalse($after['canEditCatalogue']);
        self::assertSame([$localId], $after['selectedGroups']);
        self::assertSame($data['globalCatalogueEntry'], $after['globalCatalogueEntry']);
    }

    public function testForeignCourseAndSharedSessionCannotBeEditedThroughCurrentPortal(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.disabled_edit_session_coaches_course_editing_course', 'false');
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $client->loginUser($this->getAdmin());
        $localId = $this->createSyntheticCourse($client, 'QAEDITA'.$suffix);
        $foreignId = $this->createSyntheticCourse($client, 'QAEDITB'.$suffix);
        $url = $this->getAccessUrl();
        self::assertNotNull($url);
        $other = (new AccessUrl())->setUrl('https://qa-edit-'.strtolower($suffix).'.example.org/')->setActive(1)->setCreator($this->getAdmin())->setSuperior($url);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $local = $em->find(Course::class, $localId);
        $foreign = $em->find(Course::class, $foreignId);
        self::assertInstanceOf(Course::class, $local);
        self::assertInstanceOf(Course::class, $foreign);
        $foreign->getUrls()->clear();
        $foreign->addAccessUrl($other);
        $session = (new Session())->setTitle('QA shared session '.$suffix)->addAccessUrl($url)->addAccessUrl($other)->addCourse($local);
        $em->persist($session);
        $em->flush();
        $sessionId = (int) $session->getId();
        $client->request('GET', '/admin/course-edit-data/'.$foreignId);
        self::assertResponseStatusCodeSame(403);
        $this->update($client, $foreignId, ['title' => 'Denied'], ['title' => '']);
        self::assertResponseStatusCodeSame(403);
        $data = $this->readCourse($client, $localId);
        self::assertFalse($data['canPropagate']);
        self::assertSame([], $data['sessions']);
        $this->saveCoaches($client, $localId, $sessionId, [], []);
        self::assertResponseStatusCodeSame(403);
        $this->update($client, $localId, ['add_teachers_to_sessions_courses' => true], ['add_teachers_to_sessions_courses' => false]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($data['course'], $this->readCourse($client, $localId)['course']);
    }

    private function saveExtra(KernelBrowser $client, int $id, string $variable, mixed $original, array $values, array $files = []): void
    {
        $client->request('POST', '/admin/course-edit-extra-action/'.$id.'?cid=0&sid=0&gid=0', [
            'changed_fields' => [$variable],
            'original' => json_encode([$variable => $original], JSON_THROW_ON_ERROR),
            ...$values,
        ], $files, ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
    }

    private function uploadExtra(KernelBrowser $client, int $id, string $variable, array $revision, string $filename, string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qa-course-edit-');
        self::assertIsString($path);

        try {
            self::assertNotFalse(file_put_contents($path, $content));
            $file = new UploadedFile($path, $filename, null, null, true);
            $this->saveExtra($client, $id, $variable, $revision, [], ['extra_'.$variable => $file]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function saveCoaches(KernelBrowser $client, int $id, int $sessionId, array $coaches, array $original): void
    {
        $client->jsonRequest('POST', '/admin/course-edit-coaches-action/'.$id.'?cid=0&sid=0&gid=0', [
            'sessionId' => $sessionId,
            'coaches' => $coaches,
            'original' => $original,
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function configureCreation(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        foreach ([
            'course.course_creation_form_hide_course_code' => 'false',
            'course.allow_base_course_category' => 'false',
            'course.course_creation_form_set_course_category_mandatory' => 'false',
            'course.course_creation_form_set_extra_fields_mandatory' => '',
            'course.course_creation_user_course_extra_field_relation_to_prefill' => '',
            'course.course_creation_use_template' => '0',
            'course.show_course_duration' => 'true',
            'workflows.teacher_can_select_course_template' => 'false',
            'gradebook.gradebook_enable_grade_model' => 'false',
            'course.send_email_to_admin_when_create_course' => 'false',
        ] as $key => $value) {
            $settings->updateSetting($key, $value);
        }
    }

    private function createSyntheticCourse(KernelBrowser $client, string $code, array $overrides = []): int
    {
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $client->request('POST', '/admin/course-add-action?cid=0&sid=0&gid=0', array_replace([
            'title' => 'QA course '.$code,
            'visual_code' => $code,
            'course_language' => $data['defaultLanguage'],
            'visibility' => (string) Course::REGISTERED,
            'subscribe' => '0',
            'unsubscribe' => '1',
            'disk_quota' => '320',
            'exemplary_content' => '0',
        ], $overrides), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);

        return (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['courseId'];
    }

    private function readCourse(KernelBrowser $client, int $id): array
    {
        $client->request('GET', '/admin/course-edit-data/'.$id.'?cid=0&sid=0&gid=0');
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function update(KernelBrowser $client, int $id, array $changes, array $original): void
    {
        $client->jsonRequest('POST', '/admin/course-edit-action/'.$id.'?cid=0&sid=0&gid=0', ['changes' => $changes, 'original' => $original], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }
}
