<?php
declare(strict_types=1);

namespace SportCard101;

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
