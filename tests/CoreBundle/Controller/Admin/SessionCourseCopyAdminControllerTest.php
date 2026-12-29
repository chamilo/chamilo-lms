<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionCourseCopyAdminControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdministrativeCopyBetweenDifferentCoursesAndSessions(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $student = $this->createUser('qa05copy'.$suffix, '', '', 'ROLE_STUDENT');
            $manager = $this->createUser('qa05copymanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $source = $this->createCourse('QA05 copy source '.$suffix);
            $target = $this->createCourse('QA05 copy target '.$suffix);
            $origin = $this->createSession('QA05 copy origin '.$suffix);
            $destination = $this->createSession('QA05 copy destination '.$suffix);
            $another = $this->createSession('QA05 copy another '.$suffix);
            $shared = $this->createSession('QA05 copy shared '.$suffix);
            $foreign = (new AccessUrl())
                ->setUrl('https://qa05-copy-'.$suffix.'.example.org/')
                ->setActive(1)
                ->setCreator($admin)
                ->setSuperior($portal)
            ;
            self::getContainer()->get(AccessUrlRepository::class)->create($foreign);
            $origin->addCourse($source);
            $destination->addCourse($target);
            $another->addCourse($source);
            $shared->addCourse($target)->addAccessUrl($foreign);
            foreach ([$origin, $destination, $another, $shared] as $session) {
                $em->persist($session);
            }
            $terms = [];
            foreach (['selected' => $origin, 'unselected' => $origin, 'base' => null, 'outside' => $another] as $name => $session) {
                $term = (new CGlossary())->setTitle('QA05 '.$name.' '.$suffix)->setDescription('QA copy description');
                $term->setCreator($admin);
                $term->setParent($source);
                $term->addCourseLink($source, $session);
                $em->persist($term);
                $terms[$name] = $term;
            }
            $em->flush();
            $ids = array_map(static fn (CGlossary $term): int => (int) $term->getIid(), $terms);
            $client->loginUser($admin);
            $base = '/admin/session-course-copy-data';
            $query = '?cid=0&sid=0&gid=0';
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $options = array_column($this->data($client)['sessions'], null, 'id');
            self::assertTrue($options[$destination->getId()]['canReceive']);
            self::assertFalse($options[$shared->getId()]['canReceive']);
            $client->request('GET', $base.'/courses/'.$origin->getId().$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([(int) $source->getId()], array_column($this->data($client)['courses'], 'id'));
            $payload = [
                'originSessionId' => (int) $origin->getId(),
                'originCourseId' => (int) $source->getId(),
                'destinationSessionId' => (int) $destination->getId(),
                'destinationCourseId' => (int) $target->getId(),
                'onlySession' => true,
                'mode' => 'select_items',
                'resources' => [],
            ];
            $this->post($client, $base.'/preview'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            $groups = array_column($this->data($client)['tree'], null, 'type');
            $glossaryIds = array_column($groups['glossary']['items'], 'id');
            self::assertContains($ids['selected'], $glossaryIds);
            self::assertContains($ids['unselected'], $glossaryIds);
            self::assertNotContains($ids['base'], $glossaryIds);
            self::assertNotContains($ids['outside'], $glossaryIds);
            $this->post($client, $base.'/preview'.$query, array_replace($payload, ['onlySession' => false]), $server);
            self::assertResponseIsSuccessful();
            $groups = array_column($this->data($client)['tree'], null, 'type');
            self::assertContains($ids['base'], array_column($groups['glossary']['items'], 'id'));
            $this->post($client, $base.'/preview'.$query, array_replace($payload, ['destinationSessionId' => (int) $origin->getId()]), $server);
            self::assertResponseStatusCodeSame(422);
            $this->post($client, $base.'/preview'.$query, array_replace($payload, ['destinationCourseId' => (int) $source->getId()]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $base.'/preview'.$query, array_replace($payload, ['destinationSessionId' => (int) $shared->getId()]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $base.'/execute'.$query, array_replace($payload, ['resources' => ['glossary' => [$ids['outside'] => 1]]]), $server);
            self::assertResponseStatusCodeSame(422);
            $payload['resources'] = ['glossary' => [$ids['selected'] => 1]];
            $this->post($client, $base.'/execute'.$query, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $base.'/execute'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->data($client)['ok']);
            $repo = $em->getRepository(CGlossary::class);
            $assertCopiedGlossary = static function (string $title, int $courseId, int $sessionId, int $expected) use ($repo, $db): void {
                $matches = [];
                $contexts = [];

                foreach ($repo->findBy(['title' => $title]) as $item) {
                    $nodeId = $item->getResourceNode()?->getId();

                    $links = null === $nodeId ? [] : $db->fetchAllAssociative(
                        'SELECT c_id, session_id FROM resource_link WHERE resource_node_id = ? AND deleted_at IS NULL',
                        [$nodeId]
                    );

                    $contexts[] = [
                        'iid' => $item->getIid(),
                        'nodeId' => $nodeId,
                        'links' => $links,
                    ];

                    foreach ($links as $link) {
                        if ((int) $link['c_id'] === $courseId && (int) $link['session_id'] === $sessionId) {
                            $matches[] = $item->getIid();

                            break;
                        }
                    }
                }

                self::assertCount($expected, $matches, \sprintf(
                    'Glossary "%s" in course %d, session %d. Persisted contexts: %s',
                    $title,
                    $courseId,
                    $sessionId,
                    json_encode($contexts, JSON_THROW_ON_ERROR)
                ));
            };

            foreach ($terms as $name => $term) {
                $assertCopiedGlossary($term->getTitle(), (int) $target->getId(), (int) $destination->getId(), 'selected' === $name ? 1 : 0);
            }
            // Full copy of the session items into another session of the same base course.
            $full = array_replace($payload, [
                'destinationSessionId' => (int) $another->getId(),
                'destinationCourseId' => (int) $source->getId(),
                'mode' => 'full_copy',
                'resources' => [],
            ]);
            $this->post($client, $base.'/execute'.$query, $full, $server);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->data($client)['ok']);
            foreach (['selected', 'unselected', 'base'] as $name) {
                $assertCopiedGlossary($terms[$name]->getTitle(), (int) $source->getId(), (int) $another->getId(), 'base' === $name ? 0 : 1);
            }
            // The administrator is asked before the assessments of the destination, with their marks, are replaced.
            foreach (['Origin' => $origin, 'Destination' => $another] as $name => $session) {
                $category = (new GradebookCategory())->setTitle($name)->setCourse($em->find(Course::class, $source->getId()))->setSession($em->find(Session::class, $session->getId()))->setUser($em->find(User::class, $admin->getId()))->setWeight(100)->setVisible(true);
                $exam = (new GradebookEvaluation())->setTitle($name.' exam')->setCourse($category->getCourse())->setCategory($category)->setCreatedAt(new DateTime())->setWeight(100)->setMax(20)->setVisible(1)->setType('evaluation')->setLocked(0);
                $em->persist($category);
                $em->persist($exam);
            }
            $em->flush();
            $db->insert('gradebook_result', ['evaluation_id' => $exam->getId(), 'user_id' => $student->getId(), 'score' => 17, 'created_at' => '2026-05-05 10:00:00']);
            $exams = 'SELECT e.title FROM gradebook_evaluation e INNER JOIN gradebook_category c ON c.id = e.category_id WHERE c.session_id = ?';
            $this->post($client, $base.'/execute'.$query, $full, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(['Destination exam'], $db->fetchFirstColumn($exams, [$another->getId()]));
            $this->post($client, $base.'/execute'.$query, ['replaceGradebook' => true] + $full, $server);
            self::assertResponseIsSuccessful();
            self::assertSame(['Origin exam'], $db->fetchFirstColumn($exams, [$another->getId()]));
            // In another course, the learning path of the session brings the test and the image of its course with it.
            $course = $em->find(Course::class, $source->getId());
            $add = static function (AbstractResource $resource, ?Session $session) use ($em, $course, $admin): AbstractResource {
                $resource->setParent($course)->setCreator($em->find(User::class, $admin->getId()))->addCourseLink($course, $session);
                $em->persist($resource);
                $em->flush();

                return $resource;
            };
            $originSession = $em->find(Session::class, $origin->getId());
            $image = $add((new CDocument())->setTitle('qa05.png')->setFiletype('file'), null);
            self::getContainer()->get(CDocumentRepository::class)->addFileFromString($image, 'qa05.png', 'image/png', 'image', true);
            $address = self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($image->getResourceNode());
            $news = $add((new CAnnouncement())->setTitle('QA05 news')->setContent('<img src="'.$address.'">'), $originSession);
            $quiz = $add((new CQuiz())->setTitle('QA05 test'), null);
            $lesson = $add((new CLp())->setTitle('QA05 lesson')->setLpType(CLp::LP_TYPE), $originSession);
            $root = (new CLpItem())->setTitle('root')->setItemType('root')->setPath('root')->setLp($lesson);
            $em->persist($root);
            $em->persist((new CLpItem())->setTitle('Step')->setItemType('quiz')->setPath((string) $quiz->getResourceIdentifier())->setLp($lesson)->setParent($root));
            $em->flush();
            $em->refresh($lesson);
            $payload['resources'] = ['announcement' => [(string) $news->getResourceIdentifier() => 1], 'learnpath' => [(string) $lesson->getResourceIdentifier() => 1]];
            $this->post($client, $base.'/execute'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            $inTheTarget = static fn (string $select, string $table): mixed => $db->fetchOne(
                "SELECT $select FROM $table x INNER JOIN resource_link l ON l.resource_node_id = x.resource_node_id WHERE l.c_id = ? AND l.session_id = ? AND x.title LIKE 'qa05%'",
                [$target->getId(), $destination->getId()]
            );
            self::assertNotFalse($inTheTarget('x.iid', 'c_document'));
            self::assertStringNotContainsString($address, (string) $inTheTarget('x.content', 'c_announcement'));
            self::assertSame(
                (string) $inTheTarget('x.iid', 'c_quiz'),
                $db->fetchOne("SELECT path FROM c_lp_item WHERE item_type = 'quiz' AND lp_id = ?", [$inTheTarget('x.iid', 'c_lp')])
            );
            $client->loginUser($manager);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($student);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $em->clear();
        }
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
