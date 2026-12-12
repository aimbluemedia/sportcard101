<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';

use SportCard101\Auth;
use SportCard101\SignupGuard;
use SportCard101\EmailVerify;

if (Auth::check()) {
    redirect('/member/');
}

EmailVerify::ensureColumns($pdo);

$ref  = isset($_GET['ref']) ? preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$_GET['ref'])) : null;
$error = null;

/*
 * ?plan=<slug> from the pricing buttons. Resolve it to a real active plan and
 * remember WHICH plan they came for — but never grant entitlement from a URL.
 * sub_status stays 'none', and Auth::isPro() reads sub_status, not plan_id, so
 * /signup.php?plan=pro cannot hand anybody a paid account.
 */
$planSlug = isset($_GET['plan']) ? (string) $_GET['plan'] : (string) ($_POST['plan'] ?? '');
$plan = null;
if ($planSlug !== '') {
    $ps = $pdo->prepare('SELECT id, slug, name, price_cents, bill_interval FROM plans WHERE slug = ? AND is_active = 1 LIMIT 1');
    $ps->execute([$planSlug]);
    $plan = $ps->fetch() ?: null;
}

// The homepage hero captures an email first, then sends it here as ?email=.
// Keep it (and anything retyped after a failed submit) in the field.
$emailPrefill = trim((string)($_GET['email'] ?? ''));
if ($emailPrefill !== '' && !filter_var($emailPrefill, FILTER_VALIDATE_EMAIL)) {
    $emailPrefill = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    // Spam defences, before any work is done.
    $ip = SignupGuard::clientIp();
    if (SignupGuard::trapped($_POST)) {
        // A hidden field only an automated filler would complete. Say nothing
        // useful back: a bot that learns which field gave it away just stops
        // filling that one.
        $error = 'Something went wrong. Please try again.';
    } elseif (SignupGuard::tooMany($pdo, $ip)) {
        $error = 'Too many signups from this connection in the last hour. Please try again later.';
    } else {
    SignupGuard::record($pdo, $ip);
    $username = trim((string)($_POST['username'] ?? ''));
    $email    = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $emailPrefill = $email;
    $ref      = ($_POST['ref'] ?? '') !== '' ? preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$_POST['ref'])) : null;

    if ($username === '' || $email === '' || strlen($password) < 8) {
        $error = 'Pick a username, a valid email, and a password of at least 8 characters.';
    } else {
        // Validate referral code (must belong to a real member).
        $referredBy = null;
        if ($ref) {
            $s = $pdo->prepare('SELECT affiliate_code FROM users WHERE affiliate_code = ? LIMIT 1');
            $s->execute([$ref]);
            $referredBy = $s->fetchColumn() ?: null;
        }

        [$id, $err] = Auth::create($pdo, $username, $email, $password, 'member', $referredBy ?: null);
        if ($err) {
            $error = $err;
        } else {
            // Record the referral for the affiliate.
            if ($referredBy) {
                $aff = $pdo->prepare('SELECT id FROM users WHERE affiliate_code = ?');
                $aff->execute([$referredBy]);
                if ($affId = $aff->fetchColumn()) {
                    $pdo->prepare('INSERT INTO referrals (affiliate_user_id, referred_user_id) VALUES (?, ?)')
                        ->execute([(int)$affId, $id]);
                }
            }
            // Remember the plan they picked, without granting it.
            if ($plan) {
                $pdo->prepare('UPDATE users SET plan_id = ? WHERE id = ?')
                    ->execute([(int) $plan['id'], $id]);
            }

            // No auto-login any more: the address has to be confirmed first.
            // That is the whole point - a bot can fill a form, but it cannot
            // read mail at an address it does not own.
            $sent = EmailVerify::issue($pdo, (int) $id, $email, $username);

            if ($plan && (int) $plan['price_cents'] > 0) {
                $_SESSION['pending_plan'] = $plan['slug'];
            }
            flash(
                $sent ? 'success' : 'info',
                $sent
                    ? 'Account created. Check ' . $email . ' for the link that confirms it.'
                    : 'Account created, but the confirmation email could not be sent. Request a new one below.'
            );
            redirect('/verify.php');
        }
    }
    }
}

layout_header('Join', 'public');
?>
<div class="auth-wrap">
    <h1>Create your <?= $plan && (int) $plan['price_cents'] > 0 ? 'account' : 'free account' ?></h1>
    <p class="sub">
        <?php if ($plan && (int) $plan['price_cents'] > 0): ?>
            You picked <strong><?= e($plan['name']) ?></strong> — <?= e(money_cents((int) $plan['price_cents'])) ?>/<?= e($plan['bill_interval'] ?? 'month') ?>.
            Create the account first; you'll set up payment next.
        <?php else: ?>
            Start learning and see today's AI-scored deals.
        <?php endif; ?>
    </p>
    <div class="card">
        <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="ref" value="<?= e($ref ?? '') ?>">
            <input type="hidden" name="plan" value="<?= e($plan['slug'] ?? '') ?>">
            <?= \SportCard101\SignupGuard::trapField() ?>
            <label for="username">Username</label>
            <input id="username" name="username" autocomplete="username" required>
            <label for="email">Email</label>
            <input id="email" name="email" type="email" autocomplete="email" value="<?= e($emailPrefill) ?>" required>
            <label for="password">Password <small>(8+ characters)</small></label>
            <input id="password" name="password" type="password" autocomplete="new-password" required>
            <?php if ($ref): ?><p class="sub" style="margin-top:10px">Referred by <strong><?= e($ref) ?></strong> 🎉</p><?php endif; ?>
            <button class="btn btn-primary" style="width:100%;margin-top:18px" type="submit">Create account</button>
        </form>
        <p class="sub" style="text-align:center;margin-top:16px">Already a member? <a href="/login.php">Log in</a></p>
    </div>
</div>
<?php
layout_footer();
