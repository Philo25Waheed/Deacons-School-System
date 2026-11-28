<?php

use App\Events\AppReleasePublished;
use App\Services\AppReleaseService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

$pageTitle = 'إدارة إصدارات تطبيق الموبايل';
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/auth_check.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/csrf.php';

require_role('admin');

$db = getDB();

// Ensure Laravel container / service is available even under direct Apache PHP execution
if (! function_exists('app') || ! app()->bound(AppReleaseService::class)) {
    require_once __DIR__.'/../vendor/autoload.php';
    $laravelApp = require __DIR__.'/../bootstrap/app.php';
    $laravelApp->make(Kernel::class)->bootstrap();
}

/** @var AppReleaseService $releaseService */
$releaseService = app(AppReleaseService::class);

if (is_post_request()) {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (! verify_csrf_token($csrfToken)) {
        $_SESSION['flash_error'] = 'رمز CSRF غير صالح.';
        header('Location: '.BASE_URL.'admin/app_releases.php');
        exit;
    }

    $action = sanitize($_POST['action'] ?? 'create_release');

    try {
        if ($action === 'create_release') {
            $platform = sanitize($_POST['platform'] ?? 'android');
            if (! in_array($platform, ['android', 'ios', 'pwa'], true)) {
                $platform = 'android';
            }

            $versionName = trim(sanitize($_POST['version_name'] ?? ''));
            $versionCode = filter_input(INPUT_POST, 'version_code', FILTER_VALIDATE_INT);
            $releaseDate = sanitize($_POST['release_date'] ?? date('Y-m-d'));
            $minOsVersion = sanitize($_POST['min_os_version'] ?? 'Android 7.0 (API 24)+');
            $minSupportedCode = filter_input(INPUT_POST, 'min_supported_version_code', FILTER_VALIDATE_INT) ?: 1;
            $minSupportedName = sanitize($_POST['min_supported_version_name'] ?? '');
            $isMandatory = isset($_POST['is_mandatory']) ? 1 : 0;
            $status = sanitize($_POST['status'] ?? 'published');
            if (! in_array($status, ['draft', 'published', 'archived'], true)) {
                $status = 'draft';
            }
            $changelog = trim((string) ($_POST['changelog'] ?? ''));
            $externalUrl = trim((string) ($_POST['external_url'] ?? ''));
            $notifyUsers = isset($_POST['notify_users']);

            if ($versionName === '' || ! $versionCode || $changelog === '') {
                throw new InvalidArgumentException('يرجى إدخال رقم الإصدار ورقم البناء وملاحظات التحديث.');
            }

            $dupStmt = $db->prepare('SELECT id FROM app_releases WHERE platform = ? AND version_code = ?');
            $dupStmt->execute([$platform, $versionCode]);
            if ($dupStmt->fetch()) {
                throw new InvalidArgumentException("يوجد إصدار مسجل مسبقاً برقم البناء ({$versionCode}) لهذه المنصة.");
            }

            $fileMeta = [
                'storage_disk' => (string) config('filesystems.apk_disk', 'releases'),
                'file_path' => null,
                'original_filename' => null,
                'file_size_bytes' => 0,
                'sha256_checksum' => null,
            ];

            $hasUpload = isset($_FILES['apk_file']) && ($_FILES['apk_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
            if ($hasUpload) {
                if ($platform !== 'android') {
                    throw new InvalidArgumentException('رفع ملفات APK مخصص لمنصة Android فقط.');
                }

                $uploaded = new UploadedFile(
                    (string) $_FILES['apk_file']['tmp_name'],
                    (string) $_FILES['apk_file']['name'],
                    (string) ($_FILES['apk_file']['type'] ?? 'application/vnd.android.package-archive'),
                    (int) $_FILES['apk_file']['error'],
                    false
                );

                $fileMeta = $releaseService->validateAndStoreApk($uploaded, $versionName, $versionCode);
            } elseif ($platform === 'android' && $externalUrl === '') {
                throw new InvalidArgumentException('يرجى رفع ملف APK موقّع بصيغة .apk أو إدخال رابط تحميل خارجي آمن.');
            }

            if ($externalUrl !== '' && ! filter_var($externalUrl, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('رابط التحميل الخارجي غير صالح.');
            }

            $publishedAt = $status === 'published' ? date('Y-m-d H:i:s') : null;

            $stmt = $db->prepare('
                INSERT INTO app_releases (
                    platform, version_name, version_code, release_date,
                    storage_disk, file_path, original_filename, external_url,
                    file_size_bytes, sha256_checksum, changelog,
                    min_os_version, min_supported_version_code, min_supported_version_name,
                    is_mandatory, status, downloads_count, created_by, published_at, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
            ');
            $stmt->execute([
                $platform,
                $versionName,
                $versionCode,
                $releaseDate,
                $fileMeta['storage_disk'],
                $fileMeta['file_path'],
                $fileMeta['original_filename'],
                $externalUrl !== '' ? $externalUrl : null,
                $fileMeta['file_size_bytes'],
                $fileMeta['sha256_checksum'],
                $changelog,
                $minOsVersion,
                $minSupportedCode,
                $minSupportedName !== '' ? $minSupportedName : null,
                $isMandatory,
                $status,
                (int) $_SESSION['user']['id'],
                $publishedAt,
            ]);

            log_action((int) $_SESSION['user']['id'], 'APP_RELEASE_CREATED', "Created {$platform} release v{$versionName} (build {$versionCode}, status={$status})");

            if ($status === 'published' && $notifyUsers) {
                if (class_exists(AppReleasePublished::class) && function_exists('event')) {
                    try {
                        event(new AppReleasePublished($platform, $versionName, $versionCode, (bool) $isMandatory));
                    } catch (Throwable $e) {
                        // Ignore realtime broadcast errors on create
                    }
                }
                $activeUsers = $db->query("SELECT id, full_name, email FROM users WHERE status = 'active'")->fetchAll();
                $notifTitle = "تحديث جديد متاح لتطبيق المدرسة (v{$versionName}) 📱";
                $notifMsg = "تم نشر الإصدار الجديد v{$versionName} لتطبيق مدرسة الشهيد إسطفانوس.\nأهم التحديثات: {$changelog}\nيمكنكم التحميل من صفحة: تحميل التطبيق.";
                foreach ($activeUsers as $au) {
                    send_notification((int) $au['id'], $notifTitle, $notifMsg, $db);
                }
            }

            $_SESSION['flash_success'] = "تم حفظ الإصدار v{$versionName} (Build {$versionCode}) بنجاح!";
        } elseif ($action === 'change_status') {
            $releaseId = filter_input(INPUT_POST, 'release_id', FILTER_VALIDATE_INT);
            $newStatus = sanitize($_POST['new_status'] ?? 'published');
            if ($releaseId && in_array($newStatus, ['draft', 'published', 'archived'], true)) {
                $publishedSql = $newStatus === 'published' ? ', published_at = COALESCE(published_at, CURRENT_TIMESTAMP)' : '';
                $db->prepare("UPDATE app_releases SET status = ?{$publishedSql}, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$newStatus, $releaseId]);
                log_action((int) $_SESSION['user']['id'], 'APP_RELEASE_STATUS', "Changed release ID {$releaseId} to {$newStatus}");
                $_SESSION['flash_success'] = 'تم تحديث حالة الإصدار بنجاح.';
            }
        } elseif ($action === 'delete_release') {
            $releaseId = filter_input(INPUT_POST, 'release_id', FILTER_VALIDATE_INT);
            if ($releaseId) {
                $relStmt = $db->prepare('SELECT storage_disk, file_path, version_name FROM app_releases WHERE id = ?');
                $relStmt->execute([$releaseId]);
                $rel = $relStmt->fetch();
                if ($rel) {
                    if (! empty($rel['file_path'])) {
                        $disk = Storage::disk($rel['storage_disk'] ?: config('filesystems.apk_disk', 'releases'));
                        if ($disk->exists($rel['file_path'])) {
                            $disk->delete($rel['file_path']);
                        }
                    }
                    $db->prepare('DELETE FROM app_releases WHERE id = ?')->execute([$releaseId]);
                    log_action((int) $_SESSION['user']['id'], 'APP_RELEASE_DELETED', "Deleted release v{$rel['version_name']} (ID {$releaseId})");
                    $_SESSION['flash_success'] = 'تم حذف الإصدار وملفه بنجاح.';
                }
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: '.BASE_URL.'admin/app_releases.php');
    exit;
}

$releases = [];
$tableMissingNotice = null;
try {
    $releases = $db->query('
        SELECT r.*, u.full_name as creator_name
        FROM app_releases r
        LEFT JOIN users u ON r.created_by = u.id
        ORDER BY r.version_code DESC, r.id DESC
    ')->fetchAll();
} catch (Throwable $e) {
    $tableMissingNotice = 'جدول app_releases غير موجود في قاعدة البيانات بعد. يرجى تنفيذ ملف database/update_infinityfree_safe.sql داخل phpMyAdmin أولاً (لن يحذف أي بيانات موجودة).';
}

$formatBytes = static function (int $bytes): string {
    if ($bytes <= 0) {
        return '-';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

    return number_format($bytes / (1024 ** $power), $power >= 2 ? 2 : 0).' '.$units[$power];
};

require_once __DIR__.'/../includes/header.php';
require_once __DIR__.'/../includes/navbar.php';
?>

<div class="app-container">
    <?php require_once __DIR__.'/../includes/sidebar.php'; ?>

    <main class="main-content">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem; margin-bottom:1.5rem;">
            <div>
                <h1 style="color:var(--royal-blue); font-weight:800; margin:0 0 0.25rem 0;">إدارة إصدارات تطبيق الموبايل 📲</h1>
                <p style="color:var(--text-muted); margin:0;">رفع ملفات APK الموقعة (Release Builds)، إدارة سجل التحديثات، ومراقبة التحميلات</p>
            </div>
            <a href="<?= BASE_URL ?>download-app" target="_blank" class="btn btn-gold" style="font-weight:800;">
                👁️ معاينة صفحة التحميل العامة
            </a>
        </div>

        <?php if ($tableMissingNotice !== null) { ?>
            <div class="badge badge-danger" style="width:100%; padding:0.9rem; margin-bottom:1.25rem; text-align:right; white-space:normal;">
                <?= sanitize($tableMissingNotice) ?>
            </div>
        <?php } ?>
        <?php if (isset($_SESSION['flash_success'])) { ?>
            <div class="badge badge-success alert-dismissible" style="width:100%; padding:0.9rem; margin-bottom:1.25rem; text-align:right;">
                <?= $_SESSION['flash_success'];
            unset($_SESSION['flash_success']); ?>
            </div>
        <?php } ?>
        <?php if (isset($_SESSION['flash_error'])) { ?>
            <div class="badge badge-danger alert-dismissible" style="width:100%; padding:0.9rem; margin-bottom:1.25rem; text-align:right;">
                <?= sanitize($_SESSION['flash_error']);
            unset($_SESSION['flash_error']); ?>
            </div>
        <?php } ?>

        <!-- Upload New Release Card -->
        <div class="glass-card" style="margin-bottom:2rem;">
            <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:1.25rem;">➕ نشر / إضافة إصدار جديد</h3>
            <form action="" method="POST" enctype="multipart/form-data">
                <?= csrf_hidden_field() ?>
                <input type="hidden" name="action" value="create_release">

                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap:1rem;">
                    <div class="form-group">
                        <label class="form-label" for="platform">المنصة *</label>
                        <select id="platform" name="platform" class="form-control" required>
                            <option value="android">Android (APK مباشر)</option>
                            <option value="ios">iOS (PWA / TestFlight / Ad Hoc)</option>
                            <option value="pwa">Web PWA</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="version_name">رقم الإصدار (Version) *</label>
                        <input type="text" id="version_name" name="version_name" class="form-control" placeholder="1.0.0" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="version_code">رقم البناء (Build Number) *</label>
                        <input type="number" id="version_code" name="version_code" class="form-control" min="1" value="1" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="release_date">تاريخ الإصدار *</label>
                        <input type="date" id="release_date" name="release_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="min_os_version">أقل نظام تشغيل مدعوم *</label>
                        <input type="text" id="min_os_version" name="min_os_version" class="form-control" value="Android 7.0 (API 24)+" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="min_supported_version_code">أقل رقم بناء مدعوم</label>
                        <input type="number" id="min_supported_version_code" name="min_supported_version_code" class="form-control" min="1" value="1">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="status">حالة النشر *</label>
                        <select id="status" name="status" class="form-control" required>
                            <option value="published">منشور فوراً (Published)</option>
                            <option value="draft">مسودة (Draft)</option>
                            <option value="archived">مؤرشف (Archived)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="apk_file">ملف APK الموقّع (Release Build)</label>
                        <input type="file" id="apk_file" name="apk_file" class="form-control" accept=".apk,application/vnd.android.package-archive">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="external_url">أو رابط تحميل خارجي (اختياري عند عدم رفع ملف مباشر)</label>
                    <input type="url" id="external_url" name="external_url" class="form-control" placeholder="https://..." style="direction:ltr; text-align:left;">
                </div>

                <div class="form-group">
                    <label class="form-label" for="changelog">ملاحظات الإصدار / ما الجديد (Changelog) *</label>
                    <textarea id="changelog" name="changelog" class="form-control" rows="3" placeholder="• تحسين سرعة تسجيل الحضور بالماسح..." required></textarea>
                </div>

                <div style="display:flex; gap:1.5rem; flex-wrap:wrap; margin-bottom:1.25rem;">
                    <label style="display:flex; align-items:center; gap:0.5rem; cursor:pointer; font-weight:700;">
                        <input type="checkbox" name="is_mandatory" value="1"> تحديث إجباري (Mandatory Update)
                    </label>
                    <label style="display:flex; align-items:center; gap:0.5rem; cursor:pointer; font-weight:700;">
                        <input type="checkbox" name="notify_users" value="1" checked> إرسال تنبيه للمستخدمين عند النشر
                    </label>
                </div>

                <button type="submit" class="btn btn-primary" style="font-weight:800; padding:0.85rem 2rem;">
                    🚀 حفظ ونشر الإصدار
                </button>
            </form>
        </div>

        <!-- Releases List -->
        <div class="glass-card">
            <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:1rem;">📦 قائمة الإصدارات المسجلة (<?= count($releases) ?>)</h3>
            <div class="table-responsive">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>المنصة</th>
                            <th>الإصدار</th>
                            <th>الحجم / SHA-256</th>
                            <th>التحميلات</th>
                            <th>الحالة</th>
                            <th>إجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($releases)) { ?>
                            <tr><td colspan="6" style="text-align:center; color:var(--text-muted); padding:2rem;">لا توجد إصدارات مضافة بعد.</td></tr>
                        <?php } else { ?>
                            <?php foreach ($releases as $rel) { ?>
                                <tr>
                                    <td><span class="badge badge-info"><?= strtoupper(sanitize($rel['platform'])) ?></span></td>
                                    <td>
                                        <strong>v<?= sanitize($rel['version_name']) ?></strong> (Build <?= (int) $rel['version_code'] ?>)
                                        <div style="font-size:0.78rem; color:var(--text-muted);"><?= format_arabic_date((string) $rel['release_date']) ?></div>
                                        <?php if ((int) $rel['is_mandatory'] === 1) { ?>
                                            <span class="badge badge-danger" style="font-size:0.7rem;">إجباري</span>
                                        <?php } ?>
                                    </td>
                                    <td style="max-width:240px;">
                                        <strong><?= $formatBytes((int) $rel['file_size_bytes']) ?></strong>
                                        <?php if (! empty($rel['sha256_checksum'])) { ?>
                                            <div style="font-family:monospace; font-size:0.7rem; color:var(--text-muted); word-break:break-all;">
                                                <?= sanitize(substr((string) $rel['sha256_checksum'], 0, 20)) ?>...
                                            </div>
                                        <?php } ?>
                                    </td>
                                    <td><span class="badge badge-gold"><?= number_format((int) $rel['downloads_count']) ?></span></td>
                                    <td>
                                        <span class="badge <?= $rel['status'] === 'published' ? 'badge-success' : ($rel['status'] === 'draft' ? 'badge-warning' : 'badge-secondary') ?>">
                                            <?= sanitize($rel['status']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                            <?php if ($rel['status'] !== 'published') { ?>
                                                <form method="POST" style="display:inline;">
                                                    <?= csrf_hidden_field() ?>
                                                    <input type="hidden" name="action" value="change_status">
                                                    <input type="hidden" name="release_id" value="<?= (int) $rel['id'] ?>">
                                                    <input type="hidden" name="new_status" value="published">
                                                    <button type="submit" class="btn btn-gold btn-sm">نشر</button>
                                                </form>
                                            <?php } else { ?>
                                                <form method="POST" style="display:inline;">
                                                    <?= csrf_hidden_field() ?>
                                                    <input type="hidden" name="action" value="change_status">
                                                    <input type="hidden" name="release_id" value="<?= (int) $rel['id'] ?>">
                                                    <input type="hidden" name="new_status" value="archived">
                                                    <button type="submit" class="btn btn-secondary btn-sm">أرشفة</button>
                                                </form>
                                            <?php } ?>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('هل تريد حذف هذا الإصدار نهائياً؟');">
                                                <?= csrf_hidden_field() ?>
                                                <input type="hidden" name="action" value="delete_release">
                                                <input type="hidden" name="release_id" value="<?= (int) $rel['id'] ?>">
                                                <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php } ?>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<?php require_once __DIR__.'/../includes/footer.php'; ?>
