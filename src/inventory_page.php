<?php
declare(strict_types=1);

/**
 * Shared "My Collection" page — included by member/inventory.php (member
 * layout) and superadmin/mycards.php (admin layout). The caller must set:
 *   $INV_OWNER int    the user whose collection is shown (always the viewer)
 *   $INV_AREA  string 'member' | 'admin'   (layout chrome)
 *   $INV_SELF  string this page's URL, for form posts and redirects
 * Collections are strictly per-owner — no cross-user access here.
 */

use SportCard101\Inventory;

Inventory::ensureTables($pdo);

$SPORTS = card_sports();
$GRADE_NUMS = card_grade_nums();

// ---- Actions ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $numOrNull = fn ($k) => ($_POST[$k] ?? '') === '' ? null : round((float)$_POST[$k], 2);
    $strOrNull = fn ($k) => trim((string)($_POST[$k] ?? '')) ?: null;

    if ($action === 'add' || $action === 'update') {
        $name = trim((string)($_POST['card_name'] ?? ''));
        if ($name === '') {
            flash('error', 'Card name is required.');
            redirect($INV_SELF);
        }
        [$cardKey, $baseKey] = Inventory::keysFor($name);
        $company = in_array($_POST['grade_company'] ?? 'PSA', Inventory::COMPANIES, true) ? (string)$_POST['grade_company'] : 'PSA';
        $status  = isset(Inventory::STATUSES[$_POST['status'] ?? '']) ? (string)$_POST['status'] : 'GRADED';
        $vals = [
            mb_substr($name, 0, 250),
            isset($SPORTS[$_POST['sport'] ?? '']) ? (string)$_POST['sport'] : null,
            $strOrNull('year'), $strOrNull('set_name'), $strOrNull('player'),
            $strOrNull('card_number'), $strOrNull('parallel'),
            $company,
            $company === 'RAW' ? null : (in_array($_POST['grade'] ?? '', $GRADE_NUMS, true) ? (string)$_POST['grade'] : null),
            $strOrNull('cert_number'),
            max(0.0, (float)($_POST['card_cost'] ?? 0)),
            max(0.0, (float)($_POST['ship_cost'] ?? 0)),
            $strOrNull('purchase_source'),
            $strOrNull('purchased_at') ?: date('Y-m-d'),
            $status,
            $strOrNull('location'), $strOrNull('image_url'),
            $strOrNull('notes') !== null ? mb_substr((string)$strOrNull('notes'), 0, 1000) : null,
            $cardKey, $baseKey,
        ];
        if ($action === 'add') {
            $pdo->prepare(
                'INSERT INTO inventory (user_id, card_name, sport, year, set_name, player, card_number, parallel,
                    grade_company, grade, cert_number, card_cost, ship_cost, purchase_source, purchased_at, status,
                    location, image_url, notes, card_key, base_key)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([$INV_OWNER, ...$vals]);
            flash('success', 'Card added to your collection.');
        } else {
            $pdo->prepare(
                'UPDATE inventory SET card_name=?, sport=?, year=?, set_name=?, player=?, card_number=?, parallel=?,
                    grade_company=?, grade=?, cert_number=?, card_cost=?, ship_cost=?, purchase_source=?, purchased_at=?,
                    status=?, location=?, image_url=?, notes=?, card_key=?, base_key=?
                 WHERE id=? AND user_id=?'
            )->execute([...$vals, $id, $INV_OWNER]);
            flash('success', 'Card updated.');
        }
    } elseif ($action === 'to_grader') {
        $pdo->prepare("UPDATE inventory SET status='AT_GRADER' WHERE id=? AND user_id=? AND status='RAW'")->execute([$id, $INV_OWNER]);
        flash('success', 'Marked as sent to the grader. 🤞');
    } elseif ($action === 'graded') {
        $grade = in_array($_POST['grade'] ?? '', $GRADE_NUMS, true) ? (string)$_POST['grade'] : null;
        $pdo->prepare("UPDATE inventory SET status='GRADED', grade=COALESCE(?, grade) WHERE id=? AND user_id=? AND status='AT_GRADER'")
            ->execute([$grade, $id, $INV_OWNER]);
        flash('success', 'Back from grading — congrats on the slab.');
    } elseif ($action === 'listed') {
        $price = $numOrNull('list_price');
        $pdo->prepare("UPDATE inventory SET status='LISTED', list_price=?, listed_at=CURDATE() WHERE id=? AND user_id=? AND status IN ('RAW','GRADED')")
            ->execute([$price, $id, $INV_OWNER]);
        flash('success', 'Marked as listed.');
    } elseif ($action === 'sold') {
        $price = $numOrNull('sold_price');
        if ($price === null || $price <= 0) {
            flash('error', 'Enter the sale price.');
        } else {
            $pdo->prepare("UPDATE inventory SET status='SOLD', sold_price=?, sold_fees=?, sold_ship=?, sold_at=COALESCE(?, CURDATE())
                           WHERE id=? AND user_id=? AND status <> 'SOLD'")
                ->execute([$price, $numOrNull('sold_fees'), $numOrNull('sold_ship'), $strOrNull('sold_at'), $id, $INV_OWNER]);
            flash('success', 'Sold — P&L updated. 🎉');
        }
    } elseif ($action === 'delete') {
        $pdo->prepare('DELETE FROM inventory WHERE id=? AND user_id=?')->execute([$id, $INV_OWNER]);
        flash('success', 'Card removed.');
    }
    redirect($INV_SELF);
}

// ---- Data ------------------------------------------------------------------
$statusFilter = isset(Inventory::STATUSES[$_GET['status'] ?? '']) ? (string)$_GET['status'] : 'all';
$editing = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM inventory WHERE id=? AND user_id=?');
    $stmt->execute([(int)$_GET['edit'], $INV_OWNER]);
    $editing = $stmt->fetch() ?: null;
}

$stmt = $pdo->prepare(
    'SELECT * FROM inventory WHERE user_id = ?' .
    ($statusFilter !== 'all' ? ' AND status = ' . $pdo->quote($statusFilter) : '') .
    " ORDER BY status='SOLD', created_at DESC LIMIT 500"
);
$stmt->execute([$INV_OWNER]);
$rows = Inventory::value($pdo, $stmt->fetchAll());
$pf   = Inventory::portfolio($rows);

$fv = fn (string $k, string $d = '') => e((string)($editing[$k] ?? $d));

/**
 * A profit figure, as [css class, text]. Zero is deliberately neutral --
 * colouring "$0.00" green reads as a gain when nothing has happened.
 * @return array{0:string,1:string}
 */
$pnl = static function (float $v): array {
    if (abs($v) < 0.005) {
        return ['', '$0.00'];
    }
    return [$v > 0 ? 'pos' : 'neg', ($v > 0 ? '+' : '−') . '$' . number_format(abs($v), 2)];
};

layout_header('My Collection', $INV_AREA);
?>
<h1>🗃️ My Collection</h1>
<p class="sub">Your cards, costs, and sales — valued live against SportCard101's sold-comp database. Quick-add takes 10 seconds; details can come later.</p>

<?php
[$unCls, $unTxt] = $pnl((float) $pf['unrealized']);
[$reCls, $reTxt] = $pnl((float) $pf['realized']);
?>
<section class="inv-stats">
    <div class="inv-stat">
        <span class="inv-stat-label">Active cards</span>
        <span class="inv-stat-value"><?= (int) $pf['active'] ?></span>
        <span class="inv-stat-sub">in hand</span>
    </div>
    <div class="inv-stat">
        <span class="inv-stat-label">Invested</span>
        <span class="inv-stat-value">$<?= number_format($pf['invested'], 2) ?></span>
        <span class="inv-stat-sub">card + shipping</span>
    </div>
    <div class="inv-stat">
        <span class="inv-stat-label">Estimated value</span>
        <span class="inv-stat-value<?= $pf['valued'] ? '' : ' none' ?>"><?= $pf['valued'] ? '$' . number_format($pf['est'], 2) : '—' ?></span>
        <span class="inv-stat-sub"><?= (int) $pf['valued'] ?> of <?= (int) $pf['active'] ?> valued</span>
    </div>
    <div class="inv-stat">
        <span class="inv-stat-label">Unrealized P&amp;L</span>
        <span class="inv-stat-value <?= $pf['valued'] ? $unCls : 'none' ?>"><?= $pf['valued'] ? e($unTxt) : '—' ?></span>
        <span class="inv-stat-sub">valued cards only</span>
    </div>
    <div class="inv-stat">
        <span class="inv-stat-label">Realized P&amp;L</span>
        <span class="inv-stat-value <?= e($reCls) ?>"><?= e($reTxt) ?></span>
        <span class="inv-stat-sub"><?= (int) $pf['sold'] ?> sold</span>
    </div>
</section>
<p class="inv-note">
    Valuations use the median of real tracked auction sales over 90 days for your exact card and
    grade — PSA-graded cards only for now. <strong>—</strong> means the market has not produced
    enough sales yet; the database grows every 30 minutes.
</p>

<section class="card inv-add">
    <div class="inv-add-head">
        <h2><?= $editing ? 'Edit card' : 'Add a card' ?></h2>
        <span class="inv-add-hint"><?= $editing ? 'Change anything and save.' : 'Name is all you need — the rest can wait.' ?></span>
    </div>
    <form method="post"><?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $editing ? 'update' : 'add' ?>">
        <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>

        <div class="inv-row">
            <input class="inv-name" name="card_name" placeholder="2018 Prizm Luka Dončić Rookie #280 Silver" value="<?= $fv('card_name') ?>" required>
            <input class="inv-money" name="card_cost" type="number" step="0.01" min="0" placeholder="card $" value="<?= $fv('card_cost') ?>">
            <input class="inv-money" name="ship_cost" type="number" step="0.01" min="0" placeholder="ship $" value="<?= $fv('ship_cost') ?>">
            <select name="status">
                <?php foreach (Inventory::STATUSES as $k => $label): if ($k === 'SOLD' && !$editing) continue; ?>
                    <option value="<?= e($k) ?>"<?= ($editing['status'] ?? 'GRADED') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit"><?= $editing ? 'Save card' : 'Add card' ?></button>
            <?php if ($editing): ?><a class="btn" href="<?= e($INV_SELF) ?>">Cancel</a><?php endif; ?>
        </div>

        <details class="inv-more"<?= $editing ? ' open' : '' ?>>
            <summary>More details — all optional</summary>
            <div class="inv-grid">
                <div><label>Sport</label><select name="sport"><option value="">—</option>
                    <?php foreach ($SPORTS as $k => $m): ?><option value="<?= e($k) ?>"<?= ($editing['sport'] ?? '') === $k ? ' selected' : '' ?>><?= e($m['emoji'] . ' ' . $m['label']) ?></option><?php endforeach; ?>
                </select></div>
                <div><label>Year</label><input name="year" value="<?= $fv('year') ?>" placeholder="2018"></div>
                <div><label>Set / brand</label><input name="set_name" value="<?= $fv('set_name') ?>" placeholder="Panini Prizm"></div>
                <div><label>Player</label><input name="player" value="<?= $fv('player') ?>" placeholder="Luka Dončić"></div>
                <div><label>Card #</label><input name="card_number" value="<?= $fv('card_number') ?>" placeholder="#280"></div>
                <div><label>Parallel / variation</label><input name="parallel" value="<?= $fv('parallel') ?>" placeholder="Silver"></div>
                <div><label>Grading company</label><select name="grade_company">
                    <?php foreach (Inventory::COMPANIES as $c): ?><option value="<?= e($c) ?>"<?= ($editing['grade_company'] ?? 'PSA') === $c ? ' selected' : '' ?>><?= e($c === 'RAW' ? 'Raw (ungraded)' : $c) ?></option><?php endforeach; ?>
                </select></div>
                <div><label>Grade</label><select name="grade"><option value="">—</option>
                    <?php foreach ($GRADE_NUMS as $g): ?><option value="<?= e($g) ?>"<?= ($editing['grade'] ?? '') === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
                </select></div>
                <div><label>Cert number</label><input name="cert_number" value="<?= $fv('cert_number') ?>" placeholder="71984062"></div>
                <div><label>Purchase source</label><input name="purchase_source" value="<?= $fv('purchase_source') ?>" placeholder="eBay / card show"></div>
                <div><label>Purchase date</label><input name="purchased_at" type="date" value="<?= $fv('purchased_at', date('Y-m-d')) ?>"></div>
                <div><label>Storage location</label><input name="location" value="<?= $fv('location') ?>" placeholder="Box 3, row 2"></div>
                <div class="inv-span"><label>Photo URL</label><input name="image_url" value="<?= $fv('image_url') ?>" placeholder="https://…"></div>
                <div class="inv-span"><label>Notes</label><input name="notes" value="<?= $fv('notes') ?>" placeholder="corner ding top-left"></div>
            </div>
        </details>
    </form>
</section>

<form method="get" action="<?= e($INV_SELF) ?>" class="searchbar inv-filter">
    <select name="status" onchange="this.form.submit()">
        <option value="all">All statuses</option>
        <?php foreach (Inventory::STATUSES as $k => $label): ?>
            <option value="<?= e($k) ?>"<?= $statusFilter === $k ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>
</form>

<?php
$activeRows = array_values(array_filter($rows, fn ($r) => $r['status'] !== 'SOLD'));
$soldRows   = array_values(array_filter($rows, fn ($r) => $r['status'] === 'SOLD'));
?>
<?php if (!$rows): ?>
    <div class="empty inv-empty">
        <strong>No cards yet.</strong>
        <span>Add your first one above — paste the card name and you are done. Costs, grade and
              photos can follow whenever you have them.</span>
    </div>
<?php endif; ?>

<?php if ($activeRows): ?>
<section class="card inv-table-card">
    <h2>📦 My cards (<?= count($activeRows) ?>)</h2>
    <div class="inv-scroll"><table class="inv-table">
        <tr><th class="inv-col-card">Card</th><th>Grade</th><th>All-in cost</th><th>Est. value</th><th>Paper P&amp;L</th><th>Status</th><th>Actions</th></tr>
        <?php foreach ($activeRows as $r):
            $allIn  = Inventory::allIn($r);
            $unreal = $r['live_value'] !== null ? (float)$r['live_value'] - $allIn : null; ?>
        <tr>
            <td><strong><?= e((string)$r['card_name']) ?></strong>
                <?php if ($r['location']): ?><br><small class="dim">📍 <?= e((string)$r['location']) ?></small><?php endif; ?></td>
            <td class="nw"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
            <td><span class="nw">$<?= number_format($allIn, 2) ?></span>
                <br><small class="dim"><span class="nw">$<?= number_format((float)$r['card_cost'], 2) ?></span>
                + <span class="nw">$<?= number_format((float)$r['ship_cost'], 2) ?> ship</span></small></td>
            <td><?php if ($r['live_value'] !== null): ?>
                    <strong class="nw">$<?= number_format((float)$r['live_value'], 2) ?></strong>
                    <small class="dim nw">(<?= (int)$r['live_comp_count'] ?> sales)</small><br>
                    <small><a class="nw" href="<?= e(ebay_sold_link((string)$r['card_name'])) ?>" target="_blank" rel="noopener">sold prices ›</a></small>
                <?php else: ?><span class="dim">not enough sales yet</span><?php endif; ?></td>
            <td class="nw"><?php if ($unreal !== null): [$uc, $ut] = $pnl($unreal); ?>
                    <strong class="inv-pnl <?= e($uc) ?>"><?= e($ut) ?></strong>
                <?php else: ?><span class="dim">—</span><?php endif; ?></td>
            <td class="nw"><?= e(Inventory::STATUSES[$r['status']] ?? $r['status']) ?><?= $r['status'] === 'LISTED' && $r['list_price'] !== null ? '<br><small class="dim">@ $' . number_format((float)$r['list_price'], 2) . '</small>' : '' ?></td>
            <td class="inv-actions">
                <div class="inv-act-row">
                    <?php if ($r['status'] === 'RAW'): ?>
                        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="to_grader"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit">Sent to grader</button></form>
                    <?php elseif ($r['status'] === 'AT_GRADER'): ?>
                        <form method="post" class="inline inv-inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="graded"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <select name="grade" class="inv-w-grade"><option value="">grade</option><?php foreach ($GRADE_NUMS as $g): ?><option value="<?= e($g) ?>"><?= e($g) ?></option><?php endforeach; ?></select>
                            <button class="btn btn-sm" type="submit">Came back</button></form>
                    <?php endif; ?>
                    <a class="btn btn-sm" href="<?= e($INV_SELF) ?>?edit=<?= (int)$r['id'] ?>">Edit</a>
                    <form method="post" class="inline" onsubmit="return confirm('Remove this card?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit" title="Remove this card">✕</button></form>
                </div>

                <?php if (in_array($r['status'], ['RAW', 'GRADED'], true)): ?>
                <details class="inv-drop">
                    <summary>Mark listed</summary>
                    <form method="post" class="inv-drop-form"><?= csrf_field() ?><input type="hidden" name="action" value="listed"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <input name="list_price" type="number" step="0.01" min="0" placeholder="list $" class="inv-w-money">
                        <button class="btn btn-sm" type="submit">Listed</button>
                    </form>
                </details>
                <?php endif; ?>

                <details class="inv-drop">
                    <summary>Mark sold</summary>
                    <form method="post" class="inv-drop-form"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="sold"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <input name="sold_price" type="number" step="0.01" min="0.01" placeholder="sold $" class="inv-w-money" required>
                        <input name="sold_fees" type="number" step="0.01" min="0" placeholder="fees $" class="inv-w-money">
                        <input name="sold_ship" type="number" step="0.01" min="0" placeholder="ship $" class="inv-w-money">
                        <input name="sold_at" type="date" title="Sold date (blank = today)" class="inv-w-date">
                        <button class="btn btn-sm btn-primary" type="submit">Save sale</button>
                    </form>
                </details>
            </td>
        </tr>
        <?php endforeach; ?>
    </table></div>
</section>
<?php endif; ?>

<?php if ($soldRows):
    $soldProfit = 0.0;
    foreach ($soldRows as $r) { $soldProfit += Inventory::realized($r) ?? 0.0; } ?>
<?php [$spCls, $spTxt] = $pnl($soldProfit); ?>
<section class="card inv-table-card">
    <h2>✅ Sold (<?= count($soldRows) ?>)
        <small class="inv-h2-sub">— total profit:
        <strong class="inv-pnl <?= e($spCls) ?>"><?= e($spTxt) ?></strong></small></h2>
    <div class="inv-scroll"><table class="inv-table">
        <tr><th class="inv-col-card">Card</th><th>Grade</th><th>All-in cost</th><th>Sold $</th><th>Fees + ship</th><th>Sold date</th><th>Profit $</th><th></th></tr>
        <?php foreach ($soldRows as $r):
            $allIn    = Inventory::allIn($r);
            $realized = Inventory::realized($r);
            $deduct   = (float)($r['sold_fees'] ?? 0) + (float)($r['sold_ship'] ?? 0); ?>
        <tr>
            <td><strong><?= e((string)$r['card_name']) ?></strong></td>
            <td class="nw"><?= e($r['grade_company'] === 'RAW' ? 'Raw' : $r['grade_company'] . ' ' . (string)($r['grade'] ?? '?')) ?></td>
            <td class="nw">$<?= number_format($allIn, 2) ?></td>
            <td class="nw"><strong><?= $r['sold_price'] !== null ? '$' . number_format((float)$r['sold_price'], 2) : '—' ?></strong></td>
            <td class="nw"><?= $deduct > 0 ? '−$' . number_format($deduct, 2) : '$0.00' ?></td>
            <td class="nw"><?= $r['sold_at'] !== null ? e(date('M j, Y', strtotime((string)$r['sold_at']))) : '—' ?></td>
            <td class="nw"><?php if ($realized !== null): [$rc, $rt] = $pnl($realized); ?>
                    <strong class="inv-pnl inv-pnl-lg <?= e($rc) ?>"><?= e($rt) ?></strong>
                <?php else: ?><span class="dim">—</span><?php endif; ?></td>
            <td><div class="inv-act-row">
                <a class="btn btn-sm" href="<?= e($INV_SELF) ?>?edit=<?= (int)$r['id'] ?>">Edit</a>
                <form method="post" class="inline" onsubmit="return confirm('Remove this card?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm" type="submit">✕</button></form>
            </div></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
</section>
<?php endif; ?>
<?php
layout_footer();
