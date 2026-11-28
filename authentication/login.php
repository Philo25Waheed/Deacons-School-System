<?php

$pageTitle = 'تسجيل الدخول';
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/csrf.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth_check.php';

// Redirect if already logged in
if (isLoggedIn()) {
    redirect_to_dashboard((string) ($_SESSION['user']['role'] ?? ''));
}

$error = $_SESSION['flash_error'] ?? '';
$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$isLaravelBound = function_exists('app') && app()->bound('request');

if (is_post_request()) {
    $loginInput = sanitize($_POST['login_input'] ?? ($isLaravelBound ? request('login_input', '') : ''));
    $password = $_POST['password'] ?? ($isLaravelBound ? request('password', '') : '');
    $csrfToken = $_POST['csrf_token'] ?? ($isLaravelBound ? request('csrf_token', '') : '');

    $throttleKey = 'login:'.sha1(get_client_ip().'|'.strtolower($loginInput));
    $remainingSeconds = rate_limit_check($throttleKey, 5, 300);

    if ($remainingSeconds > 0) {
        $minutes = max(1, (int) ceil($remainingSeconds / 60));
        $error = "تم حظر المحاولات مؤقتاً لتجاوز الحد الأقصى للمحاولات الخاطئة (5 محاولات). يرجى الانتظار {$minutes} دقيقة ثم المحاولة مجدداً.";
    } elseif (! verify_csrf_token($csrfToken)) {
        $error = 'رمز CSRF غير صالح. يرجى إعادة المحاولة.';
    } elseif (empty($loginInput) || empty($password)) {
        $error = 'يرجى أدخال رقم الهاتف أو البريد الإلكتروني وكلمة المرور.';
    } else {
        $db = getDB();
        $isEmail = filter_var($loginInput, FILTER_VALIDATE_EMAIL) !== false;
        if ($isEmail) {
            $stmt = $db->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$loginInput]);
        } else {
            $phoneVariants = phone_lookup_variants(normalize_phone($loginInput));
            if ($phoneVariants === []) {
                $phoneVariants = [$loginInput];
            }
            $placeholders = implode(', ', array_fill(0, count($phoneVariants), '?'));
            $stmt = $db->prepare("SELECT * FROM users WHERE (email = ? OR phone IN ({$placeholders})) LIMIT 1");
            $stmt->execute(array_merge([$loginInput], $phoneVariants));
        }
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['status'] === 'pending') {
                $error = 'حسابك ما زال قيد المراجعة والموافقة من قِبل إدارة المدرسة (Admin). يرجى الانتظار حتى يتم تفعيل الحساب.';
            } elseif ($user['status'] === 'suspended') {
                $error = 'تم إيقاف هذا الحساب مؤقتاً. يرجى التواصل مع إدارة مدرسة الشهيد إسطفانوس.';
            } elseif ($user['status'] !== 'active') {
                $error = 'حالة الحساب غير مفعلة. يرجى التواصل مع المسؤول.';
            } else {
                rate_limit_clear($throttleKey);

                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id' => $user['id'],
                    'full_name' => $user['full_name'],
                    'email' => $user['email'],
                    'phone' => $user['phone'],
                    'role' => $user['role'],
                    'church_name' => $user['church_name'],
                    'stage_id' => $user['stage_id'],
                    'grade_id' => $user['grade_id'],
                    'class_id' => $user['class_id'],
                ];

                log_action((int) $user['id'], 'LOGIN_SUCCESS', 'User logged in successfully');
                $_SESSION['password_reset_reminder'] = user_needs_password_change((int) $user['id'], $db);
                $_SESSION['mobile_bridge_sync_pending'] = true;
                redirect_to_dashboard((string) $user['role']);
            }
        } else {
            rate_limit_hit($throttleKey, 300);
            $error = 'بيانات الدخول غير صحيحة (رقم الهاتف/البريد أو كلمة المرور).';
            log_action(null, 'LOGIN_FAILED', "Failed login attempt for: {$loginInput}");
        }
    }
}

require_once __DIR__.'/../includes/header.php';
require_once __DIR__.'/../includes/navbar.php';
?>

<div style="min-height: calc(100vh - 140px); display:flex; align-items:center; justify-content:center; padding:clamp(1rem, 4vw, 2rem) clamp(0.6rem, 2.5vw, 1rem);">
    <div class="glass-card" style="width:100%; max-width:440px;">
        <div style="text-align:center; margin-bottom:1.75rem;">
            <div style="margin-bottom:0.75rem;">
                <img src="<?= BASE_URL ?>assets/images/logo.png" alt="شعار مدرسة الشهيد إسطفانوس" style="width:80px; height:80px; object-fit:contain; filter:drop-shadow(0 4px 10px rgba(0,0,0,0.15));">
            </div>
            <h2 style="color:var(--royal-blue); font-weight:800;">تسجيل الدخول</h2>
            <p style="color:var(--text-muted); font-size:0.88rem; line-height:1.5;">مدرسة الشهيد إسطفانوس للألحان والتسبحة - كنيسة السيدة العذراء والأنبا رويس بحدائق الأهرام</p>
        </div>

        <?php if ($error) { ?>
            <div class="badge badge-danger alert-dismissible" style="width:100%; padding:0.85rem; margin-bottom:1.5rem; text-align:center; font-size:0.9rem;">
                <?= $error ?>
            </div>
        <?php } ?>

        <?php if ($success) { ?>
            <div class="badge badge-success alert-dismissible" style="width:100%; padding:0.85rem; margin-bottom:1.5rem; text-align:center; font-size:0.9rem;">
                <?= $success ?>
            </div>
        <?php } ?>

        <form action="" method="POST">
            <?= csrf_field() ?>

            <div class="form-group">
                <label class="form-label" for="login_input">رقم الهاتف أو البريد الإلكتروني</label>
                <input type="text" id="login_input" name="login_input" class="form-control" placeholder="مثال: 01000000000 أو user@domain.com" required>
            </div>

            <div class="form-group">
                <label class="form-label" for="password">كلمة المرور</label>
                <input type="password" id="password" name="password" class="form-control" placeholder="••••••••" required>
            </div>

            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:1.5rem; font-size:0.85rem;">
                <label style="display:flex; align-items:center; gap:0.4rem; cursor:pointer;">
                    <input type="checkbox" name="remember_me"> تذكرني
                </label>
                <a href="<?= BASE_URL ?>authentication/forgot-password.php" style="color:var(--royal-blue); font-weight:600;">نسيت كلمة المرور؟</a>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%; padding:0.85rem; font-size:1.05rem;">
                تسجيل الدخول
            </button>
        </form>

        <div style="text-align:center; margin-top:2rem; padding-top:1.5rem; border-top:1px solid var(--border-color); font-size:0.9rem;">
            ليس لديك حساب بعد؟ <a href="<?= BASE_URL ?>authentication/register.php" style="color:var(--gold); font-weight:800;">تسجيل حساب جديد</a>
        </div>
    </div>
</div>

<?php require_once __DIR__.'/../includes/footer.php'; ?>
