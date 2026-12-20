<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * attachCorrectionToWork(): the correction upload of work/work_list_all.php (inc/ajax/work.ajax.php a=upload_correction_file).
 * It used to UPDATE c_student_publication.url_correction/title_correction, columns that no longer exist: a correction
 * is now a child resource of the work and the work keeps its name in extensions.
 */
final class W23WorkCorrectionTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var string[]
     */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $teacher = $this->createUser('w23wc-current');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($teacher, 'main', $teacher->getRoles())
        );
        if (!\function_exists('attachCorrectionToWork')) {
            require_once api_get_path(SYS_CODE_PATH).'work/work.lib.php';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'w23corr');
        file_put_contents($path, $content);
        $this->tmp[] = $path;

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }

    private function work(string $title): CStudentPublication
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('w23wc-'.$title);
        $teacher = $this->createUser('w23wc-t-'.$title);
        $work = (new CStudentPublication())
            ->setTitle($title)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setActive(1)
            ->addCourseLink($course, null)
        ;
        $em->persist($work);
        $em->flush();

        return $work;
    }

    private function correctionTitles(int $workNodeId): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT c.title FROM c_student_publication_correction c
             INNER JOIN resource_node n ON n.id = c.resource_node_id
             WHERE n.parent_id = ? ORDER BY c.id',
            [$workNodeId]
        );
    }

    public function testTheFileBecomesTheCorrectionOfThatWorkOnly(): void
    {
        $work = $this->work('w23a');
        $other = $this->work('w23b');
        $workId = (int) $work->getIid();
        $nodeId = (int) $work->getResourceNode()->getId();

        $this->assertTrue(attachCorrectionToWork($workId, $this->upload('fix.txt', 'corrected'), 'fix.txt'));

        $this->getEntityManager()->clear();
        $reloaded = $this->getEntityManager()->getRepository(CStudentPublication::class)->find($workId);
        $this->assertSame('fix.txt', $reloaded->getExtensions());
        $this->assertSame('fix.txt', $reloaded->getCorrectionTitle());
        $this->assertNotNull($reloaded->getCorrection());
        $this->assertSame(['fix.txt'], $this->correctionTitles($nodeId));
        $this->assertNull($this->getEntityManager()->getRepository(CStudentPublication::class)->find((int) $other->getIid())->getCorrection());
    }

    public function testANewCorrectionReplacesThePreviousOne(): void
    {
        $work = $this->work('w23c');
        $workId = (int) $work->getIid();
        $nodeId = (int) $work->getResourceNode()->getId();

        attachCorrectionToWork($workId, $this->upload('first.txt', 'one'), 'first.txt');
        $this->getEntityManager()->clear();
        attachCorrectionToWork($workId, $this->upload('second.txt', 'two'), 'second.txt');

        $this->assertSame(['second.txt'], $this->correctionTitles($nodeId), 'only one correction is kept');
        $this->getEntityManager()->clear();
        $this->assertSame('second.txt', $this->getEntityManager()->getRepository(CStudentPublication::class)->find($workId)->getExtensions());
    }

    public function testAnUnknownWorkIsRefused(): void
    {
        $this->assertFalse(attachCorrectionToWork(987654321, $this->upload('x.txt', 'x'), 'x.txt'));
    }
}
