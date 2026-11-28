<?php

$pageTitle = 'استعادة كلمة المرور';
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/csrf.php';
require_once __DIR__.'/../includes/helpers.php';

$msg = '';
$error = '';

if (is_post_request()) {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $throttleKey = 'forgot-pw:'.get_client_ip();
    $remainingSeconds = rate_limit_check($throttleKey, 5, 900);

    if ($remainingSeconds > 0) {
        $minutes = max(1, (int) ceil($remainingSeconds / 60));
        $error = "تم تجاوز الحد الأقصى لمحاولات الاستعادة. يرجى الانتظار {$minutes} دقيقة.";
    } elseif (! verify_csrf_token($csrfToken)) {
        $error = 'رمز CSRF غير صالح. يرجى إعادة المحاولة.';
    } else {
        rate_limit_hit($throttleKey, 900);
        $identity = sanitize($_POST['identity'] ?? '');
        if (! empty($identity)) {
            $db = getDB();
            $isEmail = filter_var($identity, FILTER_VALIDATE_EMAIL) !== false;
            if ($isEmail) {
                $uStmt = $db->prepare('SELECT id, full_name, phone FROM users WHERE email = ? LIMIT 1');
                $uStmt->execute([$identity]);
            } else {
                $variants = phone_lookup_variants(normalize_phone($identity));
                if ($variants === []) {
                    $variants = [$identity];
                }
                $placeholders = implode(', ', array_fill(0, count($variants), '?'));
                $uStmt = $db->prepare("SELECT id, full_name, phone FROM users WHERE (email = ? OR phone IN ({$placeholders})) LIMIT 1");
                $uStmt->execute(array_merge([$identity], $variants));
            }
            $foundUser = $uStmt->fetch();

            if ($foundUser) {
                log_action((int) $foundUser['id'], 'PASSWORD_RESET_REQUEST', "Requested password reset for: {$identity}");
                notify_admins(
                    'طلب استعادة كلمة المرور 🔑',
                    "طلب المستخدم {$foundUser['full_name']} ({$foundUser['phone']}) إعادة تعيين كلمة المرور من صفحة تسجيل الدخول.",
                    $db
                );
            } else {
                log_action(null, 'PASSWORD_RESET_REQUEST', "Requested password reset for unknown identity: {$identity}");
            }
        }
        $msg = 'إذا كان رقم الهاتف أو البريد الإلكتروني مسجلاً لدينا، فتم إرسال طلب إعادة تعيين كلمة المرور إلى إدارة المدرسة وسيتم التواصل معك قريباً.';
    }
}

require_once __DIR__.'/../includes/header.php';
require_once __DIR__.'/../includes/navbar.php';
?>

<div style="min-height: calc(100vh - 140px); display:flex; align-items:center; justify-content:center; padding:2rem;">
    <div class="glass-card" style="width:100%; max-width:440px; text-align:center;">
        <div style="font-size:3rem; margin-bottom:0.5rem;">🔑</div>
        <h2 style="color:var(--royal-blue); font-weight:800; margin-bottom:1rem;">استعادة كلمة المرور</h2>
        
        <?php if ($error) { ?>
            <div class="badge badge-danger" style="width:100%; padding:1rem; margin-bottom:1.5rem; line-height:1.6;">
                <?= sanitize($error) ?>
            </div>
        <?php } elseif ($msg) { ?>
            <div class="badge badge-info" style="width:100%; padding:1rem; margin-bottom:1.5rem; line-height:1.6;">
                <?= $msg ?>
            </div>
        <?php } else { ?>
            <p style="color:var(--text-muted); margin-bottom:1.5rem;">أدخل رقم الهاتف أو البريد الإلكتروني المسجل لارسال كود إعادة التعيين.</p>
            <form action="" method="POST">
                <?= csrf_field() ?>
                <div class="form-group">
                    <input type="text" name="identity" class="form-control" placeholder="رقم الهاتف أو البريد" required>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%; padding:0.85rem;">متابعة الاستعادة</button>
            </form>
        <?php } ?>

        <div style="margin-top:1.5rem;">
            <a href="<?= BASE_URL ?>authentication/login.php" style="color:var(--royal-blue); font-weight:700;">العودة لتسجيل الدخول</a>
        </div>
    </div>
</div>

<?php require_once __DIR__.'/../includes/footer.php'; ?>
