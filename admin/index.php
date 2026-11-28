<?php
$pageTitle = 'لوحة تحكم المدير المسئول';
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/auth_check.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/csrf.php';

require_role('admin');

$db = getDB();

// Handle Dashboard Quick Actions
if (is_post_request() && isset($_POST['action'])) {
    if (! verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = 'رمز CSRF غير صالح.';
    } else {
        $action = sanitize($_POST['action']);
        if ($action === 'activate_user') {
            $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
            if ($targetId) {
                $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$targetId]);
                send_notification($targetId, 'تفعيل الحساب 🎉', 'تمت الموافقة على حسابك وتفعيله بنجاح من قِبل إدارة مدرسة الشهيد إسطفانوس!', $db);
                log_action($_SESSION['user']['id'], 'USER_ACTIVATED', "Quick-activated user ID {$targetId}");
                $_SESSION['flash_success'] = 'تم تفعيل الحساب بنجاح!';
            }
        } elseif ($action === 'activate_all_pending') {
            $pendingIds = $db->query("SELECT id FROM users WHERE status = 'pending'")->fetchAll(PDO::FETCH_COLUMN);
            if (! empty($pendingIds)) {
                $db->exec("UPDATE users SET status = 'active' WHERE status = 'pending'");
                foreach ($pendingIds as $pId) {
                    send_notification((int) $pId, 'تفعيل الحساب 🎉', 'تمت الموافقة على حسابك وتفعيله بنجاح من قِبل إدارة مدرسة الشهيد إسطفانوس!', $db);
                }
                log_action($_SESSION['user']['id'], 'BULK_USERS_ACTIVATED', 'Activated '.count($pendingIds).' pending users');
                $_SESSION['flash_success'] = 'تم تفعيل جميع الحسابات المعلقة ('.count($pendingIds).') بنجاح!';
            }
        } elseif ($action === 'reset_password_quick') {
            $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
            if ($targetId && $targetId !== (int) $_SESSION['user']['id']) {
                $resetInfo = admin_reset_user_password($targetId, (int) $_SESSION['user']['id'], $db);
                if ($resetInfo) {
                    $_SESSION['flash_success'] = 'تم تعيين كلمة مرور مؤقتة للمستخدم <strong>'.sanitize($resetInfo['full_name'])."</strong>: <code>{$resetInfo['temp_password']}</code> — <a href=\"{$resetInfo['whatsapp_url']}\" target=\"_blank\" style=\"color:#15803d; text-decoration:underline; font-weight:800;\">إرسال عبر واتساب 💬</a>";
                }
            }
        } elseif ($action === 'send_test_email') {
            $testEmail = trim(sanitize($_POST['test_email'] ?? ($_SESSION['user']['email'] ?? '')));
            if ($testEmail === '' || filter_var($testEmail, FILTER_VALIDATE_EMAIL) === false) {
                $_SESSION['flash_error'] = 'يرجى إدخال بريد إلكتروني صحيح لإرسال الرسالة التجريبية.';
            } else {
                $sent = send_system_email($testEmail, 'اختبار إعدادات البريد الإلكتروني ✅', 'هذه رسالة تجريبية من لوحة إدارة مدرسة الشهيد إسطفانوس للتأكد من عمل إرسال الإيميلات بنجاح.', (string) $_SESSION['user']['full_name']);
                $mailerMode = env('MAIL_MAILER', 'log');
                if ($sent && $mailerMode === 'log') {
                    $_SESSION['flash_success'] = 'تم إنشاء الإيميل التجريبي بنجاح (وضع التطوير الحالي MAIL_MAILER=log، تم حفظه في storage/logs/laravel.log).';
                } elseif ($sent) {
                    $_SESSION['flash_success'] = "تم إرسال الإيميل التجريبي بنجاح إلى {$testEmail}!";
                } else {
                    $_SESSION['flash_error'] = 'تعذر إرسال الإيميل. يرجى مراجعة إعدادات SMTP في ملف .env.';
                }
            }
        }
    }
    header('Location: '.BASE_URL.'admin/index.php');
    exit;
}

// Statistics Queries
$totalStudents = $db->query("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'")->fetchColumn();
$totalServants = $db->query("SELECT COUNT(*) FROM users WHERE role = 'servant' AND status = 'active'")->fetchColumn();
$totalParents = $db->query("SELECT COUNT(*) FROM users WHERE role = 'parent' AND status = 'active'")->fetchColumn();

// Attendance today
$today = date('Y-m-d');
$attStmt = $db->prepare('SELECT COUNT(*) FROM attendance WHERE attendance_date = ? AND status = "present"');
$attStmt->execute([$today]);
$presentToday = $attStmt->fetchColumn();
$attendanceRate = ($totalStudents > 0) ? round(($presentToday / $totalStudents) * 100, 1) : 0;

$totalPointsSum = $db->query("SELECT COALESCE(SUM(CASE WHEN type = 'positive' THEN points ELSE -points END), 0) FROM points")->fetchColumn();
$pendingUsersCount = $db->query("SELECT COUNT(*) FROM users WHERE status = 'pending'")->fetchColumn();

// Pending Users (Quick Approval)
$pendingUsers = $db->query("
    SELECT id, full_name, phone, role, created_at
    FROM users
    WHERE status = 'pending'
    ORDER BY id DESC LIMIT 6
")->fetchAll();

// Recent Password Reset Requests
$resetRequests = $db->query("
    SELECT u.id, u.full_name, u.phone, MAX(al.created_at) as requested_at
    FROM audit_logs al
    JOIN users u ON al.user_id = u.id
    WHERE al.action = 'PASSWORD_RESET_REQUEST'
    GROUP BY u.id, u.full_name, u.phone
    ORDER BY MAX(al.id) DESC LIMIT 5
")->fetchAll();

// Absent Students Today (for quick parent WhatsApp follow-up)
$absentStmt = $db->prepare("
    SELECT u.id, u.full_name, u.phone, u.father_phone, u.mother_phone, c.name_ar as class_name
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE u.role = 'student' AND u.status = 'active'
      AND u.id NOT IN (SELECT student_id FROM attendance WHERE attendance_date = ? AND status = 'present')
    ORDER BY u.full_name ASC LIMIT 8
");
$absentStmt->execute([$today]);
$absentToday = $absentStmt->fetchAll();

// Newest Users
$newestUsers = $db->query('
    SELECT u.id, u.full_name, u.role, u.status, u.created_at, s.name_ar as stage
    FROM users u
    LEFT JOIN stages s ON u.stage_id = s.id
    ORDER BY u.id DESC LIMIT 6
')->fetchAll();

require_once __DIR__.'/../includes/header.php';
require_once __DIR__.'/../includes/navbar.php';
?>

<div class="app-container">
    <?php require_once __DIR__.'/../includes/sidebar.php'; ?>

    <main class="main-content">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem; margin-bottom:1.5rem;">
            <div>
                <h1 style="color:var(--royal-blue); font-size:1.8rem; font-weight:800;">لوحة إدارة مدرسة الشهيد إسطفانوس ⛪</h1>
                <p style="color:var(--text-muted);">أهلاً بك، <?= sanitize($_SESSION['user']['full_name']) ?> (مدير النظام)</p>
            </div>
            <div>
                <a href="<?= BASE_URL ?>admin/users.php?status=pending" class="btn btn-gold">
                    🔔 الطلبات المعلقة (<?= $pendingUsersCount ?>)
                </a>
            </div>
        </div>

        <?php if (isset($_SESSION['flash_success'])) { ?>
            <div class="badge badge-success alert-dismissible" style="width:100%; padding:0.85rem; margin-bottom:1.25rem; border-radius:8px; font-size:0.92rem; text-align:right;">
                <?= $_SESSION['flash_success'];
            unset($_SESSION['flash_success']); ?>
            </div>
        <?php } ?>
        <?php if (isset($_SESSION['flash_error'])) { ?>
            <div class="badge badge-danger alert-dismissible" style="width:100%; padding:0.85rem; margin-bottom:1.25rem; border-radius:8px; font-size:0.92rem; text-align:right;">
                <?= $_SESSION['flash_error'];
            unset($_SESSION['flash_error']); ?>
            </div>
        <?php } ?>

        <!-- Stat Tiles -->
        <div class="stats-grid">
            <div class="glass-card stat-card">
                <div>
                    <div style="color:var(--text-muted); font-size:0.9rem; font-weight:700;">عدد الشمامسة (الطلاب)</div>
                    <div class="stat-val"><?= number_format($totalStudents) ?></div>
                </div>
                <div class="stat-icon">👦</div>
            </div>

            <div class="glass-card stat-card">
                <div>
                    <div style="color:var(--text-muted); font-size:0.9rem; font-weight:700;">عدد الخدام</div>
                    <div class="stat-val"><?= number_format($totalServants) ?></div>
                </div>
                <div class="stat-icon" style="background:var(--gold-glow); color:var(--gold);">✝️</div>
            </div>

            <div class="glass-card stat-card">
                <div>
                    <div style="color:var(--text-muted); font-size:0.9rem; font-weight:700;">أولياء الأمور</div>
                    <div class="stat-val"><?= number_format($totalParents) ?></div>
                </div>
                <div class="stat-icon" style="background:rgba(34, 197, 94, 0.15); color:#16a34a;">👨‍👩‍👦</div>
            </div>

            <div class="glass-card stat-card">
                <div>
                    <div style="color:var(--text-muted); font-size:0.9rem; font-weight:700;">نسبة حضور اليوم</div>
                    <div class="stat-val"><?= $attendanceRate ?>%</div>
                    <div style="font-size:0.75rem; color:var(--text-muted);"><?= $presentToday ?> من <?= $totalStudents ?></div>
                </div>
                <div class="stat-icon" style="background:rgba(239, 68, 68, 0.15); color:#dc2626;">📊</div>
            </div>
        </div>

        <!-- Quick Actions & Recent Users -->
        <div style="display:grid; grid-template-columns: 2fr 1fr; gap:1.5rem; margin-bottom:2rem;">
            <div class="glass-card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                    <h3 style="color:var(--royal-blue); font-weight:800;">أحدث المستخدمين المسجلين</h3>
                    <a href="<?= BASE_URL ?>admin/users.php" class="btn btn-secondary btn-sm">عرض الكل</a>
                </div>

                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>الاسم</th>
                                <th>نوع الحساب</th>
                                <th>المرحلة</th>
                                <th>الحالة</th>
                                <th>تاريخ التسجيل</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($newestUsers as $u) { ?>
                                <tr>
                                    <td><strong><?= sanitize($u['full_name']) ?></strong></td>
                                    <td>
                                        <span class="badge badge-info"><?= $u['role'] ?></span>
                                    </td>
                                    <td><?= sanitize($u['stage'] ?? '-') ?></td>
                                    <td>
                                        <?php if ($u['status'] === 'active') { ?>
                                            <span class="badge badge-success">نشط</span>
                                        <?php } elseif ($u['status'] === 'pending') { ?>
                                            <span class="badge badge-warning">قيد الانتظار</span>
                                        <?php } else { ?>
                                            <span class="badge badge-danger">موقوف</span>
                                        <?php } ?>
                                    </td>
                                    <td><?= format_arabic_date($u['created_at']) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Quick Action Cards -->
            <div class="glass-card">
                <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:1.25rem;">إجراءات سريعة</h3>
                <div style="display:flex; flex-direction:column; gap:0.75rem;">
                    <a href="<?= BASE_URL ?>admin/users.php?action=add" class="btn btn-primary" style="justify-content:flex-start;">
                        <span>➕</span> إضافة مستخدم جديد
                    </a>
                    <a href="<?= BASE_URL ?>admin/announcements.php" class="btn btn-gold" style="justify-content:flex-start;">
                        <span>📢</span> إرسال تنبيه أو إعلان
                    </a>
                    <a href="<?= BASE_URL ?>admin/courses.php" class="btn btn-secondary" style="justify-content:flex-start;">
                        <span>📚</span> رفع منهج دراسي
                    </a>
                    <a href="<?= BASE_URL ?>api/export.php?type=students" class="btn btn-secondary" style="justify-content:flex-start;">
                        <span>📊</span> تصدير بيانات الشمامسة Excel
                    </a>
                    <form method="POST" action="" style="display:flex; gap:0.4rem; margin-top:0.35rem;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="send_test_email">
                        <input type="email" name="test_email" class="form-control" placeholder="إيميل الاختبار" value="<?= sanitize($_SESSION['user']['email'] ?? '') ?>" style="font-size:0.82rem; padding:0.4rem 0.6rem;">
                        <button type="submit" class="btn btn-primary btn-sm" style="white-space:nowrap;">📧 اختبار</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Quick Tasks: Pending Approvals, Password Reset Requests & Absent Follow-up -->
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:1.5rem;">
            <div class="glass-card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                    <h3 style="color:var(--royal-blue); font-weight:800; font-size:1.05rem;">⏳ طلبات التسجيل المعلقة</h3>
                    <?php if (! empty($pendingUsers)) { ?>
                        <form method="POST" action="" onsubmit="return confirm('هل تريد تفعيل جميع الحسابات المعلقة؟');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="activate_all_pending">
                            <button type="submit" class="btn btn-gold btn-sm">تفعيل الكل</button>
                        </form>
                    <?php } ?>
                </div>
                <?php if (empty($pendingUsers)) { ?>
                    <p style="color:var(--text-muted); font-size:0.9rem;">لا توجد طلبات تسجيل معلقة حالياً.</p>
                <?php } else { ?>
                    <div style="display:flex; flex-direction:column; gap:0.65rem;">
                        <?php foreach ($pendingUsers as $pu) { ?>
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.5rem 0.65rem; background:var(--bg-surface); border-radius:8px;">
                                <div>
                                    <div style="font-weight:700; font-size:0.9rem;"><?= sanitize($pu['full_name']) ?></div>
                                    <div style="font-size:0.78rem; color:var(--text-muted);"><?= sanitize($pu['phone']) ?> • <?= sanitize($pu['role']) ?></div>
                                </div>
                                <form method="POST" action="">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="activate_user">
                                    <input type="hidden" name="user_id" value="<?= (int) $pu['id'] ?>">
                                    <button type="submit" class="btn btn-gold btn-sm">تفعيل</button>
                                </form>
                            </div>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>

            <div class="glass-card">
                <h3 style="color:var(--royal-blue); font-weight:800; font-size:1.05rem; margin-bottom:1rem;">🔑 طلبات استعادة كلمة المرور</h3>
                <?php if (empty($resetRequests)) { ?>
                    <p style="color:var(--text-muted); font-size:0.9rem;">لا توجد طلبات استعادة كلمة مرور حديثة.</p>
                <?php } else { ?>
                    <div style="display:flex; flex-direction:column; gap:0.65rem;">
                        <?php foreach ($resetRequests as $rr) { ?>
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.5rem 0.65rem; background:var(--bg-surface); border-radius:8px;">
                                <div>
                                    <div style="font-weight:700; font-size:0.9rem;"><?= sanitize($rr['full_name']) ?></div>
                                    <div style="font-size:0.78rem; color:var(--text-muted);"><?= sanitize($rr['phone']) ?></div>
                                </div>
                                <form method="POST" action="" onsubmit="return confirm('تعيين كلمة مرور مؤقتة جديدة؟');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="reset_password_quick">
                                    <input type="hidden" name="user_id" value="<?= (int) $rr['id'] ?>">
                                    <button type="submit" class="btn btn-primary btn-sm">🔑 تعيين</button>
                                </form>
                            </div>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>

            <div class="glass-card">
                <h3 style="color:var(--royal-blue); font-weight:800; font-size:1.05rem; margin-bottom:1rem;">💬 متابعة غياب اليوم بالواتساب</h3>
                <?php if (empty($absentToday)) { ?>
                    <p style="color:var(--text-muted); font-size:0.9rem;">لا يوجد غياب مسجل اليوم أو تم تسجيل حضور الجميع.</p>
                <?php } else { ?>
                    <div style="display:flex; flex-direction:column; gap:0.65rem;">
                        <?php foreach ($absentToday as $ab) {
                            $contactPhone = $ab['father_phone'] ?: ($ab['mother_phone'] ?: $ab['phone']);
                            $waAbsentMsg = "سلام ونعمة، نطمئن على الشماس {$ab['full_name']} لعدم تسجيل حضوره اليوم في مدرسة الشهيد إسطفانوس.";
                            ?>
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.5rem 0.65rem; background:var(--bg-surface); border-radius:8px;">
                                <div>
                                    <div style="font-weight:700; font-size:0.9rem;"><?= sanitize($ab['full_name']) ?></div>
                                    <div style="font-size:0.78rem; color:var(--text-muted);"><?= sanitize($ab['class_name'] ?? 'بدون فصل') ?></div>
                                </div>
                                <?php if (! empty($contactPhone)) { ?>
                                    <a href="<?= build_whatsapp_link((string) $contactPhone, $waAbsentMsg) ?>" target="_blank" class="btn btn-success btn-sm" style="background:#16a34a; border-color:#16a34a; color:#fff;">واتساب 💬</a>
                                <?php } ?>
                            </div>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        </div>
    </main>
</div>

<?php require_once __DIR__.'/../includes/footer.php'; ?>
