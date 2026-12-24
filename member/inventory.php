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
        <h2>Most collectors can't tell you if they're actually making money</h2>
        <p class="locked-lead">
            Not because they're careless — because the number is genuinely hard to see. You
            remember what you paid for a card. You don't remember the shipping, the grading, or
            what the platform took on the way out. So a sale <em>feels</em> like a win while the
            money says otherwise.
        </p>

        <figure class="locked-demo">
            <figcaption>A real-shaped example</figcaption>
            <table class="locked-math">
                <tr><th colspan="2" class="lm-head">What you put in</th></tr>
                <tr><td>Card</td><td>$420.00</td></tr>
                <tr><td>Shipping in</td><td>$12.50</td></tr>
                <tr class="lm-total"><td>Your real cost</td><td>$432.50</td></tr>

                <tr><th colspan="2" class="lm-head">What you got back</th></tr>
                <tr><td>Sold for</td><td>$470.00</td></tr>
                <tr><td>Selling fees <small>(say 13%)</small></td><td>−$61.10</td></tr>
                <tr><td>Shipping out</td><td>−$8.00</td></tr>
                <tr class="lm-total"><td>Actually received</td><td>$400.90</td></tr>
            </table>
            <p class="locked-verdict">
                Looks like <strong class="pos">+$50.00</strong>.
                Really <strong class="neg">−$31.60</strong>.
            </p>
            <p class="locked-demo-note">
                An $81.60 swing on one card — and nothing on the listing page would have told you.
            </p>
        </figure>

        <h3 class="locked-h3">What tracking actually changes</h3>
        <ul class="locked-list">
            <li><strong>You learn your real break-even</strong>
                <span>The number you have to clear to make a cent — fees and both legs of
                      shipping included. Price below it and you are paying someone to take
                      the card.</span></li>
            <li><strong>You notice when a card has run</strong>
                <span>Cards don't announce themselves. Yours are valued against the median of
                      real completed sales for that exact card and grade — not asking prices —
                      and re-checked as new sales land every 30 minutes. A card quietly up 60%
                      is a selling decision you can only make if you can see it.</span></li>
            <li><strong>You find out which buys actually worked</strong>
                <span>Booked profit across everything you've sold shows the pattern — which
                      players, sets and grades returned, and which ones you keep losing on.
                      That is the difference between collecting and buying well.</span></li>
            <li><strong>You stop guessing at tax time</strong>
                <span>If you sell with any regularity you need cost basis per card with dates.
                      Reconstructing it in April from old emails is miserable; having it already
                      is not.</span></li>
        </ul>

        <p class="locked-close">
            SportCard101 already tells you what's <em>worth buying</em>.
            This is the half that tells you whether it worked.
        </p>
        <a class="btn btn-primary btn-lg" href="/member/account.php">Upgrade to Pro →</a>
        <p class="locked-foot">
            Adding a card takes about ten seconds — paste the name, the rest can wait.
            Your free account keeps its deal alerts and the AI deal board either way.
        </p>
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
