<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionResubscriptionEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseCodeHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\CourseCsvImportService;
use Chamilo\CoreBundle\Service\Admin\SessionExchangeFile;
use Chamilo\CoreBundle\Service\Admin\UserImportService;
use Chamilo\CoreBundle\Service\Session\NewSession;
use Chamilo\CoreBundle\Service\Session\SessionRefusedException;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseCategory;
use DateTimeInterface;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Resubscription;
use RuntimeException;
use Security;
use SensitiveParameter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;
use UserGroupModel;

use const COURSEMANAGER;
use const FILTER_VALIDATE_EMAIL;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionExchangeController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly CourseRepository $courses,
        private readonly UserRepository $users,
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
        private readonly UserImportService $userImport,
        private readonly CourseCsvImportService $courseImport,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly UsernameHelper $usernameHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionWriter $sessionWriter,
        private readonly CidReqHelper $cidReqHelper,
        private readonly LanguageRepository $languageRepository,
    ) {}

    #[Route('/admin/session-export-data', name: 'admin_session_export_data', methods: ['GET'], priority: 10)]
    public function exportData(Request $request): JsonResponse
    {
        [, $url] = $this->scope($request);

        return $this->response(['sessions' => $this->sessionOptions($url)]);
    }

    #[Route('/admin/session-export-file', name: 'admin_session_export_file', methods: ['GET'], priority: 10)]
    public function exportFile(Request $request): Response
    {
        [, $url] = $this->scope($request);
        $id = $request->query->getInt('session_id', 0);
        $format = $request->query->getString('format', 'csv');
        if ($id < 0 || !\in_array($format, ['csv', 'xlsx', 'xml'], true)) {
            return $this->response(['error' => 'Invalid selection.'], 400);
        }
        $ids = 0 === $id ? array_column($this->sessionOptions($url), 'id') : [$id];
        if ([] === $ids) {
            return $this->response(['error' => 'No data to export'], 422);
        }
        // Use a private temporary file, not the public legacy archive directory.
        $path = tempnam(sys_get_temp_dir(), 'chamilo-session-export-');
        if (false === $path) {
            throw new RuntimeException('Unable to create temporary export file.');
        }
        $completed = false;

        try {
            $records = $this->records($ids, $url);
            if ('xlsx' === $format) {
                SessionExchangeFile::writeXlsx($path, $records);
            } else {
                $stream = fopen($path, 'wb');
                if (false === $stream) {
                    throw new RuntimeException('Unable to open temporary export file.');
                }

                try {
                    'xml' === $format ? SessionExchangeFile::writeXml($stream, $records) : SessionExchangeFile::writeCsv($stream, $records);
                    if (!fflush($stream)) {
                        throw new RuntimeException('Unable to flush export file.');
                    }
                } finally {
                    fclose($stream);
                }
            }
            clearstatcache(true, $path);
            $response = new BinaryFileResponse($path, 200, [
                'Content-Type' => match ($format) {
                    'xml' => 'application/xml; charset=UTF-8',
                    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    default => 'text/csv; charset=UTF-8',
                },
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ], false);
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'export_sessions_'.$id.'_'.gmdate('Ymd_His').'.'.$format);
            $response->deleteFileAfterSend(true);
            $completed = true;

            return $response;
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 422);
        } finally {
            if (!$completed && is_file($path)) {
                unlink($path);
            }
        }
    }

    #[Route('/admin/session-import-data', name: 'admin_session_import_data', methods: ['GET'], priority: 10)]
    public function importData(Request $request): JsonResponse
    {
        $this->scope($request, true);

        $settings = $this->settingsManager->getDecodedSetting('session.session_import_settings');
        $options = \is_array($settings) && \is_array($settings['options'] ?? null) ? $settings['options'] : [];

        return $this->response([
            'maxSessions' => SessionExchangeFile::MAX_SESSIONS,
            'maxBytes' => SessionExchangeFile::MAX_BYTES,
            'defaults' => [
                'overwrite' => \in_array($options['session_exists_default_option'] ?? false, [true, 1, '1', 'true'], true),
                'sendMail' => \in_array($options['send_mail_default_option'] ?? true, [true, 1, '1', 'true'], true),
            ],
            'canAssignClasses' => $this->userHelper->isPlatformAdmin(),
            'canCreateResources' => $this->userHelper->isPlatformAdmin(),
        ]);
    }

    #[Route('/admin/session-import-data', name: 'admin_session_import_save', methods: ['POST'], priority: 10)]
    public function importFile(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request, true);
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            return $this->response(['error' => 'Leave the course session before creating a session.'], 409);
        }
        $file = $request->files->get('import_file');
        $format = $request->request->getString('file_type', 'csv');
        $update = $request->request->getString('add_to_existing', '0');
        if (!$file instanceof UploadedFile || !$file->isValid() || !\in_array($format, ['csv', 'xml'], true)
            || strtolower($file->getClientOriginalExtension()) !== $format || !\in_array($update, ['0', '1'], true)) {
            return $this->response(['error' => 'The uploaded file does not match the selected file type.'], 422);
        }
        $options = [];
        foreach (['overwrite', 'delete_users_not_in_list', 'update_course_coaches', 'add_me_as_coach', 'sendMail', 'create_resources'] as $name) {
            $value = $request->request->getString($name, '0');
            if (!\in_array($value, ['0', '1'], true)) {
                return $this->response(['error' => 'Invalid selection.'], 422);
            }
            $options[$name] = '1' === $value;
        }
        if ((!$options['overwrite'] && ($options['delete_users_not_in_list'] || $options['update_course_coaches']))
            || ($options['overwrite'] && '1' === $update)
            || ($options['create_resources'] && ('xml' !== $format || !$this->userHelper->isPlatformAdmin()))
            || ($options['sendMail'] && !$options['create_resources'])) {
            return $this->response(['error' => 'Invalid selection.'], 422);
        }

        try {
            $document = SessionExchangeFile::readDocument($file->getPathname(), $format, $options['create_resources']);
            $records = $document['records'];
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            $this->logger->error('Session exchange parsing failed.', ['exceptionType' => $exception::class]);

            return $this->response(['error' => 'Invalid format'], 422);
        }

        // Share the session enrollment lock with the other modern administrative forms.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams());
        $releases = [];
        $acquire = static function (string $scope) use ($connection, $mysql, &$releases): bool {
            $key = hash('sha256', $scope);
            if ($mysql) {
                if (1 !== (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key])) {
                    return false;
                }
                $releases[] = static fn () => $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock = (new LockFactory(new FlockStore()))->createLock($key, null);
                if (!$lock->acquire()) {
                    return false;
                }
                $releases[] = static fn () => $lock->release();
            }

            return true;
        };
        if (!$acquire('chamilo:session-exchange:'.$database)) {
            return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
        }
        $resourceWritesStarted = false;
        $createdResources = ['users' => 0, 'courses' => 0];
        $lockedIds = [];

        try {
            $allowUpdate = '1' === $update || $options['overwrite'];
            if ([] !== $document['users'] || [] !== $document['courses']) {
                if (!$acquire('chamilo:course-csv-import:'.$database)) {
                    return $this->response(['error' => 'Another course import is in progress. Please try again later.'], 409);
                }
                $resources = $this->planResources($document, $actor, $url, $allowUpdate);
                foreach ($resources['sessionIds'] as $sessionId) {
                    if (!$acquire('chamilo:session-enrollment:'.$database.':'.$sessionId)) {
                        return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
                    }
                    $lockedIds[$sessionId] = true;
                }
                // Resource lifecycle services can send mail and create files. Do not pretend these are rolled back.
                $resourceWritesStarted = [] !== $resources['users'] || [] !== $resources['courses'];
                $this->createResources($resources, $actor, $url, $options['sendMail'], $createdResources);
            }
            $plan = $this->plan($records, $actor, $url, $allowUpdate, $options);
            $existingIds = array_values(array_filter(array_map(static fn (array $row) => $row['session']?->getId(), $plan)));
            sort($existingIds);
            foreach ($existingIds as $id) {
                if (isset($lockedIds[$id])) {
                    continue;
                }
                if (!$acquire('chamilo:session-enrollment:'.$database.':'.$id)) {
                    if ($resourceWritesStarted) {
                        throw new InvalidArgumentException('Another session enrollment is in progress. Please try again later.');
                    }

                    return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
                }
            }
            $created = 0;
            $updated = 0;
            $ids = [];
            // Reconcile only explicitly selected relation types, never replace the session itself.
            $connection->transactional(function () use ($plan, $actor, $url, $options, &$created, &$updated, &$ids): void {
                foreach ($plan as $row) {
                    $session = $row['session'];
                    if (null === $session) {
                        $f = $row['fields'];

                        try {
                            $session = $this->sessionWriter->create(new NewSession(
                                $f['SessionName'],
                                $f['DateStart'],
                                $f['DateEnd'],
                                $f['DisplayStartDate'],
                                $f['DisplayEndDate'],
                                $f['TutorStartDate'],
                                $f['TutorEndDate'],
                                duration: (int) $f['Duration'],
                                coachIds: array_keys($row['coaches']),
                                adminId: (int) $actor->getId(),
                                categoryId: (int) $f['SessionCategory'],
                                visibility: (int) $f['Visibility'],
                                description: Security::remove_XSS($f['SessionDescription'] ?? '', COURSEMANAGER)
                            ));
                        } catch (SessionRefusedException) {
                            throw new InvalidArgumentException('The session could not be created. Check the name, dates and hosting limits.');
                        }
                        if (!$this->inPortal($session->getUrls(), $url)) {
                            throw new RuntimeException('The created session is not in the current portal.');
                        }
                        ++$created;
                    } else {
                        // Refresh after acquiring the same lock used by the enrollment forms.
                        $this->em->refresh($session);
                        if (!$this->editable($session, $url)) {
                            throw new InvalidArgumentException('Invalid selection.');
                        }
                        if ($options['overwrite']) {
                            $this->updateProperties($session, $row, $actor, $url);
                        }
                        ++$updated;
                    }
                    $this->prepareClassMemberships($session, $row, $actor, $url);
                    $this->reconcileMemberships($session, $row, $options, $actor, $url);
                    $this->applyMemberships($session, $row);
                    $this->applyClasses($session, $row);
                    $ids[] = (int) $session->getId();
                }
            });

            return $this->response(['created' => $created, 'updated' => $updated, 'ids' => $ids, 'resources' => $createdResources]);
        } catch (InvalidArgumentException $exception) {
            if ($resourceWritesStarted) {
                return $this->response(['error' => 'Resource creation may have completed partially. Check the user, course and session lists before retrying.', 'uncertain' => true, 'resources' => $createdResources], 409);
            }

            return $this->response(['error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            // XML uploads can contain account passwords. Never log a raw exception trace here.
            $this->logger->error('Administrative session import failed.', ['exceptionType' => $exception::class]);

            return $this->response(['error' => 'The session import did not complete. Check the session list before retrying.', 'uncertain' => true], 500);
        } finally {
            foreach (array_reverse($releases) as $release) {
                $release();
            }
        }
    }

    private function scope(Request $request, bool $import = false): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || !$this->userHelper->isPlatformAdmin(true)
            || ($import && (!$this->sessionAccessHelper->canManageSessions() || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))))) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url];
    }

    private function sessionOptions(AccessUrl $url): array
    {
        $options = [];
        foreach ($this->sessionRepository->getTitlesByUrl((int) $url->getId()) as $row) {
            if ($this->sessionAccessHelper->canManageId((int) $row['id'])) {
                $options[] = ['id' => (int) $row['id'], 'title' => $row['title']];
            }
        }

        return $options;
    }

    private function inPortal(iterable $relations, AccessUrl $url): bool
    {
        foreach ($relations as $relation) {
            if ($relation->getUrl()?->getId() === $url->getId()) {
                return true;
            }
        }

        return false;
    }

    private function editable(Session $session, AccessUrl $url): bool
    {
        return 1 === $session->getUrls()->count() && $this->inPortal($session->getUrls(), $url) && $this->sessionAccessHelper->canManageId((int) $session->getId());
    }

    private function date(?DateTimeInterface $date): string
    {
        return null === $date ? '' : DateTimeHelper::localTimeYmdHis($date);
    }

    private function records(array $ids, AccessUrl $url): iterable
    {
        foreach ($ids as $id) {
            $session = $this->em->find(Session::class, $id);
            if (!$session instanceof Session || !$this->inPortal($session->getUrls(), $url) || !$this->sessionAccessHelper->canManageId($id)) {
                throw $this->createAccessDeniedException();
            }
            $category = $session->getCategory();
            if (null !== $category && $category->getUrl()->getId() !== $url->getId()) {
                throw $this->createAccessDeniedException();
            }
            $users = [];
            $coaches = [];
            foreach ($session->getUsers() as $relation) {
                $type = $relation->getRelationType();
                if (!\in_array($type, [Session::STUDENT, Session::GENERAL_COACH], true)) {
                    continue;
                }
                $user = $relation->getUser();
                if (!$this->inPortal($user->getPortals(), $url)) {
                    throw new InvalidArgumentException('A related user or course is outside the current portal.');
                }
                if (Session::STUDENT === $type) {
                    $users[] = $user->getUsername();
                } else {
                    $coaches[] = $user->getUsername();
                }
            }
            $courses = [];
            foreach ($session->getCourses() as $relation) {
                $course = $relation->getCourse();
                if (!$this->inPortal($course->getUrls(), $url)) {
                    throw new InvalidArgumentException('A related user or course is outside the current portal.');
                }
                $courses[$course->getId()] = ['code' => $course->getCode(), 'users' => [], 'coaches' => []];
            }
            foreach ($session->getSessionRelCourseRelUsers() as $relation) {
                $courseId = $relation->getCourse()->getId();
                if (!isset($courses[$courseId])) {
                    throw new InvalidArgumentException('Invalid course subscription format.');
                }
                $user = $relation->getUser();
                if (!$this->inPortal($user->getPortals(), $url)) {
                    throw new InvalidArgumentException('A related user or course is outside the current portal.');
                }
                if (Session::STUDENT === $relation->getStatus()) {
                    $courses[$courseId]['users'][] = $user->getUsername();
                } elseif (Session::COURSE_COACH === $relation->getStatus()) {
                    $courses[$courseId]['coaches'][] = $user->getUsername();
                }
            }
            $classes = [];
            foreach ($this->em->getConnection()->fetchFirstColumn('SELECT usergroup_id FROM usergroup_rel_session WHERE session_id = ?', [$id]) as $groupId) {
                $group = $this->em->find(Usergroup::class, (int) $groupId);
                if (!$group instanceof Usergroup || !$this->inPortal($group->getUrls(), $url)) {
                    throw new InvalidArgumentException('A related user or course is outside the current portal.');
                }
                if (str_contains($group->getTitle(), '|')) {
                    throw new InvalidArgumentException('Invalid format');
                }
                $classes[] = $group->getTitle();
            }
            $duration = (int) $session->getDuration();
            $fields = [
                'Classes' => implode('|', $classes),
                'SessionName' => $session->getTitle(),
                'DateStart' => $duration > 0 ? '' : $this->date($session->getAccessStartDate()),
                'DateEnd' => $duration > 0 ? '' : $this->date($session->getAccessEndDate()),
                'DisplayStartDate' => $duration > 0 ? '' : $this->date($session->getDisplayStartDate()),
                'DisplayEndDate' => $duration > 0 ? '' : $this->date($session->getDisplayEndDate()),
                'TutorStartDate' => $duration > 0 ? '' : $this->date($session->getCoachAccessStartDate()),
                'TutorEndDate' => $duration > 0 ? '' : $this->date($session->getCoachAccessEndDate()),
                'Duration' => $duration,
                'Visibility' => $session->getVisibility(),
                'VisibilityAfterExpiration' => match ($session->getVisibility()) {
                    Session::READ_ONLY => 'read_only', Session::VISIBLE => 'accessible', Session::INVISIBLE => 'not_accessible', default => '',
                },
                'SessionCategory' => $category?->getId() ?? '',
                'SessionDescription' => $session->getDescription() ?? '',
            ];

            yield ['fields' => $fields, 'users' => array_values(array_unique($users)), 'coaches' => array_values(array_unique($coaches)), 'courses' => array_values($courses)];
        }
    }

    private function planResources(#[SensitiveParameter] array $document, User $actor, AccessUrl $url, bool $update): array
    {
        $users = [];
        $courses = [];
        $declaredUsers = [];
        $declaredCourses = [];
        $sessionIds = [];
        $userCache = [];
        foreach ($document['users'] as $definition) {
            $name = $definition['Username'];
            $status = strtolower($definition['Status'] ?? 'student');
            if (!\in_array($status, ['teacher', 'student', 'user', '1', '5'], true)) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
            $teacher = \in_array($status, ['teacher', '1'], true);
            $existing = $this->users->findByUsernameCaseInsensitive($name);
            if ($existing instanceof User) {
                // Definitions of existing accounts are references, never a password reset or role change.
                $this->resolveUser($name, $actor, $url, $userCache, $teacher);

                continue;
            }
            $email = $definition['Email'] ?? '';
            $emailLogin = $this->userImport->enabled('profile.login_is_email');
            if (($emailLogin && $name !== $email) || (!$emailLogin && (!$this->usernameHelper->isValid($name) || \strlen($name) > User::USERNAME_MAX_LENGTH))
                || '' === ($definition['Lastname'] ?? '')
                || ('' === $email && $this->userImport->emailRequired())
                || ('' !== $email && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
            $declaredUsers[$name] = $teacher;
            $users[] = [
                'UserName' => $name, 'FirstName' => $definition['Firstname'] ?? '', 'LastName' => $definition['Lastname'],
                'Password' => $definition['Password'] ?? '', 'Email' => $email,
                'Status' => $teacher ? 'teacher' : 'user', 'OfficialCode' => $definition['OfficialCode'] ?? '',
                'PhoneNumber' => $definition['Phone'] ?? '',
            ];
        }
        $checkUser = function (string $name, bool $coach, bool $courseCoach = false) use ($declaredUsers, $actor, $url, &$userCache): void {
            if (\array_key_exists($name, $declaredUsers)) {
                if ($coach && !$declaredUsers[$name]) {
                    throw new InvalidArgumentException('Invalid user or course selection.');
                }

                return;
            }
            $this->resolveUser($name, $actor, $url, $userCache, $coach, $courseCoach);
        };
        foreach ($document['courses'] as $definition) {
            $code = $definition['CourseCode'];
            if (CourseCodeHelper::normalize($code) !== $code || '0' === $code) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
            if ($this->courses->courseCodeExists($code)) {
                $this->resolveCourse($code, $actor, $url);

                continue;
            }
            $teacher = $definition['CourseTeacher'] ?? '';
            if ('' !== $teacher) {
                $checkUser($teacher, true);
            }
            $language = $definition['CourseLanguage'] ?? '';
            if ('' !== $language && null === $this->languageRepository->findByIsoCodeOrEnglishName($language)) {
                throw new InvalidArgumentException('Invalid course language.');
            }
            $declaredCourses[$code] = true;
            $courses[] = ['Code' => $code, 'Title' => ($definition['CourseTitle'] ?? '') ?: $code,
                'CourseCategory' => '', 'Teacher' => $teacher ?: $actor->getUsername(), 'Language' => $language];
        }
        foreach ($document['records'] as $record) {
            $fields = $record['fields'];
            $matches = $this->em->getRepository(Session::class)->findBy(['title' => $fields['SessionName']], [], 2);
            if (mb_strlen($fields['SessionName']) > 150 || \count($matches) > 1 || ([] !== $matches && (!$update || !$this->editable($matches[0], $url)))) {
                throw new InvalidArgumentException('A session name already exists or is outside the current scope.');
            }
            if ($fields['SessionCategory'] > 0) {
                $category = $this->em->find(SessionCategory::class, $fields['SessionCategory']);
                if (!$category instanceof SessionCategory || $category->getUrl()->getId() !== $url->getId()) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
            }
            if ([] !== $matches) {
                $sessionIds[] = (int) $matches[0]->getId();
            }
            foreach ($record['users'] as $name) {
                $checkUser($name, false);
            }
            foreach ($record['coaches'] as $name) {
                $checkUser($name, true);
            }
            foreach ($record['courses'] as $course) {
                if (!isset($declaredCourses[$course['code']])) {
                    $this->resolveCourse($course['code'], $actor, $url);
                }
                foreach ($course['coaches'] as $name) {
                    $checkUser($name, true, true);
                }
            }
            // Validate named classes before creating resources; membership eligibility is rechecked under the session lock.
            foreach ($record['classes'] as $name) {
                $this->resolveClass($name, $url);
            }
        }

        $sessionIds = array_values(array_unique($sessionIds));
        sort($sessionIds);

        return compact('users', 'courses', 'sessionIds');
    }

    private function createResources(#[SensitiveParameter] array $resources, User $actor, AccessUrl $url, bool $sendMail, array &$counts): void
    {
        foreach ($resources['users'] as $row) {
            $result = $this->userImport->importRow($row, $url, $actor, true, $sendMail, false, []);
            if ('success' !== $result['status'] || null === $result['userId']) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
            ++$counts['users'];
        }
        if ([] !== $resources['courses']) {
            $result = $this->courseImport->import($resources['courses'], $actor, $url, false);
            foreach ($result['results'] as $item) {
                if ('created' === $item['status']) {
                    ++$counts['courses'];
                }
            }
            if (!$result['validated'] || $counts['courses'] !== \count($resources['courses'])) {
                throw new InvalidArgumentException('Invalid or duplicate XML resource definition.');
            }
        }
    }

    private function resolveClass(string $name, AccessUrl $url): Usergroup
    {
        if (!$this->userHelper->isPlatformAdmin()) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        $matches = $this->em->createQueryBuilder()->select('DISTINCT g')->from(Usergroup::class, 'g')
            ->innerJoin('g.urls', 'portal')->where('portal.url = :url AND g.groupType = :type AND g.title = :title')
            ->setParameter('url', $url->getId())->setParameter('type', Usergroup::NORMAL_CLASS)
            ->setParameter('title', $name)->setMaxResults(2)->getQuery()->getResult()
        ;
        if (1 !== \count($matches) || 1 !== $matches[0]->getUrls()->count()) {
            throw new InvalidArgumentException('Invalid selection.');
        }

        return $matches[0];
    }

    private function plan(array $records, User $actor, AccessUrl $url, bool $update, array $options): array
    {
        $plan = [];
        $matchedIds = [];
        $courseUsers = [];
        $userCache = [];
        $courseCache = [];
        foreach ($records as $record) {
            $fields = $record['fields'];
            if (mb_strlen($fields['SessionName']) > 150) {
                throw new InvalidArgumentException('Invalid session name.');
            }
            $matches = $this->em->getRepository(Session::class)->findBy(['title' => $fields['SessionName']], [], 2);
            if (\count($matches) > 1 || ([] !== $matches && (!$update || !$this->editable($matches[0], $url) || isset($matchedIds[$matches[0]->getId()])))) {
                throw new InvalidArgumentException('A session name already exists or is outside the current scope.');
            }
            $session = $matches[0] ?? null;
            if (null !== $session) {
                $matchedIds[$session->getId()] = true;
            }
            if ($fields['SessionCategory'] > 0) {
                $category = $this->em->find(SessionCategory::class, $fields['SessionCategory']);
                if (!$category instanceof SessionCategory || $category->getUrl()->getId() !== $url->getId()) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
            }
            $coaches = [];
            foreach ($record['coaches'] as $name) {
                $user = $this->resolveUser($name, $actor, $url, $userCache, true);
                $coaches[$user->getId()] = $user;
            }
            if ($options['add_me_as_coach'] || (null === $session && [] === $coaches)) {
                $coaches[$actor->getId()] = $actor;
            }
            $students = [];
            foreach ($record['users'] as $name) {
                $user = $this->resolveUser($name, $actor, $url, $userCache, false);
                $students[$user->getId()] = $user;
            }
            $courses = [];
            foreach ($record['courses'] as $item) {
                $course = $courseCache[$item['code']] ??= $this->resolveCourse($item['code'], $actor, $url);
                $courseId = (int) $course->getId();
                if (isset($courses[$courseId])) {
                    throw new InvalidArgumentException('Duplicate or invalid course code in the import file.');
                }
                $courseCoaches = [];
                $courseStudents = [];
                foreach ($item['coaches'] as $name) {
                    $user = $this->resolveUser($name, $actor, $url, $userCache, true, true);
                    $courseCoaches[$user->getId()] = $user;
                }
                foreach ($item['users'] as $name) {
                    $user = $this->resolveUser($name, $actor, $url, $userCache, false);
                    $courseStudents[$user->getId()] = $user;
                    $students[$user->getId()] = $user;
                    $courseUsers[$courseId][(int) $user->getId()] = true;
                }
                $courses[$courseId] = ['course' => $course, 'coaches' => $courseCoaches, 'students' => $courseStudents];
            }
            if ($options['delete_users_not_in_list'] && !$record['hasUsers']) {
                throw new InvalidArgumentException('The Users column is required when removing learners.');
            }
            $groups = [];
            foreach ($record['classes'] as $name) {
                $group = $this->resolveClass($name, $url);
                $groups[$group->getId()] = $group;
            }
            $plan[] = [...compact('fields', 'session', 'coaches', 'students', 'courses', 'groups'),
                'provided' => $record['provided'], 'hasCoaches' => $record['hasCoaches'] && [] !== $record['coaches']];
        }
        if (!$this->userHelper->isPlatformAdmin()) {
            foreach ($courseUsers as $courseId => $ids) {
                if ($this->courseUserLimitHelper->wouldExceed($courseId, array_keys($ids))) {
                    throw new InvalidArgumentException($this->courseUserLimitHelper->getExceededMessage($courseId));
                }
            }
        }

        return $plan;
    }

    private function resolveUser(string $name, User $actor, AccessUrl $url, array &$cache, bool $coach, bool $courseCoach = false): User
    {
        if ('' === $name || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Invalid user or course selection.');
        }
        if (!isset($cache[$name])) {
            $qb = $this->users->createQueryBuilder('u')->select('DISTINCT u');
            $this->users->addActiveAndNotAnonUserQueryBuilder($qb);
            $this->users->addAccessUrlQueryBuilder((int) $url->getId(), $qb);
            $matches = $qb->andWhere('u.username = :name')->setParameter('name', $name)->setMaxResults(2)->getQuery()->getResult();
            if (1 !== \count($matches) || $matches[0]->isSoftDeleted()) {
                throw new InvalidArgumentException('Invalid user or course selection.');
            }
            $cache[$name] = $matches[0];
        }
        $user = $cache[$name];
        $self = $user->getId() === $actor->getId();
        if ($coach) {
            if ((!$self || $courseCoach) && !$user->isTeacher()) {
                throw new InvalidArgumentException('Invalid user or course selection.');
            }
            if (!$self && !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER')) {
                throw new InvalidArgumentException('Invalid user or course selection.');
            }
        } elseif (!array_intersect(['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'], $user->getRoles()) || User::ROLE_FALLBACK === $user->getStatus()) {
            throw new InvalidArgumentException('Invalid user or course selection.');
        }
        if (!$self && !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true) && $user->getCreatorId() !== $actor->getId()) {
            throw new InvalidArgumentException('Invalid user or course selection.');
        }

        return $user;
    }

    private function resolveCourse(string $code, User $actor, AccessUrl $url): Course
    {
        $matches = $this->em->createQueryBuilder()->select('DISTINCT c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'portal')->where('portal.url = :portal AND c.deletedAt IS NULL AND c.code = :code')
            ->setParameter('portal', $url->getId())->setParameter('code', $code)->setMaxResults(2)->getQuery()->getResult()
        ;
        if (1 !== \count($matches)) {
            throw new InvalidArgumentException('Invalid user or course selection.');
        }
        $course = $matches[0];
        if (!$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER')) {
            $allowed = array_map('intval', array_column($this->courses->getCoursesInfoByUser($actor, $url, COURSEMANAGER), 'id'));
            $category = $this->settingsManager->getSetting('course.course_category_code_to_use_as_model', true);
            if (\is_string($category) && '' !== $category) {
                foreach (CourseCategory::getCoursesInCategory($category) as $item) {
                    $allowed[] = (int) $item->getId();
                }
            }
            if (!\in_array($course->getId(), $allowed, true)) {
                throw new InvalidArgumentException('Invalid user or course selection.');
            }
        }

        return $course;
    }

    private function updateProperties(Session $session, array $row, User $actor, AccessUrl $url): void
    {
        foreach ($session->getUsers() as $relation) {
            if (!$this->inPortal($relation->getUser()->getPortals(), $url)) {
                throw new InvalidArgumentException('A related user or course is outside the current portal.');
            }
        }
        $fields = $row['fields'];
        $provided = $row['provided'];
        $duration = (int) $fields['Duration'];
        $wasDuration = $session->getDuration() > 0;
        $dates = [];
        $changed = [];
        foreach ([
            'DateStart' => 'getAccessStartDate', 'DateEnd' => 'getAccessEndDate',
            'DisplayStartDate' => 'getDisplayStartDate', 'DisplayEndDate' => 'getDisplayEndDate',
            'TutorStartDate' => 'getCoachAccessStartDate', 'TutorEndDate' => 'getCoachAccessEndDate',
        ] as $key => $getter) {
            $old = $session->{$getter}();
            $dates[$key] = '' === $fields[$key] ? null : DateTimeHelper::localToUtc($fields[$key]);
            $changed[$key] = $old != $dates[$key];
        }
        $fixed = 0 === $duration;
        $session->setDuration($duration)
            ->setAccessStartDate($dates['DateStart'], $fixed && ($wasDuration || $changed['DateStart']))
            ->setAccessEndDate($dates['DateEnd'], $fixed && ($wasDuration || $changed['DateEnd']))
            ->setDisplayStartDate($dates['DisplayStartDate'])->setDisplayEndDate($dates['DisplayEndDate'])
            ->setCoachAccessStartDate($dates['TutorStartDate'], $fixed && ($wasDuration || $changed['TutorStartDate'] || (null === $dates['TutorStartDate'] && $changed['DateStart'])), true)
            ->setCoachAccessEndDate($dates['TutorEndDate'], $fixed && ($wasDuration || $changed['TutorEndDate'] || (null === $dates['TutorEndDate'] && $changed['DateEnd'])), true)
        ;
        if (\in_array('Visibility', $provided, true) || \in_array('VisibilityAfterExpiration', $provided, true)) {
            $session->setVisibility($fields['Visibility']);
        }
        if (\in_array('SessionCategory', $provided, true)) {
            $session->setCategory($fields['SessionCategory'] > 0 ? $this->em->find(SessionCategory::class, $fields['SessionCategory']) : null);
        }
        if (\in_array('SessionDescription', $provided, true)) {
            $session->setDescription(Security::remove_XSS($fields['SessionDescription'], COURSEMANAGER));
        }
        if ($row['hasCoaches'] && [] !== $row['coaches']) {
            foreach ($session->getGeneralCoachesSubscriptions()->toArray() as $relation) {
                $user = $relation->getUser();
                if (!isset($row['coaches'][$user->getId()])) {
                    $this->assertManagedRelation($user, $actor, $url);
                    $session->removeUserSubscription($relation);
                }
            }
        }
    }

    private function assertManagedRelation(User $user, User $actor, AccessUrl $url): void
    {
        if (!$this->inPortal($user->getPortals(), $url)
            || (!$this->userHelper->isPlatformAdmin() && ($user->isAdmin() || $user->isSuperAdmin()
                || ('true' === $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true) && $user->getCreatorId() !== $actor->getId())))) {
            throw new InvalidArgumentException('Invalid selection.');
        }
    }

    private function prepareClassMemberships(Session $session, array &$row, User $actor, AccessUrl $url): void
    {
        $row['importedCourseIds'] = array_fill_keys(array_keys($row['courses']), true);
        if ([] === $row['groups']) {
            return;
        }
        $model = new UserGroupModel();
        $cache = [];
        $members = [];
        foreach ($row['groups'] as $group) {
            // Do not restore course access when the class is already assigned.
            if (\in_array($session->getId(), array_map('intval', $model->get_sessions_by_usergroup($group->getId())), true)) {
                continue;
            }
            foreach ($model->get_users_by_usergroup($group->getId()) as $id) {
                $user = $this->users->find((int) $id);
                if (!$user instanceof User) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $user = $this->resolveUser($user->getUsername(), $actor, $url, $cache, false);
                $members[$user->getId()] = $user;
            }
        }
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            if (!$this->inPortal($course->getUrls(), $url)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            if (!isset($row['courses'][$course->getId()])) {
                $row['courses'][$course->getId()] = ['course' => $course, 'coaches' => [], 'students' => []];
            }
        }
        // Class assignment grants access to every course, as the existing class tool does.
        $row['students'] += $members;
        foreach ($row['courses'] as &$course) {
            $course['students'] += $members;
        }
        unset($course);
        if (\count($row['students']) + array_sum(array_map(static fn (array $course): int => \count($course['students']) + \count($course['coaches']), $row['courses'])) > SessionExchangeFile::MAX_RELATIONS) {
            throw new InvalidArgumentException('The import file exceeds 10000 relationship records.');
        }
    }

    private function reconcileMemberships(Session $session, array $row, array $options, User $actor, AccessUrl $url): void
    {
        if (!$options['delete_users_not_in_list'] && !$options['update_course_coaches']) {
            return;
        }
        $removed = [];
        if ($options['delete_users_not_in_list']) {
            // Class memberships are not explicitly removed by this import; preserve their learners.
            $model = new UserGroupModel();
            $protected = [];
            foreach ($this->em->getConnection()->fetchFirstColumn('SELECT usergroup_id FROM usergroup_rel_session WHERE session_id = ?', [$session->getId()]) as $groupId) {
                foreach ($model->get_users_by_usergroup((int) $groupId) as $id) {
                    $protected[(int) $id] = true;
                }
            }
            foreach ($session->getStudentSubscriptions()->toArray() as $relation) {
                $user = $relation->getUser();
                $id = $user->getId();
                if (!isset($row['students'][$id]) && !isset($protected[$id])) {
                    $this->assertManagedRelation($user, $actor, $url);
                    $removed[$id] = true;
                    $session->removeUserSubscription($relation);
                }
            }
        }
        foreach ($session->getSessionRelCourseRelUsers()->toArray() as $relation) {
            $user = $relation->getUser();
            $course = $relation->getCourse();
            $id = $user->getId();
            $courseId = $course->getId();
            $removeStudent = Session::STUDENT === $relation->getStatus() && isset($removed[$id]);
            $removeCoach = $options['update_course_coaches'] && Session::COURSE_COACH === $relation->getStatus()
                && isset($row['importedCourseIds'][$courseId]) && !isset($row['courses'][$courseId]['coaches'][$id]);
            if ($removeStudent || $removeCoach) {
                $this->assertManagedRelation($user, $actor, $url);
                if (!$this->inPortal($course->getUrls(), $url)) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $session->getSessionRelCourseRelUsers()->removeElement($relation);
                $this->em->remove($relation);
            }
        }
    }

    private function applyClasses(Session $session, array $row): void
    {
        // The same relationship is used by the existing administrative class enrollment form.
        // Members were already subscribed through the validated course/session plan above.
        $model = new UserGroupModel();
        $connection = $this->em->getConnection();
        foreach ($row['groups'] as $group) {
            if (!\in_array($session->getId(), array_map('intval', $model->get_sessions_by_usergroup($group->getId())), true)) {
                $connection->insert('usergroup_rel_session', ['session_id' => $session->getId(), 'usergroup_id' => $group->getId()]);
            }
        }
        if ([] !== $row['groups']) {
            $session->setNbrClasses((int) $connection->fetchOne('SELECT COUNT(*) FROM usergroup_rel_session WHERE session_id = ?', [$session->getId()]));
            $this->em->flush();
        }
    }

    private function applyMemberships(Session $session, array $row): void
    {
        $id = (int) $session->getId();
        $pluginPath = \dirname(__DIR__, 4).'/public/plugin/Resubscription/src/Resubscription.php';
        if (is_file($pluginPath)) {
            require_once $pluginPath;
        }
        $plugin = class_exists(Resubscription::class, false) ? Resubscription::create() : null;
        foreach ($row['students'] as $user) {
            if ($session->hasUserInSession($user, Session::STUDENT)) {
                continue;
            }
            if (null !== $plugin && $plugin->isEnabled()) {
                if (null !== $plugin->getRestrictionMessageForUser($user->getId(), $id)) {
                    throw new InvalidArgumentException('One or more selected users cannot be subscribed to this session.');
                }
            } else {
                $this->events->dispatch(new SessionResubscriptionEvent(['session_id' => $id, 'user_id' => $user->getId()], AbstractEvent::TYPE_PRE), Events::SESSION_RESUBSCRIPTION);
            }
            $session->addUserInSession(Session::STUDENT, $user);
        }
        foreach ($row['coaches'] as $coach) {
            $session->addGeneralCoach($coach);
        }
        $existing = [];
        foreach ($session->getSessionRelCourseRelUsers() as $relation) {
            $existing[$relation->getCourse()->getId()][$relation->getStatus()][$relation->getUser()->getId()] = true;
        }
        $position = 0;
        foreach ($session->getCourses() as $relation) {
            $position = max($position, $relation->getPosition());
        }
        foreach ($row['courses'] as $item) {
            $course = $item['course'];
            $courseId = (int) $course->getId();
            if (!$session->hasCourse($course)) {
                $session->addCourse($course);
                $session->getCourses()->last()->setPosition(++$position);
            }
            $pending = array_diff_key($item['students'], $existing[$courseId][Session::STUDENT] ?? []);
            if ([] !== $pending) {
                $event = new CourseUserSubscriptionCheckEvent([
                    'course_id' => $courseId, 'user_ids' => array_keys($pending), 'status' => Session::STUDENT, 'session_id' => $id,
                ], AbstractEvent::TYPE_PRE);
                $this->events->dispatch($event, Events::COURSE_USER_SUBSCRIPTION_CHECK);
                if (!$event->isAllowed()) {
                    throw new InvalidArgumentException('One or more selected users cannot be subscribed to this session.');
                }
            }
            foreach ([Session::STUDENT => $pending, Session::COURSE_COACH => $item['coaches']] as $status => $users) {
                foreach ($users as $user) {
                    if (isset($existing[$courseId][$status][$user->getId()])) {
                        continue;
                    }
                    // Session's convenience method deduplicates across roles. Preserve the actual unique key,
                    // which includes status, and never promote or overwrite another existing subscription.
                    $relation = (new SessionRelCourseRelUser())->setSession($session)->setCourse($course)->setUser($user)->setStatus($status);
                    $session->getSessionRelCourseRelUsers()->add($relation);
                    $this->em->persist($relation);
                    $existing[$courseId][$status][$user->getId()] = true;
                }
            }
        }
        foreach ($session->getCourses() as $relation) {
            $relation->setNbrUsers(\count($existing[$relation->getCourse()->getId()][Session::STUDENT] ?? []));
        }
        $session->setNbrCourses($session->getCourses()->count())->setNbrUsers($session->getUsers()->count());
        $this->em->flush();
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
