<?php
declare(strict_types=1);

/**
 * User Settings (dashboard.php?view=settings) — change password.
 * The current password must match before a new one is saved.
 */

function user_settings_handle_post(mysqli $c, int $uid, string $action): void
{
    if ($action !== 'us_change_password') return;
    $back = '/dashboard.php?view=settings';

    $current = (string) ($_POST['current_password'] ?? '');
    $new     = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    try {
        $st = $c->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $st->bind_param('i', $uid);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$row || !password_verify($current, (string) $row['password_hash'])) {
            flash_set('error', 'Your current password is incorrect.');
            redirect($back);
        }
        if ($new !== $confirm) {
            flash_set('error', 'New passwords do not match.');
            redirect($back);
        }
        if (password_verify($new, (string) $row['password_hash'])) {
            flash_set('error', 'Your new password must be different from the current one.');
            redirect($back);
        }
        $errs = password_policy_errors($new);
        if ($errs) {
            flash_set('error', implode(' ', $errs));
            redirect($back);
        }

        $hash = password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]);
        $up = $c->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $up->bind_param('si', $hash, $uid);
        $up->execute();
        $up->close();

        // Log out all OTHER devices (best-effort).
        try {
            $tok = (string) ($_SESSION['session_token'] ?? '');
            $rv = $c->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL AND session_token <> ?');
            $rv->bind_param('is', $uid, $tok);
            $rv->execute();
            $rv->close();
        } catch (Throwable $e) { /* table may not exist */ }

        audit_log($uid, 'user.password_changed', 'user', $uid);
        flash_set('success', 'Password updated successfully.');
    } catch (Throwable $e) {
        error_log('[SafeTrade] us_change_password failed: ' . $e->getMessage());
        flash_set('error', 'Something went wrong — please try again.');
    }
    redirect($back);
}

function user_settings_render(mysqli $c, int $uid): void
{
    $st = $c->prepare('SELECT first_name, last_name, email FROM users WHERE id = ? LIMIT 1');
    $st->bind_param('i', $uid);
    $st->execute();
    $u = $st->get_result()->fetch_assoc() ?: ['first_name' => '', 'last_name' => '', 'email' => ''];
    $st->close();
    ?>
<style>
.us-wrap{max-width:640px;}
.us-card{background:var(--paper);border:1px solid var(--line);border-radius:var(--radius-lg);padding:24px 26px;margin-bottom:20px;box-shadow:var(--shadow-xs);}
.us-card h3{font-size:17px;margin-bottom:4px;}
.us-card .hint{font-size:12.5px;color:var(--ink-soft);margin-bottom:6px;}
.us-pw{position:relative;}
.us-pw input{padding-right:46px !important;}
.us-eye{position:absolute;right:6px;bottom:6px;background:none;border:none;cursor:pointer;font-size:16px;padding:8px;border-radius:8px;opacity:.6;}
.us-eye:hover{opacity:1;background:rgba(21,89,67,.08);}
.us-ro{display:flex;justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--line);font-size:13.5px;}
.us-ro:last-child{border-bottom:none;}
.us-ro span{color:var(--ink-soft);}
</style>
<div class="us-wrap">
  <div class="row-head"><h2>Settings</h2></div>

  <div class="us-card">
    <h3>Account</h3>
    <div class="us-ro"><span>Name</span><strong><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></strong></div>
    <div class="us-ro"><span>Email</span><strong><?= e($u['email']) ?></strong></div>
  </div>

  <form method="post" class="us-card" autocomplete="off"><?= csrf_field() ?>
    <input type="hidden" name="action" value="us_change_password">
    <h3>Change password</h3>
    <div class="hint">Enter your current password first. Min. 10 characters with at least one letter and one number.</div>
    <div class="field us-pw"><label>Current password</label><input type="password" name="current_password" id="us-cur" required autocomplete="current-password"><button type="button" class="us-eye" data-t="us-cur">👁</button></div>
    <div class="field us-pw"><label>New password</label><input type="password" name="new_password" id="us-new" minlength="10" required autocomplete="new-password"><button type="button" class="us-eye" data-t="us-new">👁</button></div>
    <div class="field us-pw"><label>Confirm new password</label><input type="password" name="confirm_password" id="us-con" minlength="10" required autocomplete="new-password"><button type="button" class="us-eye" data-t="us-con">👁</button></div>
    <button class="btn" style="margin-top:18px;" type="submit">Update password</button>
  </form>
</div>
<script>
document.querySelectorAll('.us-eye').forEach(function (b) {
  b.addEventListener('click', function () {
    var i = document.getElementById(b.getAttribute('data-t'));
    var show = i.type === 'password';
    i.type = show ? 'text' : 'password';
    b.textContent = show ? '🙈' : '👁';
  });
});
</script>
    <?php
}
