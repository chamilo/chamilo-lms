<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyInvitation;
use Chamilo\CourseBundle\Entity\CSurveyPersonalityCategory;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

use const JSON_THROW_ON_ERROR;

/**
 * The survey list lets a teacher duplicate, empty, multiply for classes, send to group tutors and delete surveys.
 * Each action must only touch a survey of the course the teacher manages, and must leave the others as they were.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User}
 */
final class SurveyActionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testADuplicateKeepsTheSettingsTheQuestionsTheirOptionsAndTheConditionsButNotTheAnswers(): void
    {
        $f = $this->context('dup');
        $survey = $this->survey($f, 'Course feedback', 'FEEDBACK');
        $survey->setSubtitle('Sub')->setIntro('<p>Intro</p>')->setAnonymous('1')->setShuffle(true)->setDuration(15);
        $parent = $this->question($survey, 'multiplechoice', 'Did you like it?', 1, ['Yes', 'No']);
        $child = $this->question($survey, 'open', 'Why not?', 2);
        $child->setParent($parent)->setParentOption($parent->getOptions()->last());
        $this->getEntityManager()->flush();
        $this->invite($survey, $f['learner'], true);
        $survey->setInvited(1)->setAnswered(1);
        $this->getEntityManager()->flush();

        $result = $this->act($f, 'duplicate', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['success']);
        $this->assertSame('Survey duplicated.', $result['data']['message']);
        $this->assertSame((int) $survey->getIid(), $result['data']['surveyId']);
        $this->assertNotSame((int) $survey->getIid(), $result['data']['newSurveyId']);
        $this->getEntityManager()->clear();
        $copy = $this->getEntityManager()->find(CSurvey::class, $result['data']['newSurveyId']);
        $this->assertSame('Course feedback Copy', $copy->getTitle());
        $this->assertSame('FEEDBACK-copy', $copy->getCode(), 'The code stays unique.');
        $this->assertSame('Sub', $copy->getSubtitle());
        $this->assertSame('<p>Intro</p>', $copy->getIntro());
        $this->assertSame('1', $copy->getAnonymous());
        $this->assertTrue($copy->getShuffle());
        $this->assertSame(15, $copy->getDuration());
        $this->assertSame(0, $copy->getInvited(), 'Nobody was invited to the copy.');
        $this->assertSame(0, $copy->getAnswered());
        $this->assertSame($survey->getAvailFrom()->format('Y-m-d'), $copy->getAvailFrom()->format('Y-m-d'));
        $this->assertSame(0, $this->rows(CSurveyInvitation::class, $copy));
        $this->assertSame(0, $this->rows(CSurveyAnswer::class, $copy));
        $questions = $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $copy], ['sort' => 'ASC']);
        $this->assertSame(['Did you like it?', 'Why not?'], array_map(static fn (CSurveyQuestion $q): string => $q->getSurveyQuestion(), $questions));
        $this->assertSame(['Yes', 'No'], array_map(static fn (CSurveyQuestionOption $o): string => $o->getOptionText(), $questions[0]->getOptions()->toArray()));
        $this->assertNotSame($parent->getIid(), $questions[0]->getIid(), 'The questions are copies.');
        $this->assertSame($questions[0]->getIid(), $questions[1]->getParent()->getIid(), 'The condition points at the copied question.');
        $this->assertSame('No', $questions[1]->getParentOption()->getOptionText());
        $this->assertSame($questions[0]->getIid(), $questions[1]->getParentOption()->getQuestion()->getIid(), 'And at the option of the copy.');
        $this->assertSame(1, $this->rows(CSurveyInvitation::class, $survey), 'The original keeps its invitation.');

        $again = $this->act($f, 'duplicate', $survey);
        $this->assertSame('FEEDBACK-copy-2', $this->getEntityManager()->find(CSurvey::class, $again['data']['newSurveyId'])->getCode(), 'A second copy gets the next code.');
    }

    public function testAMeetingPollCannotBeDuplicatedMultipliedOrSentFromTheList(): void
    {
        $f = $this->context('poll');
        $poll = $this->survey($f, 'Meeting', 'POLL');
        $poll->setSurveyType(3);
        $this->question($poll, 'open', 'Who comes from {{class_name}}?', 1);
        $this->courseGroup($f, 'Poll group', [$f['learner']]);
        $tutored = $this->courseGroup($f, 'Poll tutored group', []);
        $this->groupTutor($f, $tutored, $this->createUser('poll_tutor'));
        $this->surveyGroupField($poll, (int) $tutored->getIid());
        $this->getEntityManager()->flush();

        foreach (['duplicate', 'multiplicate', 'send-to-tutors'] as $action) {
            $this->assertSame(400, $this->act($f, $action, $poll)['status'], $action);
        }
        $this->assertSame(1, $this->surveyCount($f['course']), 'No copy was made.');
    }

    public function testEmptyingASurveyDeletesItsAnswersAndInvitationsAndResetsTheCountersOnly(): void
    {
        $f = $this->context('empty');
        $survey = $this->survey($f, 'To empty', 'EMPTY');
        $question = $this->question($survey, 'open', 'Comment?', 1);
        $other = $this->survey($f, 'Not touched', 'KEEP');
        $otherQuestion = $this->question($other, 'open', 'Other?', 1);
        foreach ([$survey, $other] as $current) {
            $this->invite($current, $f['learner'], true);
        }
        $this->answer($survey, $question, 'learner');
        $this->answer($other, $otherQuestion, 'learner');
        $survey->setInvited(1)->setAnswered(1);
        $this->getEntityManager()->flush();

        $result = $this->act($f, 'empty', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame('Survey answers deleted.', $result['data']['message']);
        $this->getEntityManager()->clear();
        $this->assertSame(0, $this->rows(CSurveyAnswer::class, $survey));
        $this->assertSame(0, $this->rows(CSurveyInvitation::class, $survey));
        $this->assertSame(1, $this->rows(CSurveyAnswer::class, $other), 'Another survey keeps its answers.');
        $this->assertSame(1, $this->rows(CSurveyInvitation::class, $other));
        $emptied = $this->getEntityManager()->find(CSurvey::class, $survey->getIid());
        $this->assertSame([0, 0], [$emptied->getInvited(), $emptied->getAnswered()]);
        $this->assertSame(1, $this->rows(CSurveyQuestion::class, $emptied), 'The questions stay.');
    }

    public function testDuplicatingAPersonalitySurveyCopiesItsCategoriesAndPointsTheOptionsAtThem(): void
    {
        $f = $this->context('personality');
        $survey = $this->survey($f, 'Personality', 'PERSO');
        $survey->setSurveyType(1);
        $em = $this->getEntityManager();
        $trait = new CSurveyPersonalityCategory($survey, 'Extraversion', 1);
        $other = new CSurveyPersonalityCategory($survey, 'Openness', 2);
        $em->persist($trait);
        $em->persist($other);
        $em->flush();
        $question = $this->question($survey, 'personality_choice', 'I like parties', 1, ['Agree', 'Disagree']);
        $options = $question->getOptions()->toArray();
        $options[0]->setValue((int) $trait->getIid());
        $options[1]->setValue((int) $other->getIid());
        $em->flush();

        $result = $this->act($f, 'duplicate', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $em->clear();
        $copy = $em->find(CSurvey::class, $result['data']['newSurveyId']);
        $categories = $em->getRepository(CSurveyPersonalityCategory::class)->findBy(['survey' => $copy], ['sort' => 'ASC']);
        $this->assertSame(['Extraversion', 'Openness'], array_map(static fn (CSurveyPersonalityCategory $c): string => $c->getLabel(), $categories));
        $copied = $em->getRepository(CSurveyQuestion::class)->findOneBy(['survey' => $copy]);
        $values = array_map(static fn (CSurveyQuestionOption $o): int => $o->getValue(), $copied->getOptions()->toArray());
        $this->assertSame([(int) $categories[0]->getIid(), (int) $categories[1]->getIid()], $values, 'The options point at the categories of the copy, not of the original.');
        $this->assertNotContains((int) $trait->getIid(), $values);
        $this->assertCount(2, $em->getRepository(CSurveyPersonalityCategory::class)->findBy(['survey' => $survey->getIid()]), 'The original keeps its own.');
    }

    public function testEmptyingASurveyInASessionKeepsTheAnswersOfTheBaseCourseAndOfOtherSessions(): void
    {
        $f = $this->context('session_empty');
        $survey = $this->survey($f, 'Shared survey', 'SHARED');
        $question = $this->question($survey, 'open', 'Q', 1);
        $em = $this->getEntityManager();
        $session = $this->createSession('Survey session one');
        $elsewhere = $this->createSession('Survey session two');
        $sessions = self::getContainer()->get(SessionRepository::class);
        $course = $em->find(Course::class, $f['course']->getId());
        foreach ([$session, $elsewhere] as $current) {
            $current->addCourse($course);
            $sessions->update($current);
        }
        $session->addGeneralCoach($em->find(User::class, $f['teacher']->getId()));
        $session->setVisibility(SessionEntity::AVAILABLE);
        $sessions->update($session);
        $sessions->addUserInCourse(SessionEntity::COURSE_COACH, $em->find(User::class, $f['teacher']->getId()), $course, $session);
        $sessions->update($session);
        $em->persist((new CSurveyAnswer())->setSurvey($survey)->setQuestion($question)->setUser('learner')->setOptionId('1')->setValue(1)->setSessionId((int) $session->getId()));
        $em->persist((new CSurveyAnswer())->setSurvey($survey)->setQuestion($question)->setUser('learner')->setOptionId('1')->setValue(1)->setSessionId((int) $elsewhere->getId()));
        $em->persist((new CSurveyAnswer())->setSurvey($survey)->setQuestion($question)->setUser('learner')->setOptionId('1')->setValue(1));
        foreach ([$session, $elsewhere, null] as $context) {
            $invitation = $this->invite($survey, $f['learner'], true);
            $invitation->setSession(null === $context ? null : $em->find(Session::class, $context->getId()));
            $invitation->setInvitationCode(md5(uniqid('', true)));
        }
        $em->flush();
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.show_surveys_base_in_sessions', 'true');
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.extend_rights_for_coach_on_survey', 'true');

        $result = $this->raw($f, 'POST', '/api/survey/actions/'.$survey->getIid().'/empty?cid='.$f['course']->getId().'&sid='.$session->getId(), '{}', $f['teacher']);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $em->clear();
        $left = $em->getRepository(CSurveyAnswer::class)->findBy(['survey' => $survey->getIid()]);
        $this->assertEqualsCanonicalizing([(int) $elsewhere->getId(), 0], array_map(static fn (CSurveyAnswer $a): int => (int) $a->getSessionId(), $left), 'Only the answers of this session were deleted.');
        $this->assertCount(2, $em->getRepository(CSurveyInvitation::class)->findBy(['survey' => $survey->getIid()]), 'Only the invitation of this session was deleted.');
    }

    public function testASessionCoachCannotDeleteTheSurveysOfTheBaseCourse(): void
    {
        $f = $this->context('coach_base');
        $base = $this->survey($f, 'Base survey', 'BASE');
        $own = $this->survey($f, 'Session survey', 'OWN');
        $em = $this->getEntityManager();
        $session = $this->createSession('Survey coach session');
        $sessions = self::getContainer()->get(SessionRepository::class);
        $course = $em->find(Course::class, $f['course']->getId());
        // The contextual roles leave out the coaches of an open course.
        $course->setVisibility(Course::REGISTERED);
        $session->addCourse($course);
        $session->addGeneralCoach($em->find(User::class, $f['teacher']->getId()));
        $session->setVisibility(SessionEntity::AVAILABLE);
        $sessions->update($session);
        $coach = $this->createUser('sva_coach_base', '', '', 'ROLE_TEACHER');
        $sessions->addUserInCourse(SessionEntity::COURSE_COACH, $coach, $course, $session);
        $sessions->update($session);
        $own->getResourceNode()->getResourceLinks()->first()->setSession($em->find(Session::class, $session->getId()));
        $em->flush();
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.show_surveys_base_in_sessions', 'true');
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.extend_rights_for_coach_on_survey', 'true');
        $query = '?cid='.$f['course']->getId().'&sid='.$session->getId();
        // The collections of the session still ignore the coach.
        $em->clear();
        $delete = fn (CSurvey $survey, User $as): int => $this->raw($f, 'POST', '/api/survey/actions/'.$survey->getIid().'/delete'.$query, '{}', $as)['status'];
        $bulk = $this->raw($f, 'POST', '/api/survey/actions/bulk-delete'.$query, json_encode(['surveyIds' => [$base->getIid()]], JSON_THROW_ON_ERROR), $coach);

        $this->assertSame(
            ['base, coach' => 403, 'base, coach, bulk' => 403, 'session, coach' => 201, 'base, teacher' => 201],
            [
                'base, coach' => $delete($base, $coach),
                'base, coach, bulk' => $bulk['status'],
                'session, coach' => $delete($own, $coach),
                'base, teacher' => $delete($base, $f['teacher']),
            ]
        );
    }

    public function testQuestionsWithClassAndStudentPlaceholdersAreMultipliedForEachGroupAndCanBeRemoved(): void
    {
        $f = $this->context('multi');
        $survey = $this->survey($f, 'Per class', 'CLASSES');
        $this->question($survey, 'open', 'General comment', 1);
        $class = $this->question($survey, 'multiplechoice', 'How was {{class_name}}?', 2, ['Good {{class_name}}', 'Bad']);
        $student = $this->question($survey, 'open', 'Rate {{student_full_name}} of {{class_name}}', 3);
        $first = $this->createUser('multi_user_a');
        $second = $this->createUser('multi_user_b');
        $third = $this->createUser('multi_user_c');
        $this->courseGroup($f, 'Group Alpha', [$first, $second]);
        $this->courseGroup($f, 'Group Beta', [$third]);

        $result = $this->act($f, 'multiplicate', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame('Updated', $result['data']['message']);
        $this->getEntityManager()->clear();
        $generated = $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $survey->getIid(), 'surveyQuestionComment' => 'generated'], ['sort' => 'ASC']);
        $texts = array_map(static fn (CSurveyQuestion $q): string => $q->getSurveyQuestion(), $generated);
        $this->assertSame([
            'How was Group Alpha?',
            'Rate '.$first->getFullName().' of Group Alpha',
            'Rate '.$second->getFullName().' of Group Alpha',
            'Question for next class',
            'How was Group Beta?',
            'Rate '.$third->getFullName().' of Group Beta',
        ], $texts, 'One block per group, separated by a page break.');
        $this->assertSame(['multiplechoice', 'open', 'open', 'pagebreak', 'multiplechoice', 'open'], array_map(static fn (CSurveyQuestion $q): string => $q->getType(), $generated));
        $this->assertSame(['Good Group Alpha', 'Bad'], array_map(static fn (CSurveyQuestionOption $o): string => $o->getOptionText(), $generated[0]->getOptions()->toArray()), 'The options are filled in too.');
        $this->assertGreaterThan($student->getSort(), $generated[0]->getSort(), 'The generated questions come after the originals.');
        $this->assertNotNull($class->getIid());

        $again = $this->act($f, 'multiplicate', $survey);
        $this->assertSame(201, $again['status'], 'The template questions are used again, not the generated ones.');
        $this->assertCount(12, $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $survey->getIid(), 'surveyQuestionComment' => 'generated']));

        $removed = $this->act($f, 'remove-multiplicate', $survey);
        $this->assertSame(201, $removed['status'], json_encode($removed['data']));
        $this->assertSame('Updated', $removed['data']['message']);
        $this->getEntityManager()->clear();
        $left = $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $survey->getIid()]);
        $this->assertSame(3, \count($left), 'Only the generated questions were removed.');
    }

    public function testClassesOfTheCourseAreUsedBeforeCourseGroupsAndMayBeSortedByName(): void
    {
        $f = $this->context('multi_ug');
        $survey = $this->survey($f, 'Per class', 'UGCLASSES');
        $this->question($survey, 'open', '{{student_full_name}} in {{class_name}}', 1);
        $zed = $this->createUser('ug_zed');
        $abe = $this->createUser('ug_abe');
        $this->getEntityManager()->find(User::class, $zed->getId())->setLastname('Zed');
        $this->getEntityManager()->find(User::class, $abe->getId())->setLastname('Abe');
        $this->getEntityManager()->flush();
        $this->courseGroup($f, 'Ignored course group', [$zed]);
        $class = $this->createUserGroup('Class of 2030');
        $this->classOfCourse($f, $class, [$zed, $abe]);
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.survey_duplicate_order_by_name', 'true');

        $result = $this->act($f, 'multiplicate', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->getEntityManager()->clear();
        $texts = array_map(
            static fn (CSurveyQuestion $q): string => $q->getSurveyQuestion(),
            $this->getEntityManager()->getRepository(CSurveyQuestion::class)->findBy(['survey' => $survey->getIid(), 'surveyQuestionComment' => 'generated'], ['sort' => 'ASC'])
        );
        $this->assertCount(2, $texts);
        $this->assertStringEndsWith('in Class of 2030', $texts[0]);
        $this->assertStringStartsWith($this->getEntityManager()->find(User::class, $abe->getId())->getFullName(), $texts[0], 'Sorted by last name: Abe before Zed.');
        $this->assertStringNotContainsString('Ignored course group', implode('|', $texts));
    }

    public function testMultiplyingNeedsPlaceholdersAndGroupsWithUsers(): void
    {
        $f = $this->context('multi_bad');
        $plain = $this->survey($f, 'No placeholders', 'PLAIN');
        $this->question($plain, 'open', 'Nothing special', 1);
        $templated = $this->survey($f, 'With placeholders', 'TEMPL');
        $this->question($templated, 'open', 'About {{class_name}}', 1);
        $generatedOnly = $this->survey($f, 'Generated only', 'GENONLY');
        $this->question($generatedOnly, 'open', 'About {{class_name}}', 1)->setSurveyQuestionComment('generated');
        $this->getEntityManager()->flush();

        $noPlaceholder = $this->act($f, 'multiplicate', $plain);
        $generated = $this->act($f, 'multiplicate', $generatedOnly);
        $noGroups = $this->act($f, 'multiplicate', $templated);
        $this->courseGroup($f, 'Empty group', []);
        $emptyGroup = $this->act($f, 'multiplicate', $templated);

        $this->assertSame(400, $noPlaceholder['status'], 'The survey has no placeholder question.');
        $this->assertSame(400, $generated['status'], 'A generated question is not a template.');
        $this->assertSame(400, $noGroups['status'], 'The course has no class or group.');
        $this->assertSame(400, $emptyGroup['status'], 'A group without users is ignored.');
        $this->courseGroup($f, 'Group with a learner', [$f['learner']]);
        $this->assertSame(400, $this->act($f, 'multiplicate', $generatedOnly)['status'], 'Even with a group, a generated question is not a template.');
        $this->assertSame(1, $this->rows(CSurveyQuestion::class, $templated), 'Nothing was generated.');
    }

    public function testASurveyIsSentToTheTutorsOfItsGroupOncePerTutor(): void
    {
        $f = $this->context('tutors');
        $survey = $this->survey($f, 'Tutors survey', 'TUT');
        $this->question($survey, 'open', 'Feedback?', 1);
        $group = $this->courseGroup($f, 'Tutored group', []);
        $tutor = $this->createUser('tutor_one');
        $second = $this->createUser('tutor_two');
        $this->groupTutor($f, $group, $tutor);
        $this->groupTutor($f, $group, $second);
        $this->surveyGroupField($survey, (int) $group->getIid());

        $first = $this->act($f, 'send-to-tutors', $survey);
        $again = $this->act($f, 'send-to-tutors', $survey);

        $this->assertSame(201, $first['status'], json_encode($first['data']));
        $this->assertStringStartsWith('The invitation has been sent. Created: 2.', $first['data']['message']);
        $this->assertStringStartsWith('The invitation has been sent. Created: 0.', $again['data']['message'], 'A tutor who was invited is not invited twice.');
        $this->getEntityManager()->clear();
        $invitations = $this->getEntityManager()->getRepository(CSurveyInvitation::class)->findBy(['survey' => $survey->getIid()]);
        $this->assertCount(2, $invitations);
        $this->assertEqualsCanonicalizing([$tutor->getId(), $second->getId()], array_map(static fn (CSurveyInvitation $i): ?int => $i->getUser()->getId(), $invitations));
        foreach ($invitations as $invitation) {
            $this->assertSame((int) $group->getIid(), (int) $invitation->getGroup()->getIid(), 'The invitation names the group.');
            $this->assertSame(32, \strlen($invitation->getInvitationCode()));
            $this->assertSame(0, $invitation->getAnswered());
        }
        $this->assertSame(2, $this->getEntityManager()->find(CSurvey::class, $survey->getIid())->getInvited(), 'The invited counter follows.');
    }

    public function testSendingToTutorsNeedsALinkedGroupThatHasActiveTutors(): void
    {
        $f = $this->context('tutors_bad');
        $unlinked = $this->survey($f, 'Not linked', 'NOLINK');
        $missing = $this->survey($f, 'Missing group', 'MISSING');
        $this->surveyGroupField($missing, 99999999);
        $noTutors = $this->survey($f, 'No tutors', 'NOTUT');
        $group = $this->courseGroup($f, 'Group without tutor', []);
        $this->surveyGroupField($noTutors, (int) $group->getIid());
        $inactive = $this->survey($f, 'Inactive tutor', 'INACT');
        $inactiveGroup = $this->courseGroup($f, 'Group with inactive tutor', []);
        $tutor = $this->createUser('tutor_inactive');
        $this->groupTutor($f, $inactiveGroup, $tutor);
        $this->getEntityManager()->find(User::class, $tutor->getId())->setActive(User::INACTIVE);
        $this->surveyGroupField($inactive, (int) $inactiveGroup->getIid());
        $this->getEntityManager()->flush();

        foreach ([$unlinked, $missing, $noTutors, $inactive] as $survey) {
            $this->assertSame(400, $this->act($f, 'send-to-tutors', $survey)['status'], $survey->getTitle());
        }
        $this->assertSame(0, $this->rows(CSurveyInvitation::class, $noTutors));
        $this->assertSame(0, $this->rows(CSurveyInvitation::class, $inactive), 'An inactive tutor is not invited.');
    }

    public function testDeletingASurveyRemovesItsQuestionsAnswersAndInvitations(): void
    {
        $f = $this->context('delete');
        $survey = $this->survey($f, 'To delete', 'DEL');
        $question = $this->question($survey, 'open', 'Q', 1);
        $this->invite($survey, $f['learner'], true);
        $this->answer($survey, $question, 'learner');
        $keep = $this->survey($f, 'To keep', 'KEEPME');
        $surveyId = (int) $survey->getIid();

        $result = $this->act($f, 'delete', $survey);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame('Survey deleted.', $result['data']['message']);
        $this->getEntityManager()->clear();
        $this->assertNull($this->getEntityManager()->find(CSurvey::class, $surveyId));
        $this->assertSame(0, (int) $this->getEntityManager()->getRepository(CSurveyAnswer::class)->count(['survey' => $surveyId]));
        $this->assertSame(0, (int) $this->getEntityManager()->getRepository(CSurveyInvitation::class)->count(['survey' => $surveyId]));
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $keep->getIid()));
    }

    public function testSeveralSurveysCanBeDeletedAtOnceAndAForeignOneStopsTheWholeRequest(): void
    {
        $f = $this->context('bulk');
        $other = $this->context('bulk_other');
        $one = $this->survey($f, 'One', 'BULK1');
        $two = $this->survey($f, 'Two', 'BULK2');
        $three = $this->survey($f, 'Three', 'BULK3');
        $foreign = $this->survey($other, 'Foreign', 'FOREIGN');
        $ids = fn (CSurvey ...$surveys): array => array_map(static fn (CSurvey $s): int => (int) $s->getIid(), $surveys);

        $refused = $this->bulk($f, ['surveyIds' => $ids($one, $foreign)]);
        $this->assertSame(403, $refused['status'], 'One survey of another course.');
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $one->getIid()), 'The valid one was not deleted either.');
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $foreign->getIid()));

        $done = $this->bulk($f, ['surveyIds' => array_merge($ids($one, $two), [0, -3, (int) $one->getIid()])]);

        $this->assertSame(200, $done['status'], json_encode($done['data']));
        $this->assertSame(2, $done['data']['deletedCount'], 'Duplicated and invalid ids are ignored.');
        $this->assertSame('Selected surveys deleted.', $done['data']['message']);
        $this->getEntityManager()->clear();
        $this->assertNull($this->getEntityManager()->find(CSurvey::class, $one->getIid()));
        $this->assertNull($this->getEntityManager()->find(CSurvey::class, $two->getIid()));
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $three->getIid()));
    }

    public function testABulkDeleteNeedsAListOfExistingSurveys(): void
    {
        $f = $this->context('bulk_bad');
        $survey = $this->survey($f, 'Stays', 'STAYS');

        $this->assertSame(400, $this->bulk($f, ['surveyIds' => []])['status'], 'At least one survey.');
        $this->assertSame(400, $this->bulk($f, ['surveyIds' => [0, -1, 'x']])['status'], 'Only invalid ids.');
        $this->assertSame(400, $this->bulk($f, ['surveyIds' => 'not a list'])['status']);
        $this->assertSame(400, $this->bulk($f, [])['status'], 'A body without ids.');
        $this->assertSame(404, $this->bulk($f, ['surveyIds' => [99999999]])['status']);
        $this->assertSame(400, $this->raw($f, 'POST', '/api/survey/actions/bulk-delete', '[1', $f['teacher'])['status'], 'Broken JSON.');
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $survey->getIid()));
    }

    public function testOnlyTheTeachersOfTheCourseCanActOnItsSurveys(): void
    {
        $f = $this->context('access');
        $other = $this->context('access_other');
        $survey = $this->survey($f, 'Protected', 'PROT');
        $this->question($survey, 'open', 'Q', 1);
        $foreign = $this->survey($other, 'Foreign', 'FOR');

        foreach (['duplicate', 'empty', 'multiplicate', 'remove-multiplicate', 'send-to-tutors', 'delete'] as $action) {
            $this->assertSame(403, $this->act($f, $action, $survey, $f['learner'])['status'], 'A learner may not '.$action);
            $this->assertSame(403, $this->act($f, $action, $foreign)['status'], 'A survey of another course may not be '.$action);
        }
        $this->assertSame(403, $this->bulk($f, ['surveyIds' => [(int) $survey->getIid()]], $f['learner'])['status']);
        $this->assertSame(404, $this->act($f, 'delete', null, $f['teacher'], 99999999)['status'], 'There is no such survey.');
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $survey->getIid()));
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $foreign->getIid()));
        $this->assertSame(1, $this->surveyCount($f['course']), 'No copy was made.');
    }

    #[DataProvider('hiddenEditionValues')]
    public function testASurveyWhoseEditionIsHiddenByConfigurationCannotBeChanged(string $setting): void
    {
        $f = $this->context('h'.substr(md5($setting), 0, 5));
        $survey = $this->survey($f, 'Locked', 'LOCKED');
        $this->question($survey, 'open', 'Q', 1);
        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.hide_survey_edition', $setting);

        foreach (['duplicate', 'empty', 'delete'] as $action) {
            $this->assertSame(403, $this->act($f, $action, $survey)['status'], $action);
        }
        $this->assertSame(403, $this->bulk($f, ['surveyIds' => [(int) $survey->getIid()]])['status']);
        $this->assertNotNull($this->getEntityManager()->find(CSurvey::class, $survey->getIid()));

        self::getContainer()->get(SettingsManager::class)->updateSetting('survey.hide_survey_edition', 'ANOTHER');
        $this->assertSame(201, $this->act($f, 'duplicate', $survey)['status'], 'Another code does not lock it.');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function hiddenEditionValues(): iterable
    {
        yield 'everywhere' => ['true'];

        yield 'star' => ['*'];

        yield 'its own code' => ['OTHER,LOCKED , MORE'];
    }

    public function testASessionThatIsNotPartOfTheCourseIsRefused(): void
    {
        $f = $this->context('session');
        $survey = $this->survey($f, 'In session', 'SESS');
        $other = $this->context('session_other');
        $session = $this->createSession('survey action session');
        $this->getEntityManager()->flush();

        $result = $this->raw($f, 'POST', '/api/survey/actions/'.$survey->getIid().'/duplicate?cid='.$f['course']->getId().'&sid='.$session->getId(), '{}', $f['teacher']);

        $this->assertSame(403, $result['status'], json_encode($result['data']));
        $this->assertSame(1, $this->surveyCount($f['course']));
        $this->assertNotNull($other['course']->getId());
    }

    /**
     * @return Context
     */
    private function context(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Survey '.$prefix);
        $teacher = $this->createUser('sva_teacher_'.$prefix);
        $learner = $this->createUser('sva_learner_'.$prefix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $courseRepo->update($course);

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner];
    }

    /**
     * @param Context $f
     */
    private function survey(array $f, string $title, string $code): CSurvey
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
            ->setSurveyType(0)
            ->setSurveyVersion('')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($survey);
        $em->flush();

        return $survey;
    }

    /**
     * @param list<string> $options
     */
    private function question(CSurvey $survey, string $type, string $text, int $sort, array $options = []): CSurveyQuestion
    {
        $em = $this->getEntityManager();
        $question = (new CSurveyQuestion())
            ->setSurvey($survey)
            ->setSurveyQuestion($text)
            ->setSurveyQuestionComment('')
            ->setType($type)
            ->setDisplay('horizontal')
            ->setSort($sort)
            ->setSharedQuestionId(0)
            ->setMaxValue(0)
            ->setIsMandatory(false)
        ;
        $em->persist($question);
        $em->flush();
        foreach ($options as $index => $label) {
            $em->persist((new CSurveyQuestionOption())->setSurvey($survey)->setQuestion($question)->setOptionText($label)->setSort($index + 1)->setValue($index + 1));
        }
        $em->flush();
        $em->refresh($question);

        return $question;
    }

    private function invite(CSurvey $survey, User $user, bool $answered): CSurveyInvitation
    {
        $em = $this->getEntityManager();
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

        return $invitation;
    }

    private function answer(CSurvey $survey, CSurveyQuestion $question, string $user): void
    {
        $em = $this->getEntityManager();
        $em->persist((new CSurveyAnswer())->setSurvey($survey)->setQuestion($question)->setUser($user)->setOptionId('1')->setValue(1));
        $em->flush();
    }

    /**
     * @param class-string $class
     */
    private function rows(string $class, CSurvey $survey): int
    {
        return (int) $this->getEntityManager()->getRepository($class)->count(['survey' => $survey->getIid()]);
    }

    private function surveyCount(Course $course): int
    {
        return (int) $this->getEntityManager()->getRepository(CSurvey::class)->count([]) - (int) $this->getEntityManager()->createQuery(
            'SELECT COUNT(s.iid) FROM '.CSurvey::class.' s WHERE s.iid NOT IN (SELECT s2.iid FROM '.CSurvey::class.' s2 JOIN s2.resourceNode n JOIN n.resourceLinks l WHERE IDENTITY(l.course) = :course)'
        )->setParameter('course', $course->getId())->getSingleScalarResult();
    }

    /**
     * @param Context         $f
     * @param list<User|null> $members
     */
    private function courseGroup(array $f, string $title, array $members): CGroup
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $f['course']->getId());
        $group = (new CGroup())->setTitle($title)->setParent($course)->setCreator($this->getAdmin())->setMaxStudent(100)->addCourseLink($course);
        $em->persist($group);
        $em->flush();
        foreach (array_filter($members) as $member) {
            $em->persist((new CGroupRelUser())->setGroup($group)->setUser($em->find(User::class, $member->getId()))->setCId((int) $course->getId())->setStatus(0)->setRole('')->setReadyAutogroup(false));
        }
        $em->flush();

        return $group;
    }

    /**
     * @param Context $f
     */
    private function groupTutor(array $f, CGroup $group, User $tutor): void
    {
        $em = $this->getEntityManager();
        $em->persist((new CGroupRelTutor())->setGroup($group)->setUser($em->find(User::class, $tutor->getId()))->setCId((int) $f['course']->getId()));
        $em->flush();
    }

    private function surveyGroupField(CSurvey $survey, int $groupId): void
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['variable' => 'group_id', 'itemType' => ExtraField::SURVEY_FIELD_TYPE]);
        if (!$field instanceof ExtraField) {
            $field = (new ExtraField())
                ->setItemType(ExtraField::SURVEY_FIELD_TYPE)
                ->setValueType(ExtraField::FIELD_TYPE_INTEGER)
                ->setVariable('group_id')
                ->setDisplayText('Group')
                ->setDefaultValue('')
                ->setFieldOrder(0)
                ->setVisibleToSelf(true)
                ->setChangeable(true)
            ;
            $em->persist($field);
            $em->flush();
        }
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $survey->getIid())->setFieldValue((string) $groupId));
        $em->flush();
    }

    /**
     * @param Context    $f
     * @param list<User> $members
     */
    private function classOfCourse(array $f, Usergroup $class, array $members): void
    {
        $em = $this->getEntityManager();
        $em->persist((new UsergroupRelCourse())->setUsergroup($class)->setCourse($em->find(Course::class, $f['course']->getId())));
        foreach ($members as $member) {
            $em->persist((new UsergroupRelUser())->setUsergroup($class)->setUser($em->find(User::class, $member->getId()))->setRelationType(0));
        }
        $em->flush();
    }

    /**
     * @param Context $f
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function act(array $f, string $action, ?CSurvey $survey, ?User $as = null, ?int $surveyId = null): array
    {
        $id = $surveyId ?? (int) $survey?->getIid();

        return $this->raw($f, 'POST', '/api/survey/actions/'.$id.'/'.$action, '{}', $as ?? $f['teacher']);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function bulk(array $f, array $body, ?User $as = null): array
    {
        return $this->raw($f, 'POST', '/api/survey/actions/bulk-delete', [] === $body ? '{}' : json_encode($body, JSON_THROW_ON_ERROR), $as ?? $f['teacher']);
    }

    /**
     * @param Context $f
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function raw(array $f, string $method, string $uri, string $body, User $as): array
    {
        $uri .= (str_contains($uri, '?') ? '&' : '?').(str_contains($uri, 'cid=') ? '' : 'cid='.$f['course']->getId().'&sid=0');
        $options = ['headers' => ['Content-Type' => 'application/json']];
        if ('' !== $body) {
            $options['body'] = $body;
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request($method, $uri, $options);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
