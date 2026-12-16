<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CourseBundle\Repository\CDropboxFileRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The sent and received lists of the dropbox: each sent file lists the distinct names of its recipients (never the
 * uploader), a received file names its uploader. Raw fixtures in a made-up course id.
 */
final class CDropboxFileRepositoryRecipientsTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

    private const CID = 991001;

    private CDropboxFileRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repo = self::getContainer()->get(CDropboxFileRepository::class);
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function file(string $title, int $uploader, string $date, int $category = 0, int $session = 0): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_dropbox_file (c_id, uploader_id, filename, filesize, title, description, author, upload_date, last_upload_date, cat_id, session_id) VALUES (?, ?, ?, 10, ?, '', '', ?, ?, ?, ?)",
            [self::CID, $uploader, 'f_'.$title.'_'.getmypid().'_'.random_int(1, 999999), $title, $date, $date, $category, $session]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function person(int $file, int $user): void
    {
        $this->conn()->executeStatement('INSERT INTO c_dropbox_person (c_id, file_id, user_id) VALUES (?, ?, ?)', [self::CID, $file, $user]);
    }

    private function setName(int $userId, string $first, string $last): void
    {
        $this->conn()->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', [$first, $last, $userId]);
    }

    public function testSentFilesListTheirDistinctRecipientsButNeverTheUploader(): void
    {
        $up = $this->rawUser('dbup');
        $b = $this->rawUser('dbb');
        $c = $this->rawUser('dbc');
        $this->setName($up, 'Uploader', 'Up');
        $this->setName($b, 'Bea', 'Beta');
        $this->setName($c, 'Carl', '');
        $old = $this->file('old', $up, '2020-01-01 10:00:00');
        $new = $this->file('new', $up, '2021-01-01 10:00:00');
        $none = $this->file('alone', $up, '2019-01-01 10:00:00');
        $other = $this->file('folder', $up, '2022-01-01 10:00:00', 5);
        foreach ([$old, $new] as $file) {
            $this->person($file, $up);
            $this->person($file, $b);
        }
        $this->person($new, $c);
        $this->person($new, $c); // twice: still one name
        $this->person($other, $b);

        $rows = $this->repo->findSentByContextAndCategory(self::CID, 0, $up, 0);

        $this->assertSame(['new', 'old', 'alone'], array_column($rows, 'title'), 'Root files, newest upload first');
        $recipients = array_column($rows, 'recipients', 'title');
        $names = explode(', ', $recipients['new']);
        sort($names);
        $this->assertSame(['Bea Beta', 'Carl'], $names, 'Distinct, trimmed, the uploader excluded');
        $this->assertSame('Bea Beta', $recipients['old']);
        $this->assertSame('', $recipients['alone'], 'No recipient is an empty string');
        $this->assertSame(['folder'], array_column($this->repo->findSentByContextAndCategory(self::CID, 0, $up, 5), 'title'));
        $this->assertSame([], $this->repo->findSentByContextAndCategory(self::CID, 3, $up, 0), 'Another session');
        $this->assertSame([], $this->repo->findSentByContextAndCategory(self::CID, 0, $b, 0), 'Only the uploads of that user');
    }

    public function testReceivedFilesNameTheirUploader(): void
    {
        $up = $this->rawUser('dbup2');
        $me = $this->rawUser('dbme');
        $this->setName($up, 'Ula', 'Uploader');
        $file = $this->file('given', $up, '2020-02-02 10:00:00');
        $this->person($file, $me);

        $rows = $this->repo->findReceivedByContextAndCategory(self::CID, 0, $me, 0);

        $this->assertSame(['given'], array_column($rows, 'title'));
        $this->assertSame('Ula Uploader', $rows[0]['uploader']);
        $this->assertSame([], $this->repo->findReceivedByContextAndCategory(self::CID, 0, $up, 0));
    }
}
