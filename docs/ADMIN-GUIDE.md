# Mailhouse admin guide

Everything here is done from the WordPress admin. No code.

---

## 1. Make email leave the site

**Mailhouse → Settings → Delivery.**

WordPress out of the box hands mail to PHP's `mail()`. Nothing about that
message is authenticated, so Gmail, Outlook and everyone else treat it as
suspicious. This is the one setting that matters most.

### Who it comes from

| Field | What to put |
|---|---|
| From address | An address at **your own domain**. Not Gmail, not Yahoo — you cannot prove you are allowed to send as them, and it will be rejected. |
| From name | Whatever a reader should see. Usually the site name. |
| Force on every email | On, unless a shop or form plugin needs to send as somebody else. |
| Default Reply-To | Where replies should land, if the From address is nobody's mailbox. |
| Send bounces back to the From address | Leave on. Otherwise bounces go to the web server, where nobody reads them. |

### The transport

Pick one and fill in its fields:

- **SMTP server** — works with Google Workspace, Microsoft 365, Fastmail, your
  host, or a transactional service that also offers SMTP. Port 587 with
  STARTTLS is the usual answer; 465 means SSL/TLS. **Quick setup** fills in
  the server for Gmail, Microsoft 365, Outlook.com, Zoho, Yahoo, iCloud,
  Amazon SES and Hostinger.
- **SendGrid / Mailgun / Brevo / Postmark / Resend / Amazon SES / Mailjet /
  SparkPost / SMTP2GO / Elastic Email / MailerSend / Zoho ZeptoMail /
  Mailchimp Transactional (Mandrill)** — create an API key with
  send permission only, and verify your sending domain in their dashboard
  first. The API is generally faster and more informative when something goes
  wrong than SMTP is.
- **PHP mail** — the default. Change it.

Under **Backup and newsletter transport** you can also pick a second
transport that takes over when the main one refuses a message, and a separate
transport for newsletters, so a spam complaint about bulk mail cannot drag
down password resets and receipts.

Then go to **Settings → Tools → Send a test email** (or the test box at the bottom of the dashboard). It tells you what the transport said,
not just whether it worked.

> **Keeping credentials out of the database.** Anything you type in a password
> field is encrypted before it is stored. If the database is backed up
> somewhere you do not fully control, put the secret in `wp-config.php` instead:
>
> ```php
> define( 'MAILHOUSE_SMTP_PASS', 'the-password' );
> ```
>
> The field then says so and is ignored. The other constants are
> `MAILHOUSE_SENDGRID_KEY`, `MAILHOUSE_MAILGUN_KEY`, `MAILHOUSE_BREVO_KEY`,
> `MAILHOUSE_POSTMARK_TOKEN`, `MAILHOUSE_RESEND_KEY`, `MAILHOUSE_SES_SECRET_KEY`,
> `MAILHOUSE_MAILJET_SECRET`, `MAILHOUSE_SPARKPOST_KEY`, `MAILHOUSE_SMTP2GO_KEY`,
> `MAILHOUSE_ELASTICEMAIL_KEY`, `MAILHOUSE_MAILERSEND_KEY`,
> `MAILHOUSE_ZEPTOMAIL_TOKEN`, `MAILHOUSE_MANDRILL_KEY` and
> `MAILHOUSE_CAPTCHA_SECRET`.

> **Changing the SMTP server needs the password again.** Since 1.7.1, a save
> that changes the SMTP host, port, encryption, TLS upgrade or username must
> carry the password too (the same one, or a new one). Otherwise anyone who got
> hold of an admin session could point the transport at their own server and
> collect the saved password with the next email. The rest of the tab is saved
> either way, and the screen says what was held back. With the password in
> `wp-config.php`, change the server in the same sitting as the constant.

### Email design

**Settings → Email design** sets the look of every email: logo, header
colour, brand and button colours, footer text, postal address and social
links. With **Use this design for all email the site sends** on (the default),
WordPress's own messages and other plugins' simple emails get the same header
and footer. Emails that arrive as a complete designed page, such as most shop
receipts, are left alone. **Open a preview** shows the saved design;
**Send me a test** mails it to you.

#### Matching the site

If your theme declares its colours — any block theme with a `theme.json` does —
the **Colours** section shows them and offers **Use my theme's colours**. One
click copies the brand, page, message, header and text colours across, and each
stays editable afterwards. A brand new install picks them up on its own.

There are two colours worth understanding if your site is dark:

| Setting | What it is |
|---|---|
| **Page background** | Behind the message, like the wall. |
| **Message background** | The card the message sits on. Keep it a shade apart from the page, or the card stops looking like a card. |
| **Text colour** | Headings and body text. On a dark message background, pick a light one. |

Mailhouse works out the rest: the footer, quote and code colours, the border,
and whether button text should be black or white.

A light design also gets a dark-mode variant for readers whose phone is in dark
mode. A design that is already dark does not — overriding it would swap your
colours for somebody else's greys.

These colours are not only for the email. The confirmation popup and the
unsubscribe and preferences pages take them too, so somebody clicking a link in
your newsletter stays in your colours the whole way. Before 1.5.0 those two
pages used only the brand colour and were otherwise white, which showed up on a
dark design as a white page at the end of a dark email.

A theme with no `theme.json` (most older themes) cannot be read, and the panel
says so rather than applying a generic palette and calling it yours.

### New post notifications

Under **Emails** there is a **New post notification**, created switched off.
Publish it to turn notifications on. In its settings you choose:

- which post types and categories trigger it;
- one email per post, or a daily or weekly digest at a set hour;
- whether it sends automatically, or is saved as a draft and you get an
  email asking you to review and send it.

The notification goes out two minutes after a post is published, so a typo
fixed straight away is fixed in the email too. Password-protected posts are
never sent, and authors can tick **Don't email subscribers about this post**
in the editor sidebar. Use `{{post_card}}` for a ready-made card with the
image, title, excerpt and a **Read more** button, and `{{post_list}}` in a
digest.

### Making it actually arrive

The plugin cannot do this part for you. At your DNS host, for the domain you
send from:

1. **SPF** — one TXT record listing who may send as you. Your provider gives
   you the exact value.
2. **DKIM** — the provider gives you a record; it signs your mail.
3. **DMARC** — a TXT record at `_dmarc.yourdomain.com`. Start with
   `v=DMARC1; p=none; rua=mailto:you@yourdomain.com` and tighten it later.

Without these, good delivery is luck.

---

## 2. Watch what happens

### The dashboard

**Mailhouse → Dashboard.** Pick a period at the top (the last 7, 30 or 90
days, or your own dates), how to group it (by day, week or month), and
whether to compare it with the same length of time just before. Everything
on the page follows that choice. The address keeps it, so a view can be
bookmarked or shared.

- **The strip at the top** is delivery health and the queue, worst first: a
  failing transport or a missing signing key before "nothing waiting".
- **Headline figures:** active subscribers and the net change in the period
  (joined, less unsubscribed, less bounced), emails sent, open rate, click
  rate, unsubscribes and bounces, each with its change since the period before.
  Open and click rates are of the emails sent in the period.
- **Two charts:** subscriber growth (signups, confirmations, unsubscribes) and
  email activity (sent, opened, clicked). Each has **Show as a table** with the
  same numbers. The charts work with a keyboard: tab to one, then use the left
  and right arrow keys.
- **Recent newsletters** sent in the period, each linking to its report.
- **Recent activity**, **top signup sources** and the **most engaged
  subscribers**, then the test-email box and the form shortcode.

With open and click tracking off (the default), the dashboard says "Tracking
is off" where a rate would be and links to the setting. It never shows 0% for
something nobody counted.

### An email's report

**Emails → Report** under any email, or click a newsletter on the dashboard.
Totals (sent, opened, clicked, unsubscribed, bounced), when people first
opened and clicked it, and who did: tabs for opened, clicked, bounced,
unsubscribed and not delivered.

- Clicks are counted per person, not per link.
- An unsubscribe is put down to the last email the person was sent in the 30
  days before it. Counted from 1.8.0 on.
- Bounces and spam complaints are matched to the message by the provider's
  own message id, so only providers that report back (see *Bounces and
  complaints*) fill this in. Counted from 1.8.0 on.

**Who has not got it** compares the email with everybody on the list now. Each
person is counted once, under the first reason that fits:

| Reason | Means |
|---|---|
| Still to send | Queued, not sent yet. |
| Failed | Refused three times, or refused for good. The transport's own words are listed, most common first. (For emails sent before 1.12.0 the reason is taken from the email log, if it still has it.) |
| Skipped | Queued, then not sent — usually they unsubscribed before their turn. |
| Outside the tag | The email went to one tag, and they are not in it. |
| Not confirmed | They have not clicked the link in the confirmation email. |
| Unsubscribed | They left, or marked an email as spam. |
| Bounced | Their address was retired as undeliverable. |
| Joined after it was sent | They joined, or confirmed, after the list for the email was read. |

Under it, **Send it again** (see *Sending it again*). If the email was sent to
everybody more than once, each send has its own report: pick **First send** or
**Sent to everybody again, …** at the top.

A subscriber's page (**Subscribers**, then their address) lists every email
they were sent, and whether and when they opened and clicked it.

### The email log

**Mailhouse → Email log.**

Every message and its outcome. When somebody says "I never got the reset
email", this is where the answer is: sent, or failed with the reason the
transport gave.

- **Delivered** means the transport accepted it, not that it reached an inbox.
  A message can still bounce or be filtered afterwards.
- **Failed** shows the error. "Could not instantiate mail function" means PHP
  `mail()` is not working — set up a real transport. "550 …" or "Invalid API
  key" comes straight from the provider.

Under **Settings → Log & alerts** you can keep entries for a chosen number of
days, and be emailed when delivery starts failing (at most once an hour, so a
broken transport cannot flood you).

**Save message content** is off deliberately. With it on you can resend from
the log, but password reset links and order details then sit in the database
until the retention window passes. Turn it on while debugging; turn it off
after.

The log never keeps a subscriber's personal links: the key in every confirm,
unsubscribe and preferences link is replaced with `[redacted]` in the headers,
the saved message and the error, whatever the permalink setting. Any API key or
password the site has saved is replaced with `[secret]` if a provider's error
repeats it. Resending a newsletter from the log fills the recipient's own links
back in from their subscriber record; a message with personal links that went
to several people, or to someone no longer on the list, is not resent.

A personal data erasure request (**Tools → Erase Personal Data**) removes the
subscriber and also the log entries addressed to them, takes the address off
send records (the counts stay), and replaces it with `[erased]` anywhere else
the log mentions it — also for someone who was never a subscriber but was sent
mail, such as a password reset.

---

### Bounces and complaints

A bounce does not happen while you are sending. It arrives at your provider
minutes or days later, and they are the only one who knows. So they have to
tell you — and then Mailhouse can retire dead addresses without anybody
reading a mailbox.

Sending to addresses that no longer exist is the fastest way to ruin a
domain's reputation, so this is worth ten minutes of setup.

**Settings → Log & alerts → Bounces and complaints.** Copy the endpoint shown
for your transport and paste it into the provider:

| Provider | Where | Events to send |
|---|---|---|
| SendGrid | Settings → Mail Settings → Event Webhook | Bounced, Dropped, Spam Reports, Unsubscribed, Delivered |
| Mailgun | Sending → Webhooks | Permanent Failure, Temporary Failure, Complained, Unsubscribed, Delivered |
| Brevo | Transactional → Settings → Webhooks | Hard bounce, Soft bounce, Blocked, Marked as spam, Unsubscribed, Delivered |
| Postmark | Servers → your server → Webhooks | Bounce, Spam Complaint, Subscription Change, Delivery |
| Resend | Webhooks → Add | `email.bounced`, `email.complained`, `email.delivered` |
| Amazon SES | Through an Amazon SNS topic — see *Amazon SES* below | Bounce, Complaint, Delivery |
| Bird | Webhooks — see *Bird* below | `email.bounced`, `email.out_of_band_bounce`, `email.complained`, `email.delivered`, `email.unsubscribed`, `email.list_unsubscribed`, `email.rejected` |
| SparkPost (accounts not yet moved to Bird) | Configuration → Webhooks | Bounce, Out-of-band, Spam Complaint, List Unsubscribe, Link Unsubscribe, Delivery |
| MailChannels | dash.mailchannels.com → Webhooks → Create Webhook | All of them (MailChannels sends every event) |
| Mailjet | Account settings → Event Tracking (Event API) | Sent, Bounce, Blocked, Spam, Unsub |
| Mailchimp Transactional (Mandrill) | Settings → Webhooks → Add a webhook | Message Is Bounced, Message Is Soft-Bounced, Message Is Rejected, Message Is Marked As Spam, Message Recipient Unsubscribes, Message Is Delivered; optionally Rejection Denylist Changes |

Send the delivered event too if the provider offers it. It is what clears a
soft-bounce count, so a mailbox that was briefly full does not creep towards
being retired.

If campaigns go out through their own transport, you will see **two**
endpoints. Set both up: a bounce reported to one provider says nothing about
the other, and the newsletter stream is the one bounces matter most on.

**Sending by SMTP through one of these providers** counts too. When the SMTP
host is Amazon SES (`email-smtp.<region>.amazonaws.com`), Bird
(`eu1.smtp.bird.com`, `us1.smtp.bird.com`), SparkPost
(`smtp.sparkpostmail.com`, `smtp.eu.sparkpostmail.com`), MailChannels
(`smtp.mailchannels.net`), Mailjet (`in-v3.mailjet.com`) or Mandrill
(`smtp.mandrillapp.com`), the settings page shows that provider's endpoint and
key fields just as for its own transport. Whether the provider reports on mail
it received by SMTP is its choice:

| Provider | Reports SMTP mail? |
|---|---|
| Amazon SES | Yes, through the identity's notifications (or a default configuration set on the identity). Mailhouse does not add SES's configuration-set header to SMTP mail. |
| Bird | Yes — Bird treats SMTP mail exactly like API mail. |
| SparkPost | Yes. |
| MailChannels | **No.** MailChannels says "Messages sent via SMTP do not produce webhooks": its webhooks cover only its Email API. The settings page and the status report say so. |
| Mailjet, Mandrill | Their documentation does not say. Send yourself a test and check it shows in the log. |

The rest — SMTP2GO, Elastic Email, MailerSend, ZeptoMail — can report bounces
too, but Mailhouse does not parse their callback formats yet. PHP mail, and an
SMTP server that is none of the above, have no callbacks at all; that is one of
the better arguments for using a mail API.

**Then set the signing key — for Mailgun, Resend, SendGrid, Bird and Mandrill
it is required, and for Amazon SES the SNS topic.** Those sign what they send,
and the fields are right below the endpoint:

| Provider | Field | Where to find it |
|---|---|---|
| Mailgun | Mailgun webhook signing key | Sending → Webhooks, "HTTP webhook signing key" |
| Resend | Resend signing secret | Webhooks → your webhook, the `whsec_…` value |
| SendGrid | SendGrid verification key | Settings → Mail Settings → Event Webhook: turn on **Signed Event Webhook**, then copy the public key it shows |
| Bird | Bird signing secret | The `whsec_…` value Bird shows once, when the webhook is created |
| Mailchimp Transactional | Mailchimp Transactional webhook key | Settings → Webhooks, beside the webhook once added |
| Amazon SES | Amazon SES: SNS topic ARN | Amazon SNS → Topics, the topic's ARN |
| MailChannels | MailChannels account ID (optional) | Your account ID (customer handle). Nothing is required: MailChannels signs with its own published key, which Mailhouse fetches and checks. |

Mailjet and SparkPost cannot sign their callbacks, and work on the URL secret
alone, like Brevo and Postmark.

#### Step by step: Amazon SES

SES does not call a URL itself: it publishes to an Amazon SNS topic, and the
topic calls Mailhouse. Amazon signs every message, which Mailhouse checks
against Amazon's certificate — but any AWS account can have its own topic
signed, so Mailhouse also needs to be told which topic is yours. Do it in this
order:

1. **Amazon SNS → Topics → Create topic.** Type **Standard** (SES does not
   publish to FIFO topics). Give it a name, create it, and copy its **ARN**
   (`arn:aws:sns:<region>:<account>:<name>`).
2. In Mailhouse, **Settings → Log & alerts → Amazon SES: SNS topic ARN**: paste
   the ARN and save. (Several topics can be given, separated by commas — one
   per region, say.)
3. **Amazon SNS → Subscriptions → Create subscription.** Topic: the one above.
   Protocol: **HTTPS**. Endpoint: the Amazon SES address from Mailhouse's
   settings. Leave **Enable raw message delivery** off — without SNS's
   envelope there is no signature, and Mailhouse refuses the report.
4. SNS sends a confirmation to the address. Mailhouse checks its signature and
   topic, and confirms it by itself. Within a minute the subscription's status
   in SNS reads **Confirmed**. (If it says *Pending confirmation*, the ARN in
   step 2 does not match the topic, or the site could not reach
   `sns.<region>.amazonaws.com`.)
5. Point SES at the topic, one of two ways:
   - **For the identity** (works for API and SMTP mail alike): SES → Identities
     → your domain or address → **Notifications** → Feedback notifications →
     Edit: choose the topic for **Bounce**, **Complaint** and **Delivery**.
   - **Through a configuration set** (API mail; or SMTP mail when it is the
     identity's default configuration set): SES → Configuration sets → yours →
     Event destinations → Add destination: event types **Hard bounces**,
     **Complaints**, **Deliveries** (and **Soft bounces** if you want them
     counted), destination **Amazon SNS**, the topic. Put the configuration
     set's name in Mailhouse's SES transport settings.

#### Step by step: Bird

1. In Bird, add a webhook for the email channel (Bird's guide: *Webhooks*),
   with the Bird address from Mailhouse's settings as its URL, subscribed to
   `email.bounced`, `email.out_of_band_bounce`, `email.complained`,
   `email.delivered`, `email.unsubscribed`, `email.list_unsubscribed` and
   `email.rejected`.
2. Bird shows the signing secret (`whsec_…`) **once**. Copy it into
   **Bird signing secret** in Mailhouse and save. Until it is set, Bird's
   reports are refused.
3. Use Bird's test button: the webhook log should show a 200.

Bird sends mail through its API or SMTP (`eu1.smtp.bird.com` /
`us1.smtp.bird.com`, user `bird`, your API key as the password); both report
the same way. Mailhouse has no Bird API transport: use SMTP.

#### Step by step: SparkPost (before Bird)

For a SparkPost account that still sends through SparkPost (Mailhouse's
SparkPost transport, or `smtp.sparkpostmail.com`). Once the account has moved
to Bird, set up Bird above instead — Bird's events are a different format,
signed, at a different address. During a move, keep both until SparkPost's
last events are in.

1. SparkPost → **Configuration → Webhooks → New webhook**. Target URL: the
   SparkPost address from Mailhouse's settings. Authentication: none (the URL
   carries Mailhouse's key).
2. Events: Bounce, Out-of-band, Spam Complaint, List Unsubscribe, Link
   Unsubscribe, Delivery. SparkPost tests the URL when you save; it must
   answer 200, which it does.

#### Step by step: MailChannels

1. MailChannels → **Webhooks → Create Webhook** (or `POST
   /tx/v1/webhook?endpoint=…` with your API key), with the MailChannels address
   from Mailhouse's settings. An account has one webhook.
2. Optionally put your account ID into **MailChannels account ID**, so a
   report for any other MailChannels account is ignored.
3. Use **Validate** (or `POST /tx/v1/webhook/validate`): it should pass.

Only mail sent through MailChannels' Email API is reported. Mail relayed
through `smtp.mailchannels.net` produces no webhooks at all, and Mailhouse
has no MailChannels API transport, so on a site sending by SMTP the endpoint
will stay silent. The settings page and the status report say so.

#### Step by step: Mailjet

1. Mailjet → **Account settings → Event Tracking** (Event API).
2. Put the Mailjet address from Mailhouse's settings against **Sent**,
   **Bounce**, **Blocked**, **Spam** and **Unsub**. Mailjet asks for **Group
   events** to be on for Sent events; Mailhouse reads grouped and single
   events alike.
3. Mailjet cannot sign. The secret in the URL is the only check, so keep the
   URL to yourself.

#### Step by step: Mailchimp Transactional (Mandrill)

1. Mandrill → **Settings → Webhooks → Add a webhook**. Post To URL: the
   Mailchimp Transactional address from Mailhouse's settings, exactly as shown.
   Mandrill signs that exact text, so do not change it (http/https, the order
   of the query string).
2. Tick: Message Is Bounced, Message Is Soft-Bounced, Message Is Rejected,
   Message Is Marked As Spam, Message Recipient Unsubscribes, Message Is
   Delivered. Rejection Denylist Changes may be ticked too.
3. Save, then copy the webhook's **key** from the list into **Mailchimp
   Transactional webhook key** in Mailhouse. Until it is set, Mandrill's
   reports are refused.

Since 1.7.1 Mailhouse refuses their callbacks until the key is set. Without a
signature the only thing protecting the endpoint is the secret in the URL, and
anyone who learns that URL could mark your subscribers as bounced — a quiet
way of cutting people off your list. Mailhouse's own screens warn while the
key for the transport in use is missing. Once that provider's reports are
actually being turned away, a red notice on every admin screen names it, and
with failure alerts on the alert address is emailed (at most once a day).
**Settings → Tools → Status** says "NOT ready" for it either way. Until the key is set, bounced addresses simply
stay on the list. Brevo, Postmark, Mailjet and SparkPost have no signing scheme
and work on the URL secret alone.

If a URL ever leaks, **Replace the key**. Every endpoint already saved in a
provider dashboard stops working until you paste the new one in, so do it in
that order.

### What each event does

| What happened | What Mailhouse does |
|---|---|
| Hard bounce — the address does not exist | Status becomes **Bounced**. Anything queued for them is dropped. |
| Soft bounce — mailbox full, server busy | Counted, nothing else. At three (configurable) the address is retired. A confirmed delivery resets the count to zero. |
| Spam complaint | **Unsubscribed** immediately, whatever their status was. Non-negotiable: continuing after a complaint is what gets a domain blocked outright. |
| Unsubscribed at the provider | **Unsubscribed** here too. |
| Opens, clicks, deferrals | Ignored. Deferrals are temporary and the provider is still retrying; opens and clicks are tracked here already, if you turned that on. |
| A block — the sender, the content or a policy refused, not the address | Ignored, so a spam filter or a refused relay never retires anybody. SES: message too large, content or attachment rejected, auto-replies. Bird and SparkPost: block, admin and undetermined bounce classes. Mailjet: greylisted, relay/access denied, content, spam and system errors. MailChannels and Mandrill: a bounce whose status (5.7.x) or wording is about policy, spam or a block. |
| The provider refused to send to an address on its own suppression list | By the reason it gives. A past hard bounce (SES `Suppressed`, Mailjet `preblocked`, Mandrill reject `hard-bounce`) → **Bounced**. A past complaint (Mailjet `spam reporter`, Mandrill `spam`) → **Unsubscribed**. An unsubscribe (SES `UnsubscribedRecipient`, Mailjet `blacklisted`, Mandrill `unsub`) → **Unsubscribed**. Where the provider gives no reason (SES account or tenant list, Bird `recipient_suppressed`) it counts as a soft bounce, so an address refused every time is retired at the limit. A Mandrill soft-bounce entry (it lasts a day) or one added by hand changes nothing. |

All of it appears in the email log with the provider's own wording, so "why did
this person stop receiving the newsletter" has an answer you can read. Bounced
and Spam complaint views appear in the log as soon as there is something in
them.

A bounce for somebody who was never a subscriber — a receipt, a password reset
— is logged too, but there is no list membership to change.

## 3. Collect subscribers

### A form

Paste this into any page, post or widget:

```
[mailhouse_form]
```

Or add the **Newsletter form** block. Both produce the same form.

Useful attributes:

```
[mailhouse_form title="Stay in touch" description="One email a month." name="first" tags="weekly" layout="inline"]
```

| Attribute | Values |
|---|---|
| `title`, `description`, `button` | Any text |
| `name` | `none`, `first`, `full` |
| `tags` | Comma separated. Tags that do not exist yet are created. |
| `layout` | `stacked` or `inline` |
| `redirect` | A URL to send people to after signing up |
| `consent` | `yes` or `no` |

Defaults for all of these live under **Settings → Signups**, so you usually
only need the bare shortcode.

You can also offer signup on the comment form and the registration form, under
the same tab.

### What happens when somebody signs up

1. They are stored as **pending**.
2. They get the confirmation email. Nothing else is sent until they click.
3. The link opens a page with one button, **Yes, sign me up**. Pressing it
   makes them **subscribed**, and the welcome email goes out.
4. They land on your site with a short message over the top confirming it
   worked, in your brand colours. It closes with Escape, a click outside, or
   the button.

Why a button rather than the link doing it: corporate mail scanners and link
previewers open every link in a message, sometimes before the reader has seen
it. Since 1.7.1 opening a link from an email changes nothing — neither the
confirmation link nor the unsubscribe link. The unsubscribe link likewise
shows **Yes, unsubscribe me**. The unsubscribe button that Gmail, Apple Mail
and others show at the top of the message (one-click unsubscribe, RFC 8058)
still works straight away, with no page. The old "Ask for confirmation before
unsubscribing" setting is gone, since the button is now always there.

Somebody who has just confirmed is as interested as they will ever be, so the
site is a better place to leave them than a page with nothing on it. If you
would rather they saw a plain confirmation page, switch **After someone
confirms** under *Settings → Signups*.

Clicking the same link twice — or a mail scanner following it — says the link
has already been used, not that something went wrong.

This is double opt-in, and it is on by default. It is what stops a bot — or
somebody typing a stranger's address — from putting anyone on your list, and
it is most of the difference between a list that reaches inboxes and one that
does not.

The form answers with the same message whether the address was new, already
subscribed, or a bot tripping the honeypot. That is deliberate: any difference
would let a stranger use your form to test who is on your list.

**Spam protection.** Every form carries a hidden trap field and the time it was
shown, signed so it cannot be made up; a form sent back within two seconds, or
without that signed time, is not taken. A page served from a cache keeps
working: the signed time has no expiry, and a page cached before 1.7.1 fetches
one when it loads. (Without JavaScript, such a page asks the visitor to reload
it — purge the page cache after updating to avoid that.) For more, pick a
CAPTCHA under **Settings → Signups → Spam protection** — Cloudflare
Turnstile, hCaptcha or Google reCAPTCHA v2 — and paste the site key and secret
key from that service. It switches on once both keys are saved. While the
service cannot be reached, signups are refused with a message rather than
waved through. The widget loads from the service, so mention it in your privacy
policy.

### Tags

**Mailhouse → Subscribers → Tags.** A flat set of labels. A subscriber can carry any number,
and a broadcast can be aimed at one of them instead of everybody. Simpler than
separate lists, and nobody ends up stored three times.

---

## 4. Send something

**Mailhouse → Emails → Add email.**

- The **title** is internal. The **subject line** is what readers see.
- **Preview text** is the grey line the inbox shows after the subject. Fill it
  in; left empty, mail clients pick their own, usually badly.
- Write the body in the editor. Keep it simple — email clients are not
  browsers.
- **Merge tags** go anywhere in the subject or body. `{{first_name|there}}`
  uses "there" when you do not know their name. The full list is in the sidebar
  while you edit.

**Type** decides what it is:

| Type | Behaviour |
|---|---|
| Broadcast | A one-off. You press Send. |
| New post notification | Sent automatically whenever a post is published. |
| Welcome email | Sent once, when somebody joins. |
| Confirmation email | The double opt-in email. Must contain `{{confirmation_url}}`. |

The automations are on when the email is **published** and off when it is a
draft. Editing their wording is just editing the post.

### Sending a broadcast

1. Publish the email. Publishing does **not** send it.
2. In the **Sending** panel, choose who it goes to.
3. **Send test** to yourself first. Always.
4. **Send now**, or set a date and time first.

It goes out gradually, at the **sending speed** under **Settings → Newsletter →
Sending** — 20 a minute by default. While it runs you can pause, resume or
cancel; anyone who unsubscribes part-way through will not receive it.

#### Choosing a sending speed

Type a number and choose **emails per second**, **per minute** or **per hour**.
Pick whatever your host or provider allows: a mailbox that allows 100 an hour
is set to 100 per hour, an API plan that allows 10 a second to 10 per second.

- The number is **never exceeded** in any one second, minute or hour, wherever
  you start counting.
- **Per second**, the emails are spread out: 5 a second is one every 200 ms,
  never five at once.
- **Per hour**, they come a few each minute rather than all at the top of the
  hour: 100 an hour is one or two a minute.
- **Per minute** works as it always has: up to the number each minute.

Every email handed to your transport counts, newsletters from Mailhouse
Central, confirmations and welcome emails included. Someone who unsubscribed
and is skipped does not.

Under the field, the page says what the speed comes to a minute, an hour and a
day. It also tells you when this site **cannot reach** it. The queue runs once a
minute and sends for about 20 seconds each time, so:

- per second, a site sends for 20 seconds of each minute — 5 a second comes to
  about 100 a minute, not 300;
- at any speed, once a newsletter has gone out the page knows how long each
  email takes to hand to your transport, and says so if that is too slow for the
  number you chose (half a second each is at most 40 a minute).

If you need more than it can reach, a faster transport (an email API rather than
SMTP) is what helps. A site that was set up before there was a choice of unit
keeps its number, per minute, exactly as before.

Afterwards the email's row shows how many were sent, and opens and clicks if
tracking is on. If some people on the list did not get it, the row says how
many and why, with a link to the details.

### Sending it again

A newsletter or post notification that has **finished sending** can be sent
again: **Resend** under it in the Emails list, **Resend…** in its Sending panel,
or **Send it again** at the bottom of its report. You choose who gets it, and
the page says how many people each choice reaches before you send:

- **Only the people who have not got it.** Anyone whose message failed or was
  skipped, and anyone subscribed now (and in the email's tag, if it has one)
  who was never sent it — people who joined after it went, for example.
  Nobody who has it gets it again. This finishes the first send: its report
  counts them with everybody else.
- **Everybody on the list.** Everyone subscribed now gets it, including the
  people who already have it. This is a send of its own, with its **own
  report** (pick it at the top of the report); the first send's opens, clicks
  and report stay as they were. Because people get the same email twice, you
  have to tick a box that says how many, as well as confirm. Keep it for a
  correction everybody needs to see.

Either way:

- Only people **subscribed now** get it — never anyone unconfirmed,
  unsubscribed (a spam complaint unsubscribes) or bounced.
- It goes through the queue at your **sending speed**, like any send, and can
  be paused and resumed the same way.
- Clicking twice sends it once. A second click is told the resend was already
  started.
- Each resend is listed under **Sent again before** on the report, with who
  made it.

**Newsletters from Mailhouse Central cannot be resent here.** The centre
decides who gets them and when, so the report says so and offers no button:
send it again from Mailhouse Central. Emails that send themselves (welcome,
confirmation and the like) have nothing to resend.

> **Scheduled sends need cron.** WordPress runs scheduled work when somebody
> visits the site. On a quiet site that can be late. If your host offers a real
> cron job, point it at `wp-cron.php` every minute. Settings → Tools tells you
> whether cron is working.

---

## 5. Tracking, and whether to

**Settings → Newsletter → Tracking.** Both off by default.

- **Opens** works by putting an invisible image in the email that reports back
  when it loads. Apple Mail loads it whether or not anybody read anything, so
  treat the number as a rough signal.
- **Clicks** works by routing every link through your site first.

Both are real privacy costs. If you turn them on, say so in your privacy
policy. Unsubscribe links are never tracked — they have to work regardless.

---

## 6. Importing and exporting

**Mailhouse → Settings → Tools.** (Import / export on the Subscribers screen leads there too.)

- **From another plugin.** Noptin and WP Mail SMTP are detected automatically.
  Nothing is deleted from them; import, check the result, then deactivate them.
- **From a CSV.** The first row must be a header with a column called `email`.
  `first_name`, `last_name`, `status` and `tags` are used if present. Existing
  addresses are updated, never duplicated.
- **Export** gives you everything, including tags and engagement counts.

Only import addresses that asked to hear from you. A bought list is how a
sending domain gets blocked, and it is not undoable.

---

## Keeping it up to date

Mailhouse is not on the wordpress.org directory, so it reports its own updates
from its releases on GitHub. There is nothing to set up: a new version appears
on **Plugins** and **Dashboard → Updates** with its release notes, and installs
with one click. WordPress's own "enable auto-updates" toggle works on it like
any other plugin.

Nothing about the site is sent anywhere. The check reads a public list of
releases and that is all, and it runs on the twice-daily schedule WordPress
already uses for every other plugin.

**Only a signed release installs.** Each release is signed by its publisher
with a key that is kept away from GitHub, and this plugin carries the public
half. Before WordPress installs an update, Mailhouse fetches the signature,
downloads and unpacks the zip itself, and compares every file with what was
signed. If the signature is missing, is by a key this version does not know,
or the files differ in any way, WordPress is told the update failed, with the
reason, and nothing on the site changes -- the plugin is not even deactivated.
A release published without a signature is not offered at all. Uploading a
zip yourself under **Plugins → Add New → Upload Plugin** is not checked: that
is your own choice, not an update.

If you would rather not wait for that schedule, the plugin's row on the Plugins
screen has a **Check for updates** link. **Settings → Tools → Status** shows where the
last check got to, which is the place to look if an update you are expecting
has not appeared.

> **Coming from a version before 1.4.0?** Those had no update mechanism, so
> that one step is manual. Download the zip from the releases page and upload it
> under **Plugins → Add New → Upload Plugin**; WordPress will notice the
> existing copy and offer to replace it. Your settings, subscribers and log are
> not touched. Take the `mailhouse-<version>.zip` file rather than the "Source
> code" archive — the source archive unpacks to a differently named folder, and
> WordPress would install it as a second plugin instead of replacing this one.

## When something is wrong

| Symptom | Look at |
|---|---|
| Nothing arrives at all | Settings → Tools → Send a test. The error names the cause. |
| Mail arrives but goes to spam | SPF, DKIM and DMARC on your sending domain. |
| A campaign is stuck at "Sending" | Settings → Tools → Status: is cron running? |
| The confirmation email never comes | Email log. It will be there, sent or failed. |
| Two plugins fighting over delivery | The admin warns you by name. Deactivate one. |
| Somebody stopped receiving the newsletter | Subscribers: are they Bounced? The log says why. |
| Bounces are not being recorded | Open the endpoint URL in a browser. It should answer `{"ok":true}`; anything else means the key is wrong. |
| Amazon SES subscription stays *Pending confirmation* | The topic ARN in Mailhouse must be the subscription's topic, saved before the subscription was created. Fix it, then use **Request confirmation** on the subscription in SNS. |
| A signing provider's reports are refused | **Settings → Tools → Status** names it. Set its key (or, for SES, the topic ARN); for Mandrill, the URL in Mandrill must be exactly the one shown. |
| No update is showing for a version you know exists | Settings → Tools → Status, the Updates row. It says whether the last check failed, or whether the release has no signature yet. |
| "Mailhouse 1.x was not installed: …" | The update was refused because its signature did not hold, and the reason follows. Nothing was changed. Settings → Tools → Status keeps the reason until a newer version installs. Do not install that zip by hand; tell whoever publishes the plugin. |

| The site will not connect to Mailhouse Central, or stops reporting in | Settings → Central → Connection log. See below. |
| "The plugin's database tables use InnoDB" says No | Settings → Central → **Convert tables**, beside the check. See below. |

**Settings → Tools → Status** has a summary worth copying into any support request.

### Converting the tables to InnoDB

Mailhouse Central only accepts a site whose Mailhouse tables use InnoDB, the
standard MySQL storage engine. Some hosts still create new tables as MyISAM, and
on those the check "The plugin's database tables use InnoDB" says **No** and
lists the tables that are not.

1. Take a backup of the site, database included.
2. On **Settings → Central**, press **Convert tables** beside the check, and
   confirm.

It changes only Mailhouse's own tables that are not InnoDB yet, under this
site's table prefix, and keeps every row. No other table in the database is
touched. It does not start while a newsletter is being sent (pause it, or wait
until it is done), and newsletters wait while it runs. Afterwards it checks each
table's engine and row count, says how it went, and writes the result in the
connection log. While a table is being converted it can be read but not
written to, so a sign-up at that moment waits a little. A table of a few
hundred megabytes can take some minutes. A large table goes on converting even
if the browser stops waiting; reload the page after a few minutes to see the
result.

If one table cannot be converted, the message names it and gives the
database's reason. That table is left exactly as it was and keeps working; the
others are converted anyway. Deal with the reason, with the host's help if
needed, and press **Convert tables** again: it only touches what is still not
InnoDB. If the server has no InnoDB at all, there is no button; ask the host to
turn it on.

New installs create their tables as InnoDB wherever the server has it.

### Campaigns to Central lists

Mailhouse Central can keep lists of people who are on no website's list, and
send a campaign to one of them through this site: in this site's template,
from its campaign address, by its own mail setup. Those people are not added
to this site's subscribers and get nothing else from it. Their unsubscribe
link is the centre's, and takes them off that list whichever website sent the
message. Anybody this site holds as unsubscribed or bounced is skipped.

Settings → Central → **Campaigns to Central lists** shows whether this is
allowed (it is, unless refused) and how many people's details the site holds
for campaigns not yet finished; those are deleted once a campaign is over and
the centre has been told what became of each message. **Refuse campaigns to
Central lists** turns it off and calls off any such campaign not finished.
`define( 'MAILHOUSE_CENTRAL_NO_LISTS', true );` in wp-config.php refuses it
where the screen cannot change it. The site must also take requests from the
centre for any of this.

### The Central connection log

**Settings → Central**, at the bottom, whether or not the site is connected.

A failure to reach Mailhouse Central used to show once, in a notice that was
gone a minute later. The connection log keeps it: failed checks ("This site can
reach the centre"), failed attempts to connect, failed scheduled reports and
syncs, conversions of the tables to InnoDB, and when the site connected,
disconnected or began reaching the centre again. Reports the centre accepts are not listed, so a healthy site's log stays
quiet.

Each line has the time, what was being tried, the Central address, the error or
HTTP status, and how long it took. For a connection that timed out or was
refused it also shows the address the centre's name resolved to and what to
check, usually a firewall: a timeout means something dropped the connection
without answering (check the centre server's firewall allows port 443 from this
site's server, and that this site's host allows outgoing connections); refused
means something answered that nothing is listening. "A valid URL was not
provided" is WordPress refusing to send the request: the log says whether the
name did not resolve (DNS) or resolved to a private address.

The same failure over and over is one line with a count, and only the newest 50
lines are kept. **Copy for support** copies the whole log as text; **Clear the
connection log** empties it. Enrolment tokens, keys, signatures and subscriber
details are never recorded. The log is separate from the Email log and is
removed with the plugin's other data on uninstall.
