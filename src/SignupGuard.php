<?php
declare(strict_types=1);

namespace SportCard101;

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
