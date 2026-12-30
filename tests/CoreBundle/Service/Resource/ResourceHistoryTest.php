<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\AiDocumentRecommendation;
use Chamilo\CoreBundle\Entity\Course;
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

    public function testPrivatePreviewSurvivesReloadWithoutChangingThePublishedSequence(): void
    {
        [$document, $file, $course] = $this->document();
        $record = new AiDocumentRecommendation(
            $document,
            $course,
            null,
            $this->getAdmin(),
            bin2hex(random_bytes(16)),
            'content_analyser',
            'test',
            (int) $file->getId(),
            hash('sha256', '<p>A</p>'),
            ['Improve'],
        );
        $this->em->persist($record);
        $this->em->flush();
        $record->setPreview($file, '<p>A</p>', '<p>B</p>', ['Improve']);
        $this->em->flush();
        $id = $record->getId();
        $this->em->clear();

        $record = $this->em->find(AiDocumentRecommendation::class, $id);
        self::assertInstanceOf(AiDocumentRecommendation::class, $record);
        $document = $record->getDocument();
        $file = $document->getResourceNode()->getFirstResourceFile();
        self::assertSame('preview', $record->getStatus());
        self::assertSame(['<p>A</p>', '<p>B</p>'], $record->readPreview($file));
        self::assertSame('<p>A</p>', $this->writer->readContent($document));
        $private = $this->revisions($file);
        self::assertCount(2, $private);
        foreach ($private as $snapshot) {
            self::assertNull($snapshot->getRevision());
            self::assertNotNull($this->em->getRepository(LogEntry::class)->findOneBy([
                'objectClass' => ResourceHistory::class,
                'objectId' => (string) $snapshot->getId(),
                'action' => 'create',
            ]));
        }

        $this->writer->writeContent($document, '<p>B</p>', $record->getOriginalSha256(), $record->markApplied(...));
        $this->writer->writeContent($document, '<p>A</p>', hash('sha256', '<p>B</p>'), $record->markRestored(...));
        $numbers = array_map(static fn (ResourceHistory $row): ?int => $row->getRevision(), $this->revisions($file));
        self::assertSame([1, 2, 3], array_values(array_filter($numbers)));
        self::assertSame('restored', $record->getStatus());
        $this->expectException(ConflictHttpException::class);
        self::getContainer()->get(ResourceHistoryService::class)->read($file, (int) $private[1]->getId());
    }

    public function testEachWriteLinksItsOwnAuditEntryAfterReload(): void
    {
        [$document, $file] = $this->document();
        $this->writer->writeContent($document, '<p>B</p>');
        $this->writer->writeContent($document, '<p>A</p>');
        $this->writer->writeEditorContent($document, '<p>C</p>', function (): void {
            $this->em->flush();
        });
        $rows = $this->revisions($file);
        self::assertCount(4, $rows);
        $this->em->clear();
        foreach ($rows as $row) {
            $entries = $this->em->getRepository(LogEntry::class)->findBy([
                'objectClass' => ResourceHistory::class,
                'objectId' => (string) $row->getId(),
                'action' => 'create',
            ]);
            self::assertCount(1, $entries);
            self::assertSame($row->getChecksum(), $entries[0]->getData()['checksum']);
            self::assertSame($row->getRevision(), $entries[0]->getData()['revision']);
        }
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
     * @return array{CDocument, ResourceFile, Course}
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

        return [$document, $file, $course];
    }

    /**
     * @return list<ResourceHistory>
     */
    private function revisions(ResourceFile $file): array
    {
        return $this->em->getRepository(ResourceHistory::class)->findBy(['file' => $file], ['revision' => 'ASC']);
    }
}
