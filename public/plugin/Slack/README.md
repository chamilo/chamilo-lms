# Slack

Sends Chamilo course notifications and reminders to a Slack workspace. Everything it uses is available on
Slack's free plan: one custom app, an incoming webhook and/or a bot token, and the `chat.postMessage`,
`conversations.open` and `users.lookupByEmail` Web API methods.

## What goes where

| Event | Destination | Condition |
|---|---|---|
| New course announcement | Channel | Sent to every member of an open course, not to a group, not scheduled for later |
| New assignment (with its deadline) | Channel | Published to the whole course, not a group or per-learner assignment |
| New forum thread or reply | Channel | Visible to the whole course (no moderation pending, or once approved), forum published, not in a group |
| Grade saved on a Gradebook evaluation | Direct message to the learner | Evaluation visible; needs the bot token |
| Assignment deadline reminder | Channel | `slack:send-reminders`, N days before the deadline |
| Unfinished course reminder | Direct message to the learner | `slack:send-reminders`, direct course subscription or a course inside a running session, learning paths below 100% and no access in that context for N days |

Content that only some people may see never goes to the channel, and grades never go anywhere but to
the learner. That includes group and per-learner assignments, group forum posts, and anything in a
closed or hidden course (those courses are not visible to learners). Learners are matched to Slack
accounts by e-mail address.

### A channel per course

With a bot token, each course can post its channel messages to a channel of its own: in the course
settings, *Slack* > *Slack channel*, enter the channel ID (the app must be invited to it). A course with
no channel of its own uses the platform channel. The channel messages are the announcements, assignments,
forum posts and deadline reminders of that course. This does not apply to a webhook, which is bound
to the channel chosen when it was created, so the field is only offered when a bot token is set.

Messages are sent after the response has gone to the browser, with short timeouts. A Slack error is
logged and never breaks the user's action.

## Slack app setup

1. Create an app at https://api.slack.com/apps (From scratch) in the workspace.
2. Either or both of:
   - **Incoming Webhooks**: turn on, *Add New Webhook to Workspace*, pick the channel. Copy the URL.
     A webhook always posts to that channel and cannot send direct messages.
   - **OAuth & Permissions**: add the bot token scopes `chat:write`, `im:write`, `users:read`,
     `users:read.email`, install the app, and copy the *Bot User OAuth Token* (`xoxb-...`). Invite the
     app to the channel (`/invite @AppName`) and copy the channel ID (channel details, bottom).
3. In Chamilo, *Administration > Plugins*, install and enable Slack, then fill in the settings.
   With a bot token and a channel ID, course-wide messages go through the bot; otherwise through the
   webhook.

## Keeping the secrets out of the database

The webhook URL and the bot token can be set in `config/plugin.yaml` instead of the form, from
environment variables:

```yaml
parameters:
  plugin_settings:
    default:
      Slack:
        bot_token: '%env(SLACK_BOT_TOKEN)%'
        webhook_url: '%env(SLACK_WEBHOOK_URL)%'
```

Values in `config/plugin.yaml` take precedence over the form. The same file accepts `api_base_url`
(e.g. `https://slack-gov.com/api` for GovSlack). Web API calls go only to `slack.com` or
`slack-gov.com` over HTTPS. The webhook URL must be `https://hooks.slack.com/services/...` or
`https://hooks.slack-gov.com/services/...`. Neither call follows redirects. `allow_custom_endpoints: true`
in that file is the only way to point either at another host, and it is only meant for testing against
a local mock server.

## Reminders

Run once a day, at the same time, for example:

```
0 8 * * * www-data php /var/www/chamilo/bin/console slack:send-reminders
```

Each reminder covers one 24-hour window, so a daily run sends it once. Use `--dry-run -v` to list what
would be sent, and `--limit` to cap the direct messages per run (200 by default). Direct messages are
spaced by about 1.25 seconds to stay within Slack's `users.lookupByEmail` rate limit (Tier 3, 50+ per
minute).
