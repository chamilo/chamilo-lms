<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SystemTemplate;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Repository\SystemTemplateRepository;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookScoreCalculator;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Writer\PngWriter;
use IntlDateFormatter;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const DATE_ATOM;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PATHINFO_FILENAME;

final readonly class GradebookCertificateGenerator
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GradebookScoreCalculator $scoreCalculator,
        private GradebookCertificateRepository $certificateRepository,
        private CDocumentRepository $documentRepository,
        private SystemTemplateRepository $systemTemplateRepository,
        private SettingsManager $settingsManager,
        private CourseSettingPolicyManager $courseSettingPolicyManager,
        private PluginHelper $pluginHelper,
        private GradebookSkillAwarder $skillAwarder,
        private LegacyGradebookCertificateBridge $legacyCertificateBridge,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    public function usesCustomCertificate(Course $course): bool
    {
        if (!$this->pluginHelper->isPluginEnabled('CustomCertificate')) {
            return false;
        }

        return $this->isCourseSettingEnabled($course, 'customcertificate_course_enable')
            || $this->isCourseSettingEnabled($course, 'use_certificate_default');
    }

    /**
     * @return array{eligible: bool, score: float, minimumScore: float, reason: string}
     */
    public function getAcademicEligibility(
        GradebookCategory $category,
        User $user,
        Course $course,
        ?Session $session,
    ): array {
        $result = $this->scoreCalculator->calculateCategory($category, $user, $course, $session);
        $score = null !== $result['percentage'] ? round((float) $result['percentage'], 2) : 0.0;
        $minimumScore = (float) ($category->getCertifMinScore() ?? 0);

        if ($minimumScore > 0.0 && $score < $minimumScore) {
            return [
                'eligible' => false,
                'score' => $score,
                'minimumScore' => $minimumScore,
                'reason' => 'The learner has not reached the minimum certificate score.',
            ];
        }

        if (!$this->meetsEvaluationMinimumScores($category, $user)) {
            return [
                'eligible' => false,
                'score' => $score,
                'minimumScore' => $minimumScore,
                'reason' => 'The learner has not reached all required evaluation minimum scores.',
            ];
        }

        return [
            'eligible' => true,
            'score' => $score,
            'minimumScore' => $minimumScore,
            'reason' => '',
        ];
    }

    /**
     * @return array{eligible: bool, score: float, minimumScore: float, reason: string}
     */
    public function getEligibility(
        GradebookCategory $category,
        User $user,
        Course $course,
        ?Session $session,
    ): array {
        $eligibility = $this->getAcademicEligibility($category, $user, $course, $session);
        if (!$eligibility['eligible']) {
            return $eligibility;
        }

        if (!$category->getGenerateCertificates()) {
            return [
                'eligible' => false,
                'score' => $eligibility['score'],
                'minimumScore' => $eligibility['minimumScore'],
                'reason' => 'Certificate generation is disabled for this Gradebook category.',
            ];
        }

        return $eligibility;
    }

    public function generate(
        GradebookCategory $category,
        User $user,
        Course $course,
        ?Session $session,
        ?User $creator = null,
    ): GradebookCertificate {
        $eligibility = $this->getEligibility($category, $user, $course, $session);
        if (!$eligibility['eligible']) {
            throw new RuntimeException($eligibility['reason']);
        }

        $template = $this->getTemplateHtml($category);
        if ('' === trim($template)) {
            throw new RuntimeException('The certificate template could not be loaded.');
        }

        if ($this->requiresLegacyTemplateCompatibility($template)) {
            return $this->legacyCertificateBridge->generate($category, $user, $creator);
        }

        $this->skillAwarder->award($category, $user, $course, $session);

        $existing = $this->certificateRepository->getCertificateByUserId(
            (int) $category->getId(),
            (int) $user->getId(),
        );
        $issuedAt = $existing instanceof GradebookCertificate ? $existing->getCreatedAt() : new DateTime();

        $initialHtml = $this->renderTemplate(
            $template,
            $category,
            $user,
            $course,
            $session,
            $eligibility['score'],
            $issuedAt,
            '',
            $existing instanceof GradebookCertificate ? $existing->getExpiryDate() : null,
        );

        $certificate = $this->certificateRepository->upsertCertificateResource(
            (int) $category->getId(),
            (int) $user->getId(),
            $eligibility['score'],
            $initialHtml,
        );

        $summary = $this->normalizeCertificate($certificate, false);
        $viewUrl = (string) ($summary['viewUrl'] ?? '');
        $finalHtml = $this->renderTemplate(
            $template,
            $category,
            $user,
            $course,
            $session,
            $eligibility['score'],
            $certificate->getCreatedAt(),
            $viewUrl,
            $certificate->getExpiryDate(),
        );

        return $this->certificateRepository->upsertCertificateResource(
            (int) $category->getId(),
            (int) $user->getId(),
            $eligibility['score'],
            $finalHtml,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCertificateSummary(
        GradebookCategory $category,
        User $user,
        bool $hideDownload,
    ): ?array {
        $certificate = $this->certificateRepository->getCertificateByUserId(
            (int) $category->getId(),
            (int) $user->getId(),
        );

        return $certificate instanceof GradebookCertificate
            ? $this->normalizeCertificate($certificate, $hideDownload)
            : null;
    }

    /**
     * @return array{id: int, title: string, system: bool, attachedDocumentId: int|null, fallback: bool}|null
     */
    public function getTemplateSummary(GradebookCategory $category): ?array
    {
        $document = $category->getDocument();
        $attachedDocumentId = $document instanceof CDocument ? (int) $document->getIid() : null;

        if ($document instanceof CDocument && null !== $this->getDocumentTemplateHtml($category, $document, false)) {
            return [
                'id' => (int) $document->getIid(),
                'title' => $document->getTitle(),
                'system' => false,
                'attachedDocumentId' => (int) $document->getIid(),
                'fallback' => false,
            ];
        }

        $systemTemplate = $this->systemTemplateRepository->findDefaultCertificateTemplate();
        if ($systemTemplate instanceof SystemTemplate && '' !== trim((string) $systemTemplate->getContent())) {
            return [
                'id' => 0,
                'title' => $systemTemplate->getTitle(),
                'system' => true,
                'attachedDocumentId' => $attachedDocumentId,
                'fallback' => null !== $attachedDocumentId,
            ];
        }

        $fallback = $this->projectDir.'/public/main/gradebook/certificate_template/template.html';
        if (!is_file($fallback)) {
            return null;
        }

        return [
            'id' => 0,
            'title' => $this->translator->trans('Default certificate'),
            'system' => true,
            'attachedDocumentId' => $attachedDocumentId,
            'fallback' => null !== $attachedDocumentId,
        ];
    }

    /**
     * Restores the legacy first-visit behaviour: when a course's Gradebook category has no
     * certificate document attached yet, duplicate the platform's default template
     * (public/main/gradebook/certificate_template/template.html) into the course's
     * /certificates folder and attach it — exactly what the pre-Vue gradebook table page did
     * via DocumentManager::generateDefaultCertificate() as a side effect of rendering. The
     * modern document-management UI (filetype=certificate) has no equivalent trigger, so a
     * category with no document attached stays empty forever without this.
     *
     * No-op, returning the existing document, when one is already attached — matching the
     * legacy function's own guard (get_default_certificate_id() short-circuit).
     *
     * With $source (the base course's certificate, when a session copies its gradebook), the
     * copy takes that document's content instead of the platform template, as the legacy
     * function did with $fromBaseCourse.
     */
    public function createDefaultCertificateDocument(
        GradebookCategory $category,
        Course $course,
        ?Session $session,
        User $creator,
        ?CDocument $source = null,
    ): CDocument {
        $existing = $category->getDocument();
        if ($existing instanceof CDocument) {
            return $existing;
        }

        $html = $source instanceof CDocument ? $this->documentRepository->getResourceFileContent($source) : '';
        if ('' === trim($html)) {
            $html = $this->getDefaultTemplateHtml();
        }

        $title = $this->translator->trans('Default certificate');
        $uploaded = CreateUploadedFileHelper::fromString($title.'.html', 'text/html', $html);

        $documentsRoot = $this->documentRepository->ensureCourseDocumentsRootNode($course);
        $certificatesFolder = $this->documentRepository->ensureFolder(
            $course,
            $documentsRoot,
            'certificates',
            ResourceLink::VISIBILITY_PENDING,
            $session,
        );

        $resourceNode = $this->documentRepository->createFileInFolder(
            $course,
            $certificatesFolder,
            $uploaded,
            '',
            ResourceLink::VISIBILITY_PENDING,
            $session,
            null,
            'certificate',
        );

        /** @var CDocument|null $document */
        $document = $this->entityManager->getRepository(CDocument::class)->findOneBy(['resourceNode' => $resourceNode]);
        if (!$document instanceof CDocument) {
            throw new RuntimeException('The default certificate document could not be created.');
        }

        // Explicit, rather than relying on createFileInFolder()'s own api_get_user_entity()
        // fallback: a caller outside a web session (e.g. a future CLI/batch caller) would
        // otherwise hit the same "no Security token to stamp a creator" failure already seen
        // and fixed for achievement-certificate generation.
        $document->setCreator($creator);
        $category->setDocument($document);
        $this->entityManager->flush();

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeCertificate(GradebookCertificate $certificate, bool $hideDownload): array
    {
        $path = trim((string) $certificate->getPathCertificate());
        $hash = pathinfo(basename($path), PATHINFO_FILENAME);
        if (1 !== preg_match('/^[A-Za-z0-9_-]+$/', $hash)) {
            $hash = '';
        }

        $expiryDate = $certificate->getExpiryDate();
        $validityPeriod = (int) ($certificate->getCategory()?->getCertificateValidityPeriod() ?? 0);
        $today = new DateTime('today', new DateTimeZone('UTC'));
        $daysUntilExpiry = null !== $expiryDate
            ? (int) $today->diff($expiryDate)->format('%r%a')
            : null;

        return [
            'id' => (int) $certificate->getId(),
            'score' => $certificate->getScoreCertificate(),
            'issuedAt' => $certificate->getCreatedAt()->format(DATE_ATOM),
            'publish' => $certificate->getPublish(),
            'viewUrl' => '' !== $hash ? '/certificates/'.rawurlencode($hash).'.html' : '',
            'downloadUrl' => '' !== $hash && !$hideDownload
                ? '/certificates/'.rawurlencode($hash).'.pdf'
                : '',
            'expiryDate' => $expiryDate?->format('Y-m-d'),
            'expiryLocked' => $validityPeriod > 0,
            'daysUntilExpiry' => $daysUntilExpiry,
            'expiryStatus' => match (true) {
                null === $expiryDate => 'none',
                $daysUntilExpiry < 0 => 'expired',
                default => 'valid',
            },
        ];
    }

    /**
     * Row of a certificate list. It carries a "session" key for a session certificate.
     *
     * @param array<string, mixed> $summary
     *
     * @return array<string, mixed>
     */
    public function normalizeCertificateRow(
        GradebookCertificate $certificate,
        GradebookCategory $category,
        array $summary,
    ): array {
        $course = $category->getCourse();
        $row = [
            'id' => (int) $certificate->getId(),
            'course' => [
                'id' => (int) $course->getId(),
                'code' => (string) $course->getCode(),
                'title' => (string) $course->getTitle(),
            ],
            'score' => (float) $certificate->getScoreCertificate(),
            'issuedAt' => $certificate->getCreatedAt()->format(DATE_ATOM),
            'certificate' => $summary,
        ];

        $session = $category->getSession();
        if (null === $session) {
            return $row;
        }

        $row['session'] = [
            'id' => (int) $session->getId(),
            'title' => (string) $session->getTitle(),
        ];
        $row['certificate']['downloadUrl'] = '';

        return $row;
    }

    /**
     * Whether the user is subscribed to the course of the category, or to its session course.
     */
    public function isUserSubscribedToCategory(User $user, GradebookCategory $category): bool
    {
        $session = $category->getSession();
        if (null === $session) {
            return null !== $this->entityManager->getRepository(CourseRelUser::class)->findOneBy([
                'course' => $category->getCourse(),
                'user' => $user,
            ]);
        }

        return null !== $this->entityManager->getRepository(SessionRelCourseRelUser::class)->findOneBy([
            'course' => $category->getCourse(),
            'session' => $session,
            'user' => $user,
        ]);
    }

    /**
     * Whether the platform and the course of the certificate allow public certificates.
     */
    public function canBePublished(GradebookCertificate $certificate): bool
    {
        $course = $certificate->getCategory()?->getCourse();

        return $course instanceof Course
            && 'true' === (string) $this->settingsManager->getSetting('certificate.allow_public_certificates', true)
            && $this->isPublicCertificateEnabledForCourse($course);
    }

    public function isPublicCertificateEnabledForCourse(Course $course): bool
    {
        $settings = $this->entityManager->getRepository(CCourseSetting::class)->findBy(
            [
                'cId' => (int) $course->getId(),
                'variable' => 'allow_public_certificates',
            ],
            ['iid' => 'ASC'],
        );

        $courseValue = null;
        foreach ($settings as $setting) {
            if ($setting instanceof CCourseSetting && null !== $setting->getValue()
                && '-1' !== $setting->getValue()) {
                $courseValue = $setting->getValue();

                break;
            }
        }

        // Historically, a missing course override leaves public certificates enabled.
        $value = strtolower(trim((string) $this->courseSettingPolicyManager->effectiveValue(
            'allow_public_certificates',
            $courseValue,
            '1',
        )));

        return !\in_array($value, ['', '0', 'false', 'no', 'off'], true);
    }

    private function meetsEvaluationMinimumScores(GradebookCategory $category, User $user): bool
    {
        foreach ($category->getEvaluations() as $evaluation) {
            if (!$evaluation instanceof GradebookEvaluation || null === $evaluation->getMinScore()) {
                continue;
            }

            $result = $this->scoreCalculator->calculateEvaluation($evaluation, $user);
            if (null === $result['score'] || (float) $result['score'] < (float) $evaluation->getMinScore()) {
                return false;
            }
        }

        return true;
    }

    private function getTemplateHtml(GradebookCategory $category): string
    {
        $document = $category->getDocument();
        if ($document instanceof CDocument) {
            $documentHtml = $this->getDocumentTemplateHtml($category, $document);
            if (null !== $documentHtml) {
                return $documentHtml;
            }
        }

        $systemTemplate = $this->systemTemplateRepository->findDefaultCertificateTemplate();
        if ($systemTemplate instanceof SystemTemplate) {
            $content = trim((string) $systemTemplate->getContent());
            if ('' !== $content) {
                return $this->ensureDefaultCertificateQrPlaceholder($content);
            }
        }

        $fallback = $this->projectDir.'/public/main/gradebook/certificate_template/template.html';
        if (!is_file($fallback)) {
            return '';
        }

        $html = file_get_contents($fallback);
        if (false === $html) {
            return '';
        }

        return str_replace('{IMG_PATH}', '/main/gradebook/certificate_template/', $html);
    }

    private function ensureDefaultCertificateQrPlaceholder(string $template): string
    {
        if (str_contains($template, '((certificate_barcode))')) {
            return $template;
        }

        $linkPlaceholder = '((certificate_link_html))';
        if (!str_contains($template, $linkPlaceholder)) {
            return $template;
        }

        return str_replace(
            $linkPlaceholder,
            '<div style="margin-bottom:8px;">((certificate_barcode))</div><div>'.$linkPlaceholder.'</div>',
            $template,
        );
    }

    private function getDocumentTemplateHtml(
        GradebookCategory $category,
        CDocument $document,
        bool $logFailure = true,
    ): ?string {
        $resourceNode = $document->getResourceNode();
        if (null === $resourceNode || 'certificate' !== $document->getFiletype()) {
            return null;
        }

        $categoryCourse = $category->getCourse();
        if (null !== $categoryCourse) {
            $categoryCourseId = (int) $categoryCourse->getId();
            $categorySessionId = $category->getSession()?->getId();
            $inCategoryContext = false;
            foreach ($resourceNode->getResourceLinks() as $link) {
                if ((int) $link->getCourse()?->getId() !== $categoryCourseId) {
                    continue;
                }
                $linkSessionId = $link->getSession()?->getId();
                if (null === $categorySessionId) {
                    if (null === $linkSessionId) {
                        $inCategoryContext = true;
                        break;
                    }
                } elseif (null === $linkSessionId || $linkSessionId === $categorySessionId) {
                    $inCategoryContext = true;
                    break;
                }
            }
            if (!$inCategoryContext) {
                return null;
            }
        }

        $editableHtml = trim((string) ($resourceNode->getContent() ?? ''));
        if ('' !== $editableHtml) {
            return $editableHtml;
        }

        try {
            $html = trim($this->documentRepository->getResourceFileContent($document));

            return '' !== $html ? $html : null;
        } catch (Throwable $exception) {
            if ($logFailure) {
                $this->logger->warning('Unable to read the Gradebook certificate document. The system template will be used.', [
                    'categoryId' => (int) $category->getId(),
                    'documentId' => (int) $document->getIid(),
                    'exception' => $exception,
                ]);
            }

            return null;
        }
    }

    private function renderTemplate(
        string $template,
        GradebookCategory $category,
        User $user,
        Course $course,
        ?Session $session,
        float $score,
        DateTimeInterface $issuedAt,
        string $viewUrl,
        ?DateTimeInterface $expiryDate,
    ): string {
        $teacher = $this->resolveTeacher($category, $course, $session);
        $scoreText = rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');
        $escapedViewUrl = htmlspecialchars($viewUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $absoluteViewUrl = '' !== $viewUrl ? rtrim($this->accessUrlHelper->getRequestBaseUrl(), '/').$viewUrl : '';

        $replacements = [
            '((user_firstname))' => $this->escape((string) $user->getFirstname()),
            '((user_lastname))' => $this->escape((string) $user->getLastname()),
            '((user_username))' => $this->escape($user->getUsername()),
            '((gradebook_institution))' => $this->escape($this->getSettingString('platform.institution')),
            '((gradebook_sitename))' => $this->escape($this->getSettingString('platform.site_name')),
            '((teacher_firstname))' => $this->escape((string) ($teacher?->getFirstname() ?? '')),
            '((teacher_lastname))' => $this->escape((string) ($teacher?->getLastname() ?? '')),
            '((official_code))' => $this->escape((string) ($user->getOfficialCode() ?? '')),
            '((date_certificate))' => $this->escape(self::formatIssueDate($issuedAt, $course->getCourseLanguage(), true)),
            '((date_certificate_no_time))' => $this->escape(self::formatIssueDate($issuedAt, $course->getCourseLanguage(), false)),
            '((expiry_date))' => null !== $expiryDate
                ? $this->escape(DateTimeHelper::format($expiryDate->format('Y-m-d'), IntlDateFormatter::FULL, IntlDateFormatter::NONE, $course->getCourseLanguage()))
                : $this->escape($this->translator->trans('Never expires')),
            '((course_code))' => $this->escape((string) $course->getCode()),
            '((course_title))' => $this->escape((string) $course->getTitle()),
            '((gradebook_grade))' => $this->escape($scoreText.'%'),
            '((gradebook_grade_score))' => $this->escape($scoreText),
            '((gradebook_grade_percentage))' => $this->escape($scoreText.'%'),
            '((certificate_link))' => $escapedViewUrl,
            '((certificate_link_html))' => '' !== $viewUrl
                ? '<a href="'.$escapedViewUrl.'" target="_blank" rel="noopener noreferrer">'
                    .$this->escape($this->translator->trans('Online link to certificate'))
                    .'</a>'
                : '',
            '((certificate_barcode))' => $this->buildCertificateQrCodeHtml($absoluteViewUrl),
            '((external_style))' => '',
            '((time_in_course))' => '',
            '((time_in_course_in_all_sessions))' => '',
            '((start_date_and_end_date))' => '',
            '((course_objectives))' => '',
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $template);
    }

    private static function formatIssueDate(DateTimeInterface $issuedAt, string $locale, bool $withTime): string
    {
        $formatter = new IntlDateFormatter(
            $locale ?: 'en_US',
            $withTime ? IntlDateFormatter::FULL : IntlDateFormatter::LONG,
            $withTime ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE,
            $issuedAt->getTimezone() ?: null,
        );
        $formatted = $formatter->format($issuedAt);

        return false !== $formatted ? $formatted : $issuedAt->format($withTime ? 'Y-m-d H:i' : 'Y-m-d');
    }

    private function buildCertificateQrCodeHtml(string $certificateUrl): string
    {
        if ('' === trim($certificateUrl)) {
            return '';
        }

        try {
            $result = Builder::create()
                ->writer(new PngWriter())
                ->data($certificateUrl)
                ->encoding(new Encoding('UTF-8'))
                ->errorCorrectionLevel(new ErrorCorrectionLevelHigh())
                ->size(180)
                ->margin(5)
                ->build()
            ;

            $encodedImage = base64_encode($result->getString());

            return '<img src="data:image/png;base64,'.$encodedImage.'" alt="QR" style="width:96px;height:96px;" />';
        } catch (Throwable $exception) {
            $this->logger->warning('Unable to generate the Gradebook certificate QR code.', [
                'exception' => $exception,
            ]);

            return '';
        }
    }

    private function requiresLegacyTemplateCompatibility(string $template): bool
    {
        if (preg_match_all('/\(\([A-Za-z0-9_]+\)\)/', $template, $matches) < 1) {
            return false;
        }

        $modernTags = [
            '((user_firstname))',
            '((user_lastname))',
            '((user_username))',
            '((gradebook_institution))',
            '((gradebook_sitename))',
            '((teacher_firstname))',
            '((teacher_lastname))',
            '((official_code))',
            '((date_certificate))',
            '((date_certificate_no_time))',
            '((expiry_date))',
            '((course_code))',
            '((course_title))',
            '((gradebook_grade))',
            '((gradebook_grade_score))',
            '((gradebook_grade_percentage))',
            '((certificate_link))',
            '((certificate_link_html))',
            '((certificate_barcode))',
            '((external_style))',
        ];

        foreach ($matches[0] as $tag) {
            if (!\in_array($tag, $modernTags, true)) {
                return true;
            }
        }

        return false;
    }

    private function resolveTeacher(
        GradebookCategory $category,
        Course $course,
        ?Session $session,
    ): ?User {
        if ($session instanceof Session) {
            $relation = $this->entityManager->getRepository(SessionRelCourseRelUser::class)->findOneBy(
                [
                    'course' => $course,
                    'session' => $session,
                    'status' => Session::COURSE_COACH,
                ],
                ['id' => 'ASC'],
            );
            if ($relation instanceof SessionRelCourseRelUser) {
                return $relation->getUser();
            }
        }

        $relation = $this->entityManager->getRepository(CourseRelUser::class)->findOneBy(
            [
                'course' => $course,
                'status' => CourseRelUser::TEACHER,
            ],
            ['id' => 'ASC'],
        );
        if ($relation instanceof CourseRelUser) {
            return $relation->getUser();
        }

        return $category->getUser();
    }

    private function isCourseSettingEnabled(Course $course, string $variable): bool
    {
        $settings = $this->entityManager->getRepository(CCourseSetting::class)->findBy(
            ['cId' => (int) $course->getId(), 'variable' => $variable],
            ['iid' => 'ASC'],
        );
        $courseValue = null;
        foreach ($settings as $setting) {
            if ($setting instanceof CCourseSetting && null !== $setting->getValue()
                && '-1' !== $setting->getValue()) {
                $courseValue = $setting->getValue();

                break;
            }
        }

        $value = trim((string) $this->courseSettingPolicyManager->effectiveValue($variable, $courseValue, '0'));

        return '1' === $value || 'true' === strtolower($value);
    }

    private function getSettingString(string $name): string
    {
        $value = $this->settingsManager->getSetting($name, true);

        return \is_scalar($value) ? trim((string) $value) : '';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function getDefaultTemplateHtml(): string
    {
        $fallback = $this->projectDir.'/public/main/gradebook/certificate_template/template.html';
        if (!is_file($fallback)) {
            throw new RuntimeException('The default certificate template file is missing.');
        }

        $html = file_get_contents($fallback);
        if (false === $html) {
            throw new RuntimeException('The default certificate template could not be read.');
        }

        // Only the image base path is substituted here, exactly like getTemplateHtml()'s own
        // fallback branch: the ((...)) placeholders (course title, user name, QR code, ...)
        // are left intact for renderTemplate() to fill in per student at generation time.
        return str_replace('{IMG_PATH}', '/main/gradebook/certificate_template/', $html);
    }
}
