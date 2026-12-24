<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use SportCard101\AiAnalyst;
use SportCard101\Kit;
use SportCard101\Auth;
use SportCard101\EbayClient;

Auth::requireAdmin();

/*
 * Settings groups. Keys map 1:1 to the `settings` table and to ebay_config()
 * in src/helpers.php, which feeds the EbayClient used by the AI deal scanner.
 */
$siteFields = [
    'site_url'               => ['Site URL (for referral links)', 'text'],
    'hero_title'             => ['Homepage headline — wrap words in *asterisks* to highlight them', 'text'],
    'hero_subtitle'          => ['Homepage subtitle — *asterisks* make text bold. Leave blank for the default.', 'textarea'],
    'skool_url'              => ['Skool community URL', 'text'],
    'enable_member_searches' => ['Let members run their own AI searches (1 = on, 0 = off)', 'text'],
    'cron_key'               => ['Cron secret key (for automatic scanning via cron.php)', 'text'],
];

// eBay Partner Network — affiliate tracking (commission links).
$epnFields = [
    'ebay_account_sid' => ['Account SID', 'From your eBay Partner Network API credentials (Account SID / Auth Token / Reset Token).'],
    'ebay_auth_token'  => ['Auth Token', 'Your eBay Partner Network Auth Token. Secret — leave blank to keep the saved value.', 'secret'],
    'ebay_campaign_id' => ['ePN Campaign ID', 'Your eBay Partner Network campid — stamps affiliate tracking on links. NOT your App ID.'],
    'ebay_custom_id'   => ['Affiliate Reference ID / Custom ID', 'Optional tracking label (eBay calls this customid / SUB-ID).'],
    'ebay_rotation_id' => ['Tracking Rotation ID (mkrid)', 'Optional. Leave blank to auto-pick by marketplace.'],
];

// eBay Developer Program — Browse API keyset that POWERS THE AI DEAL SCANNER.
$devFields = [
    'ebay_app_id'      => ['App ID / Client ID', 'Production App ID from developer.ebay.com (looks like Name-app-PRD-xxxx-xxxx).'],
    'ebay_dev_id'      => ['Dev ID', 'From the same keyset. Stored to complete your keyset (Browse token flow does not send it).'],
    'ebay_cert_id'     => ['Cert ID / Client Secret', 'Production Cert ID (starts with PRD-). Secret — leave blank to keep the saved value.', 'secret'],
    'ebay_marketplace' => ['Marketplace ID', 'EBAY_US, EBAY_GB, EBAY_CA, EBAY_AU, …'],
    'ebay_endpoint'    => ['API Endpoint', 'Live: https://api.ebay.com   ·   Sandbox: https://api.sandbox.ebay.com'],
    'ebay_cache_hours' => ['Cache Hours', 'How long to cache eBay results.'],
];

// Deal scoring.
$dealFields = [
    'deal_max_discount_pct' => ['Max believable discount %',
        'A listing cheaper than this below market is not flagged as a deal. eBay auctions open at a cent, '
      . 'and an unbid auction always scores ~100% off — without this they sweep the top of the board. '
      . 'Default 90. Raise it to let deeper discounts through; 100 switches the guard off.'],
];

// Anthropic (Claude) — powers every AI feature in the app.
$aiFields = [
    'ai_api_key'      => ['Anthropic API Key', 'From console.anthropic.com → API Keys (starts with sk-ant-). Secret — leave blank to keep the saved value.', 'secret'],
    'ai_model'        => ['Model', 'e.g. claude-opus-4-8. Larger models reason better on card identity; smaller ones cost less.'],
    'ai_max_per_scan' => ['Max listings per scan', 'Cost control: how many deal candidates get sent to Claude on each 30-minute scan.'],
];

// Kit (ConvertKit) — turns each deal alert into a broadcast on your list.
$kitFields = [
    'kit_enabled'            => ['Send alerts to Kit', '1 = on, 0 = off. When on, every deal alert that emails you also creates a broadcast in Kit.'],
    'kit_api_key'            => ['Kit API Key', 'Kit -> Settings -> Developer -> V4 API Key. Secret - leave blank to keep the saved value.', 'secret'],
    'kit_subject'            => ['Broadcast subject', 'Placeholders: {count}, {deals}, {date}. Blank uses "{count} new card {deals} worth a look".'],
    'kit_tag_id'             => ['Send to tag ID', 'Numeric Kit tag id to target. 0 or blank = your whole list.'],
    'kit_template_id'        => ['Email template ID', 'Optional numeric Kit template id. Blank uses your account default.'],
    'kit_from_email'         => ['From address', 'Optional. Blank uses your Kit account sending address.'],
    'kit_gate_links'         => ['Replace eBay links with “Log in to view”', '1 = broadcasts show a login button instead of the eBay link, so the list has to sign in to see the auctions. 0 = send the real eBay links to everyone.'],
    'kit_public'             => ['Publish to Creator Profile', '1 = also show the broadcast in your public newsletter feed. 0 = keep it private.'],
    'kit_append_unsubscribe' => ['Append unsubscribe footer', '1 = add an unsubscribe link to the body. Kit will not send a broadcast without one. Set 0 only if your Kit template already adds it.'],
    'kit_send_after_minutes' => ['Auto-send after (minutes)', 'WARNING: 0 leaves each broadcast as a DRAFT for you to review and send. Any number above 0 schedules it and WILL email your list automatically.'],
];

$allFields = $siteFields + $epnFields + $devFields + $dealFields + $aiFields + $kitFields;
$secretKeys = ['ebay_auth_token', 'ebay_cert_id', 'ai_api_key', 'kit_api_key'];

$defaults = [
    'kit_enabled'            => '0',
    'kit_public'             => '0',
    'kit_append_unsubscribe' => '1',
    'kit_gate_links'         => '1',
    'kit_send_after_minutes' => '0',
    'ebay_marketplace' => 'EBAY_US',
    'ebay_endpoint'    => 'https://api.ebay.com',
    'ebay_cache_hours' => '12',
    'ai_model'         => 'claude-opus-4-8',
    'ai_max_per_scan'  => '15',
    'deal_max_discount_pct' => '90',
];

// Test the Browse keyset (powers the scanner) using the currently SAVED values.
if (isset($_GET['test']) && $_GET['test'] === 'ebay') {
    [$ok, $msg] = (new EbayClient(ebay_config($config['ebay'])))->testConnection();
    flash($ok ? 'success' : 'error', 'eBay: ' . $msg);
    redirect('/superadmin/settings.php');
}
if (isset($_GET['test']) && $_GET['test'] === 'kit') {
    [$ok, $msg] = Kit::testConnection(kit_config($config['kit'] ?? []));
    flash($ok ? 'success' : 'error', 'Kit: ' . $msg);
    redirect('/superadmin/settings.php');
}
// Not a redirect like the others: the whole point is to SHOW the ids, and
// a flash message is the wrong shape for a list you copy a number out of.
$kitTags = null;
$kitTagsMsg = '';
$kitTagNow = 0;
if (isset($_GET['test']) && $_GET['test'] === 'kittags') {
    $cfgForTags = kit_config($config['kit'] ?? []);
    $kitTagNow  = (int) ($cfgForTags['tag_id'] ?? 0);   // own variable: the one
                                                        // further down is set
                                                        // inside a render branch
    [$ok, $kitTagsMsg, $kitTags] = Kit::tags($cfgForTags);
    if (!$ok) {
        $kitTags = [];
    }
}
if (isset($_GET['test']) && $_GET['test'] === 'ai') {
    [$ok, $msg] = (new AiAnalyst(ai_config($config['ai'])))->testConnection();
    flash($ok ? 'success' : 'error', 'Claude: ' . $msg);
    redirect('/superadmin/settings.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_log') {
    csrf_verify();
    \SportCard101\Diag::clear();
    flash('success', 'Scan log cleared.');
    redirect('/superadmin/settings.php');
}

// Run a scan synchronously, right now, and report exactly what happened.
// Separates "the scan is broken" from "the schedule is broken".
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_scan') {
    csrf_verify();
    @set_time_limit(300);
    try {
        if (!class_exists(\SportCard101\ScanRunner::class)) {
            throw new \RuntimeException('ScanRunner class is missing — the latest code is not deployed.');
        }
        $r = \SportCard101\ScanRunner::run($pdo, $config);
        flash('success', sprintf(
            'Scan completed in %ss — %d deals flagged, %d sold comps, %d alerts sent, %d lots, %d error cards. The heartbeat below is now current.',
            $r['secs'], $r['deals'], $r['comps'], $r['alerts'], $r['lots']['found'], $r['error_alerts']
        ));
    } catch (\Throwable $e) {
        flash('error', 'Scan FAILED: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
    redirect('/superadmin/settings.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $stmt = $pdo->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON DUPLICATE KEY UPDATE sval = VALUES(sval)');
    foreach (array_keys($allFields) as $key) {
        $val = trim((string)($_POST[$key] ?? ''));
        if ($val === '' && isset($defaults[$key])) {
            $val = $defaults[$key];
        }
        // Don't wipe a stored secret when its masked field is left blank.
        if (in_array($key, $secretKeys, true) && $val === '') {
            continue;
        }
        $stmt->execute([$key, $val]);
    }
    flash('success', 'Settings saved.');
    redirect('/superadmin/settings.php');
}

/** Render one labelled field. */
layout_header('Settings', 'admin');
?>
<h1>Settings</h1>
<p class="sub">Site copy, eBay Partner (affiliate) keys, and eBay Developer (Browse) keys for the AI deal scanner.</p>

<?php
// Cron heartbeat — cron.php stamps these on every run (expected every 30 min).
$cronLastRun = setting('cron_last_run');
$cronStatus  = setting('cron_last_status', '');
if ($cronLastRun) {
    $ageMin  = (int) floor((time() - strtotime($cronLastRun)) / 60);
    $late    = $ageMin > 40; // 30-min schedule + grace
    $color   = $late ? '#e05555' : '#3aa66a';
    $verdict = $late
        ? "⚠ Last run {$ageMin} min ago — expected every 30 min. Check the cron job on your host."
        : "✓ On schedule — last run {$ageMin} min ago (fires every 30 min).";
} else {
    $color   = '#e0a935';
    $verdict = '⚠ Cron has never run. Set up the cron job on your host (see command below).';
}
?>
<div class="card" style="max-width:780px;border-left:4px solid <?= $color ?>">
    <strong>Automatic scanning (cron)</strong>
    <p style="margin:6px 0 0"><?= e($verdict) ?></p>
    <?php if ($cronLastRun): ?>
        <p style="margin:6px 0 0;color:var(--muted)">
            Last run: <?= e(date('M j, g:ia', strtotime($cronLastRun))) ?>
            <?php if ($cronStatus): ?> · <?= e($cronStatus) ?><?php endif; ?>
        </p>
    <?php endif; ?>
    <p style="margin:6px 0 0;color:var(--muted)">Hostinger cron (type: <strong>PHP</strong>, every 30 min — minute <code>0,30</code>):
        <code>public_html/cron.php YOUR_SECRET</code> · daily playbook (7am): <code>public_html/cron.php YOUR_SECRET daily</code>
    </p>
    <?php
    // Which self-heal methods this host actually supports — the fallback used
    // to fail silently when exec() was disabled, so state it plainly.
    $canExec   = function_exists('exec');
    $canFinish = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    $fbNote    = (string) setting('cron_fallback_note', '');
    ?>
    <p style="margin:10px 0 0;color:var(--muted)">
        <strong>Backup (traffic fallback):</strong> if the host cron stalls, a page visit runs the scan itself after 35 quiet minutes.
        This host supports:
        <span style="color:<?= $canExec ? '#3aa66a' : 'var(--muted)' ?>"><?= $canExec ? '✓' : '✕' ?> background process (exec)</span> ·
        <span style="color:<?= $canFinish ? '#3aa66a' : 'var(--muted)' ?>"><?= $canFinish ? '✓' : '✕' ?> inline after page delivery</span>
        <?php if (!$canExec && !$canFinish): ?>
            <br><strong style="color:#e05555">Neither is available — page traffic cannot heal the schedule on this host. Use an external cron service (see below).</strong>
        <?php endif; ?>
    </p>
    <?php if ($fbNote !== ''): ?>
        <p style="margin:6px 0 0;color:var(--muted)">Last fallback attempt: <?= e($fbNote) ?></p>
    <?php endif; ?>
    <p style="margin:10px 0 0;color:var(--muted)"><small><strong>Most reliable option:</strong> an external cron service (e.g. cron-job.org) hitting
        <code>https://sportcard101.com/cron.php?key=YOUR_SECRET</code> every 30 minutes, and the same URL with <code>&amp;task=daily</code> once at 7am.
        It doesn't depend on the host's scheduler at all.</small></p>

    <hr style="margin:18px 0 12px;border:0;border-top:1px solid var(--border)">
    <?php
    // --- Diagnostics: facts about THIS server, so scheduling problems can be
    // diagnosed from the page instead of guessed at.
    $deployed  = class_exists(\SportCard101\ScanRunner::class);
    $disabled  = trim((string) @ini_get('disable_functions'));
    $bootMtime = @filemtime(APP_ROOT . '/src/bootstrap.php');
    $lockDir   = sys_get_temp_dir();
    $diag = [
        'Code deployed (ScanRunner present)' => $deployed ? '✓ yes' : '✕ NO — deploy the latest code',
        'bootstrap.php last changed'         => $bootMtime ? date('M j, Y g:ia', $bootMtime) : 'unknown',
        'PHP'                                => PHP_VERSION . ' (' . PHP_SAPI . ')',
        'exec()'                             => function_exists('exec') ? '✓ available' : '✕ disabled',
        'fastcgi_finish_request()'           => function_exists('fastcgi_finish_request') ? '✓ available' : '✕ missing',
        'litespeed_finish_request()'         => function_exists('litespeed_finish_request') ? '✓ available' : '✕ missing',
        'max_execution_time'                 => (string) @ini_get('max_execution_time') . 's',
        'Lock dir writable'                  => is_writable($lockDir) ? '✓ ' . $lockDir : '✕ ' . $lockDir,
        'Server time'                        => date('M j, Y g:ia T'),
        'disable_functions'                  => $disabled === '' ? '(none)' : $disabled,
    ];
    ?>
    <details class="form-toggle">
        <summary class="btn">🩺 Server diagnostics</summary>
        <div style="overflow-x:auto;margin-top:10px"><table>
            <?php foreach ($diag as $k => $v): ?>
            <tr>
                <td style="white-space:nowrap;color:var(--muted)"><?= e($k) ?></td>
                <td style="word-break:break-word"><?= e((string)$v) ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <p style="margin:10px 0 0;color:var(--muted)"><small>If "Code deployed" says NO, deploy first — everything else below it is stale. If both <code>exec()</code> and the two <code>finish_request</code> functions are unavailable, page traffic can't run scans on this host and an external cron service is the only fix.</small></p>
    </details>

    <form method="post" style="margin-top:12px" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Running scan… up to 60s, please wait';">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run_scan">
        <button class="btn btn-primary" type="submit">▶ Run a scan now (and show me what happens)</button>
        <span style="color:var(--muted);margin-left:8px"><small>Runs synchronously — you'll wait ~30s and see the result or the exact error.</small></span>
    </form>

    <?php $tail = \SportCard101\Diag::tail(40); ?>
    <details class="form-toggle" style="margin-top:12px"<?= $tail ? ' open' : '' ?>>
        <summary class="btn">📄 Scan log<?= $tail ? ' (' . count($tail) . ' lines)' : ' — empty' ?></summary>
        <?php if (!$tail): ?>
            <p style="margin:10px 0 0;color:var(--muted)">Nothing logged yet. Run a scan (button above, or the cron URL) and the steps appear here — <strong>the last line is where it stopped</strong>.</p>
        <?php else: ?>
            <pre style="margin:10px 0 0;padding:12px;background:var(--bg);border:1px solid var(--border);border-radius:8px;overflow-x:auto;font-size:.8rem;line-height:1.5"><?= e(implode("\n", $tail)) ?></pre>
            <form method="post" style="margin-top:8px"><?= csrf_field() ?>
                <input type="hidden" name="action" value="clear_log">
                <button class="btn btn-sm" type="submit">Clear log</button>
                <span style="color:var(--muted);margin-left:8px"><small>Written to <?= e(\SportCard101\Diag::path()) ?></small></span>
            </form>
        <?php endif; ?>
    </details>
</div>

<form method="post" class="card" style="max-width:780px"><?= csrf_field() ?>

    <h2 style="margin-top:0">Site</h2>
    <?php foreach ($siteFields as $key => $def):
        [$label, $type] = $def; $val = setting($key, ''); ?>
        <label><?= e($label) ?></label>
        <?php if ($type === 'textarea'): ?>
            <textarea name="<?= e($key) ?>" rows="3"><?= e((string)$val) ?></textarea>
        <?php else: ?>
            <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
        <?php endif; ?>
    <?php endforeach; ?>

    <hr style="margin:26px 0 8px">
    <h2>🛒 eBay Partner Network <small style="color:var(--muted);font-weight:400">— affiliate tracking</small></h2>
    <?php foreach ($epnFields as $key => $def):
        [$label, $help] = [$def[0], $def[1] ?? ''];
        $isSecret = in_array($key, $secretKeys, true);
        $set = (string) setting($key, '') !== '';
    ?>
        <label><?= e($label) ?></label>
        <?php if ($isSecret): ?>
            <input name="<?= e($key) ?>" type="password" autocomplete="off" value="" placeholder="<?= $set ? '•••••••• (saved — leave blank to keep)' : 'paste value' ?>">
        <?php else: ?>
            <input name="<?= e($key) ?>" value="<?= e((string) setting($key, '')) ?>">
        <?php endif; ?>
        <p class="field-help"><?= e($help) ?></p>
    <?php endforeach; ?>

    <hr style="margin:26px 0 8px">
    <h2>🔎 eBay Developer API <small style="color:var(--muted);font-weight:400">— powers the AI deal scanner</small></h2>
    <p class="sub">Production keyset from <a href="https://developer.ebay.com/my/keys" target="_blank" rel="noopener">developer.ebay.com</a>. Required to scan live listings.</p>
    <?php foreach ($devFields as $key => $def):
        [$label, $help] = [$def[0], $def[1] ?? ''];
        $isSecret = in_array($key, $secretKeys, true);
        $set = (string) setting($key, '') !== '';
        $val = setting($key, $defaults[$key] ?? '');
    ?>
        <label><?= e($label) ?></label>
        <?php if ($isSecret): ?>
            <input name="<?= e($key) ?>" type="password" autocomplete="off" value="" placeholder="<?= $set ? '•••••••• (saved — leave blank to keep)' : 'paste value' ?>">
        <?php else: ?>
            <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
        <?php endif; ?>
        <p class="field-help"><?= e($help) ?></p>
    <?php endforeach; ?>

    <hr style="margin:26px 0 8px">
    <h2>🎯 Deal scoring</h2>
    <p class="sub">
        What counts as a deal. Each saved search has its own discount threshold; this is the ceiling
        above which a discount stops being believable.
    </p>
    <?php foreach ($dealFields as $key => $def):
        [$label, $help] = [$def[0], $def[1] ?? ''];
        $val = setting($key, $defaults[$key] ?? '');
    ?>
        <label><?= e($label) ?></label>
        <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
        <p class="field-help"><?= e($help) ?></p>
    <?php endforeach; ?>

    <hr style="margin:26px 0 8px">
    <?php $aiLive = (string) setting('ai_api_key', (string)($config['ai']['api_key'] ?? '')) !== ''; ?>
    <h2>🤖 Claude API <small style="color:var(--muted);font-weight:400">— powers every AI feature</small></h2>
    <p class="sub">
        API key from <a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener">console.anthropic.com</a>.
        Drives deal verdicts and hidden gems, card-name normalisation, the Morning Playbook narrative,
        bulk-lot valuation, and error-card explanations.
        Status: <strong style="color:<?= $aiLive ? '#3aa66a' : '#e0a935' ?>"><?= $aiLive ? 'live' : 'mock mode — heuristics only' ?></strong>.
    </p>
    <?php foreach ($aiFields as $key => $def):
        [$label, $help] = [$def[0], $def[1] ?? ''];
        $isSecret = in_array($key, $secretKeys, true);
        $set = (string) setting($key, '') !== '';
        $val = setting($key, $defaults[$key] ?? '');
    ?>
        <label><?= e($label) ?></label>
        <?php if ($isSecret): ?>
            <input name="<?= e($key) ?>" type="password" autocomplete="off" value="" placeholder="<?= $set ? '•••••••• (saved — leave blank to keep)' : 'paste value' ?>">
        <?php else: ?>
            <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
        <?php endif; ?>
        <p class="field-help"><?= e($help) ?></p>
    <?php endforeach; ?>
    <p class="field-help">Without a key the app still runs — it falls back to deterministic heuristics, and AI-only features (error explanations, playbook narrative, lot valuation) stay quiet rather than guessing.</p>

    <hr style="margin:26px 0 8px">
    <?php
        $kitCfg   = kit_config($config['kit'] ?? []);
        $kitLive  = $kitCfg['api_key'] !== '';
        $kitOn    = $kitCfg['enabled'] && $kitLive;
        $kitAuto  = $kitCfg['send_after_minutes'] > 0;
        $kitErr   = (string) setting('kit_last_error', '');
        $kitWhen  = (string) setting('kit_last_sent', '');

        // Where did the key actually come from? "I added it to config.php" and
        // "the app can see it" are different things -- a missing 'kit' block,
        // a typo, or a stale opcache all look identical from the outside.
        $kitFileHasBlock = isset($config['kit']) && is_array($config['kit']);
        $kitFromFile = trim((string) ($config['kit']['api_key'] ?? '')) !== '';
        $kitFromDb   = trim((string) setting('kit_api_key', '')) !== '';
        $kitKeySource = $kitFromDb ? 'Superadmin → Settings' : ($kitFromFile ? 'config.php' : 'nowhere');
        $kitKeyLen = strlen(trim((string) $kitCfg['api_key']));
    ?>
    <h2>📣 Kit broadcasts <small style="color:var(--muted);font-weight:400">— push each deal alert to your mailing list</small></h2>
    <p class="sub">
        V4 API key from <a href="https://app.kit.com/account_settings/developer_settings" target="_blank" rel="noopener">Kit → Settings → Developer</a>.
        When this is on, every deal alert that emails you also creates a broadcast in Kit.
        Status: <strong style="color:<?= $kitOn ? '#3aa66a' : '#e0a935' ?>"><?= $kitOn ? 'on' : ($kitLive ? 'key saved, switched off' : 'no API key') ?></strong>.
    </p>

    <?php if ($kitAuto): ?>
        <div class="flash flash-error" style="margin:12px 0">
            <strong>Auto-send is ON.</strong> Each alert will be scheduled
            <?= (int) $kitCfg['send_after_minutes'] ?> minutes out and <strong>emailed to your list without review</strong>.
            The scanner runs every 30 minutes, so this can mail your list many times a day.
            Set “Auto-send after (minutes)” back to 0 to go back to drafts.
        </div>
    <?php else: ?>
        <p class="field-help">Broadcasts are created as <strong>drafts</strong>. Nothing reaches your list until you open Kit and hit send.</p>
    <?php endif; ?>

    <p class="field-help" style="margin-top:10px">
        <strong>Key source:</strong> <?= e($kitKeySource) ?><?= $kitKeyLen > 0 ? ' (' . $kitKeyLen . ' characters)' : '' ?>.
        <?php if (!$kitFromDb && !$kitFromFile): ?>
            <br><strong style="color:#e0a935">No key found.</strong>
            <?php if (!$kitFileHasBlock): ?>
                config.php has no <code>'kit'</code> block at all — add one, or paste the key in the field below.
            <?php else: ?>
                config.php has a <code>'kit'</code> block but its <code>'api_key'</code> is empty.
            <?php endif; ?>
            If you just edited config.php and this still says “nowhere”, your host may be serving a cached copy —
            wait a minute and reload, or restart PHP from hPanel.
        <?php elseif ($kitFromDb && $kitFromFile): ?>
            <br>A key is set in both places; the one saved here wins. Clear the field below to fall back to config.php.
        <?php endif; ?>
    </p>

    <?php if ($kitErr !== ''): ?>
        <div class="flash flash-error" style="margin:12px 0"><strong>Last Kit error:</strong> <?= e($kitErr) ?></div>
    <?php elseif ($kitWhen !== ''): ?>
        <p class="field-help">Last broadcast created: <?= e(date('M j, Y g:ia', strtotime($kitWhen))) ?>.</p>
    <?php endif; ?>

    <?php
        // Render what is ACTUALLY in force, not just what the settings table
        // holds: a value may be coming from config.php. Saving the form writes
        // every field, so showing the raw row here would silently overwrite a
        // config.php value with a blank the moment anyone hits Save.
        $kitEffective = [
            'kit_enabled'     => $kitCfg['enabled'] ? '1' : '0',
            'kit_subject'     => $kitCfg['subject'],
            'kit_tag_id'      => (string) $kitCfg['tag_id'],
            'kit_template_id' => (string) $kitCfg['template_id'],
            'kit_from_email'  => $kitCfg['from_email'],
        ];
    ?>
    <?php foreach ($kitFields as $key => $def):
        [$label, $help] = [$def[0], $def[1] ?? ''];
        $isSecret = in_array($key, $secretKeys, true);
        $set = (string) setting($key, '') !== '' || ($key === 'kit_api_key' && $kitCfg['api_key'] !== '');
        $val = $kitEffective[$key] ?? setting($key, $defaults[$key] ?? '');
    ?>
        <label><?= e($label) ?></label>
        <?php if ($isSecret): ?>
            <input name="<?= e($key) ?>" type="password" autocomplete="off" value="" placeholder="<?= $set ? '•••••••• (saved — leave blank to keep)' : 'paste value' ?>">
        <?php else: ?>
            <input name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
        <?php endif; ?>
        <p class="field-help"><?= e($help) ?></p>
    <?php endforeach; ?>

    <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn btn-primary" type="submit">Save settings</button>
        <a class="btn" href="/superadmin/settings.php?test=ebay">⚡ Test eBay connection</a>
        <a class="btn" href="/superadmin/settings.php?test=ai">🤖 Test Claude connection</a>
        <a class="btn" href="/superadmin/settings.php?test=kit">📣 Test Kit connection</a>
        <a class="btn" href="/superadmin/settings.php?test=kittags">🏷️ Find my Kit tag IDs</a>
    </div>

    <?php if ($kitTags !== null): ?>
        <div class="kit-tags">
            <?php if ($kitTags === []): ?>
                <p><strong>No tags came back.</strong> <?= e($kitTagsMsg) ?></p>
                <p class="field-help">If you have a tag in Kit, check the API key above is for the same
                    account. Without a tag ID, members can only unsubscribe permanently — they get no
                    pause option.</p>
            <?php else: ?>
                <p><strong>Your Kit tags.</strong> Copy the ID into “Kit tag ID” above, then Save.</p>
                <table class="kit-tags-table">
                    <thead><tr><th>ID</th><th>Tag name</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($kitTags as $t): ?>
                        <tr<?= (int)$t['id'] === $kitTagNow ? ' class="is-current"' : '' ?>>
                            <td><code><?= (int)$t['id'] ?></code></td>
                            <td><?= e($t['name']) ?></td>
                            <td><?= (int)$t['id'] === $kitTagNow ? '← currently in use' : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</form>
<?php
layout_footer();
