# TradingCard101 — porting the Kit email integration and the members-area work

Companion to `PORTING.md`. That document covers the original sports → gaming
fork; this one covers everything added to SportCard101 **since** that fork:
the Kit (ConvertKit) broadcast integration, mailing-list sync with pause and
unsubscribe, the free/Pro tier changes, and two data-quality fixes.

Scope on the SportCard101 side: **25 files, ~1,976 lines added**, across ten
merged pull requests. The complete diff is in
`reference/sportcard101-full.diff` — for reading, not for applying (see
"Why there is no patch to apply" below).

Your Kit tag is **`tradingcard101`**.

---

## Contents of this bundle

```
PORT-GUIDE.md                        this file — read it first
drop-in/
  src/Kit.php                        NEW — complete, namespace already TradingCard101
  src/MailList.php                   NEW — complete, namespace already TradingCard101
  superadmin/broadcast.php           NEW — complete
drop-in-verification/                see §1 — email verification
  src/EmailVerify.php                NEW — complete
  src/SignupGuard.php                NEW — required by verify.php
  verify.php                         NEW — complete
  migrations/2026_email_verify.sql   fallback if ALTER is not permitted
tests/
  verify-test.php                    run this against YOUR tree to prove §1
  verify-stub.php                    stub mailer it uses
  README.txt                         how to run it
reference/
  sportcard101-full.diff             the whole change, for reference
  files-changed.txt                  per-file line counts
```

Files under `drop-in/` are **finished and can be copied straight in**. They
were taken from the working SportCard101 code, renamed to
`namespace TradingCard101`, and checked — see "What was verified" at the end.
Nothing in them is sport-specific.

Everything else in this guide is an **edit to a file you already have**. Do
not copy SportCard101's versions of those files over yours: they carry the
sports branding and the `sport`/`rookie`/`hof` naming your fork deliberately
replaced with `game`/`first_ed`/`chase`. Copying them would undo that.

### Why there is no patch to apply

The two trees diverged at the fork. `git apply` fails on most of these files
because the surrounding lines differ — `card_sports()` vs `card_games()`,
`PSA/BGS/SGC` vs `PSA/BGS/CGC`, and so on. The diff is included so you can
see precisely what changed; apply it by hand, file by file, using the
sections below.

---

## 1. Email verification (decided: porting it)

**TradingCard101 has no email verification.** Your `signup.php` calls
`Auth::attempt()` and drops the member straight into `/member/`. There is no
confirmation step anywhere in the codebase, and no `email_verified_at`
column.

This is a prerequisite, not a nicety, because the mailing-list design hangs
off it. SportCard101 pushes a member to Kit **when they confirm their
address, not when they sign up**:

- confirming proves the inbox is real and belongs to whoever typed it;
- unconfirmed signups bounce, and bounce rate is what wrecks sender
  reputation — once that goes, your broadcasts land in spam for everyone;
- Kit bills per subscriber, so bogus addresses cost money every month.

It is the largest single piece of this port. Do it first: §4 depends on it.

### 1.1 Three new files

Copy all three from `drop-in-verification/`. They are complete, already
`namespace TradingCard101`, and need no edits.

| File | What it does |
| --- | --- |
| `src/EmailVerify.php` | Issues and checks tokens, sends the mail, self-migrates the schema |
| `src/SignupGuard.php` | Rate-limits by IP, plus a honeypot field |
| `verify.php` | The landing page for the emailed link, and the resend form |

`SignupGuard` is **not optional**. `verify.php` uses it to throttle the
resend form; without it the file fatals, and more importantly an unthrottled
resend endpoint lets anyone mail an arbitrary address on demand through your
server. It is self-migrating too (`ensureTable()` creates `signup_attempts`).

### 1.2 Schema

`EmailVerify::ensureColumns($pdo)` adds `email_verified_at`, `verify_hash`
and `verify_sent_at` to `users` on first run, in the house probe-then-ALTER
style. **No manual SQL needed.** If your database user is not allowed to
ALTER, run `drop-in-verification/migrations/2026_email_verify.sql` by hand.

The important line in both paths:

```sql
UPDATE users SET email_verified_at = COALESCE(created_at, NOW())
 WHERE email_verified_at IS NULL;
```

**Every member who already exists is backfilled as verified.** Without it,
switching verification on locks out your entire live membership. This is the
single thing to get right.

### 1.3 Edit `src/Auth.php`

Your `attempt()` is byte-identical to SportCard101's apart from three
insertions. Add the property:

```php
/** Why the last attempt() failed: 'credentials', 'unverified', or null. */
public static ?string $lastFailure = null;
```

set it on the existing credential failure:

```php
if (!$u || $u['status'] !== 'active' || !password_verify($password, $u['password_hash'])) {
    self::$lastFailure = 'credentials';
    return false;
}
```

and add the new check immediately after it, before `session_regenerate_id()`:

```php
// Correct password, but the address was never confirmed. Admins are
// exempt so a mail outage can never lock the owner out of their own
// site, and EmailVerify::isVerified() returns true when the columns
// are missing, so an install that has not migrated is unaffected.
if ($u['role'] !== 'superadmin' && !EmailVerify::isVerified($pdo, (int) $u['id'])) {
    self::$lastFailure = 'unverified';
    return false;
}
self::$lastFailure = null;
```

Both exemptions in that comment matter. The superadmin one means a broken
SMTP config cannot lock you out of your own admin area. The un-migrated one
means the site keeps working normally between deploying the code and the
columns appearing.

Add `use TradingCard101\EmailVerify;` if `Auth.php` does not already import it.

### 1.4 Edit `signup.php`

Replace the auto-login with issuing a token. Where you currently have:

```php
Auth::attempt($pdo, $username, $password);
flash('success', 'Welcome to TradingCard101! Your free account is ready.');
redirect('/member/');
```

use:

```php
// No auto-login any more: the address has to be confirmed first.
$sent = EmailVerify::issue($pdo, (int) $id, $email, $username);
flash($sent ? 'success' : 'error', $sent
    ? 'Almost there — check ' . $email . ' for a confirmation link.'
    : 'Your account was created, but the confirmation email could not be sent. Try resending below.');
redirect('/verify.php');
```

Add `EmailVerify::ensureColumns($pdo);` near the top, and
`use TradingCard101\EmailVerify;`.

Note that signup still **succeeds** when the mail fails — the account exists
and they can resend. Do not make account creation depend on SMTP being up.

Your referral handling (`referrals` insert, `affiliate_code` lookup) is
unaffected; leave it exactly where it is, before this block.

> Optionally also wire `SignupGuard` into `signup.php` itself — `trapped()`,
> `tooMany()`, `record()` and `trapField()` — as SportCard101 does. Your
> signup form currently has no spam defence at all. That is a separate
> concern from verification, so it is your call.

### 1.5 Edit `login.php`

Tell an unverified member why they were refused, instead of "wrong
password", and offer a resend:

```php
if (Auth::$lastFailure === 'unverified') {
    // ... link them to /verify.php to resend
}
```

Without this they see a credentials error for a password that is correct,
retype it, and conclude the site is broken.

## 2. Order of work

Each step is usable on its own, so you can stop at any point and still have a
working site. Later steps depend on earlier ones.

| # | Step | Depends on |
| --- | --- | --- |
| 1 | Email verification | — |
| 3 | Kit class + settings + broadcasts | — |
| 4 | Mailing-list sync, pause, unsubscribe | 1 and 3 |
| 5 | Member-facing email controls | 4 |
| 6 | Keep affiliate links out of email | — |
| 7 | Free vs Pro tiers | — |
| 8 | Data-quality fixes | — |

---

## 3. Kit integration and broadcasts

### 3.1 Drop in the class

Copy `drop-in/src/Kit.php` to `src/Kit.php`. It is complete and needs no
edits. Your autoloader (`spl_autoload_register` in `src/bootstrap.php`) will
pick it up with no registration.

What it does: talks to Kit's **V4 API** at `https://api.kit.com/v4`,
authenticating with an `X-Kit-Api-Key` header. It creates broadcasts, looks
up and creates subscribers, manages tag membership, and lists tags.

### 3.2 The constraint that shaped the whole design

Read this before changing anything in `Kit.php` or `MailList.php`.

**Kit's API cannot reactivate a cancelled subscriber.** Verified against the
live V4 documentation:

- `POST /v4/subscribers` is an upsert, but the docs state explicitly that it
  **cannot change subscriber state**. Re-sending a cancelled address does not
  revive it.
- `PUT /v4/subscribers/{id}` accepts only `first_name`, `email_address` and
  `fields`. There is no state parameter.
- `POST /v4/subscribers/{id}/unsubscribe` returns 204 and is documented as
  *"consent-revoking and effectively permanent."*

So an unsubscribe is **one-way, for you as well as for the member**. If
someone unsubscribes and later wants back in, no code you write can undo it —
they have to re-subscribe through Kit themselves.

The only reversible lever in the entire API is **tag membership**:

```
POST   /v4/tags/{tag_id}/subscribers/{subscriber_id}    add
DELETE /v4/tags/{tag_id}/subscribers/{subscriber_id}    remove
```

That is why "pause" is built on tags and why it requires a configured tag id.
Pausing removes the member from the tag your broadcast targets; resuming puts
them back. The subscriber stays active at Kit throughout.

**Consequence you must not lose in the port:** if you have an API key but no
tag id, your broadcasts go to the whole list, so there is nothing to remove
anyone from — a "pause" would be a lie. `MailList::setPaused()` therefore
*refuses* in that configuration rather than recording a state it cannot
honour. Keep that behaviour.

### 3.3 Two gotchas worth knowing

**Draft vs send is governed solely by `send_at`.** Omit it or pass null and
Kit stores a draft. Pass a timestamp and it schedules. There is no separate
"send" flag. `kit_send_after_minutes` controls this.

**The tag endpoint wants `{}`, not `[]`.** An empty PHP array JSON-encodes to
`[]`, which Kit rejects where it expects an object. `Kit::call()` handles
this:

```php
$body = $payload === null ? null
    : json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES);
```

Keep that line. It is a one-character-looking bug that costs an hour.

### 3.4 Settings

Add these keys to `superadmin/settings.php`. SportCard101 groups them as
`$kitFields`, rendered in their own section and merged into `$allFields`.

| Key | What it is |
| --- | --- |
| `kit_api_key` | V4 API key. **Secret** — blank means keep the saved value |
| `kit_enabled` | Master on/off |
| `kit_tag_id` | **Numeric** id of your `tradingcard101` tag — see §3.5 |
| `kit_subject` | Broadcast subject line template |
| `kit_from_email` | Sender address |
| `kit_template_id` | Optional Kit template |
| `kit_public` | Whether the broadcast is publicly viewable |
| `kit_send_after_minutes` | 0 = draft; >0 = schedule that far ahead |
| `kit_gate_links` | Send "Log in to view" links instead of direct links |
| `kit_append_unsubscribe` | Append an unsubscribe line |
| `kit_last_sent` / `kit_last_error` | Written by the code, not user-editable |

> **A trap that bit me.** Saving iterates `$allFields`. A field added to
> `$allFields` but never *rendered* in the form gets blanked on the next
> Save, because `$_POST[$key] ?? ''` is empty for a field that was not on the
> page. If you add a settings group, render it in the same commit. A cheap
> guard: assert that every `$xxxFields` group present in `$allFields` also
> has a matching `foreach ($xxxFields ...)` in the template.

### 3.5 Finding the tag id

Kit's UI does not show tag ids anywhere obvious, and the API wants the
number, not the name. SportCard101 adds a button to Settings:

```php
// Not a redirect like the other test buttons: the whole point is to SHOW
// the ids, and a flash message is the wrong shape for a list you copy a
// number out of.
$kitTags = null; $kitTagsMsg = ''; $kitTagNow = 0;
if (isset($_GET['test']) && $_GET['test'] === 'kittags') {
    $cfgForTags = kit_config($config['kit'] ?? []);
    $kitTagNow  = (int) ($cfgForTags['tag_id'] ?? 0);
    [$ok, $kitTagsMsg, $kitTags] = Kit::tags($cfgForTags);
    if (!$ok) { $kitTags = []; }
}
```

with `<a class="btn" href="/superadmin/settings.php?test=kittags">🏷️ Find my
Kit tag IDs</a>` and a small table of id/name, marking the one in use.
`Kit::tags()` is already in the drop-in.

### 3.6 Config fallback

`kit_config()` in `src/helpers.php` follows the same settings-table-first,
`config.php`-fallback pattern as `ebay_config()` and `ai_config()`. Copy that
function and add a `kit` block to `config.sample.php`. Called with no
argument it falls back to `global $config`, which is what the cron path
needs.

### 3.7 Broadcast preview

Copy `drop-in/superadmin/broadcast.php`. It renders the exact HTML that would
be sent, so you can check a broadcast before it reaches anyone. Link it from
your alert-history page, and add the "Send to Kit" action there
(`superadmin/alerthistory.php`, +25 lines in the reference diff).

---

## 4. Mailing-list sync

Copy `drop-in/src/MailList.php` to `src/MailList.php`.

### 4.1 Schema

Self-migrating, in the house style — `ensureColumns()` probes for a column
and runs a guarded `ALTER TABLE` in a try/catch. **No manual SQL, no
migration file.** It adds four columns to `users`:

| Column | Purpose |
| --- | --- |
| `email_optout_at` | Member unsubscribed (local record) |
| `email_paused_at` | Member paused (local record) |
| `kit_synced_at` | When we last pushed them to Kit |
| `kit_status` | `active` / `paused` / `pause_failed` / `cancel_failed` / … |

Call `MailList::ensureColumns($pdo)` on any page that touches these:
`member/account.php`, `member/index.php`, `superadmin/members.php`, and your
signup or verify entry point.

### 4.2 The rule that matters most

**Record the member's wish locally first, and regardless of what Kit says.**

```php
// Record the member's wish FIRST and regardless.
self::mark($pdo, $userId, ['email_paused_at' => $paused ? date('Y-m-d H:i:s') : null]);
```

If Kit is down and you call Kit first, a member who clicked unsubscribe stays
on your list and keeps getting mail. That is the one failure in this feature
that is genuinely not acceptable, so the local flag is written before the API
call and is never rolled back on failure. The API error is recorded in
`kit_status` and surfaced to the admin through `kit_last_error`.

There is a test for exactly this (`maillist-down`): with Kit unreachable, the
member is still unsubscribed locally, `kit_status` becomes `cancel_failed`,
and the admin sees the error.

### 4.3 Where to hook the signup push

In `verify.php`, after `Auth::login()` succeeds. The supplied
`drop-in-verification/verify.php` **already contains this call** — it is
listed here so you know what it is doing and why it is wrapped:

```php
// Swallowed on purpose. Kit being down must not leave someone who
// clicked a valid link staring at an error instead of their account.
try {
    MailList::subscribe($pdo, (int) $u['id'], (string) $u['email'], (string) ($u['username'] ?? ''));
} catch (\Throwable $e) {
    try { set_setting('kit_last_error', date('M j, g:ia') . ' — signup push failed: ' . $e->getMessage()); }
    catch (\Throwable $ignored) {}
}
```

Signup must never fail because a third-party API is down.

### 4.4 Backfill

`MailList::backfill()` pushes existing members. Its selection is:

```sql
role='member' AND email<>'' AND email_optout_at IS NULL
  AND kit_synced_at IS NULL AND email_verified_at IS NOT NULL
```

Keep every clause. They are what make the operation safe to run twice: it
skips anyone already synced and anyone who opted out. With §1 done you will
have `email_verified_at`, so this works as written.

Expose it as a button in `superadmin/members.php`, limit 100 per press, next
to counts of on-list / not-yet-pushed / unsubscribed. Also add a `List`
column to the member table. Read `email_verified_at` null-safely — `($m['email_verified_at'] ?? null)` —
so the page survives being loaded before the migration has run.

---

## 5. Member-facing email controls

Three placements, because a member who wants off your list and cannot find
the control will use the spam button instead, and that hurts far more than
losing one subscriber.

1. **Dashboard** (`member/index.php`) — a `.mail-bar` status strip above the
   cards, with three states (on / paused / off) and forms posting to
   `/member/account.php`. This is the important one: it is where members
   land.
2. **Account** (`member/account.php`) — a full "Email preferences" panel
   handling `pause` / `resume` / `unsubscribe` POSTs, all CSRF-verified,
   redirecting to `/member/account.php#email`.
3. **Footer** (`src/layout.php`) — a standing link on every member page:
   ```php
   <?php if ($area === 'member'): ?>
       <a href="/member/account.php#email">Email preferences &amp; unsubscribe</a> ·
   <?php endif; ?>
   ```
   This needs `$GLOBALS['__layout_area'] = $area;` stored alongside the
   existing sidebar global.

**Show Pause only when it can work:**

```php
$canPause = TradingCard101\Kit::canPause(kit_config($config['kit'] ?? []));
```

`canPause()` is true only with both a key and a tag id. Without a tag the
control is hidden everywhere, and the member sees Unsubscribe alone. Do not
show a Pause button you cannot honour — see §3.2.

> I got this wrong first time round: I put the controls on the Account page
> and in the footer, which satisfied the letter of the request and not the
> point of it. Members live on the dashboard. Put it there.

---

## 6. Keep affiliate links out of email

**eBay Partner Network's terms do not permit affiliate links in email.** They
are fine on web pages. Four senders in SportCard101 were putting ePN-wrapped
links into mail: `DealAlerts`, `Playbook`, `ErrorCards` and `LotFinder`.
Your fork inherited all four.

Add to `src/helpers.php`:

```php
function ebay_plain_link(string $url): string
{
    $url = trim($url);
    if ($url === '' || !str_contains($url, 'ebay.')) { return $url; }
    $parts = parse_url($url);
    if ($parts === false || empty($parts['query'])) { return $url; }
    parse_str($parts['query'], $q);
    foreach (['mkcid','mkrid','siteid','campid','toolid','mkevt','customid','customId'] as $k) { unset($q[$k]); }
    $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
    $qs   = http_build_query($q);
    return $base . ($qs !== '' ? '?' . $qs : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}
```

Then replace `\epn_link(` with `\ebay_plain_link(` in the **email paths only**
of those four classes — 4, 2 and 1 occurrences in Playbook, ErrorCards and
LotFinder respectively, plus both the HTML and text renderers in DealAlerts.
Web pages keep `epn_link()`: the members area is exactly where affiliate
links belong and should keep earning.

Also change `DealAlerts::displayFields()` to store the **plain** URL:

```php
// Stored PLAIN. The alert email must not carry affiliate tracking
// (ePN forbids it), and the web pages wrap it with epn_link()
// themselves, which is where the affiliate links belong.
'url' => (string) $m['item_url'],
```

Strip at **both** store and render time. Stripping at render as well means
alert rows already recorded with affiliate-wrapped URLs are cleaned when
displayed, with no migration.

### Gated broadcast links

With `kit_gate_links` on, email buttons read "Log in to view" and point at
`/login.php?next=/member/alerts.php`. The member logs in, lands on the alerts
page, and *there* the links carry affiliate tracking. The email itself
contains no eBay URL at all.

**Close the open redirect before you ship this.** `login.php` accepted
protocol-relative `?next=//evil.com`. That parameter is about to travel in
mass email, which turns a dormant bug into a live phishing vector. The fix is
8 lines in the reference diff — reject anything not starting with a single
`/`.

---

## 7. Free vs Pro

Three changes. All assume your `Auth::isPro()`, which is identical to
SportCard101's.

**Deal Alerts** (`src/alert_history_page.php`) — free members get the 7 most
recent alerts, top 3 auctions each, newest expanded and the rest collapsed:

```php
const AH_FREE_EMAILS = 7;
const AH_FREE_ITEMS  = 3;
```

Items within an alert are already value-sorted, so the first few are the best
few, not an arbitrary slice. Have the banner print the **real** count, not
the cap — promising 7 and showing 2 reads as a broken page.

**AI Deals** (`member/deals.php`) — free members get the top 9, three rows of
the three-across grid. Show "(top 9)" only when the board actually has 9 or
more, for the same reason.

**My Collection** — Pro only. Put the gate in `member/inventory.php`, **not**
in `src/inventory_page.php`: your `superadmin/mycards.php` includes that same
shared file, and an admin must keep their own collection on any plan.

```php
if (!Auth::isPro()) {
    layout_header('My Collection', 'member');
    /* ... lock screen ... */
    layout_footer();
    return;
}
```

The lock screen argues the case rather than listing features — it opens with
the arithmetic most collectors never do (a card bought at $420 + $12.50
shipping and sold for $470 looks like +$50 and is really −$31.60 once a 13%
fee and $8 return postage land). Lift the copy from
`member/inventory.php` in the diff; the numbers are generic, not
sports-specific.

While you are in `src/inventory_page.php`, two fixes worth taking:

- Every row carried an always-open five-field "mark sold" form plus a
  list-price form — about 330px of inputs per row. That pushed the table past
  the right edge and **clipped the Edit button out of reach**. Put both
  behind `<details>` disclosures.
- A loss rendered as `$-355.00`, minus in the wrong place, in a hardcoded
  `#1d7d46`/`#e05555` that is near-black on the dark theme. Use one formatter
  everywhere: `+$` for gains, a real `−` for losses, theme green/red, and
  leave zero uncoloured — a green `$0.00` reads as a win.

---

## 8. Data-quality fixes

Both are small, both are real bugs, and both apply to your fork unchanged.

### 8.1 Ended auctions stayed on the boards

Boards filtered on `is_deal` alone with no end-time condition, so a closed
auction stayed on them forever, carrying a live "Bid on eBay" button. The
sort made it worse: boards order by biggest discount, and a dead listing
priced at a cent scores ~100% off, so expired junk sorted to the **top**.

```php
function sql_still_live(string $table = 'l'): string
{
    return "({$table}.end_time IS NULL OR {$table}.end_time > UTC_TIMESTAMP())";
}
```

Apply to all four places that surface deals: the AI Deals board, the
dashboard preview, the per-search deal count, and the "Active deals" admin
stat — which said *Active* while counting ended ones.

> **`UTC_TIMESTAMP()`, not `NOW()`.** `end_time` is written in UTC by
> `EbayClient::toMysqlDate()`, while `NOW()` follows the MySQL server's own
> timezone. On a US-East server `NOW()` would hide live auctions for five
> hours and show ended ones. SQLite cannot catch this mistake in tests, so
> assert on the generated SQL string directly.

A NULL `end_time` keeps the listing: eBay not giving an end time is not
evidence the listing is dead.

### 8.2 Unbid auctions ranked as the best deals

eBay auctions routinely open at a cent. Until somebody bids, that figure is
the seller's starting ask and says nothing about the card — but measured
against a real sold-comp median it always reads as ~100% off, so the emptiest
listings swept the top of the board.

In `DealFinder`, a deal now needs a *believable* discount as well as clearing
its search threshold:

```php
public const MAX_CREDIBLE_DISCOUNT = 90.0;

$credible = $discount <= $this->maxDiscount();
$isDeal   = $discount >= $threshold && $credible
         && ($maxPrice === null || $l['price'] <= $maxPrice);
```

Store the measured discount regardless — it is what you observed, and the
admin may want to see it; it just no longer makes the listing a deal. Expose
the ceiling as `deal_max_discount_pct` (default 90), and make nonsense values
fall back to the default rather than emptying the board; 100 switches the
guard off.

This threshold is worth re-tuning for gaming cards. Sealed product, bulk lots
and graded singles price very differently from sports singles, and 90% may be
the wrong line for your categories.

---

## 9. Kit account setup

1. Create the tag **`tradingcard101`** in Kit (you may already have it).
2. Put the V4 API key in Settings → `kit_api_key`.
3. Settings → **Find my Kit tag IDs** → copy the number next to
   `tradingcard101` into `kit_tag_id`. Save.
4. **Test Kit connection** → expect green.
5. Deal Alerts → **Preview broadcast** → check it, then **Send to Kit**.
6. Open Kit and review the draft before sending it to anyone.

Step 6 matters: with `kit_send_after_minutes` at 0 everything lands as a
draft, which is the safe default. Keep it there until you have seen a real
broadcast render in Kit's own preview.

---

## 10. Testing

SportCard101 has 17 assertion suites covering this work, run with
`php -d zend.assertions=1 -d assert.exception=1`. They use two local stub
servers standing in for Kit — one for broadcasts, one for
subscribers/tags/unsubscribe. The subscriber stub deliberately mirrors the
real constraint from §3.2: a cancelled subscriber cannot be revived by
re-creating them.

Worth reproducing, in rough priority order:

| Suite | What it pins down |
| --- | --- |
| `maillist-down` | Kit unreachable → member still unsubscribed locally, error recorded |
| `maillist-notag` | A pause that cannot be honoured is **refused**, not faked |
| `affiliate-test` | With a campaign id configured, **no** ePN parameter appears in any email path |
| `maillist-test` | Subscribe, tag, pause, resume, unsubscribe, backfill selection and idempotency |
| `kit-gated` | The gated broadcast contains zero `ebay.com` URLs |
| `redirect-test` | `?next=//evil.com` is rejected |
| `ended-test` | The live-listing SQL uses `UTC_TIMESTAMP()` and never `NOW()` |

Two testing notes that cost me time:

- **`setting()` caches per process.** It loads once from `global $pdo`.
  Scenarios that need different settings must run in **separate PHP
  processes**, or the second silently uses the first's values.
- **A screenshot check can pass while rendering nothing.** Chromium's
  `setContent` cannot load `file://` subresources, so a stylesheet linked by
  path never arrives and you are checking an unstyled page. Inline the CSS.
  Likewise, do not flag elements inside a deliberately scrollable container
  as overflow; measure `document.scrollWidth - clientWidth` instead.

---

## What was verified in this bundle

Honest account of what I checked, since you are taking this on trust:

- The three `drop-in/` files and both
  `optional-email-verification/` files pass `php -l`.
- No `SportCard101` or `sportcard101` string remains anywhere in the bundle.
  (One did survive the class rename — a hardcoded `https://sportcard101.com`
  fallback in `EmailVerify.php` — and has been corrected. Worth grepping for
  after any rename of your own.)
- **The whole SportCard101 tree was copied, renamed `SportCard101` →
  `TradingCard101` throughout, and 12 of the assertion suites were re-run
  against the renamed tree. All 12 passed.** That is the evidence that the
  namespace rename in these files is mechanically safe.
- **The verification flow in §1 was tested end to end against that renamed
  tree**, with a stub mailer, covering: an un-migrated install behaving
  exactly as before; existing members backfilled as verified rather than
  locked out; an unverified signup being refused with `'unverified'` while a
  wrong password still reports `'credentials'`; superadmin exemption; the
  token being mailed but stored only as a hash; verify-then-login; tokens
  being single-use and forgeries rejected; the resend cooldown; and the
  `MailList::subscribe()` hook declining cleanly when Kit is unconfigured.
  All nine groups passed.

What I did **not** do: run anything against your actual TradingCard101 code.
I had read-only access, so the edit instructions in §4–§8 are written from
reading your tree, not from applying them to it. Expect to adjust line
numbers and surrounding context. The `drop-in/` files are the part I am
confident about; the edits are a guide.
