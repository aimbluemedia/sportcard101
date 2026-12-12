<?php
declare(strict_types=1);

namespace SportCard101;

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

        $base = rtrim((string) \setting('site_url', 'https://sportcard101.com'), '/');
        $link = $base . '/verify.php?token=' . $raw;

        $text = "Hi {$username},\n\n"
              . "Confirm this email address to finish setting up your SportCard101 account:\n\n"
              . $link . "\n\n"
              . 'The link works for ' . self::TTL_HOURS . " hours.\n\n"
              . "If you didn't sign up, ignore this message — the account stays locked without it.\n";

        $html = '<p>Hi ' . \e($username) . ',</p>'
              . '<p>Confirm this email address to finish setting up your SportCard101 account.</p>'
              . '<p><a href="' . \e($link) . '" style="display:inline-block;background:#1d6dc9;color:#fff;'
              . 'padding:12px 22px;border-radius:999px;font-weight:700;text-decoration:none">Confirm my email</a></p>'
              . '<p style="color:#64778f;font-size:13px">Or paste this into your browser:<br>'
              . '<a href="' . \e($link) . '">' . \e($link) . '</a></p>'
              . '<p style="color:#64778f;font-size:13px">The link works for ' . self::TTL_HOURS . ' hours. '
              . "If you didn't sign up, ignore this message — the account stays locked without it.</p>";

        return Mailer::send($email, 'Confirm your email · SportCard101', $text, $html);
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
