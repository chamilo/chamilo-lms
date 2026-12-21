<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$strings['plugin_title'] = 'Slack';
$strings['plugin_comment'] = 'Send course notifications and reminders to a Slack workspace.';

$strings['webhook_url'] = 'Incoming webhook URL';
$strings['webhook_url_help'] = 'Posts course-wide notifications to the channel chosen when the webhook was created. Used only when no bot token and channel are set. Keep it secret.';
$strings['bot_token'] = 'Bot token';
$strings['bot_token_help'] = 'Bot User OAuth Token (xoxb-...) with the chat:write, im:write, users:read and users:read.email scopes. Needed for direct messages. Keep it secret.';
$strings['SecretKept'] = 'A secret is already stored. Leave this empty to keep it.';
$strings['channel'] = 'Channel';
$strings['channel_help'] = 'Channel ID (e.g. C0123456789) for course-wide notifications when using the bot token. Invite the app to the channel first.';
$strings['notify_announcements'] = 'Course announcements';
$strings['notify_announcements_help'] = 'Post new announcements sent to the whole course to the channel.';
$strings['notify_assignments'] = 'New assignments';
$strings['notify_assignments_help'] = 'Post new assignments, with their deadline, to the channel.';
$strings['notify_forum_posts'] = 'Forum posts';
$strings['notify_forum_posts_help'] = 'Post new forum threads and replies to the channel, once they are visible.';
$strings['notify_grades'] = 'Grades';
$strings['notify_grades_help'] = 'Send learners a direct message when a teacher saves their score on a visible Gradebook evaluation. Needs the bot token.';
$strings['remind_deadlines'] = 'Assignment deadline reminders';
$strings['remind_deadlines_help'] = 'Post a reminder to the channel before an assignment deadline. Needs the slack:send-reminders command to run daily.';
$strings['deadline_days'] = 'Days before the deadline';
$strings['remind_unfinished_courses'] = 'Unfinished course reminders';
$strings['remind_unfinished_courses_help'] = 'Send a direct message to learners who have not finished the learning paths of a course and have not opened it for some days. Needs the bot token and the slack:send-reminders command.';
$strings['inactivity_days'] = 'Days without access before the reminder';

$strings['NewAnnouncement'] = 'New announcement in %s';
$strings['NewAssignment'] = 'New assignment in %s';
$strings['NewForumThread'] = 'New forum thread in %s';
$strings['NewForumReply'] = 'New forum reply in %s';
$strings['NewGrade'] = 'New grade in %s';
$strings['GradeDetails'] = 'Your score for %s: %s';
$strings['DeadlineReminder'] = 'Assignment due soon in %s';
$strings['DueOn'] = 'Due: %s';
$strings['NoDeadline'] = 'No deadline';
$strings['UnfinishedCourseReminder'] = 'You have not finished %s yet';
$strings['UnfinishedCourseDetails'] = 'Your progress: %s%%. Pick up where you left off.';
$strings['PostedBy'] = 'Posted by %s';
$strings['Open'] = 'Open';
$strings['OpenCourse'] = 'Open the course';
