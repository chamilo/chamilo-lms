<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Templates;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\SystemTemplateRepository;
use Chamilo\CoreBundle\Repository\TemplatesRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_EXTENSION;

final readonly class DocumentTemplateManager
{
    public function __construct(
        private RequestStack $requestStack,
        private CidReqHelper $cidReqHelper,
        private Security $security,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private UserHelper $userHelper,
        private EntityManagerInterface $entityManager,
        private CDocumentRepository $documentRepository,
        private TemplatesRepository $templatesRepository,
        private SystemTemplateRepository $systemTemplateRepository,
        private AssetRepository $assetRepository,
        private SettingsManager $settingsManager,
    ) {}

    public function getRequest(): Request
    {
        return $this->requestStack->getCurrentRequest()
            ?? throw new BadRequestHttpException('The current request is required.');
    }

    /**
     * Require the explicit request context, rather than a course inferred from a document
     * or a previously visited course. Providers also enforce access before reading data.
     */
    private function requireCourse(bool $write): Course
    {
        if (null === $this->userHelper->getCurrent()) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }

        $request = $this->getRequest();
        $cid = $request->query->getInt('cid');
        $sid = $request->query->getInt('sid');
        $gid = $request->query->getInt('gid');
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $group = $this->cidReqHelper->getDoctrineGroupEntity();
        if ($cid <= 0 || $sid < 0 || $gid < 0 || !$course instanceof Course
            || $cid !== (int) $course->getId()
            || $sid !== (int) $session?->getId()
            || $gid !== (int) $group?->getIid()
            || (null !== $session && !$session->hasCourse($course))
        ) {
            throw new BadRequestHttpException('A valid course context is required.');
        }

        $teacher = $this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER');
        $learner = $this->security->isGranted('ROLE_CURRENT_COURSE_STUDENT')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_STUDENT');
        if ((!$teacher && ($write || !$learner)) || !$this->security->isGranted(CourseVoter::VIEW, $course)) {
            throw new AccessDeniedHttpException('Access to the course is denied.');
        }

        // Templates and the document's template flag are course-wide. Preserve the former
        // CourseVoter::EDIT restriction: a session-only coach must not change shared templates.
        if ($write && (!$this->security->isGranted(CourseVoter::EDIT, $course)
            || !$this->isAllowedToEditHelper->check(course: $course, session: $session))) {
            throw new AccessDeniedHttpException('You are not allowed to manage templates in this course.');
        }

        return $course;
    }

    private function matchesContext(CDocument $document, Course $course, bool $write): bool
    {
        $sid = (int) $this->cidReqHelper->getSessionId();
        $gid = (int) $this->cidReqHelper->getGroupId();
        foreach ($document->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            if ((int) $link->getCourse()?->getId() !== (int) $course->getId()
                || null !== $link->getUser() || null !== $link->getUserGroup()) {
                continue;
            }

            $linkSid = (int) $link->getSession()?->getId();
            $linkGid = (int) $link->getGroup()?->getIid();
            // Base-course documents may be read in a session but are not edited there.
            if ($linkSid !== $sid && ($write || 0 !== $linkSid)) {
                continue;
            }
            if (0 !== $linkGid && $linkGid !== $gid) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function requireDocument(int $documentId, Course $course): CDocument
    {
        $document = $this->documentRepository->find($documentId);
        if (!$document instanceof CDocument || null === $document->getResourceNode()) {
            throw new NotFoundHttpException('Document not found.');
        }

        if (!$this->matchesContext($document, $course, true)
            || !$this->security->isGranted(ResourceNodeVoter::EDIT, $document->getResourceNode())) {
            throw new AccessDeniedHttpException('The document does not belong to the editable course context.');
        }

        return $document;
    }

    public function isTemplate(int $documentId): bool
    {
        $course = $this->requireCourse(true);
        $this->requireDocument($documentId, $course);

        return null !== $this->templatesRepository->findOneBy(['course' => $course, 'refDoc' => $documentId]);
    }

    public function createTemplate(): void
    {
        $course = $this->requireCourse(true);
        $request = $this->getRequest();
        $documentId = $request->request->getInt('refDoc');
        $document = $this->requireDocument($documentId, $course);
        $title = self::sanitizePlainText((string) $request->request->get('title', ''));
        $imageFile = $request->files->get('thumbnail');

        if ('' === $title) {
            throw new BadRequestHttpException('Title is required.');
        }
        if (mb_strlen($title) > 100) {
            throw new BadRequestHttpException('The title is too long.');
        }
        if (!$imageFile instanceof UploadedFile || !$imageFile->isValid()) {
            throw new BadRequestHttpException('A valid image file is required.');
        }
        if (!\in_array((string) $imageFile->getMimeType(), ['image/gif', 'image/jpeg', 'image/png'], true)
            || false === @getimagesize($imageFile->getPathname())) {
            throw new BadRequestHttpException('Only PNG, JPG or GIF images allowed');
        }
        if (!$this->isHtmlDocument($document)) {
            throw new BadRequestHttpException('Only HTML documents can be used as templates.');
        }
        if (null !== $this->templatesRepository->findOneBy(['course' => $course, 'refDoc' => $documentId])) {
            throw new ConflictHttpException('The document is already a template in this course.');
        }
        $user = $this->userHelper->getCurrent();
        if (null === $user) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }

        $asset = new Asset();
        $asset->setCategory(Asset::TEMPLATE);
        $asset->setFile($imageFile);
        $asset->setTitle($imageFile->getClientOriginalName());
        $this->entityManager->persist($asset);

        $template = new Templates();
        $template->setTitle($title);
        $template->setDescription('');
        $template->setRefDoc($documentId);
        $template->setCourse($course);
        $template->setUser($user);
        $template->setImage($asset);
        $this->entityManager->persist($template);
        $document->setTemplate(true);
        $this->entityManager->flush();
    }

    public function deleteTemplate(int $documentId): void
    {
        $course = $this->requireCourse(true);
        $document = $this->requireDocument($documentId, $course);
        $templates = $this->templatesRepository->findBy(['course' => $course, 'refDoc' => $documentId]);
        if ([] === $templates) {
            throw new NotFoundHttpException('Template not found.');
        }

        // The flag belongs to the document, not to an individual course template row.
        // Do not clear it if another course still references a shared document as a template.
        $otherTemplates = $this->templatesRepository->count(['refDoc' => $documentId]) > \count($templates);
        foreach ($templates as $template) {
            $this->entityManager->remove($template);
        }
        $document->setTemplate($otherTemplates);
        $this->entityManager->flush();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getTemplates(): array
    {
        $course = $this->requireCourse(false);
        $languageFilterEnabled = $this->isSettingEnabled(
            $this->settingsManager->getSetting('language.template_activate_language_filter', true)
        );
        $systemTemplates = $languageFilterEnabled
            ? $this->systemTemplateRepository->findForLanguageFilter(
                $this->getTemplateLanguageCandidates($this->getRequest()->getLocale(), $course)
            )
            : $this->systemTemplateRepository->findVisible();

        $templates = $this->formatSystemTemplates($systemTemplates, $this->assetRepository);
        foreach ($this->templatesRepository->findCourseDocumentTemplates($course) as $template) {
            $document = $this->documentRepository->find($template->getRefDoc());
            if (!$document instanceof CDocument || null === $document->getResourceNode()
                || !$this->matchesContext($document, $course, false)
                || !$this->isHtmlDocument($document)
                || !$this->security->isGranted(ResourceNodeVoter::VIEW, $document->getResourceNode())) {
                continue;
            }

            $templates[] = [
                'id' => $template->getId(),
                'title' => $template->getTitle(),
                'comment' => $template->getDescription(),
                'content' => $this->documentRepository->getResourceFileContent($document),
                'image' => $template->hasImage() ? $this->assetRepository->getAssetUrl($template->getImage()) : null,
            ];
        }

        return $templates;
    }

    private function isHtmlDocument(CDocument $document): bool
    {
        $file = $document->getResourceNode()?->getFirstResourceFile();
        if (null === $file) {
            return false;
        }

        return \in_array(strtolower(pathinfo((string) $file->getOriginalName(), PATHINFO_EXTENSION)), ['html', 'htm'], true)
            || str_starts_with((string) $file->getMimeType(), 'text/html');
    }

    private function formatSystemTemplates(array $systemTemplates, AssetRepository $assetRepository): array
    {
        return array_map(function ($template) use ($assetRepository) {
            $imageUrl = null;
            if ($template->hasImage()) {
                $imageUrl = $assetRepository->getAssetUrl($template->getImage());
            }

            $content = $template->getContent();
            $content = str_replace('<table', '<table class="responsive-table"', $content);
            $content = str_replace(
                '{CSS}',
                '<style>
                .responsive-table {
                    width: 100%;
                    max-width: 100%;
                    overflow-x: auto;
                    display: block;
                    border-collapse: collapse;
                }
                .responsive-table th,
                .responsive-table td {
                    padding: 8px;
                    text-align: left;
                    word-wrap: break-word;
                    border: 1px solid #ccc;
                }
            </style>',
                $content
            );

            return [
                'id' => $template->getId(),
                'title' => $template->getTitle(),
                'comment' => $template->getComment(),
                'content' => $content,
                'image' => $imageUrl,
            ];
        }, $systemTemplates);
    }

    private function getTemplateLanguageCandidates(?string $requestLocale = null, ?Course $course = null): array
    {
        $candidates = [];

        /*
         * For course document templates, the course language is the expected filter.
         * Do not mix it with the user/request language, otherwise templates from
         * another language can appear in the course.
         */
        if ($course instanceof Course) {
            $courseLanguage = trim((string) $course->getCourseLanguage());

            if ('' !== $courseLanguage) {
                $this->addTemplateLanguageCandidates($candidates, $courseLanguage);

                return array_values(array_unique(array_filter($candidates)));
            }
        }

        $this->addTemplateLanguageCandidates($candidates, $requestLocale);

        return array_values(array_unique(array_filter($candidates)));
    }

    private function addTemplateLanguageCandidates(array &$candidates, ?string $locale): void
    {
        $locale = strtolower(trim((string) $locale));

        if ('' === $locale) {
            return;
        }

        $localeWithDash = str_replace('_', '-', $locale);
        $localeWithUnderscore = str_replace('-', '_', $locale);
        $shortLocale = substr($locale, 0, 2);

        $candidates[] = $locale;
        $candidates[] = $localeWithDash;
        $candidates[] = $localeWithUnderscore;

        if (2 === \strlen($shortLocale) && ctype_alpha($shortLocale)) {
            $candidates[] = $shortLocale;

            $isoToChamiloLanguage = [
                'en' => 'english',
                'es' => 'spanish',
                'fr' => 'french',
                'de' => 'german',
                'it' => 'italian',
                'pt' => 'portuguese',
                'nl' => 'dutch',
            ];

            if (isset($isoToChamiloLanguage[$shortLocale])) {
                $candidates[] = $isoToChamiloLanguage[$shortLocale];
            }
        }
    }

    private static function sanitizePlainText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('#<\s*(script|style)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $value) ?? $value;
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;

        return trim($value);
    }

    private function isSettingEnabled(mixed $value): bool
    {
        if (true === $value || 1 === $value) {
            return true;
        }

        $normalized = strtolower(trim((string) $value));

        return 'true' === $normalized || '1' === $normalized;
    }
}
