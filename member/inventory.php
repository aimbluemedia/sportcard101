<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use SportCard101\Auth;

Auth::requireMember();
Auth::refresh($pdo);

// Pro only.
//
// The gate lives here rather than in src/inventory_page.php because that file
// is shared with superadmin/mycards.php, and an admin must keep their own
// collection whatever plan the account is on.
if (!Auth::isPro()) {
    layout_header('My Collection', 'member');
    ?>
    <h1>🗃️ My Collection</h1>
    <p class="sub">What you paid, what it is worth today, and what you made when it sold.</p>

    <section class="locked">
        <span class="locked-badge">🔒 Pro feature</span>
        <h2>Your portfolio, valued for you</h2>
        <p class="locked-lead">
            Add a card in about ten seconds. SportCard101 values it against the median of real
            tracked auction sales for that exact card and grade — not an asking price — and keeps
            the number current as the sold-comp database grows every 30 minutes.
        </p>
        <ul class="locked-list">
            <li><strong>Cost basis</strong><span>Card and shipping in one running total</span></li>
            <li><strong>Live valuation</strong><span>90-day sold-comp median for your exact grade</span></li>
            <li><strong>Unrealized P&amp;L</strong><span>Where you stand before you sell</span></li>
            <li><strong>Realized P&amp;L</strong><span>Booked profit once a card sells</span></li>
            <li><strong>Full card record</strong><span>Grade, cert, source, storage, photos, notes</span></li>
        </ul>
        <a class="btn btn-primary btn-lg" href="/member/account.php">Upgrade to Pro →</a>
        <p class="locked-foot">Your free account keeps its deal alerts and the AI deal board.</p>
    </section>
    <?php
    layout_footer();
    return;
}

// Members manage their own collection only.
$INV_OWNER = Auth::userId();
$INV_AREA  = 'member';
$INV_SELF  = '/member/inventory.php';

require __DIR__ . '/../src/inventory_page.php';
