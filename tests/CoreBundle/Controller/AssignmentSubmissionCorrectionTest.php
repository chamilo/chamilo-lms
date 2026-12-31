<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelCourse;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Chamilo\CourseBundle\Repository\CAssignmentCorrectionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * What a teacher did on main/work/view.php and does in the dialog of a submission: its correction, its score, which
 * work.block_assignment_score_edition may lock, and the message to the learner.
 */
final class AssignmentSubmissionCorrectionTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;
    private User $learner;
    private CAssignment $assignment;
    private CAssignment $submission;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->teacher = $this->createUser('ascteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('asclearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->course = $this->createCourse('ASC '.$suffix);
        $this->course->addUserAsTeacher($this->teacher)->addUserAsStudent($this->learner);
        $this->assignment = $this->work('Essay', 'folder', $this->teacher);
        $this->submission = $this->work('My essay', 'file', $this->learner, $this->assignment);
        $this->setLock('false');
    }

    public function testOnlyTheTeacherDeletesTheCorrection(): void
    {
        $this->correct();
        $url = $this->url($this->submission->getIid().'/correction');
        $stranger = $this->createUser('ascstranger'.bin2hex(random_bytes(4)), '', '', 'ROLE_TEACHER');
        foreach ([$this->learner, $stranger] as $user) {
            $this->client->loginUser($user);
            $this->assertSame(403, $this->send('DELETE', $url), $user->getUsername());
        }

        $this->client->loginUser($this->teacher);
        $this->assertSame(204, $this->send('DELETE', $url));
        $em = $this->getEntityManager();
        $em->clear();
        $submission = $em->find(CAssignment::class, $this->submission->getIid());
        $this->assertNotNull($submission);
        $this->assertNull($submission->getCorrection());
        $this->assertNull($submission->getCorrectionTitle());
        $this->assertSame(404, $this->send('DELETE', $url));
    }

    public function testTheSettingLocksAScoreAlreadyGivenExceptForAdministrators(): void
    {
        $this->setLock('true');
        $this->correct();
        $this->client->loginUser($this->teacher);
        $this->assertSame(201, $this->comment(['qualification' => '12']), 'a submission without a score');
        $this->assertSame(12.0, $this->score());

        $this->assertSame(403, $this->comment(['qualification' => '15', 'comment' => 'Better']));
        $this->assertSame(403, $this->send('DELETE', $this->url($this->submission->getIid().'/correction')));
        $this->client->request('PATCH', '/api/c_assignments/'.$this->submission->getIid().'?cid='.$this->course->getId(), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/merge-patch+json'], content: '{"qualification": 15}');
        self::assertResponseStatusCodeSame(403);
        $this->getEntityManager()->clear();
        $this->assertSame(201, $this->comment(['qualification' => '12', 'comment' => 'Only a comment']));
        $this->assertSame(12.0, $this->score());

        $this->client->loginUser($this->getAdmin());
        $this->assertSame(201, $this->comment(['qualification' => '15']));
        $this->assertSame(15.0, $this->score());

        $this->setLock('false');
        $this->client->loginUser($this->teacher);
        $this->assertSame(201, $this->comment(['qualification' => '9']));
        $this->assertSame(9.0, $this->score());
    }

    public function testTheMessageToTheLearnerHasTheCommentAndOpensTheSubmission(): void
    {
        $this->client->loginUser($this->teacher);
        $this->assertSame(201, $this->comment(['comment' => 'Well done', 'sendMail' => '1']));

        $messages = $this->getEntityManager()->getRepository(Message::class)->findBy(['title' => "There's a new feedback in work: Essay", 'sender' => $this->teacher]);
        $this->assertCount(1, $messages);
        $content = html_entity_decode($messages[0]->getContent());
        $this->assertStringContainsString('Well done', $content);
        $this->assertStringContainsString(
            '/resources/assignment/'.$this->course->getResourceNode()->getId().'/submission/'.$this->assignment->getIid().'?cid='.$this->course->getId().'&sid=0&gid=0&submission='.$this->submission->getIid(),
            $content
        );

        // The link gives the learner the submission with its assignment.
        $this->client->loginUser($this->learner);
        $this->client->request('GET', '/api/c_assignments/'.$this->submission->getIid().'?cid='.$this->course->getId(), server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($this->assignment->getIid(), $data['publicationParent']['iid']);
    }

    public function testTheSkillsOfTheCourseAreLinkedToTheAssignmentAndGivenToTheLearner(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('skill.allow_skill_rel_items', 'true');
        $em = $this->getEntityManager();
        $skills = [];
        foreach (['Write', 'Read', 'Of another course'] as $title) {
            $skills[] = $skill = (new Skill())->setTitle($title)->setShortCode('asc')->setDescription('')->setIcon('')->setAccessUrlId(1)->setStatus(Skill::STATUS_ENABLED);
            $em->persist($skill);
            if ('Of another course' !== $title) {
                $em->persist((new SkillRelCourse())->setSkill($skill)->setCourse($this->course));
            }
        }
        $em->flush();
        [$write, $read, $foreign] = array_map(static fn (Skill $skill): int => (int) $skill->getId(), $skills);

        $this->client->loginUser($this->teacher);
        $options = $this->get('/assignments/skill-options?assignment='.$this->assignment->getIid().'&cid='.$this->course->getId());
        $this->assertSame([$read, $write], array_column($options['options'], 'value'));
        $this->assertSame([], $options['selected']);

        $this->assertSame(200, $this->saveSkills([$write, $read]));
        $this->assertGreaterThanOrEqual(400, $this->saveSkills([$write, $foreign]));
        $optionsUrl = $this->url($this->submission->getIid().'/correction-options');
        $this->assertSame(
            [['id' => $write, 'title' => 'Write', 'acquired' => false], ['id' => $read, 'title' => 'Read', 'acquired' => false]],
            $this->get($optionsUrl)['skills']
        );

        $skillUrl = $this->url($this->submission->getIid().'/skills/'.$write);
        $this->assertSame(200, $this->put($skillUrl, true));
        $this->assertSame(200, $this->put($skillUrl, true), 'giving it twice changes nothing');
        $this->assertSame(404, $this->put($this->url($this->submission->getIid().'/skills/'.$foreign), true));
        $this->assertSame(200, $this->saveSkills([$write]));
        $this->assertSame([['id' => $write, 'title' => 'Write', 'acquired' => true]], $this->get($optionsUrl)['skills'], 'the learner keeps the skill that stays');
        $this->assertSame(200, $this->put($skillUrl, false));
        $this->assertFalse($this->get($optionsUrl)['skills'][0]['acquired']);

        $this->client->loginUser($this->learner);
        $this->assertSame(403, $this->put($skillUrl, true));
        $this->assertSame(403, $this->send('GET', $optionsUrl));
        $this->assertSame(403, $this->send('GET', '/assignments/skill-options?cid='.$this->course->getId()));

        $settings->updateSetting('skill.allow_skill_rel_items', 'false');
        $this->client->loginUser($this->teacher);
        $this->assertSame([], $this->get($optionsUrl)['skills']);
        $this->assertSame(403, $this->put($skillUrl, true));
    }

    public function testTheScoresOfTheScoreModelAreOfTheMaximumOfTheAssignment(): void
    {
        $this->client->loginUser($this->teacher);
        $url = $this->url($this->submission->getIid().'/correction-options');
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('exercise.score_grade_model', '');
        $this->assertSame([], $this->get($url)['scoreOptions']);

        $settings->updateSetting('exercise.score_grade_model', json_encode(['models' => [['id' => 1, 'variable' => 'Model', 'score_list' => [
            ['variable' => 'Bad', 'css_class' => 'btn-danger', 'min' => 0, 'max' => 50, 'score_to_qualify' => 25],
            ['variable' => 'Good', 'css_class' => 'btn-success', 'min' => 51, 'max' => 100, 'score_to_qualify' => 100],
        ]]]], JSON_THROW_ON_ERROR));
        $this->assertSame([['label' => 'Bad', 'value' => 5], ['label' => 'Good', 'value' => 20]], $this->get($url)['scoreOptions']);
    }

    private function work(string $title, string $filetype, User $user, ?CAssignment $parent = null): CAssignment
    {
        $work = (new CAssignment())
            ->setTitle($title)
            ->setParent($parent ?? $this->course)
            ->setFiletype($filetype)
            ->setQualification(null === $parent ? 20.0 : 0.0)
            ->setCreator($user)
            ->setUser($user)
            ->setActive(1)
            ->setAccepted(true)
            ->setSentDate(new DateTime())
            ->addCourseLink($this->course)
        ;
        if (null !== $parent) {
            $work->setPublicationParent($parent);
        }
        $em = $this->getEntityManager();
        $em->persist($work);
        $em->flush();

        return $work;
    }

    private function correct(): void
    {
        $repository = self::getContainer()->get(CAssignmentCorrectionRepository::class);
        $correction = (new CAssignmentCorrection())->setTitle('corrected.txt')->setParent($this->submission)->setCreator($this->teacher);
        $repository->create($correction);
        $repository->addFileFromString($correction, 'corrected.txt', 'text/plain', 'ok', true);
        $this->submission->setExtensions('corrected.txt');
        $this->getEntityManager()->flush();
        $this->getEntityManager()->refresh($this->submission->getResourceNode());
    }

    /**
     * @param int[] $skillIds
     */
    private function saveSkills(array $skillIds): int
    {
        $this->client->request('PATCH', '/api/c_assignments/'.$this->assignment->getIid().'?cid='.$this->course->getId(), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/merge-patch+json'], content: json_encode(['skillIds' => $skillIds], JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    private function put(string $url, bool $acquired): int
    {
        $this->client->request('PUT', $url, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['acquired' => $acquired], JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $url): array
    {
        $this->assertSame(200, $this->send('GET', $url), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $fields
     */
    private function comment(array $fields): int
    {
        return $this->send('POST', '/api/c_assignment_comments/upload?cid='.$this->course->getId(), $fields + [
            'submissionId' => (string) $this->submission->getIid(),
            'parentResourceNodeId' => (string) $this->course->getResourceNode()->getId(),
            'filetype' => 'file',
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function send(string $method, string $url, array $fields = []): int
    {
        $this->client->request($method, $url, $fields, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);

        return $this->client->getResponse()->getStatusCode();
    }

    private function url(string $page): string
    {
        return '/assignments/submissions/'.$page.'?cid='.$this->course->getId();
    }

    private function score(): float
    {
        return (float) $this->getEntityManager()->getConnection()->fetchOne('SELECT qualification FROM c_assignment WHERE iid = ?', [$this->submission->getIid()]);
    }

    private function setLock(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('work.block_assignment_score_edition', $value);
    }
}
