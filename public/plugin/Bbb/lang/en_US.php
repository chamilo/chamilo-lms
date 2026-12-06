<?php
/* License: see /license.txt */
// Needed in order to show the plugin title
$strings['plugin_title'] = "Videoconference";
$strings['plugin_comment'] = "Add a videoconference room in a Chamilo course using BigBlueButton (BBB)";

$strings['Videoconference'] = "Videoconference";
$strings['MeetingOpened'] = "Meeting opened";
$strings['MeetingClosed'] = "Meeting closed";
$strings['MeetingClosedComment'] = "If you have asked for your sessions to be recorded, the recording will be available in the list below when it has been completely generated.";
$strings['CloseMeeting'] = "Close meeting";

$strings['VideoConferenceXCourseX'] = "Videoconference #%s course %s";
$strings['VideoConferenceAddedToTheCalendar'] = "Videoconference added to the calendar";
$strings['VideoConferenceAddedToTheLinkTool'] = "Videoconference added to the link tool";

$strings['GoToTheVideoConference'] = "Go to the videoconference";

$strings['Records'] = "Recording";
$strings['Meeting'] = "Meeting";

$strings['ViewRecord'] = "View recording";
$strings['CopyToLinkTool'] = "Copy to link tool";

$strings['EnterConference'] = "Enter the videoconference";
$strings['RecordList'] = "Recording list";
$strings['ServerIsNotRunning'] = "Videoconference server is not running";
$strings['ServerIsNotConfigured'] = "Videoconference server is not configured";

$strings['XUsersOnLine'] = "%s user(s) online";

$strings['host'] = 'BigBlueButton host';
$strings['host_help'] = 'This is the name of the server where your BigBlueButton server is running.
Might be localhost, an IP address (e.g. http://192.168.13.54) or a domain name (e.g. http://my.video.com).';

$strings['salt'] = 'BigBlueButton salt';
$strings['salt_help'] = 'This is the security key of your BigBlueButton server, which will allow your server to authentify the Chamilo installation. Refer to the BigBlueButton documentation to locate it. Try bbb-conf --salt';

$strings['big_blue_button_welcome_message'] = 'Welcome message';
$strings['enable_global_conference'] = 'Enable global conference';
$strings['enable_global_conference_per_user'] = 'Enable global conference per user';
$strings['enable_conference_in_course_groups'] = 'Enable conference in course groups';
$strings['enable_global_conference_link'] = 'Enable the link to the global conference in the homepage';
$strings['disable_download_conference_link'] = 'Disable download conference';
$strings['big_blue_button_record_and_store'] = 'Record and store sessions';
$strings['bbb_enable_conference_in_groups'] = 'Allow conference in groups';
$strings['plugin_tool_bbb'] = 'Video';
$strings['ThereAreNotRecordingsForTheMeetings'] = 'There are not recording for the meeting sessions';
$strings['NoRecording'] = 'No recording';
$strings['ClickToContinue'] = 'Click to continue';
$strings['NoGroup'] = 'No group';
$strings['UrlMeetingToShare'] = 'URL to share';
$strings['AdminView'] = 'View for administrators';
$strings['max_users_limit'] = 'Max users limit';
$strings['max_users_limit_help'] = 'Set this to the maximum number of users you want to allow by course or session-course. Leave empty or set to 0 to disable this limit.';
$strings['MaxXUsersWarning'] = 'This conference room has a maximum number of %s simultaneous users.';
$strings['MaxXUsersReached'] = 'The limit of %s simultaneous users has been reached for this conference room. Please wait for one seat to be freed or for another conference to start in order to join.';
$strings['MaxXUsersReachedManager'] = 'The limit of %s simultaneous users has been reached for this conference room. To increase this limit, please contact the platform administrator.';
$strings['MaxUsersInConferenceRoom'] = 'Max simultaneous users in a conference room';
$strings['global_conference_allow_roles'] = "Global conference link only visible for these user roles";
$strings['CreatedAt'] = 'Created at';
$strings['allow_regenerate_recording'] = 'Allow regenerate recording';
$strings['bbb_force_record_generation'] = 'Force record generation at the end of the meeting';
$strings['disable_course_settings'] = 'Disable course settings';
$strings['UpdateAllCourses'] = 'Update all courses';
$strings['UpdateAllCourseSettings'] = 'Update all course settings';
$strings['ThisWillUpdateAllSettingsInAllCourses'] = 'This will update at once all your course settings.';
$strings['ThereIsNoVideoConferenceActive'] = 'There is no videoconference currently active';
$strings['RoomClosed'] = 'Room closed';
$strings['RoomClosedComment'] = ' ';
$strings['meeting_duration'] = 'Meeting duration (in minutes)';
$strings['big_blue_button_students_start_conference_in_groups'] = 'Allow students to start conference in their groups.';
$strings['hide_conference_link'] = 'Hide conference link in course tool';
$strings['hide_conference_link_comment'] = 'Show or hide a block with a link to the videoconference next to the join button, to allow users to copy it and paste it in another browser window or invite others. Authentication will still be necessary to access non-public conferences.';
$strings['delete_recordings_on_course_delete'] = 'Delete recordings when course is removed';
$strings['defaultVisibilityInCourseHomepage'] = 'Default visibility in course home page';
$strings['ViewActivityDashboard'] = 'View activity dashboard';
$strings['Participants'] = 'Participants';
$strings['CountUsers'] = 'Count users';
$strings['Review meetings, recordings and available actions.'] = 'Review meetings, recordings and available actions.';
$strings['Select the PDF or PPTX files you want to pre-load as slides for the conference.'] = 'Select the PDF or PPTX files you want to pre-load as slides for the conference.';
$strings['Max total: %d MB'] = 'Max total: %d MB';
$strings['Pre-upload Documents'] = 'Pre-upload Documents';
$strings['No documents found'] = 'No documents found';
$strings['Failed to load documents'] = 'Failed to load documents';
$strings['No meetings or recordings are available yet.'] = 'No meetings or recordings are available yet.';
$strings['Share the conference link with allowed participants.'] = 'Share the conference link with allowed participants.';
$strings['presentation'] = 'Presentation';
$strings['video'] = 'Video';
$strings['WebhooksDashboard'] = 'Webhooks Dashboard (Global)';
$strings['MeetingTitleContains'] = 'Meeting title contains';
$strings['FromUTC'] = 'From (UTC)';
$strings['ToUTC'] = 'To (UTC)';
$strings['OnlyOnlineRows'] = 'Only online rows';
$strings['AllMeetings'] = 'All meetings';
$strings['Apply'] = 'Apply';
$strings['ExportCSV'] = 'Export CSV';
$strings['AutoRefresh10s'] = 'Auto-refresh (10s)';
$strings['ActiveMeetings'] = 'Active meetings';
$strings['ConnectedNow'] = 'Connected now';
$strings['JoinsToday'] = 'Joins today';
$strings['Events24h'] = 'Events (24h)';
$strings['OnlineTime'] = 'Online time';
$strings['Conversation'] = 'Conversation';
$strings['CameraShare'] = 'Camera share';
$strings['Messages'] = 'Messages';
$strings['Reactions'] = 'Reactions';
$strings['Hands'] = 'Hands';
$strings['Results'] = 'Results';
$strings['Status'] = 'Status';
$strings['Joined'] = 'Joined';
$strings['Last'] = 'Last';
$strings['Running'] = 'Running';
$strings['Finished'] = 'Finished';
$strings['UsersColon'] = 'Users:';
$strings['OnlineColon'] = 'Online:';
$strings['TalkColon'] = 'Talk:';
$strings['CameraColon'] = 'Camera:';
$strings['Updated'] = 'Updated';
$strings['FirstJoin'] = 'First join';
$strings['LastSeen'] = 'Last seen';
$strings['Totals'] = 'Totals';
$strings['Talking'] = 'Talking';
$strings['User'] = 'User';

$strings['AdvancedCourseSettings'] = 'Advanced course settings';
$strings['CourseDefaultsHelp'] = 'Save defaults without rewriting existing course values, or explicitly apply them to courses linked exclusively to this portal. Shared courses are not rewritten.';
$strings['LockedCourseDefaultsHelp'] = 'Course settings are disabled. The portal settings take effect immediately, including for shared courses in this portal.';
$strings['ConfiguredByDeployment'] = 'Configured by deployment';
$strings['CourseDefaultsAction'] = 'Action';
$strings['SaveCourseDefaults'] = 'Save defaults only';
$strings['SaveAndApplyCourseDefaults'] = 'Save and overwrite existing course settings';
$strings['CourseDefaultsApplied'] = 'Defaults saved and applied to %d courses.';
$strings['CourseDefaultsSaved'] = 'Course defaults saved.';
$strings['CourseDefaultsInvalid'] = 'The course defaults could not be saved. Check the selected values and plugin status.';

$strings['LearningAnalytics'] = 'Learning analytics';
$strings['AnalyticsManualSource'] = 'Manually imported BBB post-events report. This is not a live dashboard or a verified attendance record.';
$strings['AnalyticsNoReport'] = 'No learning analytics report has been imported for this meeting.';
$strings['AnalyticsImportHelp'] = 'Upload the original BBB analytics callback JSON for this closed meeting (maximum 5 MB). Importing again replaces the previous report.';
$strings['AnalyticsImport'] = 'Import analytics JSON';
$strings['AnalyticsRemove'] = 'Remove imported report';
$strings['AnalyticsImported'] = 'Analytics report saved.';
$strings['AnalyticsRemoved'] = 'Analytics report removed.';
$strings['AnalyticsInvalid'] = 'Invalid analytics file, meeting identifiers or report format.';
$strings['AnalyticsMissingIds'] = 'This meeting has no stored BBB internal identifier. Import is not available.';
$strings['AnalyticsImportedAt'] = 'Imported at (UTC)';
$strings['AnalyticsDuration'] = 'Duration (seconds)';
$strings['AnalyticsModerator'] = 'Moderator';
$strings['AnalyticsTalkEvents'] = 'Talk events';
$strings['AnalyticsPollVotes'] = 'Poll votes';
$strings['AnalyticsTalkSeconds'] = 'Talk time (seconds)';
$strings['AnalyticsAttendee'] = 'Attendee name from BBB';
$strings['AnalyticsUnavailable'] = 'Unavailable metrics are shown as —.';
$strings['AnalyticsExport'] = 'Download analytics JSON';
$strings['AnalyticsManualOnly'] = 'Only a platform administrator can import or remove reports.';
$strings['AnalyticsConfirmRemove'] = 'Confirm removal of the imported report';
