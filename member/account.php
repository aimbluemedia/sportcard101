<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use SportCard101\Auth;
use SportCard101\MailList;

Auth::requireMember();
Auth::refresh($pdo);

$uid = Auth::userId();

MailList::ensureColumns($pdo);

// --- email preferences ---------------------------------------------------
$mailAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';
if (in_array($mailAction, ['pause', 'resume', 'unsubscribe'], true)) {
    csrf_verify();
    $row = $pdo->prepare('SELECT email FROM users WHERE id = ?');
    $row->execute([$uid]);
    $addr = (string) ($row->fetchColumn() ?: '');

    if ($mailAction === 'pause') {
        [$ok, $msg] = MailList::pause($pdo, $uid, $addr);
        // Paused locally either way, so the member is told the truth about
        // their own state rather than shown a third party's error.
        flash('success', $ok
            ? 'Emails paused. Turn them back on here whenever you like.'
            : 'Emails paused. One step is still catching up on our side.');
    } elseif ($mailAction === 'resume') {
        [$ok, $msg] = MailList::resume($pdo, $uid, $addr);
        flash($ok ? 'success' : 'error', $ok ? 'Emails are back on.' : $msg);
    } else {
        [$ok, $msg] = MailList::unsubscribe($pdo, $uid, $addr);
        // Unsubscribed locally whatever Kit said -- see MailList::unsubscribe.
        // Reporting a failure here would be false and alarming: we have
        // already stopped mailing them.
        flash('success', $ok
            ? 'Done — you will not get any more SportCard101 emails.'
            : 'You are unsubscribed. One step is still catching up on our side; nothing further will be sent.');
    }
    redirect('/member/account.php#email');
}

$mail    = MailList::status($pdo, $uid);
$canPause = SportCard101\Kit::canPause(kit_config($config['kit'] ?? []));
$me  = $pdo->prepare('SELECT u.*, p.name AS plan_name FROM users u LEFT JOIN plans p ON p.id = u.plan_id WHERE u.id = ?');
$me->execute([$uid]);
$user = $me->fetch();

// Affiliate stats.
$refCount = $pdo->prepare('SELECT COUNT(*) FROM referrals WHERE affiliate_user_id = ?');
$refCount->execute([$uid]);
$referrals = (int)$refCount->fetchColumn();

$plans = $pdo->query('SELECT * FROM plans WHERE is_active = 1 AND price_cents > 0 ORDER BY sort, price_cents')->fetchAll();
$base  = setting('site_url', 'https://sportcard101.com');
$refLink = rtrim($base, '/') . '/signup.php?ref=' . urlencode((string)$user['affiliate_code']);

layout_header('Account', 'member');
?>
<h1>Your account</h1>

<div class="cards-2">
    <section class="panel">
        <div class="panel-head"><h2>Subscription</h2></div>
        <p><strong>Plan:</strong> <?= e($user['plan_name'] ?: 'Free') ?></p>
        <p><strong>Status:</strong> <span class="verdict verdict-<?= Auth::isPro() ? 'buy' : 'pass' ?>"><?= e(strtoupper($user['sub_status'])) ?></span></p>
        <?php if (!Auth::isPro()): ?>
            <h3>Upgrade to Pro</h3>
            <?php foreach ($plans as $p): ?>
                <div class="mini-deal">
                    <span class="mini-title"><?= e($p['name']) ?> — <?= money_cents((int)$p['price_cents']) ?>/<?= e($p['bill_interval']) ?></span>
                    <!-- Stripe Checkout wires in here (stripe_price_id: <?= e($p['stripe_price_id'] ?: 'not set') ?>) -->
                    <a class="btn btn-primary btn-sm" href="#" onclick="alert('Stripe checkout connects here once your keys are added.');return false;">Upgrade</a>
                </div>
            <?php endforeach; ?>
            <p class="sub" style="margin-top:8px">Billing connects to Stripe — add your keys to go live.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>Refer & earn 💸</h2></div>
        <p class="sub">Share your link. When someone joins, it's tracked to you.</p>
        <p><strong>Your code:</strong> <code><?= e($user['affiliate_code']) ?></code></p>
        <input class="copy-field" value="<?= e($refLink) ?>" readonly onclick="this.select()">
        <p class="sub" style="margin-top:8px"><strong><?= $referrals ?></strong> referral<?= $referrals === 1 ? '' : 's' ?> so far.</p>
    </section>
</div>

<section class="panel" id="email">
    <div class="panel-head"><h2>Email preferences</h2></div>
    <?php if ($mail['optout']): ?>
        <p class="mail-off"><strong>You are unsubscribed.</strong> We are not sending you deal alerts or any other
            SportCard101 email.</p>
        <p class="sub">Your account still works exactly as before — every deal is on
            <a href="/member/alerts.php">Deal Alerts</a> whenever you want to look.</p>
        <p class="sub">Want them back? Email us and we will send a fresh opt-in link. We cannot switch it back on
            for you from here: once you unsubscribe, it takes your own say-so to resume.</p>

    <?php elseif ($mail['paused']): ?>
        <p class="mail-off"><strong>Your emails are paused.</strong> Nothing is being sent, and you are still
            on the list.</p>
        <form method="post" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resume">
            <button class="btn btn-primary" type="submit">Start emails again</button>
        </form>
        <p class="sub" style="margin-top:10px">Deals keep piling up on
            <a href="/member/alerts.php">Deal Alerts</a> while you are paused.</p>

    <?php else: ?>
        <p>Deal alerts go to <strong><?= e($user['email']) ?></strong>.</p>
        <?php if ($canPause): ?>
            <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="pause">
                <button class="btn" type="submit">Pause emails</button>
            </form>
            <p class="sub" style="margin-top:8px">Pausing stops every email and can be undone here any time.</p>
        <?php endif; ?>
        <details class="mail-unsub">
            <summary>Or unsubscribe permanently</summary>
            <div class="mail-unsub-body">
                <p>This stops every SportCard101 email, including deal alerts.</p>
                <p class="sub"><strong>It cannot be undone from this page.</strong> Turning it back on means
                    opting in again from scratch<?= $canPause ? ' — pause above if you only want a break' : '' ?>.</p>
                <p class="sub">Your membership and your access to <a href="/member/alerts.php">Deal Alerts</a>
                    are not affected.</p>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unsubscribe">
                    <button class="btn btn-danger" type="submit">Yes, unsubscribe me</button>
                </form>
            </div>
        </details>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><h2>Profile</h2></div>
    <p><strong>Username:</strong> <?= e($user['username']) ?> · <strong>Email:</strong> <?= e($user['email']) ?></p>
    <p><a class="btn" href="/logout.php">Log out</a></p>
</section>
<?php
layout_footer();
