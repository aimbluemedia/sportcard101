# TradingCard101 — the complete port, in one file

Everything added to SportCard101 after TradingCard101 was forked: the Kit
(ConvertKit) broadcast integration, email verification, mailing-list sync
with pause and unsubscribe, the free/Pro tier changes, and two data-quality
fixes.

This file is self-contained. Every new file appears here in full, and every
edit appears as the exact diff. You do not need the SportCard101 repository.

**Your Kit tag is `tradingcard101`.**

---

## How to use this file

Hand it to a developer, or paste it into a Claude Code session opened on the
TradingCard101 repository and say *"work through this file in order."*

Three kinds of instruction appear:

- **Create `path`** — a complete new file. Copy it verbatim. Already
  `namespace TradingCard101`; nothing in these is sport-specific.
- **Edit `path`** — a diff against SportCard101. **Line numbers will not
  match your tree** and some context lines differ, because the two forks
  diverged (`card_sports()`/`card_games()`, `sport`/`game`,
  `rookie`/`first_ed`, `hof`/`chase`). Read the `+` lines as the intent and
  apply them by hand.
- Prose explaining *why* — read these. Several encode constraints that are
  not obvious from the code and are expensive to rediscover.

**Do not copy whole files from SportCard101 over yours.** They carry the
sports branding your fork deliberately replaced.

### Order

Parts 1 and 2 are independent of each other. Part 3 needs both. Everything
from Part 5 on is independent and can be done any time.

| Part | What | Needs |
| --- | --- | --- |
| 1 | Email verification | — |
| 2 | Kit class, settings, broadcasts | — |
| 3 | Mailing-list sync, pause, unsubscribe | 1, 2 |
| 4 | Member-facing email controls | 3 |
| 5 | Keep affiliate links out of email | — |
| 6 | Free vs Pro tiers | — |
| 7 | Data-quality fixes | — |
| 8 | Kit account setup | 2 |
| 9 | Tests | — |

Each part leaves the site working, so you can stop between any two.

---

# Part 1 — Email verification

**TradingCard101 has no verification step.** `signup.php` calls
`Auth::attempt()` and drops the member straight into `/member/`. There is no
`email_verified_at` column anywhere.

This is a prerequisite for Part 3, not a nicety. SportCard101 pushes a member
to Kit **when they confirm their address, not when they sign up**, because:

- confirming proves the inbox is real and belongs to whoever typed it;
- unconfirmed signups bounce, and bounce rate is what wrecks sender
  reputation — once that goes, your broadcasts land in spam for everyone;
- Kit bills per subscriber, so bogus addresses cost money every month.

## 1.1 The schema change, and the line that matters

`EmailVerify::ensureColumns()` adds `email_verified_at`, `verify_hash` and
`verify_sent_at` to `users` on first run, probe-then-ALTER in the house
style. **No manual SQL needed** unless your database user cannot ALTER.

The critical line, present in both the PHP and the SQL fallback:

```sql
UPDATE users SET email_verified_at = COALESCE(created_at, NOW())
 WHERE email_verified_at IS NULL;
```

**Every member who already exists is backfilled as verified.** Without it,
switching verification on locks out your entire live membership the moment
you deploy. This is the one thing in the whole port that can take your site
down for real users. There is a test for it in Part 9.

**Create `src/EmailVerify.php`** — complete file, copy verbatim.

```php
<?php
declare(strict_types=1);

namespace TradingCard101;

use PDO;

/**
 * Email verification for new member signups.
 *
 * A member cannot log in until they click the link, which is what makes this
 * worth more than the honeypot: a bot can fill a form, but it cannot read mail
 * at an address it does not own.
 *
 * Existing accounts are grandfathered the moment the column is added — see
 * ensureColumns(). Without that, switching this on would lock out every member
 * who signed up before it existed.
 */
final class EmailVerify
{
    /** How long a verification link stays good. */
    public const TTL_HOURS = 48;

    /** Minimum gap between resend requests for one account. */
    public const RESEND_COOLDOWN = 120;

    /**
     * Add the verification columns if they are missing, and mark every account
     * that already exists as verified.
     *
     * The grandfathering is the important half. These columns arrive on a live
     * site with real members on it; defaulting them to "unverified" would bar
     * everyone who signed up before today from logging in.
     */
    public static function ensureColumns(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT email_verified_at FROM users LIMIT 1');
            return; // already migrated
        } catch (\Throwable $e) {
            // fall through and add them
        }
        try {
            $pdo->exec('ALTER TABLE users
                ADD COLUMN email_verified_at DATETIME DEFAULT NULL,
                ADD COLUMN verify_hash CHAR(64) DEFAULT NULL,
                ADD COLUMN verify_sent_at DATETIME DEFAULT NULL');
            // Everyone who was already here keeps their access.
            $pdo->exec('UPDATE users SET email_verified_at = COALESCE(created_at, NOW())
                         WHERE email_verified_at IS NULL');
        } catch (\Throwable $e) {
            // If ALTER is not permitted, run migrations/2026_email_verify.sql
            // by hand. Until then isRequired() returns false and login is
            // unchanged, so the site keeps working either way.
        }
    }

    /**
     * Is verification actually available on this install?
     *
     * If the columns could not be added, verification silently does not apply
     * rather than locking the door with no key.
     */
    public static function isRequired(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT email_verified_at FROM users LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Create a token, store its hash, and send the link. Returns false if the mail failed. */
    public static function issue(PDO $pdo, int $userId, string $email, string $username): bool
    {
        if (!self::isRequired($pdo)) {
            return false;
        }
        $raw = bin2hex(random_bytes(32));
        try {
            $pdo->prepare('UPDATE users SET verify_hash = ?, verify_sent_at = ? WHERE id = ?')
                ->execute([hash('sha256', $raw), date('Y-m-d H:i:s'), $userId]);
        } catch (\Throwable $e) {
            return false;
        }

        $base = rtrim((string) \setting('site_url', 'https://tradingcard101.com'), '/');
        $link = $base . '/verify.php?token=' . $raw;

        $text = "Hi {$username},\n\n"
              . "Confirm this email address to finish setting up your TradingCard101 account:\n\n"
              . $link . "\n\n"
              . 'The link works for ' . self::TTL_HOURS . " hours.\n\n"
              . "If you didn't sign up, ignore this message — the account stays locked without it.\n";

        $html = '<p>Hi ' . \e($username) . ',</p>'
              . '<p>Confirm this email address to finish setting up your TradingCard101 account.</p>'
              . '<p><a href="' . \e($link) . '" style="display:inline-block;background:#1d6dc9;color:#fff;'
              . 'padding:12px 22px;border-radius:999px;font-weight:700;text-decoration:none">Confirm my email</a></p>'
              . '<p style="color:#64778f;font-size:13px">Or paste this into your browser:<br>'
              . '<a href="' . \e($link) . '">' . \e($link) . '</a></p>'
              . '<p style="color:#64778f;font-size:13px">The link works for ' . self::TTL_HOURS . ' hours. '
              . "If you didn't sign up, ignore this message — the account stays locked without it.</p>";

        return Mailer::send($email, 'Confirm your email · TradingCard101', $text, $html);
    }

    /**
     * Redeem a token. Returns the user row on success, null otherwise.
     *
     * Looks the account up by the token's HASH: the raw token only ever exists
     * in the link, so a leaked database row cannot be replayed as one.
     */
    public static function verify(PDO $pdo, string $token): ?array
    {
        if ($token === '' || !ctype_xdigit($token) || !self::isRequired($pdo)) {
            return null;
        }
        try {
            $q = $pdo->prepare(
                'SELECT id, username, email, verify_sent_at FROM users
                  WHERE verify_hash = ? AND email_verified_at IS NULL LIMIT 1'
            );
            $q->execute([hash('sha256', $token)]);
            $u = $q->fetch();
            if (!$u) {
                return null;
            }
            // Expired links are refused, and the stale token is cleared so the
            // row cannot sit there indefinitely waiting to be guessed.
            $sent = strtotime((string) $u['verify_sent_at']) ?: 0;
            if ($sent > 0 && (time() - $sent) > self::TTL_HOURS * 3600) {
                $pdo->prepare('UPDATE users SET verify_hash = NULL WHERE id = ?')->execute([(int) $u['id']]);
                return null;
            }
            $pdo->prepare('UPDATE users SET email_verified_at = ?, verify_hash = NULL WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), (int) $u['id']]);
            return $u;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Has this account confirmed its address? Unknown column = not enforced. */
    public static function isVerified(PDO $pdo, int $userId): bool
    {
        if (!self::isRequired($pdo)) {
            return true;
        }
        try {
            $q = $pdo->prepare('SELECT email_verified_at FROM users WHERE id = ? LIMIT 1');
            $q->execute([$userId]);
            $v = $q->fetchColumn();
            return $v !== false && $v !== null;
        } catch (\Throwable $e) {
            return true; // never lock people out over a broken query
        }
    }

    /** Look an unverified account up by login or email, for the resend form. */
    public static function findUnverified(PDO $pdo, string $login): ?array
    {
        if (!self::isRequired($pdo)) {
            return null;
        }
        try {
            $q = $pdo->prepare(
                'SELECT id, username, email, verify_sent_at FROM users
                  WHERE (username = ? OR email = ?) AND email_verified_at IS NULL LIMIT 1'
            );
            $q->execute([$login, $login]);
            return $q->fetch() ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Seconds still to wait before another link may be sent, 0 if none. */
    public static function cooldownLeft(?string $sentAt): int
    {
        $sent = $sentAt !== null ? (strtotime($sentAt) ?: 0) : 0;
        if ($sent <= 0) {
            return 0;
        }
        return max(0, self::RESEND_COOLDOWN - (time() - $sent));
    }
}
```

**Create `src/SignupGuard.php`** — complete file, copy verbatim.

`SignupGuard` is **not optional**. `verify.php` uses it to throttle the
resend form. Without it that file fatals — and an unthrottled resend endpoint
lets anyone mail an arbitrary address on demand through your server. It
self-migrates its own `signup_attempts` table.

```php
<?php
declare(strict_types=1);

namespace TradingCard101;

use PDO;

/**
 * Signup spam defences: a honeypot field and a per-IP rate limit.
 *
 * Neither is a wall. The honeypot stops unsophisticated form-fillers, which is
 * what the random-username, disposable-domain signups look like. The rate limit
 * stops the same client submitting repeatedly. A bot that renders the page,
 * respects the hidden field and rotates IPs defeats both — email verification
 * is the answer to that, and it is not what this is.
 */
final class SignupGuard
{
    /** Hidden field bots fill in and humans never see. */
    public const TRAP_FIELD = 'company_website';

    /** Attempts allowed from one IP per hour before signup is refused. */
    public const DEFAULT_MAX_PER_HOUR = 5;

    /** How long attempts are kept before being pruned. */
    private const KEEP_HOURS = 24;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS signup_attempts (
                id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                ip_hash    CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_ip_time (ip_hash, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * Best-effort client IP.
     *
     * The site sits behind Hostinger's CDN, so REMOTE_ADDR can be an edge
     * address shared by every visitor. X-Forwarded-For carries the real client
     * when a proxy sets it, but anyone can also send that header by hand, so it
     * is a hint and not proof — which is exactly why the limit below is
     * deliberately loose. The first entry is the originating client.
     */
    public static function clientIp(): string
    {
        $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
    }

    /** Attempts are stored hashed — an IP is personal data and we only ever compare it. */
    private static function key(string $ip): string
    {
        return hash('sha256', 'sc101-signup|' . $ip);
    }

    /** Configured limit; 0 disables the rate limit entirely. */
    public static function maxPerHour(): int
    {
        $v = \setting('signup_max_per_hour', (string) self::DEFAULT_MAX_PER_HOUR);
        return $v !== null && ctype_digit(trim($v)) ? (int) trim($v) : self::DEFAULT_MAX_PER_HOUR;
    }

    /** Record one signup attempt from this IP, and prune old rows. */
    public static function record(PDO $pdo, string $ip): void
    {
        if ($ip === '') {
            return;
        }
        try {
            self::ensureTable($pdo);
            $pdo->prepare('INSERT INTO signup_attempts (ip_hash, created_at) VALUES (?, ?)')
                ->execute([self::key($ip), date('Y-m-d H:i:s')]);
            $pdo->prepare('DELETE FROM signup_attempts WHERE created_at < (NOW() - INTERVAL ? HOUR)')
                ->execute([self::KEEP_HOURS]);
        } catch (\Throwable $e) {
            // Never block a legitimate signup because the counter broke.
        }
    }

    /**
     * Has this IP already used up its hourly allowance?
     *
     * Fails OPEN: if the table is missing or the query fails, signup proceeds.
     * A broken counter must not take the front door down with it.
     */
    public static function tooMany(PDO $pdo, string $ip): bool
    {
        $max = self::maxPerHour();
        if ($max <= 0 || $ip === '') {
            return false;
        }
        try {
            self::ensureTable($pdo);
            $q = $pdo->prepare(
                'SELECT COUNT(*) FROM signup_attempts
                  WHERE ip_hash = ? AND created_at >= (NOW() - INTERVAL 1 HOUR)'
            );
            $q->execute([self::key($ip)]);
            return ((int) $q->fetchColumn()) >= $max;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Did the submission fill in the hidden trap field? */
    public static function trapped(array $post): bool
    {
        return trim((string) ($post[self::TRAP_FIELD] ?? '')) !== '';
    }

    /** The hidden input, plus the CSS that keeps it away from real people. */
    public static function trapField(): string
    {
        $f = self::TRAP_FIELD;
        return '<div class="hp-field" aria-hidden="true">'
             . '<label for="' . $f . '">Company website</label>'
             . '<input type="text" id="' . $f . '" name="' . $f . '" value="" tabindex="-1" autocomplete="off">'
             . '</div>';
    }
}
```

**Create `verify.php`** — complete file, copy verbatim.

This already contains the `MailList::subscribe()` call from Part 3. It is
wrapped in a try/catch, so it is harmless before Part 3 exists — but the
class must exist for the file to parse, so do Part 3 before deploying, or
comment that block out until then.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';

use TradingCard101\Auth;
use TradingCard101\EmailVerify;
use TradingCard101\MailList;
use TradingCard101\SignupGuard;

EmailVerify::ensureColumns($pdo);
MailList::ensureColumns($pdo);

$done = false;
$error = null;
$notice = null;

// --- redeem a link -------------------------------------------------------
$token = (string) ($_GET['token'] ?? '');
if ($token !== '') {
    $u = EmailVerify::verify($pdo, $token);
    if ($u) {
        Auth::login($pdo, (int) $u['id']);   // straight in, no second password prompt

        // THIS is where the Kit list gets them, not signup.php. Confirming
        // the address is what makes it worth sending: it is a real inbox,
        // owned by the person who typed it. Pushing unconfirmed signups
        // would undo the verification step and pay Kit for addresses that
        // bounce.
        //
        // Swallowed on purpose. Kit being down must not leave someone who
        // clicked a valid link staring at an error instead of their account.
        try {
            MailList::subscribe($pdo, (int) $u['id'], (string) $u['email'], (string) ($u['username'] ?? ''));
        } catch (\Throwable $e) {
            try {
                set_setting('kit_last_error', date('M j, g:ia') . ' — signup push failed: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
        }

        // Signup stashed the plan they came for; pick it back up now.
        $pending = (string) ($_SESSION['pending_plan'] ?? '');
        unset($_SESSION['pending_plan']);
        if ($pending !== '') {
            flash('success', 'Email confirmed. Finish setting up your plan to unlock everything.');
            redirect('/member/account.php');
        }
        flash('success', 'Email confirmed — welcome to TradingCard101.');
        redirect('/member/');
    }
    $error = 'That link is invalid or has expired. Enter your email below and we will send a fresh one.';
}

// --- resend --------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $login = trim((string) ($_POST['login'] ?? ''));
    $ip    = SignupGuard::clientIp();

    if (SignupGuard::trapped($_POST)) {
        $notice = 'If that account needs confirming, a new link is on its way.';
    } elseif (SignupGuard::tooMany($pdo, $ip)) {
        $error = 'Too many requests from this connection. Please try again later.';
    } else {
        SignupGuard::record($pdo, $ip);
        $u = EmailVerify::findUnverified($pdo, $login);
        if ($u && EmailVerify::cooldownLeft($u['verify_sent_at']) > 0) {
            $error = 'A link was just sent. Give it a minute before asking for another.';
        } else {
            if ($u) {
                EmailVerify::issue($pdo, (int) $u['id'], (string) $u['email'], (string) $u['username']);
            }
            // Same answer either way: this must not reveal who has an account.
            $notice = 'If that account needs confirming, a new link is on its way.';
        }
    }
}

layout_header('Confirm your email', 'public');
?>
<div class="auth-wrap">
    <h1>Confirm your email</h1>
    <div class="card">
        <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
        <?php if ($notice): ?><div class="flash flash-success"><?= e($notice) ?></div><?php endif; ?>

        <p class="sub">
            Click the link in the email we sent you. Nothing is active until you do —
            it is how we keep bots out of the member list.
        </p>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <?= \TradingCard101\SignupGuard::trapField() ?>
            <label for="login">Username or email</label>
            <input id="login" name="login" autocomplete="username" required>
            <button class="btn btn-primary" style="width:100%;margin-top:18px" type="submit">Send me a new link</button>
        </form>

        <p class="sub" style="text-align:center;margin-top:16px">
            Already confirmed? <a href="/login.php">Log in</a>
        </p>
    </div>
</div>
<?php
layout_footer();
```

**Create `migrations/2026_email_verify.sql`** — complete file, copy verbatim.

Only needed if your application's database user is not permitted to run
`ALTER TABLE`. Otherwise the PHP above does it.

```php
-- Email verification for member signups.
-- Optional: src/EmailVerify.php adds these columns itself on the next signup
-- or visit to /verify.php. Run this by hand only if ALTER is not permitted
-- for the application's database user.
ALTER TABLE users
    ADD COLUMN email_verified_at DATETIME DEFAULT NULL,
    ADD COLUMN verify_hash CHAR(64) DEFAULT NULL,
    ADD COLUMN verify_sent_at DATETIME DEFAULT NULL;

-- Accounts that already exist keep their access. Without this, switching
-- verification on locks out every member who signed up before it existed.
UPDATE users SET email_verified_at = COALESCE(created_at, NOW())
 WHERE email_verified_at IS NULL;
```

**Edit `src/Auth.php`**

Your `attempt()` is byte-identical to SportCard101's apart from these three
insertions.

Both exemptions matter. **Superadmin is exempt**, so a broken SMTP config can
never lock you out of your own admin area. And `isVerified()` returns true
when the columns are missing, so the site behaves normally in the window
between deploying the code and the migration running.

```diff

```

**Edit `signup.php`** — issue a token instead of logging the member in.

Replace:

```php
Auth::attempt($pdo, $username, $password);
flash('success', 'Welcome to TradingCard101! Your free account is ready.');
redirect('/member/');
```

with:

```php
// No auto-login any more: the address has to be confirmed first.
$sent = EmailVerify::issue($pdo, (int) $id, $email, $username);
flash($sent ? 'success' : 'error', $sent
    ? 'Almost there — check ' . $email . ' for a confirmation link.'
    : 'Your account was created, but the confirmation email could not be sent. Try resending below.');
redirect('/verify.php');
```

Add `use TradingCard101\EmailVerify;` at the top and
`EmailVerify::ensureColumns($pdo);` before the POST handling.

Signup still **succeeds** when the mail fails — the account exists and they
can resend. Never make account creation depend on SMTP being up.

Your referral handling (the `referrals` insert and `affiliate_code` lookup)
is unaffected. Leave it exactly where it is, before this block.

> Optionally also wire `SignupGuard` into `signup.php` itself — `trapped()`,
> `tooMany()`, `record()`, `trapField()`. Your signup form currently has no
> spam defence at all. Separate concern from verification, so your call.

**Edit `login.php`**

Two things here. The `unverified` branch tells a member why they were
refused, instead of reporting a wrong password for a password that was
right — without it they retype it and conclude the site is broken.

The `safe_next()` change closes an **open redirect**: `?next=//evil.com` was
accepted. That parameter is about to start travelling in mass email (Part 5),
which turns a dormant bug into a live phishing vector. Do not skip it.

```diff
@@ -6,7 +6,13 @@ require __DIR__ . '/src/layout.php';
 
 use TradingCard101\Auth;
 
+// Same-site paths only. str_starts_with('/') alone would accept "//evil.com",
+// which browsers resolve as a protocol-relative URL and follow off-site -- and
+// this parameter now travels in mass email, where a swapped value is phishing.
 $next = isset($_GET['next']) ? (string)$_GET['next'] : '/member/';
+$next = (str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_starts_with($next, '/\\'))
+    ? $next
+    : '/member/';
 if (Auth::check()) {
     redirect(Auth::isAdmin() ? '/superadmin/' : '/member/');
 }
@@ -22,7 +28,7 @@ if ($_SERVER['REQUEST_METHOD'] === 'POST') {
             redirect('/superadmin/');
         }
         // Only allow same-site relative redirects.
-        redirect(str_starts_with($next, '/') ? $next : '/member/');
+        redirect($next);   // already validated as a same-site path above
     }
     if (Auth::$lastFailure === 'unverified') {
         // Markup, so it carries the link. Nothing here comes from the request.
```

---

# Part 2 — Kit integration and broadcasts

## 2.1 The constraint that shaped everything

Read this before changing anything in `Kit.php` or `MailList.php`. Verified
against the live Kit V4 documentation:

- `POST /v4/subscribers` is an upsert, but the docs state explicitly that it
  **cannot change subscriber state**. Re-sending a cancelled address does not
  revive it.
- `PUT /v4/subscribers/{id}` accepts only `first_name`, `email_address` and
  `fields`. There is no state parameter.
- `POST /v4/subscribers/{id}/unsubscribe` returns 204 and is documented as
  *"consent-revoking and effectively permanent."*

**An unsubscribe is one-way, for you as well as for the member.** If someone
unsubscribes and later wants back in, no code you write can undo it — they
must re-subscribe through Kit themselves.

The only reversible lever in the entire API is **tag membership**:

```
POST   /v4/tags/{tag_id}/subscribers/{subscriber_id}    add
DELETE /v4/tags/{tag_id}/subscribers/{subscriber_id}    remove
```

That is why "pause" is built on tags and needs a configured tag id. Pausing
removes the member from the tag your broadcast targets; resuming puts them
back. The subscriber stays active at Kit throughout.

**Consequence you must not lose:** with an API key but no tag id, broadcasts
go to the whole list, so there is nothing to remove anyone from and a "pause"
would be a lie. `MailList::setPaused()` therefore *refuses* in that
configuration rather than recording a state it cannot honour. Keep that.

## 2.2 Two gotchas

**Draft vs send is governed solely by `send_at`.** Omit it or pass null and
Kit stores a draft; pass a timestamp and it schedules. There is no separate
send flag. `kit_send_after_minutes` controls this, and 0 (draft) is the safe
default.

**The tag endpoint wants `{}`, not `[]`.** An empty PHP array JSON-encodes to
`[]`, which Kit rejects where it expects an object. `Kit::call()` handles it
with `$payload === [] ? new \stdClass() : $payload`. Keep that line — it
looks like a typo and costs an hour.

**Create `src/Kit.php`** — complete file, copy verbatim.

```php
<?php
declare(strict_types=1);

namespace TradingCard101;

/**
 * Pushes each sent deal alert into Kit (formerly ConvertKit) as a broadcast,
 * so the same picks can go out to the mailing list.
 *
 * V4 API: POST https://api.kit.com/v4/broadcasts, authenticated with an
 * X-Kit-Api-Key header. Kit decides draft vs scheduled purely from send_at —
 * a null send_at leaves the broadcast sitting in Kit as a draft, which is the
 * default here. Nothing in this class can mail your list on its own; that
 * takes either a click in Kit or turning kit_send_after_minutes on.
 */
final class Kit
{
    public const ENDPOINT = 'https://api.kit.com/v4/broadcasts';

    /** Overridable so the integration can be pointed at a test server. */
    private static function endpoint(array $cfg): string
    {
        $url = trim((string) ($cfg['endpoint'] ?? ''));
        return $url !== '' ? $url : self::ENDPOINT;
    }
    private const TIMEOUT = 20;

    /** Last transport/API error, for the Alerts page. */
    public static string $lastError = '';

    /** Is the AUTOMATIC push on? Needs both the switch and a key. */
    public static function enabled(array $cfg): bool
    {
        return ($cfg['enabled'] ?? false) && self::hasKey($cfg);
    }

    /**
     * Is there a key to talk to Kit with? The manual test button uses this
     * rather than enabled(), because verifying the key is exactly what you
     * do BEFORE switching the automatic push on.
     */
    public static function hasKey(array $cfg): bool
    {
        return trim((string) ($cfg['api_key'] ?? '')) !== '';
    }

    /**
     * Create a broadcast from the matches that just went out by email.
     *
     * @param array<int,array<string,mixed>> $display rows from DealAlerts::displayFields
     * @return array{0:bool,1:string,2:?int} [ok, message, broadcast id]
     */
    public static function broadcast(array $cfg, array $display): array
    {
        if (!$display) {
            return [false, 'Nothing to send.', null];
        }
        if (!self::enabled($cfg)) {
            return [false, 'Kit is off or has no API key.', null];
        }

        $n       = count($display);
        $subject = self::subject($cfg, $n);
        $body    = self::content($cfg, $display);

        $payload = [
            // Required by the API, every one of them.
            'content'           => $body,
            'description'       => 'TradingCard101 deal alert — ' . $n . ' ' . ($n === 1 ? 'pick' : 'picks')
                                   . ' — ' . date('M j, Y g:ia'),
            'public'            => (bool) ($cfg['public'] ?? false),
            'published_at'      => date('c'),
            'preview_text'      => self::previewText($display),
            'subject'           => $subject,
            'subscriber_filter' => self::filter($cfg),
        ];

        // Optional. Omitted means "use the account default".
        if (($cfg['template_id'] ?? 0) > 0) {
            $payload['email_template_id'] = (int) $cfg['template_id'];
        }
        if (trim((string) ($cfg['from_email'] ?? '')) !== '') {
            $payload['email_address'] = trim((string) $cfg['from_email']);
        }

        // THE ONLY THING THAT MAKES THIS MAIL ANYONE. Null (the default) files
        // the broadcast as a draft and waits for a human.
        $delay = (int) ($cfg['send_after_minutes'] ?? 0);
        $payload['send_at'] = $delay > 0 ? date('c', time() + $delay * 60) : null;

        return self::post($cfg, $payload);
    }

    /**
     * Does the saved key work? Used by the Settings "Test" button. Lists
     * broadcasts rather than creating one, so testing never leaves litter in
     * the user's Kit account.
     */
    public static function testConnection(array $cfg): array
    {
        $key = trim((string) ($cfg['api_key'] ?? ''));
        if ($key === '') {
            return [false, 'No API key saved.'];
        }

        [$code, $raw, $err] = self::http('GET', self::endpoint($cfg) . '?per_page=1', $key, null);

        if ($err !== '') {
            return [false, 'Could not reach Kit: ' . $err];
        }
        if ($code === 401) {
            return [false, 'Kit rejected that API key (HTTP 401). Check it is a V4 key from Kit → Settings → Developer.'];
        }
        if ($code >= 400) {
            return [false, 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw)];
        }
        return [true, 'Connected. Kit accepted the key.'];
    }

    // ------------------------------------------------------------------ guts

    /** @return array{0:bool,1:string,2:?int} */
    private static function post(array $cfg, array $payload): array
    {
        [$code, $raw, $err] = self::http(
            'POST',
            self::endpoint($cfg),
            trim((string) $cfg['api_key']),
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );

        if ($err !== '') {
            self::$lastError = 'Could not reach Kit: ' . $err;
            return [false, self::$lastError, null];
        }
        if ($code >= 400) {
            self::$lastError = 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw);
            return [false, self::$lastError, null];
        }

        $json = json_decode((string) $raw, true);
        $id   = is_array($json) ? ($json['broadcast']['id'] ?? null) : null;
        self::$lastError = '';

        return [true, 'Broadcast created in Kit' . ($id ? ' (#' . $id . ')' : '') . '.', $id ? (int) $id : null];
    }

    /** Base for the other v4 endpoints, derived from the overridable broadcasts URL. */
    private static function base(array $cfg): string
    {
        $base = preg_replace('#/broadcasts/?$#', '', self::endpoint($cfg));
        return is_string($base) && $base !== '' ? $base : 'https://api.kit.com/v4';
    }

    /**
     * One Kit API call, with the decoded body handed back so callers can
     * read ids and states out of it.
     *
     * @return array{0:bool,1:string,2:array<string,mixed>}
     */
    private static function call(array $cfg, string $method, string $url, ?array $payload): array
    {
        // An empty PHP array encodes as [], which Kit rejects where it wants
        // an object. The tag endpoint is documented as taking exactly {}.
        $body = $payload === null
            ? null
            : json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES);

        [$code, $raw, $err] = self::http($method, $url, trim((string) $cfg['api_key']), $body);

        if ($err !== '') {
            self::$lastError = 'Could not reach Kit: ' . $err;
            return [false, self::$lastError, []];
        }
        if ($code >= 400) {
            self::$lastError = 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw);
            return [false, self::$lastError, []];
        }

        self::$lastError = '';
        $json = json_decode((string) $raw, true);
        return [true, 'OK', is_array($json) ? $json : []];
    }

    /**
     * Put an address on the list. Kit's create endpoint is an upsert, so
     * calling this twice for the same person is harmless.
     *
     * It CANNOT revive someone who has unsubscribed: Kit does not allow the
     * subscriber state to be set through the API at all. That is correct
     * behaviour rather than a limitation to code around -- re-adding them
     * would be subscribing someone who has said no.
     *
     * @return array{0:bool,1:string,2:?int} [ok, message, subscriber id]
     */
    public static function subscribe(array $cfg, string $email, string $firstName = ''): array
    {
        $email = trim($email);
        if ($email === '') {
            self::$lastError = 'No email address to subscribe.';
            return [false, self::$lastError, null];
        }

        $payload = ['email_address' => $email, 'state' => 'active'];
        if (trim($firstName) !== '') {
            $payload['first_name'] = trim($firstName);
        }

        [$ok, $msg, $json] = self::call($cfg, 'POST', self::base($cfg) . '/subscribers', $payload);
        if (!$ok) {
            return [false, $msg, null];
        }

        $id    = isset($json['subscriber']['id']) ? (int) $json['subscriber']['id'] : null;
        $state = (string) ($json['subscriber']['state'] ?? '');

        // Tagging is a second call and needs the id. A tag failure is worth
        // saying out loud but does not undo the subscribe.
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($id !== null && $tag > 0) {
            [$tok, $tmsg] = self::call(
                $cfg,
                'POST',
                self::base($cfg) . '/tags/' . $tag . '/subscribers/' . $id,
                []
            );
            if (!$tok) {
                return [true, 'Subscribed, but tagging failed: ' . $tmsg, $id];
            }
        }

        if ($state !== '' && $state !== 'active') {
            return [true, 'Kit holds this address as "' . $state . '" — on the list, but not receiving email.', $id];
        }
        return [true, 'Subscribed to Kit.', $id];
    }

    /**
     * Look someone up by address, in any state. status=all matters: the
     * default is active only, so a cancelled subscriber would read as absent
     * and we would report "not on the list" to someone who is on it.
     *
     * @return array{0:bool,1:string,2:?array{id:int,state:string}}
     */
    public static function findSubscriber(array $cfg, string $email): array
    {
        $email = trim($email);
        $url = self::base($cfg) . '/subscribers?status=all&email_address=' . rawurlencode($email);

        [$ok, $msg, $json] = self::call($cfg, 'GET', $url, null);
        if (!$ok) {
            return [false, $msg, null];
        }

        $rows = is_array($json['subscribers'] ?? null) ? $json['subscribers'] : [];
        foreach ($rows as $r) {
            if (is_array($r) && strcasecmp((string) ($r['email_address'] ?? ''), $email) === 0) {
                return [true, 'Found.', [
                    'id'    => (int) ($r['id'] ?? 0),
                    'state' => (string) ($r['state'] ?? ''),
                ]];
            }
        }
        return [true, 'Not on the Kit list.', null];
    }

    /**
     * Every tag on the account, with its id.
     *
     * Kit's own interface does not show tag IDs anywhere obvious, and the
     * tag ID is what pause depends on, so the admin page looks them up
     * rather than sending anyone hunting through URLs.
     *
     * @return array{0:bool,1:string,2:array<int,array{id:int,name:string}>}
     */
    public static function tags(array $cfg): array
    {
        [$ok, $msg, $json] = self::call($cfg, 'GET', self::base($cfg) . '/tags', null);
        if (!$ok) {
            return [false, $msg, []];
        }

        $out = [];
        foreach ((is_array($json['tags'] ?? null) ? $json['tags'] : []) as $t) {
            if (is_array($t) && isset($t['id'])) {
                $out[] = ['id' => (int) $t['id'], 'name' => (string) ($t['name'] ?? '')];
            }
        }
        return [true, count($out) . ' tag' . (count($out) === 1 ? '' : 's') . ' found.', $out];
    }

    /**
     * Can a pause even work on this account?
     *
     * Only if broadcasts are targeted at a tag. With no tag configured the
     * broadcast goes to the whole list, so removing someone's tag would
     * change nothing and the "paused" state would be a lie.
     */
    public static function canPause(array $cfg): bool
    {
        return self::hasKey($cfg) && (int) ($cfg['tag_id'] ?? 0) > 0;
    }

    /**
     * Add or remove the list tag for one address.
     *
     * This is the ONLY reversible lever the Kit API offers. Subscriber state
     * cannot be set through the API at all, so a pause has to be built out
     * of tag membership rather than out of active/cancelled.
     *
     * @return array{0:bool,1:string}
     */
    public static function setTag(array $cfg, string $email, bool $on): array
    {
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($tag <= 0) {
            return [false, 'No Kit tag is configured, so there is nothing to pause.'];
        }

        [$ok, $msg, $sub] = self::findSubscriber($cfg, $email);
        if (!$ok) {
            return [false, $msg];
        }
        if ($sub === null) {
            return [false, 'Not on the Kit list.'];
        }

        [$ok2, $msg2] = self::call(
            $cfg,
            $on ? 'POST' : 'DELETE',
            self::base($cfg) . '/tags/' . $tag . '/subscribers/' . $sub['id'],
            $on ? [] : null
        );
        return $ok2 ? [true, $on ? 'Emails resumed.' : 'Emails paused.'] : [false, $msg2];
    }

    /**
     * Take someone off the list.
     *
     * Deliberately one-way. Kit documents this as consent-revoking, and
     * there is no API call anywhere that returns a cancelled subscriber to
     * active, so nothing in this codebase can put them back.
     *
     * @return array{0:bool,1:string}
     */
    public static function unsubscribe(array $cfg, string $email): array
    {
        [$ok, $msg, $sub] = self::findSubscriber($cfg, $email);
        if (!$ok) {
            return [false, $msg];
        }
        // Not on the list is the outcome they asked for, so it is a success.
        if ($sub === null) {
            return [true, 'Not on the Kit list — nothing to unsubscribe.'];
        }
        if ($sub['state'] === 'cancelled') {
            return [true, 'Already unsubscribed at Kit.'];
        }

        [$ok2, $msg2] = self::call(
            $cfg,
            'POST',
            self::base($cfg) . '/subscribers/' . $sub['id'] . '/unsubscribe',
            []
        );
        return $ok2 ? [true, 'Unsubscribed at Kit.'] : [false, $msg2];
    }

    /**
     * @return array{0:int,1:string,2:string} [http code, body, transport error]
     */
    private static function http(string $method, string $url, string $key, ?string $body): array
    {
        $ch = curl_init($url);
        $headers = ['X-Kit-Api-Key: ' . $key, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        return [$code, $raw === false ? '' : (string) $raw, $raw === false ? ($err ?: 'unknown cURL error') : ''];
    }

    /** Pull something readable out of a Kit error body. */
    private static function errorText(string $raw): string
    {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            if (!empty($json['errors']) && is_array($json['errors'])) {
                return implode('; ', array_map('strval', $json['errors']));
            }
            foreach (['error', 'message'] as $k) {
                if (!empty($json[$k]) && is_string($json[$k])) {
                    return $json[$k];
                }
            }
        }
        $raw = trim($raw);
        return $raw === '' ? '(empty response)' : mb_substr($raw, 0, 300);
    }

    private static function subject(array $cfg, int $n): string
    {
        $tpl = trim((string) ($cfg['subject'] ?? ''));
        if ($tpl === '') {
            $tpl = '{count} new card {deals} worth a look';
        }
        return strtr($tpl, [
            '{count}' => (string) $n,
            '{deals}' => $n === 1 ? 'deal' : 'deals',
            '{date}'  => date('M j'),
        ]);
    }

    /** @param array<int,array<string,mixed>> $display */
    private static function previewText(array $display): string
    {
        $title = trim((string) ($display[0]['card'] ?? ''));
        if ($title === '') {
            return 'Fresh picks from the TradingCard101 scanner.';
        }
        return mb_substr($title, 0, 140);
    }

    /**
     * Reuses the alert email's own HTML so the broadcast looks like the alert.
     *
     * @param array<int,array<string,mixed>> $display
     */
    private static function content(array $cfg, array $display): string
    {
        $html = DealAlerts::emailHtmlFromDisplay($display, (bool) ($cfg['gate_links'] ?? true));

        // Kit refuses to SEND a broadcast whose body has no unsubscribe link.
        // A Classic template adds one itself; a Starting point template does
        // not, because there the body IS the whole email. Appending only when
        // the tags are absent keeps both cases sendable without doubling up.
        if (($cfg['append_unsubscribe'] ?? true) && !str_contains($html, '{{ unsubscribe_url }}')) {
            $html .= '<p style="font:12px -apple-system,Segoe UI,Roboto,sans-serif;color:#6b7280;'
                   . 'text-align:center;margin:28px 0 0">'
                   . '<a href="{{ unsubscribe_url }}" style="color:#6b7280">Unsubscribe</a><br>{{ address }}'
                   . '</p>';
        }
        return $html;
    }

    /**
     * Kit takes one filter group only. With no tag configured we send null,
     * which Kit documents as "all of your subscribers".
     */
    private static function filter(array $cfg): ?array
    {
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($tag <= 0) {
            return null;
        }
        return [['all' => [['type' => 'tag', 'ids' => [$tag]]], 'any' => null, 'none' => null]];
    }
}
```

**Edit `src/helpers.php`**

`kit_config()` follows the same settings-table-first, `config.php`-fallback
pattern as `ebay_config()` and `ai_config()`. Called with no argument it
falls back to `global $config`, which is what the cron path needs.

This diff also contains `ebay_plain_link()` (Part 5) and `sql_still_live()`
(Part 7) — take all three now, they are independent.

```diff
@@ -151,12 +151,97 @@ function ai_config(array $fileCfg): array
     ];
 }
 
+/**
+ * Build the Kit (ConvertKit) config, preferring values saved in the admin
+ * Settings page and falling back to config.php. With no API key anywhere the
+ * integration stays off and deal alerts behave exactly as before.
+ */
+function kit_config(?array $fileCfg = null): array
+{
+    // No argument means the cron path (DealAlerts), which has no $config in
+    // scope. Fall back to the global so a key set ONLY in config.php still
+    // works there -- otherwise the file route would silently do nothing.
+    if ($fileCfg === null) {
+        global $config;
+        $fileCfg = (array) ($config['kit'] ?? []);
+    }
+
+    return [
+        'enabled'            => (string) setting('kit_enabled', !empty($fileCfg['enabled']) ? '1' : '0') === '1',
+        'api_key'            => setting('kit_api_key', (string)($fileCfg['api_key'] ?? '')),
+        'endpoint'           => setting('kit_endpoint', (string)($fileCfg['endpoint'] ?? '')),
+        'subject'            => (string) setting('kit_subject', (string)($fileCfg['subject'] ?? '')),
+        'tag_id'             => (int) (setting('kit_tag_id', (string)($fileCfg['tag_id'] ?? '0')) ?: 0),
+        'template_id'        => (int) (setting('kit_template_id', (string)($fileCfg['template_id'] ?? '0')) ?: 0),
+        'from_email'         => (string) setting('kit_from_email', (string)($fileCfg['from_email'] ?? '')),
+        'public'             => (string) setting('kit_public', '0') === '1',
+        // Broadcasts go to the whole list, so eBay links are replaced with a
+        // login by default. The members' own alert page always keeps the real
+        // links -- this only affects what Kit sends out.
+        'gate_links'         => (string) setting('kit_gate_links', '1') === '1',
+        'append_unsubscribe' => (string) setting('kit_append_unsubscribe', '1') === '1',
+        // 0 = leave it as a draft for a human to send. Anything above 0
+        // schedules the broadcast that many minutes out, which DOES mail the list.
+        'send_after_minutes' => max(0, (int) (setting('kit_send_after_minutes', '0') ?: 0)),
+    ];
+}
+
 /**
  * Wrap an eBay URL with eBay Partner Network affiliate tracking, using the
  * Campaign ID / Custom ID saved in admin Settings. Works for any eBay item or
  * search URL — no API call required (this is EPN's standard link format).
  * Returns the URL unchanged if no Campaign ID is set or it's already tracked.
  */
+/**
+ * Strip eBay Partner Network tracking from a URL.
+ *
+ * ePN's terms do not allow affiliate links in email, so every e-mail renderer
+ * runs its links through this. Web pages keep using epn_link() -- the members
+ * area is exactly where the affiliate links belong.
+ *
+ * Defensive on purpose: alert payloads recorded before this change already
+ * hold affiliate-wrapped URLs, so stripping at render time fixes the history
+ * as well as anything new.
+ */
+/**
+ * SQL condition for "this listing has not ended yet".
+ *
+ * Boards filtered only on is_deal keep ended auctions for ever, and because
+ * they sort by biggest discount, a dead listing priced at a cent sorts to the
+ * very top -- so the first thing a member saw was an expired auction with a
+ * live "Bid on eBay" button.
+ *
+ * end_time is written in UTC (EbayClient::toMysqlDate), so this compares
+ * against UTC_TIMESTAMP(). NOW() follows the MySQL server's own timezone and
+ * would be hours out either way.
+ *
+ * A NULL end_time means eBay gave us none; those are kept rather than hidden,
+ * since knowing less about a listing is not a reason to assume it is dead.
+ */
+function sql_still_live(string $table = 'l'): string
+{
+    return "({$table}.end_time IS NULL OR {$table}.end_time > UTC_TIMESTAMP())";
+}
+
+function ebay_plain_link(string $url): string
+{
+    $url = trim($url);
+    if ($url === '' || !str_contains($url, 'ebay.')) {
+        return $url;
+    }
+    $parts = parse_url($url);
+    if ($parts === false || empty($parts['query'])) {
+        return $url;
+    }
+    parse_str($parts['query'], $q);
+    foreach (['mkcid', 'mkrid', 'siteid', 'campid', 'toolid', 'mkevt', 'customid', 'customId'] as $k) {
+        unset($q[$k]);
+    }
+    $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
+    $qs   = http_build_query($q);
+    return $base . ($qs !== '' ? '?' . $qs : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
+}
+
 function epn_link(string $url): string
 {
     $url = trim($url);
```

**Edit `config.sample.php`**

```diff
@@ -52,6 +52,24 @@ return [
         'max_per_scan' => (int)(getenv('AI_MAX_PER_SCAN') ?: 15),
     ],
 
+    // --- Kit / ConvertKit (optional) — deal alerts as list broadcasts ---
+    // V4 API key from Kit -> Settings -> Developer -> API Key.
+    //
+    // Every deal alert that emails you also creates a broadcast in Kit.
+    // Broadcasts are created as DRAFTS: nothing reaches your list until you
+    // open Kit and hit send. The only way to change that is the
+    // "Auto-send after (minutes)" field in Superadmin -> Settings.
+    //
+    // Anything set in Superadmin -> Settings WINS over this file, so leave
+    // those fields blank there if you want to manage Kit from here.
+    'kit' => [
+        'enabled'  => (bool)(getenv('KIT_ENABLED') ?: false),
+        'api_key'  => getenv('KIT_API_KEY') ?: '',
+        // Optional. Blank means sensible defaults.
+        'subject'  => getenv('KIT_SUBJECT') ?: '',   // {count} {deals} {date}
+        'tag_id'   => (int)(getenv('KIT_TAG_ID') ?: 0),   // 0 = whole list
+    ],
+
     // --- Email notifications (optional) ---
     // Uses PHP's mail() by default. For Gmail/SMTP, configure your server's
     // sendmail or set up an SMTP relay. Leave 'to' blank to disable email.
```

**Edit `superadmin/settings.php`**

Adds the `$kitFields` and `$dealFields` groups, the connection test, and the
tag-ID finder.

> **A trap that bit me.** Saving iterates `$allFields`. A field added to
> `$allFields` but never *rendered* in the form gets blanked on the next
> Save, because `$_POST[$key] ?? ''` is empty for a field that was not on the
> page. If you add a settings group, render it in the same commit. Cheap
> guard: assert every `$xxxFields` in `$allFields` also has a matching
> `foreach ($xxxFields ...)` in the template.

Kit's UI does not show tag ids anywhere obvious and the API wants the number,
not the name — hence the finder button.

```diff
@@ -5,6 +5,7 @@ require __DIR__ . '/../src/bootstrap.php';
 require __DIR__ . '/../src/layout.php';
 
 use TradingCard101\AiAnalyst;
+use TradingCard101\Kit;
 use TradingCard101\Auth;
 use TradingCard101\EbayClient;
 
@@ -42,6 +43,14 @@ $devFields = [
     'ebay_cache_hours' => ['Cache Hours', 'How long to cache eBay results.'],
 ];
 
+// Deal scoring.
+$dealFields = [
+    'deal_max_discount_pct' => ['Max believable discount %',
+        'A listing cheaper than this below market is not flagged as a deal. eBay auctions open at a cent, '
+      . 'and an unbid auction always scores ~100% off — without this they sweep the top of the board. '
+      . 'Default 90. Raise it to let deeper discounts through; 100 switches the guard off.'],
+];
+
 // Anthropic (Claude) — powers every AI feature in the app.
 $aiFields = [
     'ai_api_key'      => ['Anthropic API Key', 'From console.anthropic.com → API Keys (starts with sk-ant-). Secret — leave blank to keep the saved value.', 'secret'],
@@ -49,15 +58,35 @@ $aiFields = [
     'ai_max_per_scan' => ['Max listings per scan', 'Cost control: how many deal candidates get sent to Claude on each 30-minute scan.'],
 ];
 
-$allFields = $siteFields + $epnFields + $devFields + $aiFields;
-$secretKeys = ['ebay_auth_token', 'ebay_cert_id', 'ai_api_key'];
+// Kit (ConvertKit) — turns each deal alert into a broadcast on your list.
+$kitFields = [
+    'kit_enabled'            => ['Send alerts to Kit', '1 = on, 0 = off. When on, every deal alert that emails you also creates a broadcast in Kit.'],
+    'kit_api_key'            => ['Kit API Key', 'Kit -> Settings -> Developer -> V4 API Key. Secret - leave blank to keep the saved value.', 'secret'],
+    'kit_subject'            => ['Broadcast subject', 'Placeholders: {count}, {deals}, {date}. Blank uses "{count} new card {deals} worth a look".'],
+    'kit_tag_id'             => ['Send to tag ID', 'Numeric Kit tag id to target. 0 or blank = your whole list.'],
+    'kit_template_id'        => ['Email template ID', 'Optional numeric Kit template id. Blank uses your account default.'],
+    'kit_from_email'         => ['From address', 'Optional. Blank uses your Kit account sending address.'],
+    'kit_gate_links'         => ['Replace eBay links with “Log in to view”', '1 = broadcasts show a login button instead of the eBay link, so the list has to sign in to see the auctions. 0 = send the real eBay links to everyone.'],
+    'kit_public'             => ['Publish to Creator Profile', '1 = also show the broadcast in your public newsletter feed. 0 = keep it private.'],
+    'kit_append_unsubscribe' => ['Append unsubscribe footer', '1 = add an unsubscribe link to the body. Kit will not send a broadcast without one. Set 0 only if your Kit template already adds it.'],
+    'kit_send_after_minutes' => ['Auto-send after (minutes)', 'WARNING: 0 leaves each broadcast as a DRAFT for you to review and send. Any number above 0 schedules it and WILL email your list automatically.'],
+];
+
+$allFields = $siteFields + $epnFields + $devFields + $dealFields + $aiFields + $kitFields;
+$secretKeys = ['ebay_auth_token', 'ebay_cert_id', 'ai_api_key', 'kit_api_key'];
 
 $defaults = [
+    'kit_enabled'            => '0',
+    'kit_public'             => '0',
+    'kit_append_unsubscribe' => '1',
+    'kit_gate_links'         => '1',
+    'kit_send_after_minutes' => '0',
     'ebay_marketplace' => 'EBAY_US',
     'ebay_endpoint'    => 'https://api.ebay.com',
     'ebay_cache_hours' => '12',
     'ai_model'         => 'claude-opus-4-8',
     'ai_max_per_scan'  => '15',
+    'deal_max_discount_pct' => '90',
 ];
 
 // Test the Browse keyset (powers the scanner) using the currently SAVED values.
@@ -66,6 +95,26 @@ if (isset($_GET['test']) && $_GET['test'] === 'ebay') {
     flash($ok ? 'success' : 'error', 'eBay: ' . $msg);
     redirect('/superadmin/settings.php');
 }
+if (isset($_GET['test']) && $_GET['test'] === 'kit') {
+    [$ok, $msg] = Kit::testConnection(kit_config($config['kit'] ?? []));
+    flash($ok ? 'success' : 'error', 'Kit: ' . $msg);
+    redirect('/superadmin/settings.php');
+}
+// Not a redirect like the others: the whole point is to SHOW the ids, and
+// a flash message is the wrong shape for a list you copy a number out of.
+$kitTags = null;
+$kitTagsMsg = '';
+$kitTagNow = 0;
+if (isset($_GET['test']) && $_GET['test'] === 'kittags') {
+    $cfgForTags = kit_config($config['kit'] ?? []);
+    $kitTagNow  = (int) ($cfgForTags['tag_id'] ?? 0);   // own variable: the one
+                                                        // further down is set
+                                                        // inside a render branch
+    [$ok, $kitTagsMsg, $kitTags] = Kit::tags($cfgForTags);
+    if (!$ok) {
+        $kitTags = [];
+    }
+}
 if (isset($_GET['test']) && $_GET['test'] === 'ai') {
     [$ok, $msg] = (new AiAnalyst(ai_config($config['ai'])))->testConnection();
     flash($ok ? 'success' : 'error', 'Claude: ' . $msg);
@@ -278,6 +327,21 @@ if ($cronLastRun) {
         <p class="field-help"><?= e($help) ?></p>
     <?php endforeach; ?>
 
+    <hr style="margin:26px 0 8px">
+    <h2>🎯 Deal scoring</h2>
+    <p class="sub">
+        What counts as a deal. Each saved search has its own discount threshold; this is the ceiling
+        above which a discount stops being believable.
+    </p>
+    <?php foreach ($dealFields as $key => $def):
+        [$label, $help] = [$def[0], $def[1] ?? ''];
+        $val = setting($key, $defaults[$key] ?? '');
+    ?>
+        <label><?= e($label) ?></label>
+        <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
+        <p class="field-help"><?= e($help) ?></p>
+    <?php endforeach; ?>
+
     <hr style="margin:26px 0 8px">
     <?php $aiLive = (string) setting('ai_api_key', (string)($config['ai']['api_key'] ?? '')) !== ''; ?>
     <h2>🤖 Claude API <small style="color:var(--muted);font-weight:400">— powers every AI feature</small></h2>
@@ -303,11 +367,124 @@ if ($cronLastRun) {
     <?php endforeach; ?>
     <p class="field-help">Without a key the app still runs — it falls back to deterministic heuristics, and AI-only features (error explanations, playbook narrative, lot valuation) stay quiet rather than guessing.</p>
 
+    <hr style="margin:26px 0 8px">
+    <?php
+        $kitCfg   = kit_config($config['kit'] ?? []);
+        $kitLive  = $kitCfg['api_key'] !== '';
+        $kitOn    = $kitCfg['enabled'] && $kitLive;
+        $kitAuto  = $kitCfg['send_after_minutes'] > 0;
+        $kitErr   = (string) setting('kit_last_error', '');
+        $kitWhen  = (string) setting('kit_last_sent', '');
+
+        // Where did the key actually come from? "I added it to config.php" and
+        // "the app can see it" are different things -- a missing 'kit' block,
+        // a typo, or a stale opcache all look identical from the outside.
+        $kitFileHasBlock = isset($config['kit']) && is_array($config['kit']);
+        $kitFromFile = trim((string) ($config['kit']['api_key'] ?? '')) !== '';
+        $kitFromDb   = trim((string) setting('kit_api_key', '')) !== '';
+        $kitKeySource = $kitFromDb ? 'Superadmin → Settings' : ($kitFromFile ? 'config.php' : 'nowhere');
+        $kitKeyLen = strlen(trim((string) $kitCfg['api_key']));
+    ?>
+    <h2>📣 Kit broadcasts <small style="color:var(--muted);font-weight:400">— push each deal alert to your mailing list</small></h2>
+    <p class="sub">
+        V4 API key from <a href="https://app.kit.com/account_settings/developer_settings" target="_blank" rel="noopener">Kit → Settings → Developer</a>.
+        When this is on, every deal alert that emails you also creates a broadcast in Kit.
+        Status: <strong style="color:<?= $kitOn ? '#3aa66a' : '#e0a935' ?>"><?= $kitOn ? 'on' : ($kitLive ? 'key saved, switched off' : 'no API key') ?></strong>.
+    </p>
+
+    <?php if ($kitAuto): ?>
+        <div class="flash flash-error" style="margin:12px 0">
+            <strong>Auto-send is ON.</strong> Each alert will be scheduled
+            <?= (int) $kitCfg['send_after_minutes'] ?> minutes out and <strong>emailed to your list without review</strong>.
+            The scanner runs every 30 minutes, so this can mail your list many times a day.
+            Set “Auto-send after (minutes)” back to 0 to go back to drafts.
+        </div>
+    <?php else: ?>
+        <p class="field-help">Broadcasts are created as <strong>drafts</strong>. Nothing reaches your list until you open Kit and hit send.</p>
+    <?php endif; ?>
+
+    <p class="field-help" style="margin-top:10px">
+        <strong>Key source:</strong> <?= e($kitKeySource) ?><?= $kitKeyLen > 0 ? ' (' . $kitKeyLen . ' characters)' : '' ?>.
+        <?php if (!$kitFromDb && !$kitFromFile): ?>
+            <br><strong style="color:#e0a935">No key found.</strong>
+            <?php if (!$kitFileHasBlock): ?>
+                config.php has no <code>'kit'</code> block at all — add one, or paste the key in the field below.
+            <?php else: ?>
+                config.php has a <code>'kit'</code> block but its <code>'api_key'</code> is empty.
+            <?php endif; ?>
+            If you just edited config.php and this still says “nowhere”, your host may be serving a cached copy —
+            wait a minute and reload, or restart PHP from hPanel.
+        <?php elseif ($kitFromDb && $kitFromFile): ?>
+            <br>A key is set in both places; the one saved here wins. Clear the field below to fall back to config.php.
+        <?php endif; ?>
+    </p>
+
+    <?php if ($kitErr !== ''): ?>
+        <div class="flash flash-error" style="margin:12px 0"><strong>Last Kit error:</strong> <?= e($kitErr) ?></div>
+    <?php elseif ($kitWhen !== ''): ?>
+        <p class="field-help">Last broadcast created: <?= e(date('M j, Y g:ia', strtotime($kitWhen))) ?>.</p>
+    <?php endif; ?>
+
+    <?php
+        // Render what is ACTUALLY in force, not just what the settings table
+        // holds: a value may be coming from config.php. Saving the form writes
+        // every field, so showing the raw row here would silently overwrite a
+        // config.php value with a blank the moment anyone hits Save.
+        $kitEffective = [
+            'kit_enabled'     => $kitCfg['enabled'] ? '1' : '0',
+            'kit_subject'     => $kitCfg['subject'],
+            'kit_tag_id'      => (string) $kitCfg['tag_id'],
+            'kit_template_id' => (string) $kitCfg['template_id'],
+            'kit_from_email'  => $kitCfg['from_email'],
+        ];
+    ?>
+    <?php foreach ($kitFields as $key => $def):
+        [$label, $help] = [$def[0], $def[1] ?? ''];
+        $isSecret = in_array($key, $secretKeys, true);
+        $set = (string) setting($key, '') !== '' || ($key === 'kit_api_key' && $kitCfg['api_key'] !== '');
+        $val = $kitEffective[$key] ?? setting($key, $defaults[$key] ?? '');
+    ?>
+        <label><?= e($label) ?></label>
+        <?php if ($isSecret): ?>
+            <input name="<?= e($key) ?>" type="password" autocomplete="off" value="" placeholder="<?= $set ? '•••••••• (saved — leave blank to keep)' : 'paste value' ?>">
+        <?php else: ?>
+            <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
+        <?php endif; ?>
+        <p class="field-help"><?= e($help) ?></p>
+    <?php endforeach; ?>
+
     <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap">
         <button class="btn btn-primary" type="submit">Save settings</button>
         <a class="btn" href="/superadmin/settings.php?test=ebay">⚡ Test eBay connection</a>
         <a class="btn" href="/superadmin/settings.php?test=ai">🤖 Test Claude connection</a>
+        <a class="btn" href="/superadmin/settings.php?test=kit">📣 Test Kit connection</a>
+        <a class="btn" href="/superadmin/settings.php?test=kittags">🏷️ Find my Kit tag IDs</a>
     </div>
+
+    <?php if ($kitTags !== null): ?>
+        <div class="kit-tags">
+            <?php if ($kitTags === []): ?>
+                <p><strong>No tags came back.</strong> <?= e($kitTagsMsg) ?></p>
+                <p class="field-help">If you have a tag in Kit, check the API key above is for the same
+                    account. Without a tag ID, members can only unsubscribe permanently — they get no
+                    pause option.</p>
+            <?php else: ?>
+                <p><strong>Your Kit tags.</strong> Copy the ID into “Kit tag ID” above, then Save.</p>
+                <table class="kit-tags-table">
+                    <thead><tr><th>ID</th><th>Tag name</th><th></th></tr></thead>
+                    <tbody>
+                    <?php foreach ($kitTags as $t): ?>
+                        <tr<?= (int)$t['id'] === $kitTagNow ? ' class="is-current"' : '' ?>>
+                            <td><code><?= (int)$t['id'] ?></code></td>
+                            <td><?= e($t['name']) ?></td>
+                            <td><?= (int)$t['id'] === $kitTagNow ? '← currently in use' : '' ?></td>
+                        </tr>
+                    <?php endforeach; ?>
+                    </tbody>
+                </table>
+            <?php endif; ?>
+        </div>
+    <?php endif; ?>
 </form>
 <?php
 layout_footer();
```

**Create `superadmin/broadcast.php`** — complete file, copy verbatim.

Renders the exact HTML that would be sent, so a broadcast can be checked
before it reaches anyone.

```php
<?php
declare(strict_types=1);

/**
 * Broadcast preview — the list-facing clone of a deal alert.
 *
 * Same cards and same figures as the alert that went to you, but every
 * "View on eBay" is a "Log in to view" button pointing at the member login,
 * which lands on /member/alerts.php once they are in. Admin only: members
 * never see this version, and their own alert page keeps the real eBay links.
 *
 * This renders the exact HTML Kit receives, so what you see here is what
 * your list gets.
 */

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use TradingCard101\Auth;
use TradingCard101\DealAlerts;
use TradingCard101\Kit;

Auth::requireAdmin();

$id  = (int) ($_GET['id'] ?? 0);
$row = $id > 0 ? DealAlerts::emailById($pdo, $id) : null;

$cfg   = kit_config($config['kit'] ?? []);
$gated = (bool) ($cfg['gate_links'] ?? true);

// Send from here too, so you can look and then send without losing your place.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_kit') {
    csrf_verify();
    $cfg['send_after_minutes'] = 0;   // a preview send is always a draft
    if (!Kit::hasKey($cfg)) {
        flash('error', 'No Kit API key found. Add one in Settings, or as \'api_key\' in the \'kit\' block of config.php.');
    } elseif (!$row || !$row['items']) {
        flash('error', 'That alert is no longer in the history.');
    } else {
        [$ok, $msg] = Kit::broadcast($cfg, $row['items']);
        flash($ok ? 'success' : 'error', $ok ? $msg . ' It is a DRAFT — open Kit to review and send it.' : $msg);
    }
    redirect('/superadmin/broadcast.php?id=' . $id);
}

layout_header('Broadcast preview', 'admin');
?>
<h1>📣 Broadcast preview</h1>

<?php if (!$row || !$row['items']): ?>
    <p class="sub">That alert is no longer in the history, or its detail wasn't recorded.</p>
    <p><a class="btn" href="/superadmin/alerthistory.php">← Back to Deal Alerts</a></p>
<?php else: ?>
    <p class="sub">
        Sent <strong><?= e(date('M j, Y \a\t g:ia', strtotime($row['sent_at']))) ?></strong> ·
        <?= (int) $row['match_count'] ?> auction<?= (int) $row['match_count'] === 1 ? '' : 's' ?>.
        This is exactly what Kit receives — members never see this version, and their own
        <a href="/member/alerts.php">Deal Alerts page</a> keeps the real eBay links.
    </p>

    <div class="card" style="margin-bottom:18px">
        <?php if ($gated): ?>
            <p style="margin:0">
                🔒 <strong>Links are gated.</strong> Every button says “Log in to view” and goes to
                <code><?= e(DealAlerts::gateUrl()) ?></code>, which lands on the member Deal Alerts page after login.
                The eBay URLs are never written into the email, so forwarding it doesn't leak them.
            </p>
        <?php else: ?>
            <p style="margin:0">
                ⚠️ <strong>Links are NOT gated.</strong> This broadcast carries the real eBay links, so anyone
                on your list — or anyone they forward it to — gets the deals without logging in.
                Set “Replace eBay links” to 1 in <a href="/superadmin/settings.php">Settings</a> to gate them.
            </p>
        <?php endif; ?>
    </div>

    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:18px">
        <a class="btn" href="/superadmin/alerthistory.php">← Back to Deal Alerts</a>
        <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="send_kit">
            <button class="btn btn-primary" type="submit"<?= Kit::hasKey($cfg) ? '' : ' disabled' ?>>📣 Send this to Kit</button>
        </form>
        <span class="field-help" style="margin:0">
            <?= Kit::hasKey($cfg)
                ? 'Creates a draft. Nothing is emailed to your list.'
                : 'No Kit API key found — add one in Settings first.' ?>
        </span>
    </div>

    <?php
        // Rendered in an iframe so the email's own styles are isolated from the
        // admin theme: what shows here is what lands in an inbox, not an
        // approximation reshaped by this page's CSS.
        $html = DealAlerts::emailHtmlFromDisplay($row['items'], $gated);
        // Scripts are sandboxed out, so the frame cannot measure itself. Size
        // it from the item count instead of leaving dead space under short
        // alerts or clipping long ones.
        $frameH = min(4000, 340 + (240 * max(1, count($row['items']))));
    ?>
    <iframe
        title="Broadcast preview"
        style="width:100%;height:<?= (int) $frameH ?>px;border:1px solid var(--line,#23304a);border-radius:12px;background:#f5f5f7"
        sandbox=""
        srcdoc="<?= e('<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0">' . $html . '</body></html>') ?>"></iframe>
<?php endif; ?>
<?php
layout_footer();
```

**Edit `superadmin/alerthistory.php`**

Adds the "Send to Kit" action and the link to the preview above.

```diff
@@ -5,10 +5,35 @@ require __DIR__ . '/../src/bootstrap.php';
 require __DIR__ . '/../src/layout.php';
 
 use TradingCard101\Auth;
+use TradingCard101\DealAlerts;
+use TradingCard101\Kit;
 
 Auth::requireAdmin();
 
 $AH_AREA = 'admin';
 $AH_PRO  = true; // admins always see the full history
+$AH_KIT  = true; // show the manual "Send to Kit" button on each alert
+
+if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_kit') {
+    csrf_verify();
+    $cfg = kit_config($config['kit'] ?? []);
+
+    // A TEST button must never mail the list, whatever auto-send is set to.
+    // Forcing this to 0 makes Kit file the broadcast as a draft every time.
+    $cfg['send_after_minutes'] = 0;
+
+    if (!Kit::hasKey($cfg)) {
+        flash('error', 'No Kit API key found. Add one in Settings, or as \'api_key\' in the \'kit\' block of config.php.');
+    } else {
+        $row = DealAlerts::emailById($pdo, (int) ($_POST['id'] ?? 0));
+        if (!$row || !$row['items']) {
+            flash('error', 'That alert is no longer in the history, or its detail was not recorded.');
+        } else {
+            [$ok, $msg] = Kit::broadcast($cfg, $row['items']);
+            flash($ok ? 'success' : 'error', $ok ? $msg . ' It is a DRAFT — open Kit to review and send it.' : $msg);
+        }
+    }
+    redirect('/superadmin/alerthistory.php');
+}
 
 require __DIR__ . '/../src/alert_history_page.php';
```

---

# Part 3 — Mailing-list sync, pause and unsubscribe

## 3.1 The rule that matters most

**Record the member's wish locally first, and regardless of what Kit says.**

If Kit is down and you call Kit first, a member who clicked unsubscribe stays
on your list and keeps getting mail. That is the one failure here that is
genuinely unacceptable, so the local flag is written before the API call and
is never rolled back on failure. The API error goes into `kit_status` and
surfaces to the admin through `kit_last_error`.

`ensureColumns()` adds four columns to `users`: `email_optout_at`,
`email_paused_at`, `kit_synced_at`, `kit_status`. Self-migrating, no manual
SQL. Call `MailList::ensureColumns($pdo)` on any page that touches them —
`member/account.php`, `member/index.php`, `superadmin/members.php`, and
`verify.php`.

**Create `src/MailList.php`** — complete file, copy verbatim.

```php
<?php
declare(strict_types=1);

namespace TradingCard101;

use PDO;

/**
 * The mailing-list side of a member account: whether they are on the Kit
 * list, and the members-area control for getting off it.
 *
 * Two rules shape this class.
 *
 * 1. NOBODY IS PUSHED TO KIT BEFORE THEY CONFIRM THEIR ADDRESS. Email
 *    verification exists to keep bots and typos out of the member table;
 *    forwarding unconfirmed signups to Kit would undo that, spend money on
 *    addresses that do not exist, and put the sending reputation at risk.
 *    So the push happens in verify.php, not signup.php.
 *
 * 2. UNSUBSCRIBING IS ONE-WAY. Kit's API has no call that returns a
 *    cancelled subscriber to active, and Kit documents unsubscribe as
 *    consent-revoking. Nothing here re-adds anyone automatically.
 *
 * 3. PAUSING IS THE REVERSIBLE ONE, and it is built out of tag membership
 *    because that is the only thing the API lets us take back. It therefore
 *    only works when broadcasts are targeted at a tag; with no tag set the
 *    broadcast goes to everyone and a pause would be a lie, so the control
 *    is hidden rather than shown as a button that does nothing.
 *
 * Local columns mirror what we last saw at Kit so the members area and the
 * admin list can be drawn without an API call per row.
 */
final class MailList
{
    /** Add the list columns to users, once. */
    public static function ensureColumns(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT email_optout_at FROM users LIMIT 1');
            return; // already migrated
        } catch (\Throwable $e) {
            // fall through and add them
        }
        try {
            $pdo->exec('ALTER TABLE users
                ADD COLUMN email_optout_at DATETIME DEFAULT NULL,
                ADD COLUMN email_paused_at DATETIME DEFAULT NULL,
                ADD COLUMN kit_synced_at DATETIME DEFAULT NULL,
                ADD COLUMN kit_status VARCHAR(32) DEFAULT NULL');
        } catch (\Throwable $e) {
            // If ALTER is not permitted the site keeps working: status()
            // reports "unknown", the members area hides the panel, and the
            // Kit push is skipped rather than throwing.
        }
    }

    /** Are the columns actually there? */
    public static function available(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT email_optout_at FROM users LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * What we believe about this member's list state, from local columns
     * only — no API call, so this is safe to run on every page load.
     *
     * @return array{optout:bool,paused:bool,synced:bool,state:string,since:?string}
     */
    public static function status(PDO $pdo, int $userId): array
    {
        $blank = ['optout' => false, 'paused' => false, 'synced' => false, 'state' => 'unknown', 'since' => null];
        try {
            $q = $pdo->prepare('SELECT email_optout_at, email_paused_at, kit_synced_at, kit_status FROM users WHERE id = ?');
            $q->execute([$userId]);
            $r = $q->fetch();
        } catch (\Throwable $e) {
            return $blank;
        }
        if (!$r) {
            return $blank;
        }
        return [
            'optout' => $r['email_optout_at'] !== null,
            'paused' => $r['email_paused_at'] !== null,
            'synced' => $r['kit_synced_at'] !== null,
            'state'  => (string) ($r['kit_status'] ?: 'unknown'),
            'since'  => $r['email_optout_at'] ?: null,
        ];
    }

    /**
     * Put a confirmed member on the list.
     *
     * Refuses to act on anyone who has opted out: a second signup with the
     * same address must not quietly undo an unsubscribe.
     *
     * @return array{0:bool,1:string}
     */
    public static function subscribe(PDO $pdo, int $userId, string $email, string $name = ''): array
    {
        $cfg = \kit_config();
        if (!Kit::hasKey($cfg)) {
            return [false, 'No Kit API key configured.'];
        }

        $st = self::status($pdo, $userId);
        if ($st['optout']) {
            return [false, 'This member has unsubscribed — not re-adding them.'];
        }

        [$ok, $msg, $id] = Kit::subscribe($cfg, $email, $name);
        if ($ok) {
            self::mark($pdo, $userId, ['kit_synced_at' => date('Y-m-d H:i:s'), 'kit_status' => 'active']);
        }
        unset($id);
        return [$ok, $msg];
    }

    /**
     * Stop a member's emails without taking them off the list.
     *
     * Reversible, unlike unsubscribe, which is why it is the option the
     * members area offers first.
     *
     * @return array{0:bool,1:string}
     */
    public static function pause(PDO $pdo, int $userId, string $email): array
    {
        return self::setPaused($pdo, $userId, $email, true);
    }

    /** Start a paused member's emails again. @return array{0:bool,1:string} */
    public static function resume(PDO $pdo, int $userId, string $email): array
    {
        $st = self::status($pdo, $userId);
        if ($st['optout']) {
            // Unsubscribing is a different, stronger thing and it is not
            // undone from here. Resuming would be re-adding someone who
            // revoked consent.
            return [false, 'This account has unsubscribed, which cannot be undone from here.'];
        }
        return self::setPaused($pdo, $userId, $email, false);
    }

    /** @return array{0:bool,1:string} */
    private static function setPaused(PDO $pdo, int $userId, string $email, bool $paused): array
    {
        $cfg = \kit_config();

        // A key but no tag is the dangerous combination: broadcasts go to
        // the whole list, so there is nothing to remove anyone from and the
        // member would keep getting email. Saying "paused" there would be a
        // flat lie, so refuse rather than record a state we cannot honour.
        // (The members area hides the button in this case; this is the
        // backstop for a POST that arrives anyway.)
        if (Kit::hasKey($cfg) && !Kit::canPause($cfg)) {
            return [false, 'Pausing is not set up on this site yet. You can unsubscribe instead.'];
        }

        // Record the member's wish FIRST and regardless. Same reasoning as
        // unsubscribe: what they asked for must not depend on Kit being up.
        self::mark($pdo, $userId, ['email_paused_at' => $paused ? date('Y-m-d H:i:s') : null]);

        if (!Kit::canPause($cfg)) {
            // No Kit at all, so nothing mails these members in the first
            // place. Recording the preference is all there is to do.
            return [true, $paused ? 'Emails paused.' : 'Emails resumed.'];
        }

        [$ok, $msg] = Kit::setTag($cfg, $email, !$paused);
        if (!$ok) {
            self::mark($pdo, $userId, ['kit_status' => $paused ? 'pause_failed' : 'resume_failed']);
            try {
                \set_setting('kit_last_error', date('M j, g:ia') . ' — '
                    . ($paused ? 'pause' : 'resume') . ' failed for a member: ' . $msg);
            } catch (\Throwable $e) {
                // best effort
            }
            return [false, $msg];
        }

        self::mark($pdo, $userId, ['kit_status' => $paused ? 'paused' : 'active']);
        return [true, $msg];
    }

    /**
     * Take a member off the list at their own request.
     *
     * The local flag is set EVEN IF the Kit call fails. The member asked to
     * stop receiving email; recording that must not depend on a third party
     * being reachable. A failed call is surfaced to the admin instead, and
     * the backfill will not re-add them because the flag is set.
     *
     * @return array{0:bool,1:string}
     */
    public static function unsubscribe(PDO $pdo, int $userId, string $email): array
    {
        self::mark($pdo, $userId, [
            'email_optout_at' => date('Y-m-d H:i:s'),
            'kit_status'      => 'cancelled',
        ]);

        $cfg = \kit_config();
        if (!Kit::hasKey($cfg)) {
            // Nothing was ever pushed, so there is nothing at Kit to undo.
            return [true, 'You have been unsubscribed.'];
        }

        [$ok, $msg] = Kit::unsubscribe($cfg, $email);
        if (!$ok) {
            self::mark($pdo, $userId, ['kit_status' => 'cancel_failed']);
            try {
                \set_setting('kit_last_error', date('M j, g:ia') . ' — unsubscribe failed for a member: ' . $msg);
            } catch (\Throwable $e) {
                // best effort
            }
        }
        return [$ok, $msg];
    }

    /**
     * Push confirmed members who are not on the list yet.
     *
     * For the members who signed up before any of this existed. Skips
     * anyone unverified, anyone who has opted out, and anyone already
     * synced, so it is safe to run more than once.
     *
     * @return array{sent:int,failed:int,skipped:int,errors:array<int,string>}
     */
    public static function backfill(PDO $pdo, int $limit = 100): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'errors' => []];

        $cfg = \kit_config();
        if (!Kit::hasKey($cfg)) {
            $out['errors'][] = 'No Kit API key configured.';
            return $out;
        }

        $sql = "SELECT id, email, username FROM users
                 WHERE role = 'member'
                   AND email <> ''
                   AND email_optout_at IS NULL
                   AND kit_synced_at IS NULL
                   AND email_verified_at IS NOT NULL
                 ORDER BY id
                 LIMIT " . max(1, min(500, $limit));

        try {
            $rows = $pdo->query($sql)->fetchAll();
        } catch (\Throwable $e) {
            $out['errors'][] = 'Could not read members: ' . $e->getMessage();
            return $out;
        }

        foreach ($rows as $r) {
            [$ok, $msg] = Kit::subscribe($cfg, (string) $r['email'], (string) $r['username']);
            if ($ok) {
                $out['sent']++;
                self::mark($pdo, (int) $r['id'], [
                    'kit_synced_at' => date('Y-m-d H:i:s'),
                    'kit_status'    => 'active',
                ]);
            } else {
                $out['failed']++;
                if (count($out['errors']) < 5) {
                    $out['errors'][] = $msg;
                }
            }
        }
        return $out;
    }

    /** @param array<string,?string> $cols */
    private static function mark(PDO $pdo, int $userId, array $cols): void
    {
        if ($cols === []) {
            return;
        }
        $set = implode(', ', array_map(static fn(string $c): string => $c . ' = ?', array_keys($cols)));
        try {
            $q = $pdo->prepare('UPDATE users SET ' . $set . ' WHERE id = ?');
            $q->execute([...array_values($cols), $userId]);
        } catch (\Throwable $e) {
            // Columns missing (ALTER refused). Nothing to record.
        }
    }
}
```

**Edit `verify.php`**

This is the hook: the Kit push happens **here**, at confirmation, not at
signup. It is swallowed on purpose — Kit being down must not leave someone
who clicked a valid link staring at an error instead of their account.

(If you created `verify.php` from Part 1, this is already in it. Shown
separately so the hook is explicit.)

```diff
@@ -6,9 +6,11 @@ require __DIR__ . '/src/layout.php';
 
 use TradingCard101\Auth;
 use TradingCard101\EmailVerify;
+use TradingCard101\MailList;
 use TradingCard101\SignupGuard;
 
 EmailVerify::ensureColumns($pdo);
+MailList::ensureColumns($pdo);
 
 $done = false;
 $error = null;
@@ -21,6 +23,23 @@ if ($token !== '') {
     if ($u) {
         Auth::login($pdo, (int) $u['id']);   // straight in, no second password prompt
 
+        // THIS is where the Kit list gets them, not signup.php. Confirming
+        // the address is what makes it worth sending: it is a real inbox,
+        // owned by the person who typed it. Pushing unconfirmed signups
+        // would undo the verification step and pay Kit for addresses that
+        // bounce.
+        //
+        // Swallowed on purpose. Kit being down must not leave someone who
+        // clicked a valid link staring at an error instead of their account.
+        try {
+            MailList::subscribe($pdo, (int) $u['id'], (string) $u['email'], (string) ($u['username'] ?? ''));
+        } catch (\Throwable $e) {
+            try {
+                set_setting('kit_last_error', date('M j, g:ia') . ' — signup push failed: ' . $e->getMessage());
+            } catch (\Throwable $ignored) {
+            }
+        }
+
         // Signup stashed the plan they came for; pick it back up now.
         $pending = (string) ($_SESSION['pending_plan'] ?? '');
         unset($_SESSION['pending_plan']);
```

**Edit `superadmin/members.php`**

The backfill button, the on-list / not-yet-pushed / unsubscribed counts, and
a `List` column.

`backfill()` selects `role='member' AND email<>'' AND email_optout_at IS NULL
AND kit_synced_at IS NULL AND email_verified_at IS NOT NULL`. Keep every
clause — together they make the operation safe to press twice.

Note `($m['email_verified_at'] ?? null)` — read it null-safely so the page
survives being loaded before the migration has run.

```diff
@@ -5,9 +5,17 @@ require __DIR__ . '/../src/bootstrap.php';
 require __DIR__ . '/../src/layout.php';
 
 use TradingCard101\Auth;
+use TradingCard101\Kit;
+use TradingCard101\MailList;
 
 Auth::requireAdmin();
 
+MailList::ensureColumns($pdo);
+$kitCfg  = kit_config($config['kit'] ?? []);
+$kitOn   = Kit::hasKey($kitCfg);
+$canPause = Kit::canPause($kitCfg);
+$mailCols = MailList::available($pdo);
+
 if ($_SERVER['REQUEST_METHOD'] === 'POST') {
     csrf_verify();
     $id = (int)($_POST['id'] ?? 0);
@@ -35,6 +43,18 @@ if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                     ? 'Deleted ' . $name . ' and everything belonging to them.'
                     : 'Could not delete that member.');
             break;
+        case 'kit_backfill':
+            // For the members who joined before any of this existed. It
+            // skips the unverified, the opted-out and the already-synced,
+            // so running it twice does not double-push or resurrect anyone.
+            $r = MailList::backfill($pdo, 100);
+            $bits = [$r['sent'] . ' pushed to Kit'];
+            if ($r['failed'] > 0) { $bits[] = $r['failed'] . ' failed'; }
+            flash(
+                $r['failed'] > 0 || $r['errors'] !== [] ? 'error' : 'success',
+                implode(', ', $bits) . '.' . ($r['errors'] !== [] ? ' ' . implode(' ', $r['errors']) : '')
+            );
+            break;
         case 'set_plan':
             $planId = ($_POST['plan_id'] ?? '') !== '' ? (int)$_POST['plan_id'] : null;
             $sub    = in_array($_POST['sub_status'] ?? '', ['none','trialing','active','past_due','canceled'], true) ? $_POST['sub_status'] : 'none';
@@ -58,11 +78,45 @@ layout_header('Members', 'admin');
 <h1>Members</h1>
 <p class="sub"><?= count($members) ?> member account<?= count($members) === 1 ? '' : 's' ?>.</p>
 
+<?php if ($mailCols):
+    $pending = 0; $onList = 0; $optedOut = 0;
+    foreach ($members as $m) {
+        if ($m['email_optout_at'] !== null)    { $optedOut++; }
+        elseif ($m['kit_synced_at'] !== null)  { $onList++; }
+        elseif (($m['email_verified_at'] ?? null) !== null) { $pending++; }
+    } ?>
+<section class="panel">
+    <div class="panel-head"><h2>Kit mailing list</h2></div>
+    <p><strong><?= $onList ?></strong> on the list ·
+       <strong><?= $pending ?></strong> confirmed but not pushed yet ·
+       <strong><?= $optedOut ?></strong> unsubscribed</p>
+    <p class="sub">New signups are pushed to Kit when they confirm their email address — not when they
+        sign up. Confirming is what proves the address is real, and Kit charges per subscriber.</p>
+    <?php if (!$kitOn): ?>
+        <p class="sub">Add your Kit API key in <a href="/superadmin/settings.php">Settings</a> to use this.</p>
+    <?php elseif (!$canPause): ?>
+        <p class="sub"><strong>Pause is switched off.</strong> Members can only unsubscribe, which is permanent
+            and loses them for good. Pause works by removing a member from the broadcast's tag, so it needs
+            a <strong>Kit tag ID</strong> in <a href="/superadmin/settings.php">Settings</a> — without one the
+            broadcast goes to your whole list and there is nothing to remove them from.</p>
+    <?php elseif ($pending > 0): ?>
+        <form method="post" class="inline">
+            <?= csrf_field() ?>
+            <input type="hidden" name="action" value="kit_backfill">
+            <button class="btn btn-primary" type="submit">Push <?= $pending ?> confirmed member<?= $pending === 1 ? '' : 's' ?> to Kit</button>
+        </form>
+        <p class="sub">Up to 100 at a time. Anyone who has unsubscribed is skipped.</p>
+    <?php else: ?>
+        <p class="sub">Everyone confirmed is already on the list.</p>
+    <?php endif; ?>
+</section>
+<?php endif; ?>
+
 <?php if (!$members): ?>
     <div class="empty">No members yet. They sign up at <a href="/signup.php">/signup.php</a>.</div>
 <?php else: ?>
 <table>
-    <thead><tr><th>Member</th><th>Status</th><th>Plan / Sub</th><th>Refs</th><th>Joined</th><th></th></tr></thead>
+    <thead><tr><th>Member</th><th>Status</th><th>Plan / Sub</th><th>List</th><th>Refs</th><th>Joined</th><th></th></tr></thead>
     <tbody>
     <?php foreach ($members as $m): ?>
         <tr>
@@ -90,6 +144,21 @@ layout_header('Members', 'admin');
                     <button class="btn btn-sm btn-primary" type="submit">Save</button>
                 </form>
             </td>
+            <td><?php
+                if (!$mailCols) {
+                    echo '<span class="sub">—</span>';
+                } elseif ($m['email_optout_at'] !== null) {
+                    echo '<span class="sub" title="Unsubscribed ' . e((string)$m['email_optout_at']) . '">unsubscribed</span>';
+                } elseif ($m['email_paused_at'] !== null) {
+                    echo '<span class="sub" title="Paused ' . e((string)$m['email_paused_at']) . '">paused</span>';
+                } elseif ($m['kit_synced_at'] !== null) {
+                    echo e((string)($m['kit_status'] ?: 'on list'));
+                } elseif (($m['email_verified_at'] ?? null) === null) {
+                    echo '<span class="sub">unconfirmed</span>';
+                } else {
+                    echo '<span class="sub">not pushed</span>';
+                }
+            ?></td>
             <td><?= (int)$m['refs'] ?></td>
             <td><?= e(date('M j, Y', strtotime($m['created_at']))) ?></td>
             <td>
```

---

# Part 4 — Member-facing email controls

Three placements, because a member who wants off your list and cannot find
the control will use the spam button instead — and that hurts far more than
losing one subscriber.

**Show Pause only when it can work.** `Kit::canPause()` is true only with
both a key and a tag id; without a tag the control is hidden everywhere and
the member sees Unsubscribe alone. Do not show a Pause button you cannot
honour — see 2.1.

> I got this wrong first time: I put the controls on the Account page and in
> the footer, which satisfied the letter of the request and not the point of
> it. Members live on the dashboard. Put it there.

**Edit `src/layout.php`**

The standing footer link on every member page, plus the
`$GLOBALS['__layout_area']` the footer needs.

```diff
@@ -58,6 +58,7 @@ function layout_header(string $title, string $area = 'public', ?string $metaDesc
     // Logged-in areas use a left sidebar; the public homepage keeps the top bar.
     $sidebar = in_array($area, ['admin', 'member'], true);
     $GLOBALS['__layout_sidebar'] = $sidebar;
+    $GLOBALS['__layout_area'] = $area;
     $path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
     ?><!doctype html>
 <html lang="en">
@@ -128,9 +129,17 @@ function layout_header(string $title, string $area = 'public', ?string $metaDesc
 function layout_footer(): void
 {
     $sidebar = $GLOBALS['__layout_sidebar'] ?? false;
+    $area = $GLOBALS['__layout_area'] ?? '';
     ?>
 </main>
-<footer class="foot">TradingCard101 — learn the hobby, find the deals · <a href="/">tradingcard101.com</a></footer>
+<footer class="foot">
+    <?php if ($area === 'member'): ?>
+        <?php /* Members can always find their way off the list, from any page,
+                 without hunting for an old email. */ ?>
+        <a href="/member/account.php#email">Email preferences &amp; unsubscribe</a> ·
+    <?php endif; ?>
+    TradingCard101 — learn the hobby, find the deals · <a href="/">tradingcard101.com</a>
+</footer>
 <?php if ($sidebar): ?>
     </div><!-- .content -->
 </div><!-- .shell -->
```

**Edit `member/index.php`**

The dashboard status strip. **This is the important one** — it is where
members land. (This diff also carries the Part 7 live-listings filter.)

```diff
@@ -5,15 +5,22 @@ require __DIR__ . '/../src/bootstrap.php';
 require __DIR__ . '/../src/layout.php';
 
 use TradingCard101\Auth;
+use TradingCard101\Kit;
+use TradingCard101\MailList;
 
 Auth::requireMember();
 Auth::refresh($pdo);
 
+MailList::ensureColumns($pdo);
+$mail     = MailList::status($pdo, Auth::userId());
+$canPause = Kit::canPause(kit_config($config['kit'] ?? []));
+
 // Top deals preview.
+$live  = sql_still_live('l');   // ended auctions must not sit on the board
 $deals = $pdo->query(
     "SELECT l.*, s.label AS search_label FROM listings l
      JOIN searches s ON s.id = l.search_id
-     WHERE l.is_deal = 1
+     WHERE l.is_deal = 1 AND {$live}
      ORDER BY (l.ai_verdict='BUY') DESC, l.ai_hidden_gem DESC, l.discount_pct DESC
      LIMIT 3"
 )->fetchAll();
@@ -35,6 +42,41 @@ layout_header('Dashboard', 'member');
     <?php endif; ?>
 </p>
 
+<?php /* Right where they land. Someone who wants out should not have to
+         hunt for it, and burying it is what gets mail marked as spam. */ ?>
+<section class="panel mail-bar">
+    <?php if ($mail['optout']): ?>
+        <div class="mail-bar-text">
+            <strong>Your emails are off.</strong>
+            <span class="sub">You are unsubscribed — nothing is being sent.</span>
+        </div>
+        <a class="btn btn-sm" href="/member/account.php#email">Details</a>
+    <?php elseif ($mail['paused']): ?>
+        <div class="mail-bar-text">
+            <strong>Your emails are paused.</strong>
+            <span class="sub">Nothing is being sent until you turn them back on.</span>
+        </div>
+        <form method="post" action="/member/account.php" class="inline">
+            <?= csrf_field() ?>
+            <input type="hidden" name="action" value="resume">
+            <button class="btn btn-sm btn-primary" type="submit">Start emails again</button>
+        </form>
+    <?php else: ?>
+        <div class="mail-bar-text">
+            <strong>📬 Deal alert emails are on.</strong>
+            <span class="sub">Every pick also lands on <a href="/member/alerts.php">Deal Alerts</a>.</span>
+        </div>
+        <?php if ($canPause): ?>
+            <form method="post" action="/member/account.php" class="inline">
+                <?= csrf_field() ?>
+                <input type="hidden" name="action" value="pause">
+                <button class="btn btn-sm" type="submit">Pause emails</button>
+            </form>
+        <?php endif; ?>
+        <a class="btn btn-sm" href="/member/account.php#email">Unsubscribe</a>
+    <?php endif; ?>
+</section>
+
 <div class="cards-2">
     <section class="panel">
         <div class="panel-head"><h2>🔥 Top AI deals</h2><a href="/member/deals.php">View all →</a></div>
```

**Edit `member/account.php`**

The full Email preferences panel: pause / resume / unsubscribe, all
CSRF-verified, redirecting to `#email`.

```diff
@@ -5,11 +5,47 @@ require __DIR__ . '/../src/bootstrap.php';
 require __DIR__ . '/../src/layout.php';
 
 use TradingCard101\Auth;
+use TradingCard101\MailList;
 
 Auth::requireMember();
 Auth::refresh($pdo);
 
 $uid = Auth::userId();
+
+MailList::ensureColumns($pdo);
+
+// --- email preferences ---------------------------------------------------
+$mailAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';
+if (in_array($mailAction, ['pause', 'resume', 'unsubscribe'], true)) {
+    csrf_verify();
+    $row = $pdo->prepare('SELECT email FROM users WHERE id = ?');
+    $row->execute([$uid]);
+    $addr = (string) ($row->fetchColumn() ?: '');
+
+    if ($mailAction === 'pause') {
+        [$ok, $msg] = MailList::pause($pdo, $uid, $addr);
+        // Paused locally either way, so the member is told the truth about
+        // their own state rather than shown a third party's error.
+        flash('success', $ok
+            ? 'Emails paused. Turn them back on here whenever you like.'
+            : 'Emails paused. One step is still catching up on our side.');
+    } elseif ($mailAction === 'resume') {
+        [$ok, $msg] = MailList::resume($pdo, $uid, $addr);
+        flash($ok ? 'success' : 'error', $ok ? 'Emails are back on.' : $msg);
+    } else {
+        [$ok, $msg] = MailList::unsubscribe($pdo, $uid, $addr);
+        // Unsubscribed locally whatever Kit said -- see MailList::unsubscribe.
+        // Reporting a failure here would be false and alarming: we have
+        // already stopped mailing them.
+        flash('success', $ok
+            ? 'Done — you will not get any more TradingCard101 emails.'
+            : 'You are unsubscribed. One step is still catching up on our side; nothing further will be sent.');
+    }
+    redirect('/member/account.php#email');
+}
+
+$mail    = MailList::status($pdo, $uid);
+$canPause = TradingCard101\Kit::canPause(kit_config($config['kit'] ?? []));
 $me  = $pdo->prepare('SELECT u.*, p.name AS plan_name FROM users u LEFT JOIN plans p ON p.id = u.plan_id WHERE u.id = ?');
 $me->execute([$uid]);
 $user = $me->fetch();
@@ -54,6 +90,55 @@ layout_header('Account', 'member');
     </section>
 </div>
 
+<section class="panel" id="email">
+    <div class="panel-head"><h2>Email preferences</h2></div>
+    <?php if ($mail['optout']): ?>
+        <p class="mail-off"><strong>You are unsubscribed.</strong> We are not sending you deal alerts or any other
+            TradingCard101 email.</p>
+        <p class="sub">Your account still works exactly as before — every deal is on
+            <a href="/member/alerts.php">Deal Alerts</a> whenever you want to look.</p>
+        <p class="sub">Want them back? Email us and we will send a fresh opt-in link. We cannot switch it back on
+            for you from here: once you unsubscribe, it takes your own say-so to resume.</p>
+
+    <?php elseif ($mail['paused']): ?>
+        <p class="mail-off"><strong>Your emails are paused.</strong> Nothing is being sent, and you are still
+            on the list.</p>
+        <form method="post" class="inline">
+            <?= csrf_field() ?>
+            <input type="hidden" name="action" value="resume">
+            <button class="btn btn-primary" type="submit">Start emails again</button>
+        </form>
+        <p class="sub" style="margin-top:10px">Deals keep piling up on
+            <a href="/member/alerts.php">Deal Alerts</a> while you are paused.</p>
+
+    <?php else: ?>
+        <p>Deal alerts go to <strong><?= e($user['email']) ?></strong>.</p>
+        <?php if ($canPause): ?>
+            <form method="post" class="inline">
+                <?= csrf_field() ?>
+                <input type="hidden" name="action" value="pause">
+                <button class="btn" type="submit">Pause emails</button>
+            </form>
+            <p class="sub" style="margin-top:8px">Pausing stops every email and can be undone here any time.</p>
+        <?php endif; ?>
+        <details class="mail-unsub">
+            <summary>Or unsubscribe permanently</summary>
+            <div class="mail-unsub-body">
+                <p>This stops every TradingCard101 email, including deal alerts.</p>
+                <p class="sub"><strong>It cannot be undone from this page.</strong> Turning it back on means
+                    opting in again from scratch<?= $canPause ? ' — pause above if you only want a break' : '' ?>.</p>
+                <p class="sub">Your membership and your access to <a href="/member/alerts.php">Deal Alerts</a>
+                    are not affected.</p>
+                <form method="post">
+                    <?= csrf_field() ?>
+                    <input type="hidden" name="action" value="unsubscribe">
+                    <button class="btn btn-danger" type="submit">Yes, unsubscribe me</button>
+                </form>
+            </div>
+        </details>
+    <?php endif; ?>
+</section>
+
 <section class="panel">
     <div class="panel-head"><h2>Profile</h2></div>
     <p><strong>Username:</strong> <?= e($user['username']) ?> · <strong>Email:</strong> <?= e($user['email']) ?></p>
```

---

# Part 5 — Keep affiliate links out of email

**eBay Partner Network's terms do not permit affiliate links in email.** They
are fine on web pages. Four senders were putting ePN-wrapped links into mail:
`DealAlerts`, `Playbook`, `ErrorCards` and `LotFinder`. Your fork inherited
all four, with the same call counts.

`ebay_plain_link()` is in the `src/helpers.php` diff in Part 2. Replace
`\epn_link(` with `\ebay_plain_link(` in the **email paths only** — web
pages keep `epn_link()`, because the members area is exactly where affiliate
links belong and should keep earning.

Strip at **both** store and render time. Stripping at render as well means
alert rows already recorded with affiliate-wrapped URLs are cleaned when
displayed, with no migration.

**Edit `src/DealAlerts.php`**

Stores the plain URL, strips defensively in both the HTML and text
renderers, and adds the gated "Log in to view" mode. With `kit_gate_links`
on, the email contains no eBay URL at all — buttons point at
`/login.php?next=/member/alerts.php`, and the affiliate links live on the
page the member lands on.

```diff
@@ -48,6 +48,12 @@ final class DealAlerts
         // so the page can never show an alert nobody received.
         self::record($pdo, $matches);
 
+        // Push the same picks to Kit as a broadcast. Deliberately last and
+        // deliberately swallowed: the alert email has already gone out, so a
+        // Kit outage must not stop these auctions being marked notified —
+        // that would re-send the same email every 30 minutes.
+        self::toKit($matches);
+
         $mark = $pdo->prepare('UPDATE listings SET notified = 1 WHERE id = ?');
         foreach ($matches as $m) {
             $mark->execute([(int)$m['id']]);
@@ -286,7 +292,33 @@ final class DealAlerts
         return $out;
     }
 
-    private static function displayFields(array $m): array
+    /**
+     * One logged alert by id, in the same shape history() returns.
+     * Used by the admin "Send to Kit" button.
+     */
+    public static function emailById(PDO $pdo, int $id): ?array
+    {
+        try {
+            self::ensureTable($pdo);
+            $st = $pdo->prepare('SELECT id, sent_at, match_count, payload FROM alert_emails WHERE id = ?');
+            $st->execute([$id]);
+            $r = $st->fetch();
+        } catch (\Throwable $e) {
+            return null;
+        }
+        if (!$r) {
+            return null;
+        }
+        $items = json_decode((string) $r['payload'], true);
+        return [
+            'id'          => (int) $r['id'],
+            'sent_at'     => (string) $r['sent_at'],
+            'match_count' => (int) $r['match_count'],
+            'items'       => is_array($items) ? $items : [],
+        ];
+    }
+
+    public static function displayFields(array $m): array
     {
         $hrs = (int) max(0, round((float)$m['hours_left']));
         $comp = null;
@@ -302,12 +334,42 @@ final class DealAlerts
             'price' => '$' . number_format((float)$m['price'], 2),
             'bids'  => (int) $m['bid_count'],
             'ends'  => $hrs >= 48 ? '~' . (int) round($hrs / 24) . ' days' : "~{$hrs}h",
-            'url'   => \function_exists('epn_link') ? \epn_link((string)$m['item_url']) : (string)$m['item_url'],
+            // Stored PLAIN. The alert email must not carry affiliate tracking
+            // (ePN forbids it), and the web pages wrap it with epn_link()
+            // themselves, which is where the affiliate links belong.
+            'url'   => (string) $m['item_url'],
             'comp'  => $comp,
             'trig'  => implode(', ', $m['triggers']),
         ];
     }
 
+    /**
+     * Hand the alert to Kit, recording the outcome where Settings can show it.
+     * Never throws: the caller is past the point of no return.
+     *
+     * @param array<int,array<string,mixed>> $matches
+     */
+    private static function toKit(array $matches): void
+    {
+        try {
+            $cfg = \kit_config();
+            if (!Kit::enabled($cfg)) {
+                return;
+            }
+            [$ok, $msg] = Kit::broadcast($cfg, array_map([self::class, 'displayFields'], $matches));
+            \set_setting('kit_last_error', $ok ? '' : date('M j, g:ia') . ' — ' . $msg);
+            if ($ok) {
+                \set_setting('kit_last_sent', date('Y-m-d H:i:s'));
+            }
+        } catch (\Throwable $e) {
+            try {
+                \set_setting('kit_last_error', date('M j, g:ia') . ' — ' . $e->getMessage());
+            } catch (\Throwable $ignored) {
+                // Nothing left to do; the alert email already went out.
+            }
+        }
+    }
+
     /** Plain-text fallback shown by clients that don't render HTML. */
     public static function emailText(array $matches): string
     {
@@ -323,7 +385,7 @@ final class DealAlerts
                     : "  Comp median {$d['comp']['median']} ({$d['comp']['count']} sales)";
             }
             $lines[] = "  Matched: {$d['trig']}";
-            $lines[] = "  View on eBay: {$d['url']}";
+            $lines[] = '  View on eBay: ' . \ebay_plain_link((string) $d['url']);
             $lines[] = "";
         }
         $lines[] = "— TradingCard101 deal agent";
@@ -333,16 +395,42 @@ final class DealAlerts
     /** Rich HTML digest — inline styles and table layout for email clients. */
     public static function emailHtml(array $matches): string
     {
-        $n    = count($matches);
+        return self::emailHtmlFromDisplay(array_map([self::class, 'displayFields'], $matches));
+    }
+
+    /**
+     * Where a gated "Login to View" button sends people: the member login,
+     * which bounces them to the member Deal Alerts page once they are in.
+     */
+    public static function gateUrl(): string
+    {
+        $base = rtrim((string) \setting('site_url', 'https://tradingcard101.com'), '/');
+        return $base . '/login.php?next=' . rawurlencode('/member/alerts.php');
+    }
+
+    /**
+     * The renderer, over already-flattened display rows. alert_emails stores
+     * exactly these, so re-sending a logged alert reproduces the mail that
+     * went out byte for byte instead of re-reading today's eBay prices.
+     *
+     * @param array<int,array<string,mixed>> $display
+     */
+    public static function emailHtmlFromDisplay(array $display, bool $gated = false): string
+    {
+        // Gated = the list broadcast. Same cards, same figures, but the eBay
+        // link is replaced by a login that lands on the member alerts page.
+        // The eBay URLs are never put in the HTML at all, so forwarding the
+        // email does not leak them.
+        $gateUrl = $gated ? self::gateUrl() : '';
+        $n    = count($display);
         $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
         $intro = $n === 1
             ? '1 auction matched your alert triggers.'
             : "{$n} auctions matched your alert triggers, best value first.";
-        $preheader = \e($intro . ($matches ? ' Top match: ' . (string)($matches[0]['ai_card'] ?: $matches[0]['title']) : ''));
+        $preheader = \e($intro . ($display ? ' Top match: ' . (string)($display[0]['card'] ?? '') : ''));
 
         $rows = '';
-        foreach ($matches as $m) {
-            $d = self::displayFields($m);
+        foreach ($display as $d) {
             $compLine = '';
             if ($d['comp']) {
                 $compLine = $d['comp']['under'] > 0
@@ -361,9 +449,11 @@ final class DealAlerts
                 . ' &middot; ends in ' . \e($d['ends']) . '</p>'
                 . $compLine
                 . '<p style="margin:8px 0 0;font-size:12px;line-height:1.4;color:#86868b;' . $font . '">Matched: ' . \e($d['trig']) . '</p>'
-                . '<p style="margin:16px 0 0"><a href="' . \e($d['url']) . '" '
+                . '<p style="margin:16px 0 0"><a href="'
+                . \e($gated ? $gateUrl : \ebay_plain_link((string) $d['url'])) . '" '
                 . 'style="display:inline-block;background:#0071e3;color:#ffffff;font-size:13px;font-weight:600;line-height:1;'
-                . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">View on eBay</a></p>'
+                . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">'
+                . ($gated ? 'Log in to view' : 'View on eBay') . '</a></p>'
                 . '</td></tr>';
         }
 
@@ -379,6 +469,10 @@ final class DealAlerts
             . '</td></tr>'
             . '<tr><td style="padding:14px 28px 22px">'
             . '<p style="margin:0;font-size:14px;line-height:1.5;color:#1d1d1f;' . $font . '">' . \e($intro) . '</p>'
+            . ($gated
+                ? '<p style="margin:10px 0 0;font-size:13px;line-height:1.5;color:#6e6e73;' . $font . '">'
+                  . 'Log in to see the live auctions behind these picks.</p>'
+                : '')
             . '</td></tr>'
             . $rows
             . '</table>'
```

**Edit `src/Playbook.php`**

```diff
@@ -554,7 +554,7 @@ final class Playbook
                 . number_format((float)$t['max_bid'], 2)
                 . ' <span style="font-weight:400;color:#1d7d46">(nets ~$' . number_format((float)$t['est_net'], 2) . ')</span></p>'
                 . '<p style="margin:8px 0 0;font-size:12px;line-height:1.5;color:#86868b;' . $font . '">' . \e((string)$t['reason']) . '</p>'
-                . '<p style="margin:14px 0 0"><a href="' . \e(\epn_link((string)$t['item_url'])) . '" '
+                . '<p style="margin:14px 0 0"><a href="' . \e(\ebay_plain_link((string)$t['item_url'])) . '" '
                 . 'style="display:inline-block;background:#0071e3;color:#ffffff;font-size:13px;font-weight:600;line-height:1;'
                 . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">View on eBay</a>'
                 . ' &nbsp; <a href="' . \e(\ebay_sold_link((string)$t['card'])) . '" '
@@ -578,7 +578,7 @@ final class Playbook
                 . ' &middot; <span style="font-weight:700;color:#b8860b">est. value $' . number_format((float)$t['est_resale'], 2) . '</span></p>'
                 . '<p style="margin:4px 0 0;font-size:12px;line-height:1.5;color:#86868b;' . $font . '">' . \e((string)$t['reason']) . '</p>'
                 . '<p style="margin:8px 0 0;font-size:12px;' . $font . '">'
-                . '<a href="' . \e(\epn_link((string)$t['item_url'])) . '" style="color:#0071e3;text-decoration:none;font-weight:600">View on eBay</a>'
+                . '<a href="' . \e(\ebay_plain_link((string)$t['item_url'])) . '" style="color:#0071e3;text-decoration:none;font-weight:600">View on eBay</a>'
                 . ' &nbsp;&middot;&nbsp; <a href="' . \e(\ebay_sold_link((string)$t['card'])) . '" style="color:#0071e3;text-decoration:none">recent sold prices &rsaquo;</a></p>';
         }
         if ($gemHtml !== '') {
@@ -591,7 +591,7 @@ final class Playbook
         $watchHtml = '';
         foreach (array_slice($watch, 0, 5) as $t) {
             $watchHtml .= '<p style="margin:8px 0 0;font-size:12px;line-height:1.5;color:#6e6e73;' . $font . '">&bull; '
-                . '<a href="' . \e(\epn_link((string)$t['item_url'])) . '" style="color:#0071e3;text-decoration:none;font-weight:600">'
+                . '<a href="' . \e(\ebay_plain_link((string)$t['item_url'])) . '" style="color:#0071e3;text-decoration:none;font-weight:600">'
                 . \e((string)$t['card']) . '</a> — ' . \e((string)$t['reason']) . '</p>';
         }
         if ($watchHtml !== '') {
@@ -659,7 +659,7 @@ final class Playbook
                 . " · {$t['bid_count']} bids · MAX BID $" . number_format((float)$t['max_bid'], 2)
                 . ' (nets ~$' . number_format((float)$t['est_net'], 2) . ')';
             $lines[] = "  {$t['reason']}";
-            $lines[] = '  View on eBay: ' . \epn_link((string)$t['item_url']);
+            $lines[] = '  View on eBay: ' . \ebay_plain_link((string)$t['item_url']);
             $lines[] = '';
         }
         $watchAll = array_filter($plan['targets'], fn ($t) => $t['kind'] === 'WATCH');
```

**Edit `src/ErrorCards.php`**

```diff
@@ -400,7 +400,7 @@ final class ErrorCards
                     ? '<p style="margin:10px 0 0;font-size:12px;line-height:1.5;color:#86868b;' . $font . '">'
                       . '<strong style="color:#1d1d1f">Check:</strong> ' . \e((string)$e['what_to_look_for']) . '</p>'
                     : '')
-                . '<p style="margin:14px 0 0"><a href="' . \e(\epn_link((string)$l['item_url'])) . '" '
+                . '<p style="margin:14px 0 0"><a href="' . \e(\ebay_plain_link((string)$l['item_url'])) . '" '
                 . 'style="display:inline-block;background:#0071e3;color:#ffffff;font-size:13px;font-weight:600;line-height:1;'
                 . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">View on eBay</a>'
                 . ' &nbsp; <a href="https://tradingcard101.com/errors.php?card=' . \e((string)$e['slug']) . '" '
@@ -441,7 +441,7 @@ final class ErrorCards
             if (trim((string)($e['what_to_look_for'] ?? '')) !== '') {
                 $lines[] = "  Check: {$e['what_to_look_for']}";
             }
-            $lines[] = '  View on eBay: ' . \epn_link((string)$l['item_url']);
+            $lines[] = '  View on eBay: ' . \ebay_plain_link((string)$l['item_url']);
             $lines[] = '  Guide: https://tradingcard101.com/errors.php?card=' . $e['slug'];
             $lines[] = '';
         }
```

**Edit `src/LotFinder.php`**

```diff
@@ -257,7 +257,7 @@ final class LotFinder
                 ? '$' . number_format((float)$l['ai_est_low'], 0) . '–$' . number_format((float)$l['ai_est_high'], 0)
                 : null,
             'reason'   => (string) ($l['ai_reason'] ?? ''),
-            'url'      => \epn_link((string)$l['item_url']),
+            'url'      => \ebay_plain_link((string)$l['item_url']),
         ];
     }
```

---

# Part 6 — Free vs Pro

All three use your existing `Auth::isPro()`, which is identical to
SportCard101's.

**Edit `src/alert_history_page.php`**

Free members get the 7 most recent alerts, top 3 auctions each, newest
expanded. Items within an alert are already value-sorted, so the first few
are the best few rather than an arbitrary slice.

The banner prints the **real** count, not the cap — promising 7 and showing 2
reads as a broken page.

```diff
@@ -20,20 +20,30 @@ use TradingCard101\DealAlerts;
 /** @var PDO $pdo */
 $AH_AREA = $AH_AREA ?? 'member';
 $AH_PRO  = (bool) ($AH_PRO ?? false);
-
-// Free members get the newest email only, trimmed to its first few auctions.
-const AH_FREE_EMAILS = 1;
+$AH_KIT  = (bool) ($AH_KIT ?? false);   // admin-only manual "Send to Kit"
+$AH_KIT_CFG = $AH_KIT ? \kit_config($config['kit'] ?? []) : [];
+// The button needs a KEY, not the automatic switch -- testing the key is what
+// you do before turning the automatic push on.
+$AH_KIT_ON  = $AH_KIT && \TradingCard101\Kit::hasKey($AH_KIT_CFG);
+$AH_KIT_AUTO = $AH_KIT_ON && \TradingCard101\Kit::enabled($AH_KIT_CFG);
+
+// Free members get the most recent alerts, each trimmed to its top auctions.
+// Items inside an alert are already ordered best-value-first, so the first
+// few are the best few, not an arbitrary slice.
+const AH_FREE_EMAILS = 7;
 const AH_FREE_ITEMS  = 3;
 
 $emails = DealAlerts::history($pdo, $AH_PRO ? 120 : AH_FREE_EMAILS);
 $total  = count($emails);
 
+$freeAlerts = 0;
 if (!$AH_PRO) {
     $emails = array_slice($emails, 0, AH_FREE_EMAILS);
     foreach ($emails as $i => $e) {
         $emails[$i]['items']  = array_slice($e['items'], 0, AH_FREE_ITEMS);
         $emails[$i]['capped'] = $e['match_count'] > AH_FREE_ITEMS;
     }
+    $freeAlerts = count($emails);
 }
 
 /**
@@ -69,9 +79,12 @@ layout_header('Deal Alerts', $AH_AREA);
 
 <?php if (!$AH_PRO): ?>
     <div class="mock-note">
-        🔒 You're seeing a <strong>free preview</strong> — the latest alert's top
-        <?= AH_FREE_ITEMS ?> auctions. <a href="/member/account.php">Upgrade to Pro</a>
-        for the full alert history.
+        <?php /* The real count, not the cap: with fewer alerts on record than
+                 the cap, promising 7 and showing 2 reads as a broken page. */ ?>
+        🔒 You're seeing a <strong>free preview</strong> — the
+        <?= $freeAlerts === 1 ? 'latest alert' : $freeAlerts . ' most recent alerts' ?>,
+        top <?= AH_FREE_ITEMS ?> auctions each.
+        <a href="/member/account.php">Upgrade to Pro</a> for the full alert history.
     </div>
 <?php endif; ?>
 
@@ -106,6 +119,27 @@ layout_header('Deal Alerts', $AH_AREA);
                 <span class="ah-count"><?= (int) $em['match_count'] ?> auction<?= (int) $em['match_count'] === 1 ? '' : 's' ?> matched your alert triggers, best value first.</span>
             </summary>
 
+            <?php if ($AH_KIT && $em['items']): ?>
+                <form method="post" class="ah-kit">
+                    <?= csrf_field() ?>
+                    <input type="hidden" name="action" value="send_kit">
+                    <input type="hidden" name="id" value="<?= (int) $em['id'] ?>">
+                    <button class="btn btn-sm" type="submit"<?= $AH_KIT_ON ? '' : ' disabled' ?>>📣 Send to Kit</button>
+                    <a class="btn btn-sm" href="/superadmin/broadcast.php?id=<?= (int) $em['id'] ?>">👁 Preview broadcast</a>
+                    <span class="ah-kit-note">
+                        <?php if (!$AH_KIT_ON): ?>
+                            No Kit API key found. Add one in <a href="/superadmin/settings.php">Settings</a>,
+                            or as <code>'api_key'</code> in the <code>'kit'</code> block of config.php.
+                        <?php elseif (!$AH_KIT_AUTO): ?>
+                            Creates a draft broadcast. Nothing is emailed to your list.
+                            <em>Automatic sending is off — set “Send alerts to Kit” to 1 in Settings to push every alert.</em>
+                        <?php else: ?>
+                            Creates a draft broadcast. Nothing is emailed to your list.
+                        <?php endif; ?>
+                    </span>
+                </form>
+            <?php endif; ?>
+
             <?php if (!$em['items']): ?>
                 <div class="empty">This alert's detail wasn't recorded.</div>
             <?php else: ?>
@@ -131,7 +165,7 @@ layout_header('Deal Alerts', $AH_AREA);
                                 <p class="ah-trig">Matched: <?= e((string) $it['trig']) ?></p>
                             <?php endif; ?>
                             <?php if (!empty($it['url'])): ?>
-                                <a class="btn btn-primary btn-sm" href="<?= e((string) $it['url']) ?>" target="_blank" rel="noopener">View on eBay →</a>
+                                <a class="btn btn-primary btn-sm" href="<?= e(epn_link((string) $it['url'])) ?>" target="_blank" rel="noopener">View on eBay →</a>
                             <?php endif; ?>
                         </article>
                     <?php endforeach; ?>
```

**Edit `member/deals.php`**

Top 9 for free members — three rows of the three-across grid. "(top 9)"
shows only when the board actually has 9 or more, for the same reason.

```diff
@@ -10,12 +10,14 @@ Auth::requireMember();
 Auth::refresh($pdo);
 $isPro = Auth::isPro();
 
-// Free members see a teaser (top 3); Pro members see the full board.
-$limit = $isPro ? 200 : 3;
+// Free members see a teaser; Pro members see the full board.
+const DEALS_FREE = 9;
+$limit = $isPro ? 200 : DEALS_FREE;
+$live  = sql_still_live('l');   // ended auctions must not sit on the board
 $deals = $pdo->query(
     "SELECT l.*, s.label AS search_label FROM listings l
      JOIN searches s ON s.id = l.search_id
-     WHERE l.is_deal = 1
+     WHERE l.is_deal = 1 AND {$live}
      ORDER BY (l.ai_verdict='BUY') DESC, l.ai_hidden_gem DESC, l.discount_pct DESC, l.last_seen_at DESC
      LIMIT {$limit}"
 )->fetchAll();
@@ -27,7 +29,10 @@ layout_header('AI Deals', 'member');
 
 <?php if (!$isPro): ?>
 <div class="mock-note">
-    🔒 You're seeing a <strong>free preview</strong> (top 3). <a href="/member/account.php">Upgrade to Pro</a> to unlock the full board, alerts, and flip-margin math.
+    <?php /* The real count, not the cap: on a thin board, promising a top 9
+             and showing 2 reads as broken rather than generous. */ ?>
+    🔒 You're seeing a <strong>free preview</strong><?= count($deals) >= DEALS_FREE ? ' (top ' . DEALS_FREE . ')' : '' ?>.
+    <a href="/member/account.php">Upgrade to Pro</a> to unlock the full board, alerts, and flip-margin math.
 </div>
 <?php endif; ?>
```

**Edit `member/inventory.php`**

My Collection becomes Pro-only.

**The gate goes here, not in `src/inventory_page.php`.** Your
`superadmin/mycards.php` includes that same shared file — I checked — so
gating the shared file would lock you out of your own collection.

The lock screen argues the case rather than listing features: it opens with
the arithmetic most collectors never do. A card bought at $420 + $12.50
shipping and sold for $470 looks like +$50 and is really −$31.60 once a 13%
fee and $8 return postage land. Those figures are generic, not
sports-specific — the copy ports as-is.

```diff
@@ -9,6 +9,86 @@ use TradingCard101\Auth;
 Auth::requireMember();
 Auth::refresh($pdo);
 
+// Pro only.
+//
+// The gate lives here rather than in src/inventory_page.php because that file
+// is shared with superadmin/mycards.php, and an admin must keep their own
+// collection whatever plan the account is on.
+if (!Auth::isPro()) {
+    layout_header('My Collection', 'member');
+    ?>
+    <h1>🗃️ My Collection</h1>
+    <p class="sub">What you paid, what it is worth today, and what you made when it sold.</p>
+
+    <section class="locked">
+        <span class="locked-badge">🔒 Pro feature</span>
+        <h2>Most collectors can't tell you if they're actually making money</h2>
+        <p class="locked-lead">
+            Not because they're careless — because the number is genuinely hard to see. You
+            remember what you paid for a card. You don't remember the shipping, the grading, or
+            what the platform took on the way out. So a sale <em>feels</em> like a win while the
+            money says otherwise.
+        </p>
+
+        <figure class="locked-demo">
+            <figcaption>A real-shaped example</figcaption>
+            <table class="locked-math">
+                <tr><th colspan="2" class="lm-head">What you put in</th></tr>
+                <tr><td>Card</td><td>$420.00</td></tr>
+                <tr><td>Shipping in</td><td>$12.50</td></tr>
+                <tr class="lm-total"><td>Your real cost</td><td>$432.50</td></tr>
+
+                <tr><th colspan="2" class="lm-head">What you got back</th></tr>
+                <tr><td>Sold for</td><td>$470.00</td></tr>
+                <tr><td>Selling fees <small>(say 13%)</small></td><td>−$61.10</td></tr>
+                <tr><td>Shipping out</td><td>−$8.00</td></tr>
+                <tr class="lm-total"><td>Actually received</td><td>$400.90</td></tr>
+            </table>
+            <p class="locked-verdict">
+                Looks like <strong class="pos">+$50.00</strong>.
+                Really <strong class="neg">−$31.60</strong>.
+            </p>
+            <p class="locked-demo-note">
+                An $81.60 swing on one card — and nothing on the listing page would have told you.
+            </p>
+        </figure>
+
+        <h3 class="locked-h3">What tracking actually changes</h3>
+        <ul class="locked-list">
+            <li><strong>You learn your real break-even</strong>
+                <span>The number you have to clear to make a cent — fees and both legs of
+                      shipping included. Price below it and you are paying someone to take
+                      the card.</span></li>
+            <li><strong>You notice when a card has run</strong>
+                <span>Cards don't announce themselves. Yours are valued against the median of
+                      real completed sales for that exact card and grade — not asking prices —
+                      and re-checked as new sales land every 30 minutes. A card quietly up 60%
+                      is a selling decision you can only make if you can see it.</span></li>
+            <li><strong>You find out which buys actually worked</strong>
+                <span>Booked profit across everything you've sold shows the pattern — which
+                      players, sets and grades returned, and which ones you keep losing on.
+                      That is the difference between collecting and buying well.</span></li>
+            <li><strong>You stop guessing at tax time</strong>
+                <span>If you sell with any regularity you need cost basis per card with dates.
+                      Reconstructing it in April from old emails is miserable; having it already
+                      is not.</span></li>
+        </ul>
+
+        <p class="locked-close">
+            TradingCard101 already tells you what's <em>worth buying</em>.
+            This is the half that tells you whether it worked.
+        </p>
+        <a class="btn btn-primary btn-lg" href="/member/account.php">Upgrade to Pro →</a>
+        <p class="locked-foot">
+            Adding a card takes about ten seconds — paste the name, the rest can wait.
+            Your free account keeps its deal alerts and the AI deal board either way.
+        </p>
+    </section>
+    <?php
+    layout_footer();
+    return;
+}
+
 // Members manage their own collection only.
 $INV_OWNER = Auth::userId();
 $INV_AREA  = 'member';
```

**Edit `src/inventory_page.php`**

Two real defects fixed while restyling, both of which your fork has:

- Every row carried an always-open five-field "mark sold" form plus a
  list-price form — about 330px of inputs per row. That pushed the table past
  the right edge and **clipped the Edit button out of reach**. Both now sit
  behind `<details>` disclosures.
- A loss rendered as `$-355.00`, minus in the wrong place, in a hardcoded
  `#1d7d46`/`#e05555` that is near-black on the dark theme. One formatter now
  does all of it: `+$` for gains, a real `−` for losses, theme green/red, and
  zero left uncoloured — a green `$0.00` reads as a win.

```diff
@@ -118,32 +118,73 @@ $pf   = Inventory::portfolio($rows);
 
 $fv = fn (string $k, string $d = '') => e((string)($editing[$k] ?? $d));
 
+/**
+ * A profit figure, as [css class, text]. Zero is deliberately neutral --
+ * colouring "$0.00" green reads as a gain when nothing has happened.
+ * @return array{0:string,1:string}
+ */
+$pnl = static function (float $v): array {
+    if (abs($v) < 0.005) {
+        return ['', '$0.00'];
+    }
+    return [$v > 0 ? 'pos' : 'neg', ($v > 0 ? '+' : '−') . '$' . number_format(abs($v), 2)];
+};
+
 layout_header('My Collection', $INV_AREA);
 ?>
 <h1>🗃️ My Collection</h1>
 <p class="sub">Your cards, costs, and sales — valued live against TradingCard101's sold-comp database. Quick-add takes 10 seconds; details can come later.</p>
 
-<div class="card" style="margin-bottom:16px">
-    <div style="display:flex;gap:26px;flex-wrap:wrap">
-        <div><small style="color:var(--muted)">Active cards</small><br><strong style="font-size:1.3rem"><?= (int)$pf['active'] ?></strong></div>
-        <div><small style="color:var(--muted)">Invested (cost + ship)</small><br><strong style="font-size:1.3rem">$<?= number_format($pf['invested'], 2) ?></strong></div>
-        <div><small style="color:var(--muted)">Est. value (<?= (int)$pf['valued'] ?> of <?= (int)$pf['active'] ?> valued)</small><br><strong style="font-size:1.3rem"><?= $pf['valued'] ? '$' . number_format($pf['est'], 2) : '—' ?></strong></div>
-        <div><small style="color:var(--muted)">Unrealized P&amp;L (valued cards)</small><br><strong style="font-size:1.3rem;color:<?= $pf['unrealized'] >= 0 ? '#1d7d46' : '#e05555' ?>"><?= $pf['valued'] ? '$' . number_format($pf['unrealized'], 2) : '—' ?></strong></div>
-        <div><small style="color:var(--muted)">Realized P&amp;L (<?= (int)$pf['sold'] ?> sold)</small><br><strong style="font-size:1.3rem;color:<?= $pf['realized'] >= 0 ? '#1d7d46' : '#e05555' ?>">$<?= number_format($pf['realized'], 2) ?></strong></div>
+<?php
+[$unCls, $unTxt] = $pnl((float) $pf['unrealized']);
+[$reCls, $reTxt] = $pnl((float) $pf['realized']);
+?>
+<section class="inv-stats">
+    <div class="inv-stat">
+        <span class="inv-stat-label">Active cards</span>
+        <span class="inv-stat-value"><?= (int) $pf['active'] ?></span>
+        <span class="inv-stat-sub">in hand</span>
+    </div>
+    <div class="inv-stat">
+        <span class="inv-stat-label">Invested</span>
+        <span class="inv-stat-value">$<?= number_format($pf['invested'], 2) ?></span>
+        <span class="inv-stat-sub">card + shipping</span>
+    </div>
+    <div class="inv-stat">
+        <span class="inv-stat-label">Estimated value</span>
+        <span class="inv-stat-value<?= $pf['valued'] ? '' : ' none' ?>"><?= $pf['valued'] ? '$' . number_format($pf['est'], 2) : '—' ?></span>
+        <span class="inv-stat-sub"><?= (int) $pf['valued'] ?> of <?= (int) $pf['active'] ?> valued</span>
     </div>
-    <p style="margin:10px 0 0;color:var(--muted)"><small>Valuations use the median of real tracked auction sales (90 days) for your exact card and grade — PSA-graded cards only for now. "—" means the market hasn't produced enough sales yet; the database grows every 30 minutes.</small></p>
-</div>
+    <div class="inv-stat">
+        <span class="inv-stat-label">Unrealized P&amp;L</span>
+        <span class="inv-stat-value <?= $pf['valued'] ? $unCls : 'none' ?>"><?= $pf['valued'] ? e($unTxt) : '—' ?></span>
+        <span class="inv-stat-sub">valued cards only</span>
+    </div>
+    <div class="inv-stat">
+        <span class="inv-stat-label">Realized P&amp;L</span>
+        <span class="inv-stat-value <?= e($reCls) ?>"><?= e($reTxt) ?></span>
+        <span class="inv-stat-sub"><?= (int) $pf['sold'] ?> sold</span>
+    </div>
+</section>
+<p class="inv-note">
+    Valuations use the median of real tracked auction sales over 90 days for your exact card and
+    grade — PSA-graded cards only for now. <strong>—</strong> means the market has not produced
+    enough sales yet; the database grows every 30 minutes.
+</p>
 
-<div class="card" style="margin-bottom:16px">
-    <h2 style="margin-top:0"><?= $editing ? 'Edit card' : 'Add a card' ?></h2>
+<section class="card inv-add">
+    <div class="inv-add-head">
+        <h2><?= $editing ? 'Edit card' : 'Add a card' ?></h2>
+        <span class="inv-add-hint"><?= $editing ? 'Change anything and save.' : 'Name is all you need — the rest can wait.' ?></span>
+    </div>
     <form method="post"><?= csrf_field() ?>
         <input type="hidden" name="action" value="<?= $editing ? 'update' : 'add' ?>">
         <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
 
-        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
-            <input name="card_name" style="flex:2;min-width:260px" placeholder="Card (e.g. 2018 Prizm Luka Dončić Rookie #280 Silver)" value="<?= $fv('card_name') ?>" required>
-            <input name="card_cost" type="number" step="0.01" min="0" style="width:110px" placeholder="card $" value="<?= $fv('card_cost') ?>">
-            <input name="ship_cost" type="number" step="0.01" min="0" style="width:100px" placeholder="ship $" value="<?= $fv('ship_cost') ?>">
+        <div class="inv-row">
+            <input class="inv-name" name="card_name" placeholder="2018 Prizm Luka Dončić Rookie #280 Silver" value="<?= $fv('card_name') ?>" required>
+            <input class="inv-money" name="card_cost" type="number" step="0.01" min="0" placeholder="card $" value="<?= $fv('card_cost') ?>">
+            <input class="inv-money" name="ship_cost" type="number" step="0.01" min="0" placeholder="ship $" value="<?= $fv('ship_cost') ?>">
             <select name="status">
                 <?php foreach (Inventory::STATUSES as $k => $label): if ($k === 'SOLD' && !$editing) continue; ?>
                     <option value="<?= e($k) ?>"<?= ($editing['status'] ?? 'GRADED') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
@@ -153,9 +194,9 @@ layout_header('My Collection', $INV_AREA);
             <?php if ($editing): ?><a class="btn" href="<?= e($INV_SELF) ?>">Cancel</a><?php endif; ?>
         </div>
 
-        <details style="margin-top:12px"<?= $editing ? ' open' : '' ?>>
-            <summary style="cursor:pointer;color:var(--muted)">More details (all optional)</summary>
-            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px;margin-top:12px">
+        <details class="inv-more"<?= $editing ? ' open' : '' ?>>
+            <summary>More details — all optional</summary>
+            <div class="inv-grid">
                 <div><label>Sport</label><select name="sport"><option value="">—</option>
                     <?php foreach ($SPORTS as $k => $m): ?><option value="<?= e($k) ?>"<?= ($editing['sport'] ?? '') === $k ? ' selected' : '' ?>><?= e($m['emoji'] . ' ' . $m['label']) ?></option><?php endforeach; ?>
                 </select></div>
@@ -174,14 +215,14 @@ layout_header('My Collection', $INV_AREA);
                 <div><label>Purchase source</label><input name="purchase_source" value="<?= $fv('purchase_source') ?>" placeholder="eBay / card show"></div>
                 <div><label>Purchase date</label><input name="purchased_at" type="date" value="<?= $fv('purchased_at', date('Y-m-d')) ?>"></div>
                 <div><label>Storage location</label><input name="location" value="<?= $fv('location') ?>" placeholder="Box 3, row 2"></div>
-                <div style="grid-column:1/-1"><label>Photo URL</label><input name="image_url" value="<?= $fv('image_url') ?>" placeholder="https://…"></div>
-                <div style="grid-column:1/-1"><label>Notes</label><input name="notes" value="<?= $fv('notes') ?>" placeholder="corner ding top-left"></div>
+                <div class="inv-span"><label>Photo URL</label><input name="image_url" value="<?= $fv('image_url') ?>" placeholder="https://…"></div>
+                <div class="inv-span"><label>Notes</label><input name="notes" value="<?= $fv('notes') ?>" placeholder="corner ding top-left"></div>
             </div>
         </details>
     </form>
-</div>
+</section>
 
-<form method="get" action="<?= e($INV_SELF) ?>" class="searchbar" style="margin-bottom:12px">
+<form method="get" action="<?= e($INV_SELF) ?>" class="searchbar inv-filter">
     <select name="status" onchange="this.form.submit()">
         <option value="all">All statuses</option>
         <?php foreach (Inventory::STATUSES as $k => $label): ?>
@@ -195,93 +236,110 @@ $activeRows = array_values(array_filter($rows, fn ($r) => $r['status'] !== 'SOLD
 $soldRows   = array_values(array_filter($rows, fn ($r) => $r['status'] === 'SOLD'));
 ?>
 <?php if (!$rows): ?>
-    <div class="empty" style="padding:30px">No cards yet — add your first one above. Everything except the name is optional.</div>
+    <div class="empty inv-empty">
+        <strong>No cards yet.</strong>
+        <span>Add your first one above — paste the card name and you are done. Costs, grade and
+              photos can follow whenever you have them.</span>
+    </div>
 <?php endif; ?>
 
 <?php if ($activeRows): ?>
-<div class="card" style="margin-bottom:16px">
-    <h2 style="margin-top:0">📦 My cards (<?= count($activeRows) ?>)</h2>
-    <div style="overflow-x:auto"><table>
-        <tr><th style="min-width:220px">Card</th><th>Grade</th><th>All-in cost</th><th>Est. value</th><th>Paper P&amp;L</th><th>Status</th><th style="min-width:330px">Actions</th></tr>
+<section class="card inv-table-card">
+    <h2>📦 My cards (<?= count($activeRows) ?>)</h2>
+    <div class="inv-scroll"><table class="inv-table">
+        <tr><th class="inv-col-card">Card</th><th>Grade</th><th>All-in cost</th><th>Est. value</th><th>Paper P&amp;L</th><th>Status</th><th>Actions</th></tr>
         <?php foreach ($activeRows as $r):
             $allIn  = Inventory::allIn($r);
             $unreal = $r['live_value'] !== null ? (float)$r['live_value'] - $allIn : null; ?>
         <tr>
             <td><strong><?= e((string)$r['card_name']) ?></strong>
-                <?php if ($r['location']): ?><br><small style="color:var(--muted)">📍 <?= e((string)$r['location']) ?></small><?php endif; ?></td>
-            <td style="white-space:nowrap"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
-            <td style="white-space:nowrap">$<?= number_format($allIn, 2) ?><br><small style="color:var(--muted)">$<?= number_format((float)$r['card_cost'], 2) ?> + $<?= number_format((float)$r['ship_cost'], 2) ?> ship</small></td>
-            <td style="white-space:nowrap"><?php if ($r['live_value'] !== null): ?>
-                    <strong>$<?= number_format((float)$r['live_value'], 2) ?></strong> <small style="color:var(--muted)">(<?= (int)$r['live_comp_count'] ?> sales)</small><br>
-                    <small><a href="<?= e(ebay_sold_link((string)$r['card_name'])) ?>" target="_blank" rel="noopener">sold prices ›</a></small>
-                <?php else: ?><span style="color:var(--muted)">not enough sales yet</span><?php endif; ?></td>
-            <td style="white-space:nowrap"><?= $unreal !== null
-                ? '<strong style="color:' . ($unreal >= 0 ? '#1d7d46' : '#e05555') . '">$' . number_format($unreal, 2) . '</strong>'
-                : '—' ?></td>
-            <td style="white-space:nowrap"><?= e(Inventory::STATUSES[$r['status']] ?? $r['status']) ?><?= $r['status'] === 'LISTED' && $r['list_price'] !== null ? '<br><small style="color:var(--muted)">@ $' . number_format((float)$r['list_price'], 2) . '</small>' : '' ?></td>
-            <td>
-                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:6px">
+                <?php if ($r['location']): ?><br><small class="dim">📍 <?= e((string)$r['location']) ?></small><?php endif; ?></td>
+            <td class="nw"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
+            <td><span class="nw">$<?= number_format($allIn, 2) ?></span>
+                <br><small class="dim"><span class="nw">$<?= number_format((float)$r['card_cost'], 2) ?></span>
+                + <span class="nw">$<?= number_format((float)$r['ship_cost'], 2) ?> ship</span></small></td>
+            <td><?php if ($r['live_value'] !== null): ?>
+                    <strong class="nw">$<?= number_format((float)$r['live_value'], 2) ?></strong>
+                    <small class="dim nw">(<?= (int)$r['live_comp_count'] ?> sales)</small><br>
+                    <small><a class="nw" href="<?= e(ebay_sold_link((string)$r['card_name'])) ?>" target="_blank" rel="noopener">sold prices ›</a></small>
+                <?php else: ?><span class="dim">not enough sales yet</span><?php endif; ?></td>
+            <td class="nw"><?php if ($unreal !== null): [$uc, $ut] = $pnl($unreal); ?>
+                    <strong class="inv-pnl <?= e($uc) ?>"><?= e($ut) ?></strong>
+                <?php else: ?><span class="dim">—</span><?php endif; ?></td>
+            <td class="nw"><?= e(Inventory::STATUSES[$r['status']] ?? $r['status']) ?><?= $r['status'] === 'LISTED' && $r['list_price'] !== null ? '<br><small class="dim">@ $' . number_format((float)$r['list_price'], 2) . '</small>' : '' ?></td>
+            <td class="inv-actions">
+                <div class="inv-act-row">
                     <?php if ($r['status'] === 'RAW'): ?>
                         <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="to_grader"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit">Sent to grader</button></form>
                     <?php elseif ($r['status'] === 'AT_GRADER'): ?>
-                        <form method="post" class="inline" style="display:flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="graded"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
-                            <select name="grade" style="width:70px"><option value="">grade</option><?php foreach ($GRADE_NUMS as $g): ?><option value="<?= e($g) ?>"><?= e($g) ?></option><?php endforeach; ?></select>
+                        <form method="post" class="inline inv-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="graded"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
+                            <select name="grade" class="inv-w-grade"><option value="">grade</option><?php foreach ($GRADE_NUMS as $g): ?><option value="<?= e($g) ?>"><?= e($g) ?></option><?php endforeach; ?></select>
                             <button class="btn btn-sm" type="submit">Came back</button></form>
                     <?php endif; ?>
-                    <?php if (in_array($r['status'], ['RAW', 'GRADED'], true)): ?>
-                        <form method="post" class="inline" style="display:flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="listed"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
-                            <input name="list_price" type="number" step="0.01" min="0" placeholder="list $" style="width:80px">
-                            <button class="btn btn-sm" type="submit">Listed</button></form>
-                    <?php endif; ?>
                     <a class="btn btn-sm" href="<?= e($INV_SELF) ?>?edit=<?= (int)$r['id'] ?>">Edit</a>
-                    <form method="post" class="inline" onsubmit="return confirm('Remove this card?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit">✕</button></form>
+                    <form method="post" class="inline" onsubmit="return confirm('Remove this card?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit" title="Remove this card">✕</button></form>
                 </div>
-                <form method="post" style="display:flex;gap:4px;flex-wrap:wrap;align-items:center;margin:0"><?= csrf_field() ?>
-                    <input type="hidden" name="action" value="sold"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
-                    <input name="sold_price" type="number" step="0.01" min="0.01" placeholder="sold $" style="width:82px">
-                    <input name="sold_fees" type="number" step="0.01" min="0" placeholder="fees $" style="width:72px">
-                    <input name="sold_ship" type="number" step="0.01" min="0" placeholder="ship $" style="width:72px">
-                    <input name="sold_at" type="date" title="Sold date (blank = today)" style="width:135px">
-                    <button class="btn btn-sm btn-primary" type="submit">Mark sold</button>
-                </form>
+
+                <?php if (in_array($r['status'], ['RAW', 'GRADED'], true)): ?>
+                <details class="inv-drop">
+                    <summary>Mark listed</summary>
+                    <form method="post" class="inv-drop-form"><?= csrf_field() ?><input type="hidden" name="action" value="listed"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
+                        <input name="list_price" type="number" step="0.01" min="0" placeholder="list $" class="inv-w-money">
+                        <button class="btn btn-sm" type="submit">Listed</button>
+                    </form>
+                </details>
+                <?php endif; ?>
+
+                <details class="inv-drop">
+                    <summary>Mark sold</summary>
+                    <form method="post" class="inv-drop-form"><?= csrf_field() ?>
+                        <input type="hidden" name="action" value="sold"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
+                        <input name="sold_price" type="number" step="0.01" min="0.01" placeholder="sold $" class="inv-w-money" required>
+                        <input name="sold_fees" type="number" step="0.01" min="0" placeholder="fees $" class="inv-w-money">
+                        <input name="sold_ship" type="number" step="0.01" min="0" placeholder="ship $" class="inv-w-money">
+                        <input name="sold_at" type="date" title="Sold date (blank = today)" class="inv-w-date">
+                        <button class="btn btn-sm btn-primary" type="submit">Save sale</button>
+                    </form>
+                </details>
             </td>
         </tr>
         <?php endforeach; ?>
     </table></div>
-</div>
+</section>
 <?php endif; ?>
 
 <?php if ($soldRows):
     $soldProfit = 0.0;
     foreach ($soldRows as $r) { $soldProfit += Inventory::realized($r) ?? 0.0; } ?>
-<div class="card" style="margin-bottom:16px">
-    <h2 style="margin-top:0">✅ Sold (<?= count($soldRows) ?>)
-        <small style="color:var(--muted);font-weight:400">— total profit:
-        <strong style="color:<?= $soldProfit >= 0 ? '#1d7d46' : '#e05555' ?>">$<?= number_format($soldProfit, 2) ?></strong></small></h2>
-    <div style="overflow-x:auto"><table>
-        <tr><th style="min-width:220px">Card</th><th>Grade</th><th>All-in cost</th><th>Sold $</th><th>Fees + ship</th><th>Sold date</th><th>Profit $</th><th></th></tr>
+<?php [$spCls, $spTxt] = $pnl($soldProfit); ?>
+<section class="card inv-table-card">
+    <h2>✅ Sold (<?= count($soldRows) ?>)
+        <small class="inv-h2-sub">— total profit:
+        <strong class="inv-pnl <?= e($spCls) ?>"><?= e($spTxt) ?></strong></small></h2>
+    <div class="inv-scroll"><table class="inv-table">
+        <tr><th class="inv-col-card">Card</th><th>Grade</th><th>All-in cost</th><th>Sold $</th><th>Fees + ship</th><th>Sold date</th><th>Profit $</th><th></th></tr>
         <?php foreach ($soldRows as $r):
             $allIn    = Inventory::allIn($r);
             $realized = Inventory::realized($r);
             $deduct   = (float)($r['sold_fees'] ?? 0) + (float)($r['sold_ship'] ?? 0); ?>
         <tr>
             <td><strong><?= e((string)$r['card_name']) ?></strong></td>
-            <td style="white-space:nowrap"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
-            <td style="white-space:nowrap">$<?= number_format($allIn, 2) ?></td>
-            <td style="white-space:nowrap"><strong><?= $r['sold_price'] !== null ? '$' . number_format((float)$r['sold_price'], 2) : '—' ?></strong></td>
-            <td style="white-space:nowrap"><?= $deduct > 0 ? '-$' . number_format($deduct, 2) : '$0.00' ?></td>
-            <td style="white-space:nowrap"><?= $r['sold_at'] !== null ? e(date('M j, Y', strtotime((string)$r['sold_at']))) : '—' ?></td>
-            <td style="white-space:nowrap"><?= $realized !== null
-                ? '<strong style="color:' . ($realized >= 0 ? '#1d7d46' : '#e05555') . ';font-size:1.05rem">$' . number_format($realized, 2) . '</strong>'
-                : '—' ?></td>
-            <td><div style="display:flex;gap:6px">
+            <td class="nw"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
+            <td class="nw">$<?= number_format($allIn, 2) ?></td>
+            <td class="nw"><strong><?= $r['sold_price'] !== null ? '$' . number_format((float)$r['sold_price'], 2) : '—' ?></strong></td>
+            <td class="nw"><?= $deduct > 0 ? '−$' . number_format($deduct, 2) : '$0.00' ?></td>
+            <td class="nw"><?= $r['sold_at'] !== null ? e(date('M j, Y', strtotime((string)$r['sold_at']))) : '—' ?></td>
+            <td class="nw"><?php if ($realized !== null): [$rc, $rt] = $pnl($realized); ?>
+                    <strong class="inv-pnl inv-pnl-lg <?= e($rc) ?>"><?= e($rt) ?></strong>
+                <?php else: ?><span class="dim">—</span><?php endif; ?></td>
+            <td><div class="inv-act-row">
                 <a class="btn btn-sm" href="<?= e($INV_SELF) ?>?edit=<?= (int)$r['id'] ?>">Edit</a>
                 <form method="post" class="inline" onsubmit="return confirm('Remove this card?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit">✕</button></form>
             </div></td>
         </tr>
         <?php endforeach; ?>
     </table></div>
-</div>
+</section>
 <?php endif; ?>
 <?php
 layout_footer();
```

---

# Part 7 — Data-quality fixes

Both are real bugs, both apply to your fork unchanged.

## 7.1 Ended auctions stayed on the boards

Boards filtered on `is_deal` alone with no end-time condition, so a closed
auction stayed on them for ever, carrying a live "Bid on eBay" button. The
sort made it worse: boards order by biggest discount, and a dead listing
priced at a cent scores ~100% off, so expired junk sorted to the **top**.

`sql_still_live()` is in the `src/helpers.php` diff in Part 2. Apply it to
all four places that surface deals.

> **`UTC_TIMESTAMP()`, not `NOW()`.** `end_time` is written in UTC by
> `EbayClient::toMysqlDate()`, while `NOW()` follows the MySQL server's own
> timezone. On a US-East server `NOW()` would hide live auctions for five
> hours and show ended ones. SQLite cannot catch this in tests, so assert on
> the generated SQL string directly.

A NULL `end_time` keeps the listing: eBay not giving an end time is not
evidence the listing is dead.

## 7.2 Unbid auctions ranked as the best deals

eBay auctions routinely open at a cent. Until somebody bids, that figure is
the seller's starting ask and says nothing about the card — but against a
real sold-comp median it always reads as ~100% off, so the emptiest listings
swept the top of the board.

A deal now needs a *believable* discount as well as clearing its search
threshold. The measured discount is still **stored** — it is what you
observed and the admin may want it; it just no longer makes the listing a
deal.

**Worth re-tuning for gaming cards.** Sealed product, bulk lots and graded
singles price very differently from sports singles, so 90% may be the wrong
line for your categories. It is a setting (`deal_max_discount_pct`), so you
can move it without a deploy.

**Edit `src/DealFinder.php`**

```diff
@@ -11,6 +11,32 @@ use PDO;
  */
 final class DealFinder
 {
+    /**
+     * The deepest discount that can be a real bargain rather than an unbid
+     * auction.
+     *
+     * eBay auctions routinely open at a cent, and until somebody bids, that
+     * figure is the seller's starting ask -- it carries no information about
+     * what the card is worth. Measured against a genuine sold-comp median it
+     * always reads as ~100% off, so those listings swept the top of a board
+     * sorted by biggest discount: the emptiest listings ranked as the best
+     * finds.
+     *
+     * A graded card does not change hands at 90% below its own sold median. A
+     * listing claiming to is telling us about its bidding, not its value.
+     *
+     * Tune with the deal_max_discount_pct setting.
+     */
+    public const MAX_CREDIBLE_DISCOUNT = 90.0;
+
+    /** The configured ceiling, or the default when it is unset or nonsense. */
+    private function maxDiscount(): float
+    {
+        $v = (float) \setting('deal_max_discount_pct', (string) self::MAX_CREDIBLE_DISCOUNT);
+        // Out-of-range values fall back rather than rejecting the whole board.
+        return ($v > 0.0 && $v <= 100.0) ? $v : self::MAX_CREDIBLE_DISCOUNT;
+    }
+
     public function __construct(
         private PDO $pdo,
         private EbayClient $ebay,
@@ -66,7 +92,15 @@ final class DealFinder
                 : $activeBaseline;
 
             $discount = $baseline > 0 ? round((($baseline - $l['price']) / $baseline) * 100, 2) : 0.0;
-            $isDeal   = $discount >= $threshold && ($maxPrice === null || $l['price'] <= $maxPrice);
+
+            // The discount still gets stored -- it is what we measured, and the
+            // admin should be able to see it. It just does not make the listing
+            // a deal, because past the ceiling the number is describing an
+            // opening bid rather than a bargain.
+            $credible = $discount <= $this->maxDiscount();
+            $isDeal   = $discount >= $threshold
+                && $credible
+                && ($maxPrice === null || $l['price'] <= $maxPrice);
 
             $wasDealBefore = $this->existingDealFlag((int)$search['id'], $l['ebay_item_id']);
             $this->upsertListing((int)$search['id'], $l, $baseline, $discount, $isDeal);
```

**Edit `superadmin/searches.php`**

```diff
@@ -35,9 +35,12 @@ if ($_SERVER['REQUEST_METHOD'] === 'POST') {
     redirect('/superadmin/searches.php');
 }
 
+// Live deals only: a search whose finds have all ended has 0 right now, and
+// saying otherwise makes a dead search look like it is still working.
+$live = sql_still_live('l');
 $rows = $pdo->query(
-    'SELECT s.*, (SELECT COUNT(*) FROM listings l WHERE l.search_id=s.id AND l.is_deal=1) AS deal_count
-     FROM searches s ORDER BY s.created_at DESC'
+    "SELECT s.*, (SELECT COUNT(*) FROM listings l WHERE l.search_id=s.id AND l.is_deal=1 AND {$live}) AS deal_count
+     FROM searches s ORDER BY s.created_at DESC"
 )->fetchAll();
 
 layout_header('AI App', 'admin');
```

**Edit `superadmin/index.php`**

The admin stat said *Active deals* while counting ended ones.

```diff
@@ -31,7 +31,8 @@ $one = fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();
 $stats = [
     'Members'        => $one("SELECT COUNT(*) FROM users WHERE role='member'"),
     'Paid members'   => $one("SELECT COUNT(*) FROM users WHERE sub_status IN ('trialing','active')"),
-    'Active deals'   => $one("SELECT COUNT(*) FROM listings WHERE is_deal=1"),
+    // It says Active, so it must not count auctions that have ended.
+    'Active deals'   => $one("SELECT COUNT(*) FROM listings WHERE is_deal=1 AND " . sql_still_live('listings')),
     'Lessons'        => $one("SELECT COUNT(*) FROM content_lessons WHERE is_published=1"),
     'Referrals'      => $one("SELECT COUNT(*) FROM referrals"),
     'Searches'       => $one("SELECT COUNT(*) FROM searches WHERE active=1"),
```

---

# Part 4b — Stylesheet

Append to `assets/style.css`. Covers the dashboard mail bar, the Pro lock
screen, and the rebuilt collection tables. Uses your existing custom
properties (`--panel`, `--border`, `--muted`, `--accent`, `--green`,
`--red`), so it picks up your theme with no changes.

**Edit `assets/style.css`**

```diff
@@ -389,3 +389,153 @@ hr { border: none; border-top: 1px solid var(--border); }
     position: absolute !important; left: -9999px !important; top: auto !important;
     width: 1px !important; height: 1px !important; overflow: hidden !important;
 }
+
+/* Manual "Send to Kit" on the admin alert history */
+.ah-kit{display:flex;align-items:center;gap:12px;flex-wrap:wrap;
+  padding:12px 16px;border-top:1px solid var(--line,#23304a)}
+.ah-kit button[disabled]{opacity:.5;cursor:not-allowed}
+.ah-kit-note{font-size:12px;color:var(--muted,#8b9ab3)}
+
+/* Member email preferences / unsubscribe */
+.mail-off { border-left: 3px solid #d9822b; padding-left: 12px; }
+.mail-unsub { margin-top: 10px; }
+.mail-unsub > summary { cursor: pointer; color: #b3261e; font-weight: 600; }
+.mail-unsub-body { margin-top: 10px; padding-left: 12px; border-left: 2px solid rgba(255,255,255,.14); }
+.mail-unsub-body p { margin: 0 0 8px; }
+
+/* Kit tag lookup in Settings */
+.kit-tags { margin-top: 18px; padding: 14px 16px; border: 1px solid rgba(255,255,255,.14); border-radius: 10px; }
+.kit-tags-table { width: auto; min-width: 320px; margin-top: 10px; }
+.kit-tags-table code { font-size: 14px; }
+.kit-tags-table tr.is-current { font-weight: 600; }
+
+/* Email status bar on the member dashboard */
+.mail-bar { display:flex; align-items:center; gap:14px; flex-wrap:wrap; margin-bottom:18px; padding:14px 18px; }
+.mail-bar-text { flex:1 1 260px; display:flex; flex-direction:column; gap:2px; }
+.mail-bar-text .sub { font-size:13px; }
+
+/* ---- My Collection ---------------------------------------------------- */
+
+/* Hairline dividers come from the 1px grid gap over a border-coloured
+   background, so the row reads as one instrument panel rather than five
+   floating boxes. */
+.inv-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
+    gap: 1px; background: var(--border); border: 1px solid var(--border);
+    border-radius: 12px; overflow: hidden; margin-bottom: 10px; }
+.inv-stat { background: var(--panel); padding: 16px 18px; }
+.inv-stat-label { display: block; font-size: 12px; font-weight: 600; letter-spacing: .03em;
+    text-transform: uppercase; color: var(--muted); margin-bottom: 7px; }
+/* Tabular figures so the columns line up as values change. */
+.inv-stat-value { display: block; font-size: 1.45rem; font-weight: 700; line-height: 1.1;
+    font-variant-numeric: tabular-nums; }
+.inv-stat-value.pos { color: var(--green); }
+.inv-stat-value.neg { color: var(--red); }
+.inv-stat-value.none { color: var(--muted); }
+.inv-stat-sub { display: block; margin-top: 5px; font-size: 11.5px; color: var(--muted); }
+
+.inv-note { margin: 0 0 18px; font-size: 12.5px; line-height: 1.5; color: var(--muted); }
+
+.inv-add { margin-bottom: 18px; }
+.inv-add-head { display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
+.inv-add-head h2 { margin: 0; font-size: 1.15rem; }
+.inv-add-hint { font-size: 12.5px; color: var(--muted); }
+.inv-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
+.inv-row .inv-name { flex: 1 1 320px; min-width: 0; }
+.inv-row .inv-money { flex: 0 0 104px; width: 104px; }
+
+.inv-more { margin-top: 14px; border-top: 1px solid var(--border); padding-top: 12px; }
+.inv-more > summary { cursor: pointer; color: var(--muted); font-size: 13px; list-style: none; }
+.inv-more > summary::-webkit-details-marker { display: none; }
+.inv-more > summary::before { content: '▸ '; }
+.inv-more[open] > summary::before { content: '▾ '; }
+.inv-more > summary:hover { color: var(--text); }
+.inv-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
+    gap: 12px 14px; margin-top: 14px; }
+.inv-grid label { display: block; font-size: 12px; color: var(--muted); margin-bottom: 4px; }
+
+.inv-filter { margin-bottom: 14px; }
+
+.inv-empty { display: flex; flex-direction: column; gap: 8px; padding: 44px 24px; }
+.inv-empty strong { font-size: 1.05rem; color: var(--text); }
+.inv-empty span { max-width: 46ch; margin: 0 auto; line-height: 1.5; }
+
+/* ---- Pro-only lock screen ---------------------------------------------
+   Centred headline and CTA, but the argument itself is left-aligned:
+   centred prose stops being readable past a couple of lines. */
+.locked { max-width: 700px; margin: 8px auto 0; padding: 34px; text-align: left;
+    background: var(--panel); border: 1px solid var(--border); border-radius: 14px; }
+.locked-badge { display: block; width: fit-content; margin: 0 auto; padding: 5px 12px;
+    border-radius: 999px; background: rgba(255,176,0,.12); border: 1px solid var(--accent);
+    color: var(--accent); font-size: 12px; font-weight: 700; letter-spacing: .03em; }
+.locked h2 { margin: 18px 0 14px; font-size: 1.5rem; line-height: 1.25; text-align: center; }
+.locked-lead { margin: 0 0 24px; color: var(--muted); line-height: 1.65; }
+.locked-lead em { color: var(--text); font-style: italic; }
+
+/* The worked example. Numbers are the argument, so they get a real table
+   with tabular figures and aligned decimal columns. */
+.locked-demo { margin: 0 0 28px; padding: 18px 20px; background: var(--panel-2);
+    border: 1px solid var(--border); border-radius: 12px; }
+.locked-demo figcaption { font-size: 11.5px; font-weight: 700; letter-spacing: .05em;
+    text-transform: uppercase; color: var(--muted); margin-bottom: 12px; }
+.locked-math { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
+.locked-math td { padding: 5px 0; font-size: 14px; }
+.locked-math td:last-child { text-align: right; white-space: nowrap; }
+.locked-math td small { color: var(--muted); }
+.lm-head { padding: 14px 0 4px; font-size: 11.5px; font-weight: 700; letter-spacing: .04em;
+    text-transform: uppercase; color: var(--muted); text-align: left; }
+.locked-math tr:first-child .lm-head { padding-top: 0; }
+.lm-total td { border-top: 1px solid var(--border); padding-top: 8px; font-weight: 700; }
+.locked-verdict { margin: 18px 0 0; padding-top: 16px; border-top: 1px solid var(--border);
+    text-align: center; font-size: 1.1rem; }
+.locked-verdict .pos { color: var(--green); }
+.locked-verdict .neg { color: var(--red); }
+.locked-demo-note { margin: 8px 0 0; text-align: center; font-size: 12.5px; color: var(--muted); }
+
+.locked-h3 { margin: 0 0 14px; font-size: 1.05rem; }
+.locked-list { list-style: none; margin: 0 0 24px; padding: 0;
+    display: grid; gap: 1px; background: var(--border);
+    border: 1px solid var(--border); border-radius: 10px; overflow: hidden; }
+.locked-list li { background: var(--panel-2); padding: 14px 16px; }
+.locked-list strong { display: block; font-size: 14px; }
+.locked-list span { display: block; margin-top: 4px; font-size: 13px; line-height: 1.55; color: var(--muted); }
+
+.locked-close { margin: 0 0 20px; padding: 14px 16px; border-left: 3px solid var(--accent);
+    background: rgba(255,176,0,.06); font-size: 14.5px; line-height: 1.6; }
+.locked-close em { color: var(--accent); font-style: normal; font-weight: 600; }
+.locked .btn-lg { display: block; width: fit-content; margin: 0 auto; }
+.locked-foot { margin: 16px 0 0; font-size: 12.5px; line-height: 1.55; color: var(--muted);
+    text-align: center; }
+
+/* Collection table. The action forms sit behind disclosures: open by default
+   they made every row ~330px of inputs wide, which pushed the table off the
+   right edge and clipped the last button. */
+.inv-table-card { margin-bottom: 18px; }
+.inv-table-card h2 { margin: 0 0 14px; font-size: 1.15rem; }
+.inv-scroll { overflow-x: auto; }
+.inv-table .nw { white-space: nowrap; }
+.inv-table .dim { color: var(--muted); }
+.inv-pnl { font-variant-numeric: tabular-nums; }
+.inv-pnl.pos { color: var(--green); }
+.inv-pnl.neg { color: var(--red); }
+
+.inv-actions { min-width: 210px; }
+.inv-act-row { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
+.inv-inline-form { display: flex; gap: 4px; }
+.inv-drop { margin-top: 6px; }
+.inv-drop > summary { cursor: pointer; color: var(--muted); font-size: 12px; list-style: none; }
+.inv-drop > summary::-webkit-details-marker { display: none; }
+.inv-drop > summary::before { content: '▸ '; }
+.inv-drop[open] > summary::before { content: '▾ '; }
+.inv-drop > summary:hover { color: var(--text); }
+.inv-drop-form { display: flex; gap: 4px; flex-wrap: wrap; align-items: center; margin: 6px 0 0; }
+.inv-w-money { width: 80px; }
+.inv-w-date  { width: 140px; }
+.inv-w-grade { width: 74px; }
+.inv-table th { white-space: nowrap; }
+.inv-col-card { min-width: 180px; }
+.inv-h2-sub { color: var(--muted); font-weight: 400; }
+.inv-pnl-lg { font-size: 1.05rem; }
+/* Wide enough for "Sent to grader" alongside Edit and the remove button,
+   which otherwise wrapped and pushed Edit under the scroll edge. */
+.inv-actions { min-width: 248px; }
+.inv-grid .inv-span { grid-column: 1 / -1; }
```
