<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyInvitation;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Export by class" over several surveys: one worksheet per class of the course, one block of columns
 * per survey and respondent, one row per class member with the answer given about that member.
 */
final class SurveyClassPeerExportApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;
    private User $teacher;

    /**
     * @var array<string, User>
     */
    private array $students = [];
    private CSurvey $surveyOne;
    private CSurvey $surveyTwo;
    private ?string $lastBody = null;

    public function testWorkbookHasOneSheetPerClassWithAlignedNamesAnswersAndMergedHeaders(): void
    {
        $this->buildFixture('a');

        $spreadsheet = $this->download($this->teacher, [$this->surveyOne, $this->surveyTwo]);

        self::assertSame(['Class Alpha', 'Class Beta'], $spreadsheet->getSheetNames());
        $alpha = $spreadsheet->getSheetByName('Class Alpha');

        // Survey one (group "Team One"): Adams then Brown answered, two template questions each.
        self::assertSame('Team One - Ann Adams', $alpha->getCell('C1')->getValue());
        self::assertSame('Team One - Bob Brown', $alpha->getCell('E1')->getValue());
        self::assertContains('C1:D1', $alpha->getMergeCells());
        self::assertContains('E1:F1', $alpha->getMergeCells());
        // Survey two has no group: the survey title stands in, the respondent is Clark.
        self::assertSame('Peer survey two - Cy Clark', $alpha->getCell('G1')->getValue());
        self::assertArrayNotHasKey('G1:G1', $alpha->getMergeCells(), 'A one-column block is not merged.');

        // Row 2: the template questions, row 3 onward: one row per member, names in A and B.
        self::assertSame('Comment on {{student_full_name}}', $alpha->getCell('C2')->getValue());
        self::assertSame('Skills of {{student_full_name}}', $alpha->getCell('D2')->getValue());
        self::assertSame('Adams', $alpha->getCell('A3')->getValue());
        self::assertSame('Ann', $alpha->getCell('B3')->getValue());
        self::assertSame('Brown', $alpha->getCell('A4')->getValue());
        self::assertSame('Bob', $alpha->getCell('B4')->getValue());
        self::assertNull($alpha->getCell('A5')->getValue(), 'Soft-deleted and non-course members are left out.');

        // Answers sit on the row of the member they are about (the legacy export was off by one row).
        self::assertSame('Self fine', $alpha->getCell('C3')->getValue());
        self::assertSame('Red, Blue', $alpha->getCell('D3')->getValue());
        self::assertSame("'=cmd()", $alpha->getCell('C4')->getValue());
        self::assertSame('Blue', $alpha->getCell('D4')->getValue());
        self::assertSame('About Ann', $alpha->getCell('E3')->getValue());
        self::assertSame('From Cy to Ann', $alpha->getCell('G3')->getValue());
        self::assertSame('From Cy to Bob', $alpha->getCell('G4')->getValue());

        $beta = $spreadsheet->getSheetByName('Class Beta');
        self::assertSame('Clark', $beta->getCell('A3')->getValue());
        self::assertSame('Cy', $beta->getCell('B3')->getValue());
        self::assertSame('Good', $beta->getCell('C3')->getValue());
        self::assertSame('Team One - Ann Adams', $beta->getCell('C1')->getValue());
    }

    public function testAnswersAreNeutralisedAgainstFormulaInjection(): void
    {
        $this->buildFixture('f');

        $spreadsheet = $this->download($this->teacher, [$this->surveyOne, $this->surveyTwo]);
        $cell = $spreadsheet->getSheetByName('Class Alpha')->getCell('C4');

        self::assertSame("'=cmd()", $cell->getValue());
        self::assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
    }

    public function testAnswerOfASingleSurveyIsEnoughAndHasNoEmptyBlocks(): void
    {
        $this->buildFixture('s');

        $spreadsheet = $this->download($this->teacher, [$this->surveyTwo]);
        $alpha = $spreadsheet->getSheetByName('Class Alpha');

        self::assertSame('Peer survey two - Cy Clark', $alpha->getCell('C1')->getValue());
        self::assertSame('From Cy to Ann', $alpha->getCell('C3')->getValue());
        self::assertNull($alpha->getCell('D1')->getValue());
    }

    public function testAnonymousSurveyDoesNotRevealWhoAnswered(): void
    {
        $this->buildFixture('n');
        $this->surveyOne->setAnonymous('1');
        $this->getEntityManager()->flush();

        $alpha = $this->download($this->teacher, [$this->surveyOne])->getSheetByName('Class Alpha');

        self::assertSame('Team One - Anonymous 1', $alpha->getCell('C1')->getValue());
        self::assertSame('Team One - Anonymous 2', $alpha->getCell('E1')->getValue());
        // The evaluated members are the class itself, not a respondent: their names stay.
        self::assertSame('Adams', $alpha->getCell('A3')->getValue());
    }

    public function testStudentIsDenied(): void
    {
        $this->buildFixture('d');

        $this->request($this->students['ann'], [$this->surveyOne]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTeacherOfAnotherCourseIsDenied(): void
    {
        $this->buildFixture('o');
        $other = $this->createUser('peer_other_teacher_o');
        $otherCourse = $this->createCourse('Peer other course o');
        $otherCourse->addUserAsTeacher($other);
        self::getContainer()->get(CourseRepository::class)->update($otherCourse);

        $this->request($other, [$this->surveyOne]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testSurveyOfAnotherCourseIsRejectedLikeAnUnknownOne(): void
    {
        $this->buildFixture('x');
        $otherCourse = $this->createCourse('Peer foreign course x');
        $foreign = $this->createSurvey($otherCourse, 'foreign_x', 'Foreign survey');

        $this->request($this->teacher, [$this->surveyOne, $foreign]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $foreignBody = $this->lastBody;

        $this->request($this->teacher, [$this->surveyOne], [987654321]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($foreignBody, $this->lastBody, 'A foreign id and an unknown id must be indistinguishable.');
    }

    public function testIdsAreRequiredAndCapped(): void
    {
        $this->buildFixture('c');

        $this->request($this->teacher, []);
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->request($this->teacher, [], range(1, 51));
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testSingleSurveyEndpointKeepsWorking(): void
    {
        $this->buildFixture('b');

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($this->teacher));
        $client->request('GET', '/api/survey/reporting/'.$this->surveyOne->getIid().'/export-by-class.xlsx?cid='.$this->course->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $file = tempnam(sys_get_temp_dir(), 'peer').'.xlsx';
        file_put_contents($file, $client->getKernelBrowser()->getInternalResponse()->getContent());
        $names = IOFactory::load($file)->getSheetNames();
        unlink($file);
        self::assertSame(['Class Alpha', 'Class Beta'], $names);
    }

    /**
     * @param array<int, CSurvey> $surveys
     */
    private function download(User $user, array $surveys): Spreadsheet
    {
        $this->request($user, $surveys);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $file = tempnam(sys_get_temp_dir(), 'peer').'.xlsx';
        file_put_contents($file, (string) $this->lastBody);
        $spreadsheet = IOFactory::load($file);
        unlink($file);

        return $spreadsheet;
    }

    /**
     * @param array<int, CSurvey> $surveys
     * @param array<int, int>     $extraIds
     */
    private function request(User $user, array $surveys, array $extraIds = []): void
    {
        $ids = array_merge(array_map(static fn (CSurvey $survey): int => (int) $survey->getIid(), $surveys), $extraIds);
        $query = 'cid='.$this->course->getId();
        foreach ($ids as $id) {
            $query .= '&ids[]='.$id;
        }

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $client->request('GET', '/api/survey/reporting/export-by-class.xlsx?'.$query);
        $this->lastBody = $client->getKernelBrowser()->getInternalResponse()->getContent();
    }

    private function buildFixture(string $suffix): void
    {
        $em = $this->getEntityManager();
        $this->course = $this->createCourse('Peer export course '.$suffix);
        $this->teacher = $this->createUser('peer_teacher_'.$suffix);
        $this->course->addUserAsTeacher($this->teacher);

        $people = [
            'ann' => ['Ann', 'Adams'],
            'bob' => ['Bob', 'Brown'],
            'cy' => ['Cy', 'Clark'],
            'dead' => ['Dee', 'Deleted'],
            'out' => ['Otto', 'Outsider'],
        ];
        foreach ($people as $key => [$first, $last]) {
            $user = $this->createUser('peer_'.$key.'_'.$suffix);
            $user->setFirstname($first)->setLastname($last);
            $this->students[$key] = $user;
            if ('out' !== $key) {
                $this->course->addUserAsStudent($user);
            }
        }
        $this->students['dead']->setActive(User::SOFT_DELETED);
        self::getContainer()->get(CourseRepository::class)->update($this->course);

        $this->createClass('Class Alpha', $this->course, ['ann', 'bob', 'dead', 'out']);
        $this->createClass('Class Beta', $this->course, ['cy']);

        $group = $this->createGroup('Team One', $this->course);
        $this->surveyOne = $this->createSurvey($this->course, 'peer_one_'.$suffix, 'Peer survey one');
        $this->surveyTwo = $this->createSurvey($this->course, 'peer_two_'.$suffix, 'Peer survey two');
        $this->linkGroup($this->surveyOne, $group);

        $members = ['ann' => 'Ann Adams', 'bob' => 'Bob Brown', 'cy' => 'Cy Clark'];
        $one = $this->createQuestions($this->surveyOne, $members, true);
        $two = $this->createQuestions($this->surveyTwo, $members, false);

        $this->invite($this->surveyOne, 'ann');
        $this->invite($this->surveyOne, 'bob');
        $this->invite($this->surveyTwo, 'cy');

        $this->answer($this->surveyOne, 'ann', $one['open']['ann'], 'Self fine');
        $this->answer($this->surveyOne, 'ann', $one['open']['bob'], '=cmd()');
        $this->answer($this->surveyOne, 'ann', $one['open']['cy'], 'Good');
        $this->answer($this->surveyOne, 'ann', $one['multi']['ann'], (string) $one['options']['ann'][0]);
        $this->answer($this->surveyOne, 'ann', $one['multi']['ann'], (string) $one['options']['ann'][1]);
        $this->answer($this->surveyOne, 'ann', $one['multi']['bob'], (string) $one['options']['bob'][1]);
        $this->answer($this->surveyOne, 'bob', $one['open']['ann'], 'About Ann');
        $this->answer($this->surveyTwo, 'cy', $two['open']['ann'], 'From Cy to Ann');
        $this->answer($this->surveyTwo, 'cy', $two['open']['bob'], 'From Cy to Bob');
        $em->flush();
    }

    /**
     * @param array<int, string> $memberKeys
     */
    private function createClass(string $title, Course $course, array $memberKeys): Usergroup
    {
        $em = $this->getEntityManager();
        $class = (new Usergroup())
            ->setTitle($title)
            ->setDescription('peer')
            ->setCreator($this->teacher)
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($class);
        $em->flush();
        $em->persist((new UsergroupRelCourse())->setUsergroup($class)->setCourse($course));
        foreach ($memberKeys as $key) {
            $em->persist(
                (new UsergroupRelUser())->setUsergroup($class)->setUser($this->students[$key])->setRelationType(1)
            );
        }
        $em->flush();

        return $class;
    }

    private function createSurvey(Course $course, string $code, string $title): CSurvey
    {
        $em = $this->getEntityManager();
        $survey = (new CSurvey())
            ->setCode($code)
            ->setTitle($title)
            ->setLang('en_US')
            ->setAvailFrom(new DateTime('-1 day'))
            ->setAvailTill(new DateTime('+1 day'))
            ->setSurveythanks('')
            ->setAnonymous('0')
            ->setVisibleResults(0)
            ->setIsShared('0')
            ->setTemplate('template')
            ->setSurveyType(0)
            ->setSurveyVersion('')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $em->persist($survey);
        $em->flush();

        return $survey;
    }

    private function linkGroup(CSurvey $survey, CGroup $group): void
    {
        $em = $this->getEntityManager();
        $field = (new ExtraField())
            ->setItemType(ExtraField::SURVEY_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVariable('group_id')
            ->setDisplayText('Group')
        ;
        $em->persist($field);
        $value = (new ExtraFieldValues())
            ->setField($field)
            ->setItemId((int) $survey->getIid())
            ->setFieldValue((string) $group->getIid())
        ;
        $em->persist($value);
        $em->flush();
    }

    /**
     * Two template questions (open, multiple response) and the question generated for each member from them.
     *
     * @param array<string, string> $members
     *
     * @return array{open: array<string, CSurveyQuestion>, multi: array<string, CSurveyQuestion>, options: array<string, array<int, int>>}
     */
    private function createQuestions(CSurvey $survey, array $members, bool $withMultiple): array
    {
        $em = $this->getEntityManager();
        $sort = 1;
        $result = ['open' => [], 'multi' => [], 'options' => []];

        $templates = [['open', 'Comment on {{student_full_name}}']];
        if ($withMultiple) {
            $templates[] = ['multipleresponse', 'Skills of {{student_full_name}}'];
        }
        foreach ($templates as [$type, $text]) {
            $em->persist($this->question($survey, $type, $text, $sort++));
            foreach ($members as $key => $fullName) {
                $question = $this->question($survey, $type, str_replace('{{student_full_name}}', $fullName, $text), $sort++);
                $question->setSurveyQuestionComment('generated');
                $em->persist($question);
                $em->flush();
                if ('open' === $type) {
                    $result['open'][$key] = $question;

                    continue;
                }
                $result['multi'][$key] = $question;
                foreach (['Red', 'Blue'] as $position => $label) {
                    $option = (new CSurveyQuestionOption())
                        ->setSurvey($survey)
                        ->setQuestion($question)
                        ->setOptionText('<b>'.$label.'</b>')
                        ->setSort($position + 1)
                        ->setValue(0)
                    ;
                    $em->persist($option);
                    $em->flush();
                    $result['options'][$key][] = (int) $option->getIid();
                }
            }
        }
        $em->flush();

        return $result;
    }

    private function question(CSurvey $survey, string $type, string $text, int $sort): CSurveyQuestion
    {
        return (new CSurveyQuestion())
            ->setSurvey($survey)
            ->setType($type)
            ->setSurveyQuestion($text)
            ->setSurveyQuestionComment('')
            ->setDisplay('vertical')
            ->setSort($sort)
            ->setSharedQuestionId(0)
            ->setMaxValue(0)
        ;
    }

    private function invite(CSurvey $survey, string $key): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CSurveyInvitation())
                ->setSurvey($survey)
                ->setCourse($this->course)
                ->setUser($this->students[$key])
                ->setInvitationCode('peer-'.$survey->getIid().'-'.$key)
                ->setAnswered(1)
        );
    }

    private function answer(CSurvey $survey, string $key, CSurveyQuestion $question, string $optionId): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CSurveyAnswer())
                ->setSurvey($survey)
                ->setQuestion($question)
                ->setUser((string) $this->students[$key]->getId())
                ->setOptionId($optionId)
                ->setValue(0)
        );
    }
}
