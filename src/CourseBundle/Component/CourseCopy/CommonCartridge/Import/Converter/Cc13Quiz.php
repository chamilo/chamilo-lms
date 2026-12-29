<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Converter;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\FormatHelper;
use Chamilo\CoreBundle\Service\Exercise\QtiImportHtmlSanitizer;
use Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Cc1p3Convert;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use FillBlanks;
use Throwable;

use const ENT_HTML5;
use const ENT_NOQUOTES;
use const ENT_QUOTES;

/**
 * CC 1.3 Quiz importer (namespace-agnostic / no legacy constants).
 * - Uses string keys ('quiz', 'question_bank') created by Cc1p3Convert::$instances.
 * - Accepts CC profile strings and normalizes (e.g., "cc.multiple_choice.v0p1" -> "multiple_choice").
 */
class Cc13Quiz extends Cc13Entities
{
    /**
     * Extracts quiz data (non-question-bank) from QTI assessments.
     */
    public function generateData()
    {
        $data = [];
        $instances = $this->generateInstances();
        if (!empty($instances)) {
            foreach ($instances as $instance) {
                if (0 === (int) ($instance['is_question_bank'] ?? 0)) {
                    $data[] = $this->getQuizData($instance);
                }
            }
        }

        return $data;
    }

    /**
     * Creates a test with its questions and answers.
     *
     * @param array<string, mixed>  $quiz
     * @param array<string, string> $fileUrls path inside the package => address of its document
     *
     * @return int how many questions were created
     */
    public function storeQuiz(array $quiz, array $fileUrls = []): int
    {
        $title = $this->plainText((string) ($quiz['title'] ?? ''));
        $title = '' !== $title ? $title : 'Quiz';
        $baseDir = (string) ($quiz['base_dir'] ?? '');
        $clean = fn (mixed $html): string => QtiImportHtmlSanitizer::sanitize($this->linkPackageFiles((string) $html, $fileUrls, $baseDir));

        // Everything is read before anything is saved, so that a test is never left half made.
        $questions = [];
        foreach ($quiz['questions'] ?? [] as $data) {
            $question = $this->prepareQuestion($data, $clean);
            if (null === $question) {
                $name = $this->plainText((string) ($data['name'] ?? ''));
                $text = FormatHelper::excerpt((string) ($data['title'] ?? ''), 80);
                $this->addFailure('question', $title.': '.('' !== $name ? $name : $text), 'question_type');

                continue;
            }
            $questions[] = $question;
        }
        if ([] === $questions) {
            $this->addFailure('test', $title, 'no_questions');

            return 0;
        }

        $em = Container::getEntityManager();
        $course = Container::getCidReqHelper()->getDoctrineCourseEntity();
        $session = Container::getCidReqHelper()->getDoctrineSessionEntity();

        $test = (new CQuiz())
            ->setTitle($title)
            ->setDescription($clean($quiz['description'] ?? ''))
            ->setType(CQuiz::ONE_PER_PAGE)
            ->setRandom(0)
            ->setRandomAnswers(!empty($quiz['shuffleanswers']))
            ->setResultsDisabled(0)
            ->setMaxAttempt(max(0, (int) ($quiz['max_attempts'] ?? 0)))
            ->setFeedbackType(0)
            ->setExpiredTime(max(0, (int) ($quiz['timelimit'] ?? 0)))
            ->setPropagateNeg(0)
            ->setSaveCorrectAnswers(0)
            ->setReviewAnswers(0)
            ->setRandomByCategory(0)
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
        $em->persist($test);

        foreach ($questions as $index => $data) {
            $position = $index + 1;
            $question = (new CQuizQuestion())
                ->setQuestion($data['title'])
                ->setDescription($data['description'])
                ->setFeedback($data['feedback'])
                ->setExtra($data['extra'])
                ->setType($data['type'])
                ->setLevel(1)
                ->setPosition($position)
                ->setPonderation($data['weight'])
                ->setMandatory(0)
                ->setDuration(null)
                ->setParentMediaId(null)
                ->setParent($course)
                ->addCourseLink($course, $session)
            ;
            $em->persist($question);
            $em->persist((new CQuizRelQuestion())->setQuiz($test)->setQuestion($question)->setQuestionOrder($position));

            foreach ($data['answers'] as $answerIndex => $answer) {
                $em->persist(
                    (new CQuizAnswer())
                        ->setQuestion($question)
                        ->setAnswer($answer['text'])
                        ->setCorrect($answer['correct'] ? 1 : 0)
                        ->setComment($answer['comment'])
                        ->setPonderation($answer['weight'])
                        ->setPosition($answerIndex + 1)
                );
            }
        }
        $em->flush();

        return \count($questions);
    }

    /**
     * @param array<int, array<string, mixed>> $quizzes
     * @param array<string, string>            $fileUrls path inside the package => address of its document
     *
     * @return array{tests: int, questions: int} how many were created
     */
    public function storeQuizzes(array $quizzes, array $fileUrls = []): array
    {
        $tests = 0;
        $questions = 0;
        foreach ($quizzes as $quiz) {
            try {
                $created = $this->storeQuiz($quiz, $fileUrls);
            } catch (Throwable $e) {
                Cc1p3Convert::logAction('CC import: test failed', ['error' => $e->getMessage()], false);
                $this->addFailure('test', (string) ($quiz['title'] ?? ''), 'error');

                continue;
            }
            $tests += $created > 0 ? 1 : 0;
            $questions += $created;
        }

        return ['tests' => $tests, 'questions' => $questions];
    }

    public function getQuizData($instance)
    {
        $values = [];
        if (!empty($instance)) {
            $values = [
                'id' => $instance['id'],
                'title' => $instance['title'],
                'description' => $instance['description'],
                'timelimit' => $instance['options']['timelimit'],
                'max_attempts' => $instance['options']['max_attempts'],
                'base_dir' => $instance['base_dir'],
                'questions' => array_values($instance['questions']),
            ];
        }

        return $values;
    }

    /**
     * A question of the package as Chamilo keeps it, or null when Chamilo cannot have it.
     *
     * @param array<string, mixed>    $data
     * @param callable(mixed): string $clean
     *
     * @return array{type: int, title: string, description: string, feedback: string, extra: ?string, weight: float, answers: list<array{text: string, correct: bool, comment: string, weight: float}>}|null
     */
    private function prepareQuestion(array $data, callable $clean): ?array
    {
        $grade = (float) ($data['defaultgrade'] ?? 1);
        $text = $clean($data['title'] ?? '');
        $name = $this->plainText((string) ($data['name'] ?? ''));
        // Chamilo exports the title of a question at the start of its text too.
        $heading = '<p>'.htmlspecialchars($name, ENT_NOQUOTES, 'UTF-8').'</p>';
        if ('' !== $name && str_starts_with($text, $heading)) {
            $text = trim(substr($text, \strlen($heading)));
        }
        $answers = \is_array($data['answers'] ?? null) ? array_values($data['answers']) : [];
        $right = array_filter($answers, static fn (array $answer): bool => (float) $answer['score'] > 0);
        $extra = null;
        $prepared = [];

        switch ($data['qtype'] ?? '') {
            case 'unique_answer':
            case 'multiple_answer':
                if ([] === $right) {
                    return null;
                }
                $type = 'unique_answer' === $data['qtype'] ? UNIQUE_ANSWER : MULTIPLE_ANSWER;
                foreach ($answers as $answer) {
                    $prepared[] = [
                        'text' => $clean($answer['title']),
                        'correct' => (float) $answer['score'] > 0,
                        'comment' => $clean($answer['feedback'] ?? ''),
                        'weight' => round((float) $answer['score'] * $grade, 6),
                    ];
                }

                break;

            case 'fib':
                $words = [];
                foreach ($right as $answer) {
                    $word = trim(str_replace('|', ' ', (string) $answer['title']), " \t\n\r*");
                    if ('' !== $word) {
                        $words[] = $word;
                    }
                }
                $blank = $this->buildBlank($text, array_values(array_unique($words)), $grade);
                if (null === $blank) {
                    return null;
                }
                $type = FILL_IN_BLANKS;
                $extra = [] === array_filter($right, static fn (array $answer): bool => !empty($answer['case'])) ? 'case:false' : null;
                $prepared[] = [
                    'text' => $blank,
                    'correct' => false,
                    'comment' => $clean(implode(' ', array_filter(array_column($right, 'feedback')))),
                    'weight' => $grade,
                ];

                break;

            case 'essay':
                $type = FREE_ANSWER;

                break;

            default:
                return null;
        }

        $plain = $this->plainText($text);
        $title = '' !== $name ? $name : trim(FormatHelper::excerpt($text, 100));
        // The text of a fill in the blanks question goes with its blank.
        $isTitleEnough = FILL_IN_BLANKS === $type
            || ($plain === $title && strip_tags($text, ['p', 'br', 'span', 'div']) === $text);

        return [
            'type' => $type,
            'title' => '' !== $title ? $title : 'Question',
            'description' => $isTitleEnough ? '' : $text,
            'feedback' => $clean($data['feedback'] ?? ''),
            'extra' => $extra,
            'weight' => $grade,
            'answers' => $prepared,
        ];
    }

    /**
     * The text and its blank, as Chamilo keeps them: "text [word||other word]::score:size:separator@0".
     *
     * @param list<string> $words any of them is right
     */
    private function buildBlank(string $text, array $words, float $grade): ?string
    {
        if ([] === $words) {
            return null;
        }

        // The marks around the blank must not be anywhere else.
        $text = str_replace('::', ':', $text);
        $used = $text.implode('', $words);
        foreach (FillBlanks::getAllowedSeparator() as $number => [$start, $end]) {
            if (str_contains($used, $start) || str_contains($used, $end)) {
                continue;
            }
            $blank = $start.implode('||', $words).$end;
            // The text can have a line where the blank goes ("The capital is ____."), outside of its tags.
            $parts = preg_split('/_{3,}(?![^<>]*>)/', $text) ?: [];
            $answer = (2 === \count($parts) ? implode($blank, $parts) : $text.'<p>'.$blank.'</p>').'::'.$grade.':200:'.$number.'@0';

            return QtiImportHtmlSanitizer::sanitizeFillBlanksAnswer($answer, $grade)[0];
        }

        return null;
    }

    private function plainText(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * What a <mattext> says, as HTML.
     */
    private function mattext(?DOMNode $textNode): string
    {
        $element = $textNode?->parentNode;
        if (!$element instanceof DOMElement) {
            return '';
        }
        $text = $element->textContent;

        return 0 === strcasecmp('text/plain', $element->getAttribute('texttype')) ? htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8') : $text;
    }

    /**
     * Build instances from Cc1p3Convert::$instances for both assessments and banks.
     * Uses string keys as produced by the converter ('quiz', 'question_bank').
     */
    private function generateInstances()
    {
        $lastInstanceId = 0;
        $lastQuestionId = 0;
        $lastAnswerId = 0;

        $instances = [];

        // Keys as filled by Cc1p3Convert::createInstances()
        $types = ['quiz', 'question_bank'];

        foreach ($types as $type) {
            if (empty(Cc1p3Convert::$instances['instances'][$type])) {
                continue;
            }
            foreach (Cc1p3Convert::$instances['instances'][$type] as $instance) {
                $is_question_bank = ('quiz' === $type) ? 0 : 1;
                if (1 === $is_question_bank) {
                    $this->addFailure('question_bank', (string) $instance['title'], 'unsupported');

                    continue;
                }

                // Path to assessment.xml
                $assessmentFile = $this->getExternalXml($instance['resource_identifier']);

                if (empty($assessmentFile)) {
                    $this->addFailure('test', (string) $instance['title'], 'file_missing');

                    continue;
                }

                $assessmentPath = self::safeResolveInside(Cc1p3Convert::$pathToManifestFolder, (string) $assessmentFile);
                if (null === $assessmentPath) {
                    $this->addFailure('test', (string) $instance['title'], 'file_missing');

                    continue;
                }

                $assessment = $this->loadXmlResource($assessmentPath);

                if (null === $assessment->documentElement) {
                    $this->addFailure('test', (string) $instance['title'], 'file_missing');

                    continue;
                }
                if ('' === (string) $instance['title']) {
                    $instance['title'] = trim((string) $this->xp($assessment)->evaluate('string(//*[local-name()="assessment"]/@title)'));
                }

                Cc1p3Convert::logAction(
                    'QTI loaded',
                    [
                        'resource' => $assessmentFile,
                        'rootNS' => (string) ($assessment->documentElement?->namespaceURI ?? ''),
                    ]
                );

                $replaceValues = ['unlimited' => 0];

                $questions = $this->getQuestions($assessment, $lastQuestionId, $lastAnswerId, \dirname($assessmentFile), $is_question_bank);
                $questionCount = \is_array($questions) ? \count($questions) : 0;

                Cc1p3Convert::logAction(
                    'QTI questions detected',
                    [
                        'resource' => $assessmentFile,
                        'count' => (int) $questionCount,
                    ]
                );

                if (0 === $questionCount) {
                    $this->addFailure('test', (string) $instance['title'], 'no_questions');
                } else {
                    $lastInstanceId++;

                    $instances[$instance['resource_identifier']]['questions'] = $questions;
                    $instances[$instance['resource_identifier']]['id'] = $lastInstanceId;
                    $instances[$instance['resource_identifier']]['title'] = $instance['title'];
                    $instances[$instance['resource_identifier']]['description'] = $this->getQuizDescription($assessment);
                    $instances[$instance['resource_identifier']]['is_question_bank'] = $is_question_bank;
                    $instances[$instance['resource_identifier']]['base_dir'] = trim(\dirname($assessmentFile), './');
                    $instances[$instance['resource_identifier']]['options']['timelimit'] = $this->getGlobalConfig($assessment, 'qmd_timelimit', 0);
                    $instances[$instance['resource_identifier']]['options']['max_attempts'] = $this->getGlobalConfig($assessment, 'cc_maxattempts', 0, $replaceValues);
                }
            }
        }

        return $instances;
    }

    private function getGlobalConfig($assessment, $option, $defaultValue, $replaceValues = '')
    {
        $xp = $this->xp($assessment);
        $nodes = $xp->query(
            '/*[local-name()="questestinterop"]/*[local-name()="assessment"]'
            .'/*[local-name()="qtimetadata"]/*[local-name()="qtimetadatafield"]'
        );

        $response = '';
        foreach ($nodes as $field) {
            $label = $xp->query('*[local-name()="fieldlabel"]/text()', $field)->item(0)?->nodeValue ?? '';
            if (0 === strcasecmp((string) $label, (string) $option)) {
                $response = $xp->query('*[local-name()="fieldentry"]/text()', $field)->item(0)?->nodeValue ?? '';

                break;
            }
        }

        $response = trim((string) $response);

        if (!empty($replaceValues)) {
            foreach ($replaceValues as $key => $value) {
                $response = ($key == $response) ? (string) $value : $response;
            }
        }

        return ('' === $response) ? $defaultValue : $response;
    }

    private function getQuizDescription(DOMDocument $assessment): string
    {
        $xp = $this->xp($assessment);
        $n = $xp->query(
            '/*[local-name()="questestinterop"]/*[local-name()="assessment"]'
            .'/*[local-name()="rubric"]/*[local-name()="material"]/*[local-name()="mattext"]/text()'
        );

        return $this->mattext($n ? $n->item(0) : null);
    }

    private function getQuestions($assessment, &$lastQuestionId, &$last_answer_id, $rootPath, $is_question_bank)
    {
        $questions = [];
        $xp = $this->xp($assessment);

        $itemPath = $is_question_bank
            ? '/*[local-name()="questestinterop"]/*[local-name()="objectbank"]/*[local-name()="item"]'
            : '/*[local-name()="questestinterop"]/*[local-name()="assessment"]/*[local-name()="section"]/*[local-name()="item"]';

        $items = $xp->query($itemPath);

        foreach ($items as $item) {
            $questionIdentifier = trim((string) ($item->getAttribute('ident') ?? ''));
            if ('' === $questionIdentifier) {
                continue;
            }

            // Title inside <presentation> (with/without <flow>)
            $titleNode = $xp->query(
                '(*[local-name()="presentation"]/*[local-name()="flow"]/*[local-name()="material"]/*[local-name()="mattext"]'
                .' | *[local-name()="presentation"]/*[local-name()="material"]/*[local-name()="mattext"])[1]/text()',
                $item
            );
            $questionTitle = $this->mattext($titleNode->item(0));

            $qTypeInfo = $this->getQuestionType($questionIdentifier, $assessment);

            $lastQuestionId++;
            $questions[$questionIdentifier]['id'] = $lastQuestionId;

            $questionTitle = $this->updateSources($questionTitle, $rootPath);
            $questionTitle = '' !== $questionTitle ? str_replace('%24', '$', $this->includeTitles($questionTitle)) : '';

            $questionname = $item->getAttribute('title') ?? '';

            $questions[$questionIdentifier]['title'] = $questionTitle;
            $questions[$questionIdentifier]['name'] = $questionname;
            $questions[$questionIdentifier]['identifier'] = $questionIdentifier;
            $questions[$questionIdentifier]['qtype'] = $qTypeInfo['qtype']; // 'unique_answer', 'multiple_answer', 'fib', 'essay'
            $questions[$questionIdentifier]['cc_type'] = $qTypeInfo['cc'];    // raw CC type string
            $questions[$questionIdentifier]['feedback'] = $this->getGeneralFeedback($assessment, $questionIdentifier);
            $questions[$questionIdentifier]['defaultgrade'] = $this->getDefaultgrade($assessment, $questionIdentifier);
            $questions[$questionIdentifier]['answers'] = $this->getAnswers($questionIdentifier, $assessment, $last_answer_id);
        }

        return !empty($questions) ? $questions : '';
    }

    private function getDefaultgrade($assessment, $questionIdentifier)
    {
        $xp = $this->xp($assessment);
        $n = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'//*[local-name()="qtimetadatafield"][*[local-name()="fieldlabel" and text()="cc_weighting"]]'
            .'/*[local-name()="fieldentry"]/text()'
        );
        $result = 1;
        if ($n && $n->length > 0) {
            $resp = (float) $n->item(0)->nodeValue;
            if ($resp >= 0) {
                $result = $resp;
            }
        }

        return $result;
    }

    private function getGeneralFeedback($assessment, $questionIdentifier)
    {
        $xp = $this->xp($assessment);

        $respconditions = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"]'
        );

        $feedbackIds = [];
        foreach ($respconditions as $rc) {
            $cont = strtolower((string) ($rc->getAttribute('continue') ?? ''));
            // With an answer in the condition, the text is the feedback of that answer.
            if ('yes' === $cont && 0 === $xp->query('*[local-name()="conditionvar"]//*[starts-with(local-name(), "var")]', $rc)->length) {
                $dfs = $xp->query('*[local-name()="displayfeedback"]', $rc);
                foreach ($dfs as $df) {
                    $link = $df->getAttribute('linkrefid') ?? '';
                    if ('' !== $link) {
                        $feedbackIds[] = $link;
                    }
                }
            }
        }

        $feedback = '';
        foreach ($feedbackIds as $fid) {
            $texts = $xp->query(
                '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
                .'/*[local-name()="itemfeedback" and @ident="'.$fid.'"]'
                .'/*[local-name()="flow_mat"]/*[local-name()="material"]/*[local-name()="mattext"]/text()'
            );
            if ($texts && $texts->length > 0) {
                $feedback .= $this->mattext($texts->item(0)).' ';
            }
        }

        return trim($feedback);
    }

    private function getFeedback($assessment, $identifier, $itemIdentifier, $questionType)
    {
        $xp = $this->xp($assessment);

        $rcs = $xp->query(
            '//*[local-name()="item" and @ident="'.$itemIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"]'
        );

        $ids = [];
        foreach ($rcs as $rc) {
            $ve = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"]/text()', $rc)
                ->item(0)?->nodeValue ?? ''
            ;
            if (0 === strcasecmp((string) $ve, (string) $identifier) || ('essay' === $questionType)) {
                $dfs = $xp->query('*[local-name()="displayfeedback"]', $rc);
                foreach ($dfs as $df) {
                    $link = $df->getAttribute('linkrefid') ?? '';
                    if ('' !== $link) {
                        $ids[] = $link;
                    }
                }
            }
        }

        $feedback = '';
        foreach ($ids as $fid) {
            $texts = $xp->query(
                '//*[local-name()="item" and @ident="'.$itemIdentifier.'"]'
                .'/*[local-name()="itemfeedback" and @ident="'.$fid.'"]'
                .'/*[local-name()="flow_mat"]/*[local-name()="material"]/*[local-name()="mattext"]/text()'
            );
            if ($texts && $texts->length > 0) {
                $feedback .= $this->mattext($texts->item(0)).' ';
            }
        }

        return trim($feedback);
    }

    /**
     * Namespace-agnostic FIB answers (Fill-in-the-blank).
     *
     * @param mixed $questionIdentifier
     * @param mixed $identifier
     * @param mixed $assessment
     * @param mixed $lastAnswerId
     */
    private function getAnswersFib($questionIdentifier, $identifier, $assessment, &$lastAnswerId)
    {
        $xp = $this->xp($assessment);

        $correct = [];
        $incorrect = [];

        // All respconditions for this item
        $responseItems = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"]'
        );

        // Find the condition with setvar=100 (correct) and collect varequal values
        $correctResp = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"][*[local-name()="setvar" and normalize-space(text())="100"]]'
        );

        if ($correctResp && $correctResp->length > 0) {
            $canswers = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"]/text()', $correctResp->item(0));
            foreach ($canswers as $cnode) {
                $answertitle = trim((string) $cnode->nodeValue);
                if ('' === $answertitle) {
                    continue;
                }
                $lastAnswerId++;
                $correct[$answertitle] = [
                    'id' => $lastAnswerId,
                    'title' => $answertitle,
                    'score' => 1,
                    'feedback' => '',
                    'case' => 'yes' === strtolower((string) $cnode->parentNode?->getAttribute('case')) ? 1 : 0,
                ];
            }
        }

        // Iterate through all respconditions to attach feedback and collect incorrects
        foreach ($responseItems as $rc) {
            // Skip the correct one (setvar=100) here
            $sv = $xp->query('*[local-name()="setvar"]/text()', $rc)->item(0)?->nodeValue ?? null;
            if (null !== $sv && '100' === trim($sv)) {
                continue;
            }

            $ve = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"]/text()', $rc);
            if (!$ve || 0 === $ve->length) {
                continue;
            }
            $answerTitle = trim((string) $ve->item(0)->nodeValue);

            // Gather feedback ids
            $dfs = $xp->query('*[local-name()="displayfeedback"]', $rc);
            $fbids = [];
            foreach ($dfs as $df) {
                $link = $df->getAttribute('linkrefid') ?? '';
                if ('' !== $link) {
                    $fbids[] = $link;
                }
            }

            // Resolve feedback text(s)
            $feedback = '';
            foreach ($fbids as $fid) {
                $fbt = $xp->query(
                    '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
                    .'/*[local-name()="itemfeedback" and @ident="'.$fid.'"]'
                    .'/*[local-name()="flow_mat"]/*[local-name()="material"]/*[local-name()="mattext"]/text()'
                );
                if ($fbt && $fbt->length > 0) {
                    $feedback .= $this->mattext($fbt->item(0)).' ';
                }
            }
            $feedback = trim($feedback);

            if (\array_key_exists($answerTitle, $correct)) {
                $correct[$answerTitle]['feedback'] = $feedback;
            } else {
                $lastAnswerId++;
                $incorrect[] = [
                    'id' => $lastAnswerId,
                    'title' => $answerTitle,
                    'score' => 0,
                    'feedback' => $feedback,
                    'case' => 0,
                ];
            }
        }

        $answers = array_merge($correct, $incorrect);

        return empty($answers) ? '' : $answers;
    }

    /**
     * Namespace-agnostic Pattern Match answers.
     *
     * @param mixed $questionIdentifier
     * @param mixed $identifier
     * @param mixed $assessment
     * @param mixed $lastAnswerId
     */
    private function getAnswersPatternMatch($questionIdentifier, $identifier, $assessment, &$lastAnswerId)
    {
        $xp = $this->xp($assessment);
        $answers = [];

        $responseItems = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"]'
        );

        foreach ($responseItems as $rc) {
            $sv = $xp->query('*[local-name()="setvar"]/text()', $rc)->item(0)?->nodeValue ?? '';
            $sv = trim((string) $sv);

            if ('' !== $sv) {
                $lastAnswerId++;

                // varequal with respident or varsubstring
                $answerTitle = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"][@respident="'.$identifier.'"]/text()', $rc)->item(0)?->nodeValue ?? '';
                $answerTitle = trim((string) $answerTitle);

                if ('' === $answerTitle) {
                    $sub = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varsubstring"][@respident="'.$identifier.'"]/text()', $rc)->item(0)?->nodeValue ?? '';
                    $sub = trim((string) $sub);
                    $answerTitle = '' !== $sub ? ('*'.$sub.'*') : '';
                }
                if ('' === $answerTitle) {
                    $answerTitle = '*';
                }

                $caseAttr = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"]/@case', $rc)->item(0)?->nodeValue ?? 'no';
                $case = 'yes' === strtolower((string) $caseAttr) ? 1 : 0;

                // Feedback
                $dfs = $xp->query('*[local-name()="displayfeedback"]', $rc);
                $fbids = [];
                foreach ($dfs as $df) {
                    $link = $df->getAttribute('linkrefid') ?? '';
                    if ('' !== $link) {
                        $fbids[] = $link;
                    }
                }
                $feedback = '';
                foreach ($fbids as $fid) {
                    $fbt = $xp->query(
                        '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
                        .'/*[local-name()="itemfeedback" and @ident="'.$fid.'"]'
                        .'/*[local-name()="flow_mat"]/*[local-name()="material"]/*[local-name()="mattext"]/text()'
                    );
                    if ($fbt && $fbt->length > 0) {
                        $feedback .= $this->mattext($fbt->item(0)).' ';
                    }
                }

                $answers[] = [
                    'id' => $lastAnswerId,
                    'title' => $answerTitle,
                    'score' => $sv,
                    'feedback' => trim($feedback),
                    'case' => $case,
                ];
            }
        }

        return empty($answers) ? '' : $answers;
    }

    private function getAnswers($identifier, $assessment, &$lastAnswerId)
    {
        $xp = $this->xp($assessment);
        $answers = [];

        $tinfo = $this->getQuestionType($identifier, $assessment);
        $ccType = $tinfo['cc']; // e.g. 'multiple_choice', 'multiple_response', 'fib', 'pattern_match', 'essay'
        $isMultiresponse = str_contains($ccType, 'multiple_response');

        if (str_contains($ccType, 'fib') || str_contains($ccType, 'pattern_match')) {
            // Find response_str ident first
            $aid = $xp->query(
                '//*[local-name()="item" and @ident="'.$identifier.'"]'
                .'/*[local-name()="presentation"]//*[local-name()="response_str"]/@ident'
            )->item(0)?->nodeValue ?? '';
            if ('' === $aid) {
                return '';
            }

            if (str_contains($ccType, 'fib')) {
                return $this->getAnswersFib($identifier, $aid, $assessment, $lastAnswerId);
            }

            return $this->getAnswersPatternMatch($identifier, $aid, $assessment, $lastAnswerId);
        }

        if (str_contains($ccType, 'essay')) {
            return '';
        }

        // multiple_choice / true_false / multiple_response
        $labels = $xp->query(
            '//*[local-name()="item" and @ident="'.$identifier.'"]'
            .'/*[local-name()="presentation"]'
            .'/*[local-name()="response_lid"]/*[local-name()="render_choice"]/*[local-name()="response_label"]'
            .' | '
            .'//*[local-name()="item" and @ident="'.$identifier.'"]'
            .'/*[local-name()="presentation"]/*[local-name()="flow"]'
            .'/*[local-name()="response_lid"]/*[local-name()="render_choice"]/*[local-name()="response_label"]'
        );

        $correctIds = [];
        $correctFrac = 1.0;

        if ($isMultiresponse) {
            // Determine how many options yield SCORE=100 to split equally.
            $c = $xp->query(
                '//*[local-name()="item" and @ident="'.$identifier.'"]'
                .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"][*[local-name()="setvar" and normalize-space(text())="100"]]'
                .'/*[local-name()="conditionvar"]//*[local-name()="varequal"][not(ancestor::*[local-name()="not"])]/text()'
            );
            $n = $c?->length ?? 0;
            if ($n > 0) {
                $correctFrac = round(1.0 / (float) $n, 7);
                foreach ($c as $node) {
                    $correctIds[trim((string) $node->nodeValue)] = true;
                }
            }
        }

        foreach ($labels as $lab) {
            $lastAnswerId++;
            $aid = $lab->getAttribute('ident') ?? '';
            $text = $this->mattext($xp->query('*[local-name()="material"]/*[local-name()="mattext"]/text()', $lab)->item(0));

            $feedback = $this->getFeedback($assessment, $aid, $identifier, $ccType);
            $score = $this->getScore($assessment, $aid, $identifier);

            if ($isMultiresponse && isset($correctIds[$aid])) {
                $score = $correctFrac;
            }

            $answers[] = [
                'id' => $lastAnswerId,
                'title' => $text,
                'score' => $score,
                'identifier' => $aid,
                'feedback' => $feedback,
            ];
        }

        return empty($answers) ? '' : $answers;
    }

    private function getScore($assessment, $identifier, $questionIdentifier)
    {
        $xp = $this->xp($assessment);

        $rcs = $xp->query(
            '//*[local-name()="item" and @ident="'.$questionIdentifier.'"]'
            .'/*[local-name()="resprocessing"]/*[local-name()="respcondition"]'
        );

        $scoreValue = null;
        foreach ($rcs as $rc) {
            $ve = $xp->query('*[local-name()="conditionvar"]/*[local-name()="varequal"]/text()', $rc)
                ->item(0)?->nodeValue ?? ''
            ;
            if (0 === strcasecmp((string) $ve, (string) $identifier)) {
                $sv = $xp->query('*[local-name()="setvar"]/text()', $rc)->item(0)?->nodeValue ?? null;
                if (null !== $sv) {
                    $scoreValue = trim($sv);

                    break;
                }
            }
        }

        // Normalize to [0,1] granularity expected later.
        if (null === $scoreValue) {
            return '0.0000000';
        }

        return ((float) $scoreValue > 0) ? '1.0000000' : '0.0000000';
    }

    /**
     * Reads cc_profile and maps to our internal qtypes.
     * Returns:
     *  - 'qtype' => one of: unique_answer, multiple_answer, fib, essay
     *  - 'cc'    => the normalized cc_profile string.
     *
     * @param mixed $identifier
     * @param mixed $assessment
     */
    private function getQuestionType($identifier, $assessment)
    {
        // Namespace-agnostic XPath
        $x = new DOMXPath($assessment);
        $metadata = $x->query(
            '//*[local-name()="item" and @ident="'.$identifier.'"]'.
            '/*[local-name()="itemmetadata"]/*[local-name()="qtimetadata"]/*[local-name()="qtimetadatafield"]'
        );

        $type = '';
        foreach ($metadata as $field) {
            $label = $x->query('./*[local-name()="fieldlabel"]/text()', $field);
            $lab = ($label && $label->length > 0) ? trim((string) $label->item(0)->nodeValue) : '';
            if (0 === strcasecmp($lab, 'cc_profile')) {
                $entry = $x->query('./*[local-name()="fieldentry"]/text()', $field);
                $type = ($entry && $entry->length > 0) ? trim((string) $entry->item(0)->nodeValue) : '';

                break;
            }
        }

        // Normalize patterns like "cc.multiple_choice.v0p1" -> "multiple_choice"
        $raw = $type;
        $type = preg_replace('~^cc\.~i', '', (string) $type);
        $type = preg_replace('~\.v\d+p\d+$~i', '', (string) $type);

        // Map to internal set
        $qtype = '';

        switch ($type) {
            case 'multiple_choice':
            case 'true_false':
                $qtype = 'unique_answer';

                break;

            case 'multiple_response':
                $qtype = 'multiple_answer';

                break;

            case 'fib':
            case 'pattern_match':
                $qtype = 'fib';

                break;

            case 'essay':
                $qtype = 'essay';

                break;

            default:
                $qtype = '';
        }

        Cc1p3Convert::logAction(
            'QTI cc_profile mapped',
            ['identifier' => $identifier, 'raw' => $raw, 'norm' => $type, 'qtype' => $qtype]
        );

        return ['qtype' => $qtype, 'cc' => $type];
    }

    /**
     * Build an NS-agnostic XPath (we'll use local-name() in expressions).
     */
    private function xp(DOMDocument $doc): DOMXPath
    {
        return new DOMXPath($doc);
    }
}
