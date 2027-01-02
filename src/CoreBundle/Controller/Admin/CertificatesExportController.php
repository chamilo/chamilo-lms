<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Gradebook\CertificatePdfExporter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Exception as CsvException;
use League\Csv\Reader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One PDF with the certificates that the users of a CSV file, given by their official code, have in a course.
 */
#[IsGranted('ROLE_ADMIN')]
final class CertificatesExportController extends AbstractController
{
    private const string PATH = '/admin/certificates-export-data';
    private const string CODE_COLUMN = 'official_code';
    private const int MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly CertificatePdfExporter $pdfExporter,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(self::PATH, name: 'admin_certificates_export_data', methods: ['GET'], priority: 10)]
    public function courses(): JsonResponse
    {
        $courses = $this->findCourses();

        return $this->json(['courses' => array_map(
            static fn (Course $course): array => ['value' => $course->getId(), 'label' => $course->getTitle()],
            $courses
        )]);
    }

    #[Route(self::PATH, name: 'admin_certificates_export', methods: ['POST'], priority: 10)]
    public function export(Request $request): Response
    {
        $course = $this->findCourses($request->request->getInt('course'))[0] ?? null;
        if (null === $course) {
            return $this->error('No results found');
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > self::MAX_BYTES) {
            return $this->error('Please select a file');
        }
        $officialCodes = $this->readOfficialCodes($file->getPathname());
        if ([] === $officialCodes) {
            return $this->error('Please verify your XML/CVS file');
        }

        set_time_limit(0);
        $pdf = $this->pdfExporter->export($this->findCertificates($course, $officialCodes), $request->getHost());
        if (null === $pdf) {
            return $this->error('No results found');
        }

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificates.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The courses of the portal, or only the one with that id.
     *
     * @return list<Course>
     */
    private function findCourses(?int $id = null): array
    {
        $url = $this->accessUrlHelper->getCurrent();
        if (!$url instanceof AccessUrl) {
            throw $this->createAccessDeniedException();
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Course::class, 'c')
            ->innerJoin('c.urls', 'portal')
            ->where('portal.url = :url')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('url', $url->getId())
            ->orderBy('c.title', 'ASC')
            ->addOrderBy('c.id', 'ASC')
        ;
        if (null !== $id) {
            $qb->andWhere('c.id = :id')->setParameter('id', $id);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<string>
     */
    private function readOfficialCodes(string $path): array
    {
        try {
            $reader = Reader::createFromPath($path);
            // Chamilo 1 separated the columns with ";".
            $header = implode('', $reader->setDelimiter("\x1F")->first());
            $reader->setDelimiter(str_contains($header, ';') ? ';' : ',');
            $reader->setHeaderOffset(0);
            $codes = [];
            foreach ($reader->getRecords() as $record) {
                $codes[] = trim((string) ($record[self::CODE_COLUMN] ?? ''));
            }
        } catch (CsvException) {
            return [];
        }

        return array_values(array_unique(array_filter($codes, static fn (string $code): bool => '' !== $code)));
    }

    /**
     * The certificates of the main gradebook of the course, out of any session.
     *
     * @param list<string> $officialCodes
     *
     * @return list<GradebookCertificate>
     */
    private function findCertificates(Course $course, array $officialCodes): array
    {
        $category = $this->entityManager->getRepository(GradebookCategory::class)->findOneBy(
            ['course' => $course, 'session' => null, 'parent' => null],
            ['id' => 'ASC']
        );
        if (null === $category) {
            return [];
        }

        return $this->entityManager->createQueryBuilder()
            ->select('certificate')
            ->from(GradebookCertificate::class, 'certificate')
            ->innerJoin('certificate.user', 'u')
            ->where('certificate.category = :category')
            ->andWhere('u.officialCode IN (:codes)')
            ->andWhere('u.active <> :deleted')
            ->setParameter('category', $category->getId())
            ->setParameter('codes', $officialCodes, ArrayParameterType::STRING)
            ->setParameter('deleted', User::SOFT_DELETED)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('certificate.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    private function error(string $message): JsonResponse
    {
        return $this->json(['error' => $this->translator->trans($message)], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
