# FoF Anti Spam

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/anti-spam.svg)](https://packagist.org/packages/fof/anti-spam) [![Total Downloads](https://img.shields.io/packagist/dt/fof/anti-spam.svg)](https://packagist.org/packages/fof/anti-spam)

A [Flarum](http://flarum.org) extension. Effective tools to manage spammers on your community

## Features

### Content Filtering

Automatically detect and hold spam content from new users before it becomes visible:

- **Automatic Detection**: Monitors posts and discussion titles (including renames) from new accounts for common spam indicators
  - Phone numbers in international format, and optionally in local format (`0811-2506-6288`)
  - Email addresses
  - URLs not on your allowlist, whether or not they carry a scheme
  - Custom blocked words and phrases
  - Advanced regex pattern matching
  - Posting across the forum faster than a limit (by default, more than 5 posts in other
    discussions within 10 minutes)
  - Repeating an earlier post

- **Smart User Targeting**: By default, only monitors new accounts: until they are past both a few
  posts and a few hours since their first post. The hours run from the first post, not from
  registration, so an account left unused before it starts posting gains nothing by waiting. The
  window starts again when an account posts after a silence (180 days by default) or changes its
  email address, which is how a stolen account usually starts posting. It can also start again
  after a password change, which is off by default. **Monitor all users**
  can be turned on to check every post instead, which also catches a compromised account that
  keeps posting under the same address, and accounts that post harmlessly for a while before
  starting. Edits are judged the same way: an
  account that has left the window can edit links into its earlier posts unchecked, which only
  **Monitor all users** prevents. Administrators, and anyone whose
  group can hide discussions, are exempt either way

- **Hold New Accounts by Email Domain**: List email domains whose new accounts have every post
  held for approval, whatever it says. A listed domain covers its subdomains. "New" is the post
  count and age window above; **Monitor all users** does not extend it, so an account can still
  get out of the hold. Held posts count towards the post count only once approved, so an account
  leaves the hold once moderators have approved enough of its posts and it is old enough. Only new
  posts are held: edits, including edits to a post once it is approved, are left to the content
  filter. It applies with the content filter switched off, and the same accounts are exempt. Held
  posts carry a `held_email_domain` flag naming the domain that matched, which moderators who can
  see flags will see

- **Flexible Actions**:
  - Automatically flag suspicious content for moderator review
  - Send suspicious content to the approval queue
  - Separate thresholds for flagging and for hiding, so borderline content can be reviewed without disappearing

- **Custom Flag Type**: Uses a dedicated `spam` flag type with prominent score display to distinguish automatic detections from user reports

- **Configurable via Admin UI or Code**: Full configuration through the admin panel, or use `extend.php` for advanced customization

### Profile Fields

The same detectors run over the parts of a profile a spammer can write into. A profile field has no
approval queue to sit in, so the save is refused rather than hidden — the value is never stored, and
never has a window in which it is publicly visible.

- **Username** — always checked
- **Nickname** — when `flarum/nicknames` is enabled. A nickname is the display name that follows the
  user onto every post they make
- **Bio** — when `fof/user-bio` is enabled
- **Custom profile fields** — when `fof/masquerade` is enabled. A website field is expected to hold a
  link and an email field an address, so the URL or email check is skipped for those; the other
  detectors still apply. A masquerade answer is judged by its owner, so the staff exemption below
  does not cover a moderator editing someone else's answers

Only fields a request actually changes are examined, so a user carrying an older value is not locked
out of editing the rest of their profile. Administrators and anyone who can hide discussions are
exempt, and so are users past the monitoring window unless **Monitor all users** is on.

### User Management

- Set default actions to be processed when a user is marked as a "spammer"
- Select either "delete" or "suspend" for users
- Select "delete", "hide" or "move to tag" for spam discussions
- Select either "delete" or "hide" for spam replies
- Deleting needs the same permission as deleting through Flarum itself: **Delete discussions
  forever** and **Delete posts forever**, globally or in the tags the content is in, and for the
  account core's `user.delete`, which only administrators have unless an extension grants it.
  Marking someone as a spammer only needs **Mark user as spammer**: a moderator without a delete
  permission is not offered that option, a default set to delete is not applied for them, and
  content they may not delete or cannot see is hidden instead
- Clears the user's bio when `fof/user-bio` is enabled
- Deletes the user's `fof/masquerade` answers
- Removes the user's avatar — often the payload itself, and left behind on every hidden post
  otherwise. The image files are deleted too, including when the account is deleted outright
- Records actions to `flarum/audit` when that extension is enabled

### StopForumSpam Integration

Checks new registrations against the [StopForumSpam database](https://www.stopforumspam.com/) before
the account is created. The check is synchronous — it is not queued — so an account cannot be created
and used in the seconds before a background job would have run.

Choose a mode on the **StopForumSpam** tab. **Online API** preserves the current lookup and
reporting settings on upgrade. **Disabled** turns off checks, downloads and reporting.

#### Offline blocklists

Your forum checks registrations locally against [downloaded blocklists](https://www.stopforumspam.com/downloads).
It sends no user data or spam reports to StopForumSpam, even if you have an API key saved.

Offline checks are limited to IP ranges, email domains and username patterns. Checking
individual email addresses or setting confidence and frequency thresholds requires **Online API**.

**Checks start after the first successful download.** When you save offline mode, Flarum's
[scheduler](https://docs.flarum.org/scheduler/) starts the first download on its next run,
usually within a minute. It checks the lists hourly and downloads them once a day or sooner
if the shared file goes missing. Failed downloads are retried on the next hourly check.

The **StopForumSpam** tab shows the last update and warns if the lists are missing or more than
two days old. If an update fails, your forum keeps using the last available lists.

To download the lists immediately, run `php flarum fof:anti-spam:update-blocklists` from
your Flarum installation directory.

Avoid clearing Flarum's cache during a blocklist update. Doing so can let a second update
start before the first one finishes.

If you use **multiple servers or containers**, run one scheduler. Run manual updates on the
same instance unless all instances running updates share a cache that supports atomic locks.

Each server needs access to the private Flarum disk `fof-anti-spam-blocklists` before it can
check registrations. Use a shared driver or mount the same persistent storage at
`storage/fof-anti-spam`. With the local driver, run the scheduler and PHP workers under the
same user ID. Keep `storage/fof-anti-spam-cache` writable on each server so it can check
registrations locally, even during a storage outage.

See the [StopForumSpam data licence](https://www.stopforumspam.com/license).

#### Online API

- **No API key is required to check registrations.** A key is only needed to submit spammers back to
  the database. Without one you still get listings, blacklists, the toxic domain, username and
  network wildcards, Tor exit node detection and confidence scoring
- Covers both registration routes, including OAuth (`fof/oauth`, `fof/passport`), because both reach
  the same API endpoint
- Configurable confidence and frequency thresholds
- Optionally ignore listings older than a given number of days — a sighting from years ago says
  little about who is registering today. Blacklisted domains and networks are always honoured
- Optionally refuse Tor exit nodes
- Optionally refuse whole networks by ASN. StopForumSpam returns the network number on every lookup,
  including for addresses it has never seen, and almost nobody browses a forum from a hosting
  provider
- Regional endpoint selection for compliance
- Blocked attempts are recorded, with the API's verdict, and listed in the admin panel. Each entry
  explains what StopForumSpam reported per field, and which of your rules actually fired, rather
  than leaving you to read raw JSON — the full payloads stay one click away
- The list is searchable with `key:value` filters (`provider:github`, `reason:blacklisted`,
  `attemptedAt:2026-01-01..2026-02-01`), with the available filters shown as clickable examples
- If StopForumSpam cannot be reached, the admin panel shows a warning. A failed lookup alone
  does not block registration
- With an API key, blocked attempts can be reported back to StopForumSpam. Only attempts whose email
  or username StopForumSpam already lists are reported, at most once a day per identity — a block
  from Tor, a denied network, or a score against the address alone is never reported, since none of
  those says anything about the person
- OAuth registrations are checked against the email and username the provider supplies, which are
  what the account actually receives

### Dashboard Statistics

A **Spam Defence** widget on the admin dashboard reports how the forum is holding up, each figure
against the previous seven days so a raw total is not left to speak for itself:

- Registrations blocked
- Users marked as spammers — requires `flarum/audit`
- Posts flagged as spam — requires `flarum/audit`
- Spam flags currently awaiting review

Registrations blocked comes from this extension's own table. The two audit-backed counts are read
from the audit log rather than counted live, because that is the only durable record:
`flarum/flags` deletes a flag row when it is dismissed, and again when its post is deleted — which
is what marking the author as a spammer does. A count from that table would fall as moderators
worked through it. The flags table is still read for the one question it can answer honestly: how
many spam flags are open right now.

Both audit-backed figures count from the point `flarum/audit` is installed onward.

Below them, **posts caught this week** says what caught each spam post and how often moderators
disagreed, against the previous week:

- By the content filter's rules: the score crossed the flag or spam threshold without the AI
- By the AI: only the AI's score carried it across
- Reported as spam by members, with how many of those the AI had judged clean

A catch is overturned when a moderator approves the post or dismisses its flags, and confirmed when a
moderator hides or deletes it or its discussion, which marking the author as a spammer does. Authors
removing their own posts decide nothing. These counts are kept in this extension's own table, so they
need no other extension, and records older than a year are deleted. With the AI check on, its section
on the Content Filter tab gives its last 30 days the same way, beside the score that tunes it.

The widget is self-contained: it needs no other extension to display, and styles itself rather
than borrowing from one.

### Registration Rate Limiting

Flarum limits how often somebody can post, but not how often they can create accounts. This
extension adds a minimum interval between registrations from the same address, covering both
registration routes. Admins creating accounts by hand are exempt. IPv6 addresses are grouped by their
/64 network, since a single subscriber is routinely given a whole /64.

Bear in mind that offices, schools and mobile networks put many people behind one address. Set the
interval to `0` to switch it off.

### Sign-up Honeypot

A trap for form-filling bots StopForumSpam has not seen yet. Off by default; turn on **Trap
form-filling bots** on the **Sign-ups** tab.

- The sign-up form gets a field people never see: moved off-screen, hidden from screen readers and
  skipped by the keyboard. A bot filling in every input fills it, and the sign-up is refused
- The page carries a signed timestamp from when it was served. A form sent back faster than a
  person could manage (3 seconds by default, configurable) is refused, as is one carrying a
  timestamp the server never issued. Each page view's token covers a few sign-ups and lasts a day,
  so one fetched page cannot be replayed indefinitely. OAuth sign-ups, which return to a pre-filled
  form, are not held to the minimum time
- Both checks run before the StopForumSpam lookup, so a trapped bot costs no request off-site.
  Nothing is sent anywhere and nothing is asked of real people
- A sign-up the trap refuses is told only that it could not be completed, not that it was found
  in a spam database: a person whose password manager filled the hidden field never was
- Refused attempts are recorded in the blocked registrations list with the reason (`honeypot`,
  `tooFast`, `formToken`, `noForm`), and are never reported to StopForumSpam: they say something
  about the client, nothing about the identity it typed in
- Sign-ups through the OAuth form are checked the same way. Admins creating accounts are exempt

**Strict mode** also refuses guest sign-ups sent without a form token, as scripts posting straight
to the API do. A script that fetches a page first does get a token, so this raises the bar rather
than closing the door. Leave it off if an app, an SSO bridge or another tool creates accounts through
the API. Someone on a page left open for over a day is asked to reload rather than refused.

If a CDN caches whole pages for guests, every visitor shares the cached page's token and it goes
stale; exclude the forum's pages from such caching before turning strict mode on.

It will not stop bots written for Flarum that render the page and wait, or people paid to sign up;
StopForumSpam and the content filter are there for those.

### Blocked Registration Retention

Every blocked attempt is kept by default. To stop the list growing without end, set **Delete
blocked registrations after (days)** on the Sign-ups tab. Older attempts are then deleted once a
day by the scheduled `fof:anti-spam:prune-blocked-registrations` command, which needs Flarum's
scheduler running (a cron job that runs `php flarum schedule:run` every minute); it can also be run
by hand. Deleted attempts no longer count towards the dashboard's totals, chart and breakdowns.
Below 14 days the dashboard's comparison with the week before is skewed, as part or all of that week
has already been deleted.

## Configuration

### Basic Setup (Admin UI)

All settings are in the admin panel under Extensions → FoF Anti Spam, on the tabs below. Unsaved
changes are kept when you switch tabs, a tab with unsaved changes is marked, and Save saves the
changes on every tab. The admin search finds each setting and opens its tab.

- **Sign-ups**: the honeypot, and the interval between registrations from one address
- **StopForumSpam**: the registration lookup, what it checks and when it blocks, Tor and network
  blocks, and reporting with an API key
- **Content Filter**: who is checked, the detectors, thresholds and automatic actions, allowed
  domains, blocked words and advanced patterns
- **Spammer Actions**: the defaults offered when a moderator marks a user as a spammer
- **Blocked Registrations**: every refused sign-up, with the reason
- **Permissions**: who may mark users as spammers

To set up the content filter, on the **Content Filter** tab:

1. Enable content filtering
2. Configure user targeting (monitor everyone, or new accounts: until both a post count and a number
   of hours since the first post are passed, starting again after a long silence or an email
   change)
3. Enable detectors (phones, local-format phones, emails, URLs, repeated posts) and set the
   posting rate limit
4. Set spam score thresholds
5. Configure automatic actions (flag/unapprove)
6. Add allowed domains and blocked words

### Advanced Configuration (extend.php)

For programmatic configuration or version-controlled settings, you can configure the extension in
your forum's `extend.php`:

```php
use FoF\AntiSpam\Extend\ContentFilter;
use FoF\AntiSpam\ContentFilter\Detectors\PhoneDetector;

return [
    // ... your other extenders ...

    // Configure content filtering
    (new ContentFilter())
        // Enable/disable content filtering
        ->enabled(true)

        // User targeting: monitor every user, not just new accounts. Supersedes the
        // windows below, which an account clears until something restarts them
        ->monitorAllUsers()

        // User targeting: an account is monitored until it is past both of these. Held posts
        // do not count towards N, and the hours run from its first public post, not from
        // registration, so leaving an account unused before posting gains nothing
        ->monitorUsersUpToPostCount(5)
        ->monitorUsersUpToHoursOld(24)

        // User targeting: an account that posts after this many days without a public post is
        // monitored again from its first post back, as is one whose email address changes.
        // 0 turns off the silence; a new email address still restarts the window
        ->monitorUsersReturningAfterDays(180)

        // User targeting: also monitor an account again from its first post after its
        // password changes. Off by default
        ->monitorUsersAfterPasswordChange()

        // Hold every post from new accounts on these email domains (and their subdomains)
        // for approval. Added to the domains listed in the admin panel
        ->holdPostsFromEmailDomains(['example.com', 'example.org'])

        // Domain allowlist
        ->allowDomain('youtube.com')
        ->allowDomain('github.com')
        ->allowDomains(['stackoverflow.com', 'wikipedia.org'])

        // Custom domain validation
        ->allowDomainCallback(function ($uri, $user) {
            return str_ends_with($uri->getHost(), '.mycompany.com');
        })

        // Block specific patterns (regex)
        ->blockPattern('/\b(viagra|cialis)\b/i', 'Pharmaceutical spam')
        ->blockPattern('/\bcrypto\s*currency\b/i', 'Cryptocurrency spam')

        // Enable/disable detectors
        ->blockPhoneNumbers(true)
        ->blockLocalPhoneNumbers(true)  // Numbers with no country code; off by default
        ->blockEmailAddresses(true)
        ->blockUrls(true)
        ->blockRepeatedPosts(true)
        ->holdPostsAfterCatch(true)  // Hold a new account's posts while one is held as spam

        // A monitored account's posts beyond 5 within 10 minutes score as spam. 0 posts turns it off
        ->limitNewAccountPosts(5, 10)

        // Spam score thresholds (0-100)
        // Most matches score 50 points; a bare hostname in a post scores 30
        ->spamScoreThreshold(50)  // At or above this, content is hidden
        ->flagScoreThreshold(30)  // At or above this, content is flagged for review

        // Enable automatic actions
        ->enableAutoUnapprove(true)  // Requires flarum/approval
        ->enableAutoFlag(true)        // Requires flarum/flags

        // Which account raises automatic flags
        ->assignFlagsToModerator(1)  // User ID; without it, the account chosen in the admin panel

        // Disable specific detectors if needed
        ->disableDetector(PhoneDetector::class)

        // Add a detector of your own (a DetectorInterface, resolved from the container). Its score
        // is added to the built-in detectors'. It runs for established members too: extend
        // AbstractDetector and call shouldMonitorUser() to keep to the monitoring window.
        ->detector(MyDetector::class),
];
```

Configuration set via `extend.php` takes precedence over the same setting in the database. Note that
the admin panel does not currently mark those settings as read-only: the field will still be
editable and will still save, but the value from `extend.php` is the one that applies.

Settings that are not part of the content filter — the StopForumSpam options, the registration
interval, spamblock defaults — are configured through the admin panel only.

### Registration policies

Register a policy in your forum's `extend.php` to apply your own sign-up rules.
Flarum resolves the policy and its dependencies from the container.

```php
use FoF\AntiSpam\Extend\RegistrationPolicy;
use FoF\AntiSpam\Registration\Decision;
use FoF\AntiSpam\Registration\PolicyInterface;
use FoF\AntiSpam\Registration\RegistrationAttempt;

class ForumPolicy implements PolicyInterface
{
    public function decide(RegistrationAttempt $attempt): Decision
    {
        return $attempt->request->getHeaderLine('User-Agent') === 'ExampleBot/1.0'
            ? Decision::block('ExampleBot matched the local bot list')
            : Decision::defer();
    }
}

return [
    // ... your other extenders ...
    new RegistrationPolicy(ForumPolicy::class),
];
```

Policies run on the `users.create` request after the honeypot and any StopForumSpam lookup,
before Flarum validates the account. This covers both `/register` and direct API sign-ups.
FoF skips accounts created by administrators and requests missing both email and username.

Use the attempt's `ip`, `provider`, `email` and `username` for the values FoF checks. Email and
username from a registration token take precedence over submitted values. Either may be absent.

`$attempt->request` contains the headers and raw fields submitted by the visitor. Treat them as
untrusted input. For example, an OAuth provider can supply a different nickname and extensions
can change fields before the account is saved. Avoid logging the request because it can contain
passwords and tokens.

Policies also run when StopForumSpam is disabled. `$attempt->sfsResponse` is `null` if FoF skipped
the lookup. A failed lookup returns a response with `success` set to `false`. A successful lookup
can include results for fields disabled in the admin panel. Treat the response as read-only.

- `Decision::defer()` leaves the decision to the other policies and the built-in checks.
- `Decision::allow()` overrides the built-in StopForumSpam checks. Other policies can still block
  the attempt, and normal sign-up validation still applies.
- `Decision::block()` stops evaluation and wins over any allow. Find these attempts with
  `reason:policy` in the blocked registrations list.

If resolving or running a policy throws an exception, registration stops and Flarum handles
the error. FoF neither records a block nor reports the visitor. If your policy can safely
skip a check, catch the specific error in `decide()` and return `Decision::defer()`.

You can pass a short explanation to `Decision::block()`. Only administrators see it in the
registration details. Visitors get the usual spam filter message. FoF stores up to 300 characters
of plain text. Keep personal data and credentials out of the explanation.

When only a policy blocks a sign-up, FoF omits the form and provider payload from the log
and sends no spam report. If StopForumSpam checks also block the attempt, the usual logging
and reporting settings apply.

## How Content Filtering Works

### Spam Score System

The content filtering system uses a point-based spam scoring mechanism:

- Each detector awards **50 points** per match (capped at 80 points per detector, or 100 for the
  pattern detector). The exception is a bare hostname in a post, such as `suspicious-site.com`
  without a scheme or `www.`: nobody can click it, so it scores **30**
- Multiple detections stack up to create a cumulative score, capped at 100
- Two thresholds, both configurable:
  - **Flag threshold** (default **30**) — at or above this, content is flagged for moderator review
  - **Spam threshold** (default **50**) — at or above this, content is also hidden pending approval

Flagging deliberately starts below hiding, so a weak signal can be put in front of a moderator
without taking the content down.

**Example**: A post containing both a phone number and an email address scores 100 points, which is
flagged and hidden. A single indicator scores 50, which is also both. A single bare hostname in a
post scores 30, so it is flagged for a moderator but stays visible. Anywhere else it counts the full
50: a title is shown on every discussion list, and a profile field can only be refused.

### Custom Flag Type

This extension uses a custom `spam` flag type for automatic detections:

- **Spam score** is stored in the flag's `reason` field
- **Detection details** are stored in the `reason_detail` field, one reason per line, each naming
  what tripped it: the links (scheme and host), email addresses or phone numbers, up to five of
  each, or the text a pattern matched. The matches are shown to moderators on the flag only; the
  log keeps the reasons without them
- **Edits** to a flagged post do not clear the flag, even when the edit removes what tripped it.
  The post's new text is checked again, and the result is added under the original detection
  ("Edited … : the edited text trips no content check", or what it trips now). The latest five
  notes are kept. A moderator still decides whether to approve the post or dismiss the flag
- **Display format**: "Automatic Spam Detection - score {score}"
- **Raised by** the account chosen in the admin panel, picked by name with a search-as-you-type
  selector, or with `assignFlagsToModerator()` in code. Left unchosen, the first administrator
  raises them. If a chosen account no longer exists, the first administrator raises the flag
  instead, the settings page says so, and a warning is logged
- Provides clear visual distinction from user-reported flags

Posts held because of their author's email domain carry a `held_email_domain` flag instead. It has
no author, like the approval extension's own flag, and its `reason` is the listed domain that
matched: "Held for approval: new account with an email address on {domain}".

### Detection Methods

**Phone Number Detector**
- Matches international phone numbers with a `+` or `00` prefix and 9 to 15 digits, spaced, dashed,
  dotted, bracketed or split by colons: `+1234567890`, `00 123 456 7890`, `+44 (0)20 7946 0958`,
  `+(91) 98765 43210`, `+62 (0815:9933:929)`, `+62815:99:33:929`. A colon joins groups unless
  they read as a clock time (one or two digits on their own, a colon, two more), so `GMT+1 18:30`
  is not taken for part of a number
- Also matches a number without the prefix, 10 to 15 digits, when a word naming a way to ring or
  message someone comes at most three words before it, in the same sentence and paragraph
  (WhatsApp, WA, phone, tel, SMS, hotline, contact, call center, call me, hubungi, teléfono and a
  few more): `WhatsApp BRI di 62815 993 3929`. Without such a word a bare run of digits is left
  alone, as it is far more often an order number, an amount or a timestamp. So is one labelled as
  something else (`contact support about order number 10012345678`), a date and an IP address.
  `call` on its own is not enough (`call the API`). A number that starts with `0` is a local
  one (below)
- Digits from any script count and spaces of any width, so fullwidth digits, no-break spaces and
  dashes of any kind do not slip through; nor does a number glued to a word (`call+91…`) or
  followed by more digits
- Letters written for digits are read as the digits: `O`, `o`, `I` and `l` in a run with a real
  digit (`O8577OOOO217`), and a group of two or more of them among digit groups
  (`0857 OOOO 0217`). Words without a digit next to them (`Oil`, `I`) are left alone
- Dates, times, large numbers, sums and the `00` inside numbers such as `1000` are not matched: the
  prefix must start a token, and a country code never begins with 0

- **Local format** (off by default; **Also detect phone numbers in local format**, or
  `blockLocalPhoneNumbers()`): numbers written for callers in the same country, with a leading `0`
  and 10 to 13 digits: `0811-2506-6288`, `0815:9933:9290`, `07700 900123`, `(021) 5555 1234`, `01 23 45 67 89`,
  `081125066288`. They are harder to tell apart from dates and reference numbers, so the shape is
  stricter: the area or operator code is 3 to 5 digits (unless the number is five pairs), no group
  is a single digit, and anything glued to a word on either side, or after `#`, `:`, `=`, `/`,
  `-` or a bracket that itself follows one of those, is left alone. That means `WA:0811…` is not counted either. Short codes such as `1500888`
  are not counted. A number with a country code counts once, as an international number

**Posting Rate Detector**
- New accounts only: inside the post count or age window, even with **Monitor all users** on. A
  regular answering six threads in ten minutes is helping
- Counts the account's posts in other discussions, including ones waiting for approval or
  hidden, over the last **10** minutes. Once it has made **5**, every further new post scores 50
  until it slows down. Posts in the discussion being posted in are left out, so a new member going
  back and forth with whoever is helping them is not caught; spam goes everywhere. Both numbers are
  set under **Posting Rate**, or with `limitNewAccountPosts()`; 0 posts turns it off, and a blank
  field or a window of 0 minutes keeps the default
- The flag gives the limit, not the count, which could include posts in tags the moderator cannot
  see
- Edits are not posting again and are not counted. Discussion titles and profile fields are not
  checked

**Repeated Post Detector**
- New accounts only, like the posting rate: a regular pasting the same answer to the same question
  is helping
- Scores 50 when the account's post says the same as one of its 20 most recent posts,
  including ones waiting for approval or hidden by a moderator, after case, spacing, punctuation and
  formatting are removed. Posts the author deleted, or in a discussion they deleted, do not count,
  so posting in the wrong place and posting again in the right one is not a repeat
- Posts are compared as stored, so mentions, links and formatting (`**`, `[b]`) compare the same
  however they were typed
- An edit is compared with the author's other posts, later ones included, unless it leaves the words
  as they were (a punctuation fix). An edit of someone else's post is not checked for repeats
- Posts shorter than 40 characters once normalised (`Thanks, that worked for me!`) may be repeated

**Earlier Catch Detector**
- New accounts only, like the posting rate. A spammer whose post is held rewrites it until a version
  gets through, so once a new account has a post held as spam, its later new posts score the spam
  threshold and are held too
- The account is released when a moderator approves its latest held post or dismisses its flag,
  including a post held only for following one. A post the moderator hid or deleted keeps it held. A
  post that was only flagged and left published counts once a moderator hides or deletes it, and
  dismissing its flag releases nothing. One still waiting for the AI, and one only members
  reported, do not count. A post the AI alone held counts once a moderator decides on it, so a
  discussion title written to talk the model round can't hold someone's every later post
- A post held only for following one isn't counted as a catch on the dashboard
- On by default: **Keep holding after a post is held**, or `holdPostsAfterCatch()`

**Email Detector**
- Matches email addresses, such as `spam@suspicious-site.com`
- Package pins and git remotes (`flarum/core@2.0.2`, `react@18.3.1`, `git@github.com:org/repo`) are
  not addresses
- Addresses on your allowed domains, or on reserved example domains, do not count

**URL Detector**
- Matches URLs with a scheme (`http://suspicious-site.com`), protocol-relative URLs
  (`//suspicious-site.com`), `www.` prefixed hosts (`www.suspicious-site.com`) and bare hostnames
  (`suspicious-site.com`). Dropping the scheme costs a spammer nothing, so it earns them nothing
- Checks the host against your allowlist; your forum's own domain is always allowed, and so are
  `localhost`, loopback and private network addresses, and the reserved example names
  (`example.com`, `*.test`, `*.example`, `*.invalid`)
- A bare hostname must end in a recognised TLD before it counts, so `README.md`, `extend.php` and
  `main.rs` are not mistaken for links. Country codes that are also English words or common
  identifiers (`it`, `in`, `is`, `to`, `id`, `at`, …) are left out for bare hostnames, so
  `user.id`, `arr.at()` and a sentence missing its space (`that.It`) are not links either. With a
  path they count again, which is how `t.me/…`, `wa.me/…`, `youtu.be/…` and `amzn.to/…` are written,
  and an explicit link on any of them is always caught

**Pattern Detector (Blocked Words)**
- Case-insensitive matching
- Whole word boundary matching (e.g. "viagra" matches "viagra" but not "niagara"). In usernames, `_`
  separates words, so `cheap_viagra_deals` is caught; elsewhere `_` is a word character
- Supports multi-word phrases (e.g. "crypto pump")
- Advanced: Custom regex patterns via the admin panel or `extend.php`

**AI Spam Check** (with `flarum/ai`)
- Asks an AI model whether a monitored account's post, discussion title, display name or bio is
  spam. Turn on the "Spam checks" feature, and choose its connection, model and
  daily token limit, on flarum/ai's admin page (flarum/ai 2.1.0-beta.3 or later). It runs for the
  forum itself, so there's no permission to grant
- Adds 50 points when the model calls something spam, the default spam threshold, so the AI alone
  holds a new discussion, or a reply in the author's own discussion, for approval, and refuses a
  profile field. The flag gives the model's reason. A reply in someone else's discussion and a renamed
  title count at most one point below the spam threshold, so the AI alone only flags them: the first
  is sent with a title another member wrote, and a renamed title hides other members' replies with
  it. Set the score on the Content Filter tab. With 0, nothing is sent
- With the score lowered below the spam threshold, a verdict the model is at least **90%** sure of
  still counts as much as the spam threshold on a new discussion, or a reply in the author's own
  discussion (**Confidence at which the AI alone can hide content**; 0 turns it off). Other replies,
  renamed titles and profile fields count only the score. A published post is still only flagged. A post the AI holds
  with spam flags turned off gets an approval flag, so moderators still see it
- It only ever adds to the score, so content that talks the model round gets no further than it would
  without AI
- The model is only asked when its score could change the outcome: not when the other detectors
  already hold the content, nor for a profile field the score can't push to the spam threshold. With
  the defaults, that is every new post and profile field from a monitored account, so a profile save
  waits for the call. A new discussion is one call, for its first post, with the title alongside. The same text is judged once
  an hour, and one account can cause at most 20 calls an hour, so editing in a loop can't spend the
  daily limit
- Set a daily token limit for the feature on flarum/ai's page: the per-account cap doesn't stop many
  new accounts from causing many calls, and with a limit used up the check stops until the next day
- Not sent: discussions marked private (fof/byobu's, and discussions awaiting approval, unless
  it's only the AI hold below that holds them), fof/masquerade answers, guests' posts, usernames, and anything written while signing up, which
  would make every applicant wait for the call. Content in tags with restricted visibility is sent,
  as are replies awaiting approval in public discussions
- After a call fails, none is made for a minute, so an outage doesn't make every post wait
- The post and its discussion's title go to your AI provider, with a little about the account: its
  age, roughly (`under an hour`, `under a day`, …), and how many posts it made in the last hour and had
  caught as spam before, each counted up to 10. The model's own earlier verdicts count only once a
  moderator confirms them. Nothing that identifies it, and nothing from private
  discussions. A post is judged once it is saved, by a
  queued job, so with a queue worker nobody waits for the model; on Flarum's default sync queue
  the job runs at the end of the request, which then waits for it. If a call fails, times out (10 seconds) or a limit is used up, the other detectors decide
  alone. An edit is judged too, but the AI's verdict only flags a published post that was edited, never
  hides it; the call is counted against the editor.
  Discussion titles when renamed, and profile fields, are judged while they are saved
- **Hold posts the AI could hide until it has judged them** (on by default): when the AI's score
  could carry a new post to the spam threshold, which with the defaults is every new
  discussion from a monitored account and its replies in its own discussions, the post waits hidden,
  marked for moderators as
  "Being checked by AI", and is published when the AI clears it. Without it, such a post is published
  at once and hidden afterwards if the AI calls it spam, after its notifications have gone out. A held
  post the AI hasn't judged within 10 minutes is published by the scheduled
  `fof:anti-spam:settle-held-posts` command, so the hold needs Flarum's scheduler running (a cron job
  that runs `php flarum schedule:run` every minute). A moderator who approves,
  hides or deletes a held post first has the last word: the verdict then only adds a flag. A post
  something else holds too, such as flarum/approval or a held email domain, stays for a moderator

## Deployment note: client IP addresses

Registration checks, the blocked-registration log, the recorded registration address and the
registration interval all identify a visitor by `REMOTE_ADDR`. Forwarding headers such as
`X-Forwarded-For` and `CF-Connecting-IP` are deliberately ignored, because anyone who can reach your
site directly can set them, and honouring them would let a spammer choose the address you check and
rate limit against.

If your forum sits behind Cloudflare, a load balancer or a reverse proxy, configure that layer to
put the real client address into `REMOTE_ADDR` — for example Cloudflare's `mod_remoteip` for Apache,
or nginx's `real_ip` module. Without it every visitor looks to this extension like your proxy.

## Requirements

- Flarum 2.1+
- PHP 8.3+ (inherited from Flarum 2.0)
- `flarum/approval` and `flarum/flags` — both are hard dependencies, installed by Composer

### Optional integrations

Each is used when present and simply not offered when absent:

| Extension | What it adds |
| --- | --- |
| `flarum/audit` | Records spamblocks and automatic spam flags, which the dashboard widget then reports |
| `flarum/suspend` | Suspends a spammer's account rather than leaving it active |
| `flarum/nicknames` | Checks nicknames for spam, as usernames already are |
| `fof/user-bio` | Checks bios for spam, and clears them when a user is marked as a spammer |
| `fof/masquerade` | Checks custom profile answers for spam, and clears them when a user is marked as a spammer |
| `flarum/tags` | Moving a spammer's discussions to a quarantine tag |
| `flarum/gdpr` | Marks the address an account registered from as personal data |
| `flarum/ai` | An AI model judges what monitored accounts write, alongside the other detectors |
| `fof/oauth`, `fof/passport` | OAuth registrations are checked on the same route as ordinary ones |

## More integrations

Future integrations with extensions such as `fof/upload`, and more, are planned soon.

## Installation

Install with composer:

```sh
composer require fof/anti-spam:"*"
```

## Updating

```sh
composer update fof/anti-spam
php flarum migrate
php flarum cache:clear
```

If you translate or override `fof-anti-spam.forum.message.stopforumspam.blocked`, move your
translation to `fof-anti-spam.forum.message.registration.blocked`. Keep the message generic
because both StopForumSpam and custom policies use it.

## Links

- [Packagist](https://packagist.org/packages/fof/anti-spam)
- [GitHub](https://github.com/FriendsOfFlarum/anti-spam)
- [Discuss](https://discuss.flarum.org/d/33698)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
