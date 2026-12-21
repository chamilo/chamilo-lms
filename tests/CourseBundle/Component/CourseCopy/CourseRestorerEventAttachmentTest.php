<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCalendarEventAttachment;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A backup stores the attachment of a calendar event in the backup fields attachment_path,
 * attachment_filename and attachment_comment of the event, and the file under upload/calendar/
 * of the extracted backup. The restorer must recreate it from those fields only, and must never
 * read a file outside the extracted backup (the path comes from a user-supplied archive).
 */
final class CourseRestorerEventAttachmentTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/chamilo_evatt_'.uniqid('', true);
        mkdir($this->root.'/backup/upload/calendar', 0777, true);
        file_put_contents($this->root.'/backup/upload/calendar/agenda.pdf', 'legitimate');
        file_put_contents($this->root.'/secret.txt', 'database credentials');
    }

    protected function tearDown(): void
    {
        foreach ([$this->root.'/backup/upload/calendar/agenda.pdf', $this->root.'/secret.txt'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if ('' !== $this->root) {
            @rmdir($this->root.'/backup/upload/calendar');
            @rmdir($this->root.'/backup/upload');
            @rmdir($this->root.'/backup');
            @rmdir($this->root);
        }
        parent::tearDown();
    }

    public function testAttachmentOfTheBackupFieldsIsRestoredAndLinkedToTheEvent(): void
    {
        [$attachments, $sources, $event] = $this->restore('upload/calendar/agenda.pdf', 'Agenda.pdf', 'The agenda');

        $this->assertCount(1, $attachments);
        $this->assertSame('Agenda.pdf', $attachments[0]->getFilename());
        $this->assertSame('The agenda', $attachments[0]->getComment());
        $this->assertSame($event, $attachments[0]->getEvent());
        $this->assertSame([realpath($this->root.'/backup/upload/calendar/agenda.pdf')], $sources);
    }

    public function testFilenameDefaultsToTheBasenameOfThePath(): void
    {
        [$attachments] = $this->restore('upload/calendar/agenda.pdf', null, null);

        $this->assertCount(1, $attachments);
        $this->assertSame('agenda.pdf', $attachments[0]->getFilename());
        $this->assertSame('', $attachments[0]->getComment());
    }

    public function testTamperedAttachmentPathIsRefused(): void
    {
        [$attachments, $sources] = $this->restore('../secret.txt', 'secret.txt', 'x');

        $this->assertSame([], $attachments);
        $this->assertSame([], $sources);
    }

    public function testEventWithoutAttachmentFieldsRestoresNothing(): void
    {
        [$attachments, $sources] = $this->restore(null, null, null);

        $this->assertSame([], $attachments);
        $this->assertSame([], $sources);
    }

    /**
     * @return array{0: list<CCalendarEventAttachment>, 1: list<string>, 2: CCalendarEvent}
     */
    private function restore(?string $path, ?string $filename, ?string $comment): array
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $admin = $this->getAdmin();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        $course = $this->createCourse('Event attachment restore');
        $this->assertNotNull($course);

        $reflection = new ReflectionClass(CourseRestorer::class);
        $restorer = $reflection->newInstanceWithoutConstructor();
        $restorer->course = (object) ['backup_path' => $this->root.'/backup', 'destination_path' => 'x'];
        $destination = $reflection->getProperty('destination_course_id');
        $destination->setAccessible(true);
        $destination->setValue($restorer, (int) $course->getId());

        $raw = new stdClass();
        if (null !== $path) {
            $raw->attachment_path = $path;
        }
        if (null !== $filename) {
            $raw->attachment_filename = $filename;
        }
        if (null !== $comment) {
            $raw->attachment_comment = $comment;
        }

        $event = new CCalendarEvent();
        $persisted = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $o) use (&$persisted): void {
            $persisted[] = $o;
        });
        $sources = [];
        $repo = new class($sources) {
            /**
             * @param list<string> $sources
             */
            public function __construct(
                public array &$sources
            ) {}

            public function addFileFromPath(object $attachment, string $fileName, string $path): void
            {
                $this->sources[] = $path;
            }
        };

        $call = $reflection->getMethod('restoreEventAttachments');
        $call->setAccessible(true);
        $call->invoke($restorer, $raw, $event, $this->root.'/backup', $repo, $em);

        return [$persisted, $sources, $event];
    }
}
