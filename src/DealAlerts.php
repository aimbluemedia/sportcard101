<?php
declare(strict_types=1);

namespace SportCard101;

use PDO;

/**
 * Multi-trigger deal alerts. Loads the active rows from alert_triggers, checks
 * each active PSA auction against every trigger, and emails the ones that match
 * at least one — noting which trigger(s) fired. De-duplicates via
 * listings.notified so each auction only alerts once.
 */
final class DealAlerts
{
    /**
     * Evaluate active auctions against all active triggers and email matches.
     * Returns the matched rows (with matched trigger labels + comp context).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function run(PDO $pdo): array
    {
        if ((string) \setting('notify_enabled', '0') !== '1') {
            return [];
        }
        $to = trim((string) \setting('notify_email', ''));
        if ($to === '') {
            return [];
        }

        $matches = self::evaluate($pdo, false)['matches'];
        if (!$matches) {
            return [];
        }

        // Only mark auctions as notified when the email ACTUALLY sent —
        // otherwise leave them unmarked so the next scan retries, and record
        // the error where the Alerts page can show it.
        if (!self::email($to, $matches)) {
            \set_setting('alerts_last_error', date('M j, g:ia') . ' — ' . (Mailer::$lastError ?: 'unknown send error'));
            return [];
        }
        \set_setting('alerts_last_error', '');
        \set_setting('alerts_last_sent', date('Y-m-d H:i:s'));

        // Keep a copy for the members-area history. Only sent mail is recorded,
        // so the page can never show an alert nobody received.
        self::record($pdo, $matches);

        // Push the same picks to Kit as a broadcast. Deliberately last and
        // deliberately swallowed: the alert email has already gone out, so a
        // Kit outage must not stop these auctions being marked notified —
        // that would re-send the same email every 30 minutes.
        self::toKit($matches);

        $mark = $pdo->prepare('UPDATE listings SET notified = 1 WHERE id = ?');
        foreach ($matches as $m) {
            $mark->execute([(int)$m['id']]);
        }

        return $matches;
    }

    /**
     * Read-only evaluation used by run() and the dry-run preview. Returns
     * ['triggers'=>int active, 'candidates'=>int auctions checked, 'matches'=>[]].
     * When $includeNotified is true, auctions already alerted are still checked
     * (so a preview shows what would match regardless of de-dupe).
     */
    public static function evaluate(PDO $pdo, bool $includeNotified = false): array
    {
        $out = ['triggers' => 0, 'candidates' => 0, 'matches' => []];

        try {
            $triggers = $pdo->query('SELECT * FROM alert_triggers WHERE active = 1')->fetchAll();
        } catch (\Throwable $e) {
            return $out; // table not migrated yet
        }
        $out['triggers'] = count($triggers);
        if (!$triggers) {
            return $out;
        }

        $notCond = $includeNotified ? '' : ' AND l.notified = 0';
        $rows = $pdo->query(
            "SELECT l.id, l.ebay_item_id, l.title, l.ai_card, l.price, l.currency,
                    l.bid_count, l.end_time, l.item_url, l.notified,
                    s.keywords AS sport, s.grade AS grade
             FROM listings l
             JOIN searches s ON s.id = l.search_id
             WHERE l.buying_option = 'AUCTION'
               AND l.end_time IS NOT NULL
               AND l.end_time > UTC_TIMESTAMP()
               AND s.grade LIKE 'PSA %'" . $notCond
        )->fetchAll();
        $out['candidates'] = count($rows);
        if (!$rows) {
            return $out;
        }

        $cards = array_map(fn ($r) => [
            'sport' => $r['sport'],
            'grade' => $r['grade'],
            'key'   => Comps::cardKey((string)$r['title']),
        ], $rows);
        $stats = Comps::statsForCards($pdo, $cards);

        $matches = [];
        foreach ($rows as $r) {
            $key   = Comps::cardKey((string)$r['title']);
            $comp  = $stats[$r['sport'] . '|' . $r['grade'] . '|' . $key] ?? null;
            $price = (float) $r['price'];
            $under = ($comp && $comp['median'] > 0)
                ? round((($comp['median'] - $price) / $comp['median']) * 100, 1)
                : null;
            $hoursLeft = \hours_until((string)$r['end_time']) ?? 0.0;
            $titleLc   = strtolower((string)$r['title']);
            $isSigned  = (bool) preg_match('/\b(auto|autograph|signed|signature)/i', $titleLc);
            $isRookie  = (bool) preg_match('/\b(rookie|rc)\b/i', $titleLc . ' ' . strtolower((string)($r['ai_card'] ?? '')));
            $isHof     = \is_hof_title($titleLc . ' ' . strtolower((string)($r['ai_card'] ?? '')), $r['sport'] ?? null);

            $fired = [];
            foreach ($triggers as $t) {
                if (self::matches($t, $r, $price, $under, $hoursLeft, $titleLc, $isSigned, $isRookie, $isHof)) {
                    $fired[] = $t['label'];
                }
            }
            if ($fired) {
                $r['comp']       = $comp;
                $r['under_pct']  = $under;
                $r['hours_left'] = $hoursLeft;
                $r['triggers']   = $fired;
                $r['notified']   = (int)($r['notified'] ?? 0);
                $matches[] = $r;
            }
        }

        usort($matches, function ($a, $b) {
            $ua = $a['under_pct'] ?? -999;
            $ub = $b['under_pct'] ?? -999;
            return ($ub <=> $ua) ?: ($a['price'] <=> $b['price']);
        });

        $out['matches'] = $matches;
        return $out;
    }

    /** Does one auction satisfy every condition set on one trigger? */
    private static function matches(array $t, array $r, float $price, ?float $under, float $hoursLeft, string $titleLc, bool $isSigned, bool $isRookie = false, bool $isHof = false): bool
    {
        // Sport.
        if (($t['sport'] ?? 'all') !== 'all' && $t['sport'] !== $r['sport']) {
            return false;
        }
        // Grade (trigger stores the number, e.g. "10"; auction grade is "PSA 10").
        if (($t['grade'] ?? 'any') !== 'any' && strcasecmp((string)$r['grade'], 'PSA ' . $t['grade']) !== 0) {
            return false;
        }
        // Card company / brand (matched against title incl. set-name variants).
        if (($t['brand'] ?? 'all') !== 'all' && !\brand_matches($titleLc, (string)$t['brand'])) {
            return false;
        }
        // Signed / autograph.
        if (!empty($t['signed']) && !$isSigned) {
            return false;
        }
        // Rookie card ("rookie" or "RC" in the title / AI-normalised name).
        if (!empty($t['rookie']) && !$isRookie) {
            return false;
        }
        // Hall of Famer (curated per-sport name list, or HOF in the title).
        if (!empty($t['hof']) && !$isHof) {
            return false;
        }
        // Keyword in title.
        $kw = trim((string)($t['keywords'] ?? ''));
        if ($kw !== '' && !str_contains($titleLc, strtolower($kw))) {
            return false;
        }
        // Max price.
        if ($t['max_price'] !== null && $t['max_price'] !== '' && $price > (float)$t['max_price']) {
            return false;
        }
        // Ending within N hours.
        if ($t['within_hours'] !== null && $t['within_hours'] !== '' && $hoursLeft > (float)$t['within_hours']) {
            return false;
        }
        // Comp conditions.
        $needComp = !empty($t['require_comp'])
            || ($t['min_under_comp'] !== null && $t['min_under_comp'] !== '');
        if ($needComp) {
            if ($under === null) {
                return false; // no comp to compare against
            }
            $minUnder = ($t['min_under_comp'] === null || $t['min_under_comp'] === '')
                ? 0.0 : (float)$t['min_under_comp'];
            // require_comp with 0% threshold means "priced below comp at all".
            if (!empty($t['require_comp']) && $minUnder <= 0) {
                if ($under <= 0) {
                    return false;
                }
            } elseif ($under < $minUnder) {
                return false;
            }
        }
        return true;
    }

    /** Send the deal digest (HTML with a plain-text fallback). */
    private static function email(string $to, array $matches): bool
    {
        $n = count($matches);
        $subject = "SportCard101: {$n} deal alert" . ($n === 1 ? '' : 's');
        return Mailer::send($to, $subject, self::emailText($matches), self::emailHtml($matches));
    }

    /** Normalise one match into the display fields both email formats use. */
    /** Days of alert history kept before a send prunes the old rows. */
    public const KEEP_DAYS = 90;

    /** Create the sent-alert table when missing (idempotent). */
    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS alert_emails (
                id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                sent_at     DATETIME NOT NULL,
                match_count INT UNSIGNED NOT NULL DEFAULT 0,
                payload     MEDIUMTEXT NOT NULL,
                PRIMARY KEY (id),
                KEY idx_sent (sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * Save what an alert email actually said, so the members area can show the
     * history. The rendered fields are stored, not listing ids: prices, bid
     * counts and time-left are a snapshot of the moment the mail went out, and
     * re-reading the listings later would silently rewrite history.
     */
    public static function record(PDO $pdo, array $matches): bool
    {
        if (!$matches) {
            return false;
        }
        try {
            self::ensureTable($pdo);
            $rows = array_map([self::class, 'displayFields'], $matches);
            $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                return false;
            }
            $pdo->prepare('INSERT INTO alert_emails (sent_at, match_count, payload) VALUES (?, ?, ?)')
                ->execute([date('Y-m-d H:i:s'), count($rows), $json]);
            $pdo->prepare('DELETE FROM alert_emails WHERE sent_at < (NOW() - INTERVAL ? DAY)')
                ->execute([self::KEEP_DAYS]);
            return true;
        } catch (\Throwable $e) {
            // History is a convenience. Never let it break the alert run.
            return false;
        }
    }

    /**
     * Sent alerts, newest first. Each row's payload is decoded into 'items'.
     * Pass a limit to cap how many emails come back.
     */
    public static function history(PDO $pdo, int $limit = 60): array
    {
        try {
            self::ensureTable($pdo);
            $limit = max(1, min($limit, 500));
            $rows = $pdo->query(
                "SELECT id, sent_at, match_count, payload FROM alert_emails
                 ORDER BY sent_at DESC, id DESC LIMIT {$limit}"
            )->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $items = json_decode((string) $r['payload'], true);
            $out[] = [
                'id'          => (int) $r['id'],
                'sent_at'     => (string) $r['sent_at'],
                'match_count' => (int) $r['match_count'],
                'items'       => is_array($items) ? $items : [],
            ];
        }
        return $out;
    }

    /**
     * One logged alert by id, in the same shape history() returns.
     * Used by the admin "Send to Kit" button.
     */
    public static function emailById(PDO $pdo, int $id): ?array
    {
        try {
            self::ensureTable($pdo);
            $st = $pdo->prepare('SELECT id, sent_at, match_count, payload FROM alert_emails WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$r) {
            return null;
        }
        $items = json_decode((string) $r['payload'], true);
        return [
            'id'          => (int) $r['id'],
            'sent_at'     => (string) $r['sent_at'],
            'match_count' => (int) $r['match_count'],
            'items'       => is_array($items) ? $items : [],
        ];
    }

    public static function displayFields(array $m): array
    {
        $hrs = (int) max(0, round((float)$m['hours_left']));
        $comp = null;
        if (!empty($m['comp']) && $m['under_pct'] !== null) {
            $comp = [
                'median' => '$' . number_format((float)$m['comp']['median'], 2),
                'count'  => (int) $m['comp']['count'],
                'under'  => (int) round((float)$m['under_pct']),
            ];
        }
        return [
            'card'  => (string) ($m['ai_card'] ?: $m['title']),
            'price' => '$' . number_format((float)$m['price'], 2),
            'bids'  => (int) $m['bid_count'],
            'ends'  => $hrs >= 48 ? '~' . (int) round($hrs / 24) . ' days' : "~{$hrs}h",
            // Stored PLAIN. The alert email must not carry affiliate tracking
            // (ePN forbids it), and the web pages wrap it with epn_link()
            // themselves, which is where the affiliate links belong.
            'url'   => (string) $m['item_url'],
            'comp'  => $comp,
            'trig'  => implode(', ', $m['triggers']),
        ];
    }

    /**
     * Hand the alert to Kit, recording the outcome where Settings can show it.
     * Never throws: the caller is past the point of no return.
     *
     * @param array<int,array<string,mixed>> $matches
     */
    private static function toKit(array $matches): void
    {
        try {
            $cfg = \kit_config();
            if (!Kit::enabled($cfg)) {
                return;
            }
            [$ok, $msg] = Kit::broadcast($cfg, array_map([self::class, 'displayFields'], $matches));
            \set_setting('kit_last_error', $ok ? '' : date('M j, g:ia') . ' — ' . $msg);
            if ($ok) {
                \set_setting('kit_last_sent', date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            try {
                \set_setting('kit_last_error', date('M j, g:ia') . ' — ' . $e->getMessage());
            } catch (\Throwable $ignored) {
                // Nothing left to do; the alert email already went out.
            }
        }
    }

    /** Plain-text fallback shown by clients that don't render HTML. */
    public static function emailText(array $matches): string
    {
        $n = count($matches);
        $lines = ["{$n} auction" . ($n === 1 ? '' : 's') . " matched your triggers:\n"];
        foreach ($matches as $m) {
            $d = self::displayFields($m);
            $lines[] = "• {$d['card']}";
            $lines[] = "  Current bid {$d['price']} · {$d['bids']} bid" . ($d['bids'] === 1 ? '' : 's') . " · ends in {$d['ends']}";
            if ($d['comp']) {
                $lines[] = $d['comp']['under'] > 0
                    ? "  {$d['comp']['under']}% under comp median {$d['comp']['median']} ({$d['comp']['count']} sales)"
                    : "  Comp median {$d['comp']['median']} ({$d['comp']['count']} sales)";
            }
            $lines[] = "  Matched: {$d['trig']}";
            $lines[] = '  View on eBay: ' . \ebay_plain_link((string) $d['url']);
            $lines[] = "";
        }
        $lines[] = "— SportCard101 deal agent";
        return implode("\n", $lines);
    }

    /** Rich HTML digest — inline styles and table layout for email clients. */
    public static function emailHtml(array $matches): string
    {
        return self::emailHtmlFromDisplay(array_map([self::class, 'displayFields'], $matches));
    }

    /**
     * Where a gated "Login to View" button sends people: the member login,
     * which bounces them to the member Deal Alerts page once they are in.
     */
    public static function gateUrl(): string
    {
        $base = rtrim((string) \setting('site_url', 'https://sportcard101.com'), '/');
        return $base . '/login.php?next=' . rawurlencode('/member/alerts.php');
    }

    /**
     * The renderer, over already-flattened display rows. alert_emails stores
     * exactly these, so re-sending a logged alert reproduces the mail that
     * went out byte for byte instead of re-reading today's eBay prices.
     *
     * @param array<int,array<string,mixed>> $display
     */
    public static function emailHtmlFromDisplay(array $display, bool $gated = false): string
    {
        // Gated = the list broadcast. Same cards, same figures, but the eBay
        // link is replaced by a login that lands on the member alerts page.
        // The eBay URLs are never put in the HTML at all, so forwarding the
        // email does not leak them.
        $gateUrl = $gated ? self::gateUrl() : '';
        $n    = count($display);
        $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $intro = $n === 1
            ? '1 auction matched your alert triggers.'
            : "{$n} auctions matched your alert triggers, best value first.";
        $preheader = \e($intro . ($display ? ' Top match: ' . (string)($display[0]['card'] ?? '') : ''));

        $rows = '';
        foreach ($display as $d) {
            $compLine = '';
            if ($d['comp']) {
                $compLine = $d['comp']['under'] > 0
                    ? '<p style="margin:8px 0 0;font-size:13px;line-height:1.4;font-weight:600;color:#1d7d46;' . $font . '">'
                        . \e("{$d['comp']['under']}% under comp") . ' <span style="font-weight:400;color:#6e6e73">&middot; median '
                        . \e($d['comp']['median']) . ' &middot; ' . $d['comp']['count'] . ' sales</span></p>'
                    : '<p style="margin:8px 0 0;font-size:13px;line-height:1.4;color:#6e6e73;' . $font . '">Comp median '
                        . \e($d['comp']['median']) . ' &middot; ' . $d['comp']['count'] . ' sales</p>';
            }
            $rows .=
                '<tr><td style="padding:22px 28px;border-top:1px solid #e8e8ed">'
                . '<p style="margin:0;font-size:16px;line-height:1.4;font-weight:600;color:#1d1d1f;' . $font . '">' . \e($d['card']) . '</p>'
                . '<p style="margin:6px 0 0;font-size:13px;line-height:1.4;color:#6e6e73;' . $font . '">Current bid '
                . '<span style="font-weight:600;color:#1d1d1f">' . \e($d['price']) . '</span>'
                . ' &middot; ' . $d['bids'] . ' bid' . ($d['bids'] === 1 ? '' : 's')
                . ' &middot; ends in ' . \e($d['ends']) . '</p>'
                . $compLine
                . '<p style="margin:8px 0 0;font-size:12px;line-height:1.4;color:#86868b;' . $font . '">Matched: ' . \e($d['trig']) . '</p>'
                . '<p style="margin:16px 0 0"><a href="'
                . \e($gated ? $gateUrl : \ebay_plain_link((string) $d['url'])) . '" '
                . 'style="display:inline-block;background:#0071e3;color:#ffffff;font-size:13px;font-weight:600;line-height:1;'
                . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">'
                . ($gated ? 'Log in to view' : 'View on eBay') . '</a></p>'
                . '</td></tr>';
        }

        return
            '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all">' . $preheader . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f7">'
            . '<tr><td align="center" style="padding:32px 16px">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" '
            . 'style="width:600px;max-width:100%;background:#ffffff;border-radius:18px">'
            . '<tr><td style="padding:30px 28px 6px">'
            . '<p style="margin:0;font-size:21px;font-weight:700;letter-spacing:-0.3px;color:#1d1d1f;' . $font . '">SportCard101</p>'
            . '<p style="margin:3px 0 0;font-size:11px;font-weight:600;letter-spacing:1.5px;text-transform:uppercase;color:#86868b;' . $font . '">Deal Alerts</p>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 28px 22px">'
            . '<p style="margin:0;font-size:14px;line-height:1.5;color:#1d1d1f;' . $font . '">' . \e($intro) . '</p>'
            . ($gated
                ? '<p style="margin:10px 0 0;font-size:13px;line-height:1.5;color:#6e6e73;' . $font . '">'
                  . 'Log in to see the live auctions behind these picks.</p>'
                : '')
            . '</td></tr>'
            . $rows
            . '</table>'
            . '<p style="margin:22px 0 0;font-size:12px;line-height:1.6;color:#86868b;' . $font . '">'
            . 'You&rsquo;re receiving this because deal alerts are enabled in your SportCard101 dashboard.<br>'
            . '&copy; ' . date('Y') . ' SportCard101 &middot; Deal Agent</p>'
            . '</td></tr></table>';
    }
}
