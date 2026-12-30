=== Mailhouse ===
Contributors: mailhouse
Tags: smtp, newsletter, email log, mailing list, email
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.14.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reliable email delivery over SMTP or a mail API, with a searchable log -- plus a
self-hosted newsletter with opt-in forms, broadcasts and automations.

== Description ==

Mailhouse covers the whole path an email takes: writing it, and getting it off
the server. Those two jobs are usually split across a newsletter plugin and an
SMTP plugin, and the seam between them is where sites quietly break.

**Delivery**

* Send through SMTP, SendGrid, Mailgun, Brevo, Postmark, Resend, Amazon SES, Mailjet, SparkPost, SMTP2GO, Elastic Email, MailerSend, Zoho ZeptoMail or Mailchimp Transactional, with an optional backup transport.
* One branded design (logo, colours, footer, social links) for every email the site sends.
* New post notifications, one per post or as a daily or weekly digest.
* Force the From address and name so every plugin on the site sends as you.
* A log of every message, with the transport's own error text when one fails.
* Resend a failed message, or get an email when delivery starts failing.
* Credentials encrypted at rest, or defined as constants in wp-config.php.
* A test send that reports exactly what came back.
* Bounce and complaint callbacks from SendGrid, Mailgun, Brevo, Postmark, Resend, Amazon SES, Bird, SparkPost, MailChannels, Mailjet and Mailchimp Transactional, so dead addresses retire themselves.

**Newsletter**

* A self-hosted list with double opt-in, tags and custom fields.
* Signup forms as a shortcode or a block. They work without JavaScript.
* Broadcasts written in the post editor and sent from a queue in batches.
* Automatic confirmation, welcome and new-post emails.
* One-click unsubscribe (RFC 8058) and a preferences page for subscribers.
* Open and click tracking, off by default and clearly labelled.
* CSV import and export, and importers for Noptin and WP Mail SMTP.

**Mailhouse Central (optional)**

* Connect the site to Mailhouse Central to run several sites' lists and
  newsletters from one dashboard.
* The site keeps its own list, consent and mail passwords. Central gets a copy
  of the list, and newsletters written there are sent by the site itself,
  through its own transport.
* Read-only until you allow changes, from Central or with a constant in
  wp-config.php. Disconnecting leaves the site exactly as it was.

**Privacy**

Nothing is sent anywhere except through the mail transport you configure, and,
only if you connect the site, to the Mailhouse Central you connected it to. No
analytics, no upsell notices, no phoning home. Tracking is opt-in. Message
bodies are not logged unless you ask for it, so password resets and receipts do
not sit in the database.

== Installation ==

1. Upload the plugin and activate it.
2. Go to Mailhouse -> Settings -> Delivery and choose a transport.
3. Go to Mailhouse -> Tools and send a test email.
4. Add `[mailhouse_form]` to a page, or use the Newsletter form block.

Updates look after themselves from 1.4.0 onwards: new versions show up on the
Plugins screen like any other plugin's and install with one click.

== Frequently Asked Questions ==

= How do updates work? =

Mailhouse is not on the wordpress.org directory, so it reports its own updates
from its releases on GitHub. A new version appears on the Plugins and Updates
screens with its release notes and installs with one click, and WordPress's
own plugin auto-update toggle works on it like any other plugin.

Only a signed release installs. Each release is signed with a key kept away
from GitHub, and the plugin compares every file of the download with what was
signed before WordPress installs it; anything missing, added, changed or
unsigned is refused, and the site is left exactly as it was.

Nothing is sent anywhere. The check is a read of the public releases list, no
site data goes with it, and it runs on WordPress's existing twice-daily
schedule. The plugin's row has a "Check for updates" link if you would rather
not wait, and Mailhouse -> Tools -> Status says where the last check got to.

Versions before 1.4.0 had no update mechanism at all, so getting to 1.4.0 is a
manual step: download the zip from the releases page and upload it under
Plugins -> Add New -> Upload Plugin. WordPress will spot the existing copy and
offer to replace it. Settings, subscribers and the log are untouched.

= Can it replace both my newsletter plugin and my SMTP plugin? =

That is what it is for. The Tools screen detects Noptin and WP Mail SMTP and
imports the subscribers and the delivery settings. Deactivate the old plugins
afterwards -- two plugins reconfiguring PHPMailer is a coin toss over which one
wins.

= Will it send 10,000 emails? =

It will, at the speed you set under Newsletter -> Sending -- so many a second,
a minute or an hour, never more and spread out evenly -- from a queue that
survives a timeout. Whether they arrive is down to the transport
and your domain's SPF, DKIM and DMARC records; no plugin can substitute for
those.

= Where are my SMTP credentials stored? =

Encrypted in the options table, using the site's own salts. For anything
shared or backed up, define MAILHOUSE_SMTP_PASS (or the matching constant for
your provider) in wp-config.php instead, and leave the field empty.

= Does deleting the plugin delete my list? =

No. That is off by default and has to be switched on under Settings ->
Advanced before uninstalling.

== Screenshots ==

1. The dashboard: a chosen period with its figures, charts, newsletters and activity, and delivery health.
2. Delivery settings, with the fields for the selected transport.
3. The email log, and one message in full.
4. Writing a broadcast, with recipients and merge tags alongside.

== Changelog ==

= 1.14.0 (2026-12-30) =
Schema 1.14.0: a new table, mailhouse_list_recipients; the queue gains guest_id, and its unique key becomes (campaign, subscriber, list recipient, round).

* Added: campaigns to Mailhouse Central's Central lists (campaigns.central_lists.v1).
  The centre can send a campaign through this site to people on one of its
  lists who are not this site's subscribers. They are never added to this
  site's list and get nothing else from it; their unsubscribe link and the
  one-click List-Unsubscribe header are the centre's, so leaving takes them
  off the list whichever website sent it. Anybody this site holds as
  unsubscribed or bounced is not written to. What the site is given about
  them is deleted once the campaign is over and reported. The centre can
  withdraw a message before it goes (campaign.withdraw).
* Added: Settings, Central, "Campaigns to Central lists": allowed unless the
  administrator refuses (or MAILHOUSE_CENTRAL_NO_LISTS in wp-config.php, or
  the mailhouse_central_lists_allowed filter). Refusing calls off any such
  campaign not yet finished.
* Changed: the site keeps the address the centre gives for itself when it
  registers, to recognise the centre's own links.

= 1.13.0 (2026-12-30) =
No schema change.

* Added: bounce and complaint handling for Amazon SES (through Amazon SNS),
  Bird, SparkPost, MailChannels, Mailjet and Mailchimp Transactional (Mandrill).
  Each has its own endpoint under Settings, Log & alerts, Bounces and
  complaints. A hard bounce retires the address, a soft bounce counts towards
  the limit, a complaint unsubscribes and a delivery clears the count, as for
  the other providers. Blocks that are not the address's fault (spam filters,
  content, policy, a refused relay) change nothing. A provider refusing to
  send to an address on its own suppression list is read by its reason.
* Added: signatures are checked for every provider that offers one, and its
  reports refused until it is set up: Bird (its signing secret), Mailchimp
  Transactional (its webhook key) and Amazon SES (Amazon's certificate, plus
  the SNS topic, which must be named). The SNS subscription is confirmed by
  itself, only for a named topic and only at an SNS address. MailChannels
  signs with its own published key, checked with no setting. Mailjet and
  SparkPost cannot sign and rely on the URL key.
* Added: a site sending by SMTP to one of these providers' servers is shown
  that provider's endpoint and keys. MailChannels does not report mail sent
  by SMTP, and the settings and status page say so.
* Changed: the SES, Mailjet, SparkPost and Mailchimp Transactional transports
  now show their bounce endpoint. Brevo, Mailgun, Postmark, Resend and
  SendGrid behave as before.

= 1.12.1 (2026-12-29) =
No schema change.

* Fixed: with WP_DEBUG on, an email's report printed a PHP deprecation
  (strip_tags() in wp-admin/admin-header.php) and two "headers already sent"
  warnings at the top of the page. The report has no menu item, so WordPress
  found no title for it. The old Tags and Tools addresses from before 1.8.0
  had the same problem when they were shown rather than redirected. Each now
  has its title. Present since 1.8.0.

= 1.12.0 (2026-12-29) =
Resend a sent email. Schema change: 1.12.0 (adds `send_round` to the queue and
widens its unique key; the upgrade runs by itself).

* New: a newsletter or post notification that has finished sending can be sent
  again -- Resend in the Emails list, Resend... in its Sending panel, or Send it
  again on its report. Choose only the people who have not got it (failed or
  skipped, or subscribed now and never sent it) or everybody on the list. The
  page says how many each choice reaches and asks before sending; sending to
  everybody again also needs a box ticked saying how many will get it twice.
* New: sending to everybody again is a send of its own with its own report.
  The first send's opens, clicks and report stay as they were.
* New: only people subscribed now are reached, never the unconfirmed,
  unsubscribed or bounced. A resend goes through the queue at the site's
  sending speed. Clicking twice sends it once.
* New: the report and the Emails list say why the rest did not get it: failed
  (with the transport's reason), skipped, not confirmed, unsubscribed, bounced,
  outside the tag, or joined after it was sent.
* New: a failed message keeps what the transport said, instead of "See the
  email log".
* Campaigns from Mailhouse Central cannot be resent here; their report says so.

= 1.11.0 (2026-12-29) =
Choose the sending speed per second, per minute or per hour. No schema change.

* New: Settings > Newsletter > Sending takes a number and a unit -- emails per
  second, per minute or per hour -- in place of "Emails per minute". A site
  that already has a number keeps it, per minute, so nothing changes until the
  unit is changed.
* New: the speed is kept, not only labelled. It is never exceeded in any one
  second, minute or hour, wherever the window falls, and the emails are spread
  out: per second one at a time at an even distance, never in a burst; per hour
  a share every minute rather than all at the top of the hour. Every email
  handed to the transport counts, Mailhouse Central's campaigns, confirmations
  and welcome emails included; one skipped because its subscriber has left does
  not.
* New: under the field the page says what the speed comes to a minute, an hour
  and a day, and says when this site cannot reach it -- the queue runs once a
  minute for about 20 seconds, and the page knows from recent sends how long
  each email takes. Tools > Status shows the speed too.
* Changed: a run kicked off between the minute's runs (a campaign being queued
  starts one) used to send another full batch inside the same minute. It now
  sends only what the speed allows.
* Changed: two runs of the queue can no longer overlap. A database lock keeps
  the second out, as the claim already kept it from sending the same email.

= 1.10.0 (2026-12-25) =
Convert the plugin's tables to InnoDB from Settings > Central. No schema change.

* New: when the check "The plugin's database tables use InnoDB" fails, a
  Convert tables button beside it switches Mailhouse's own tables that are not
  InnoDB yet, and no other table. It does not start while a newsletter is being
  sent or on a server without InnoDB, and the queue waits while it runs. Each
  table's engine and row count are checked afterwards. A table that fails is
  named and left as it was, the others are converted, and pressing again
  finishes the job. Large sites are done over several requests. The result is
  written in the connection log.
* Changed: the InnoDB check now covers all eight tables; before, it skipped
  the inbox and remote_campaigns tables. It names each table that fails.
* Changed: new tables are created as InnoDB wherever the server offers it,
  even when the server's default is MyISAM.

= 1.9.0 (2026-12-25) =
A connection log for Mailhouse Central. No schema change.

* New: a connection log for Mailhouse Central on Settings > Central, shown
  whether or not the site is connected. It records failed checks, connect
  attempts, scheduled reports and syncs, and successful connects, disconnects
  and recoveries, with the time, the Central address, the error or HTTP status
  and how long it took. For a timeout or refused connection it adds the address
  the name resolved to and what to check. Repeats are counted on one entry and
  the newest 50 are kept. Buttons to copy it for support and to clear it.
  Tokens, keys, signatures and subscriber details are never stored. Kept in the
  `mailhouse_central_log` option (not autoloaded), separate from the Email log,
  and removed on uninstall with the plugin's other data.

= 1.8.0 (2026-12-24) =
A new dashboard, a report for every email, and a shorter menu. Schema 1.8.0:
updating adds columns and indexes to the subscriber and queue tables.

* New: the dashboard has a period (7, 30 or 90 days, or your own dates),
  grouping by day, week or month, and a comparison with the period before.
  Headline figures, subscriber growth and email activity charts (each with a
  table of the same numbers), recent newsletters, recent activity, top signup
  sources and the most engaged subscribers. Delivery health and the queue sit
  in one strip at the top, worst first.
* New: a report for each email: totals, opens and clicks over time, and who
  opened, clicked, bounced, unsubscribed or could not be reached.
* New: a subscriber's page lists the emails they were sent and what they did
  with each.
* Changed: the menu is Dashboard, Emails, Subscribers, Email log and Settings.
  Tags is a tab of Subscribers and Tools a tab of Settings. The old addresses
  still work and lead there. Emails has Newsletters and Automated views.
* Changed: with open or click tracking off, Mailhouse says so where a rate
  would be, rather than showing 0%.
* New: an unsubscribe from an email's link, the inbox's button or a spam
  report is put down to the last email the person was sent in the 30 days
  before. A provider's bounce or complaint is written beside the message it is
  about, for this site's own newsletters as well as Mailhouse Central's.
  Subscribers retired as undeliverable get a date; for those retired before
  this update it is taken from when their record last changed.


= 1.7.1 =
Security fixes. Two need something from the site owner: read the first two.

* Changed: Mailgun, Resend and SendGrid bounce reports must now be signed.
  Until that provider's signing key is set under Settings -> Log & alerts,
  their callbacks are refused. Mailhouse's screens warn while the key for the
  transport in use is missing; once reports are actually turned away, a
  notice on every admin screen says which key to set (with failure alerts on,
  the alert address is also emailed, once a day). Before, without a key, anyone who learned the callback URL
  could mark subscribers as bounced. Brevo and Postmark cannot sign and are
  unchanged.
* Changed: changing the SMTP host, port, encryption, TLS upgrade or username
  needs the SMTP password typed again in the same save, so a hijacked admin
  session cannot send the saved password to another server.
* Fixed: confirmation and unsubscribe links acted on a plain GET, so a mail
  scanner opening every link could confirm or unsubscribe people. The link now
  opens a page with a button that does it. One-click unsubscribe from the
  inbox (RFC 8058) still works at once. The "Ask for confirmation before
  unsubscribing" setting is gone: the button is always there.
* Fixed: the signup form's timing check was skipped when its time field was
  missing, and the time was not signed. It is now signed and required; forms
  on cached pages keep working. Purge the page cache after updating so
  visitors without JavaScript are not asked to reload.
* New: an optional CAPTCHA on signup forms -- Cloudflare Turnstile, hCaptcha
  or reCAPTCHA v2 -- under Settings -> Signups -> Spam protection.
* Fixed: the email log kept subscriber keys from links on sites with plain
  permalinks (?mailhouse_action=...&mailhouse_key=...), and from links in
  saved message bodies and errors in either form. Keys are now redacted
  everywhere in the log, in every encoding, and entries already logged are
  cleaned on update. Resend from the log fills the recipient's own links back
  in.
* Fixed: a provider's error text was stored as it arrived. Any saved API key
  or password it repeats is now replaced with [secret] in the log, the
  failure alert, the test-send answer, the debug log and send records.
* Fixed: a personal data erasure removed the subscriber but left their address
  in the email log and the send records, while telling WordPress nothing was
  retained. Those are now cleared too, including for someone who was never a
  subscriber.
* Fixed: "Open a preview" on the Email design tab led to an empty page. Its
  handler was never registered (since 1.1.0).

= 1.7.0 =
Sites can now connect to Mailhouse Central. Nothing changes on a site that is
not connected, apart from the importer fix below.

* New: connect to Mailhouse Central under Mailhouse -> Settings -> Central, with a
  one-time token from the Central dashboard. The site reports in every minute,
  sends Central a copy of its list and every change to it, and carries out
  what Central asks: adding or updating subscribers, tags and unsubscribes,
  and sending newsletters written at Central through the site's own transport.
* A connected site is read-only to Central until changes are allowed, there or
  with MAILHOUSE_CENTRAL_READ_ONLY in wp-config.php. Nobody who unsubscribed
  can be put back on the list from Central.
* Central is told what became of each message it asked for: accepted,
  refused, bounced, or unknown. A send that may or may not have gone out is
  never retried automatically.
* Every request between the site and Central is signed. The site's key and
  Central's keys can be replaced without reconnecting.
* Updates are signed. A site installs no new version unless it is signed with
  a key pinned in the version it runs, and every file in the download matches
  what was signed.
* Fixed: the Noptin importer brought everybody who had ever confirmed across
  as subscribed on Noptin 2.0 and later, including people who had
  unsubscribed, bounced or complained. It now reads Noptin's status column.
* Fixed: the CSV import's "Pending" option said it would send confirmation
  emails, but it never did. It now says they are asked to confirm later, from
  the Subscribers screen, which is what happens.

= 1.6.0 =
Nothing new to look at. This release is about the plugin being able to say
what it did, which the next ones depend on.

* Two processes can no longer send the same queued message. The queue used to
  read the next batch and rely on a lock to keep a second run away from it;
  the lock had a gap. A batch is now claimed in one step that the database
  guarantees only one run can win.
* A database update no longer waits for somebody to log in. Schema changes
  used to apply on the next visit to wp-admin, which a background auto-update
  never makes -- on a site nobody logs in to, new code would have run against
  the old tables.
* Changed: unsubscribing somebody from the Edit subscriber screen now does
  everything an unsubscribe does -- records the date, drops anything queued
  for them, and tells other code. It used to change the status and nothing
  else.
* Changed: a custom field can no longer replace a built-in merge tag. A field
  named unsubscribe_url used to take the place of the real link.
* Saving a subscriber's tags only writes what changed. It used to remove every
  tag and add them back, which reset the date on each and could leave somebody
  with none if it was interrupted.
* For developers: every change to a subscriber or their tags now fires a hook
  (mailhouse_subscriber_updated, mailhouse_subscriber_tags_changed,
  mailhouse_subscribers_deleting, mailhouse_subscriber_resubscribed,
  mailhouse_tag_saved, mailhouse_tag_deleted), and each subscriber has a
  revision that moves when they change.
* For developers: Mailhouse_Mailer::last_result() says whether a send was
  accepted, refused, or left unknown -- a timeout after the message was handed
  over is not the same as a refusal -- and carries the provider's own id for
  the message, which the queue now keeps. Bounce callbacks carry that id too.
* For developers: 'no_fallback' on Mailhouse_Mailer::send() keeps the backup
  transport out of one message.
* Uninstalling with "delete data" switched on now removes two options it used
  to leave behind.
= 1.5.0 =
* The unsubscribe and preferences pages take the email design's colours. They
  only ever used the brand colour and were otherwise white, so a site whose
  design is dark sent a dark email, showed a dark confirmation popup, and then
  landed people on a white page. They were the one branded surface that never
  caught up when the message background and text colours arrived in 1.3.0.
* A design the site has set to dark now stays dark on those pages whatever the
  reader's browser prefers, which is the rule the emails already followed. A
  site still on the light default carries on following the reader.
* Button and link text on those pages switches between dark and light to stay
  readable, so a pale brand colour no longer gets white text on it.
* The site name above the heading is now a shade softer than the heading
  itself, rather than competing with it.
* New mailhouse_brand_palette filter, and one place that works the colours out
  for the emails, the popup and those pages, so they cannot drift apart again.

= 1.4.0 =
* Updates arrive like any other plugin's. A new version shows on the Plugins
  and Updates screens with its release notes, and installs with one click.
  There was no mechanism before: the only way to update was to download the
  zip and upload it over the top.
* Declares an Update URI, which also closes a real risk. Without it WordPress
  asks wordpress.org about any plugin whose folder it recognises, so anybody
  publishing a plugin under the slug "mailhouse" would have had it offered as
  an update to this one -- and installing it would have overwritten it.
* A "Check for updates" link on the plugin's row, for when you would rather
  not wait for the twice-daily check.
* Tools -> Status says where the last update check got to, so a check that is
  failing says so instead of looking like a site that is up to date.
* This version has to be installed by hand, like the ones before it. From here
  on they are automatic.

= 1.3.0 =
* The email design can take its colours from the active theme. Settings ->
  Email design -> Colours shows what the theme declares and copies it across in
  one click; a fresh install picks it up by itself.
* Two new colours, so a dark brand works: the message background and the text
  colour. Headings, quotes, code and the footer follow them, and a design that
  is already dark is no longer overridden by the reader's dark mode.
* After confirming, people land on the site with the message over the top
  instead of on a bare page. It uses the brand colours, closes with Escape or a
  click, and works without JavaScript. The old plain page is still available
  under Signups.
* A second click on a confirmation link now says the link has already been used
  rather than announcing an error at somebody who did nothing wrong.
* New {{confirm_button}} merge tag: the confirmation link as a branded button.
  The built-in confirmation email uses it.
* Fixed: resubscribing from the preferences page left the original signup link
  live, so replaying it could put somebody back on the list after a later
  unsubscribe.

= 1.2.0 =
* Bounce and complaint handling. SendGrid, Mailgun, Brevo, Postmark and Resend
  can now report back, and a hard bounce retires the address by itself. Find
  the endpoint under Settings -> Log & alerts.
* Soft bounces are counted rather than acted on, and the count clears when the
  provider confirms a delivery. The threshold is configurable; zero never
  retires an address on soft bounces alone.
* A spam complaint always unsubscribes, from any status.
* Callbacks are authenticated by a secret in the URL, and by a signature over
  the body where the provider offers one: HMAC for Mailgun and Resend, ECDSA
  for SendGrid. Signed callbacks are also checked for replay.
* Where campaigns use their own transport, both endpoints are offered -- a
  bounce reported to one provider says nothing about the other.
* Bounces, complaints and provider-side unsubscribes appear in the email log
  with the provider's own wording.
* The log now says "Accepted" rather than "Delivered" where it means the
  transport took the message, which is not the same thing.

= 1.1.0 =
* New: Email design tab. Logo from the Media Library, header, brand, button and background colours, social links, dark-mode support, a preview and a test send. Can be applied to all email the site sends.
* New: eight API transports -- Amazon SES, Mailjet, SparkPost, SMTP2GO, Elastic Email, MailerSend, Zoho ZeptoMail, Mailchimp Transactional -- and SMTP quick setup for Gmail, Microsoft 365, Outlook.com, Zoho, Yahoo, iCloud, Amazon SES and Hostinger.
* New: backup transport, and a separate transport for newsletters.
* New: post notifications can filter by category, send daily or weekly digests, wait for review, and be skipped per post. They go out two minutes after publishing. A ready-made {{post_card}} merge tag.
* Security: merge tag values are escaped in email HTML.
* Security: a public signup can no longer change an existing subscriber's name or fields, or resubscribe somebody who unsubscribed. They get a confirmation link instead. CSV imports and migrations no longer resubscribe people either.
* Security: the signup form's redirect only follows http(s) addresses on this site.
* Security: CSV exports neutralise spreadsheet formulas.
* Security: X-Forwarded-For is read from the right when proxy headers are trusted, and a signup with no IP is refused rather than exempt from the limit.
* Security: comment-form signups respect the spam check and the signup limit.
* Security: confirmation emails are sent just after the request, so response time no longer reveals who is subscribed.
* Security: password-protected posts are never emailed; the test-email preview only accepts Mailhouse emails.
* Security: separate encryption and authentication keys on the OpenSSL path (old values still decrypt), and a warning when the encryption key lives in the database.
* Security: subscriber keys are removed from logged headers, IPs from debug messages; weak migrated tokens are replaced; uninstall deletes exactly its own data.
* Settings: every select and transport value is checked against its allowed options on save.

= 1.0.0 =
* First release.
