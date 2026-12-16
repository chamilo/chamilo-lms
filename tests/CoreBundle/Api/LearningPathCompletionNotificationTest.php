<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use stdClass;

final class LearningPathCompletionNotificationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testBaseCourseNotifiesItsTeacher(): void
    {
        [$course, $learner, $teacher] = $this->prepare('base', 100, 120);
        $this->send($course, $learner);
        $this->assertResponseStatusCodeSame(204);
        $this->assertReceivers($learner, [(int) $teacher->getId()]);
    }

    public function testSessionNotifiesOnlyItsCourseCoach(): void
    {
        [$course, $learner, , $session, $coach] = $this->prepare('session', 100, 120, true);
        $this->send($course, $learner, $session);
        $this->assertResponseStatusCodeSame(204);
        $this->assertReceivers($learner, [(int) $coach->getId()]);
    }

    public function testIncompleteLearningPathCannotSend(): void
    {
        [$course, $learner] = $this->prepare('progress', 50, 120);
        $this->send($course, $learner);
        $this->assertResponseStatusCodeSame(409);
        $this->assertReceivers($learner, []);
    }

    public function testMinimumTimeCannotBeBypassed(): void
    {
        [$course, $learner] = $this->prepare('time', 100, 30);
        $this->send($course, $learner);
        $this->assertResponseStatusCodeSame(409);
        $this->assertReceivers($learner, []);
    }

    public function testDisabledSettingCannotSend(): void
    {
        [$course, $learner] = $this->prepare('disabled', 100, 120);
        self::getContainer()->get(SettingsManager::class)->updateSetting('lp.lp_minimum_time', 'false');
        $this->send($course, $learner);
        $this->assertResponseStatusCodeSame(403);
        $this->assertReceivers($learner, []);
    }

    public function testNoRecipientsDoesNotReportSuccess(): void
    {
        [$course, $learner] = $this->prepare('no_teacher', 100, 120, false, false);
        $this->send($course, $learner);
        $this->assertResponseStatusCodeSame(422);
        $this->assertReceivers($learner, []);
    }

    public function testTeacherCannotSendAsLearner(): void
    {
        [$course, , $teacher] = $this->prepare('teacher', 100, 120);
        $this->send($course, $teacher);
        $this->assertResponseStatusCodeSame(403);
        $this->assertReceivers($teacher, []);
    }

    private function prepare(string $suffix, int $progress, int $seconds, bool $withSession = false, bool $withTeacher = true): array
    {
        $container = self::getContainer();
        $em = $this->getEntityManager();
        $container->get(SettingsManager::class)->updateSetting('lp.lp_minimum_time', 'true');
        $learner = $this->createUser('lpcn_learner_'.$suffix);
        $teacher = $this->createUser('lpcn_teacher_'.$suffix);
        $coach = $this->createUser('lpcn_coach_'.$suffix);
        $course = $this->createCourse('LPCN '.$suffix);
        $course->addUserAsStudent($learner);
        if ($withTeacher) {
            $course->addUserAsTeacher($teacher);
        }
        $container->get(CourseRepository::class)->update($course);
        if (!$withTeacher) {
            foreach ($course->getTeachersSubscriptions() as $subscription) {
                $course->removeSubscription($subscription);
                $em->remove($subscription);
            }
            $em->flush();
        }

        $session = null;
        if ($withSession) {
            $session = (new Session())
                ->setTitle('LPCN '.$suffix)
                ->addAccessUrl($this->getAccessUrl())
                ->addGeneralCoach($this->getAdmin())
                ->addCourse($course)
            ;
            $session->addUserInCourse(Session::COURSE_COACH, $coach, $course);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $container->get(SessionRepository::class)->update($session);
        }

        $type = $withSession ? ExtraField::SESSION_FIELD_TYPE : ExtraField::COURSE_FIELD_TYPE;
        $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => $type, 'variable' => 'new_tracking_system']);
        if (!$field instanceof ExtraField) {
            $field = (new ExtraField())
                ->setItemType($type)
                ->setVariable('new_tracking_system')
                ->setDisplayText('New tracking system')
                ->setValueType(ExtraField::FIELD_TYPE_CHECKBOX)
            ;
            $em->persist($field);
        }
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) ($session?->getId() ?? $course->getId()))->setFieldValue('1'));

        $lp = (new CLp())
            ->setTitle('LPCN lesson')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setAccumulateWorkTime(1)
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $root = $container->get(CLpItemRepository::class)->getRootItem((int) $lp->getIid());
        $item = (new CLpItem())->setLp($lp)->setParent($root)->setItemType('document')->setTitle('Page')->setPath('0')->setRef('0')->setDisplayOrder(1)->setPrerequisite('');
        $container->get(CLpItemRepository::class)->create($item);
        $view = (new CLpView())->setLp($lp)->setCourse($course)->setSession($session)->setUser($learner)->setViewCount(1)->setLastItem((int) $item->getIid())->setProgress($progress);
        $em->persist($view);
        $em->persist((new CLpItemView())->setItem($item)->setView($view)->setViewCount(1)->setStartTime(0)->setTotalTime($seconds)->setScore(0)->setStatus(100 === $progress ? 'completed' : 'incomplete'));
        $em->flush();

        return [$course, $learner, $teacher, $session, $coach];
    }

    private function send(Course $course, User $user, ?Session $session = null): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/learning_paths/completion-notification?cid='.$course->getId().'&sid='.($session?->getId() ?? 0).'&gid=0',
            ['json' => new stdClass()],
        );
    }

    private function assertReceivers(User $sender, array $expected): void
    {
        $em = $this->getEntityManager();
        $id = $sender->getId();
        $em->clear();
        $recipients = [];
        foreach ($em->getRepository(Message::class)->findBy(['sender' => $id]) as $message) {
            foreach ($message->getReceiversTo() as $relation) {
                $recipients[] = (int) $relation->getReceiver()->getId();
            }
        }
        sort($recipients);
        sort($expected);
        self::assertSame($expected, $recipients);
    }
}
