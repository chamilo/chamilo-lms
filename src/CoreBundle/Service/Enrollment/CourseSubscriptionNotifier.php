<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * E-mails and messages of the subscriptions to a course. Its settings say which ones are sent.
 */
final class CourseSubscriptionNotifier
{
    private const int TO_TEACHERS = 1;
    private const int TO_TUTORS = 2;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseSettingPolicyManager $courseSettingPolicyManager,
        private readonly MailHelper $mailHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
        private readonly MessageHelper $messageHelper,
    ) {}

    public function notify(User $user, Course $course): void
    {
        if (1 === $this->getCourseSetting($course, 'email_alert_student_on_manual_subscription')) {
            $this->notifyUser($user, $course);
        }

        $recipients = $this->getCourseSetting($course, 'email_alert_to_teacher_on_new_user_in_course');
        if (\in_array($recipients, [self::TO_TEACHERS, self::TO_TUTORS], true)) {
            $this->notifyTeachers($user, $course, self::TO_TUTORS === $recipients);
        }
    }

    private function notifyUser(User $user, Course $course): void
    {
        $this->messageHelper->send(new OutgoingMessage(
            (int) $user->getId(),
            $this->translator->trans('You have been enrolled in the course').' '.$course->getTitle(),
            \sprintf(
                $this->translator->trans('Hello %s, you have been enrolled in the course %s.'),
                $this->nameConventionHelper->getCompleteName($user, true),
                $course->getTitle()
            ),
            (int) $this->userHelper->getCurrentId(),
            isDirect: true
        ));
    }

    /**
     * Tells the teachers of the course, or the students that assist them, that it has a new user.
     */
    public function notifyTeachers(User $user, Course $course, bool $toTutors = false): void
    {
        $names = [
            $this->translator->trans('First name').': '.$user->getFirstname()."\n",
            $this->translator->trans('Last name').': '.$user->getLastname()."\n",
        ];
        if (!$this->nameConventionHelper->isFirstNameFirst()) {
            $names = array_reverse($names);
        }
        $details = $this->translator->trans('There is a new user in the course').': '.$course->getTitle()."\n"
            .$this->translator->trans('Username').': '.$user->getUsername()."\n"
            .implode('', $names)
            .$this->translator->trans('E-mail').': <a href="mailto:'.$user->getEmail().'">'.$user->getEmail()."</a>\n\n";

        $subscriptions = $this->entityManager->getRepository(CourseRelUser::class)->findBy(
            ['course' => $course] + ($toTutors ? ['tutor' => true] : ['status' => CourseRelUser::TEACHER])
        );
        foreach ($subscriptions as $subscription) {
            $teacher = $subscription->getUser();
            $this->mailHelper->send(
                $teacher->getFirstname().' '.$teacher->getLastname(),
                $teacher->getEmail(),
                $this->translator->trans('New user in the course').': '.$course->getTitle(),
                $this->translator->trans('Dear').': '.$this->nameConventionHelper->getCompleteName($teacher)."\n".$details,
                '',
                ''
            );
        }
    }

    private function getCourseSetting(Course $course, string $variable): int
    {
        $values = $this->entityManager->createQueryBuilder()
            ->select('s.value')
            ->from(CCourseSetting::class, 's')
            ->where('s.cId = :course')
            ->andWhere('s.variable = :variable')
            ->setParameter('course', $course->getId())
            ->setParameter('variable', $variable)
            ->orderBy('s.iid', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return (int) $this->courseSettingPolicyManager->effectiveValue($variable, $values[0] ?? null, -1);
    }
}
