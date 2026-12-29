<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Survey;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Survey\SurveyReporting;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Helpers\SpreadsheetFormulaEscaper;
use Chamilo\CoreBundle\Service\Survey\SurveyPersonalityManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyExternalInvitation;
use Chamilo\CourseBundle\Entity\CSurveyInvitation;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\CourseBundle\Repository\CSurveyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use TypeError;
use ZipArchive;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * @implements ProviderInterface<SurveyReporting>
 */
final readonly class SurveyReportingProvider implements ProviderInterface
{
    use SurveyPersonalitySupportTrait;

    private const string REPORT_OVERVIEW = 'overview';
    private const string REPORT_QUESTION = 'question';
    private const string REPORT_USER = 'user';
    private const string REPORT_COMPLETE = 'complete';

    /**
     * Upper bound of surveys in one "export by class" workbook (one block of columns per respondent).
     */
    public const int MAX_CLASS_REPORT_SURVEYS = 50;

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CSurveyRepository $surveyRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private SurveyPersonalityManager $personalityManager,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): SurveyReporting
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $surveyId = isset($uriVariables['surveyId']) ? (int) $uriVariables['surveyId'] : 0;
        if ($surveyId <= 0) {
            throw new BadRequestHttpException('A valid survey id is required.');
        }

        $survey = $this->getSurveyFromCurrentContext($surveyId, $course, $session);
        $this->assertPersonalitySurveySupported($survey);

        return $this->buildResponse($survey, $course, $session, $request);
    }

    public function exportCsv(CSurvey $survey, Course $course, ?Session $session, Request $request, bool $compact = false): StreamedResponse
    {
        $this->assertCanViewReporting($survey);

        $filename = $this->buildSafeExportName($survey).($compact ? '_compact' : '').'.csv';

        $response = new StreamedResponse(function () use ($survey, $course, $session, $request, $compact): void {
            echo $this->buildCsvContent($survey, $course, $session, $request, $compact);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    public function exportXlsx(CSurvey $survey, Course $course, ?Session $session, Request $request): BinaryFileResponse
    {
        $this->assertCanViewReporting($survey);

        $filename = $this->buildSafeExportName($survey).'.xlsx';
        $spreadsheet = $this->buildCompleteSpreadsheet($survey, $course, $session, $request);
        $file = $this->writeSpreadsheetToTemporaryFile($spreadsheet);

        $response = new BinaryFileResponse($file);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    public function exportByClassXlsx(CSurvey $survey, Course $course, ?Session $session, Request $request): BinaryFileResponse
    {
        $this->assertCanViewReporting($survey);

        $filename = $this->buildSafeExportName($survey).'_by_class.xlsx';
        $spreadsheet = $this->buildClassSpreadsheet($survey, $course, $session, $request);
        $file = $this->writeSpreadsheetToTemporaryFile($spreadsheet);

        $response = new BinaryFileResponse($file);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * Peer-evaluation workbook of several surveys: one worksheet per class of the course.
     *
     * @param array<int, CSurvey> $surveys
     */
    public function exportClassPeerReportXlsx(array $surveys, Course $course, ?Session $session): BinaryFileResponse
    {
        foreach ($surveys as $survey) {
            $this->assertCanViewReporting($survey);
        }

        $spreadsheet = $this->buildClassPeerSpreadsheet($surveys, $course, $session);
        $file = $this->writeSpreadsheetToTemporaryFile($spreadsheet);

        $response = new BinaryFileResponse($file);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'Report.xlsx');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * Every id must be a survey of the current course context: an unknown id and an id of another course
     * are answered identically so that the response never tells which ids exist elsewhere.
     *
     * @param array<int, int> $surveyIds
     *
     * @return array<int, CSurvey>
     */
    public function getSurveysFromCurrentContext(array $surveyIds, Course $course, ?Session $session): array
    {
        $surveys = [];
        foreach ($surveyIds as $surveyId) {
            try {
                $surveys[] = $this->getSurveyFromCurrentContext($surveyId, $course, $session);
            } catch (NotFoundHttpException) {
                throw new AccessDeniedHttpException('The requested survey does not belong to the current course context.');
            }
        }

        return $surveys;
    }

    public function exportPackageZip(CSurvey $survey, Course $course, ?Session $session, Request $request): BinaryFileResponse
    {
        $this->assertCanViewReporting($survey);

        $baseName = $this->buildSafeExportName($survey);
        $zipFile = tempnam(sys_get_temp_dir(), 'survey_export_zip_');
        if (false === $zipFile) {
            throw new BadRequestHttpException('Could not create export package.');
        }

        $zip = new ZipArchive();
        if (true !== $zip->open($zipFile, ZipArchive::OVERWRITE)) {
            @unlink($zipFile);

            throw new BadRequestHttpException('Could not create export package.');
        }

        $zip->addFromString($baseName.'.csv', $this->buildCsvContent($survey, $course, $session, $request, false));
        $zip->addFromString($baseName.'_compact.csv', $this->buildCsvContent($survey, $course, $session, $request, true));

        $temporaryFiles = [];
        $xlsxFile = $this->writeSpreadsheetToTemporaryFile($this->buildCompleteSpreadsheet($survey, $course, $session, $request));
        $temporaryFiles[] = $xlsxFile;
        $zip->addFile($xlsxFile, $baseName.'.xlsx');

        $classFile = $this->writeSpreadsheetToTemporaryFile($this->buildClassSpreadsheet($survey, $course, $session, $request));
        $temporaryFiles[] = $classFile;
        $zip->addFile($classFile, $baseName.'_by_class.xlsx');

        $zip->close();

        foreach ($temporaryFiles as $temporaryFile) {
            @unlink($temporaryFile);
        }

        $response = new BinaryFileResponse($zipFile);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $baseName.'_exports.zip');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    public function getSurveyFromCurrentContext(int $surveyId, Course $course, ?Session $session): CSurvey
    {
        $survey = $this->surveyRepository->find($surveyId);
        if (!$survey instanceof CSurvey) {
            throw new NotFoundHttpException('The requested survey was not found.');
        }

        if ($this->isSurveyInContext($survey, $course, $session)) {
            return $survey;
        }

        throw new AccessDeniedHttpException('The requested survey does not belong to the current course context.');
    }

    public function buildResponse(CSurvey $survey, Course $course, ?Session $session, Request $request): SurveyReporting
    {
        $this->assertCanViewReporting($survey);

        $questions = $this->getReportableQuestions($survey);
        $optionsByQuestion = $this->getOptionsByQuestion($survey);
        $answers = $this->getAnswers($survey, $session);
        $invitations = $this->getInvitations($survey, $course, $session);
        $users = $this->buildUsers($survey, $invitations, $answers);
        $selectedUserKey = $this->findRespondentKey(trim((string) $request->query->get('user', '')), $users);

        $response = new SurveyReporting();
        $response->surveyId = (int) $survey->getIid();
        $response->canView = true;
        $response->canExport = true;
        $response->survey = $this->normalizeSurvey($survey, $course, $session);
        $response->settings = $this->getSettings();
        $response->counts = $this->buildCounts($survey, $invitations, $answers);
        $response->reportTypes = $this->getReportTypes();
        $response->questionReports = $this->buildQuestionReports($questions, $optionsByQuestion, $answers, $users);
        if (1 === $survey->getSurveyType()) {
            $response->personalityProfile = $this->personalityManager->profile(
                $survey,
                null,
                null !== $session ? (int) $session->getId() : null,
            );
        }
        $response->users = array_values($users);
        $response->selectedUser = $this->buildSelectedUser($selectedUserKey, $users);
        $response->userAnswers = $this->buildUserAnswers($selectedUserKey, $questions, $optionsByQuestion, $answers);
        $response->completeRows = $this->buildCompleteRows($survey, $session, $users, $questions, $optionsByQuestion, $answers);
        $response->exportUrls = $this->buildExportUrls($survey);

        return $response;
    }

    private function assertCanViewReporting(CSurvey $survey): void
    {
        if (3 === $survey->getSurveyType()) {
            throw new BadRequestHttpException('Meeting poll reporting must be opened in the meeting view.');
        }

        if ($this->isReportingHidden() && !$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedHttpException('Survey reporting is disabled by platform settings.');
        }

        if ($survey->isResultsHiddenFromTeacher() && !$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedHttpException('Survey results are hidden from teachers and tutors.');
        }

        if ($this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')) {
            return;
        }

        if ($this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER') && $this->isSettingEnabled('survey.extend_rights_for_coach_on_survey')) {
            return;
        }

        throw new AccessDeniedHttpException('You are not allowed to view survey reporting in this context.');
    }

    private function isSurveyInContext(CSurvey $survey, Course $course, ?Session $session): bool
    {
        $contexts = [$session];
        if (null !== $session && $this->isSettingEnabled('survey.show_surveys_base_in_sessions')) {
            $contexts[] = null;
        }

        foreach ($contexts as $currentSession) {
            $queryBuilder = $this->surveyRepository->getResourcesByCourse(
                $course,
                $currentSession,
                null,
                null,
                false,
                true,
            );

            $queryBuilder
                ->andWhere('resource.iid = :surveyId')
                ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ;

            if (null !== $queryBuilder->getQuery()->getOneOrNullResult()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, CSurveyQuestion>
     */
    private function getReportableQuestions(CSurvey $survey): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('question')
            ->from(CSurveyQuestion::class, 'question')
            ->andWhere('IDENTITY(question.survey) = :surveyId')
            ->andWhere('question.type != :pageBreak')
            ->orderBy('question.sort', 'ASC')
            ->addOrderBy('question.iid', 'ASC')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ->setParameter('pageBreak', 'pagebreak')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return array<int, array<int, CSurveyQuestionOption>>
     */
    private function getOptionsByQuestion(CSurvey $survey): array
    {
        $options = $this->entityManager->createQueryBuilder()
            ->select('optionItem', 'question')
            ->from(CSurveyQuestionOption::class, 'optionItem')
            ->innerJoin('optionItem.question', 'question')
            ->andWhere('IDENTITY(optionItem.survey) = :surveyId')
            ->orderBy('question.sort', 'ASC')
            ->addOrderBy('optionItem.sort', 'ASC')
            ->addOrderBy('optionItem.iid', 'ASC')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;

        $items = [];
        foreach ($options as $option) {
            if (!$option instanceof CSurveyQuestionOption) {
                continue;
            }

            $questionId = (int) $option->getQuestion()->getIid();
            $items[$questionId][] = $option;
        }

        return $items;
    }

    /**
     * @return array<int, CSurveyAnswer>
     */
    private function getAnswers(CSurvey $survey, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('answer', 'question')
            ->from(CSurveyAnswer::class, 'answer')
            ->innerJoin('answer.question', 'question')
            ->andWhere('IDENTITY(answer.survey) = :surveyId')
            ->orderBy('question.sort', 'ASC')
            ->addOrderBy('answer.iid', 'ASC')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
        ;

        if (null === $session) {
            $queryBuilder->andWhere('answer.sessionId IS NULL');
        } else {
            $queryBuilder
                ->andWhere('answer.sessionId = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @return array<int, CSurveyInvitation>
     */
    private function getInvitations(CSurvey $survey, Course $course, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('invitation', 'user')
            ->from(CSurveyInvitation::class, 'invitation')
            ->leftJoin('invitation.user', 'user')
            ->andWhere('IDENTITY(invitation.survey) = :surveyId')
            ->andWhere('user.id IS NOT NULL OR EXISTS (SELECT external.id FROM '.CSurveyExternalInvitation::class.' external WHERE external.invitation = invitation)')
            ->andWhere('IDENTITY(invitation.course) = :courseId')
            ->orderBy('user.lastname', 'ASC')
            ->addOrderBy('user.firstname', 'ASC')
            ->setParameter('surveyId', (int) $survey->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
        ;

        if (null === $session) {
            $queryBuilder->andWhere('invitation.session IS NULL');
        } else {
            $queryBuilder
                ->andWhere('IDENTITY(invitation.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        }

        $invitations = $queryBuilder->getQuery()->getResult();

        if ($this->isAnonymous($survey)) {
            // The position in a list sorted by name would name the person behind "Anonymous N".
            $position = fn (CSurveyInvitation $invitation): string => $this->getPublicUserKey($survey, (string) $invitation->getUser()?->getId());
            usort($invitations, static fn (CSurveyInvitation $a, CSurveyInvitation $b): int => $position($a) <=> $position($b));
        }

        return $invitations;
    }

    /**
     * The key of a respondent as sent to the client: for an anonymous survey, an opaque value which
     * stays the same between requests but cannot be turned back into a user.
     */
    private function getPublicUserKey(CSurvey $survey, string $userKey): string
    {
        if (!$this->isAnonymous($survey)) {
            return $userKey;
        }

        return 'anon_'.substr(hash_hmac('sha256', (int) $survey->getIid().'|'.$userKey, $this->secret), 0, 20);
    }

    /**
     * @param array<int|string, array<string, mixed>> $users
     */
    private function findRespondentKey(string $publicKey, array $users): string
    {
        foreach ($users as $userKey => $user) {
            if ($user['key'] === $publicKey) {
                return (string) $userKey;
            }
        }

        return '';
    }

    /**
     * @param array<int, CSurveyInvitation> $invitations
     * @param array<int, CSurveyAnswer>     $answers
     *
     * @return array<int|string, array<string, mixed>>
     */
    private function buildUsers(CSurvey $survey, array $invitations, array $answers): array
    {
        $users = [];
        $isAnonymous = $this->isAnonymous($survey);
        $showAnswered = $this->showsAnsweredDetails($survey);
        $anonymousIndex = 1;

        foreach ($invitations as $invitation) {
            $user = $invitation->getUser();
            if (null === $user) {
                // External responses are represented only by their unrelated anonymous answer key.
                continue;
            }
            $userKey = (string) $user->getId();
            $users[$userKey] = [
                'key' => $this->getPublicUserKey($survey, $userKey),
                'label' => $isAnonymous ? 'Anonymous '.$anonymousIndex : $user->getFullNameWithUsername(),
                'answered' => $showAnswered && 1 === (int) $invitation->getAnswered(),
                'invitationDate' => $invitation->getInvitationDate()->format('Y-m-d H:i:s'),
                'answeredAt' => $showAnswered ? $this->formatAnsweredAt($invitation) : null,
            ];
            $anonymousIndex++;
        }

        foreach ($answers as $answer) {
            $userKey = (string) $answer->getUser();
            if (isset($users[$userKey])) {
                continue;
            }

            $users[$userKey] = [
                'key' => $this->getPublicUserKey($survey, $userKey),
                'label' => $isAnonymous ? 'Anonymous '.$anonymousIndex : $this->resolveUserLabel($userKey),
                'answered' => true,
                'invitationDate' => null,
                'answeredAt' => null,
            ];
            $anonymousIndex++;
        }

        return $users;
    }

    private function formatAnsweredAt(CSurveyInvitation $invitation): ?string
    {
        if (1 !== (int) $invitation->getAnswered()) {
            return null;
        }

        try {
            $answeredAt = $invitation->getAnsweredAt();
        } catch (TypeError) {
            return null;
        }

        return $answeredAt->format('Y-m-d H:i:s');
    }

    private function resolveUserLabel(string $userKey): string
    {
        if (ctype_digit($userKey)) {
            $user = $this->entityManager->getRepository(User::class)->find((int) $userKey);
            if ($user instanceof User) {
                return $user->getFullNameWithUsername();
            }
        }

        return $userKey;
    }

    /**
     * @param array<int, CSurveyInvitation> $invitations
     * @param array<int, CSurveyAnswer>     $answers
     *
     * @return array<string, int>
     */
    private function buildCounts(CSurvey $survey, array $invitations, array $answers): array
    {
        $answeredUsers = [];
        foreach ($answers as $answer) {
            $answeredUsers[(string) $answer->getUser()] = true;
        }

        $invited = \count($invitations);
        $answered = \count(array_filter($invitations, static fn (CSurveyInvitation $invitation): bool => 1 === (int) $invitation->getAnswered()));

        if (0 === $answered && [] !== $answeredUsers) {
            $answered = \count($answeredUsers);
        }

        // Same rule as SurveyInvitationProvider: a tiny total would point at the respondent.
        if (!$this->showsAnsweredDetails($survey) && $answered < 2) {
            $answered = 0;
        }

        return [
            'invited' => $invited,
            'answered' => $answered,
            'pending' => max(0, $invited - $answered),
            'questions' => \count($this->getReportableQuestions($survey)),
            'answers' => \count($answers),
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getReportTypes(): array
    {
        return [
            ['key' => self::REPORT_OVERVIEW, 'label' => 'Overview', 'description' => 'Summary of invitations, answers and question results.'],
            ['key' => self::REPORT_QUESTION, 'label' => 'Detailed report by question', 'description' => 'Results grouped by each survey question.'],
            ['key' => self::REPORT_USER, 'label' => 'Detailed report by user', 'description' => 'Answers submitted by a selected user.'],
            ['key' => self::REPORT_COMPLETE, 'label' => 'Complete report', 'description' => 'All answers in a table suitable for export.'],
        ];
    }

    /**
     * @param array<int, CSurveyQuestion>                   $questions
     * @param array<int, array<int, CSurveyQuestionOption>> $optionsByQuestion
     * @param array<int, CSurveyAnswer>                     $answers
     * @param array<int|string, array<string, mixed>>       $users
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildQuestionReports(array $questions, array $optionsByQuestion, array $answers, array $users = []): array
    {
        $answersByQuestion = [];
        foreach ($answers as $answer) {
            $answersByQuestion[(int) $answer->getQuestion()->getIid()][] = $answer;
        }

        $reports = [];
        foreach ($questions as $question) {
            $questionId = (int) $question->getIid();
            $type = $question->getType();
            $questionAnswers = $answersByQuestion[$questionId] ?? [];
            $options = $optionsByQuestion[$questionId] ?? [];
            $scoreReport = $this->buildScoreReport($question, $options, $questionAnswers);

            $reports[] = [
                'id' => $questionId,
                'title' => $this->cleanText($question->getSurveyQuestion()),
                'comment' => $this->cleanText((string) $question->getSurveyQuestionComment()),
                'type' => $type,
                'typeLabel' => $this->getQuestionTypeLabel($type),
                'totalAnswers' => $this->countQuestionAnswerUsers($questionAnswers),
                'options' => $this->buildOptionResults($question, $options, $questionAnswers),
                'textAnswers' => $this->buildTextAnswers($question, $questionAnswers, $users),
                'scoreRows' => $scoreReport['rows'],
                'scoreAverage' => $scoreReport['average'],
                'scoreMax' => 'score' === $type ? max(1, (int) $question->getMaxValue()) : null,
            ];
        }

        return $reports;
    }

    /**
     * @param array<int, CSurveyAnswer> $answers
     */
    private function countQuestionAnswerUsers(array $answers): int
    {
        $users = [];
        foreach ($answers as $answer) {
            $users[(string) $answer->getUser()] = true;
        }

        return \count($users);
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     * @param array<int, CSurveyAnswer>         $answers
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildOptionResults(CSurveyQuestion $question, array $options, array $answers): array
    {
        $type = $question->getType();
        if (\in_array($type, ['open', 'comment', 'score'], true)) {
            return [];
        }

        $counts = [];
        foreach ($answers as $answer) {
            $optionId = $this->getBaseOptionId($answer->getOptionId());
            if ($optionId <= 0) {
                continue;
            }

            $counts[$optionId] = ($counts[$optionId] ?? 0) + 1;
        }

        $total = array_sum($counts);
        $items = [];
        foreach ($options as $option) {
            $optionId = (int) $option->getIid();
            $count = $counts[$optionId] ?? 0;
            if ('percentage' === $type && 0 === $count) {
                continue;
            }

            $items[] = [
                'id' => $optionId,
                'label' => $this->cleanOptionText($option->getOptionText()),
                'count' => $count,
                'percentage' => $total > 0 ? round($count / $total * 100, 2) : 0,
            ];
        }

        return $items;
    }

    /**
     * @param array<int, CSurveyAnswer>               $answers
     * @param array<int|string, array<string, mixed>> $users
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTextAnswers(CSurveyQuestion $question, array $answers, array $users): array
    {
        if (!\in_array($question->getType(), ['open', 'comment', 'multiplechoiceother'], true)) {
            return [];
        }

        $items = [];
        foreach ($answers as $answer) {
            $text = $answer->getOptionId();
            if ('multiplechoiceother' === $question->getType()) {
                $text = $this->getOtherText($text);
            }

            $text = trim($this->cleanText($text));
            if ('' === $text) {
                continue;
            }

            $items[] = [
                'user' => (string) ($users[(string) $answer->getUser()]['key'] ?? ''),
                'text' => $text,
            ];
        }

        return $items;
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     * @param array<int, CSurveyAnswer>         $answers
     *
     * @return array{rows: array<int, array<string, mixed>>, average: ?float}
     */
    private function buildScoreReport(CSurveyQuestion $question, array $options, array $answers): array
    {
        if ('score' !== $question->getType()) {
            return ['rows' => [], 'average' => null];
        }

        $maxScore = max(1, (int) $question->getMaxValue());
        $optionIds = [];
        foreach ($options as $option) {
            $optionIds[(int) $option->getIid()] = true;
        }

        $data = [];
        foreach ($answers as $answer) {
            $optionId = $this->getBaseOptionId($answer->getOptionId());
            $score = (int) $answer->getValue();
            if (!isset($optionIds[$optionId]) || $score < 1 || $score > $maxScore) {
                continue;
            }

            $data[$optionId][$score] = ($data[$optionId][$score] ?? 0) + 1;
        }

        $rows = [];
        $totalScore = 0;
        $totalCount = 0;
        foreach ($options as $option) {
            $optionId = (int) $option->getIid();
            $distribution = [];
            $scoreSum = 0;
            $responseCount = 0;
            for ($score = 1; $score <= $maxScore; $score++) {
                $count = $data[$optionId][$score] ?? 0;
                $distribution[] = [
                    'score' => $score,
                    'count' => $count,
                ];
                $scoreSum += $score * $count;
                $responseCount += $count;
            }

            $totalScore += $scoreSum;
            $totalCount += $responseCount;
            $rows[] = [
                'optionId' => $optionId,
                'optionLabel' => $this->cleanOptionText($option->getOptionText()),
                'distribution' => $distribution,
                'responseCount' => $responseCount,
                'averageScore' => $responseCount > 0 ? round($scoreSum / $responseCount, 2) : null,
            ];
        }

        return [
            'rows' => $rows,
            'average' => $totalCount > 0 ? round($totalScore / $totalCount, 2) : null,
        ];
    }

    /**
     * @param array<int|string, array<string, mixed>> $users
     *
     * @return array<string, mixed>
     */
    private function buildSelectedUser(string $selectedUserKey, array $users): array
    {
        if ('' === $selectedUserKey || !isset($users[$selectedUserKey])) {
            return [];
        }

        return $users[$selectedUserKey];
    }

    /**
     * @param array<int, CSurveyQuestion>                   $questions
     * @param array<int, array<int, CSurveyQuestionOption>> $optionsByQuestion
     * @param array<int, CSurveyAnswer>                     $answers
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildUserAnswers(string $selectedUserKey, array $questions, array $optionsByQuestion, array $answers): array
    {
        if ('' === $selectedUserKey) {
            return [];
        }

        $answersByQuestion = [];
        foreach ($answers as $answer) {
            if ((string) $answer->getUser() !== $selectedUserKey) {
                continue;
            }

            $answersByQuestion[(int) $answer->getQuestion()->getIid()][] = $answer;
        }

        $items = [];
        foreach ($questions as $question) {
            $questionId = (int) $question->getIid();
            $items[] = [
                'questionId' => $questionId,
                'question' => $this->cleanText($question->getSurveyQuestion()),
                'type' => $question->getType(),
                'answer' => $this->formatAnswerText($question, $optionsByQuestion[$questionId] ?? [], $answersByQuestion[$questionId] ?? []),
            ];
        }

        return $items;
    }

    /**
     * @param array<int|string, array<string, mixed>>|null       $users
     * @param array<int, CSurveyQuestion>|null                   $questions
     * @param array<int, array<int, CSurveyQuestionOption>>|null $optionsByQuestion
     * @param array<int, CSurveyAnswer>|null                     $answers
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildCompleteRows(
        CSurvey $survey,
        ?Session $session,
        ?array $users = null,
        ?array $questions = null,
        ?array $optionsByQuestion = null,
        ?array $answers = null
    ): array {
        $questions ??= $this->getReportableQuestions($survey);
        $optionsByQuestion ??= $this->getOptionsByQuestion($survey);
        $answers ??= $this->getAnswers($survey, $session);
        $users ??= $this->buildUsers($survey, [], $answers);

        $answersByUserQuestion = [];
        foreach ($answers as $answer) {
            $answersByUserQuestion[(string) $answer->getUser()][(int) $answer->getQuestion()->getIid()][] = $answer;
        }

        $rows = [];
        foreach ($users as $userKey => $user) {
            $rowAnswers = [];
            foreach ($questions as $question) {
                $questionId = (int) $question->getIid();
                $rowAnswers[$questionId] = $this->formatAnswerText(
                    $question,
                    $optionsByQuestion[$questionId] ?? [],
                    $answersByUserQuestion[(string) $userKey][$questionId] ?? [],
                );
            }

            $rows[] = [
                'userKey' => (string) $user['key'],
                'userLabel' => (string) $user['label'],
                'answers' => $rowAnswers,
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     * @param array<int, CSurveyAnswer>         $answers
     */
    private function formatAnswerText(CSurveyQuestion $question, array $options, array $answers): string
    {
        if ([] === $answers) {
            return '';
        }

        $optionLabels = [];
        foreach ($options as $option) {
            $optionLabels[(int) $option->getIid()] = $this->cleanOptionText($option->getOptionText());
        }

        $items = [];
        foreach ($answers as $answer) {
            $type = $question->getType();
            if ('open' === $type || 'comment' === $type) {
                $items[] = $this->cleanText($answer->getOptionId());

                continue;
            }

            if ('score' === $type) {
                $optionId = $this->getBaseOptionId($answer->getOptionId());
                $items[] = ($optionLabels[$optionId] ?? (string) $optionId).': '.(int) $answer->getValue();

                continue;
            }

            if ('multiplechoiceother' === $type && '' !== $this->getOtherText($answer->getOptionId())) {
                $items[] = $this->getOtherText($answer->getOptionId());

                continue;
            }

            $optionId = $this->getBaseOptionId($answer->getOptionId());
            $items[] = $optionLabels[$optionId] ?? $this->cleanText($answer->getOptionId());
        }

        return implode(', ', array_filter($items, static fn (string $item): bool => '' !== trim($item)));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeSurvey(CSurvey $survey, Course $course, ?Session $session): array
    {
        return [
            'id' => (int) $survey->getIid(),
            'code' => $survey->getCode(),
            'title' => $this->cleanText($survey->getTitle()),
            'subtitle' => $this->cleanText((string) $survey->getSubtitle()),
            'anonymous' => $this->isAnonymous($survey),
            'visibleResults' => $survey->getVisibleResults(),
            'surveyType' => $survey->getSurveyType(),
            'courseId' => (int) $course->getId(),
            'sessionId' => null !== $session ? (int) $session->getId() : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getSettings(): array
    {
        return [
            'hideReportingButton' => $this->isReportingHidden(),
            'anonymousShowAnswered' => $this->isSettingEnabled('survey.survey_anonymous_show_answered'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildExportUrls(CSurvey $survey): array
    {
        $baseUrl = '/api/survey/reporting/'.(int) $survey->getIid();

        return [
            'csv' => $baseUrl.'/export.csv',
            'csvCompact' => $baseUrl.'/export.csv?compact=1',
            'xlsx' => $baseUrl.'/export.xlsx',
            'xlsxByClass' => $baseUrl.'/export-by-class.xlsx',
            'zip' => $baseUrl.'/export.zip',
        ];
    }

    private function buildCsvContent(CSurvey $survey, Course $course, ?Session $session, Request $request, bool $compact): string
    {
        $matrix = $compact
            ? $this->buildCompactExportMatrix($survey, $session, $request)
            : $this->buildExpandedExportMatrix($survey, $course, $session, $request);

        $handle = fopen('php://temp', 'w+');
        if (false === $handle) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($matrix as $row) {
            fputcsv($handle, CsvFormulaEscaper::escapeRow($row), ';');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return false === $content ? '' : $content;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function buildCompactExportMatrix(CSurvey $survey, ?Session $session, Request $request): array
    {
        $questions = $this->getExportQuestions($survey);
        $rows = $this->filterRowsByRequestedUser($this->buildCompleteRows($survey, $session), $request);

        $matrix = [];
        $header = ['User'];
        foreach ($questions as $question) {
            $header[] = $this->cleanText($question->getSurveyQuestion());
        }
        $matrix[] = $header;

        foreach ($rows as $row) {
            $line = [$row['userLabel'] ?? ''];
            foreach ($questions as $question) {
                $line[] = (string) ($row['answers'][(int) $question->getIid()] ?? '');
            }
            $matrix[] = $line;
        }

        return $matrix;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function buildExpandedExportMatrix(CSurvey $survey, Course $course, ?Session $session, Request $request): array
    {
        $questions = $this->getExportQuestions($survey);
        $optionsByQuestion = $this->getOptionsByQuestion($survey);
        $answers = $this->getAnswers($survey, $session);
        $users = $this->buildUsers($survey, $this->getInvitations($survey, $course, $session), $answers);
        $rows = $this->filterRowsByRequestedUser($this->buildExpandedAnswerRows($questions, $optionsByQuestion, $answers, $users), $request);

        $questionHeader = ['User'];
        $optionHeader = [''];
        foreach ($questions as $question) {
            $questionId = (int) $question->getIid();
            $options = $optionsByQuestion[$questionId] ?? [];
            $columnCount = $this->getExpandedColumnCount($question, $options);
            for ($index = 0; $index < $columnCount; $index++) {
                $questionHeader[] = $this->cleanText($question->getSurveyQuestion());
            }

            if ($this->questionUsesSingleExportColumn($question, $options)) {
                $optionHeader[] = '';

                continue;
            }

            foreach ($options as $option) {
                $optionHeader[] = $this->cleanOptionText($option->getOptionText());
            }
        }

        $matrix = [$questionHeader, $optionHeader];
        foreach ($rows as $row) {
            $matrix[] = $row['values'];
        }

        return $matrix;
    }

    private function buildCompleteSpreadsheet(CSurvey $survey, Course $course, ?Session $session, Request $request): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Survey results');
        $this->fillWorksheet($sheet, $this->buildExpandedExportMatrix($survey, $course, $session, $request));

        return $spreadsheet;
    }

    private function buildClassSpreadsheet(CSurvey $survey, Course $course, ?Session $session, Request $request): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $classes = $this->getCourseClasses($course);
        if ([] === $classes) {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('No classes');
            $this->fillWorksheet($sheet, [['No classes or user groups were found for this course.']]);

            return $spreadsheet;
        }

        $questions = $this->getExportQuestions($survey);
        $optionsByQuestion = $this->getOptionsByQuestion($survey);
        $answers = $this->getAnswers($survey, $session);
        $users = $this->buildUsers($survey, $this->getInvitations($survey, $course, $session), $answers);
        $expandedRows = $this->buildExpandedAnswerRows($questions, $optionsByQuestion, $answers, $users);

        foreach ($classes as $index => $class) {
            $sheet = 0 === $index ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($this->buildWorksheetTitle($class['title']));
            $classUserIds = array_fill_keys($class['userIds'], true);
            $matrix = [];
            $matrix[] = [$class['title']];
            $matrix[] = [];

            foreach ($this->buildExpandedExportHeaders($questions, $optionsByQuestion) as $headerRow) {
                $matrix[] = $headerRow;
            }

            foreach ($expandedRows as $row) {
                if (!isset($classUserIds[(int) $row['userKey']])) {
                    continue;
                }
                $matrix[] = $row['values'];
            }

            if (3 === \count($matrix)) {
                $matrix[] = ['No answers found'];
            }

            $this->fillWorksheet($sheet, $matrix);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param array<int, CSurvey> $surveys
     */
    private function buildClassPeerSpreadsheet(array $surveys, Course $course, ?Session $session): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $classes = $this->getCoursePeerClasses($course, $session);
        if ([] === $classes) {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('No classes');
            $this->fillWorksheet($sheet, [['No classes or user groups were found for this course.']]);

            return $spreadsheet;
        }

        $surveyData = [];
        foreach ($surveys as $survey) {
            $data = $this->collectClassPeerSurveyData($survey, $course, $session);
            if (null !== $data) {
                $surveyData[] = $data;
            }
        }

        foreach ($classes as $index => $class) {
            $sheet = 0 === $index ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($this->buildWorksheetTitle($class['title']));

            // Columns A and B hold the member's names, the answers start at column C (index 2).
            $matrix = [0 => [], 1 => []];
            $merges = [];
            $column = 2;
            foreach ($surveyData as $data) {
                foreach ($data['respondents'] as $respondent) {
                    $firstColumn = $column;
                    foreach ($data['templates'] as $template) {
                        $templateText = $template->getSurveyQuestion();
                        $matrix[1][$column] = trim(strip_tags($templateText));

                        foreach ($class['members'] as $memberIndex => $member) {
                            $matrix[$memberIndex + 2][$column] = $this->findPeerAnswer(
                                $data,
                                $templateText,
                                $respondent['id'],
                                $member,
                                $class['title'],
                            );
                        }
                        $column++;
                    }

                    $matrix[0][$firstColumn] = $data['groupTitle'].' - '.$respondent['label'];
                    if ($column - 1 > $firstColumn) {
                        $merges[] = Coordinate::stringFromColumnIndex($firstColumn + 1).'1:'.Coordinate::stringFromColumnIndex($column).'1';
                    }
                }
            }

            foreach ($class['members'] as $memberIndex => $member) {
                $matrix[$memberIndex + 2][0] = (string) $member->getLastname();
                $matrix[$memberIndex + 2][1] = (string) $member->getFirstname();
            }

            $this->fillWorksheet($sheet, $this->padMatrix($matrix));
            foreach ($merges as $merge) {
                $sheet->mergeCells($merge);
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Fill the holes of a sparse matrix so that every row is a plain list.
     *
     * @param array<int, array<int, string>> $matrix
     *
     * @return array<int, array<int, string>>
     */
    private function padMatrix(array $matrix): array
    {
        $width = 0;
        foreach ($matrix as $row) {
            $width = max($width, [] === $row ? 0 : max(array_keys($row)) + 1);
        }

        $padded = [];
        foreach ($matrix as $row) {
            $paddedRow = [];
            for ($column = 0; $column < $width; $column++) {
                $paddedRow[$column] = $row[$column] ?? '';
            }
            $padded[] = $paddedRow;
        }

        return $padded;
    }

    /**
     * @return array{
     *     groupTitle: string,
     *     templates: array<int, CSurveyQuestion>,
     *     concrete: array<string, CSurveyQuestion>,
     *     options: array<int, array<int, CSurveyQuestionOption>>,
     *     answers: array<array-key, array<int, array<int, CSurveyAnswer>>>,
     *     respondents: array<int, array{id: int, label: string}>
     * }|null
     */
    private function collectClassPeerSurveyData(CSurvey $survey, Course $course, ?Session $session): ?array
    {
        if (3 === $survey->getSurveyType()) {
            return null;
        }

        $templates = [];
        $concrete = [];
        foreach ($this->getReportableQuestions($survey) as $question) {
            $text = $question->getSurveyQuestion();
            if (str_contains($text, '{{student_full_name}}')) {
                $templates[] = $question;

                continue;
            }

            if (!str_contains($text, '{{')) {
                $concrete[$this->cleanText($text)] ??= $question;
            }
        }

        if ([] === $templates || [] === $concrete) {
            return null;
        }

        /** @var array<array-key, array<int, list<CSurveyAnswer>>> $answersByUserQuestion */
        $answersByUserQuestion = [];
        foreach ($this->getAnswers($survey, $session) as $answer) {
            $answersByUserQuestion[(string) $answer->getUser()][(int) $answer->getQuestion()->getIid()][] = $answer;
        }

        $isAnonymous = $this->isAnonymous($survey);
        $respondents = [];
        $seen = [];
        foreach ($this->getInvitations($survey, $course, $session) as $invitation) {
            $user = $invitation->getUser();
            $userId = null !== $user ? (int) $user->getId() : 0;
            if ($userId <= 0 || isset($seen[$userId]) || !isset($answersByUserQuestion[(string) $userId])) {
                continue;
            }
            $seen[$userId] = true;
            $respondents[] = [
                'id' => $userId,
                'label' => $isAnonymous ? 'Anonymous '.(\count($respondents) + 1) : $user->getFullName(),
            ];
        }

        if ([] === $respondents) {
            return null;
        }

        $groupTitle = $this->getSurveyGroupTitle($survey);

        return [
            'groupTitle' => '' !== $groupTitle ? $groupTitle : $this->cleanText($survey->getTitle()),
            'templates' => $templates,
            'concrete' => $concrete,
            'options' => $this->getOptionsByQuestion($survey),
            'answers' => $answersByUserQuestion,
            'respondents' => $respondents,
        ];
    }

    /**
     * The answer given by a respondent to the question generated for a class member from a template question.
     *
     * @param array{
     *     concrete: array<string, CSurveyQuestion>,
     *     options: array<int, array<int, CSurveyQuestionOption>>,
     *     answers: array<array-key, array<int, array<int, CSurveyAnswer>>>,
     *     ...
     * } $data
     */
    private function findPeerAnswer(array $data, string $templateText, int $respondentId, User $member, string $className): string
    {
        $names = array_unique([
            $member->getFullName(),
            trim(trim((string) $member->getFirstname()).' '.trim((string) $member->getLastname())),
        ]);

        foreach ($names as $name) {
            $key = $this->cleanText(strtr($templateText, [
                '{{student_full_name}}' => $name,
                '{{class_name}}' => $className,
            ]));
            $question = $data['concrete'][$key] ?? null;
            if (null === $question) {
                continue;
            }

            $questionId = (int) $question->getIid();

            return $this->formatAnswerText(
                $question,
                $data['options'][$questionId] ?? [],
                $data['answers'][(string) $respondentId][$questionId] ?? [],
            );
        }

        return '';
    }

    /**
     * Title of the course group a survey is linked to through its "group_id" extra field ('' when none).
     */
    private function getSurveyGroupTitle(CSurvey $survey): string
    {
        try {
            $value = $this->entityManager->getConnection()->fetchOne(
                'SELECT efv.field_value
                   FROM extra_field_values efv
             INNER JOIN extra_field ef ON ef.id = efv.field_id
                  WHERE ef.variable = :variable
                    AND ef.item_type = :itemType
                    AND efv.item_id = :itemId
               ORDER BY efv.id DESC
                  LIMIT 1',
                [
                    'variable' => 'group_id',
                    'itemType' => ExtraField::SURVEY_FIELD_TYPE,
                    'itemId' => (int) $survey->getIid(),
                ],
            );
        } catch (Throwable) {
            return '';
        }

        $groupId = false === $value ? 0 : (int) $value;
        if ($groupId <= 0) {
            return '';
        }

        $group = $this->entityManager->find(CGroup::class, $groupId);

        return $group instanceof CGroup ? $this->cleanText($group->getTitle()) : '';
    }

    /**
     * Classes (user groups) of the course with their members that are subscribed to the course
     * (or to it inside the current session). Soft-deleted users are left out.
     *
     * @return array<int, array{title: string, members: array<int, User>}>
     */
    private function getCoursePeerClasses(Course $course, ?Session $session): array
    {
        $usergroups = $this->entityManager->createQueryBuilder()
            ->select('ug')
            ->from(Usergroup::class, 'ug')
            ->innerJoin(UsergroupRelCourse::class, 'urc', 'ON', 'urc.usergroup = ug')
            ->andWhere('IDENTITY(urc.course) = :courseId')
            ->orderBy('ug.title', 'ASC')
            ->addOrderBy('ug.id', 'ASC')
            ->setParameter('courseId', (int) $course->getId())
            ->getQuery()
            ->getResult()
        ;

        $classes = [];
        foreach ($usergroups as $usergroup) {
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select('u')
                ->from(User::class, 'u')
                ->innerJoin(UsergroupRelUser::class, 'rel', 'ON', 'rel.user = u')
                ->andWhere('IDENTITY(rel.usergroup) = :usergroupId')
                ->andWhere('u.active <> :softDeleted')
                ->orderBy('u.lastname', 'ASC')
                ->addOrderBy('u.firstname', 'ASC')
                ->addOrderBy('u.id', 'ASC')
                ->setParameter('usergroupId', (int) $usergroup->getId())
                ->setParameter('softDeleted', User::SOFT_DELETED)
                ->setParameter('courseId', (int) $course->getId())
            ;

            $subscribed = 'EXISTS (SELECT cru.id FROM '.CourseRelUser::class.' cru WHERE cru.user = u AND IDENTITY(cru.course) = :courseId)';
            if (null !== $session) {
                $subscribed = '('.$subscribed.' OR EXISTS (SELECT srcu.id FROM '.SessionRelCourseRelUser::class.' srcu WHERE srcu.user = u AND IDENTITY(srcu.course) = :courseId AND IDENTITY(srcu.session) = :sessionId))';
                $queryBuilder->setParameter('sessionId', (int) $session->getId());
            }
            $queryBuilder->andWhere($subscribed);

            $members = [];
            foreach ($queryBuilder->getQuery()->getResult() as $member) {
                $members[(int) $member->getId()] ??= $member;
            }

            $classes[] = [
                'title' => $usergroup->getTitle(),
                'members' => array_values($members),
            ];
        }

        return $classes;
    }

    /**
     * @param array<int, CSurveyQuestion>                   $questions
     * @param array<int, array<int, CSurveyQuestionOption>> $optionsByQuestion
     *
     * @return array<int, array<int, string>>
     */
    private function buildExpandedExportHeaders(array $questions, array $optionsByQuestion): array
    {
        $questionHeader = ['User'];
        $optionHeader = [''];
        foreach ($questions as $question) {
            $options = $optionsByQuestion[(int) $question->getIid()] ?? [];
            $columnCount = $this->getExpandedColumnCount($question, $options);
            for ($index = 0; $index < $columnCount; $index++) {
                $questionHeader[] = $this->cleanText($question->getSurveyQuestion());
            }

            if ($this->questionUsesSingleExportColumn($question, $options)) {
                $optionHeader[] = '';

                continue;
            }

            foreach ($options as $option) {
                $optionHeader[] = $this->cleanOptionText($option->getOptionText());
            }
        }

        return [$questionHeader, $optionHeader];
    }

    /**
     * @param array<int, CSurveyQuestion>                   $questions
     * @param array<int, array<int, CSurveyQuestionOption>> $optionsByQuestion
     * @param array<int, CSurveyAnswer>                     $answers
     * @param array<int|string, array<string, mixed>>       $users
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildExpandedAnswerRows(array $questions, array $optionsByQuestion, array $answers, array $users): array
    {
        $answersByUserQuestion = [];
        foreach ($answers as $answer) {
            $answersByUserQuestion[(string) $answer->getUser()][(int) $answer->getQuestion()->getIid()][] = $answer;
        }

        $rows = [];
        foreach ($users as $userKey => $user) {
            $values = [$user['label'] ?? (string) $userKey];
            foreach ($questions as $question) {
                $questionId = (int) $question->getIid();
                $questionAnswers = $answersByUserQuestion[(string) $userKey][$questionId] ?? [];
                $options = $optionsByQuestion[$questionId] ?? [];
                $values = array_merge($values, $this->buildExpandedAnswerValues($question, $options, $questionAnswers));
            }

            $rows[] = [
                'userKey' => (string) $user['key'],
                'userLabel' => (string) $user['label'],
                'values' => $values,
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     * @param array<int, CSurveyAnswer>         $answers
     *
     * @return array<int, string>
     */
    private function buildExpandedAnswerValues(CSurveyQuestion $question, array $options, array $answers): array
    {
        if ($this->questionUsesSingleExportColumn($question, $options)) {
            return [$this->formatAnswerText($question, $options, $answers)];
        }

        $values = [];
        foreach ($options as $option) {
            $values[] = $this->formatOptionAnswerValue($question, $option, $answers);
        }

        return $values;
    }

    /**
     * @param array<int, CSurveyAnswer> $answers
     */
    private function formatOptionAnswerValue(CSurveyQuestion $question, CSurveyQuestionOption $option, array $answers): string
    {
        foreach ($answers as $answer) {
            if ($this->getBaseOptionId($answer->getOptionId()) !== (int) $option->getIid()) {
                continue;
            }

            if ('score' === $question->getType() && (int) $answer->getValue() > 0) {
                return (string) (int) $answer->getValue();
            }

            if ('multiplechoiceother' === $question->getType() && '' !== $this->getOtherText($answer->getOptionId())) {
                return $this->getOtherText($answer->getOptionId());
            }

            if ((int) $answer->getValue() > 0) {
                return (string) (int) $answer->getValue();
            }

            return 'v';
        }

        return '';
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     */
    private function questionUsesSingleExportColumn(CSurveyQuestion $question, array $options): bool
    {
        return [] === $options || \in_array($question->getType(), ['open', 'comment'], true);
    }

    /**
     * @param array<int, CSurveyQuestionOption> $options
     */
    private function getExpandedColumnCount(CSurveyQuestion $question, array $options): int
    {
        if ($this->questionUsesSingleExportColumn($question, $options)) {
            return 1;
        }

        return max(1, \count($options));
    }

    /**
     * @return array<int, CSurveyQuestion>
     */
    private function getExportQuestions(CSurvey $survey): array
    {
        return array_values(array_filter(
            $this->getReportableQuestions($survey),
            fn (CSurveyQuestion $question): bool => !str_contains($question->getSurveyQuestion(), '{{')
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterRowsByRequestedUser(array $rows, Request $request): array
    {
        $selectedUser = trim((string) $request->query->get('user', ''));
        if ('' === $selectedUser) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => (string) ($row['userKey'] ?? '') === $selectedUser
        ));
    }

    private function fillWorksheet(Worksheet $sheet, array $matrix): void
    {
        foreach ($matrix as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $sheet->setCellValueByColumnAndRow($columnIndex + 1, $rowIndex + 1, SpreadsheetFormulaEscaper::escapeCell($value));
            }
        }

        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
            $column = Coordinate::stringFromColumnIndex($columnIndex);
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
    }

    private function writeSpreadsheetToTemporaryFile(Spreadsheet $spreadsheet): string
    {
        $file = tempnam(sys_get_temp_dir(), 'survey_export_xlsx_');
        if (false === $file) {
            throw new BadRequestHttpException('Could not create export file.');
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($file);
        $spreadsheet->disconnectWorksheets();

        return $file;
    }

    private function buildSafeExportName(CSurvey $survey): string
    {
        $title = $this->cleanText($survey->getTitle());
        $base = '' !== $title ? $title : ('survey_'.$survey->getIid());
        $base = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $base) ?: 'survey';

        return trim($base, '_') ?: 'survey';
    }

    private function buildWorksheetTitle(string $title): string
    {
        $title = preg_replace('/[\/?*:\[\]]+/', ' ', $this->cleanText($title)) ?: 'Class';
        $title = trim($title);

        return mb_substr('' !== $title ? $title : 'Class', 0, 31);
    }

    /**
     * @return array<int, array{title: string, userIds: array<int, int>}>
     */
    private function getCourseClasses(Course $course): array
    {
        $connection = $this->entityManager->getConnection();
        // Oracle lists the names in upper case.
        $tables = array_map('strtolower', $connection->createSchemaManager()->listTableNames());
        if (!\in_array('usergroup', $tables, true) || !\in_array('usergroup_rel_course', $tables, true) || !\in_array('usergroup_rel_user', $tables, true)) {
            return [];
        }

        $classRows = $connection->fetchAllAssociative(
            'SELECT DISTINCT ug.id, ug.title
               FROM usergroup ug
               INNER JOIN usergroup_rel_course ugc ON ugc.usergroup_id = ug.id
              WHERE ugc.course_id = :courseId
              ORDER BY ug.title ASC',
            ['courseId' => (int) $course->getId()]
        );

        $classes = [];
        foreach ($classRows as $classRow) {
            $userIds = $connection->fetchFirstColumn(
                'SELECT DISTINCT user_id
                   FROM usergroup_rel_user
                  WHERE usergroup_id = :usergroupId
                  ORDER BY user_id ASC',
                ['usergroupId' => (int) $classRow['id']]
            );

            $classes[] = [
                'title' => (string) $classRow['title'],
                'userIds' => array_map('intval', $userIds),
            ];
        }

        return $classes;
    }

    private function getBaseOptionId(string $optionId): int
    {
        $parts = explode('@:@', $optionId, 2);

        return (int) $parts[0];
    }

    private function getOtherText(string $optionId): string
    {
        $parts = explode('@:@', $optionId, 2);

        return isset($parts[1]) ? $this->cleanText($parts[1]) : '';
    }

    private function cleanOptionText(string $value): string
    {
        $text = $this->cleanText($value);
        if ('other' === strtolower($text)) {
            return 'Other';
        }

        return $text;
    }

    private function cleanText(string $value): string
    {
        $filtered = api_get_filtered_multilingual_HTML_string($value);
        $decoded = html_entity_decode($filtered, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $withoutTags = strip_tags($decoded);

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode($withoutTags, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function isAnonymous(CSurvey $survey): bool
    {
        return '1' === (string) $survey->getAnonymous();
    }

    private function showsAnsweredDetails(CSurvey $survey): bool
    {
        return !$this->isAnonymous($survey) || $this->isSettingEnabled('survey.survey_anonymous_show_answered');
    }

    private function isReportingHidden(): bool
    {
        return $this->isSettingEnabled('survey.hide_survey_reporting_button');
    }

    private function isSettingEnabled(string $settingName): bool
    {
        $value = $this->settingsManager->getSetting($settingName, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function getQuestionTypeLabel(string $type): string
    {
        return match ($type) {
            'yesno' => 'Yes / No',
            'multiplechoice' => 'Multiple choice',
            'multipleresponse' => 'Multiple answers',
            'dropdown' => 'Dropdown',
            'open' => 'Open',
            'comment' => 'Comment',
            'score' => 'Score',
            'percentage' => 'Percentage',
            'multiplechoiceother' => 'Multiple choice with free text',
            'selectivedisplay' => 'Selective display',
            default => $type,
        };
    }
}
