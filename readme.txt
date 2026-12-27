=== Sitekeel Pro ===
Contributors: lukystile
Requires at least: 6.3
Tested up to: 7.2
Stable tag: 1.2.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

CSV export, alerts by email, Slack, Microsoft Teams or webhook, a daily digest, and one timeline for a whole multisite network, for Sitekeel.

== Description ==

Sitekeel Pro extends the free Sitekeel plugin, which must be installed and active.

* **CSV export.** Download exactly the changes you are looking at - filtered by search, item, source, period or "important only" - for an audit, a client report or a spreadsheet.
* **Email alerts.** Get an email when something important happens: a plugin is deactivated, the theme switches, a Heralda bar is turned off, a ProofBlocks banner disappears from a live page, a product goes offline or out of stock, a price changes, an AI agent changes something. Choose which changes you care about. Alerts are grouped: at most one message every ten minutes.
* **Slack, Microsoft Teams and webhooks.** Send alerts to a Slack channel (incoming webhook), a Teams channel (a Teams workflow or an older incoming webhook), or any HTTPS address as JSON for your own automations, signed with a secret if you set one. Each channel shows whether its last message got through.
* **Daily digest.** Every morning at about 08:00 site time, the previous day's changes in one message, important ones first. Days without changes send nothing. Choose per channel whether it gets alerts, the digest, or both.
* **All sites of a network in one timeline.** On a WordPress multisite, **Network Admin → Sitekeel** shows what changed anywhere, newest first, with search and filters by site, source and period. Export one site or all of them as CSV; every row names its site. Only network administrators see it. Needs Sitekeel 1.2.0 or newer.

== External services ==

Email alerts and digests are sent with your site's own email setup (wp_mail).

Only if you enter an address for them, alerts and digests are posted to:

* **Slack**, at the incoming webhook URL you enter (hooks.slack.com). Slack's terms: https://slack.com/terms-of-service, privacy policy: https://slack.com/trust/privacy/privacy-policy
* **Microsoft Teams**, at the workflow or webhook URL you enter. Microsoft's terms: https://www.microsoft.com/servicesagreement, privacy statement: https://privacy.microsoft.com/privacystatement
* **Your own webhook**, at the HTTPS address you enter.

What is sent: the site name and address, the text of each change as shown in the timeline (for example a product name and its old and new price), and for the webhook also each change's type, object ID and details. Nothing is sent until you enter an address and tick what it should receive.

Licensing and updates are handled by Freemius once the plugin is activated with a license.

== Installation ==

1. Install and activate the free **Sitekeel** plugin.
2. Upload and activate **Sitekeel Pro**.
3. Open **Sitekeel → Alerts**, enter an email address, a Slack or Teams webhook URL or your own webhook, and tick which channel gets alerts and which gets the daily digest. How long changes are kept is set in the free plugin, under **Sitekeel → Settings**.

== Frequently Asked Questions ==

= How do I get a Slack webhook URL? =

In Slack, create an app for your workspace, turn on Incoming Webhooks and add a webhook to the channel you want. Paste the URL that starts with https://hooks.slack.com/ into Sitekeel → Alerts.

= How do I connect Microsoft Teams? =

In the Teams channel, open Workflows and choose the template "Send webhook alerts to a channel". Paste the URL it gives you into Sitekeel → Alerts. Older incoming webhook URLs also work while Microsoft still accepts them.

= How do I check that a webhook request really came from my site? =

Set a secret. Each request then carries an X-Sitekeel-Signature header with sha256= followed by the HMAC-SHA256 of the raw request body, made with your secret. Compute the same on your side and compare.

== Changelog ==

= 1.2.0 =
* New: one timeline for all sites of a multisite network, under Network Admin → Sitekeel, with CSV export of one site or all of them. Needs Sitekeel 1.2.0.
* New: the CSV export follows Sitekeel 1.2's search and item filters.
* Fix: on a multisite network, an important change made to another site in the same request was queued for alerts on the wrong site.

= 1.1.0 =
* New: Slack, Microsoft Teams and webhook channels for alerts, next to email. Several email addresses can be entered.
* New: daily digest of the previous day's changes, per channel, skipped on days without changes.
* New: test button that sends to every channel, and the result of each channel's last message.
* Alert choices saved in 1.0 are kept; important changes added in Sitekeel 1.1 are switched on until you switch them off.

= 1.0.0 =
* First release: CSV export, email alerts for important changes.
