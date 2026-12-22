<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Component\LegacyCliBootstrapper;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\State\CourseSettings\CourseSettingsPluginStore;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationRelUser;
use Chamilo\PluginBundle\Slack\SlackLinks;
use Chamilo\PluginBundle\Slack\SlackMessageBuilder;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Psr\Log\LoggerInterface;
use SlackPlugin;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use const FILTER_VALIDATE_INT;

/**
 * Slack plugin reminders, meant to run once a day from cron.
 *
 * Each reminder covers a one-day window (deadlines N days ahead, last course access N days ago), so a
 * daily run sends each reminder once without keeping any state.
 */
#[AsCommand(
    name: 'slack:send-reminders',
    description: 'Send the Slack plugin reminders: assignment deadlines and unfinished courses.',
)]
class SlackSendRemindersCommand extends Command
{
    // Stay under the users.lookupByEmail Tier 3 limit (50+ calls per minute).
    private const DIRECT_MESSAGE_DELAY_MICROSECONDS = 1_250_000;

    /**
     * Closed and hidden courses are not visible to learners, so they are not reminded.
     *
     * @var list<int>
     */
    private const array LEARNER_COURSE_VISIBILITIES = [
        Course::REGISTERED,
        Course::OPEN_PLATFORM,
        Course::OPEN_WORLD,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
        private readonly CourseSettingsPluginStore $courseSettings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the reminders without sending them.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of direct messages in this run.', '200')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The plugin reads its enabled state and settings through the legacy static Container, which
        // is not set in CLI. See LegacyCliBootstrapper.
        LegacyCliBootstrapper::bootstrap($this->kernel, $this->entityManager);

        $plugin = SlackPlugin::create();
        if (!$plugin->isEnabled()) {
            $output->writeln('<comment>The Slack plugin is not enabled on this access URL.</comment>');

            return Command::SUCCESS;
        }

        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if (false === $limit || $limit < 0) {
            $output->writeln('<error>--limit must be a positive integer.</error>');

            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $urlId = (int) $this->accessUrlHelper->getCurrent()?->getId();

        $deadlines = 0;
        if ($plugin->isTrue(SlackPlugin::SETTING_REMIND_DEADLINES) && $plugin->canPostToAnyChannel()) {
            $deadlines = $this->sendDeadlineReminders($plugin, $now, $urlId, $dryRun, $output);
        }

        $unfinished = 0;
        if ($plugin->isTrue(SlackPlugin::SETTING_REMIND_UNFINISHED_COURSES) && $plugin->canSendDirectMessages()) {
            $unfinished = $this->sendUnfinishedCourseReminders($plugin, $now, $urlId, $limit, $dryRun, $output);
        }

        $output->writeln(\sprintf(
            '<info>Slack reminders %s. Deadline reminders: %d. Unfinished course reminders: %d.</info>',
            $dryRun ? 'dry run completed' : 'sent',
            $deadlines,
            $unfinished
        ));

        return Command::SUCCESS;
    }

    private function sendDeadlineReminders(SlackPlugin $plugin, DateTimeImmutable $now, int $urlId, bool $dryRun, OutputInterface $output): int
    {
        $days = $plugin->getDays(SlackPlugin::SETTING_DEADLINE_DAYS, SlackPlugin::DEFAULT_DEADLINE_DAYS);
        $from = $now->modify('+'.$days.' days');
        $rows = $this->deadlineReminderRows($from, $from->modify('+1 day'), $urlId);

        $client = $plugin->createClient($this->httpClient, $this->logger);
        $sent = 0;
        foreach ($rows as $row) {
            $course = $this->entityManager->find(Course::class, $row['courseId']);
            if (!$course instanceof Course) {
                continue;
            }
            // A course's own channel takes the place of the platform one.
            $channel = trim((string) $this->courseSettings->get($course, SlackPlugin::COURSE_SETTING_CHANNEL));
            if (!$plugin->canPostToChannel($channel)) {
                continue;
            }
            $session = $row['sessionId'] > 0 ? $this->entityManager->find(Session::class, $row['sessionId']) : null;

            $output->writeln(\sprintf('Deadline: assignment #%d in course #%d', $row['iid'], (int) $course->getId()), OutputInterface::VERBOSITY_VERBOSE);
            if ($dryRun) {
                $sent++;

                continue;
            }

            $message = SlackMessageBuilder::build(
                \sprintf($plugin->get_lang('DeadlineReminder'), $this->courseLabel($course, $session)),
                $row['title'],
                SlackLinks::assignment($row['iid'], $course, $session),
                $plugin->get_lang('Open'),
                '',
                \sprintf($plugin->get_lang('DueOn'), $plugin->formatDate($row['deadline'])),
            );
            if ($client->postToChannel($message, $channel)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Direct course subscriptions and session-course subscriptions are separate contexts, and a
     * learner in both receives one reminder for each. --limit counts both.
     */
    private function sendUnfinishedCourseReminders(SlackPlugin $plugin, DateTimeImmutable $now, int $urlId, int $limit, bool $dryRun, OutputInterface $output): int
    {
        $days = $plugin->getDays(SlackPlugin::SETTING_INACTIVITY_DAYS, SlackPlugin::DEFAULT_INACTIVITY_DAYS);
        $to = $now->modify('-'.$days.' days');
        $from = $to->modify('-1 day');
        $rows = array_merge(
            $this->unfinishedDirectCourseRows($urlId, $from, $to),
            $this->unfinishedSessionCourseRows($urlId, $from, $to, $now),
        );

        $client = $plugin->createClient($this->httpClient, $this->logger);
        $sent = 0;
        foreach ($rows as $row) {
            if ($sent >= $limit) {
                $output->writeln(\sprintf('<comment>Stopped at the limit of %d direct messages.</comment>', $limit));

                break;
            }

            $user = $this->entityManager->find(User::class, $row['userId']);
            $course = $this->entityManager->find(Course::class, $row['courseId']);
            if (!$user instanceof User || !$course instanceof Course) {
                continue;
            }
            $session = null;
            if ($row['sessionId'] > 0) {
                $session = $this->entityManager->find(Session::class, $row['sessionId']);
                if (!$session instanceof Session) {
                    continue;
                }
            }

            $output->writeln(\sprintf(
                'Unfinished: user #%d in course #%d%s',
                (int) $user->getId(),
                (int) $course->getId(),
                $session instanceof Session ? ' session #'.(int) $session->getId() : ''
            ), OutputInterface::VERBOSITY_VERBOSE);
            if ($dryRun) {
                $sent++;

                continue;
            }

            $message = SlackMessageBuilder::build(
                \sprintf($plugin->get_lang('UnfinishedCourseReminder'), $this->courseLabel($course, $session)),
                $course->getTitle(),
                SlackLinks::course($course, $session),
                $plugin->get_lang('OpenCourse'),
                \sprintf($plugin->get_lang('UnfinishedCourseDetails'), (string) (int) round($row['progress'])),
            );
            if ($client->postToUserByEmail($user->getEmail(), $message)) {
                $sent++;
            }
            usleep(self::DIRECT_MESSAGE_DELAY_MICROSECONDS);
        }

        return $sent;
    }

    /**
     * Assignments published to the whole course whose deadline falls in [$from, $to).
     *
     * @return list<array{iid: int, title: string, courseId: int, sessionId: int, deadline: DateTimeInterface}>
     */
    private function deadlineReminderRows(DateTimeImmutable $from, DateTimeImmutable $to, int $urlId): array
    {
        $qb = $this->entityManager->createQueryBuilder();
        $assignedToUsers = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(CStudentPublicationRelUser::class, 'relUser')
            ->where('relUser.publication = publication')
            ->getDQL()
        ;

        $qb->select('publication.iid AS iid')
            ->addSelect('publication.title AS title')
            ->addSelect('course.id AS courseId')
            ->addSelect('IDENTITY(link.session) AS sessionId')
            ->addSelect('assignment.expiresOn AS expiresOn')
            ->addSelect('assignment.endsOn AS endsOn')
            ->addSelect('COALESCE(assignment.expiresOn, assignment.endsOn) AS HIDDEN deadlineSort')
            ->from(CStudentPublication::class, 'publication')
            ->innerJoin('publication.assignment', 'assignment')
            ->innerJoin('publication.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'link')
            ->innerJoin('link.course', 'course')
            ->innerJoin('course.urls', 'courseUrl')
            ->andWhere('publication.filetype = :folder')
            ->andWhere('publication.publicationParent IS NULL')
            ->andWhere('publication.groupCategoryWorkId = 0')
            ->andWhere('link.visibility = :published')
            ->andWhere('link.deletedAt IS NULL')
            ->andWhere('link.group IS NULL')
            ->andWhere('link.user IS NULL')
            ->andWhere('link.userGroup IS NULL')
            ->andWhere('course.deletedAt IS NULL')
            ->andWhere($qb->expr()->in('course.visibility', ':visibilities'))
            ->andWhere('IDENTITY(courseUrl.url) = :urlId')
            ->andWhere($qb->expr()->not($qb->expr()->exists($assignedToUsers)))
            ->andWhere('COALESCE(assignment.expiresOn, assignment.endsOn) >= :from')
            ->andWhere('COALESCE(assignment.expiresOn, assignment.endsOn) < :to')
            ->orderBy('deadlineSort', 'ASC')
            ->addOrderBy('publication.iid', 'ASC')
            ->setParameter('folder', 'folder')
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('visibilities', self::LEARNER_COURSE_VISIBILITIES)
            ->setParameter('urlId', $urlId)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('to', $to, Types::DATETIME_IMMUTABLE)
        ;

        $rows = [];
        foreach ($qb->getQuery()->getScalarResult() as $row) {
            // Scalar hydration does not apply the column type, so convert with the platform type.
            $deadline = $this->utcFromDatabase($row['expiresOn'] ?? null)
                ?? $this->utcFromDatabase($row['endsOn'] ?? null);
            if (null === $deadline) {
                continue;
            }
            $rows[] = [
                'iid' => (int) $row['iid'],
                'title' => (string) $row['title'],
                'courseId' => (int) $row['courseId'],
                'sessionId' => (int) ($row['sessionId'] ?? 0),
                'deadline' => $deadline,
            ];
        }

        return $rows;
    }

    /**
     * Learners subscribed to the course itself. Progress is the average of the course's published
     * learning paths (a missing view counts as 0). Last activity is the last course access, or the
     * subscription date when the learner never came.
     *
     * @return list<array{userId: int, courseId: int, sessionId: int, progress: float}>
     */
    private function unfinishedDirectCourseRows(int $urlId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('learner.id AS userId')
            ->addSelect('course.id AS courseId')
            ->addSelect('subscription.subscriptionDate AS subscribedAt')
            ->addSelect('AVG(COALESCE(view.progress, 0)) AS progress')
            ->from(CourseRelUser::class, 'subscription')
            ->innerJoin('subscription.user', 'learner')
            ->innerJoin('subscription.course', 'course')
            ->innerJoin('course.urls', 'courseUrl')
            ->innerJoin(ResourceLink::class, 'link', Join::ON, $this->publishedLpLinkCondition('link.session IS NULL'))
            ->innerJoin(CLp::class, 'lp', Join::ON, 'lp.resourceNode = link.resourceNode')
            ->leftJoin(
                CLpView::class,
                'view',
                Join::ON,
                'view.lp = lp AND view.user = learner AND view.course = course AND view.session IS NULL'
            )
            ->andWhere('learner.active = :active')
            ->andWhere('course.deletedAt IS NULL')
            ->andWhere($qb->expr()->in('course.visibility', ':visibilities'))
            ->andWhere('IDENTITY(courseUrl.url) = :urlId')
            ->andWhere('subscription.status = :student')
            // Plain subscription. HR-manager links use another relation type and are not learners here.
            ->andWhere('subscription.relationType = 0')
            ->groupBy('learner.id')
            ->addGroupBy('course.id')
            ->addGroupBy('subscription.subscriptionDate')
            ->having('AVG(COALESCE(view.progress, 0)) < 100')
            ->orderBy('course.id', 'ASC')
            ->addOrderBy('learner.id', 'ASC')
            ->setParameter('active', User::ACTIVE)
            ->setParameter('visibilities', self::LEARNER_COURSE_VISIBILITIES)
            ->setParameter('urlId', $urlId)
            ->setParameter('student', CourseRelUser::STUDENT)
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
        ;

        return $this->rowsActiveInWindow($qb->getQuery()->getScalarResult(), false, $from, $to);
    }

    /**
     * Learners following a course inside a session that is running now. The session sees base-course
     * learning paths and its own. Progress is read from the view stored for that session. Last
     * activity is the last access in that session, then the course subscription date, then the
     * session access start.
     *
     * @return list<array{userId: int, courseId: int, sessionId: int, progress: float}>
     */
    private function unfinishedSessionCourseRows(
        int $urlId,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        DateTimeImmutable $now,
    ): array {
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('learner.id AS userId')
            ->addSelect('course.id AS courseId')
            ->addSelect('session.id AS sessionId')
            ->addSelect('subscription.subscriptionDate AS subscribedAt')
            ->addSelect('session.accessStartDate AS accessStart')
            ->addSelect('AVG(COALESCE(view.progress, 0)) AS progress')
            ->from(SessionRelCourseRelUser::class, 'subscription')
            ->innerJoin('subscription.user', 'learner')
            ->innerJoin('subscription.course', 'course')
            ->innerJoin('subscription.session', 'session')
            ->innerJoin('course.urls', 'courseUrl')
            ->innerJoin(
                ResourceLink::class,
                'link',
                Join::ON,
                $this->publishedLpLinkCondition('link.session IS NULL OR link.session = subscription.session')
            )
            ->innerJoin(CLp::class, 'lp', Join::ON, 'lp.resourceNode = link.resourceNode')
            ->leftJoin(
                CLpView::class,
                'view',
                Join::ON,
                'view.lp = lp AND view.user = learner AND view.course = course AND view.session = subscription.session'
            )
            ->andWhere('learner.active = :active')
            ->andWhere('course.deletedAt IS NULL')
            ->andWhere($qb->expr()->in('course.visibility', ':visibilities'))
            ->andWhere('IDENTITY(courseUrl.url) = :urlId')
            ->andWhere('subscription.status = :student')
            // Session::isCurrentlyAccessible(): a missing access date is not a limit.
            ->andWhere('(session.accessStartDate IS NULL OR session.accessStartDate <= :now)')
            ->andWhere('(session.accessEndDate IS NULL OR session.accessEndDate >= :now)')
            ->groupBy('learner.id')
            ->addGroupBy('course.id')
            ->addGroupBy('session.id')
            ->addGroupBy('subscription.subscriptionDate')
            ->addGroupBy('session.accessStartDate')
            ->having('AVG(COALESCE(view.progress, 0)) < 100')
            ->orderBy('session.id', 'ASC')
            ->addOrderBy('course.id', 'ASC')
            ->addOrderBy('learner.id', 'ASC')
            ->setParameter('active', User::ACTIVE)
            ->setParameter('visibilities', self::LEARNER_COURSE_VISIBILITIES)
            ->setParameter('urlId', $urlId)
            ->setParameter('student', Session::STUDENT)
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
        ;

        return $this->rowsActiveInWindow($qb->getQuery()->getScalarResult(), true, $from, $to);
    }

    /**
     * Published learning paths of the course already in scope: not deleted, and not limited to a
     * group, a class, or one learner. $sessionCondition chooses the base course, the session, or both.
     */
    private function publishedLpLinkCondition(string $sessionCondition): string
    {
        return 'link.course = course'
            .' AND ('.$sessionCondition.')'
            .' AND link.group IS NULL'
            .' AND link.user IS NULL'
            .' AND link.userGroup IS NULL'
            .' AND link.visibility = :published'
            .' AND link.deletedAt IS NULL';
    }

    /**
     * The one-day window is applied here. Last activity is the latest course access, then the
     * subscription date. A session with no subscription date uses the session access start.
     * A direct subscription counts access in any session, as before.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{userId: int, courseId: int, sessionId: int, progress: float}>
     */
    private function rowsActiveInWindow(array $rows, bool $inSession, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ([] === $rows) {
            return [];
        }

        $userIds = [];
        foreach ($rows as $row) {
            $userIds[(int) $row['userId']] = (int) $row['userId'];
        }
        $access = $this->latestCourseAccess(array_values($userIds), $inSession);
        $kept = [];
        foreach ($rows as $row) {
            $userId = (int) $row['userId'];
            $courseId = (int) $row['courseId'];
            $sessionId = $inSession ? (int) ($row['sessionId'] ?? 0) : 0;
            $key = $userId.':'.$courseId.($inSession ? ':'.$sessionId : '');
            $activity = $access[$key]
                ?? $this->utcFromDatabase($row['subscribedAt'] ?? null, Types::DATETIME_IMMUTABLE)
                ?? ($inSession ? $this->utcFromDatabase($row['accessStart'] ?? null) : null);
            if (null === $activity || $activity < $from || $activity >= $to) {
                continue;
            }
            $kept[] = [
                'userId' => $userId,
                'courseId' => $courseId,
                'sessionId' => $sessionId,
                'progress' => (float) ($row['progress'] ?? 0),
            ];
        }

        return $kept;
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<string, mixed>
     */
    private function latestCourseAccess(array $userIds, bool $bySession): array
    {
        if ([] === $userIds) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('IDENTITY(track.user) AS userId')
            ->addSelect('track.cId AS courseId')
            ->addSelect('MAX(track.loginCourseDate) AS lastAccess')
            ->from(TrackECourseAccess::class, 'track')
            ->andWhere($qb->expr()->in('IDENTITY(track.user)', ':users'))
            ->groupBy('track.user')
            ->addGroupBy('track.cId')
            ->setParameter('users', $userIds)
        ;
        if ($bySession) {
            $qb->addSelect('track.sessionId AS sessionId')
                ->addGroupBy('track.sessionId')
            ;
        }

        $access = [];
        foreach ($qb->getQuery()->getScalarResult() as $row) {
            $key = $row['userId'].':'.$row['courseId'];
            if ($bySession) {
                $key .= ':'.$row['sessionId'];
            }
            $access[$key] = $this->utcFromDatabase($row['lastAccess']);
        }

        return $access;
    }

    /**
     * getScalarResult() leaves datetimes as driver strings, including mapped columns and MAX().
     * Convert with the platform type, then keep the clock in UTC, which is how the parameters are bound.
     */
    private function utcFromDatabase(mixed $value, string $type = Types::DATETIME_MUTABLE): ?DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!$value instanceof DateTimeInterface) {
            $platform = $this->entityManager->getConnection()->getDatabasePlatform();
            $value = Type::getType($type)->convertToPHPValue($value, $platform);
        }
        if (!$value instanceof DateTimeInterface) {
            return null;
        }

        return new DateTimeImmutable($value->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
    }

    private function courseLabel(Course $course, ?Session $session): string
    {
        return null === $session ? $course->getTitle() : $course->getTitle().' ('.$session->getTitle().')';
    }
}
