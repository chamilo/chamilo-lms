<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\LearningPath\ScormRuntimeManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * Replacing a SCORM package is only possible through the API: a teacher of another course must not reach it.
 */
final class LearningPathScormUpdateApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private array $zipFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->zipFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testOnlyATeacherOfTheCourseOfThePathCanReplaceItsPackage(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $ownCourse = $this->createCourse('SCORM update own '.$suffix);
        $pathCourse = $this->createCourse('SCORM update target '.$suffix);
        $teacher = $this->createUser('scorm_update_teacher_'.$suffix);
        $ownCourse->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($ownCourse);
        $ownCid = (int) $ownCourse->getId();
        $pathCid = (int) $pathCourse->getId();

        $admin = $this->createClientWithCredentials($this->getUserToken());
        $imported = $admin->request('POST', '/api/learning_paths/scorm/import?cid='.$pathCid, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['package' => $this->package('Original')]],
        ])->toArray();
        self::assertResponseStatusCodeSame(201);
        $lpId = (int) $imported['items'][0]['id'];

        $foreignTeacher = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher));
        $foreignTeacher->request('POST', '/api/learning_paths/'.$lpId.'/scorm/update?cid='.$ownCid, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['package' => $this->package('Replaced from another course')]],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Original', $this->currentContent($lpId));

        $admin = $this->createClientWithCredentials($this->getUserToken([], true));
        $admin->request('POST', '/api/learning_paths/'.$lpId.'/scorm/update?cid='.$pathCid, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['package' => $this->package('Updated in its course')]],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('Updated in its course', $this->currentContent($lpId));
    }

    private function package(string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'scorm-update-');
        self::assertNotFalse($path);
        $this->zipFiles[] = $path;
        $manifest = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="qa" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
  <organizations default="org"><organization identifier="org"><title>SCORM update QA</title><item identifier="item" identifierref="resource"><title>QA page</title></item></organization></organizations>
  <resources><resource identifier="resource" type="webcontent" adlcp:scormtype="sco" href="index.html"><file href="index.html" /></resource></resources>
</manifest>
XML;
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        self::assertTrue($zip->addFromString('imsmanifest.xml', $manifest));
        self::assertTrue($zip->addFromString('index.html', $content));
        self::assertTrue($zip->close());

        return new UploadedFile($path, 'scorm-update.zip', 'application/zip', null, true);
    }

    private function currentContent(int $lpId): string
    {
        $em = $this->getEntityManager();
        $em->clear();
        $lp = $em->find(CLp::class, $lpId);
        self::assertInstanceOf(CLp::class, $lp);
        $path = self::getContainer()->get(ScormRuntimeManager::class)->resolveAssetFilePath($lp, 'index.html');

        return self::getContainer()->get(AssetRepository::class)->getFileSystem()->read($path);
    }
}
