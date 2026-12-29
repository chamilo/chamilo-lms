<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyInvitation;
use Chamilo\CourseBundle\Entity\CSurveyPersonalityCategory;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

use const JSON_THROW_ON_ERROR;

/**
 * The survey editor (adding, editing, ordering, copying and deleting questions) and the survey list.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User}
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class SurveyQuestionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testQuestionsAreAddedInOrderWithTheirOptions(): void
    {
        $f = $this->context('add');
        $survey = $this->survey($f, 'Editor', 'EDITOR');

        $first = $this->create($f, $survey, [
            'type' => 'multiplechoice',
            'question' => 'Colour?',
            'comment' => 'Pick one',
            'display' => 'horizontal',
            'isRequired' => true,
            'options' => [['text' => 'Red'], ['text' => '  '], ['text' => 'Blue']],
        ]);
        $this->create($f, $survey, ['type' => 'open', 'question' => 'Why?', 'display' => 'horizontal']);
        $this->create($f, $survey, ['type' => 'percentage', 'question' => 'How much?']);
        $this->create($f, $survey, ['type' => 'score', 'question' => 'Rate', 'maxValue' => 500, 'options' => [['text' => 'Service']]]);
        $this->create($f, $survey, ['type' => 'multiplechoiceother', 'question' => 'Fruit?', 'options' => [['text' => 'Apple'], ['text' => 'Other'], ['text' => 'Pear']]]);

        $questions = $this->questions($survey);
        $this->assertSame(['Colour?', 'Why?', 'How much?', 'Rate', 'Fruit?'], $this->texts($questions));
        $this->assertSame([1, 2, 3, 4, 5], array_map(static fn (CSurveyQuestion $q): int => $q->getSort(), $questions));
        $this->assertSame($first, $questions[0]->getIid());
        $this->assertSame(['Red', 'Blue'], $this->optionTexts($questions[0]));
        $this->assertSame('horizontal', $questions[0]->getDisplay());
        $this->assertTrue($questions[0]->isMandatory());
        $this->assertSame('Pick one', $questions[0]->getSurveyQuestionComment());
        $this->assertSame('', $questions[1]->getDisplay(), 'An open question has no layout.');
        $this->assertFalse($questions[1]->isMandatory());
        $this->assertCount(100, $this->optionTexts($questions[2]));
        $this->assertSame(100, $questions[3]->getMaxValue(), 'A score is capped.');
        $this->assertSame(['Apple', 'Pear', 'other'], $this->optionTexts($questions[4]));
    }

    public function testInvalidQuestionsAreRefused(): void
    {
        $f = $this->context('invalid');
        $survey = $this->survey($f, 'Strict', 'STRICT');
        $payloads = [
            'type' => ['type' => 'nonsense', 'question' => 'x'],
            'text' => ['type' => 'open', 'question' => '<p> </p>'],
            'one option' => ['type' => 'yesno', 'question' => 'x', 'options' => [['text' => 'Yes']]],
            'no score' => ['type' => 'score', 'question' => 'x', 'options' => [['text' => 'a']]],
            'personality' => ['type' => 'personality_choice', 'question' => 'x'],
            'parent' => ['type' => 'open', 'question' => 'x', 'parentQuestionId' => 999999999, 'parentOptionId' => 1],
        ];

        foreach ($payloads as $label => $payload) {
            $this->assertSame(400, $this->post($f, $f['teacher'], $survey, '', $payload)['status'], $label);
        }
        $this->assertSame([], $this->questions($survey));
    }

    public function testAQuestionIsEditedAndKeepsItsType(): void
    {
        $f = $this->context('edit');
        $survey = $this->survey($f, 'Edit', 'EDIT');
        $question = $this->create($f, $survey, ['type' => 'yesno', 'question' => 'Old?', 'options' => [['text' => 'Yes'], ['text' => 'No']]]);
        $options = $this->questions($survey)[0]->getOptions();
        $yes = $options->first()->getIid();

        $result = $this->edit($f, $survey, $question, [
            'type' => 'open',
            'question' => 'New?',
            'options' => [['iid' => $yes, 'text' => 'Sure'], ['text' => 'Never']],
        ]);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $edited = $this->questions($survey)[0];
        $this->assertSame(['New?', 'yesno'], [$edited->getSurveyQuestion(), $edited->getType()]);
        $this->assertSame(['Sure', 'Never'], $this->optionTexts($edited));
        $this->assertSame($yes, $edited->getOptions()->first()->getIid(), 'A kept option keeps its id.');
        $this->assertSame(404, $this->edit($f, $survey, 999999999, ['question' => 'x'])['status']);
        $this->assertSame(400, $this->edit($f, $survey, $question, ['question' => ''])['status']);
    }

    public function testQuestionsAreMovedCopiedAndDeleted(): void
    {
        $f = $this->context('order');
        $survey = $this->survey($f, 'Order', 'ORDER');
        $first = $this->create($f, $survey, ['type' => 'multiplechoice', 'question' => 'A', 'options' => [['text' => '1'], ['text' => '2']]]);
        $second = $this->create($f, $survey, ['type' => 'open', 'question' => 'B']);
        $move = fn (int $id, string $direction): int => $this->post($f, $f['teacher'], $survey, '/'.$id.'/move', ['direction' => $direction])['status'];

        $this->assertSame(201, $move($second, 'up'));
        $this->assertSame(['B', 'A'], $this->texts($this->questions($survey)));
        $this->assertSame(201, $move($second, 'up'), 'Already first.');
        $this->assertSame(201, $move($second, 'down'));
        $this->assertSame(['A', 'B'], $this->texts($this->questions($survey)));
        $this->assertSame(400, $move($second, 'sideways'));
        $this->assertSame(404, $move(999999999, 'up'));

        $this->assertSame(201, $this->post($f, $f['teacher'], $survey, '/'.$first.'/copy', [])['status']);
        $questions = $this->questions($survey);
        $this->assertSame(['A', 'B', 'A'], $this->texts($questions));
        $this->assertSame(['1', '2'], $this->optionTexts($questions[2]));
        $this->assertNotSame($first, $questions[2]->getIid());

        $this->assertSame(204, $this->remove($f, $f['teacher'], $survey, $second));
        $this->assertSame(['A', 'A'], $this->texts($this->questions($survey)));
        $this->assertSame([1, 2], array_map(static fn (CSurveyQuestion $q): int => $q->getSort(), $this->questions($survey)));
    }

    public function testAQuestionCanDependOnAnAnswerOfAnEarlierOne(): void
    {
        $f = $this->context('parent');
        $survey = $this->survey($f, 'Branches', 'BRANCH');
        $parent = $this->create($f, $survey, ['type' => 'yesno', 'question' => 'Parent', 'options' => [['text' => 'Yes'], ['text' => 'No']]]);
        $option = $this->questions($survey)[0]->getOptions()->first()->getIid();
        $open = $this->create($f, $survey, ['type' => 'open', 'question' => 'Open']);
        $dependency = ['parentQuestionId' => $parent, 'parentOptionId' => $option];

        $child = $this->create($f, $survey, ['type' => 'open', 'question' => 'Child'] + $dependency);
        $stored = $this->questions($survey)[2];
        $this->assertSame([$parent, $option], [$stored->getParent()->getIid(), $stored->getParentOption()->getIid()]);

        $this->assertSame(400, $this->edit($f, $survey, $parent, ['question' => 'Parent', 'options' => [['text' => 'Yes'], ['text' => 'No']]] + $dependency)['status'], 'Not on itself.');
        $this->assertSame(400, $this->edit($f, $survey, $child, ['question' => 'Child', 'parentQuestionId' => $open, 'parentOptionId' => $option])['status'], 'Not on an open question.');
        $this->assertSame(400, $this->edit($f, $survey, $child, ['question' => 'Child', 'parentQuestionId' => $parent, 'parentOptionId' => 999999999])['status']);
        $dropdown = $this->create($f, $survey, ['type' => 'dropdown', 'question' => 'List', 'options' => [['text' => 'a'], ['text' => 'b']]]);
        $listed = $this->questions($survey)[3]->getOptions()->first()->getIid();
        $this->assertSame(400, $this->post($f, $f['teacher'], $survey, '', ['type' => 'open', 'question' => 'x', 'parentQuestionId' => $dropdown, 'parentOptionId' => $listed])['status'], 'Not on a dropdown.');
        $this->assertSame(204, $this->remove($f, $f['teacher'], $survey, $dropdown));
        $this->assertSame(200, $this->edit($f, $survey, $child, ['question' => 'Child'])['status']);
        $this->assertNull($this->questions($survey)[2]->getParent());

        $later = $this->create($f, $survey, ['type' => 'yesno', 'question' => 'Later', 'options' => [['text' => 'a'], ['text' => 'b']]]);
        $laterOption = $this->questions($survey)[3]->getOptions()->first()->getIid();
        $this->assertSame(400, $this->edit($f, $survey, $child, ['question' => 'Child', 'parentQuestionId' => $later, 'parentOptionId' => $laterOption])['status'], 'Only on an earlier question.');
    }

    public function testOnlyTeachersEditTheSurveysOfTheirCourse(): void
    {
        $f = $this->context('access');
        $other = $this->context('access_other');
        $survey = $this->survey($f, 'Mine', 'MINE');
        $question = $this->create($f, $survey, ['type' => 'open', 'question' => 'Kept']);
        $foreign = $this->survey($other, 'Theirs', 'THEIRS');
        $payload = ['type' => 'open', 'question' => 'x'];

        $this->assertSame(403, $this->post($f, $f['learner'], $survey, '', $payload)['status']);
        $this->assertSame(403, $this->remove($f, $f['learner'], $survey, $question));
        $this->assertSame(403, $this->post($f, $f['teacher'], $foreign, '', $payload)['status']);
        $this->assertSame(404, $this->remove($f, $f['teacher'], $survey, $this->create($other, $foreign, $payload)));
        $this->assertSame(['Kept'], $this->texts($this->questions($survey)));
        $this->assertCount(1, $this->questions($foreign));
    }

    public function testASessionCoachEditsOnlyWithExtendedRights(): void
    {
        $f = $this->context('coach');
        $coach = $this->createUser('svq_coach');
        $session = $this->createSession('svq coached session');
        $em = $this->getEntityManager();
        $session = $em->find(Session::class, $session->getId());
        $course = $em->find(Course::class, $f['course']->getId());
        $course->setVisibility(Course::REGISTERED);
        // A new session ends at once by default, which makes it read-only for its coaches.
        $session->setAccessEndDate(new DateTime('+1 day'))->setCoachAccessEndDate(new DateTime('+1 day'));
        $session->addCourse($course);
        $session->addUserInCourse(Session::COURSE_COACH, $em->find(User::class, $coach->getId()), $course);
        $em->flush();
        $survey = $this->survey($f, 'In the session', 'SESSION', 0, $session);
        $url = '/api/survey/questions/'.$survey->getIid().'?sid='.$session->getId();
        $payload = ['type' => 'open', 'question' => 'x'];
        $this->setting('allow_coach_to_edit_course_session', 'true');

        $this->setting('survey.extend_rights_for_coach_on_survey', 'false');
        $this->assertSame(403, $this->send($f, $coach, 'POST', $url, $payload)['status']);

        $this->setting('survey.extend_rights_for_coach_on_survey', 'true');
        $allowed = $this->send($f, $coach, 'POST', $url, $payload);
        $this->assertSame(201, $allowed['status'], json_encode($allowed['data']));

        // Once the session has ended it is read-only for the coach.
        $em = $this->getEntityManager();
        $em->find(Session::class, $session->getId())
            ->setAccessEndDate(new DateTime('-1 day'))
            ->setCoachAccessEndDate(new DateTime('-1 day'))
        ;
        $em->flush();
        $this->assertSame(403, $this->send($f, $coach, 'POST', $url, $payload)['status']);
    }

    public function testMeetingPollsHiddenAndAnsweredSurveysCannotBeEdited(): void
    {
        $f = $this->context('locked');
        $payload = ['type' => 'open', 'question' => 'x'];
        $poll = $this->survey($f, 'Poll', 'POLL', 3);
        $hidden = $this->survey($f, 'Hidden', 'HIDDEN');
        $answered = $this->survey($f, 'Answered', 'ANSWERED');
        $question = $this->create($f, $answered, $payload);
        $em = $this->getEntityManager();
        $em->persist((new CSurveyAnswer())->setSurvey($em->find(CSurvey::class, $answered->getIid()))->setQuestion($em->find(CSurveyQuestion::class, $question))->setUser('someone')->setOptionId('1')->setValue(1));
        $em->flush();
        $this->setting('survey.hide_survey_edition', 'HIDDEN');
        $this->setting('survey.survey_allow_answered_question_edit', 'false');

        $this->assertSame(400, $this->post($f, $f['teacher'], $poll, '', $payload)['status']);
        $this->assertSame(403, $this->post($f, $f['teacher'], $hidden, '', $payload)['status']);
        $this->assertSame(403, $this->post($f, $f['teacher'], $answered, '', $payload)['status']);

        $this->setting('survey.survey_allow_answered_question_edit', 'true');
        $this->assertSame(201, $this->post($f, $f['teacher'], $answered, '', $payload)['status']);
    }

    public function testAPersonalitySurveyTakesPersonalityQuestionsLinkedToItsCategories(): void
    {
        $f = $this->context('personality');
        $survey = $this->survey($f, 'Personality', 'PERSO', 1);
        $payload = ['type' => 'personality_choice', 'question' => 'Which?'];
        $result = $this->post($f, $f['teacher'], $survey, '', $payload);
        if (400 === $result['status'] && str_contains(json_encode($result['data']), 'not supported')) {
            $this->markTestSkipped('Personality surveys are not supported in this context.');
        }
        $this->assertSame(400, $result['status'], 'Categories come first.');

        $em = $this->getEntityManager();
        $categories = [];
        foreach (['Calm', 'Bold'] as $sort => $name) {
            $category = new CSurveyPersonalityCategory($em->find(CSurvey::class, $survey->getIid()), $name, $sort + 1);
            $em->persist($category);
            $categories[] = $category;
        }
        $em->flush();
        $options = fn (int $second): array => [['text' => 'a', 'value' => $categories[0]->getIid()], ['text' => 'b', 'value' => $second]];

        $this->assertSame(400, $this->post($f, $f['teacher'], $survey, '', ['type' => 'open', 'question' => 'x'])['status']);
        $this->assertSame(400, $this->post($f, $f['teacher'], $survey, '', $payload + ['options' => $options(999999999)])['status']);
        $created = $this->post($f, $f['teacher'], $survey, '', $payload + ['options' => $options($categories[1]->getIid())]);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $this->assertTrue($this->questions($survey)[0]->isMandatory());
    }

    public function testTheTeacherListShowsEverySurveyWithItsActions(): void
    {
        $f = $this->context('list');
        $feedback = $this->survey($f, 'Alpha feedback', 'ALPHA');
        $this->create($f, $feedback, ['type' => 'open', 'question' => 'x']);
        $this->survey($f, 'Beta meeting', 'BETA', 3);
        $closed = $this->survey($f, 'Gamma closed', 'GAMMA');
        $closed->setAvailFrom(new DateTime('-10 days'))->setAvailTill(new DateTime('-5 days'))->setResultsHiddenFromTeacher(true);
        $future = $this->survey($f, 'Delta future', 'DELTA');
        $future->setAvailFrom(new DateTime('+5 days'));
        $this->getEntityManager()->flush();

        $list = $this->list($f, $f['teacher']);

        $this->assertTrue($list['canManage']);
        $this->assertTrue($list['canCreate']);
        $this->assertSame(4, $list['totalItems']);
        $items = array_column($list['items'], null, 'code');
        $this->assertSame(1, $items['ALPHA']['questionCount']);
        $this->assertSame('open', $items['ALPHA']['availabilityStatus']);
        $this->assertSame('closed', $items['GAMMA']['availabilityStatus']);
        $this->assertSame('not_started', $items['DELTA']['availabilityStatus']);
        $this->assertTrue($items['ALPHA']['canEdit'] && $items['ALPHA']['canCopy'] && $items['ALPHA']['canReport']);
        $this->assertFalse($items['ALPHA']['canSendToTutors']);
        $this->assertFalse($items['ALPHA']['canAnswer']);
        $this->assertFalse($items['BETA']['canCopy']);
        $this->assertFalse($items['BETA']['canPreview']);
        $this->assertFalse($items['GAMMA']['canReport'], 'Results hidden from the teacher.');
        $this->assertSame(['Beta meeting'], array_column($this->list($f, $f['teacher'], 'meeting poll')['items'], 'title'));
        $this->assertSame(['Alpha feedback'], array_column($this->list($f, $f['teacher'], 'ALPH')['items'], 'title'));

        $this->setting('survey.hide_survey_edition', '*');
        $this->setting('survey.hide_survey_reporting_button', 'true');
        $locked = $this->list($f, $f['teacher']);
        $this->assertFalse($locked['canCreate']);
        $this->assertFalse($locked['items'][0]['canEdit']);
        $this->assertFalse($locked['items'][0]['canDelete']);
        $this->assertFalse($locked['items'][0]['canReport']);
    }

    public function testALearnerSeesTheOpenSurveysTheyWereInvitedTo(): void
    {
        $f = $this->context('learner');
        $todo = $this->survey($f, 'To do', 'TODO');
        $done = $this->survey($f, 'Done', 'DONE');
        $this->survey($f, 'Not invited', 'NOPE');
        $closed = $this->survey($f, 'Over', 'OVER');
        $closed->setAvailFrom(new DateTime('-10 days'))->setAvailTill(new DateTime('-5 days'));
        $this->getEntityManager()->flush();
        $this->invite($todo, $f['learner'], false);
        $this->invite($done, $f['learner'], true);
        $this->invite($closed, $f['learner'], false);
        $future = $this->survey($f, 'Soon', 'SOON');
        $future->setAvailFrom(new DateTime('+5 days'));
        $this->getEntityManager()->flush();
        $this->invite($future, $f['learner'], false);
        $this->invite($this->survey($f, 'For a classmate', 'MATE'), $this->createUser('svq_mate'), false);

        $list = $this->list($f, $f['learner']);

        $this->assertFalse($list['canManage']);
        $this->assertFalse($list['canCreate']);
        $this->assertSame(['Done', 'To do'], array_column($list['items'], 'title'));
        $this->assertFalse($list['items'][0]['canAnswer']);
        $this->assertTrue($list['items'][1]['canAnswer']);
        $this->assertFalse($list['items'][1]['canEdit']);
        $this->assertStringContainsString('invitationCode=', $list['items'][1]['answerUrl']);
        $this->assertSame(['Done'], array_column($this->list($f, $f['learner'], 'done')['items'], 'title'));
    }

    /**
     * @return Context
     */
    private function context(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Survey editor '.$prefix);
        $teacher = $this->createUser('svq_teacher_'.$prefix);
        $learner = $this->createUser('svq_learner_'.$prefix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $courseRepo->update($course);

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner];
    }

    /**
     * @param Context $f
     */
    private function survey(array $f, string $title, string $code, int $type = 0, ?Session $session = null): CSurvey
    {
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $survey = (new CSurvey())
            ->setCode($code)
            ->setTitle($title)
            ->setLang('en_US')
            ->setAvailFrom(new DateTime('-1 day'))
            ->setAvailTill(new DateTime('+30 days'))
            ->setSurveythanks('Thanks')
            ->setAnonymous('0')
            ->setVisibleResults(0)
            ->setIsShared('0')
            ->setTemplate('template')
            ->setSurveyType($type)
            ->setSurveyVersion('')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course, null === $session ? null : $this->getEntityManager()->find(Session::class, $session->getId()))
        ;
        $em = $this->getEntityManager();
        $em->persist($survey);
        $em->flush();

        return $survey;
    }

    private function invite(CSurvey $survey, User $user, bool $answered): void
    {
        $em = $this->getEntityManager();
        $survey = $em->find(CSurvey::class, $survey->getIid());
        $invitation = (new CSurveyInvitation())
            ->setSurvey($survey)
            ->setUser($em->find(User::class, $user->getId()))
            ->setCourse($survey->getResourceNode()->getResourceLinks()->first()->getCourse())
            ->setInvitationCode(md5((string) $survey->getIid().$user->getId()))
            ->setInvitationDate(new DateTime())
            ->setReminderDate(new DateTime())
            ->setAnswered($answered ? 1 : 0)
            ->setLpItemId(0)
        ;
        $em->persist($invitation);
        $em->flush();
    }

    /**
     * @return CSurveyQuestion[]
     */
    private function questions(CSurvey $survey): array
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $survey->getIid()], ['sort' => 'ASC']);
    }

    /**
     * @param CSurveyQuestion[] $questions
     *
     * @return list<string>
     */
    private function texts(array $questions): array
    {
        return array_values(array_map(static fn (CSurveyQuestion $q): string => $q->getSurveyQuestion(), $questions));
    }

    /**
     * @return list<string>
     */
    private function optionTexts(CSurveyQuestion $question): array
    {
        $options = $question->getOptions()->toArray();
        usort($options, static fn (CSurveyQuestionOption $a, CSurveyQuestionOption $b): int => $a->getSort() <=> $b->getSort());

        return array_map(static fn (CSurveyQuestionOption $o): string => $o->getOptionText(), $options);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function send(array $f, User $user, string $method, string $url, ?array $body = null): array
    {
        $options = [];
        if (null !== $body) {
            $type = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
            $options = ['headers' => ['Content-Type' => $type], 'body' => json_encode((object) $body, JSON_THROW_ON_ERROR)];
        }
        $separator = str_contains($url, '?') ? '&' : '?';
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request($method, $url.$separator.'cid='.$f['course']->getId(), $options)
        ;
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function post(array $f, User $user, CSurvey $survey, string $suffix, array $body): array
    {
        return $this->send($f, $user, 'POST', '/api/survey/questions/'.$survey->getIid().$suffix, $body);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function edit(array $f, CSurvey $survey, int $questionId, array $body): array
    {
        return $this->send($f, $f['teacher'], 'PATCH', '/api/survey/questions/'.$survey->getIid().'/'.$questionId, $body);
    }

    /**
     * @param Context $f
     */
    private function remove(array $f, User $user, CSurvey $survey, int $questionId): int
    {
        return $this->send($f, $user, 'DELETE', '/api/survey/questions/'.$survey->getIid().'/'.$questionId)['status'];
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     */
    private function create(array $f, CSurvey $survey, array $body): int
    {
        $result = $this->post($f, $f['teacher'], $survey, '', $body);
        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $questions = $this->questions($survey);

        return (int) end($questions)->getIid();
    }

    /**
     * @param Context $f
     *
     * @return array<string, mixed>
     */
    private function list(array $f, User $user, string $search = ''): array
    {
        $result = $this->send($f, $user, 'GET', '/api/survey/list?search='.urlencode($search));
        $this->assertSame(200, $result['status'], json_encode($result['data']));

        return $result['data'];
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }
}
