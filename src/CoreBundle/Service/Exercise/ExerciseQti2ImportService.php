<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestionOption;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use ZipArchive;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const LIBXML_NOERROR;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;

/**
 * Modern IMS/QTI 2 importer for the subset supported by the legacy Chamilo importer.
 *
 * This service intentionally ports the legacy parsing rules instead of calling
 * the legacy importer file.
 */
final readonly class ExerciseQti2ImportService
{
    private const UNIQUE_ANSWER = 1;
    private const MULTIPLE_ANSWER = 2;
    private const FILL_IN_BLANKS = 3;
    private const MATCHING = 4;
    private const FREE_ANSWER = 5;
    private const MULTIPLE_ANSWER_COMBINATION = 9;
    private const UNIQUE_ANSWER_NO_OPTION = 10;
    private const UNIQUE_ANSWER_IMAGE = 17;
    private const HOTSPOT = 6;
    private const GRAPHIC_ORDER = 7;
    private const ORAL = 13;
    private const UPLOAD = 23;
    private const MULTIPLE_ANSWER_TRUE_FALSE = 11;
    private const MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE = 12;
    private const MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY = 22;
    private const MULTIPLE_ANSWER_DROPDOWN = 29;
    private const DRAGGABLE = 18;
    private const MATCHING_DRAGGABLE = 19;

    /**
     * @var array<int, string>
     */
    private const SUPPORTED_TYPES = [
        self::UNIQUE_ANSWER => 'Unique answer',
        self::MULTIPLE_ANSWER => 'Multiple answer',
        self::FREE_ANSWER => 'Free answer',
        self::FILL_IN_BLANKS => 'Fill in blanks',
        self::MATCHING => 'Matching',
        self::MULTIPLE_ANSWER_COMBINATION => 'Exact combination',
        self::UNIQUE_ANSWER_NO_OPTION => 'Unique answer with unknown',
        self::UNIQUE_ANSWER_IMAGE => 'Unique answer with images',
        self::MULTIPLE_ANSWER_DROPDOWN => 'Multiple answer dropdown',
        self::MULTIPLE_ANSWER_TRUE_FALSE => 'Multiple answer true/false',
        self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE => 'Multiple answer combination true/false',
        self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY => 'True false degree of certainty',
        self::MATCHING_DRAGGABLE => 'Matching draggable',
        self::DRAGGABLE => 'Sequence ordering',
        self::HOTSPOT => 'Hotspot',
        self::GRAPHIC_ORDER => 'Graphic ordering (legacy)',
        self::ORAL => 'Oral expression',
        self::UPLOAD => 'Upload answer',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CQuizQuestionCategoryRepository $questionCategoryRepository,
        private ?Qti2QuestionImageMedia $questionImageMedia = null,
    ) {}

    /**
     * @return array{quiz: CQuiz, importedCount: int, skippedCount: int, errors: array<int, string>}
     */
    public function import(UploadedFile $uploadedFile, Course $course, ?Session $session): array
    {
        if (!$uploadedFile->isValid()) {
            throw new BadRequestHttpException('The uploaded file is not valid.');
        }

        $extension = strtolower((string) $uploadedFile->getClientOriginalExtension());
        if ('zip' !== $extension) {
            throw new BadRequestHttpException('You must upload a .zip file.');
        }

        if (!class_exists(ZipArchive::class)) {
            throw new BadRequestHttpException('ZIP support is not available on this platform.');
        }

        $package = $this->readQti2Package($uploadedFile);
        if ([] === $package['questions']) {
            throw new BadRequestHttpException('No valid QTI2 questions were found in the uploaded file.');
        }

        $archive = new ZipArchive();
        if (true !== $archive->open($uploadedFile->getPathname())) {
            throw new BadRequestHttpException('The uploaded ZIP file could not be opened.');
        }

        try {
            $mediaCount = 0;
            $mediaBytes = 0;
            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $entry = $archive->statIndex($index);
                if (!\is_array($entry) || !str_starts_with((string) ($entry['name'] ?? ''), 'qti_media/')) {
                    continue;
                }
                ++$mediaCount;
                $mediaBytes += (int) ($entry['size'] ?? 0);
                if ($mediaCount > 40 || $mediaBytes > 20 * 1024 * 1024) {
                    throw new BadRequestHttpException('The QTI image archive exceeds supported limits.');
                }
            }
            foreach ($package['questions'] as $questionData) {
                $specialType = (int) ($questionData['type'] ?? 0);
                if (\in_array($specialType, [self::HOTSPOT, self::GRAPHIC_ORDER], true)
                    && \is_array($questionData['special_item'] ?? null)) {
                    Qti2SpecialQuestionItem::validateImage($questionData['special_item'], $archive);
                }
                if (self::UNIQUE_ANSWER_IMAGE !== $specialType) {
                    continue;
                }
                if (null === $this->questionImageMedia) {
                    throw new BadRequestHttpException('QTI image import requires the image storage service.');
                }
                $hasImage = false;
                foreach ($questionData['answer'] ?? [] as $answer) {
                    $html = (string) ($answer['value'] ?? '');
                    $hasImage = $hasImage || false !== stripos($html, '<img');
                    $this->questionImageMedia->validateImportedHtml($html, $archive);
                }
                if (!$hasImage) {
                    throw new BadRequestHttpException('A QTI image-choice question has no images.');
                }
            }
            $quiz = $this->createExercise(
                '' !== $package['name'] ? $package['name'] : $this->buildExerciseTitle($uploadedFile),
                $course,
                $session,
                (string) $package['description'],
                'Random' === $package['orderType'],
            );

            $result = $this->createQuestions($quiz, $package['questions'], $course, $session, $archive);
            if (0 === $result['importedCount']) {
                throw new BadRequestHttpException('No valid QTI2 questions were imported.');
            }

            $this->entityManager->flush();
        } catch (InvalidArgumentException $error) {
            throw new BadRequestHttpException('QTI image import failed: '.$error->getMessage(), $error);
        } finally {
            $archive->close();
        }

        return [
            'quiz' => $quiz,
            'importedCount' => $result['importedCount'],
            'skippedCount' => $result['skippedCount'],
            'errors' => $result['errors'],
        ];
    }

    /**
     * @return array{name: string, description: string, orderType: ?string, questions: array<string, array<string, mixed>>}
     */
    private function readQti2Package(UploadedFile $uploadedFile): array
    {
        $zip = new ZipArchive();
        if (true !== $zip->open($uploadedFile->getPathname())) {
            throw new BadRequestHttpException('The uploaded ZIP file could not be opened.');
        }

        $package = [
            'name' => $this->buildExerciseTitle($uploadedFile),
            'description' => '',
            'orderType' => null,
            'questions' => [],
        ];
        $fileFound = false;

        try {
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);
                if ('' === $name || str_ends_with($name, '/') || str_starts_with($name, 'qti_media/')) {
                    continue;
                }

                $content = $zip->getFromIndex($index);
                if (!\is_string($content) || '' === trim($content)) {
                    continue;
                }

                if (!$this->isQtiQuestionBank($content)) {
                    continue;
                }

                $fileFound = true;
                $this->parseQti2Xml($content, $package);
            }
        } finally {
            $zip->close();
        }

        if (!$fileFound) {
            throw new BadRequestHttpException('NoXMLFileFoundInTheZip');
        }

        return $package;
    }

    private function buildExerciseTitle(UploadedFile $uploadedFile): string
    {
        $baseName = $uploadedFile->getClientOriginalName();
        $baseName = '' !== $baseName ? $baseName : 'qti2-import.zip';
        $baseName = preg_replace('/\.zip$/i', '', $baseName) ?? $baseName;

        return trim($baseName) ?: 'QTI2 import';
    }

    private function isQtiQuestionBank(string $content): bool
    {
        return 1 === preg_match('/ims_qtiasiv(\d)p(\d)/', $content);
    }

    /**
     * @param array{name: string, description: string, orderType: ?string, questions: array<string, array<string, mixed>>} $package
     */
    private function parseQti2Xml(string $content, array &$package): void
    {
        $content = $this->stripGivenTags($content, ['p', 'front']);
        $version = [];
        $matched = preg_match('/ims_qtiasiv(\d)p(\d)/', $content, $version);
        $mainVersion = $matched ? (int) $version[1] : 2;
        if (2 !== $mainVersion) {
            throw new BadRequestHttpException('Unsupported IMS/QTI version.');
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            if (!$document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new BadRequestHttpException('Error opening XML file');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $nodes = $document->getElementsByTagName('*');
        $currentQuestionIdent = '';
        $currentAnswerId = '';
        $currentQuestionItemBody = '';
        $cardinality = '';
        $currentMatchSet = null;
        $nonHtmlTagsToAvoid = [
            'prompt',
            'simpleChoice',
            'choiceInteraction',
            'inlineChoiceInteraction',
            'inlineChoice',
            'soMPLEMATCHSET',
            'simpleAssociableChoice',
            'textEntryInteraction',
            'feedbackInline',
            'matchInteraction',
            'orderInteraction',
            'extendedTextInteraction',
            'itemBody',
            'br',
            'img',
        ];

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $nodeName = $this->localName($node);

            switch ($nodeName) {
                case 'assessmentItem':
                    $currentQuestionIdent = $node->getAttribute('identifier');
                    if ('' === $currentQuestionIdent) {
                        $currentQuestionIdent = 'question_'.(\count($package['questions']) + 1);
                    }

                    $package['questions'][$currentQuestionIdent] = [
                        'answer' => [],
                        'correct_answers' => [],
                        'title' => $node->getAttribute('title'),
                        'category' => $node->getAttribute('category'),
                        'type' => null,
                        'matching_draggable' => Qti2MatchingTypeMarker::isDraggable($node->getAttribute('label')),
                        'unique_unknown' => Qti2UniqueAnswerUnknownMarker::isMarked($node->getAttribute('label')),
                        'unique_answer_image' => Qti2QuestionImageMedia::LABEL === $node->getAttribute('label'),
                        'multiple_dropdown' => 'chamilo:multiple-answer-dropdown' === $node->getAttribute('label'),
                        'true_false_type' => Qti2TrueFalseItem::type($node->getAttribute('label')),
                        'subtype' => null,
                        'description' => null,
                        'response_text' => null,
                        'fib_options' => [],
                        'statement' => '',
                    ];
                    $currentMatchSet = null;

                    break;

                case 'section':
                    $title = trim($node->getAttribute('title'));
                    if ('' !== $title) {
                        $package['name'] = $this->formatPlainText($title);
                    }

                    break;

                case 'responseDeclaration':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    if (self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === ($package['questions'][$currentQuestionIdent]['true_false_type'] ?? null)
                        && str_ends_with($node->getAttribute('identifier'), Qti2TrueFalseItem::CERTAINTY_SUFFIX)) {
                        break;
                    }

                    $currentAnswerId = $node->getAttribute('identifier');
                    $cardinality = $node->getAttribute('cardinality');

                    if (str_starts_with($currentAnswerId, 'fill_')) {
                        $package['questions'][$currentQuestionIdent]['type'] = self::FILL_IN_BLANKS;
                        $package['questions'][$currentQuestionIdent]['subtype'] = 'TEXTFIELD_FILL';

                        break;
                    }

                    if ('multiple' === $cardinality) {
                        $package['questions'][$currentQuestionIdent]['type'] = !empty($package['questions'][$currentQuestionIdent]['multiple_dropdown'])
                            ? self::MULTIPLE_ANSWER_DROPDOWN
                            : self::MULTIPLE_ANSWER;
                    } elseif ('single' === $cardinality) {
                        $package['questions'][$currentQuestionIdent]['type'] = !empty($package['questions'][$currentQuestionIdent]['unique_unknown'])
                            ? self::UNIQUE_ANSWER_NO_OPTION
                            : (!empty($package['questions'][$currentQuestionIdent]['unique_answer_image'])
                                ? self::UNIQUE_ANSWER_IMAGE
                                : self::UNIQUE_ANSWER);
                    }

                    break;

                case 'inlineChoiceInteraction':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $package['questions'][$currentQuestionIdent]['type'] = self::FILL_IN_BLANKS;
                    $package['questions'][$currentQuestionIdent]['subtype'] = 'LISTBOX_FILL';
                    $currentAnswerId = $node->getAttribute('responseIdentifier');

                    break;

                case 'inlineChoice':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }

                    $parent = $node->parentNode;
                    if (!$parent instanceof DOMElement || 'inlineChoiceInteraction' !== $this->localName($parent)) {
                        break;
                    }

                    $responseId = $parent->getAttribute('responseIdentifier');
                    if ('' === $responseId) {
                        break;
                    }

                    $correctChoiceId = $package['questions'][$currentQuestionIdent]['correct_answers'][$responseId] ?? null;
                    $choiceId = $node->getAttribute('identifier');
                    $choiceText = trim($node->textContent);

                    if (!isset($package['questions'][$currentQuestionIdent]['fib_options'][$responseId])) {
                        $package['questions'][$currentQuestionIdent]['fib_options'][$responseId] = [
                            'correct' => null,
                            'wrongs' => [],
                        ];
                    }

                    if (null !== $correctChoiceId && $choiceId === $correctChoiceId) {
                        $package['questions'][$currentQuestionIdent]['fib_options'][$responseId]['correct'] = $choiceText;
                    } else {
                        $package['questions'][$currentQuestionIdent]['fib_options'][$responseId]['wrongs'][] = $choiceText;
                    }

                    break;

                case 'textEntryInteraction':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $package['questions'][$currentQuestionIdent]['type'] = self::FILL_IN_BLANKS;
                    $package['questions'][$currentQuestionIdent]['subtype'] = 'TEXTFIELD_FILL';
                    $package['questions'][$currentQuestionIdent]['response_text'] = $currentQuestionItemBody;

                    break;

                case 'orderInteraction':
                    if ($this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        $rows = Qti2OrderingItem::read($node);
                        $package['questions'][$currentQuestionIdent]['type'] = self::DRAGGABLE;
                        $package['questions'][$currentQuestionIdent]['ordered_items'] = $rows;
                    }

                    break;

                case 'matchInteraction':
                    if ($this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        if (self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === ($package['questions'][$currentQuestionIdent]['true_false_type'] ?? null)
                            && str_ends_with($node->getAttribute('responseIdentifier'), Qti2TrueFalseItem::CERTAINTY_SUFFIX)) {
                            break;
                        }
                        // Restore type 19 only when the exporter included Chamilo's QTI item label.
                        $markedType = $package['questions'][$currentQuestionIdent]['true_false_type'] ?? null;
                        if (null !== $markedType) {
                            $package['questions'][$currentQuestionIdent]['type'] = $markedType;
                            $package['questions'][$currentQuestionIdent]['true_false_items'] = Qti2TrueFalseItem::read($node, $markedType);
                        } else {
                            $package['questions'][$currentQuestionIdent]['type'] =
                                !empty($package['questions'][$currentQuestionIdent]['matching_draggable'])
                                    ? self::MATCHING_DRAGGABLE
                                    : self::MATCHING;
                        }
                    }

                    break;

                case 'extendedTextInteraction':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $package['questions'][$currentQuestionIdent]['type'] = self::FREE_ANSWER;
                    $package['questions'][$currentQuestionIdent]['description'] = trim($node->textContent);

                    break;

                case 'simpleMatchSet':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $currentMatchSet = null === $currentMatchSet ? 1 : $currentMatchSet + 1;
                    $package['questions'][$currentQuestionIdent]['answer'][$currentMatchSet] = [];

                    break;

                case 'simpleAssociableChoice':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent) || null === $currentMatchSet) {
                        break;
                    }
                    $choiceId = $node->getAttribute('identifier');
                    $package['questions'][$currentQuestionIdent]['answer'][$currentMatchSet][$choiceId] = trim($node->textContent);

                    break;

                case 'simpleChoice':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $currentAnswerId = $node->getAttribute('identifier');
                    if ('' === $currentAnswerId) {
                        break;
                    }
                    $simpleChoiceValue = $this->extractSimpleChoiceText($node);
                    $package['questions'][$currentQuestionIdent]['answer'][$currentAnswerId]['value'] = ($package['questions'][$currentQuestionIdent]['answer'][$currentAnswerId]['value'] ?? '').$simpleChoiceValue;

                    break;

                case 'mapEntry':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $parentName = $this->localName($node->parentNode);
                    if ('mapping' === $parentName || 'mapEntry' === $parentName) {
                        $answerId = $node->getAttribute('mapKey');
                        if ('' !== $answerId) {
                            $package['questions'][$currentQuestionIdent]['weighting'][$answerId] = $node->getAttribute('mappedValue');
                        }
                        if (str_starts_with($currentAnswerId, 'fill_')) {
                            $package['questions'][$currentQuestionIdent]['blank_weighting'][$currentAnswerId][] = $node->getAttribute('mappedValue');
                            if ('false' === $node->getAttribute('caseSensitive')) {
                                $package['questions'][$currentQuestionIdent]['fib_case_insensitive'] = true;
                            }
                        }
                    }

                    break;

                case 'mapping':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $defaultValue = $node->getAttribute('defaultValue');
                    if ('' !== $defaultValue) {
                        $package['questions'][$currentQuestionIdent]['default_weighting'] = $defaultValue;
                    }

                    break;

                case 'itemBody':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $currentQuestionItemBody = $this->buildItemBodyText($node, $nonHtmlTagsToAvoid);
                    $questionType = (int) ($package['questions'][$currentQuestionIdent]['type'] ?? 0);

                    if (self::FILL_IN_BLANKS === $questionType) {
                        $candidate = (string) $currentQuestionItemBody;
                        $hasPlaceholders = str_contains($candidate, '**claroline_start**');
                        $hasRealContent = '' !== trim(strip_tags($candidate));
                        if ($hasPlaceholders || $hasRealContent) {
                            $package['questions'][$currentQuestionIdent]['response_text'] = $candidate;
                        }
                    } elseif (self::FREE_ANSWER === $questionType) {
                        $candidate = trim($currentQuestionItemBody);
                        if ('' !== $candidate) {
                            $package['questions'][$currentQuestionIdent]['description'] = $candidate;
                        }
                    } else {
                        $package['questions'][$currentQuestionIdent]['statement'] = $currentQuestionItemBody;
                    }

                    break;

                case 'responseProcessing':
                    // A multiple response scored all or nothing on its correct response is an Exact combination.
                    if ($this->hasCurrentQuestion($package, $currentQuestionIdent)
                        && self::MULTIPLE_ANSWER === ($package['questions'][$currentQuestionIdent]['type'] ?? null)
                    ) {
                        $combinationScore = Qti2ExactCombinationWriter::readScore($node);
                        if (null !== $combinationScore) {
                            $package['questions'][$currentQuestionIdent]['type'] = self::MULTIPLE_ANSWER_COMBINATION;
                            $package['questions'][$currentQuestionIdent]['combination_score'] = $combinationScore;
                        }
                    }

                    break;

                case 'order':
                    $orderType = $node->getAttribute('order_type');
                    if ('' !== $orderType) {
                        $package['orderType'] = $orderType;
                    }

                    break;

                case 'feedbackInline':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent) || '' === $currentAnswerId) {
                        break;
                    }
                    $package['questions'][$currentQuestionIdent]['answer'][$currentAnswerId]['feedback'] = ($package['questions'][$currentQuestionIdent]['answer'][$currentAnswerId]['feedback'] ?? '').trim($node->textContent);

                    break;

                case 'value':
                    if (!$this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        break;
                    }
                    $parentName = $this->localName($node->parentNode);
                    if ('correctResponse' === $parentName) {
                        $nodeValue = trim($node->textContent);
                        if ('' !== $currentAnswerId && str_starts_with($currentAnswerId, 'fill_')) {
                            $package['questions'][$currentQuestionIdent]['type'] = self::FILL_IN_BLANKS;
                            $package['questions'][$currentQuestionIdent]['subtype'] = $package['questions'][$currentQuestionIdent]['subtype'] ?? 'TEXTFIELD_FILL';
                            $package['questions'][$currentQuestionIdent]['correct_answers'][$currentAnswerId] = $nodeValue;
                            if (empty($package['questions'][$currentQuestionIdent]['response_text'])) {
                                $package['questions'][$currentQuestionIdent]['response_text'] = $nodeValue;
                            }
                        } elseif ('single' === $cardinality) {
                            $package['questions'][$currentQuestionIdent]['correct_answers'][$nodeValue] = $nodeValue;
                        } else {
                            $package['questions'][$currentQuestionIdent]['correct_answers'][] = $nodeValue;
                        }
                    }

                    $grandParentName = $this->localName($node->parentNode?->parentNode);
                    if ('outcomeDeclaration' === $grandParentName) {
                        $nodeValue = trim($node->textContent);
                        if ('' !== $nodeValue) {
                            $package['questions'][$currentQuestionIdent]['weighting'][0] = $nodeValue;
                        }
                    }

                    break;

                case 'mattext':
                    $nodeValue = trim($node->textContent);
                    if ('' !== $nodeValue) {
                        $package['description'] = $nodeValue;
                    }

                    break;

                case 'prompt':
                    if ($this->hasCurrentQuestion($package, $currentQuestionIdent)) {
                        $description = $this->sanitizePrompt(trim($node->textContent));
                        if ('' !== $description) {
                            $package['questions'][$currentQuestionIdent]['description'] = $description;
                        }
                    }

                    break;
            }
        }

        foreach ($document->getElementsByTagName('assessmentItem') as $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            $identifier = $item->getAttribute('identifier');
            if ('' === $identifier || !isset($package['questions'][$identifier])) {
                continue;
            }
            $special = Qti2SpecialQuestionItem::read($item);
            if (null !== $special) {
                $package['questions'][$identifier]['type'] = $special['type'];
                $package['questions'][$identifier]['special_item'] = $special;
            } elseif (str_starts_with($item->getAttribute('label'), 'chamilo:hotspot')
                || \in_array($item->getAttribute('label'), ['chamilo:oral-expression', 'chamilo:upload-answer'], true)
                || $item->getElementsByTagName('hotspotInteraction')->length > 0
                || $item->getElementsByTagName('graphicOrderInteraction')->length > 0
                || $item->getElementsByTagName('uploadInteraction')->length > 0) {
                $package['questions'][$identifier]['special_item_invalid'] = true;
            }
        }
        $this->postProcessFibQuestions($package['questions']);
    }

    /**
     * @param array{name: string, description: string, orderType: ?string, questions: array<string, array<string, mixed>>} $package
     */
    private function hasCurrentQuestion(array $package, string $currentQuestionIdent): bool
    {
        return '' !== $currentQuestionIdent && isset($package['questions'][$currentQuestionIdent]);
    }

    /**
     * @param array<int, string> $tags
     */
    private function stripGivenTags(string $content, array $tags): string
    {
        foreach ($tags as $tag) {
            $content = preg_replace(\sprintf('#</?%s(?:\s[^>]*)?>#i', preg_quote($tag, '#')), '', $content) ?? $content;
        }

        return $content;
    }

    private function localName(?DOMNode $node): string
    {
        if (!$node instanceof DOMNode) {
            return '';
        }

        return $node->localName ?: $node->nodeName;
    }

    private function extractSimpleChoiceText(DOMElement $node): string
    {
        $value = '';
        foreach ($node->childNodes as $childNode) {
            if ($childNode instanceof DOMElement && 'feedbackInline' === $this->localName($childNode)) {
                continue;
            }
            $value .= $childNode->textContent;
        }

        return trim($value);
    }

    /**
     * @param array<int, string> $nonHtmlTagsToAvoid
     */
    private function buildItemBodyText(DOMElement $node, array $nonHtmlTagsToAvoid): string
    {
        $content = '';
        foreach ($node->childNodes as $childNode) {
            if ('#text' === $childNode->nodeName) {
                continue;
            }

            $childName = $this->localName($childNode);
            if (!$childNode instanceof DOMElement) {
                continue;
            }

            // A span without attributes only wraps text (Chamilo exports the text around the blanks that way).
            if ('span' === $childName && !$childNode->hasAttributes()) {
                $content .= $childNode->textContent;

                continue;
            }

            if (!\in_array($childName, $nonHtmlTagsToAvoid, true)) {
                $content .= '<'.$childName;
                foreach ($childNode->attributes ?? [] as $attribute) {
                    $content .= ' '.$attribute->nodeName.'="'.htmlspecialchars($attribute->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
                }
                $content .= '>'.$childNode->textContent.'</'.$childName.'>';

                continue;
            }

            if ('inlineChoiceInteraction' === $childName || 'textEntryInteraction' === $childName) {
                $responseId = $childNode->getAttribute('responseIdentifier');
                $content .= '**claroline_start**'.$responseId.'**claroline_end**';

                continue;
            }

            if ('br' === $childName) {
                $content .= '<br>';
            }
        }

        $firstChild = $node->firstChild;
        if ($firstChild instanceof DOMNode && '#text' === $firstChild->nodeName) {
            $firstText = trim($firstChild->nodeValue ?? '');
            if ('' !== $firstText) {
                $content .= $firstText;
            }
        }

        return $content;
    }

    private function sanitizePrompt(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('#<\s*(script|style)[^>]*>.*?<\s*/\s*\1\s*>#is', '', $text) ?? $text;
        $text = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text) ?? $text;

        return trim($text);
    }

    /**
     * @param array<string, array<string, mixed>> $questions
     */
    private function postProcessFibQuestions(array &$questions): void
    {
        foreach ($questions as &$question) {
            if (self::FILL_IN_BLANKS !== (int) ($question['type'] ?? 0)) {
                continue;
            }

            $text = (string) ($question['response_text'] ?? '');
            if ('' === $text) {
                continue;
            }

            // Each blank is rebuilt from its own interaction, so menus (inlineChoiceInteraction) and typed
            // blanks (textEntryInteraction) can be mixed in one question; its score is kept in order.
            $options = \is_array($question['fib_options'] ?? null) ? $question['fib_options'] : [];
            $corrects = \is_array($question['correct_answers'] ?? null) ? $question['correct_answers'] : [];
            $blankWeights = \is_array($question['blank_weighting'] ?? null) ? $question['blank_weighting'] : [];
            $weights = [];
            $text = preg_replace_callback(
                '/\*\*claroline_start\*\*(.*?)\*\*claroline_end\*\*/s',
                static function (array $match) use ($options, $corrects, $blankWeights, &$weights): string {
                    $responseId = $match[1];
                    if (isset($options[$responseId])) {
                        $correct = (string) ($options[$responseId]['correct'] ?? '');
                        $wrongs = \is_array($options[$responseId]['wrongs'] ?? null) ? $options[$responseId]['wrongs'] : [];
                        $final = '' !== $correct ? [$correct] : [];
                        foreach ($wrongs as $wrong) {
                            $wrong = trim((string) $wrong);
                            if ('' !== $wrong && $wrong !== $correct) {
                                $final[] = $wrong;
                            }
                        }
                        $blank = '['.implode('|', $final).']';
                    } elseif (str_starts_with($responseId, 'fill_') && isset($corrects[$responseId])) {
                        $blank = '['.trim((string) $corrects[$responseId]).']';
                    } elseif (str_starts_with($responseId, 'fill_')) {
                        $blank = '[]';
                    } else {
                        return $match[0];
                    }

                    $scores = array_filter(
                        array_map(static fn (mixed $value): string => str_replace(',', '.', trim((string) $value)), (array) ($blankWeights[$responseId] ?? [])),
                        'is_numeric'
                    );
                    $weights[] = [] !== $scores ? max(array_map('floatval', $scores)) : null;

                    return $blank;
                },
                $text
            ) ?? $text;
            $question['blank_weights'] = $weights;

            $question['response_text'] = preg_replace('/\*\*claroline_start\*\*fill_[^*]+\*\*claroline_end\*\*/', '[]', $text) ?? $text;
        }
        unset($question);
    }

    private function createExercise(string $title, Course $course, ?Session $session, string $description, bool $randomQuestions): CQuiz
    {
        $quiz = new CQuiz();
        $quiz
            ->setTitle($this->formatPlainText($title))
            ->setDescription('' !== trim($description) ? $this->formatPlainText(strip_tags($description)) : '')
            ->setType(CQuiz::ONE_PER_PAGE)
            ->setRandom($randomQuestions ? -1 : 0)
            ->setRandomAnswers(false)
            ->setResultsDisabled(0)
            ->setMaxAttempt(1)
            ->setFeedbackType(0)
            ->setExpiredTime(0)
            ->setPropagateNeg(0)
            ->setSaveCorrectAnswers(0)
            ->setReviewAnswers(0)
            ->setRandomByCategory(0)
            ->setTextWhenFinished('')
            ->setTextWhenFinishedFailure('')
            ->setDisplayCategoryName(0)
            ->setPassPercentage(0)
            ->setPreventBackwards(0)
            ->setHideQuestionTitle(false)
            ->setHideQuestionNumber(0)
            ->setShowPreviousButton(true)
            ->setNotifications('')
            ->setAutoLaunch(false)
            ->setHideAttemptsTable(false)
            ->setPageResultConfiguration([])
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        if ($randomQuestions) {
            $quiz->setQuestionSelectionType(2);
        }

        $this->entityManager->persist($quiz);

        return $quiz;
    }

    /**
     * @param array<string, array<string, mixed>> $questions
     *
     * @return array{importedCount: int, skippedCount: int, errors: array<int, string>}
     */
    private function createQuestions(CQuiz $quiz, array $questions, Course $course, ?Session $session, ?ZipArchive $archive = null): array
    {
        $importedCount = 0;
        $skippedCount = 0;
        $errors = [];
        $questionOrder = 1;

        foreach ($questions as $identifier => $questionData) {
            $questionType = (int) ($questionData['type'] ?? 0);
            if (!empty($questionData['special_item_invalid'])) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its special interaction is invalid.', (string) $identifier);

                continue;
            }
            if (null !== ($questionData['true_false_type'] ?? null)
                && (!\in_array($questionType, [self::MULTIPLE_ANSWER_TRUE_FALSE, self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE, self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY], true)
                    || !\is_array($questionData['true_false_items'] ?? null))) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its True/False item is invalid.', (string) $identifier);

                continue;
            }
            if (!empty($questionData['unique_answer_image']) && self::UNIQUE_ANSWER_IMAGE !== $questionType) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its image-choice structure is invalid.', (string) $identifier);

                continue;
            }
            if (!empty($questionData['multiple_dropdown']) && self::MULTIPLE_ANSWER_DROPDOWN !== $questionType) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its multiple-answer dropdown is invalid.', (string) $identifier);

                continue;
            }
            if (!empty($questionData['unique_unknown'])
                && (self::UNIQUE_ANSWER_NO_OPTION !== $questionType
                    || !Qti2UniqueAnswerUnknownMarker::hasValidUnknownChoice($questionData))) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its fixed unknown answer is invalid.', (string) $identifier);

                continue;
            }
            if (!isset(self::SUPPORTED_TYPES[$questionType])) {
                ++$skippedCount;

                continue;
            }

            $title = $this->formatPlainText(strip_tags((string) ($questionData['title'] ?? '')));
            if ('' === $title) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because it has no title.', (string) $identifier);

                continue;
            }

            if (self::DRAGGABLE === $questionType && !\is_array($questionData['ordered_items'] ?? null)) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its orderInteraction is invalid.', (string) $identifier);

                continue;
            }

            $matchingRows = null;
            if (\in_array($questionType, [self::MATCHING, self::MATCHING_DRAGGABLE], true)) {
                $matchingRows = $this->buildMatchingAnswerRows($questionData);
                if ([] === $matchingRows['items']) {
                    ++$skippedCount;
                    $errors[] = \sprintf('QTI question %s skipped because it has no matching associations.', (string) $identifier);

                    continue;
                }
            }

            $special = $questionData['special_item'] ?? null;
            if (\in_array($questionType, [self::HOTSPOT, self::GRAPHIC_ORDER, self::ORAL, self::UPLOAD], true)
                && (!\is_array($special) || (int) ($special['type'] ?? 0) !== $questionType)) {
                ++$skippedCount;
                $errors[] = \sprintf('QTI question %s skipped because its graphic or upload interaction is invalid.', (string) $identifier);

                continue;
            }
            $description = (string) ($questionData['description'] ?? '');
            $question = $this->createQuestion($quiz, $course, $session, $title, $description, $questionType, 0.0, $questionOrder);
            $category = $this->findOrCreateQuestionCategory((string) ($questionData['category'] ?? ''), $course, $session);
            if ($category instanceof CQuizQuestionCategory) {
                $question->updateCategory($category);
            }

            if (self::FILL_IN_BLANKS === $questionType) {
                [$answerString, $totalWeight] = $this->buildFibAnswerString($questionData);
                $question->setPonderation($totalWeight);
                if (true === ($questionData['fib_case_insensitive'] ?? false)) {
                    $question->setExtra('case:false');
                }
                $this->createSingleAnswer($question, $answerString, 0, '', $totalWeight, 1);
            } elseif (self::FREE_ANSWER === $questionType) {
                $question->setPonderation($this->scoreFromValue($questionData['weighting'][0] ?? 0));
            } elseif (\in_array($questionType, [self::ORAL, self::UPLOAD], true)) {
                $question->setPonderation((float) $special['score']);
            } elseif (\in_array($questionType, [self::HOTSPOT, self::GRAPHIC_ORDER], true)) {
                if (null === $archive || null === $this->questionImageMedia) {
                    throw new BadRequestHttpException('QTI hotspot import requires the question image storage service.');
                }
                $this->entityManager->flush();
                $this->questionImageMedia->importQuestionImage($question, $archive, (string) $special['image']);
                $totalWeight = 0.0;
                foreach ($special['zones'] as $position => $zone) {
                    $answer = $this->createSingleAnswer($question, $zone['answer'], 0, '', (float) $zone['score'], $position + 1);
                    $answer->setHotspotType($zone['hotspotType'])->setHotspotCoordinates($zone['coordinates']);
                    $totalWeight += (float) $zone['score'];
                }
                $question->setPonderation($totalWeight > 0 ? $totalWeight : (float) $special['score']);
            } elseif (null !== $matchingRows) {
                $this->createMatchingAnswers($question, $matchingRows);
            } elseif (self::DRAGGABLE === $questionType) {
                $this->createDraggableAnswers($question, $questionData['ordered_items']);
            } elseif (\in_array($questionType, [self::MULTIPLE_ANSWER_TRUE_FALSE, self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE, self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY], true)) {
                $this->createTrueFalseAnswers($question, $questionData['true_false_items']);
            } elseif (self::MULTIPLE_ANSWER_COMBINATION === $questionType) {
                $this->createExactCombinationAnswers($question, $questionData);
            } else {
                if (self::UNIQUE_ANSWER_IMAGE === $questionType) {
                    if (null === $archive || null === $this->questionImageMedia) {
                        throw new BadRequestHttpException('QTI image import requires the image storage service.');
                    }
                    $this->entityManager->flush();
                    foreach ($questionData['answer'] ?? [] as $answerId => $answer) {
                        $questionData['answer'][$answerId]['value'] = QtiImportHtmlSanitizer::sanitize(
                            $this->questionImageMedia->importHtml((string) ($answer['value'] ?? ''), $archive, $question)
                        );
                    }
                }
                $this->createChoiceAnswers($question, $questionData);
            }

            ++$importedCount;
            ++$questionOrder;
        }

        return [
            'importedCount' => $importedCount,
            'skippedCount' => $skippedCount,
            'errors' => $errors,
        ];
    }

    private function createQuestion(
        CQuiz $quiz,
        Course $course,
        ?Session $session,
        string $title,
        string $description,
        int $type,
        float $ponderation,
        int $questionOrder,
    ): CQuizQuestion {
        $question = new CQuizQuestion();
        $question
            ->setQuestion($title)
            ->setDescription($description)
            ->setFeedback('')
            ->setExtra(null)
            ->setType($type)
            ->setLevel(0)
            ->setPosition($questionOrder)
            ->setPonderation($ponderation)
            ->setMandatory(0)
            ->setDuration(null)
            ->setParentMediaId(null)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;
        $this->entityManager->persist($question);

        $relation = new CQuizRelQuestion();
        $relation
            ->setQuiz($quiz)
            ->setQuestion($question)
            ->setQuestionOrder($questionOrder)
        ;
        $this->entityManager->persist($relation);

        return $question;
    }

    /**
     * @param array{items: list<array{answer: string, choice: int}>, scores: array{float, float, float}, score: float} $data
     */
    private function createTrueFalseAnswers(CQuizQuestion $question, array $data): void
    {
        $optionIds = [];
        $certainty = self::MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === (int) $question->getType();
        $titles = $certainty
            ? [1 => 'True', 2 => 'False', 3 => '50%', 4 => '60%', 5 => '70%', 6 => '80%', 7 => '90%', 8 => '100%']
            : [1 => 'True', 2 => 'False', 3 => "Don't know"];
        foreach ($titles as $position => $title) {
            $option = new CQuizQuestionOption();
            $option->setQuestion($question)->setTitle($title)->setPosition($position);
            $this->entityManager->persist($option);
            $optionIds[$position] = $option;
        }
        // Answer.correct stores the actual option iid rather than its position.
        $this->entityManager->flush();
        $combination = self::MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE === (int) $question->getType();
        $total = $combination ? $data['score'] : $data['scores'][0] * \count($data['items']);
        $question->setPonderation($total);
        if (!$combination) {
            $question->setExtra(implode(':', array_map('strval', $data['scores'])));
        }
        foreach ($data['items'] as $index => $item) {
            $choiceId = (int) $optionIds[$item['choice']]->getIid();
            $this->createSingleAnswer(
                $question,
                $item['answer'],
                $choiceId,
                '',
                $combination && 0 === $index ? $data['score'] : 0.0,
                $index + 1
            );
        }
    }

    /**
     * @param array<string, mixed> $questionData
     */
    private function createChoiceAnswers(CQuizQuestion $question, array $questionData): void
    {
        $answerList = \is_array($questionData['answer'] ?? null) ? $questionData['answer'] : [];
        $correctAnswersRaw = $questionData['correct_answers'] ?? null;
        $correctAnswerIds = \is_array($correctAnswersRaw) ? array_values($correctAnswersRaw) : [];
        $defaultWeight = $this->scoreFromValue($questionData['default_weighting'] ?? 0);
        $totalCorrectWeight = 0.0;
        $position = 1;

        foreach ($answerList as $key => $answerData) {
            $answerData = \is_array($answerData) ? $answerData : [];
            $answerValue = self::UNIQUE_ANSWER_IMAGE === (int) $question->getType()
                ? QtiImportHtmlSanitizer::sanitize((string) ($answerData['value'] ?? ''))
                : $this->formatHtml((string) ($answerData['value'] ?? ''));
            $answerFeedback = $this->formatHtml((string) ($answerData['feedback'] ?? ''));
            $isCorrect = \in_array((string) $key, array_map('strval', $correctAnswerIds), true);
            $weight = $defaultWeight;
            if (isset($questionData['weighting']) && \is_array($questionData['weighting']) && \array_key_exists((string) $key, $questionData['weighting'])) {
                $weight = $this->scoreFromValue($questionData['weighting'][(string) $key]);
            }

            $unknown = self::UNIQUE_ANSWER_NO_OPTION === (int) $question->getType()
                && Qti2UniqueAnswerUnknownMarker::UNKNOWN_IDENTIFIER === (string) $key;
            if ($unknown) {
                $weight = 0.0;
                $isCorrect = false;
                $answerValue = QtiImportHtmlSanitizer::sanitize($answerValue);
            }
            $this->createSingleAnswer(
                $question,
                $answerValue,
                $isCorrect ? 1 : 0,
                $answerFeedback,
                $weight,
                $unknown ? Qti2UniqueAnswerUnknownMarker::UNKNOWN_POSITION : $position
            );
            if ($isCorrect) {
                $totalCorrectWeight += $weight;
            }
            if (!$unknown) {
                ++$position;
            }
        }

        $question->setPonderation($totalCorrectWeight);
    }

    /**
     * @param array{orientation: string, items: list<array{answer: string, target: int, weight: float}>} $data
     */
    private function createDraggableAnswers(CQuizQuestion $question, array $data): void
    {
        $items = $data['items'];
        $count = \count($items);
        $question->setExtra($data['orientation']);
        for ($position = 1; $position <= $count; ++$position) {
            $this->createSingleAnswer($question, (string) $position, 0, '', 0.0, $position);
        }
        $score = 0.0;
        foreach ($items as $index => $item) {
            $weight = $item['weight'];
            $this->createSingleAnswer($question, $item['answer'], $item['target'], '', $weight, $count + $index + 1);
            $score += $weight;
        }
        $question->setPonderation($score);
    }

    /**
     * Exact combination answers: the whole question score is stored on the first answer, the others weigh 0.
     *
     * @param array<string, mixed> $questionData
     */
    private function createExactCombinationAnswers(CQuizQuestion $question, array $questionData): void
    {
        $answerList = \is_array($questionData['answer'] ?? null) ? $questionData['answer'] : [];
        $correctAnswersRaw = $questionData['correct_answers'] ?? null;
        $correctAnswerIds = array_map('strval', \is_array($correctAnswersRaw) ? array_values($correctAnswersRaw) : []);
        $score = $this->scoreFromValue($questionData['combination_score'] ?? 0);
        $position = 1;

        foreach ($answerList as $key => $answerData) {
            $answerData = \is_array($answerData) ? $answerData : [];
            $this->createSingleAnswer(
                $question,
                $this->formatHtml((string) ($answerData['value'] ?? '')),
                \in_array((string) $key, $correctAnswerIds, true) ? 1 : 0,
                $this->formatHtml((string) ($answerData['feedback'] ?? '')),
                1 === $position ? $score : 0.0,
                $position
            );
            ++$position;
        }

        $question->setPonderation($score);
    }

    /**
     * Stores a matchInteraction the way Chamilo stores Matching questions: one row per option
     * (second simpleMatchSet, correct = 0) followed by one row per item to match (first simpleMatchSet),
     * whose "correct" field holds the iid of the option it must be associated with.
     *
     * @param array{options: array<int, string>, items: array<int, array{answer: string, option: int, weight: float}>} $rows
     */
    private function createMatchingAnswers(CQuizQuestion $question, array $rows): void
    {
        $optionAnswers = [];
        $position = 1;

        foreach ($rows['options'] as $optionText) {
            $optionAnswers[$position] = $this->createSingleAnswer($question, $optionText, 0, '', 0.0, $position);
            ++$position;
        }

        // The items reference the options by iid, so the options must have one first.
        $this->entityManager->flush();

        $totalWeight = 0.0;
        foreach ($rows['items'] as $item) {
            $optionIid = (int) $optionAnswers[$item['option']]->getIid();
            $this->createSingleAnswer($question, $item['answer'], $optionIid, '', $item['weight'], $position);
            $totalWeight += $item['weight'];
            ++$position;
        }

        $question->setPonderation($totalWeight);
    }

    /**
     * @param array<string, mixed> $questionData
     *
     * @return array{options: array<int, string>, items: array<int, array{answer: string, option: int, weight: float}>}
     */
    private function buildMatchingAnswerRows(array $questionData): array
    {
        $sets = \is_array($questionData['answer'] ?? null) ? array_values($questionData['answer']) : [];
        $leftChoices = \is_array($sets[0] ?? null) ? $sets[0] : [];
        $rightChoices = \is_array($sets[1] ?? null) ? $sets[1] : [];
        $weights = \is_array($questionData['weighting'] ?? null) ? $questionData['weighting'] : [];
        $defaultWeight = $this->scoreFromValue($questionData['default_weighting'] ?? 0);

        // Associations are "<source> <target>" directed pairs, the source being an item of the first set.
        $matches = [];
        $correctAnswers = \is_array($questionData['correct_answers'] ?? null) ? $questionData['correct_answers'] : [];
        foreach ($correctAnswers as $pair) {
            $pair = (string) $pair;
            $parts = preg_split('/\s+/', trim($pair)) ?: [];
            if (2 !== \count($parts)) {
                continue;
            }
            [$source, $target] = $parts;
            if (isset($rightChoices[$source], $leftChoices[$target])) {
                [$source, $target] = [$target, $source];
            }
            if (isset($leftChoices[$source], $rightChoices[$target]) && !isset($matches[$source])) {
                $matches[$source] = [
                    'target' => $target,
                    'weight' => \array_key_exists($pair, $weights) ? $this->scoreFromValue($weights[$pair]) : $defaultWeight,
                ];
            }
        }

        $options = [];
        $optionPositions = [];
        foreach ($rightChoices as $choiceId => $choiceText) {
            $options[] = QtiImportHtmlSanitizer::sanitize($this->formatHtml((string) $choiceText));
            $optionPositions[(string) $choiceId] = \count($options);
        }

        $items = [];
        foreach ($leftChoices as $choiceId => $choiceText) {
            // Chamilo cannot store an item without a correct option, so such distractors are dropped.
            $match = $matches[(string) $choiceId] ?? null;
            if (null === $match) {
                continue;
            }
            $items[] = [
                'answer' => QtiImportHtmlSanitizer::sanitize($this->formatHtml((string) $choiceText)),
                'option' => $optionPositions[$match['target']],
                'weight' => $match['weight'],
            ];
        }

        return ['options' => $options, 'items' => $items];
    }

    private function createSingleAnswer(CQuizQuestion $question, string $answerText, int $correct, string $comment, float $weight, int $position): CQuizAnswer
    {
        $answer = new CQuizAnswer();
        $answer
            ->setQuestion($question)
            ->setAnswer($answerText)
            ->setCorrect($correct)
            ->setComment($comment)
            ->setPonderation($weight)
            ->setPosition($position)
        ;
        $this->entityManager->persist($answer);

        return $answer;
    }

    /**
     * @param array<string, mixed> $questionData
     *
     * @return array{0: string, 1: float}
     */
    private function buildFibAnswerString(array $questionData): array
    {
        $text = trim((string) ($questionData['response_text'] ?? ''));
        $looksEmptyOrWrong = '' === $text
            || (!str_contains($text, '[') && !str_contains($text, '::') && !str_contains($text, '**claroline_start**'));

        if ($looksEmptyOrWrong && isset($questionData['correct_answers']) && \is_array($questionData['correct_answers'])) {
            foreach ($questionData['correct_answers'] as $key => $value) {
                if (str_starts_with((string) $key, 'fill_')) {
                    $text = trim((string) $value);

                    break;
                }
            }
        }

        $text = str_replace("\xc2\xa0", ' ', $this->formatHtml($text));
        $text = trim($text);

        $existing = $this->parseExistingFibMeta($text);
        if (null !== $existing) {
            // The text comes from the package: clean its HTML, keeping the blanks.
            return QtiImportHtmlSanitizer::sanitizeFillBlanksAnswer($existing[0], (float) $existing[1]);
        }

        $text = str_replace('::', '', $text);
        $text = str_replace("\xc2\xa0", ' ', $text);
        $weightsMap = \is_array($questionData['weighting'] ?? null) ? $questionData['weighting'] : [];
        preg_match_all('/\[[^\]]*\]/', $text, $matches);
        $weights = [];
        $sizes = [];
        $total = 0.0;

        // Scores read from each blank's own mapping, when they can be matched to the blanks of the text.
        $blankWeights = [];
        if (\is_array($questionData['blank_weights'] ?? null)) {
            foreach ($questionData['blank_weights'] as $blankWeight) {
                $blankWeights[] = is_numeric($blankWeight) ? (float) $blankWeight : null;
            }
        }
        if (\count($blankWeights) !== \count($matches[0])) {
            $blankWeights = [];
        }

        foreach ($matches[0] as $blankIndex => $blankRaw) {
            $inside = trim((string) $blankRaw, '[]');
            $correct = $inside;
            if (str_contains($correct, '||')) {
                $parts = explode('||', $correct);
                $correct = $parts[0] ?? $correct;
            } elseif (str_contains($correct, '|')) {
                $parts = explode('|', $correct);
                $correct = $parts[0] ?? $correct;
            }
            $correct = trim((string) $correct);
            $weight = 1.0;
            if (isset($blankWeights[$blankIndex]) && is_finite($blankWeights[$blankIndex])) {
                $weight = $blankWeights[$blankIndex];
            } elseif ('' !== $correct && \array_key_exists($correct, $weightsMap)) {
                $weight = $this->scoreFromValue($weightsMap[$correct]);
            }
            $weights[] = $weight;
            $sizes[] = 200;
            $total += $weight;
        }

        if ([] !== $weights) {
            $text .= '::'.implode(',', $weights).':'.implode(',', $sizes);
        }

        $text .= ':0@0';

        // The text comes from the package: clean its HTML, keeping the blanks.
        return QtiImportHtmlSanitizer::sanitizeFillBlanksAnswer($text, (float) $total);
    }

    /**
     * @return array{0: string, 1: float}|null
     */
    private function parseExistingFibMeta(string $text): ?array
    {
        $position = strrpos(trim($text), '::');
        if (false === $position) {
            return null;
        }

        $tail = substr($text, $position + 2);
        if (1 === preg_match('/^([0-9]+(?:\.[0-9]+)?(?:,[0-9]+(?:\.[0-9]+)?)*)\:([0-9]+(?:,[0-9]+)*)\:(\d+)@(\d+)$/', $tail, $matches)) {
            $weights = array_map('floatval', explode(',', $matches[1]));

            return [$text, array_sum($weights)];
        }

        if (1 === preg_match('/^([0-9]+(?:\.[0-9]+)?(?:,[0-9]+(?:\.[0-9]+)?)*)\:([0-9]+(?:,[0-9]+)*)\:(\d+)@$/', $tail, $matches)) {
            $weights = array_map('floatval', explode(',', $matches[1]));

            return [$text.'0', array_sum($weights)];
        }

        return null;
    }

    private function scoreFromValue(mixed $value): float
    {
        $value = str_replace(',', '.', trim((string) $value));
        if ('' === $value || !is_numeric($value)) {
            return 0.0;
        }

        return (float) $value;
    }

    private function formatPlainText(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function formatHtml(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function findOrCreateQuestionCategory(string $categoryTitle, Course $course, ?Session $session): ?CQuizQuestionCategory
    {
        $categoryTitle = $this->formatPlainText(strip_tags($categoryTitle));
        if ('' === $categoryTitle) {
            return null;
        }

        $existingCategory = $this->questionCategoryRepository->findCourseResourceByTitle($categoryTitle, $course->getResourceNode(), $course);
        if ($existingCategory instanceof CQuizQuestionCategory) {
            return $existingCategory;
        }

        $category = new CQuizQuestionCategory();
        $category
            ->setTitle($categoryTitle)
            ->setDescription('')
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;
        $this->questionCategoryRepository->create($category);

        return $category;
    }
}
