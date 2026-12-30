<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Branch;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\GradeComponents;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class CourseAddControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdminCreationPersistsSelectionsAndInitializesCourseWithoutDemo(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $url = $this->getAccessUrl();
        $admin = $this->getAdmin();
        $teacher = $this->createUser('qa_admin_course_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        self::assertNotNull($url);
        self::assertNotNull($teacher);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $branch = (new Branch())->setTitle('QA branch '.$suffix)->setUrl($url);
        $room = (new Room())->setTitle('QA room '.$suffix)->setBranch($branch);
        $category = (new CourseCategory())->setTitle('QA category '.$suffix)->setCode('QACAT'.$suffix)->setTreePos(1)->addUrl($url);
        $child = (new CourseCategory())->setTitle('QA child '.$suffix)->setCode('QACHILD'.$suffix)->setTreePos(1)->setParent($category);
        $variable = 'qa_'.strtolower($suffix);
        $field = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType(1)->setVariable($variable)->setDisplayText('QA value')->setDefaultValue('')->setFieldOrder(1)->setVisibleToSelf(true)->setChangeable(true);
        $radioVariable = $variable.'_radio';
        $radioField = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_RADIO)->setVariable($radioVariable)->setDisplayText('QA radio')->setDefaultValue('')->setFieldOrder(2)->setVisibleToSelf(true)->setChangeable(true);
        foreach ([$branch, $room, $category, $child, $field, $radioField] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $roomId = $room->getId();
        $categoryId = $category->getId();
        $childId = $child->getId();
        $teacherId = $teacher->getId();
        $fieldId = $field->getId();
        $radioFieldId = $radioField->getId();
        $adminId = $admin->getId();
        $client->loginUser($admin);
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains($roomId, array_column($data['rooms'], 'value'));
        self::assertContains($categoryId, array_column($data['categories'], 'value'));
        self::assertContains($variable, array_column($data['extraFields'], 'variable'));
        $radioDefinition = array_column($data['extraFields'], null, 'variable')[$radioVariable];
        self::assertSame(['1', '0'], array_column($radioDefinition['options'], 'value'));
        self::assertSame('0', $radioDefinition['initialValue']);
        $code = 'QAADMIN'.$suffix;
        $this->post($client, $code, [
            'course_language' => $data['defaultLanguage'],
            'course_categories' => [$categoryId, $childId, $categoryId],
            'room_id' => $roomId,
            'course_teachers' => [$teacherId, $teacherId],
            'department_name' => 'QA department',
            'department_url' => 'https://example.org/department',
            'video_url' => 'https://example.org/video',
            'sticky' => '1',
            'duration' => '45',
            'extra_'.$variable => 'Persisted QA value',
            'extra_'.$radioVariable => '1',
        ]);
        self::assertResponseStatusCodeSame(201);
        $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $course = $em->find(Course::class, $result['courseId']);
        self::assertInstanceOf(Course::class, $course);
        self::assertSame($code, $course->getCode());
        self::assertSame($roomId, $course->getRoom()?->getId());
        self::assertEqualsCanonicalizing([$categoryId, $childId], $course->getCategories()->map(static fn (CourseCategory $item): int => $item->getId())->toArray());
        self::assertSame('QA department', $course->getDepartmentName());
        self::assertSame('https://example.org/department', $course->getDepartmentUrl());
        self::assertSame('https://example.org/video', $course->getVideoUrl());
        self::assertSame(320, $course->getDiskQuota());
        self::assertSame(Course::REGISTERED, $course->getVisibility());
        self::assertFalse($course->getSubscribe());
        self::assertTrue($course->getUnsubscribe());
        self::assertTrue($course->isSticky());
        self::assertSame(2700, $course->getDuration());
        $teachers = $course->getTeachersSubscriptions()->map(static fn ($relation): int => $relation->getUser()->getId())->toArray();
        self::assertCount(2, $teachers);
        self::assertContains($adminId, $teachers);
        self::assertContains($teacherId, $teachers);
        $value = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $fieldId, 'itemId' => $course->getId()]);
        self::assertInstanceOf(ExtraFieldValues::class, $value);
        self::assertSame('Persisted QA value', $value->getFieldValue());
        $radioValue = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $radioFieldId, 'itemId' => $course->getId()]);
        self::assertInstanceOf(ExtraFieldValues::class, $radioValue);
        self::assertSame('1', $radioValue->getFieldValue());
        self::assertGreaterThan(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM c_course_setting WHERE c_id = ?', [$course->getId()]));
        self::assertSame([], $this->courseResources($em, CQuiz::class, $course));
    }

    public function testExamplesArePublishedInTheNewCourseWithTheirDependencies(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->post($client, 'QADEMO'.strtoupper(bin2hex(random_bytes(5))), [
            'course_language' => $data['defaultLanguage'],
            'exemplary_content' => '1',
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['courseId'];
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $course = $em->find(Course::class, $id);
        self::assertInstanceOf(Course::class, $course);

        $events = $this->courseResources($em, CCalendarEvent::class, $course);
        self::assertCount(1, $events);
        self::assertCount(1, $events[0]->getResourceNode()->getResourceLinks());
        self::assertCount(2, $this->courseResources($em, CLink::class, $course));
        self::assertCount(1, $this->courseResources($em, CAnnouncement::class, $course));

        $quizzes = $this->courseResources($em, CQuiz::class, $course);
        self::assertCount(1, $quizzes);
        $relations = $em->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => $quizzes[0]]);
        self::assertCount(1, $relations);
        $question = $relations[0]->getQuestion();
        self::assertSame(2, (int) $question->getType());
        self::assertSame(10.0, (float) $question->getPonderation());
        $answers = $em->getRepository(CQuizAnswer::class)->findBy(['question' => $question], ['position' => 'ASC']);
        self::assertSame([0, 0, 1, 1], array_map(static fn (CQuizAnswer $answer) => $answer->getCorrect(), $answers));
        self::assertSame([-5.0, -5.0, 5.0, 5.0], array_map(static fn (CQuizAnswer $answer) => $answer->getPonderation(), $answers));
        $links = $em->getRepository(GradebookLink::class)->findBy(['course' => $course, 'resourceNode' => $quizzes[0]->getResourceNode()]);
        self::assertCount(1, $links);
        self::assertSame(1, $links[0]->getType());
        self::assertSame($course, $links[0]->getCategory()->getParent()?->getCourse());

        $forums = $this->courseResources($em, CForum::class, $course);
        self::assertCount(1, $forums);
        self::assertNotNull($forums[0]->getForumCategory());
        self::assertSame(1, $forums[0]->getForumThreads());
        self::assertSame(1, $forums[0]->getForumPosts());
        $post = $forums[0]->getForumLastPost();
        self::assertNotNull($post);
        self::assertSame($post, $post->getThread()?->getThreadLastPost());

        $files = [];
        foreach ($this->courseResources($em, CDocument::class, $course) as $document) {
            if ('file' !== $document->getFiletype()) {
                continue;
            }
            $node = $document->getResourceNode();
            self::assertNotNull($node->getFirstResourceFile());
            self::assertNotNull($node->getParent());
            self::assertSame($node->getParent(), $node->getResourceLinks()->first()->getParent()?->getResourceNode());
            $files[] = $document->getTitle();
        }
        self::assertContains('doubts.png', $files);
        self::assertContains('ListeningComprehension.mp3', $files);
        self::assertNotContains('default.html', $files);
    }

    public function testGeneratedCodeAndDuplicateRejectionDoNotRegisterTwice(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $admin = $this->getAdmin();
        $client->loginUser($admin);
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $code = 'P2F'.$suffix;
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $language = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['defaultLanguage'];
        $this->post($client, '', [
            'title' => 'P2F '.$suffix,
            'course_language' => $language,
            'course_teachers' => [],
            'gradebook_model_id' => '123456',
        ]);
        self::assertResponseStatusCodeSame(201);
        $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($code, $result['code']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $course = $em->find(Course::class, $result['courseId']);
        self::assertInstanceOf(Course::class, $course);
        self::assertCount(1, $course->getTeachersSubscriptions());
        self::assertTrue($course->getTeachersSubscriptions()->first()->isTutor());
        self::assertCount(1, $course->getUrls());
        self::assertSame(0, $em->getRepository(GradebookCategory::class)->count(['course' => $course]));
        self::assertSame(1, (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM c_course_setting WHERE c_id = ? AND variable = ?',
            [$course->getId(), 'introduction_position']
        ));

        self::assertSame(1, (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(DISTINCT g.iid) FROM c_group_category g INNER JOIN resource_link l ON l.resource_node_id = g.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL',
            [$course->getId()]
        ));

        $this->post($client, $code, ['course_language' => $language]);
        self::assertResponseStatusCodeSame(400);
        $error = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('creationUncertain', $error);
        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Course::class)->count(['code' => $code]));
    }

    public function testGradeModelWithoutDemoCreatesOneWeightedTree(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('gradebook.gradebook_enable_grade_model', 'true');
        $settings->updateSetting('gradebook.gradebook_default_weight', '80');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $code = 'QAMODEL'.strtoupper(bin2hex(random_bytes(5)));
        $model = (new GradeModel())->setTitle($code)->setDescription('QA model')->setDefaultLowestEvalExclude(false)->setDefaultExternalEval(false)->setDefaultExternalEvalPrefix('');
        $em->persist($model);
        foreach (['Quiz' => '25', 'Final' => '75'] as $name => $percentage) {
            $em->persist((new GradeComponents())->setGradeModel($model)->setTitle($name)->setAcronym($name)->setPercentage($percentage));
        }
        $em->flush();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains($model->getId(), array_column($data['gradeModels'], 'value'));
        $this->post($client, $code, [
            'course_language' => $data['defaultLanguage'],
            'gradebook_model_id' => (string) $model->getId(),
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['courseId'];
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $categories = $em->getRepository(GradebookCategory::class);
        $roots = $categories->findBy(['course' => $id, 'session' => null, 'parent' => null]);
        self::assertCount(1, $roots);
        self::assertSame($model->getId(), $roots[0]->getGradeModel()?->getId());
        self::assertSame(80.0, (float) $roots[0]->getWeight());
        $children = $categories->findBy(['parent' => $roots[0]], ['id' => 'ASC']);
        self::assertCount(2, $children);
        self::assertSame([20.0, 60.0], array_map(static fn (GradebookCategory $child): float => (float) $child->getWeight(), $children));
    }

    public function testCreationUsesServerDefaultsAndIgnoresHiddenAndUnrelatedFields(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $suffix = bin2hex(random_bytes(4));
        $fields = [];
        foreach (['hidden', 'locked', 'optional', 'flag', 'tags'] as $index => $name) {
            $type = match ($name) {
                'flag' => ExtraField::FIELD_TYPE_CHECKBOX,
                'tags' => ExtraField::FIELD_TYPE_TAG,
                default => ExtraField::FIELD_TYPE_TEXT,
            };
            $fields[$name] = (new ExtraField())
                ->setItemType(ExtraField::COURSE_FIELD_TYPE)
                ->setValueType($type)
                ->setVariable($name.'_'.$suffix)
                ->setDisplayText('QA '.$name)
                ->setDefaultValue('locked' === $name ? 'Server value' : '')
                ->setFieldOrder($index + 1)
                ->setVisibleToSelf('hidden' !== $name)
                ->setChangeable('locked' !== $name)
            ;
            $em->persist($fields[$name]);
        }
        $em->flush();
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $definitions = array_column($data['extraFields'], null, 'variable');
        self::assertArrayNotHasKey('hidden_'.$suffix, $definitions);
        self::assertTrue($definitions['locked_'.$suffix]['readOnly']);
        $code = 'QAFIELDS'.strtoupper($suffix);
        $this->post($client, $code, [
            'course_language' => $data['defaultLanguage'],
            'extra_hidden_'.$suffix => 'Ignored',
            'extra_locked_'.$suffix => 'Ignored',
            'extra_flag_'.$suffix => '0',
            'extra_tags_'.$suffix => ['First', 'Second', 'First'],
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['courseId'];
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $repository = $em->getRepository(ExtraFieldValues::class);
        foreach (['hidden' => null, 'locked' => 'Server value', 'optional' => null, 'flag' => '0'] as $name => $expected) {
            $rows = $repository->findBy(['itemId' => $id, 'field' => $fields[$name]->getId()]);
            self::assertCount(null === $expected ? 0 : 1, $rows);
            if (null !== $expected) {
                self::assertSame($expected, $rows[0]->getFieldValue());
            }
        }
        $links = $em->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $fields['tags']->getId(), 'itemId' => $id]);
        self::assertEqualsCanonicalizing(['First', 'Second'], array_map(static fn (ExtraFieldRelTag $link): string => $link->getTag()->getTag(), $links));
    }

    public function testInvalidTagsAreRejectedBeforeRegistration(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $suffix = bin2hex(random_bytes(4));
        $field = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TAG)->setVariable('qa_'.$suffix)->setDisplayText('QA tags')->setDefaultValue('')->setFieldOrder(1)->setVisibleToSelf(true)->setChangeable(true);
        $em->persist($field);
        $em->flush();
        $code = 'QATAGS'.strtoupper($suffix);
        $this->post($client, $code, ['extra_qa_'.$suffix => [str_repeat('a', 256)]]);
        self::assertResponseStatusCodeSame(400);
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Course::class)->findOneBy(['code' => $code]));
    }

    public function testInvalidSelectionAndUnsafeUrlAreRejectedBeforeCreation(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        foreach ([
            [403, ['room_id' => '2147483647']],
            [403, ['course_categories' => ['2147483647']]],
            [403, ['course_teachers' => ['2147483647']]],
            [400, ['video_url' => 'javascript:alert(1)']],
            [400, ['course_categories' => ['1x']]],
        ] as $index => [$status, $override]) {
            $code = 'QAREJECT'.$suffix.$index;
            $this->post($client, $code, ['course_language' => $data['defaultLanguage'], ...$override]);
            self::assertResponseStatusCodeSame($status);
            self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Course::class)->findOneBy(['code' => $code]));
        }
    }

    public function testForeignRoomAndCategoryAreRejected(): void
    {
        $client = self::createClient();
        $this->configureCreation();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $url = $this->getAccessUrl();
        self::assertNotNull($url);
        $other = (new AccessUrl())->setUrl('https://admin-course-'.strtolower($suffix).'.example.org/')->setActive(1)->setCreator($this->getAdmin())->setSuperior($url);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $branch = (new Branch())->setTitle('Foreign branch '.$suffix)->setUrl($other);
        $room = (new Room())->setTitle('Foreign room '.$suffix)->setBranch($branch);
        $category = (new CourseCategory())->setTitle('Foreign category '.$suffix)->setCode('QAFOR'.$suffix)->setTreePos(1)->addUrl($other);
        foreach ([$branch, $room, $category] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $roomId = $room->getId();
        $categoryId = $category->getId();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/course-add-data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotContains($roomId, array_column($data['rooms'], 'value'));
        self::assertNotContains($categoryId, array_column($data['categories'], 'value'));
        foreach ([['room_id' => $roomId], ['course_categories' => [$categoryId]]] as $index => $override) {
            $code = 'QAFORDENY'.$suffix.$index;
            $this->post($client, $code, ['course_language' => $data['defaultLanguage'], ...$override]);
            self::assertResponseStatusCodeSame(403);
            self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Course::class)->findOneBy(['code' => $code]));
        }
    }

    public function testTeacherAndStudentCannotUseAdministrativeCreation(): void
    {
        $client = self::createClient();
        $suffix = bin2hex(random_bytes(4));
        foreach (['ROLE_TEACHER', 'ROLE_STUDENT'] as $index => $role) {
            $user = $this->createUser('qa_admin_course_denied_'.$suffix.$index, '', '', $role);
            self::assertNotNull($user);
            $client->loginUser($user);
            $client->request('GET', '/admin/course-add-data');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/course-add-search-data?type=teachers&q=admin');
            self::assertResponseStatusCodeSame(403);
            $this->post($client, 'QADENIED'.$suffix.$index, []);
            self::assertResponseStatusCodeSame(403);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function courseResources(EntityManagerInterface $em, string $class, Course $course): array
    {
        return $em->getRepository($class)->createQueryBuilder('item')
            ->innerJoin('item.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'link')
            ->where('link.course = :course')
            ->andWhere('link.session IS NULL AND link.group IS NULL AND link.deletedAt IS NULL')
            ->setParameter('course', (int) $course->getId())
            ->getQuery()
            ->getResult()
        ;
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

    private function post(KernelBrowser $client, string $code, array $overrides): void
    {
        $client->request('POST', '/admin/course-add-action?cid=0&sid=0&gid=0', array_replace([
            'title' => 'QA administrative course '.$code,
            'visual_code' => $code,
            'course_language' => 'en_US',
            'visibility' => (string) Course::REGISTERED,
            'subscribe' => '0',
            'unsubscribe' => '1',
            'disk_quota' => '320',
            'exemplary_content' => '0',
        ], $overrides), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
    }
}
