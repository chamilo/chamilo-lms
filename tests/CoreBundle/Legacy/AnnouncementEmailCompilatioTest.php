<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AnnouncementEmail;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\Tests\ChamiloTestTrait;
use Compilatio;
use Doctrine\DBAL\Connection;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The announcement e-mail log and attachment lookup (inc/lib/AnnouncementEmail.php) and the Compilatio document id
 * lookup (inc/lib/Compilatio.php).
 */
final class AnnouncementEmailCompilatioTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/announcements/announcements.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        Container::getEntityManager()->clear();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function announcement(): int
    {
        $this->conn()->executeStatement("INSERT INTO c_announcement (title, content) VALUES ('ae_t', 'content')");

        return (int) $this->conn()->lastInsertId();
    }

    private function email(int $announcementId): AnnouncementEmail
    {
        $announcement = Container::getEntityManager()->find(CAnnouncement::class, $announcementId);
        self::assertInstanceOf(CAnnouncement::class, $announcement);

        return new AnnouncementEmail(['real_id' => 1, 'code' => 'AIACT'], 0, $announcement);
    }

    private function attachment(int $announcementId, string $filename): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_announcement_attachment (announcement_id, path, comment, size, filename) VALUES (?, ?, ?, 1, ?)',
            [$announcementId, 'p-'.$filename, 'c-'.$filename, $filename]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function emailSent(int $announcementId): ?int
    {
        $value = $this->conn()->fetchOne('SELECT email_sent FROM c_announcement WHERE iid = ?', [$announcementId]);

        return null === $value ? null : (int) $value;
    }

    public function testLogMailSentFlagsOnlyThatAnnouncement(): void
    {
        $announcement = $this->announcement();
        $other = $this->announcement();
        self::assertNotSame(1, $this->emailSent($announcement));

        $this->email($announcement)->logMailSent();

        self::assertSame(1, $this->emailSent($announcement));
        self::assertNotSame(1, $this->emailSent($other));
    }

    public function testAttachmentIsTheFirstFileOfThatAnnouncementOrEmpty(): void
    {
        $announcement = $this->announcement();
        $other = $this->announcement();
        $this->attachment($other, 'foreign.txt');
        self::assertSame([], $this->email($announcement)->attachment());

        $first = $this->attachment($announcement, 'first.txt');
        $this->attachment($announcement, 'second.txt');

        $row = $this->email($announcement)->attachment();

        self::assertSame('first.txt', $row['filename']);
        self::assertSame('p-first.txt', $row['path']);
        self::assertSame('c-first.txt', $row['comment']);
        self::assertSame($first, (int) $row['iid']);
    }

    public function testCompilatioIdIsTheStoredHashOfThatDocumentAndCourseOrZero(): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_plagiarism_compilatio_docs (c_id, document_id, compilatio_id) VALUES (1, 987001, ?), (2, 987001, ?), (1, 987002, ?)',
            [str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32)]
        );
        // The constructor needs the web service configured: only the lookup is under test.
        $compilatio = (new ReflectionClass(Compilatio::class))->newInstanceWithoutConstructor();

        self::assertSame(str_repeat('a', 32), $compilatio->getCompilatioId(987001, 1));
        self::assertSame(str_repeat('b', 32), $compilatio->getCompilatioId('987001', '2'));
        self::assertSame(str_repeat('c', 32), $compilatio->getCompilatioId(987002, 1));
        self::assertSame(0, $compilatio->getCompilatioId(987002, 2));
        self::assertSame(0, $compilatio->getCompilatioId(987999, 1));
    }
}
