<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$strings['plugin_title'] = 'Slack';
$strings['plugin_comment'] = 'Envoie des notifications et des rappels de cours vers un espace de travail Slack.';

$strings['webhook_url'] = 'URL du webhook entrant';
$strings['webhook_url_help'] = 'Publie les notifications de cours dans le canal choisi à la création du webhook. Utilisée seulement si aucun jeton de bot et canal ne sont définis. À garder secrète.';
$strings['bot_token'] = 'Jeton du bot';
$strings['bot_token_help'] = 'Bot User OAuth Token (xoxb-...) avec les permissions chat:write, im:write, users:read et users:read.email. Nécessaire pour les messages privés. À garder secret.';
$strings['SecretKept'] = 'Un secret est déjà enregistré. Laissez vide pour le conserver.';
$strings['channel'] = 'Canal';
$strings['channel_help'] = 'Identifiant du canal (ex. C0123456789) pour les notifications de cours avec le jeton du bot. Invitez d\'abord l\'application dans le canal.';
$strings['notify_announcements'] = 'Annonces de cours';
$strings['notify_announcements_help'] = 'Publie dans le canal les nouvelles annonces envoyées à tout le cours.';
$strings['notify_assignments'] = 'Nouveaux travaux';
$strings['notify_assignments_help'] = 'Publie dans le canal les nouveaux travaux, avec leur échéance.';
$strings['notify_forum_posts'] = 'Messages de forum';
$strings['notify_forum_posts_help'] = 'Publie dans le canal les nouveaux sujets et réponses de forum, dès qu\'ils sont visibles.';
$strings['notify_grades'] = 'Notes';
$strings['notify_grades_help'] = 'Envoie un message privé à l\'apprenant quand un enseignant enregistre sa note sur une évaluation visible du cahier de notes. Nécessite le jeton du bot.';
$strings['remind_deadlines'] = 'Rappels d\'échéance des travaux';
$strings['remind_deadlines_help'] = 'Publie un rappel dans le canal avant l\'échéance d\'un travail. Nécessite l\'exécution quotidienne de la commande slack:send-reminders.';
$strings['deadline_days'] = 'Jours avant l\'échéance';
$strings['remind_unfinished_courses'] = 'Rappels de cours non terminés';
$strings['remind_unfinished_courses_help'] = 'Envoie un message privé aux apprenants qui n\'ont pas terminé les parcours d\'un cours et ne l\'ont pas ouvert depuis quelques jours. Nécessite le jeton du bot et la commande slack:send-reminders.';
$strings['inactivity_days'] = 'Jours sans accès avant le rappel';

$strings['NewAnnouncement'] = 'Nouvelle annonce dans %s';
$strings['NewAssignment'] = 'Nouveau travail dans %s';
$strings['NewForumThread'] = 'Nouveau sujet de forum dans %s';
$strings['NewForumReply'] = 'Nouvelle réponse de forum dans %s';
$strings['NewGrade'] = 'Nouvelle note dans %s';
$strings['GradeDetails'] = 'Votre note pour %s : %s';
$strings['DeadlineReminder'] = 'Échéance proche pour un travail dans %s';
$strings['DueOn'] = 'Échéance : %s';
$strings['NoDeadline'] = 'Pas d\'échéance';
$strings['UnfinishedCourseReminder'] = 'Vous n\'avez pas encore terminé %s';
$strings['UnfinishedCourseDetails'] = 'Votre progression : %s %%. Reprenez là où vous vous êtes arrêté.';
$strings['PostedBy'] = 'Publié par %s';
$strings['Open'] = 'Ouvrir';
$strings['OpenCourse'] = 'Ouvrir le cours';
