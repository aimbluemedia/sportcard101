<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use SportCard101\Auth;
use SportCard101\Kit;
use SportCard101\MailList;

Auth::requireMember();
Auth::refresh($pdo);

MailList::ensureColumns($pdo);
$mail     = MailList::status($pdo, Auth::userId());
$canPause = Kit::canPause(kit_config($config['kit'] ?? []));

// Top deals preview.
$live  = sql_still_live('l');   // ended auctions must not sit on the board
$deals = $pdo->query(
    "SELECT l.*, s.label AS search_label FROM listings l
     JOIN searches s ON s.id = l.search_id
     WHERE l.is_deal = 1 AND {$live}
     ORDER BY (l.ai_verdict='BUY') DESC, l.ai_hidden_gem DESC, l.discount_pct DESC
     LIMIT 3"
)->fetchAll();

$modules = $pdo->query(
    'SELECT * FROM content_modules WHERE is_published = 1 ORDER BY sort, id LIMIT 4'
)->fetchAll();

$isPro = Auth::isPro();

layout_header('Dashboard', 'member');
?>
<h1>Welcome back, <?= e(Auth::username()) ?> 👋</h1>
<p class="sub">
    <?php if ($isPro): ?>
        You're on a <strong>Pro</strong> plan — full AI deal engine unlocked.
    <?php else: ?>
        You're on the <strong>Free</strong> plan. <a href="/member/account.php">Upgrade to Pro</a> for the full AI deal engine and all lessons.
    <?php endif; ?>
</p>

<?php /* Right where they land. Someone who wants out should not have to
         hunt for it, and burying it is what gets mail marked as spam. */ ?>
<section class="panel mail-bar">
    <?php if ($mail['optout']): ?>
        <div class="mail-bar-text">
            <strong>Your emails are off.</strong>
            <span class="sub">You are unsubscribed — nothing is being sent.</span>
        </div>
        <a class="btn btn-sm" href="/member/account.php#email">Details</a>
    <?php elseif ($mail['paused']): ?>
        <div class="mail-bar-text">
            <strong>Your emails are paused.</strong>
            <span class="sub">Nothing is being sent until you turn them back on.</span>
        </div>
        <form method="post" action="/member/account.php" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resume">
            <button class="btn btn-sm btn-primary" type="submit">Start emails again</button>
        </form>
    <?php else: ?>
        <div class="mail-bar-text">
            <strong>📬 Deal alert emails are on.</strong>
            <span class="sub">Every pick also lands on <a href="/member/alerts.php">Deal Alerts</a>.</span>
        </div>
        <?php if ($canPause): ?>
            <form method="post" action="/member/account.php" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="pause">
                <button class="btn btn-sm" type="submit">Pause emails</button>
            </form>
        <?php endif; ?>
        <a class="btn btn-sm" href="/member/account.php#email">Unsubscribe</a>
    <?php endif; ?>
</section>

<div class="cards-2">
    <section class="panel">
        <div class="panel-head"><h2>🔥 Top AI deals</h2><a href="/member/deals.php">View all →</a></div>
        <?php if (!$deals): ?>
            <p class="sub">No deals yet — check back soon.</p>
        <?php else: foreach ($deals as $d): ?>
            <div class="mini-deal">
                <span class="verdict verdict-<?= e(strtolower((string)($d['ai_verdict'] ?: 'watch'))) ?>"><?= e($d['ai_verdict'] ?: 'WATCH') ?></span>
                <span class="mini-title"><?= e($d['ai_card'] ?: $d['title']) ?></span>
                <span class="mini-price"><?= money((float)$d['price'], $d['currency']) ?></span>
            </div>
        <?php endforeach; endif; ?>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>🎓 Keep learning</h2><a href="/member/learn.php">All lessons →</a></div>
        <?php if (!$modules): ?>
            <p class="sub">Lessons are coming soon.</p>
        <?php else: foreach ($modules as $m): ?>
            <div class="mini-deal">
                <span class="mini-title"><?= e($m['title']) ?></span>
                <a class="btn btn-sm" href="/member/learn.php#m<?= (int)$m['id'] ?>">Open</a>
            </div>
        <?php endforeach; endif; ?>
    </section>
</div>
<?php
layout_footer();
