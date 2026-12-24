<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use SportCard101\Auth;
use SportCard101\Kit;
use SportCard101\MailList;

Auth::requireAdmin();

MailList::ensureColumns($pdo);
$kitCfg  = kit_config($config['kit'] ?? []);
$kitOn   = Kit::hasKey($kitCfg);
$canPause = Kit::canPause($kitCfg);
$mailCols = MailList::available($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0);
    switch ($_POST['action'] ?? '') {
        case 'toggle_status':
            $pdo->prepare("UPDATE users SET status = IF(status='active','suspended','active') WHERE id=? AND role='member'")->execute([$id]);
            flash('info', 'Member status updated.');
            break;
        case 'delete':
            // role='member' in the WHERE is the guard: a forged id can never
            // delete a superadmin. Every table that points at users cascades
            // (referrals, searches, inventory, snapshots), so this leaves
            // nothing orphaned.
            $who = $pdo->prepare("SELECT username FROM users WHERE id=? AND role='member'");
            $who->execute([$id]);
            $name = $who->fetchColumn();
            if ($name === false) {
                flash('error', 'That member no longer exists.');
                break;
            }
            $del = $pdo->prepare("DELETE FROM users WHERE id=? AND role='member'");
            $del->execute([$id]);
            flash($del->rowCount() > 0 ? 'success' : 'error',
                $del->rowCount() > 0
                    ? 'Deleted ' . $name . ' and everything belonging to them.'
                    : 'Could not delete that member.');
            break;
        case 'kit_backfill':
            // For the members who joined before any of this existed. It
            // skips the unverified, the opted-out and the already-synced,
            // so running it twice does not double-push or resurrect anyone.
            $r = MailList::backfill($pdo, 100);
            $bits = [$r['sent'] . ' pushed to Kit'];
            if ($r['failed'] > 0) { $bits[] = $r['failed'] . ' failed'; }
            flash(
                $r['failed'] > 0 || $r['errors'] !== [] ? 'error' : 'success',
                implode(', ', $bits) . '.' . ($r['errors'] !== [] ? ' ' . implode(' ', $r['errors']) : '')
            );
            break;
        case 'set_plan':
            $planId = ($_POST['plan_id'] ?? '') !== '' ? (int)$_POST['plan_id'] : null;
            $sub    = in_array($_POST['sub_status'] ?? '', ['none','trialing','active','past_due','canceled'], true) ? $_POST['sub_status'] : 'none';
            $pdo->prepare("UPDATE users SET plan_id=?, sub_status=? WHERE id=? AND role='member'")->execute([$planId, $sub, $id]);
            flash('success', 'Subscription updated.');
            break;
    }
    redirect('/superadmin/members.php');
}

$members = $pdo->query(
    "SELECT u.*, p.name AS plan_name,
            (SELECT COUNT(*) FROM referrals r WHERE r.affiliate_user_id=u.id) AS refs
     FROM users u LEFT JOIN plans p ON p.id=u.plan_id
     WHERE u.role='member' ORDER BY u.created_at DESC"
)->fetchAll();
$plans = $pdo->query('SELECT id, name FROM plans ORDER BY sort, price_cents')->fetchAll();

layout_header('Members', 'admin');
?>
<h1>Members</h1>
<p class="sub"><?= count($members) ?> member account<?= count($members) === 1 ? '' : 's' ?>.</p>

<?php if ($mailCols):
    $pending = 0; $onList = 0; $optedOut = 0;
    foreach ($members as $m) {
        if ($m['email_optout_at'] !== null)    { $optedOut++; }
        elseif ($m['kit_synced_at'] !== null)  { $onList++; }
        elseif (($m['email_verified_at'] ?? null) !== null) { $pending++; }
    } ?>
<section class="panel">
    <div class="panel-head"><h2>Kit mailing list</h2></div>
    <p><strong><?= $onList ?></strong> on the list ·
       <strong><?= $pending ?></strong> confirmed but not pushed yet ·
       <strong><?= $optedOut ?></strong> unsubscribed</p>
    <p class="sub">New signups are pushed to Kit when they confirm their email address — not when they
        sign up. Confirming is what proves the address is real, and Kit charges per subscriber.</p>
    <?php if (!$kitOn): ?>
        <p class="sub">Add your Kit API key in <a href="/superadmin/settings.php">Settings</a> to use this.</p>
    <?php elseif (!$canPause): ?>
        <p class="sub"><strong>Pause is switched off.</strong> Members can only unsubscribe, which is permanent
            and loses them for good. Pause works by removing a member from the broadcast's tag, so it needs
            a <strong>Kit tag ID</strong> in <a href="/superadmin/settings.php">Settings</a> — without one the
            broadcast goes to your whole list and there is nothing to remove them from.</p>
    <?php elseif ($pending > 0): ?>
        <form method="post" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="kit_backfill">
            <button class="btn btn-primary" type="submit">Push <?= $pending ?> confirmed member<?= $pending === 1 ? '' : 's' ?> to Kit</button>
        </form>
        <p class="sub">Up to 100 at a time. Anyone who has unsubscribed is skipped.</p>
    <?php else: ?>
        <p class="sub">Everyone confirmed is already on the list.</p>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if (!$members): ?>
    <div class="empty">No members yet. They sign up at <a href="/signup.php">/signup.php</a>.</div>
<?php else: ?>
<table>
    <thead><tr><th>Member</th><th>Status</th><th>Plan / Sub</th><th>List</th><th>Refs</th><th>Joined</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($members as $m): ?>
        <tr>
            <td><strong><?= e($m['username']) ?></strong><br><span class="sub"><?= e($m['email']) ?></span><br><span class="sub">code <?= e($m['affiliate_code']) ?></span></td>
            <td>
                <form method="post" class="inline"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                    <button class="btn btn-sm" type="submit"><?= $m['status']==='active' ? '🟢 active' : '⚪ suspended' ?></button>
                </form>
            </td>
            <td>
                <form method="post" class="inline-form"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="set_plan"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                    <select name="plan_id">
                        <option value="">— no plan —</option>
                        <?php foreach ($plans as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"<?= (int)$m['plan_id']===(int)$p['id']?' selected':'' ?>><?= e($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sub_status">
                        <?php foreach (['none','trialing','active','past_due','canceled'] as $s): ?>
                            <option value="<?= $s ?>"<?= $m['sub_status']===$s?' selected':'' ?>><?= $s ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-sm btn-primary" type="submit">Save</button>
                </form>
            </td>
            <td><?php
                if (!$mailCols) {
                    echo '<span class="sub">—</span>';
                } elseif ($m['email_optout_at'] !== null) {
                    echo '<span class="sub" title="Unsubscribed ' . e((string)$m['email_optout_at']) . '">unsubscribed</span>';
                } elseif ($m['email_paused_at'] !== null) {
                    echo '<span class="sub" title="Paused ' . e((string)$m['email_paused_at']) . '">paused</span>';
                } elseif ($m['kit_synced_at'] !== null) {
                    echo e((string)($m['kit_status'] ?: 'on list'));
                } elseif (($m['email_verified_at'] ?? null) === null) {
                    echo '<span class="sub">unconfirmed</span>';
                } else {
                    echo '<span class="sub">not pushed</span>';
                }
            ?></td>
            <td><?= (int)$m['refs'] ?></td>
            <td><?= e(date('M j, Y', strtotime($m['created_at']))) ?></td>
            <td>
                <form method="post" class="inline"
                      onsubmit="return confirm('Delete <?= e(addslashes($m['username'])) ?> permanently?\n\nTheir saved searches, collection and referrals go too. This cannot be undone.')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
layout_footer();
