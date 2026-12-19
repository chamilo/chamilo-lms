<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\Service\Document\CourseDocumentContentService;
use Chamilo\CoreBundle\Service\Resource\ResourceHistoryService;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Gedmo\Loggable\Entity\LogEntry;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ResourceHistoryTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private CourseDocumentContentService $writer;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $admin = $this->getAdmin();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'api', ['ROLE_ADMIN'])
        );
        $this->writer = self::getContainer()->get(CourseDocumentContentService::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testEditorAndSharedWriterKeepOneTimelineAndRestoreAsNewRevision(): void
    {
        [$document, $file] = $this->document();
        $this->writer->writeEditorContent($document, '<p>B</p>', function (): void {
            $this->em->flush();
        });
        $this->writer->writeContent($document, '<p>B</p>');
        $this->writer->writeContent($document, '<p>C</p>', hash('sha256', '<p>B</p>'));
        $rows = $this->revisions($file);
        self::assertCount(3, $rows);
        self::assertSame('<p>A</p>', $rows[0]->read($file));
        self::assertSame('<p>B</p>', $rows[1]->read($file));
        self::assertSame('<p>C</p>', $rows[2]->read($file));
        foreach ($rows as $row) {
            $log = $this->em->getRepository(LogEntry::class)->findOneBy([
                'objectClass' => ResourceHistory::class,
                'objectId' => (string) $row->getId(),
                'action' => 'create',
            ]);
            self::assertInstanceOf(LogEntry::class, $log);
            self::assertSame($row->getChecksum(), $log->getData()['checksum']);
            self::assertArrayNotHasKey('payload', $log->getData());
        }
        $this->writer->restoreRevision($document, (int) $rows[0]->getId(), hash('sha256', '<p>C</p>'), static fn (): bool => true);
        self::assertSame('<p>A</p>', $this->writer->readContent($document));
        self::assertCount(4, $this->revisions($file));
    }

    public function testHistoryIsScopedToOneFile(): void
    {
        [$document, $file] = $this->document();
        [, $other] = $this->document();
        $this->writer->writeContent($document, '<p>B</p>');
        $id = (int) $this->revisions($file)[0]->getId();
        $this->expectException(ConflictHttpException::class);
        self::getContainer()->get(ResourceHistoryService::class)->read($other, $id);
    }

    public function testRestoreRequiresToolAuthorization(): void
    {
        [$document, $file] = $this->document();
        $this->writer->writeContent($document, '<p>B</p>');
        $this->expectException(AccessDeniedException::class);
        $this->writer->restoreRevision($document, (int) $this->revisions($file)[0]->getId(), hash('sha256', '<p>B</p>'), static fn (): bool => false);
    }

    public function testRestoreRejectsStaleContent(): void
    {
        [$document, $file] = $this->document();
        $this->writer->writeContent($document, '<p>B</p>');

        try {
            $this->writer->restoreRevision($document, (int) $this->revisions($file)[0]->getId(), hash('sha256', '<p>A</p>'), static fn (): bool => true);
            self::fail('Stale restore was accepted.');
        } catch (ConflictHttpException) {
            self::assertSame('<p>B</p>', $this->writer->readContent($document));
        }
    }

    public function testFailureAfterFileWriteRestoresBytes(): void
    {
        [$document] = $this->document();

        try {
            $this->writer->writeEditorContent($document, '<p>B</p>', static function (): void {
                throw new RuntimeException('Simulated failure');
            });
            self::fail('The write did not fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Simulated failure', $error->getPrevious()?->getMessage());
            self::assertSame('<p>A</p>', $this->writer->readContent($document));
        }
    }

    /**
     * @return array{CDocument, ResourceFile}
     */
    private function document(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $course = $this->createCourse('History '.$suffix);
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('History '.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $repo->create($document);
        $repo->addFileFromString($document, $suffix.'.html', 'text/html', '<p>A</p>', true);
        $file = $document->getResourceNode()->getFirstResourceFile();
        self::assertInstanceOf(ResourceFile::class, $file);

        return [$document, $file];
    }

    /**
     * @return list<ResourceHistory>
     */
    private function revisions(ResourceFile $file): array
    {
        return $this->em->getRepository(ResourceHistory::class)->findBy(['file' => $file], ['revision' => 'ASC']);
    }
}
