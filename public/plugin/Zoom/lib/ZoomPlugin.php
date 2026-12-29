<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\PluginBundle\Zoom\API\Client;
use Chamilo\PluginBundle\Zoom\API\JWTClient;
use Chamilo\PluginBundle\Zoom\API\OAuthClient;
use Chamilo\PluginBundle\Zoom\API\MeetingInfoGet;
use Chamilo\PluginBundle\Zoom\API\MeetingRegistrant;
use Chamilo\PluginBundle\Zoom\API\MeetingSettings;
use Chamilo\PluginBundle\Zoom\API\RecordingFile;
use Chamilo\PluginBundle\Zoom\API\RecordingList;
use Chamilo\PluginBundle\Zoom\Meeting;
use Chamilo\PluginBundle\Zoom\MeetingActivity;
use Chamilo\PluginBundle\Zoom\MeetingRepository;
use Chamilo\PluginBundle\Zoom\Recording;
use Chamilo\PluginBundle\Zoom\RecordingRepository;
use Chamilo\PluginBundle\Zoom\Registrant;
use Chamilo\PluginBundle\Zoom\RegistrantRepository;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\OptimisticLockException;
use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\ORM\Tools\ToolsException;

require_once __DIR__.'/API/Client.php';
require_once __DIR__.'/API/OAuthClient.php';

/**
 * Class ZoomPlugin. Integrates Zoom meetings in courses.
 */
class ZoomPlugin extends Plugin
{
    private const PLUGIN_WEB_DIR = 'Zoom';

    const RECORDING_TYPE_CLOUD = 'cloud';
    const RECORDING_TYPE_LOCAL = 'local';
    const RECORDING_TYPE_NONE  = 'none';

    public $isCoursePlugin = true;

    private ?Client $apiClient = null;

    private string $accountId = '';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $apiKey = '';
    private string $apiSecret = '';

    /**
     * ZoomPlugin constructor.
     * Do NOT sign/generate tokens here. Keep it side-effect free.
     */
    public function __construct()
    {
        parent::__construct(
            '0.3',
            'Sébastien Ducoulombier, Julio Montoya',
            [
                'accountId'                    => 'text',
                'clientId'                     => 'text',
                'clientSecret'                 => 'text',
                'webhookSecretToken'           => 'text',
                'apiKey'                       => 'text',
                'apiSecret'                    => 'text',
                'verificationToken'            => 'text',
                'enableParticipantRegistration'=> 'boolean',
                'enableCloudRecording'         => [
                    'type'    => 'select',
                    'options' => [
                        self::RECORDING_TYPE_CLOUD => 'Cloud',
                        self::RECORDING_TYPE_LOCAL => 'Local',
                        self::RECORDING_TYPE_NONE  => get_lang('None'),
                    ],
                ],
                'enableGlobalConference'       => 'boolean',
                'globalConferenceAllowRoles'   => [
                    'type'      => 'select',
                    'options'   => [
                        PLATFORM_ADMIN => get_lang('Administrator'),
                        COURSEMANAGER  => get_lang('Teacher'),
                        STUDENT        => get_lang('Learner'),
                        STUDENT_BOSS   => get_lang('Superior (n+1)'),
                    ],
                    'attributes' => ['multiple' => 'multiple'],
                ],
            ]
        );

        $this->isAdminPlugin = true;

        $this->initializeApiClient(false);
    }

    /**
     * Safe factory. Kept for BC.
     *
     * @return ZoomPlugin
     */
    public static function create()
    {
        static $instance = null;

        return $instance ? $instance : $instance = new self();
    }


    public function get_info()
    {
        $info = parent::get_info();
        $info['source'] = 'official';
        $info['commercial_model'] = 'commercial_service';

        return $info;
    }

    public function getPluginWebPath(): string
    {
        return api_get_path(WEB_PLUGIN_PATH).self::PLUGIN_WEB_DIR.'/';
    }

    private function initializeApiClient(bool $throwOnMissing = true): ?Client
    {
        if ($this->apiClient instanceof Client) {
            return $this->apiClient;
        }

        $this->accountId = trim((string) ($this->get('accountId') ?? ''));
        $this->clientId = trim((string) ($this->get('clientId') ?? ''));
        $this->clientSecret = trim((string) ($this->get('clientSecret') ?? ''));

        if ('' !== $this->accountId && '' !== $this->clientId && '' !== $this->clientSecret) {
            $this->apiClient = new OAuthClient($this->accountId, $this->clientId, $this->clientSecret);

            return $this->apiClient;
        }

        $this->apiKey = trim((string) ($this->get('apiKey') ?? ''));
        $this->apiSecret = trim((string) ($this->get('apiSecret') ?? ''));

        if ('' !== $this->apiKey && '' !== $this->apiSecret) {
            $this->apiClient = new JWTClient($this->apiKey, $this->apiSecret);

            return $this->apiClient;
        }

        if ($throwOnMissing) {
            throw new \RuntimeException('Zoom plugin is not configured. Configure Account ID, Client ID and Client Secret.');
        }

        return null;
    }

    private function getApiClient(): Client
    {
        return $this->initializeApiClient(true);
    }

    private function getZoomAccessToken(): string
    {
        $client = $this->getApiClient();

        if ($client instanceof OAuthClient) {
            return $client->getAccessToken();
        }

        if ($client instanceof JWTClient) {
            return $client->makeToken();
        }

        throw new \RuntimeException('Zoom API client is not configured.');
    }

    /**
     * @return bool
     */
    public static function currentUserCanJoinGlobalMeeting()
    {
        $user = api_get_user_entity(api_get_user_id());
        if (null === $user) {
            return false;
        }

        return
            'true' === api_get_plugin_setting(self::PLUGIN_WEB_DIR, 'enableGlobalConference')
            && in_array(
                (api_is_platform_admin() ? PLATFORM_ADMIN : $user->getStatus()),
                (array) api_get_plugin_setting(self::PLUGIN_WEB_DIR, 'globalConferenceAllowRoles')
            );
    }

    /**
     * @return array
     */
    public function getProfileBlockItems()
    {
        $elements = $this->meetingsToWhichCurrentUserIsRegisteredComingSoon();
        $addMeetingLink = false;
        if (self::currentUserCanJoinGlobalMeeting()) {
            $addMeetingLink = true;
        }

        if ($addMeetingLink) {
            $elements[$this->get_lang('Meetings')] = $this->getPluginWebPath().'meetings.php';
        }

        $items = [];
        foreach ($elements as $title => $link) {
            $items[] = [
                'class' => 'video-conference',
                'icon'  => Display::getMdiIcon(ToolIcon::VIDEOCONFERENCE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('VideoConference')),
                'link'  => $link,
                'title' => $title,
            ];
        }

        return $items;
    }

    /**
     * @return array [ $title => $link ]
     */
    public function meetingsToWhichCurrentUserIsRegisteredComingSoon()
    {
        $user  = api_get_user_entity(api_get_user_id());
        $items = [];

        if (null === $user) {
            return $items;
        }

        $meetings = self::getRegistrantRepository()->meetingsComingSoonRegistrationsForUser($user);

        foreach ($meetings as $registrant) {
            $meeting = $registrant->getMeeting();
            if (!$meeting instanceof Meeting || null === $meeting->getMeetingId()) {
                continue;
            }

            $meetingInfo = $meeting->getMeetingInfoGet();
            if (null === $meetingInfo) {
                continue;
            }

            $items[sprintf(
                $this->get_lang('DateMeetingTitle'),
                $meeting->formattedStartTime,
                $meetingInfo->topic
            )] = $this->getJoinMeetingUrl($meeting);
        }

        return $items;
    }

    public function getJoinMeetingUrl(Meeting $meeting): string
    {
        $url = $this->getPluginWebPath().'join_meeting.php?meetingId='.$meeting->getMeetingId();
        $contextQuery = $this->getMeetingContextQuery($meeting);

        if ('' !== $contextQuery) {
            $url .= '&'.$contextQuery;
        }

        return $url;
    }

    public function getMeetingContextQuery(Meeting $meeting): string
    {
        $course = $meeting->getCourse();
        if (null === $course) {
            return '';
        }

        $sessionId = 0;
        $session = $meeting->getSession();
        if (null !== $session) {
            $sessionId = (int) $session->getId();
        }

        $groupId = 0;
        $group = $meeting->getGroup();
        if (null !== $group) {
            $groupId = (int) $group->getIid();
        }

        return http_build_query([
            'cid' => (int) $course->getId(),
            'sid' => $sessionId,
            'gid' => $groupId,
        ]);
    }

    /**
     * @return RegistrantRepository|EntityRepository
     */
    public static function getRegistrantRepository()
    {
        return Database::getManager()->getRepository(Registrant::class);
    }

    /**
     * Creates this plugin's related tables in the internal database.
     * Installs course fields in all courses.
     *
     * @throws ToolsException
     * @throws \Doctrine\DBAL\Exception
     */
    public function install()
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();

        $tablesExists = $schemaManager->tablesExist(
            [
                'plugin_zoom_meeting',
                'plugin_zoom_meeting_activity',
                'plugin_zoom_recording',
                'plugin_zoom_registrant',
            ]
        );

        if ($tablesExists) {
            return;
        }

        PluginSchemaHelper::create(
            Database::getManager(),
            [
                Database::getManager()->getClassMetadata(Meeting::class),
                Database::getManager()->getClassMetadata(MeetingActivity::class),
                Database::getManager()->getClassMetadata(Recording::class),
                Database::getManager()->getClassMetadata(Registrant::class),
            ]
        );

        $this->install_course_fields_in_all_courses();
    }

    /**
     * Drops this plugins' related tables from the internal database.
     * Uninstalls course fields in all courses().
     */
    public function uninstall()
    {
        // Never touch JWT here. Keep uninstall resilient even if config is broken.
        PluginSchemaHelper::drop(
            Database::getManager(),
            [
                Database::getManager()->getClassMetadata(Meeting::class),
                Database::getManager()->getClassMetadata(MeetingActivity::class),
                Database::getManager()->getClassMetadata(Recording::class),
                Database::getManager()->getClassMetadata(Registrant::class),
            ]
        );
        $this->uninstall_course_fields_in_all_courses();
    }

    /**
     * Generates the search form to include in the meeting list administration page.
     * The form has DatePickers 'start' and 'end' and Checkbox 'reloadRecordingLists'.
     *
     * @return FormValidator the form
     */
    public function getAdminSearchForm()
    {
        $form = new FormValidator('search');
        $form->addHeader($this->get_lang('SearchMeeting'));
        $form->addDatePicker('start', get_lang('Start date'));
        $form->addDatePicker('end', get_lang('End date'));
        $form->addButtonSearch(get_lang('Search'));

        $oneMonth = new DateInterval('P1M');
        if ($form->validate()) {
            try {
                $start = new DateTime($form->getSubmitValue('start'));
            } catch (Exception $exception) {
                $start = new DateTime();
                $start->sub($oneMonth);
            }
            try {
                $end = new DateTime($form->getSubmitValue('end'));
            } catch (Exception $exception) {
                $end = new DateTime();
                $end->add($oneMonth);
            }
        } else {
            $start = new DateTime();
            $start->sub($oneMonth);
            $end = new DateTime();
            $end->add($oneMonth);
        }

        try {
            $form->setDefaults(
                [
                    'start' => $start->format('Y-m-d'),
                    'end'   => $end->format('Y-m-d'),
                ]
            );
        } catch (Exception $exception) {
            error_log(join(':', [__FILE__, __LINE__, $exception]));
        }

        return $form;
    }

    /**
     * Generates a meeting edit form and updates the meeting on validation.
     *
     * @param Meeting $meeting the meeting
     *
     * @throws Exception
     *
     * @return FormValidator
     */
    public function getEditMeetingForm($meeting)
    {
        $meetingInfoGet = $meeting->getMeetingInfoGet();
        $form           = new FormValidator('edit', 'post', $_SERVER['REQUEST_URI']);
        $form->addHeader($this->get_lang('UpdateMeeting'));
        $form->addText('topic', $this->get_lang('Topic'));

        if ($meeting->requiresDateAndDuration()) {
            $startTimeDatePicker = $form->addDateTimePicker('startTime', get_lang('Start Time'));
            $form->setRequired($startTimeDatePicker);
            $durationNumeric = $form->addNumeric('duration', get_lang('Duration (minutes)'));
            $form->setRequired($durationNumeric);
        }

        $form->addTextarea('agenda', get_lang('Agenda'), ['maxlength' => 2000]);
        $form->addButtonUpdate(get_lang('Update'));

        if ($form->validate()) {
            if ($meeting->requiresDateAndDuration()) {
                $meetingInfoGet->start_time = (new DateTime($form->getSubmitValue('startTime')))->format(
                    DateTimeInterface::ISO8601
                );
                $meetingInfoGet->timezone = date_default_timezone_get();
                $meetingInfoGet->duration = (int) $form->getSubmitValue('duration');
            }
            $meetingInfoGet->topic  = $form->getSubmitValue('topic');
            $meetingInfoGet->agenda = $form->getSubmitValue('agenda');

            try {
                $meetingInfoGet->update();
                $meeting->setMeetingInfoGet($meetingInfoGet);
                Database::getManager()->persist($meeting);
                Database::getManager()->flush();

                Display::addFlash(
                    Display::return_message($this->get_lang('MeetingUpdated'), 'confirm')
                );
            } catch (Exception $exception) {
                Display::addFlash(
                    Display::return_message($exception->getMessage(), 'error')
                );
            }
        }

        $defaults = [
            'topic'  => $meetingInfoGet->topic,
            'agenda' => $meetingInfoGet->agenda,
        ];
        if ($meeting->requiresDateAndDuration()) {
            $defaults['startTime'] = $meeting->startDateTime->format('Y-m-d H:i');
            $defaults['duration']  = $meetingInfoGet->duration;
        }
        $form->setDefaults($defaults);

        return $form;
    }

    /**
     * Generates a meeting delete form and deletes the meeting on validation.
     *
     * @param Meeting $meeting
     * @param string  $returnURL where to redirect to on successful deletion
     *
     * @throws Exception
     *
     * @return FormValidator
     */
    public function getDeleteMeetingForm($meeting, $returnURL)
    {
        $id   = $meeting->getMeetingId();
        $contextQuery = $this->getMeetingContextQuery($meeting);
        $form = new FormValidator(
            'delete',
            'post',
            api_get_self().'?meetingId='.$id.('' !== $contextQuery ? '&'.$contextQuery : '')
        );
        $form->protect();
        $form->addButtonDelete($this->get_lang('DeleteMeeting'));

        if ($form->validate()) {
            $this->deleteMeeting($meeting, $returnURL);
        }

        return $form;
    }

    /**
     * @param Meeting $meeting
     * @param string  $returnURL
     *
     * @return false
     */
    public function deleteMeeting($meeting, $returnURL)
    {
        if (null === $meeting) {
            return false;
        }

        $em = Database::getManager();
        try {
            // No need to delete an instant meeting.
            if (\Chamilo\PluginBundle\Zoom\API\Meeting::TYPE_INSTANT != $meeting->getMeetingInfoGet()->type) {
                $meeting->getMeetingInfoGet()->delete();
            }

            $em->remove($meeting);
            $em->flush();

            Display::addFlash(
                Display::return_message($this->get_lang('MeetingDeleted'), 'confirm')
            );
            api_location($returnURL);
        } catch (Exception $exception) {
            $this->handleException($exception);
        }
    }

    /**
     * @param Exception $exception
     */
    public function handleException($exception)
    {
        if (!$exception instanceof Exception) {
            return;
        }

        $message = trim((string) $exception->getMessage());
        $error = json_decode($message);

        if (is_object($error) && isset($error->message) && '' !== trim((string) $error->message)) {
            $message = (string) $error->message;
        }

        if ('' === $message) {
            $message = $this->get_lang('AnErrorOccurred');
        }

        Display::addFlash(
            Display::return_message($message, 'error')
        );
    }

    /**
     * Generates a registrant list update form listing course and session users.
     * Updates the list on validation.
     *
     * @param Meeting $meeting
     *
     * @throws Exception
     *
     * @return FormValidator
     */
    public function getRegisterParticipantForm($meeting)
    {
        $form          = new FormValidator('register', 'post', $_SERVER['REQUEST_URI']);
        $userIdSelect  = $form->addSelect('userIds', $this->get_lang('RegisteredUsers'));
        $userIdSelect->setMultiple(true);
        $form->addButtonSend($this->get_lang('UpdateRegisteredUserList'));

        $users = $meeting->getRegistrableUsers();
        foreach ($users as $user) {
            $userIdSelect->addOption(
                api_get_person_name($user->getFirstname(), $user->getLastname()),
                $user->getId()
            );
        }

        if ($form->validate()) {
            $selectedUserIds = $form->getSubmitValue('userIds');
            $selectedUsers   = [];
            if (!empty($selectedUserIds)) {
                foreach ($users as $user) {
                    if (in_array($user->getId(), $selectedUserIds)) {
                        $selectedUsers[] = $user;
                    }
                }
            }

            try {
                $this->updateRegistrantList($meeting, $selectedUsers);
                Display::addFlash(
                    Display::return_message($this->get_lang('RegisteredUserListWasUpdated'), 'confirm')
                );
            } catch (Exception $exception) {
                Display::addFlash(
                    Display::return_message($exception->getMessage(), 'error')
                );
            }
        }

        $registeredUserIds = [];
        foreach ($meeting->getRegistrants() as $registrant) {
            $registeredUserIds[] = $registrant->getUser()->getId();
        }
        $userIdSelect->setSelected($registeredUserIds);

        return $form;
    }

    /**
     * Generates a form for recording files actions.
     *
     * @param Meeting $meeting
     * @param string  $returnURL
     *
     * @throws Exception
     *
     * @return FormValidator
     */
    public function getFileForm($meeting, $returnURL)
    {
        $form = new FormValidator('fileForm', 'post', $_SERVER['REQUEST_URI']);

        if (!$meeting->getRecordings()->isEmpty()) {
            $fileIdSelect = $form->addSelect('fileIds', get_lang('Files'));
            $fileIdSelect->setMultiple(true);

            $recordingList = $meeting->getRecordings();
            foreach ($recordingList as &$recording) {
                $options    = [];
                $recordings = $recording->getRecordingMeeting()->recording_files;

                foreach ($recordings as $file) {
                    $options[] = [
                        'text'  => sprintf('%s.%s (%s)', $file->recording_type, $file->file_type, $file->file_size),
                        'value' => $file->id,
                    ];
                }

                $fileIdSelect->addOptGroup(
                    $options,
                    sprintf("%s (%s)", $recording->formattedStartTime, $recording->formattedDuration)
                );
            }

            $actions = [];
            if ($meeting->isCourseMeeting()) {
                $actions['CreateLinkInCourse'] = $this->get_lang('CreateLinkInCourse');
                $actions['CopyToCourse']       = $this->get_lang('CopyToCourse');
            }
            $actions['DeleteFile'] = $this->get_lang('DeleteFile');

            $form->addRadio('action', get_lang('Action'), $actions);
            $form->addButtonUpdate($this->get_lang('DoIt'));

            if ($form->validate()) {
                $action = $form->getSubmitValue('action');
                $idList = $form->getSubmitValue('fileIds');

                foreach ($recordingList as $recording) {
                    $recordings = $recording->getRecordingMeeting()->recording_files;

                    foreach ($recordings as $file) {
                        if (in_array($file->id, $idList)) {
                            $name = sprintf(
                                $this->get_lang('XRecordingOfMeetingXFromXDurationXDotX'),
                                $file->recording_type,
                                $meeting->getId(),
                                $recording->formattedStartTime,
                                $recording->formattedDuration,
                                $file->file_type
                            );

                            if ('CreateLinkInCourse' === $action && $meeting->isCourseMeeting()) {
                                try {
                                    $this->createLinkToFileInCourse($meeting, $file, $name);
                                    Display::addFlash(
                                        Display::return_message(
                                            $this->get_lang('LinkToFileWasCreatedInCourse'),
                                            'success'
                                        )
                                    );
                                } catch (Exception $exception) {
                                    Display::addFlash(
                                        Display::return_message($exception->getMessage(), 'error')
                                    );
                                }
                            } elseif ('CopyToCourse' === $action && $meeting->isCourseMeeting()) {
                                try {
                                    $this->copyFileToCourse($meeting, $file, $name);
                                    Display::addFlash(
                                        Display::return_message($this->get_lang('FileWasCopiedToCourse'), 'confirm')
                                    );
                                } catch (Exception $exception) {
                                    Display::addFlash(
                                        Display::return_message($exception->getMessage(), 'error')
                                    );
                                }
                            } elseif ('DeleteFile' === $action) {
                                try {
                                    $name = $file->recording_type;
                                    $file->delete();
                                    Display::addFlash(
                                        Display::return_message($this->get_lang('FileWasDeleted') . ': ' . $name, 'confirm')
                                    );
                                } catch (Exception $exception) {
                                    Display::addFlash(
                                        Display::return_message($exception->getMessage(), 'error')
                                    );
                                }
                            }
                        }
                    }
                }

                api_location($returnURL);
            }
        }

        return $form;
    }

    /**
     * Adds to the meeting course documents a link to a meeting instance recording file.
     *
     * @param Meeting       $meeting
     * @param RecordingFile $file
     * @param string        $name
     *
     * @throws Exception
     */
    public function createLinkToFileInCourse($meeting, $file, $name)
    {
        $course = $meeting->getCourse();
        if (null === $course) {
            throw new Exception('This meeting is not linked to a course');
        }
        $courseInfo = api_get_course_info_by_id($course->getId());
        if (empty($courseInfo)) {
            throw new Exception('This meeting is not linked to a valid course');
        }

        // Implement your cloud link creation here if needed.
        // (Left commented as in original source)
    }

    /**
     * Copies a recording file to a meeting's course.
     *
     * @param Meeting       $meeting
     * @param RecordingFile $file
     * @param string        $name
     *
     * @throws Exception
     */
    public function copyFileToCourse($meeting, $file, $name)
    {
        $course = $meeting->getCourse();
        if (null === $course) {
            throw new Exception('This meeting is not linked to a course');
        }
        $courseInfo = api_get_course_info_by_id($course->getId());
        if (empty($courseInfo)) {
            throw new Exception('This meeting is not linked to a valid course');
        }

        $tmpFile = tmpfile();
        if (false === $tmpFile) {
            throw new Exception('tmpfile() returned false');
        }

        // === NEW: get short-lived JWT on demand (no token in constructor) ===
        $token = $this->getZoomAccessToken();

        $curl = curl_init($file->getFullDownloadURL($token));
        if (false === $curl) {
            throw new Exception('Could not init curl');
        }

        if (!curl_setopt_array(
            $curl,
            [
                CURLOPT_FILE           => $tmpFile,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 10,
                CURLOPT_TIMEOUT        => 120,
            ]
        )) {
            throw new Exception('Could not set curl options');
        }

        if (false === curl_exec($curl)) {
            $err = curl_error($curl);
            throw new Exception("curl_exec failed: " . $err);
        }

        $sessionId = 0;
        $session   = $meeting->getSession();
        if (null !== $session) {
            $sessionId = $session->getId();
        }

        $groupId = 0;
        $group   = $meeting->getGroup();
        if (null !== $group) {
            $groupId = $group->getIid();
        }

        $newPath = null;

        // (Upload to documents tool is left commented as in original code)

        fclose($tmpFile);
        if (false === $newPath) {
            throw new Exception('Could not handle uploaded document');
        }
    }

    /**
     * Generates a form to fast and easily create and start an instant meeting.
     * On validation, create it then redirect to it and exit.
     */
    public function getCreateInstantMeetingForm(
        User $user,
        Course $course,
        CGroup $group = null,
        Session $session = null
    ) {
        $extraUrl = '';
        if (!empty($course)) {
            $extraUrl = api_get_cidreq();
        }

        $form = new FormValidator('createInstantMeetingForm', 'post', api_get_self() . '?' . $extraUrl, '_blank');
        $form->addButton('startButton', $this->get_lang('StartInstantMeeting'), 'video-camera', 'primary');

        if ($form->validate()) {
            try {
                $this->startInstantMeeting($this->get_lang('InstantMeeting'), $user, $course, $group, $session);
            } catch (Exception $exception) {
                Display::addFlash(
                    Display::return_message($exception->getMessage(), 'error')
                );
            }
        }

        return $form;
    }

    /**
     * Generates a form to schedule a meeting.
     * On validation, creates it and redirects to its page.
     *
     * @throws Exception
     */
    public function getScheduleMeetingForm(User $user, Course $course = null, CGroup $group = null, Session $session = null)
    {
        $extraUrl = '';
        if (!empty($course)) {
            $extraUrl = api_get_cidreq();
        }

        $form = new FormValidator('scheduleMeetingForm', 'post', api_get_self() . '?' . $extraUrl);
        $form->addHeader($this->get_lang('ScheduleAMeeting'));

        $startTimeDatePicker = $form->addDateTimePicker('startTime', get_lang('Start Time'));
        $form->setRequired($startTimeDatePicker);

        $form->addText('topic', $this->get_lang('Topic'), true);
        $form->addTextarea('agenda', get_lang('Agenda'), ['maxlength' => 2000]);

        $durationNumeric = $form->addNumeric('duration', get_lang('Duration (minutes)'));
        $form->setRequired($durationNumeric);

        if (null === $course && 'true' === $this->get('enableGlobalConference')) {
            $options = [];
            $options['everyone']          = $this->get_lang('ForEveryone');
            $options['registered_users']  = $this->get_lang('SomeUsers');
            if (!empty($options)) {
                if (1 === count($options)) {
                    $form->addHidden('type', key($options));
                } else {
                    $form->addSelect('type', $this->get_lang('ConferenceType'), $options);
                }
            }
        } else {
            $form->addHidden('type', 'course'); // To course
        }

        $form->addButtonCreate(get_lang('Save'));

        if ($form->validate()) {
            $type = $form->getSubmitValue('type');

            switch ($type) {
                case 'everyone':
                    $user    = null;
                    $group   = null;
                    $course  = null;
                    $session = null;
                    break;

                case 'registered_users':
                    $course  = null;
                    $session = null;
                    break;

                case 'course':
                    $user = null;
                    break;
            }

            try {
                $newMeeting = $this->createScheduleMeeting(
                    $user,
                    $course,
                    $group,
                    $session,
                    new DateTime($form->getSubmitValue('startTime')),
                    $form->getSubmitValue('duration'),
                    $form->getSubmitValue('topic'),
                    $form->getSubmitValue('agenda'),
                    substr(uniqid('z', true), 0, 10)
                );

                Display::addFlash(Display::return_message($this->get_lang('NewMeetingCreated')));

                if ($newMeeting->isCourseMeeting()) {
                    if ('RegisterAllCourseUsers' === $form->getSubmitValue('userRegistration')) {
                        $this->registerAllCourseUsers($newMeeting);
                        Display::addFlash(
                            Display::return_message($this->get_lang('AllCourseUsersWereRegistered'))
                        );
                    } elseif ('RegisterTheseGroupMembers' === $form->getSubmitValue('userRegistration')) {
                        $userIds = [];
                        foreach ($form->getSubmitValue('groupIds') as $groupId) {
                            $userIds = array_unique(array_merge($userIds, GroupManager::get_users($groupId)));
                        }
                        $users = Database::getManager()->getRepository('ChamiloUserBundle:User')->findBy(['id' => $userIds]);
                        $this->registerUsers($newMeeting, $users);
                        Display::addFlash(
                            Display::return_message($this->get_lang('GroupUsersWereRegistered'))
                        );
                    }
                }

                api_location('meeting.php?meetingId=' . $newMeeting->getMeetingId() . '&' . $extraUrl);
            } catch (Exception $exception) {
                Display::addFlash(
                    Display::return_message($exception->getMessage(), 'error')
                );
            }
        } else {
            $form->setDefaults(
                [
                    'duration'        => 60,
                    'userRegistration'=> 'RegisterAllCourseUsers',
                ]
            );
        }

        return $form;
    }

    /**
     * Return the current global meeting (create it if needed).
     *
     * @throws Exception
     */
    public function getGlobalMeeting()
    {
        foreach ($this->getMeetingRepository()->unfinishedGlobalMeetings() as $meeting) {
            return $meeting;
        }

        return $this->createGlobalMeeting();
    }

    /**
     * @return MeetingRepository|EntityRepository
     */
    public static function getMeetingRepository()
    {
        return Database::getManager()->getRepository(Meeting::class);
    }

    /**
     * Returns the URL to enter (start or join) a meeting or null if not possible.
     *
     * @param Meeting $meeting
     *
     * @throws OptimisticLockException
     * @throws Exception
     *
     * @return string|null
     */
    public function getStartOrJoinMeetingURL($meeting)
    {
        $this->refreshMeetingInfo($meeting);

        $meetingInfo = $meeting->getMeetingInfoGet();
        if (null === $meetingInfo) {
            return null;
        }

        $status = (string) ($meetingInfo->status ?? '');
        $userId = api_get_user_id();
        $currentUser = api_get_user_entity($userId);
        if (!$currentUser instanceof User) {
            throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
        }

        $isGlobal = 'true' === $this->get('enableGlobalConference') && $meeting->isGlobalMeeting();

        switch ($status) {
            case 'ended':
            case 'finished':
                if ($this->userIsConferenceManager($meeting)) {
                    return $meetingInfo->start_url;
                }
                break;

            case 'waiting':
                if ($this->userIsConferenceManager($meeting)) {
                    return $meetingInfo->start_url;
                }

                if ($meeting->isCourseMeeting()) {
                    return $this->getCourseMeetingParticipantJoinUrl($meeting, $currentUser, $userId);
                }
                break;

            case 'started':
                if ($currentUser === $meeting->getUser()) {
                    return $meetingInfo->join_url;
                }

                if ($isGlobal) {
                    if (!$meeting->requiresRegistration()) {
                        return $meetingInfo->join_url;
                    }

                    return $this->getRegisteredOrRegisterUser($meeting, $currentUser)->getCreatedRegistration()->join_url;
                }

                if ($meeting->isCourseMeeting()) {
                    // Checked against the MEETING's own course/session (see
                    // userIsConferenceManager()), never userIsCourseConferenceManager(), which
                    // only reflects whatever course the current request happens to be browsing.
                    if ($this->userIsConferenceManager($meeting)) {
                        return $meetingInfo->start_url;
                    }

                    return $this->getCourseMeetingParticipantJoinUrl($meeting, $currentUser, $userId);
                }

                $registrant = $meeting->getRegistrant($currentUser);
                if (null == $registrant) {
                    throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
                }

                return $registrant->getCreatedRegistration()->join_url;
        }

        return null;
    }

    private function refreshMeetingInfo(Meeting $meeting): void
    {
        $meetingId = $meeting->getMeetingId();
        if (empty($meetingId)) {
            return;
        }

        try {
            $meeting->setMeetingInfoGet(MeetingInfoGet::fromId($meetingId));

            $em = Database::getManager();
            $em->persist($meeting);
            $em->flush();
        } catch (\Throwable $exception) {
            // Keep using the local meeting information if Zoom does not answer.
        }
    }

    private function getCourseMeetingParticipantJoinUrl(Meeting $meeting, User $currentUser, int $userId): string
    {
        $meetingInfo = $meeting->getMeetingInfoGet();
        if (null === $meetingInfo) {
            throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
        }

        $course = $meeting->getCourse();
        if (null === $course) {
            throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
        }

        // Checked against the MEETING's own course/session - never api_get_session_id()/
        // api_get_course_id(), which only reflect whatever course the current request happens
        // to be browsing (set once, from the request's original cid/sid, by the legacy
        // global.inc.php bootstrap that already ran before this page's own code).
        $session = $meeting->getSession();
        $sessionId = null !== $session ? (int) $session->getId() : 0;
        $courseCode = $course->getCode();

        if (empty($sessionId)) {
            $isSubscribed = CourseManager::is_user_subscribed_in_course($userId, $courseCode, false);
        } else {
            $isSubscribed = CourseManager::is_user_subscribed_in_course($userId, $courseCode, true, $sessionId);
        }

        if (!$isSubscribed) {
            throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
        }

        if ($meeting->isCourseGroupMeeting()) {
            $isInGroup = GroupManager::isUserInGroup($userId, $meeting->getGroup());
            if (false === $isInGroup) {
                throw new Exception($this->get_lang('YouAreNotRegisteredToThisMeeting'));
            }
        }

        if (
            \Chamilo\PluginBundle\Zoom\API\Meeting::TYPE_INSTANT == $meetingInfo->type
            || !$meeting->requiresRegistration()
        ) {
            return $meetingInfo->join_url;
        }

        return $this->getRegisteredOrRegisterUser($meeting, $currentUser)->getCreatedRegistration()->join_url;
    }


    /**
     * @param Meeting $meeting
     */
    public function userIsConferenceManager($meeting)
    {
        if (null === $meeting) {
            return false;
        }

        if (api_is_platform_admin()) {
            return true;
        }

        if ($meeting->isCourseMeeting()) {
            $course = $meeting->getCourse();
            $courseId = null !== $course ? (int) $course->getId() : 0;
            if (empty($courseId)) {
                return false;
            }

            // Checked explicitly against the MEETING's OWN course - never against
            // api_is_course_admin()'s own ambient default, which only reflects whatever course
            // the current request happens to be browsing (set once, from the request's original
            // cid, by the legacy global.inc.php bootstrap that already ran before this page's own
            // code, so later mutating $_GET/$_REQUEST has no effect on it).
            $userId = (int) api_get_user_id();
            if (CourseManager::isCourseTeacher($userId, $courseId)) {
                return true;
            }

            $session = $meeting->getSession();
            if (null === $session) {
                // A non-session course meeting has no coach to check (only a teacher, above).
                return false;
            }

            // api_is_coach() treats a session id of 0 as "not given" and falls back to the
            // AMBIENT session - never call it without a real, non-zero session id of its own.
            return api_is_coach((int) $session->getId(), $courseId, true, $userId);
        }

        // Personal/global (courseless) meeting: only its owner (or a platform admin, above) may
        // manage it. A global meeting (no user, no course) has no owner, so only an admin can.
        return $meeting->isUserMeeting() && $meeting->getUser()->getId() == api_get_user_id();
    }

    /**
     * Whether the ambient request context (cid/sid/gid, as resolved once by the legacy
     * global.inc.php bootstrap) matches the MEETING's own course/session/group. Authorization
     * never depends on this - userIsConferenceManager() and getCourseMeetingParticipantJoinUrl()
     * check the meeting's own course/session explicitly - but a mismatch is still refused here as
     * defense in depth, and to avoid building breadcrumbs/return URLs from the wrong course.
     */
    public function ambientContextMatchesMeeting(Meeting $meeting): bool
    {
        $course = $meeting->getCourse();
        if (null === $course) {
            return true;
        }

        $session = $meeting->getSession();
        $group = $meeting->getGroup();
        $groupId = 0;
        if (null !== $group) {
            if (method_exists($group, 'getIid')) {
                $groupId = (int) $group->getIid();
            } elseif (method_exists($group, 'getId')) {
                $groupId = (int) $group->getId();
            }
        }

        return api_get_course_int_id() === (int) $course->getId()
            && (int) api_get_session_id() === (null !== $session ? (int) $session->getId() : 0)
            && (int) api_get_group_id() === $groupId;
    }

    /**
     * @return bool
     */
    public function userIsCourseConferenceManager()
    {
        if (api_is_coach() || api_is_platform_admin()) {
            return true;
        }

        if (api_get_course_id() && api_is_course_admin()) {
            return true;
        }

        return false;
    }

    /**
     * Update local recording list from remote Zoom server's version.
     *
     * @param DateTime $startDate
     * @param DateTime $endDate
     *
     * @throws OptimisticLockException
     * @throws Exception
     */
    public function reloadPeriodRecordings($startDate, $endDate)
    {
        $em            = Database::getManager();
        $recordingRepo = $this->getRecordingRepository();
        $meetingRepo   = $this->getMeetingRepository();
        $recordings    = RecordingList::loadPeriodRecordings($startDate, $endDate);

        foreach ($recordings as $recordingMeeting) {
            $recordingEntity = $recordingRepo->findOneBy(['uuid' => $recordingMeeting->uuid]);
            if (null === $recordingEntity) {
                $recordingEntity = new Recording();
                $meeting         = $meetingRepo->findOneBy(['meetingId' => $recordingMeeting->id]);
                if (null === $meeting) {
                    try {
                        $meetingInfoGet = MeetingInfoGet::fromId($recordingMeeting->id);
                    } catch (Exception $exception) {
                        $meetingInfoGet = null; // deleted meeting with recordings
                    }
                    if (null !== $meetingInfoGet) {
                        $meeting = $this->createMeetingFromMeeting(
                            (new Meeting())->setMeetingInfoGet($meetingInfoGet)
                        );
                        $em->persist($meeting);
                    }
                }
                if (null !== $meeting) {
                    $recordingEntity->setMeeting($meeting);
                }
            }
            $recordingEntity->setRecordingMeeting($recordingMeeting);
            $em->persist($recordingEntity);
        }

        $em->flush();
    }

    /**
     * @return RecordingRepository|EntityRepository
     */
    public static function getRecordingRepository()
    {
        return Database::getManager()->getRepository(Recording::class);
    }

    public function getToolbar($returnUrl = '')
    {
        if (!api_is_platform_admin()) {
            return '';
        }

        $actionsLeft = '';
        $back        = '';
        $courseId    = api_get_course_id();

        if (empty($courseId)) {
            $actionsLeft .= Display::url(
                Display::getMdiIcon(ToolIcon::VIDEOCONFERENCE, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, $this->get_lang('Meetings')),
                $this->getPluginWebPath().'meetings.php'
            );
        } else {
            $actionsLeft .= Display::url(
                Display::getMdiIcon(ToolIcon::VIDEOCONFERENCE, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, $this->get_lang('Meetings')),
                $this->getPluginWebPath().'start.php?'.api_get_cidreq()
            );
        }

        if (!empty($returnUrl)) {
            $back = Display::url(
                Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back')),
                $returnUrl
            );
        }

        if (api_is_platform_admin()) {
            $actionsLeft .= Display::url(
                    Display::getMdiIcon(ToolIcon::SETTINGS, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Settings')),
                    api_get_path(WEB_CODE_PATH) . 'admin/configure_plugin.php?plugin=zoom'
                ) . $back;
        }

        return Display::toolbarAction('toolbar', [$actionsLeft]);
    }

    public function getRecordingSetting()
    {
        $recording = (string) $this->get('enableCloudRecording');
        if (in_array($recording, [self::RECORDING_TYPE_LOCAL, self::RECORDING_TYPE_CLOUD], true)) {
            return $recording;
        }
        return self::RECORDING_TYPE_NONE;
    }

    public function hasRecordingAvailable()
    {
        $recording = $this->getRecordingSetting();
        return self::RECORDING_TYPE_NONE !== $recording;
    }

    /**
     * Updates meeting registrants list. Adds the missing registrants and removes the extra.
     *
     * @param Meeting $meeting
     * @param User[]  $users   list of users to be registered
     *
     * @throws Exception
     */
    private function updateRegistrantList($meeting, $users)
    {
        $usersToAdd = [];
        foreach ($users as $user) {
            $found = false;
            foreach ($meeting->getRegistrants() as $registrant) {
                if ($registrant->getUser() === $user) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $usersToAdd[] = $user;
            }
        }

        $registrantsToRemove = [];
        foreach ($meeting->getRegistrants() as $registrant) {
            $found = false;
            foreach ($users as $user) {
                if ($registrant->getUser() === $user) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $registrantsToRemove[] = $registrant;
            }
        }

        $this->registerUsers($meeting, $usersToAdd);
        $this->unregister($meeting, $registrantsToRemove);
    }

    /**
     * Register users to a meeting.
     *
     * @param Meeting $meeting
     * @param User[]  $users
     *
     * @throws OptimisticLockException
     *
     * @return array failed registrations [ user id => errorMessage ]
     */
    private function registerUsers($meeting, $users)
    {
        $failedUsers = [];
        foreach ($users as $user) {
            try {
                $this->registerUser($meeting, $user, false);
            } catch (Exception $exception) {
                $failedUsers[$user->getId()] = $exception->getMessage();
            }
        }
        Database::getManager()->flush();

        return $failedUsers;
    }

    /**
     * @throws Exception
     * @throws OptimisticLockException
     */
    private function getRegisteredOrRegisterUser(Meeting $meeting, User $user): Registrant
    {
        $registrant = $meeting->getRegistrant($user);
        if ($registrant instanceof Registrant) {
            return $registrant;
        }

        return $this->registerUser($meeting, $user);
    }

    /**
     * @throws Exception
     * @throws OptimisticLockException
     */
    private function registerUser(Meeting $meeting, User $user, $andFlush = true)
    {
        if (empty($user->getEmail())) {
            throw new Exception($this->get_lang('CannotRegisterWithoutEmailAddress'));
        }

        $meetingRegistrant = MeetingRegistrant::fromEmailAndFirstName(
            $user->getEmail(),
            $user->getFirstname(),
            $user->getLastname()
        );

        $registrantEntity = (new Registrant())
            ->setMeeting($meeting)
            ->setUser($user)
            ->setMeetingRegistrant($meetingRegistrant)
            ->setCreatedRegistration($meeting->getMeetingInfoGet()->addRegistrant($meetingRegistrant));

        Database::getManager()->persist($registrantEntity);

        if ($andFlush) {
            Database::getManager()->flush($registrantEntity);
        }

        return $registrantEntity;
    }

    /**
     * Removes registrants from a meeting.
     *
     * @param Meeting      $meeting
     * @param Registrant[] $registrants
     *
     * @throws Exception
     */
    private function unregister($meeting, $registrants)
    {
        $meetingRegistrants = [];
        foreach ($registrants as $registrant) {
            $meetingRegistrants[] = $registrant->getMeetingRegistrant();
        }
        $meeting->getMeetingInfoGet()->removeRegistrants($meetingRegistrants);

        $em = Database::getManager();
        foreach ($registrants as $registrant) {
            $em->remove($registrant);
        }
        $em->flush();
    }

    /**
     * Starts a new instant meeting and redirects to its start url.
     *
     * @param string       $topic
     * @param User|null    $user
     * @param Course|null  $course
     * @param CGroup|null  $group
     * @param Session|null $session
     *
     * @throws Exception
     */
    private function startInstantMeeting($topic, $user = null, $course = null, $group = null, $session = null)
    {
        $meetingInfoGet = MeetingInfoGet::fromTopicAndType($topic, MeetingInfoGet::TYPE_INSTANT);
        $meeting = $this->createMeetingFromMeeting(
            (new Meeting())
                ->setMeetingInfoGet($meetingInfoGet)
                ->setUser($user)
                ->setGroup($group)
                ->setCourse($course)
                ->setSession($session)
        );
        api_location($meeting->getMeetingInfoGet()->start_url);
    }

    /**
     * Creates a meeting on Zoom servers and stores it in the local database.
     *
     * @param Meeting $meeting a new, unsaved meeting with at least a type and a topic
     *
     * @throws Exception
     */
    private function createMeetingFromMeeting($meeting)
    {
        $currentUser = api_get_user_entity(api_get_user_id());

        $meeting->getMeetingInfoGet()->settings->contact_email                 = $currentUser->getEmail();
        $meeting->getMeetingInfoGet()->settings->contact_name                  = $currentUser->getFullName();
        $meeting->getMeetingInfoGet()->settings->auto_recording                = $this->getRecordingSetting();
        $meeting->getMeetingInfoGet()->settings->registrants_email_notification= false;

        // Register the Zoom API client before API objects use Client::getInstance().
        $this->getApiClient();

        // Send create to Zoom.
        $createdMeetingInfo = $meeting->getMeetingInfoGet()->create();
        if (empty($createdMeetingInfo->id)) {
            throw new Exception('Zoom API did not return a meeting identifier.');
        }

        $meeting->setMeetingInfoGet($createdMeetingInfo);

        Database::getManager()->persist($meeting);
        Database::getManager()->flush();

        return $meeting;
    }

    /**
     * @throws Exception
     */
    private function createGlobalMeeting()
    {
        $meetingInfoGet = MeetingInfoGet::fromTopicAndType(
            $this->get_lang('GlobalMeeting'),
            MeetingInfoGet::TYPE_SCHEDULED
        );
        $meetingInfoGet->start_time = (new DateTime())->format(DateTimeInterface::ISO8601);
        $meetingInfoGet->duration   = 60;
        $meetingInfoGet->settings->approval_type =
            ('true' === $this->get('enableParticipantRegistration'))
                ? MeetingSettings::APPROVAL_TYPE_AUTOMATICALLY_APPROVE
                : MeetingSettings::APPROVAL_TYPE_NO_REGISTRATION_REQUIRED;

        $meetingInfoGet->settings->participant_video            = true;
        $meetingInfoGet->settings->join_before_host             = true;
        $meetingInfoGet->settings->registrants_email_notification= false;

        return $this->createMeetingFromMeeting((new Meeting())->setMeetingInfoGet($meetingInfoGet));
    }

    /**
     * Schedules a meeting and returns it.
     *
     * @param DateTime $startTime
     * @param int      $duration
     * @param string   $topic
     * @param string   $agenda
     * @param string   $password
     *
     * @throws Exception
     */
    private function createScheduleMeeting(
        User $user = null,
        Course $course = null,
        CGroup $group = null,
        Session $session = null,
        $startTime,
        $duration,
        $topic,
        $agenda,
        $password
    ) {
        $meetingInfoGet = MeetingInfoGet::fromTopicAndType($topic, MeetingInfoGet::TYPE_SCHEDULED);
        $meetingInfoGet->duration = $duration;
        $meetingInfoGet->start_time = $startTime->format(DateTimeInterface::ISO8601);
        $meetingInfoGet->agenda = $agenda;
        $meetingInfoGet->password = $password;
        $meetingInfoGet->settings->approval_type = MeetingSettings::APPROVAL_TYPE_NO_REGISTRATION_REQUIRED;
        if ('true' === $this->get('enableParticipantRegistration')) {
            $meetingInfoGet->settings->approval_type = MeetingSettings::APPROVAL_TYPE_AUTOMATICALLY_APPROVE;
        }

        return $this->createMeetingFromMeeting(
            (new Meeting())
                ->setMeetingInfoGet($meetingInfoGet)
                ->setUser($user)
                ->setCourse($course)
                ->setGroup($group)
                ->setSession($session)
        );
    }

    /**
     * Registers all the course users to a course meeting.
     *
     * @param Meeting $meeting
     *
     * @throws OptimisticLockException
     */
    private function registerAllCourseUsers($meeting)
    {
        $this->registerUsers($meeting, $meeting->getRegistrableUsers());
    }
}
