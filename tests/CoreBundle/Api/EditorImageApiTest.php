<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CCourseDescriptionRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class EditorImageApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    /**
     * Refs #9810.
     */
    public function testPersonalImageIsUploadedFromACoursePage(): void
    {
        $ctx = $this->scene();

        $response = $this->uploadPersonalImage($ctx['teacher'], $ctx['teacher'], '?cid='.$ctx['course']->getId().'&sid=0&gid=0');

        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame([], $response->toArray()['resourceLinkListFromEntity'] ?? []);
    }

    public function testPersonalImageIsRefusedInTheFolderOfAnotherUser(): void
    {
        $ctx = $this->scene();

        $response = $this->uploadPersonalImage($ctx['teacher'], $ctx['base'], '?cid='.$ctx['course']->getId());

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testPersonalImageIsRefusedInTheCourseTree(): void
    {
        $ctx = $this->scene();

        $response = $this->uploadPersonalImage($ctx['teacher'], $ctx['course'], '?cid='.$ctx['course']->getId());

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * Refs #9811.
     */
    public function testGifIsServedAsStoredUnlessAnImageParameterIsGiven(): void
    {
        $ctx = $this->scene();
        $gif = $this->createPaletteGif();
        $url = $this->createImage($ctx['course'], $ctx['teacher'], ResourceLink::VISIBILITY_PUBLISHED, 'palette.gif', 'image/gif', $gif);
        $context = '?cid='.$ctx['course']->getId().'&sid=0&gid=0';

        $browser = self::createClient()->getKernelBrowser();
        $browser->loginUser($ctx['base']);

        $browser->request('GET', $url.$context);
        $this->assertSame(200, $browser->getResponse()->getStatusCode());
        $this->assertSame('image/gif', $browser->getResponse()->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $browser->getResponse()->headers->get('Content-Disposition'));
        $this->assertSame(hash('sha256', $gif), hash('sha256', $browser->getInternalResponse()->getContent()));

        $browser->request('GET', $url.$context.'&w=10');
        $this->assertSame(200, $browser->getResponse()->getStatusCode());
        $size = getimagesizefromstring($browser->getInternalResponse()->getContent());
        $this->assertIsArray($size);
        $this->assertSame(10, $size[0]);
    }

    /**
     * Refs #9194.
     */
    public function testSessionOnlyStudentSeesTheBaseCourseImageOfADescription(): void
    {
        $ctx = $this->scene();
        $url = $this->createImage($ctx['course'], $ctx['teacher'], ResourceLink::VISIBILITY_PUBLISHED);
        $src = $this->readDescriptionImageUrl($ctx, 'http://localhost'.$url.'?cid='.$ctx['course']->getId().'&sid=0&gid=0');

        $this->assertStringContainsString('sid='.$ctx['session']->getId(), $src);
        $this->assertSame(200, $this->viewStatus($ctx['student'], $src));
    }

    public function testImageHiddenInTheBaseCourseStaysHiddenInTheSession(): void
    {
        $ctx = $this->scene();
        $url = $this->createImage($ctx['course'], $ctx['teacher'], ResourceLink::VISIBILITY_DRAFT);
        $src = $this->readDescriptionImageUrl($ctx, $url.'?cid='.$ctx['course']->getId());

        $this->assertStringContainsString('sid='.$ctx['session']->getId(), $src);
        $this->assertSame(403, $this->viewStatus($ctx['student'], $src));
    }

    public function testUrlsOfOtherContextsAreNotChanged(): void
    {
        $ctx = $this->scene();
        $cid = $ctx['course']->getId();

        foreach ([
            '/r/document/files/a/view?cid='.($cid + 1).'&sid=0',
            '/r/document/files/a/view?cid='.$cid.'&sid=999999',
            '/r/document/files/a/view',
            'https://example.org/r/document/files/a/view?cid='.$cid.'&sid=0',
        ] as $url) {
            $this->assertSame($url, $this->readDescriptionImageUrl($ctx, $url));
        }
    }

    private function uploadPersonalImage(User $user, Course|User $parent, string $query): ResponseInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, base64_decode(self::PNG));

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', '/api/personal_files'.$query, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => [
                'parameters' => [
                    'title' => 'pasted.png',
                    'filetype' => 'file',
                    'parentResourceNodeId' => $parent->getResourceNode()->getId(),
                ],
                'files' => ['uploadFile' => new UploadedFile($path, 'pasted.png', 'image/png', null, true)],
            ],
        ]);
    }

    private function createImage(
        Course $course,
        User $creator,
        int $visibility,
        string $name = 'image.png',
        string $mimeType = 'image/png',
        ?string $content = null,
    ): string {
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($name)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course, null, null, $visibility)
        ;
        $repo->create($document);
        $repo->addFileFromString($document, $name, $mimeType, $content ?? (string) base64_decode(self::PNG));
        $repo->update($document);

        return $repo->getResourceFileUrl($document);
    }

    private function createPaletteGif(): string
    {
        $image = imagecreate(40, 20);
        imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 5, 5, 20, 15, (int) imagecolorallocate($image, 201, 13, 47));
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }

    /**
     * @param array{course: Course, session: Session, teacher: User, student: User, base: User} $ctx
     */
    private function readDescriptionImageUrl(array $ctx, string $url): string
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $ctx['course']->getId());
        $repo = self::getContainer()->get(CCourseDescriptionRepository::class);
        $description = (new CCourseDescription())
            ->setTitle('Description')
            ->setContent('<p><img src="'.htmlspecialchars($url).'" alt="base"></p>')
            ->setDescriptionType(CCourseDescription::TYPE_CUSTOM)
            ->setParent($course)
            ->setCreator($em->find(User::class, $ctx['teacher']->getId()))
            ->addCourseLink($course)
        ;
        $repo->create($description);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))->request(
            'GET',
            '/api/course-description/list?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId(),
        );
        $this->assertSame(200, $response->getStatusCode());

        $items = array_column($response->toArray()['items'], 'content', 'iid');
        $this->assertSame(1, preg_match('/src="([^"]+)"/', $items[$description->getIid()], $matches));

        return html_entity_decode($matches[1]);
    }

    private function viewStatus(User $user, string $url): int
    {
        $browser = self::createClient()->getKernelBrowser();
        $browser->loginUser($user);
        $browser->request('GET', $url);

        return $browser->getResponse()->getStatusCode();
    }

    /**
     * @return array{course: Course, session: Session, teacher: User, student: User, base: User}
     */
    private function scene(): array
    {
        $x = bin2hex(random_bytes(3));
        $course = $this->createCourse('Editor image '.$x);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('ed_t'.$x);
        $student = $this->createUser('ed_s'.$x);
        $base = $this->createUser('ed_b'.$x);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($base);
        $session = $this->createSession('Editor image '.$x);
        $session->addCourse($course);
        $repo = self::getContainer()->get(SessionRepository::class);
        $repo->update($session);
        $repo->addUserInCourse(Session::STUDENT, $student, $course, $session);
        $repo->addUserInCourse(Session::COURSE_COACH, $teacher, $course, $session);
        $repo->update($session);

        return ['course' => $course, 'session' => $session, 'teacher' => $teacher, 'student' => $student, 'base' => $base];
    }
}
