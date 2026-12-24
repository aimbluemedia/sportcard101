<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';

use SportCard101\Auth;
use SportCard101\EmailVerify;
use SportCard101\MailList;
use SportCard101\SignupGuard;

EmailVerify::ensureColumns($pdo);
MailList::ensureColumns($pdo);

$done = false;
$error = null;
$notice = null;

// --- redeem a link -------------------------------------------------------
$token = (string) ($_GET['token'] ?? '');
if ($token !== '') {
    $u = EmailVerify::verify($pdo, $token);
    if ($u) {
        Auth::login($pdo, (int) $u['id']);   // straight in, no second password prompt

        // THIS is where the Kit list gets them, not signup.php. Confirming
        // the address is what makes it worth sending: it is a real inbox,
        // owned by the person who typed it. Pushing unconfirmed signups
        // would undo the verification step and pay Kit for addresses that
        // bounce.
        //
        // Swallowed on purpose. Kit being down must not leave someone who
        // clicked a valid link staring at an error instead of their account.
        try {
            MailList::subscribe($pdo, (int) $u['id'], (string) $u['email'], (string) ($u['username'] ?? ''));
        } catch (\Throwable $e) {
            try {
                set_setting('kit_last_error', date('M j, g:ia') . ' — signup push failed: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
        }

        // Signup stashed the plan they came for; pick it back up now.
        $pending = (string) ($_SESSION['pending_plan'] ?? '');
        unset($_SESSION['pending_plan']);
        if ($pending !== '') {
            flash('success', 'Email confirmed. Finish setting up your plan to unlock everything.');
            redirect('/member/account.php');
        }
        flash('success', 'Email confirmed — welcome to SportCard101.');
        redirect('/member/');
    }
    $error = 'That link is invalid or has expired. Enter your email below and we will send a fresh one.';
}

// --- resend --------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $login = trim((string) ($_POST['login'] ?? ''));
    $ip    = SignupGuard::clientIp();

    if (SignupGuard::trapped($_POST)) {
        $notice = 'If that account needs confirming, a new link is on its way.';
    } elseif (SignupGuard::tooMany($pdo, $ip)) {
        $error = 'Too many requests from this connection. Please try again later.';
    } else {
        SignupGuard::record($pdo, $ip);
        $u = EmailVerify::findUnverified($pdo, $login);
        if ($u && EmailVerify::cooldownLeft($u['verify_sent_at']) > 0) {
            $error = 'A link was just sent. Give it a minute before asking for another.';
        } else {
            if ($u) {
                EmailVerify::issue($pdo, (int) $u['id'], (string) $u['email'], (string) $u['username']);
            }
            // Same answer either way: this must not reveal who has an account.
            $notice = 'If that account needs confirming, a new link is on its way.';
        }
    }
}

layout_header('Confirm your email', 'public');
?>
<div class="auth-wrap">
    <h1>Confirm your email</h1>
    <div class="card">
        <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
        <?php if ($notice): ?><div class="flash flash-success"><?= e($notice) ?></div><?php endif; ?>

        <p class="sub">
            Click the link in the email we sent you. Nothing is active until you do —
            it is how we keep bots out of the member list.
        </p>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <?= \SportCard101\SignupGuard::trapField() ?>
            <label for="login">Username or email</label>
            <input id="login" name="login" autocomplete="username" required>
            <button class="btn btn-primary" style="width:100%;margin-top:18px" type="submit">Send me a new link</button>
        </form>

        <p class="sub" style="text-align:center;margin-top:16px">
            Already confirmed? <a href="/login.php">Log in</a>
        </p>
    </div>
</div>
<?php
layout_footer();
