<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SurveyManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SurveyManager::getInvitationRowByCode(): survey/meeting.php finds the invitation of the current course by its code
 * and then reads its survey, user and code.
 */
final class W22SurveyInvitationByCodeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/survey/meeting.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
    }

    private function survey(): int
    {
        $this->conn->insert('c_survey', [
            'code' => 'w22inv_'.(++$this->seq).uniqid(),
            'title' => 'w22 survey',
            'lang' => 'english',
            'avail_from' => '2026-01-01 00:00:00',
            'avail_till' => '2026-12-31 00:00:00',
            'is_shared' => '0',
            'template' => 'template',
            'creation_date' => '2026-01-01 00:00:00',
            'invited' => 0,
            'answered' => 0,
            'invite_mail' => '',
            'reminder_mail' => '',
            'mail_subject' => '',
            'anonymous' => '0',
            'shuffle' => 0,
            'one_question_per_page' => 0,
            'survey_version' => '',
            'survey_type' => 0,
            'show_form_profile' => 0,
            'form_fields' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function invitation(int $courseId, int $surveyId, string $code, ?int $userId = null): int
    {
        $this->conn->insert('c_survey_invitation', [
            'c_id' => $courseId,
            'survey_id' => $surveyId,
            'user_id' => $userId,
            'invitation_code' => $code,
            'answered' => 0,
            'invitation_date' => '2026-01-01 00:00:00',
            'c_lp_item_id' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testTheInvitationOfTheCourseIsFoundByItsCode(): void
    {
        $course = (int) $this->createCourse('w22inv-c1')->getId();
        $other = (int) $this->createCourse('w22inv-c2')->getId();
        $user = (int) $this->createUser('w22inv-user')->getId();
        $survey = $this->survey();
        $this->invitation($course, $survey, 'w22-code-A', $user);
        $this->invitation($other, $survey, 'w22-code-B');

        $row = SurveyManager::getInvitationRowByCode($course, 'w22-code-A');

        $this->assertSame($survey, (int) $row['survey_id']);
        $this->assertSame($user, (int) $row['user_id']);
        $this->assertSame('w22-code-A', $row['invitation_code']);
        // The comparison follows the collation of the column (case-insensitive on the default MySQL one).
        $this->assertSame($survey, (int) SurveyManager::getInvitationRowByCode($course, 'W22-CODE-A')['survey_id']);
    }

    public function testAnotherCourseAnUnknownCodeAndAnEmptyCodeFindNothing(): void
    {
        $course = (int) $this->createCourse('w22inv-c3')->getId();
        $other = (int) $this->createCourse('w22inv-c4')->getId();
        $survey = $this->survey();
        $this->invitation($other, $survey, 'w22-code-C');

        $this->assertNull(SurveyManager::getInvitationRowByCode($course, 'w22-code-C'));
        $this->assertNull(SurveyManager::getInvitationRowByCode($course, 'w22-code-unknown'));
        $this->assertNull(SurveyManager::getInvitationRowByCode($course, ''));
        $this->assertNull(SurveyManager::getInvitationRowByCode($course, '0'));
        // A code is compared as a whole: % and _ are not wildcards.
        $this->assertNull(SurveyManager::getInvitationRowByCode($other, 'w22-code-%'));
        $this->assertNull(SurveyManager::getInvitationRowByCode($other, 'w22-code_C'));
    }

    public function testQuotesInTheCodeDoNotBreakTheQuery(): void
    {
        $course = (int) $this->createCourse('w22inv-c5')->getId();
        $survey = $this->survey();
        $this->invitation($course, $survey, "w22-it's");

        $this->assertNull(SurveyManager::getInvitationRowByCode($course, "x' OR '1'='1"));
        $this->assertSame("w22-it's", SurveyManager::getInvitationRowByCode($course, "w22-it's")['invitation_code']);
    }

    public function testAnAnonymousInvitationHasNoUser(): void
    {
        $course = (int) $this->createCourse('w22inv-c6')->getId();
        $this->invitation($course, $this->survey(), 'w22-anon');

        $this->assertNull(SurveyManager::getInvitationRowByCode($course, 'w22-anon')['user_id']);
    }
}
