<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseCreatedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Helpers\CourseCodeHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookRootCategoryFactory;
use Chamilo\CoreBundle\Service\Gradebook\GradeModelApplier;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/** Only accepts the server-side allowlist and relations authorized by CourseAddController. */
final readonly class AdministrativeCourseCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private CourseRepository $courses,
        private LanguageRepository $languages,
        private CourseHelper $helper,
        private SettingsManager $settings,
        private EventDispatcherInterface $events,
        private TranslatorInterface $translator,
        private GradebookRootCategoryFactory $gradebooks,
        private GradeModelApplier $models,
        private LoggerInterface $logger,
    ) {}

    public function resolveCode(string $requested, string $title): string
    {
        $code = $requested;
        if ('' === $code) {
            $code = CourseCodeHelper::normalize(mb_substr($title, 0, CourseHelper::MAX_COURSE_LENGTH_CODE));
        }
        if ('' === $code || '0' === $code) {
            throw new InvalidArgumentException('Invalid format');
        }
        if ($this->courses->courseCodeExists($code)) {
            throw new InvalidArgumentException('' === $requested ? 'This course title already exists, please choose another title.' : 'This course code already exists, please choose another code.');
        }

        return $code;
    }

    /**
     * @param array<string, mixed> $data
     * @param User|null            $tutor     teacher in charge of the course; null for the actor
     * @param bool                 $withTutor false to create the course only with the teachers of the data
     */
    public function register(
        User $actor,
        AccessUrl $url,
        array $data,
        ?Room $room,
        ?User $tutor = null,
        bool $withTutor = true
    ): Course {
        $language = $this->languages->findByIsoCode($data['course_language']);
        if (null === $language) {
            throw new LogicException('The selected course language is no longer available.');
        }

        $course = (new Course())
            ->setTitle(str_replace('&amp;', '&', $data['title']))
            ->setCode($data['code'])
            ->setVisualCode($data['code'])
            ->setCourseLanguageEntity($language)
            ->setDescription($this->translator->trans('Course Description'))
            ->setVisibility($data['visibility'])
            ->setShowScore(1)
            ->setDiskQuota($data['disk_quota'] ?: max(0, (int) $this->settings->getSetting('default_document_quotum', true)))
            ->setExpirationDate((new DateTime('now', new DateTimeZone('UTC')))->modify('+365 days'))
            ->setDepartmentName($data['department_name'])
            ->setDepartmentUrl($data['department_url'])
            ->setSubscribe(1 === $data['subscribe'])
            ->setUnsubscribe(1 === $data['unsubscribe'])
            ->setSticky(1 === $data['sticky'])
            ->setVideoUrl($data['video_url'])
            ->setCreator($actor)
        ;
        $course->addAccessUrl($url);
        if (null !== $room) {
            $course->setRoom($room);
        }
        if (isset($data['duration'])) {
            $course->setDuration($data['duration']);
        }
        foreach ($data['course_categories'] as $id) {
            $course->addCategory($this->em->getReference(CourseCategory::class, $id));
        }

        $this->events->dispatch(new CourseCreatedEvent([], AbstractEvent::TYPE_PRE), Events::COURSE_CREATED);
        $tutor = $withTutor ? $tutor ?? $actor : null;
        $this->em->wrapInTransaction(function () use ($course, $tutor, $data): void {
            if (null !== $tutor) {
                $this->subscribe($course, $tutor, true, $this->makeRoom($tutor));
            }
            $ids = array_values(array_diff($data['teachers'], [$tutor?->getId()]));
            if ([] !== $ids) {
                $rows = $this->em->createQueryBuilder()
                    ->select('IDENTITY(r.user) AS teacherId', 'MAX(r.sort) AS lastSort')
                    ->from(CourseRelUser::class, 'r')
                    ->where('IDENTITY(r.user) IN (:teachers) AND r.userCourseCat = 0')
                    ->setParameter('teachers', $ids)
                    ->groupBy('r.user')
                    ->getQuery()->getArrayResult()
                ;
                $positions = array_column($rows, 'lastSort', 'teacherId');
                foreach ($ids as $id) {
                    $this->subscribe($course, $this->em->getReference(User::class, $id), false, 1 + (int) ($positions[$id] ?? 0));
                }
            }
            $this->em->persist($course);
        });

        return $course;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function initialize(Course $course, User $actor, array $data, bool $notifyAdmin = true): void
    {
        Event::addEvent(LOG_COURSE_CREATE, LOG_COURSE_CODE, $course->getCode(), null, $actor->getId(), $course->getId());
        if ($notifyAdmin) {
            $this->notifyAdmin($course);
        }
        $this->events->dispatch(new CourseCreatedEvent(['course' => $course], AbstractEvent::TYPE_POST), Events::COURSE_CREATED);

        $this->applyPlatformDefaults($course);
        $demoRoot = null;
        if ($data['exemplary_content']) {
            $demoRoot = $this->gradebooks->create($course, null, $actor);
            $this->em->persist($demoRoot);
        }
        $this->helper->initializeAdministrativeCourse($course, $demoRoot);

        // A demo or plugin may already own the course gradebook.
        if (null === $demoRoot && $data['gradebook_model_id'] > 0
            && null === $this->em->getRepository(GradebookCategory::class)->findOneBy(['course' => $course, 'session' => null])
        ) {
            $model = $this->em->find(GradeModel::class, $data['gradebook_model_id']);
            if (!$model instanceof GradeModel) {
                throw new LogicException('The selected grade model is no longer available.');
            }
            $root = $this->gradebooks->create($course, null, $actor);
            $weight = (float) $this->settings->getSetting('gradebook.gradebook_default_weight', true);
            $root->setWeight($weight > 0 ? $weight : 100.0);
            $this->em->persist($root);
            $this->models->apply($root, $model, $course, null, $actor);
            $this->em->flush();
        }
        if ($data['course_template'] > 0) {
            $this->helper->useTemplateAsBasisIfRequired($course->getCode(), $data['course_template'], true);
        }
    }

    public function notifyAdmin(Course $course): void
    {
        if ('true' === $this->settings->getSetting('course.send_email_to_admin_when_create_course', true)) {
            try {
                $this->helper->sendEmailToAdmin($course);
            } catch (Throwable $error) {
                $this->logger->warning('Course creation notification failed.', ['courseId' => $course->getId(), 'exception' => $error]);
            }
        }
    }

    /**
     * Moves the courses of the teacher down, to show a new one first.
     *
     * @return int position of the new course
     */
    private function makeRoom(User $user): int
    {
        $sort = $this->em->createQueryBuilder()
            ->select('MIN(r.sort)')
            ->from(CourseRelUser::class, 'r')
            ->where('r.user = :user AND r.userCourseCat = 0')
            ->setParameter('user', (int) $user->getId())
            ->getQuery()->getSingleScalarResult()
        ;
        if (null !== $sort) {
            $this->em->createQueryBuilder()
                ->update(CourseRelUser::class, 'r')
                ->set('r.sort', 'r.sort + 1')
                ->where('r.user = :user AND r.userCourseCat = 0')
                ->setParameter('user', (int) $user->getId())
                ->getQuery()->execute()
            ;
        }

        return (int) ($sort ?? 1);
    }

    private function subscribe(Course $course, User $user, bool $tutor, int $sort): void
    {
        $course->addSubscription(
            (new CourseRelUser())
                ->setUser($user)
                ->setStatus(CourseRelUser::TEACHER)
                ->setTutor($tutor)
                ->setSort($sort)
        );
    }

    private function applyPlatformDefaults(Course $course): void
    {
        $defaults = $this->settings->enabledAiDefaultsForNewCourse();
        if ([] === $defaults) {
            return;
        }

        // A course-created subscriber can supply its own defaults.
        $rows = $this->em->createQueryBuilder()
            ->select('s.variable')
            ->from(CCourseSetting::class, 's')
            ->where('s.cId = :course AND s.variable IN (:variables)')
            ->setParameter('course', $course->getId())
            ->setParameter('variables', $defaults)
            ->getQuery()->getArrayResult()
        ;
        foreach (array_diff($defaults, array_column($rows, 'variable')) as $variable) {
            $this->em->persist(
                (new CCourseSetting())
                    ->setCId((int) $course->getId())
                    ->setTitle('')
                    ->setVariable($variable)
                    ->setCategory('ai_helpers')
                    ->setValue('true')
            );
        }
    }
}
