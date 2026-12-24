<?php
declare(strict_types=1);

/**
 * Small view/helper functions shared across the public site, member area,
 * and superadmin area.
 */

/** HTML-escape a value for safe output. */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Generate (once per session) and return the CSRF token. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(419);
        exit('Invalid or expired form token. Go back and try again.');
    }
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/** Format dollars from a float. */
function money(?float $amount, string $currency = 'USD'): string
{
    if ($amount === null) {
        return '—';
    }
    $symbol = ['USD' => '$', 'GBP' => '£', 'EUR' => '€', 'CAD' => 'C$', 'AUD' => 'A$'][$currency] ?? '';
    return $symbol . number_format($amount, 2);
}

/** Format dollars from an integer number of cents. */
function money_cents(int $cents): string
{
    return '$' . number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
}

/** URL-safe slug. */
function slugify(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    return trim($s, '-') ?: 'item';
}

/** Read a site setting (key/value table), with a per-request cache. */
function setting(string $key, ?string $default = null): ?string
{
    static $cache = null;
    global $pdo;
    if ($cache === null) {
        $cache = [];
        try {
            foreach ($pdo->query('SELECT skey, sval FROM settings')->fetchAll() as $r) {
                $cache[$r['skey']] = $r['sval'];
            }
        } catch (\Throwable $e) {
            // settings table may not exist yet during install
        }
    }
    return $cache[$key] ?? $default;
}

/**
 * Write a site setting (upsert into the key/value table).
 *
 * Reconnects once if the server has dropped the link. This matters most in
 * error handlers: they run precisely when a long API call has just killed the
 * connection, and a throw here would replace the real error with a useless
 * one. Reassigning the global hands the fresh connection to later callers.
 */
function set_setting(string $key, string $val): void
{
    global $pdo;
    $sql = 'INSERT INTO settings (skey, sval) VALUES (?, ?) ON DUPLICATE KEY UPDATE sval = VALUES(sval)';
    try {
        $pdo->prepare($sql)->execute([$key, $val]);
    } catch (\Throwable $e) {
        if (!\SportCard101\Database::isGoneAway($e)) {
            throw $e;
        }
        $pdo = \SportCard101\Database::reconnect();
        $pdo->prepare($sql)->execute([$key, $val]);
    }
}

/**
 * eBay sold/completed-listings search for a card — the public version of
 * eBay's Price Guide data. Affiliate-wrapped like every other eBay link.
 */
function ebay_sold_link(string $card): string
{
    $url = 'https://www.ebay.com/sch/i.html?LH_Sold=1&LH_Complete=1&_sop=13&_nkw=' . rawurlencode(trim($card));
    return function_exists('epn_link') ? epn_link($url) : $url;
}

/**
 * Build the eBay client config, preferring values saved in the admin Settings
 * (DB) and falling back to config.php. Lets the superadmin manage keys in the UI.
 */
function ebay_config(array $fileCfg): array
{
    $endpoint = setting('ebay_endpoint', 'https://api.ebay.com') ?: 'https://api.ebay.com';
    return [
        'client_id'     => setting('ebay_app_id', (string)($fileCfg['client_id'] ?? '')),
        'client_secret' => setting('ebay_cert_id', (string)($fileCfg['client_secret'] ?? '')),
        'account_sid'   => setting('ebay_account_sid', ''),
        'auth_token'    => setting('ebay_auth_token', ''),
        'marketplace'   => setting('ebay_marketplace', (string)($fileCfg['marketplace'] ?? 'EBAY_US')),
        'campaign_id'   => setting('ebay_campaign_id', (string)($fileCfg['campaign_id'] ?? '')),
        'custom_id'     => setting('ebay_custom_id', ''),
        'endpoint'      => $endpoint,
        'environment'   => str_contains($endpoint, 'sandbox') ? 'sandbox' : 'production',
        'cache_hours'   => (int)(setting('ebay_cache_hours', '12') ?? 12),
    ];
}

/**
 * Build the Claude (Anthropic) config, preferring values saved in the admin
 * Settings page and falling back to config.php / environment variables.
 * With no API key anywhere, AiAnalyst runs in deterministic MOCK mode.
 */
function ai_config(array $fileCfg): array
{
    return [
        'api_key'      => setting('ai_api_key', (string)($fileCfg['api_key'] ?? '')),
        'model'        => setting('ai_model', (string)($fileCfg['model'] ?? 'claude-opus-4-8')) ?: 'claude-opus-4-8',
        'max_per_scan' => (int) (setting('ai_max_per_scan', (string)($fileCfg['max_per_scan'] ?? 15)) ?: 15),
    ];
}

/**
 * Build the Kit (ConvertKit) config, preferring values saved in the admin
 * Settings page and falling back to config.php. With no API key anywhere the
 * integration stays off and deal alerts behave exactly as before.
 */
function kit_config(?array $fileCfg = null): array
{
    // No argument means the cron path (DealAlerts), which has no $config in
    // scope. Fall back to the global so a key set ONLY in config.php still
    // works there -- otherwise the file route would silently do nothing.
    if ($fileCfg === null) {
        global $config;
        $fileCfg = (array) ($config['kit'] ?? []);
    }

    return [
        'enabled'            => (string) setting('kit_enabled', !empty($fileCfg['enabled']) ? '1' : '0') === '1',
        'api_key'            => setting('kit_api_key', (string)($fileCfg['api_key'] ?? '')),
        'endpoint'           => setting('kit_endpoint', (string)($fileCfg['endpoint'] ?? '')),
        'subject'            => (string) setting('kit_subject', (string)($fileCfg['subject'] ?? '')),
        'tag_id'             => (int) (setting('kit_tag_id', (string)($fileCfg['tag_id'] ?? '0')) ?: 0),
        'template_id'        => (int) (setting('kit_template_id', (string)($fileCfg['template_id'] ?? '0')) ?: 0),
        'from_email'         => (string) setting('kit_from_email', (string)($fileCfg['from_email'] ?? '')),
        'public'             => (string) setting('kit_public', '0') === '1',
        // Broadcasts go to the whole list, so eBay links are replaced with a
        // login by default. The members' own alert page always keeps the real
        // links -- this only affects what Kit sends out.
        'gate_links'         => (string) setting('kit_gate_links', '1') === '1',
        'append_unsubscribe' => (string) setting('kit_append_unsubscribe', '1') === '1',
        // 0 = leave it as a draft for a human to send. Anything above 0
        // schedules the broadcast that many minutes out, which DOES mail the list.
        'send_after_minutes' => max(0, (int) (setting('kit_send_after_minutes', '0') ?: 0)),
    ];
}

/**
 * Wrap an eBay URL with eBay Partner Network affiliate tracking, using the
 * Campaign ID / Custom ID saved in admin Settings. Works for any eBay item or
 * search URL — no API call required (this is EPN's standard link format).
 * Returns the URL unchanged if no Campaign ID is set or it's already tracked.
 */
/**
 * Strip eBay Partner Network tracking from a URL.
 *
 * ePN's terms do not allow affiliate links in email, so every e-mail renderer
 * runs its links through this. Web pages keep using epn_link() -- the members
 * area is exactly where the affiliate links belong.
 *
 * Defensive on purpose: alert payloads recorded before this change already
 * hold affiliate-wrapped URLs, so stripping at render time fixes the history
 * as well as anything new.
 */
/**
 * SQL condition for "this listing has not ended yet".
 *
 * Boards filtered only on is_deal keep ended auctions for ever, and because
 * they sort by biggest discount, a dead listing priced at a cent sorts to the
 * very top -- so the first thing a member saw was an expired auction with a
 * live "Bid on eBay" button.
 *
 * end_time is written in UTC (EbayClient::toMysqlDate), so this compares
 * against UTC_TIMESTAMP(). NOW() follows the MySQL server's own timezone and
 * would be hours out either way.
 *
 * A NULL end_time means eBay gave us none; those are kept rather than hidden,
 * since knowing less about a listing is not a reason to assume it is dead.
 */
function sql_still_live(string $table = 'l'): string
{
    return "({$table}.end_time IS NULL OR {$table}.end_time > UTC_TIMESTAMP())";
}

function ebay_plain_link(string $url): string
{
    $url = trim($url);
    if ($url === '' || !str_contains($url, 'ebay.')) {
        return $url;
    }
    $parts = parse_url($url);
    if ($parts === false || empty($parts['query'])) {
        return $url;
    }
    parse_str($parts['query'], $q);
    foreach (['mkcid', 'mkrid', 'siteid', 'campid', 'toolid', 'mkevt', 'customid', 'customId'] as $k) {
        unset($q[$k]);
    }
    $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
    $qs   = http_build_query($q);
    return $base . ($qs !== '' ? '?' . $qs : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

function epn_link(string $url): string
{
    $url = trim($url);
    if ($url === '' || !str_contains($url, 'ebay.')) {
        return $url;
    }
    if (str_contains($url, 'campid=')) {
        return $url; // already an affiliate link
    }
    $campid = (string) setting('ebay_campaign_id', '');
    if ($campid === '') {
        return $url; // tracking not configured yet
    }

    // siteid + rotation id (mkrid) pair, by marketplace. Override via setting.
    $mp = (string) setting('ebay_marketplace', 'EBAY_US');
    [$siteid, $mkrid] = match ($mp) {
        'EBAY_GB' => ['3', '710-53481-19255-0'],
        'EBAY_CA' => ['2', '706-53473-19255-0'],
        'EBAY_AU' => ['15', '705-53470-19255-0'],
        default   => ['0', '711-53200-19255-0'], // EBAY_US
    };
    $rot = (string) setting('ebay_rotation_id', '');
    if ($rot !== '') {
        $mkrid = $rot;
    }

    $params = [
        'mkcid'  => '1',          // eBay Partner Network
        'mkrid'  => $mkrid,
        'siteid' => $siteid,
        'campid' => $campid,
        'toolid' => '10001',
        'mkevt'  => '1',
    ];
    $custom = (string) setting('ebay_custom_id', '');
    if ($custom !== '') {
        $params['customid'] = $custom;
    }

    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
}

/** Build a tracked eBay search URL for a keyword phrase. */
function epn_search_link(string $keywords): string
{
    $base = 'https://www.ebay.com/sch/i.html?' . http_build_query(['_nkw' => $keywords]);
    return epn_link($base);
}

/** Sports we organise auction channels by: key => [label, emoji]. */
function card_sports(): array
{
    return [
        'baseball'   => ['label' => 'Baseball',   'emoji' => '⚾'],
        'basketball' => ['label' => 'Basketball', 'emoji' => '🏀'],
        'football'   => ['label' => 'Football',   'emoji' => '🏈'],
        'hockey'     => ['label' => 'Hockey',     'emoji' => '🏒'],
        'golf'       => ['label' => 'Golf',       'emoji' => '⛳'],
    ];
}

/**
 * Card manufacturers for trigger filtering: key => [label, title-match terms].
 * Match terms cover common set names that appear WITHOUT the brand (e.g.
 * "Prizm" listings rarely say "Panini"; "OPC" instead of "O-Pee-Chee").
 */
function card_brands(): array
{
    return [
        'topps'      => ['label' => 'Topps',      'match' => ['topps']],
        'panini'     => ['label' => 'Panini',     'match' => ['panini', 'prizm', 'mosaic', 'select', 'optic', 'obsidian', 'contenders', 'chronicles', 'immaculate', 'national treasures']],
        'bowman'     => ['label' => 'Bowman',     'match' => ['bowman']],
        'upper-deck' => ['label' => 'Upper Deck', 'match' => ['upper deck']],
        'fleer'      => ['label' => 'Fleer',      'match' => ['fleer']],
        'donruss'    => ['label' => 'Donruss',    'match' => ['donruss']],
        'o-pee-chee' => ['label' => 'O-Pee-Chee', 'match' => ['o-pee-chee', 'o pee chee', 'opc']],
        'leaf'       => ['label' => 'Leaf',       'match' => ['leaf']],
        'score'      => ['label' => 'Score',      'match' => ['score']],
        'futera'     => ['label' => 'Futera',     'match' => ['futera']],
    ];
}

/** Does a lowercased listing title match a card_brands() key? */
function brand_matches(string $titleLc, string $brandKey): bool
{
    $brand = card_brands()[$brandKey] ?? null;
    if ($brand === null) {
        return true; // unknown/all — no constraint
    }
    foreach ($brand['match'] as $term) {
        if (str_contains($titleLc, $term)) {
            return true;
        }
    }
    return false;
}

/**
 * Hall of Fame players by sport — the most-collected inductees, lowercase,
 * matched against listing titles. Curated, not exhaustive: extend freely.
 * (Active greats who aren't inducted yet — LeBron, Brady — are excluded
 * by definition; add them the day they're enshrined.)
 */
function hof_players(): array
{
    return [
        'baseball' => [
            'babe ruth', 'lou gehrig', 'mickey mantle', 'willie mays', 'hank aaron', 'ted williams',
            'joe dimaggio', 'jackie robinson', 'roberto clemente', 'stan musial', 'ty cobb', 'honus wagner',
            'cy young', 'walter johnson', 'sandy koufax', 'bob gibson', 'nolan ryan', 'cal ripken',
            'tony gwynn', 'griffey', 'derek jeter', 'mariano rivera', 'randy johnson', 'pedro martinez',
            'greg maddux', 'tom seaver', 'johnny bench', 'yogi berra', 'roy campanella', 'frank robinson',
            'ernie banks', 'harmon killebrew', 'reggie jackson', 'rickey henderson', 'wade boggs',
            'george brett', 'mike schmidt', 'rod carew', 'carl yastrzemski', 'ozzie smith', 'david ortiz',
            'ichiro', 'adrian beltre', 'joe mauer', 'chipper jones', 'vladimir guerrero', 'jim thome',
            'frank thomas', 'jeff bagwell', 'craig biggio', 'satchel paige', 'josh gibson',
        ],
        'basketball' => [
            'michael jordan', 'kobe bryant', 'shaquille', 'kareem abdul', 'magic johnson', 'larry bird',
            'wilt chamberlain', 'bill russell', 'julius erving', 'hakeem olajuwon', 'tim duncan',
            'kevin garnett', 'dirk nowitzki', 'dwyane wade', 'paul pierce', 'ray allen', 'allen iverson',
            'steve nash', 'jason kidd', 'gary payton', 'scottie pippen', 'charles barkley', 'karl malone',
            'john stockton', 'david robinson', 'patrick ewing', 'isiah thomas', 'dominique wilkins',
            'oscar robertson', 'jerry west', 'elgin baylor', 'moses malone', 'dennis rodman',
            'tracy mcgrady', 'vince carter', 'pau gasol', 'tony parker', 'manu ginobili', 'yao ming',
            'chris bosh', 'dwight howard', 'carmelo anthony',
        ],
        'football' => [
            'jerry rice', 'joe montana', 'walter payton', 'barry sanders', 'emmitt smith', 'jim brown',
            'johnny unitas', 'dan marino', 'john elway', 'brett favre', 'peyton manning', 'calvin johnson',
            'randy moss', 'terrell owens', 'deion sanders', 'ray lewis', 'ed reed', 'troy polamalu',
            'brian urlacher', 'lawrence taylor', 'dick butkus', 'gale sayers', 'ladainian tomlinson',
            'steve young', 'kurt warner', 'tony gonzalez', 'shannon sharpe', 'michael irvin',
            'marshall faulk', 'curtis martin', 'jerome bettis', 'franco harris', 'terry bradshaw',
            'roger staubach', 'bart starr', 'joe namath', 'warren moon', 'steve largent', 'champ bailey',
            'charles woodson', 'darrelle revis', 'julius peppers', 'dwight freeney', 'devin hester',
            'andre johnson', 'antonio gates', 'jared allen', 'sterling sharpe',
        ],
        'hockey' => [
            'wayne gretzky', 'gordie howe', 'bobby orr', 'mario lemieux', 'maurice richard',
            'jean beliveau', 'bobby hull', 'brett hull', 'mark messier', 'steve yzerman', 'joe sakic',
            'patrick roy', 'martin brodeur', 'dominik hasek', 'jaromir jagr', 'guy lafleur',
            'phil esposito', 'ray bourque', 'nicklas lidstrom', 'teemu selanne', 'pavel bure',
            'sergei fedorov', 'peter forsberg', 'mats sundin', 'luc robitaille', 'jarome iginla',
            'daniel alfredsson', 'alexander mogilny',
        ],
        'golf' => [
            'jack nicklaus', 'arnold palmer', 'tiger woods', 'gary player', 'ben hogan', 'sam snead',
            'bobby jones', 'tom watson', 'phil mickelson', 'seve ballesteros', 'byron nelson',
            'walter hagen', 'gene sarazen', 'lee trevino', 'nick faldo', 'annika sorenstam',
        ],
    ];
}

/**
 * Is this (lowercased) title a Hall of Famer's card? Checks the sport's HOF
 * name list (all sports when unknown), plus literal "HOF" / "hall of fame".
 */
function is_hof_title(string $titleLc, ?string $sport = null): bool
{
    if (preg_match('/\bhof\b/', $titleLc) || str_contains($titleLc, 'hall of fame')) {
        return true;
    }
    $lists = hof_players();
    $pools = ($sport !== null && isset($lists[$sport])) ? [$lists[$sport]] : array_values($lists);
    foreach ($pools as $names) {
        foreach ($names as $name) {
            if (str_contains($titleLc, $name)) {
                return true;
            }
        }
    }
    return false;
}

/** Grading companies: code (used in the eBay query) => display label. */
function card_companies(): array
{
    return [
        'PSA' => 'PSA',
        'BGS' => 'Beckett (BGS)',
        'SGC' => 'SGC',
        'CGC' => 'CGC',
    ];
}

/** Grade numbers we let users pick. Half grades apply to BGS/SGC/CGC. */
function card_grade_nums(): array
{
    return ['10', '9.5', '9', '8.5', '8', '7'];
}

/**
 * Hours from now until a UTC datetime string (negative if past). TZ-safe: both
 * ends are computed in UTC so it doesn't depend on PHP's default timezone.
 */
function hours_until(?string $utc): ?float
{
    if (!$utc) {
        return null;
    }
    try {
        $end = new DateTime($utc, new DateTimeZone('UTC'));
    } catch (\Exception $e) {
        return null;
    }
    $now = new DateTime('now', new DateTimeZone('UTC'));
    return ($end->getTimestamp() - $now->getTimestamp()) / 3600;
}

/** Human-friendly "time left" for an auction end time (UTC string). */
function time_left(?string $endTimeUtc): string
{
    if (!$endTimeUtc) {
        return '—';
    }
    try {
        $end = new DateTime($endTimeUtc, new DateTimeZone('UTC'));
    } catch (\Exception $e) {
        return '—';
    }
    $secs = $end->getTimestamp() - (new DateTime('now', new DateTimeZone('UTC')))->getTimestamp();
    if ($secs <= 0) {
        return 'ended';
    }
    $d = intdiv($secs, 86400);
    $h = intdiv($secs % 86400, 3600);
    $m = intdiv($secs % 3600, 60);
    if ($d > 0) return "{$d}d {$h}h";
    if ($h > 0) return "{$h}h {$m}m";
    return "{$m}m";
}
