<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use GradebookUtils;

/**
 * The public certificate search must not list users who hold no certificate.
 */
final class CertificateHolderSearchTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlyHoldersOfAPublishedCertificateAreKept(): void
    {
        require_once __DIR__.'/../../../public/main/gradebook/lib/GradebookUtils.php';
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());

        $course = $this->createCourse('certificate search course');
        $holder = $this->createUser('cert_holder');
        $unpublished = $this->createUser('cert_unpublished');
        $nobody = $this->createUser('cert_nobody');

        $category = (new GradebookCategory())
            ->setTitle('certificate search')
            ->setUser($this->getUser('admin'))
            ->setCourse($course)
            ->setGenerateCertificates(true)
            ->setWeight(100)
            ->setVisible(true)
        ;
        $em->persist($category);
        foreach ([[$holder, true], [$unpublished, false]] as [$user, $publish]) {
            $certificate = (new GradebookCertificate())
                ->setCategory($category)
                ->setUser($user)
                ->setScoreCertificate(100)
                ->setCreatedAt(new DateTime())
                ->setPublish($publish)
                ->setParent($user)
                ->setCreator($user)
            ;
            $em->persist($certificate);
        }
        $em->flush();

        $this->assertSame(
            [(int) $holder->getId()],
            GradebookUtils::filterCertificateHolderIds([$holder->getId(), $unpublished->getId(), $nobody->getId()])
        );
        $this->assertSame([], GradebookUtils::filterCertificateHolderIds([]));
    }
}
