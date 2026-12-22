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

use SportCard101\Auth;
use SportCard101\DealAlerts;
use SportCard101\Kit;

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
