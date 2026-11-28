<?php
$pageTitle = 'تحميل تطبيق الموبايل';
require_once __DIR__.'/config/config.php';
require_once __DIR__.'/config/database.php';
require_once __DIR__.'/config/session.php';
require_once __DIR__.'/includes/auth_check.php';
require_once __DIR__.'/includes/helpers.php';
require_once __DIR__.'/includes/csrf.php';

$db = getDB();

$publishedAndroid = [];
$publishedIos = [];
try {
    $stmtAnd = $db->query("SELECT * FROM app_releases WHERE platform = 'android' AND status = 'published' ORDER BY version_code DESC, id DESC");
    $publishedAndroid = $stmtAnd ? $stmtAnd->fetchAll() : [];

    $stmtIos = $db->query("SELECT * FROM app_releases WHERE platform = 'ios' AND status = 'published' ORDER BY version_code DESC, id DESC");
    $publishedIos = $stmtIos ? $stmtIos->fetchAll() : [];
} catch (Throwable $e) {
    $publishedAndroid = [];
    $publishedIos = [];
}

$latestAndroid = $publishedAndroid[0] ?? null;
$latestIos = $publishedIos[0] ?? null;

$installedCode = filter_input(INPUT_GET, 'current_code', FILTER_VALIDATE_INT) ?: 0;
$installedPlatform = sanitize($_GET['platform'] ?? 'android');
$updateBanner = null;
if ($installedCode > 0 && $installedPlatform === 'android' && $latestAndroid && (int) $latestAndroid['version_code'] > $installedCode) {
    $isMandatoryUpdate = ((int) ($latestAndroid['is_mandatory'] ?? 0) === 1)
        || ($installedCode < (int) ($latestAndroid['min_supported_version_code'] ?? 1));
    $updateBanner = [
        'version_name' => $latestAndroid['version_name'],
        'version_code' => (int) $latestAndroid['version_code'],
        'is_mandatory' => $isMandatoryUpdate,
    ];
}

$formatBytes = static function (int $bytes): string {
    if ($bytes <= 0) {
        return 'غير محدد';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

    return number_format($bytes / (1024 ** $power), $power >= 2 ? 2 : 0).' '.$units[$power];
};

$downloadPageUrl = rtrim(BASE_URL, '/').'/download-app';
$androidDownloadUrl = $latestAndroid
    ? (! empty($latestAndroid['file_path'])
        ? rtrim(BASE_URL, '/').'/app/download/'.$latestAndroid['id']
        : (string) ($latestAndroid['external_url'] ?? ''))
    : '';

require_once __DIR__.'/includes/header.php';
require_once __DIR__.'/includes/navbar.php';
?>

<style>
.download-page-wrap {
    max-width: 1180px;
    margin: 0 auto;
    padding: 2rem 1.25rem 3rem;
}
.app-logged-in .download-page-wrap {
    padding: 0;
    max-width: 100%;
}
.download-hero-card {
    background: linear-gradient(135deg, var(--royal-blue) 0%, #0f172a 100%);
    color: #ffffff;
    border-radius: var(--radius);
    padding: 2.25rem;
    border: 2px solid var(--gold);
    box-shadow: var(--shadow-md);
    display: grid;
    grid-template-columns: 1.5fr 1fr;
    gap: 2rem;
    align-items: center;
    margin-bottom: 2rem;
}
.download-meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 0.85rem;
    margin: 1.25rem 0;
}
.download-meta-box {
    background: rgba(255, 255, 255, 0.09);
    border: 1px solid rgba(255, 255, 255, 0.16);
    border-radius: var(--radius-sm);
    padding: 0.75rem 0.9rem;
}
.download-meta-label {
    font-size: 0.76rem;
    color: #cbd5e1;
    display: block;
}
.download-meta-value {
    font-size: 1rem;
    font-weight: 800;
    color: #fde047;
    margin-top: 0.2rem;
}
.qr-panel {
    background: #ffffff;
    color: #0f172a;
    border-radius: var(--radius);
    padding: 1.5rem;
    text-align: center;
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.25);
    border: 2px solid var(--gold);
}
.platform-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1.5rem;
    margin-bottom: 2rem;
}
.step-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}
.step-item {
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    background: var(--bg-primary);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    padding: 0.75rem 0.9rem;
    font-size: 0.9rem;
    line-height: 1.6;
}
.step-num {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    background: var(--royal-blue);
    color: #ffffff;
    font-weight: 800;
    font-size: 0.82rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 2px;
}
.checksum-box {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    background: var(--bg-primary);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    padding: 0.6rem 0.85rem;
    font-family: monospace;
    font-size: 0.78rem;
    direction: ltr;
    word-break: break-all;
}
@media (max-width: 900px) {
    .download-hero-card,
    .platform-grid {
        grid-template-columns: 1fr;
    }
}
</style>

<?php if (isLoggedIn()) { ?>
<div class="app-container app-logged-in">
    <?php require_once __DIR__.'/includes/sidebar.php'; ?>
    <main class="main-content">
<?php } else { ?>
<div style="padding-top: var(--navbar-height);">
<?php } ?>

    <div class="download-page-wrap">
        <?php if ($updateBanner) { ?>
            <div class="alert-box <?= $updateBanner['is_mandatory'] ? 'alert-box-danger' : 'alert-box-warning' ?>" style="justify-content:space-between; flex-wrap:wrap;">
                <div>
                    <strong><?= $updateBanner['is_mandatory'] ? '🚨 تحديث إجباري متوفر:' : '🔔 يتوفر إصدار أحدث من التطبيق:' ?></strong>
                    الإصدار <code>v<?= sanitize($updateBanner['version_name']) ?></code> (Build <?= (int) $updateBanner['version_code'] ?>) جاهز للتحميل الآن.
                </div>
                <?php if ($androidDownloadUrl) { ?>
                    <a href="<?= sanitize($androidDownloadUrl) ?>" class="btn btn-gold btn-sm">⬇️ تحميل التحديث الآن</a>
                <?php } ?>
            </div>
        <?php } ?>

        <div id="liveUpdateBanner" class="alert-box alert-box-info" style="display:none; justify-content:space-between; flex-wrap:wrap;">
            <span id="liveUpdateBannerText"></span>
            <a id="liveUpdateBannerBtn" href="#android-download" class="btn btn-gold btn-sm">⬇️ تحميل التحديث</a>
        </div>

        <!-- Hero Section -->
        <section class="download-hero-card">
            <div>
                <div style="display:flex; align-items:center; gap:1rem; margin-bottom:1rem;">
                    <img src="<?= BASE_URL ?>assets/images/logo.png" alt="شعار تطبيق مدرسة الشهيد إسطفانوس" style="width:72px; height:72px; object-fit:contain; border-radius:16px; background:rgba(255,255,255,0.1); padding:6px; border:2px solid var(--gold); flex-shrink:0;">
                    <div>
                        <span class="badge badge-gold" style="margin-bottom:0.35rem;">مركز التحميل الرسمي المباشر</span>
                        <h1 style="margin:0; color:#ffffff; font-weight:900; font-size:clamp(1.4rem, 3vw, 2rem);">
                            تطبيق مدرسة الشهيد إسطفانوس
                        </h1>
                    </div>
                </div>

                <p style="color:#e2e8f0; line-height:1.8; font-size:0.98rem; margin-bottom:1rem;">
                    التطبيق الرسمي المتكامل لمتابعة الشمامسة والخدام وأولياء الأمور: تسجيل الحضور بالكاميرا (QR)، متابعة رصيد الطايو، جدول خدمة القداسات، الامتحانات الأونلاين، مكتبة الكتب والألحان، والإشعارات الفورية — متزامن لحظياً مع الموقع ويدعم التصفح بدون إنترنت للبيانات المصرح بها.
                </p>

                <div class="download-meta-grid">
                    <div class="download-meta-box">
                        <span class="download-meta-label">الإصدار الحالي (Android)</span>
                        <div class="download-meta-value">
                            <?= $latestAndroid ? 'v'.sanitize($latestAndroid['version_name']).' (Build '.(int) $latestAndroid['version_code'].')' : 'قيد التجهيز' ?>
                        </div>
                    </div>
                    <div class="download-meta-box">
                        <span class="download-meta-label">تاريخ الإصدار</span>
                        <div class="download-meta-value">
                            <?= $latestAndroid ? format_arabic_date((string) $latestAndroid['release_date']) : '-' ?>
                        </div>
                    </div>
                    <div class="download-meta-box">
                        <span class="download-meta-label">حجم الملف</span>
                        <div class="download-meta-value">
                            <?= $latestAndroid ? $formatBytes((int) $latestAndroid['file_size_bytes']) : '-' ?>
                        </div>
                    </div>
                    <div class="download-meta-box">
                        <span class="download-meta-label">الحد الأدنى للنظام</span>
                        <div class="download-meta-value" style="font-size:0.88rem;">
                            <?= $latestAndroid ? sanitize($latestAndroid['min_os_version']) : 'Android 7.0+' ?> / iOS 15.0+
                        </div>
                    </div>
                </div>

                <div style="display:flex; gap:0.85rem; flex-wrap:wrap; margin-top:1.25rem;">
                    <?php if ($latestAndroid && $androidDownloadUrl !== '') { ?>
                        <a id="android-download" href="<?= sanitize($androidDownloadUrl) ?>" class="btn btn-gold" style="padding:0.9rem 1.75rem; font-size:1.05rem; font-weight:800;">
                            🤖 تحميل لأجهزة Android (APK)
                        </a>
                    <?php } else { ?>
                        <span class="badge badge-warning" style="padding:0.75rem 1.15rem; font-size:0.9rem;">
                            ⏳ لم يتم نشر ملف APK بعد من لوحة الإدارة
                        </span>
                    <?php } ?>

                    <button type="button" id="pwaInstallBtn" class="btn btn-secondary" style="display:none; font-weight:800; background:#ffffff; color:#1e3a8a;">
                        📲 تثبيت كتطبيق ويب (PWA)
                    </button>

                    <a href="#ios-install" class="btn btn-secondary" style="background:rgba(255,255,255,0.14); color:#ffffff; border-color:rgba(255,255,255,0.35);">
                        🍎 تعليمات التثبيت للآيفون (iPhone)
                    </a>

                    <?php if (($_SESSION['user']['role'] ?? '') === 'admin') { ?>
                        <a href="<?= BASE_URL ?>admin/app_releases.php" class="btn btn-secondary" style="background:rgba(251,191,36,0.2); color:#fde047; border-color:#fbbf24;">
                            ⚙️ إدارة الإصدارات ورفع APK
                        </a>
                    <?php } ?>
                </div>
            </div>

            <!-- QR Code Card -->
            <div class="qr-panel">
                <div style="font-weight:800; color:#1e3a8a; font-size:1rem; margin-bottom:0.5rem;">
                    📱 امسح الكود للتحميل من هاتفك
                </div>
                <div id="appDownloadQr" style="min-height:170px; display:flex; align-items:center; justify-content:center; margin:0.75rem 0;"></div>
                <p style="font-size:0.82rem; color:#475569; line-height:1.5; margin:0;">
                    وجّه كاميرا الهاتف نحو الرمز لفتح صفحة التحميل مباشرة على جهازك (Android أو iPhone).
                </p>
                <div style="margin-top:0.75rem; font-size:0.75rem; color:#64748b; direction:ltr; word-break:break-all;">
                    <?= sanitize($downloadPageUrl) ?>
                </div>
            </div>
        </section>

        <!-- Platform Cards: Android & iOS -->
        <div class="platform-grid">
            <!-- Android Direct APK Card -->
            <div class="glass-card" style="border-top:4px solid #16a34a;">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; margin-bottom:1rem;">
                    <h2 style="color:var(--royal-blue); font-weight:800; margin:0;">🤖 توزيع Android المباشر (APK)</h2>
                    <span class="badge badge-success">تثبيت مباشر بدون متجر</span>
                </div>

                <?php if ($latestAndroid) { ?>
                    <div style="background:var(--bg-primary); border:1px solid var(--border-color); border-radius:var(--radius-sm); padding:1rem; margin-bottom:1rem;">
                        <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.6rem;">
                            <strong>الإصدار: <span style="color:var(--royal-blue);">v<?= sanitize($latestAndroid['version_name']) ?></span></strong>
                            <span class="badge badge-gold">Build #<?= (int) $latestAndroid['version_code'] ?></span>
                        </div>
                        <div style="font-size:0.85rem; color:var(--text-secondary); margin-bottom:0.5rem;">
                            <strong>تاريخ الإصدار:</strong> <?= format_arabic_date((string) $latestAndroid['release_date']) ?> |
                            <strong>الحد الأدنى:</strong> <?= sanitize($latestAndroid['min_os_version']) ?> |
                            <strong>الحجم:</strong> <?= $formatBytes((int) $latestAndroid['file_size_bytes']) ?> |
                            <strong>التحميلات:</strong> <?= number_format((int) $latestAndroid['downloads_count']) ?>
                        </div>
                        <?php if (! empty($latestAndroid['sha256_checksum'])) { ?>
                            <div style="font-size:0.8rem; font-weight:700; color:var(--text-muted); margin-bottom:0.35rem;">
                                🔒 بصمة التحقق الأمنية (SHA-256 Checksum):
                            </div>
                            <div class="checksum-box">
                                <span id="sha256Text"><?= sanitize($latestAndroid['sha256_checksum']) ?></span>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="copySha256()" style="flex-shrink:0; font-family:'Cairo', sans-serif;">نسخ</button>
                            </div>
                        <?php } ?>
                    </div>

                    <div style="margin-bottom:1.25rem;">
                        <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:0.5rem;">✨ ما الجديد في هذا الإصدار</h3>
                        <div style="background:var(--bg-surface); border:1px solid var(--border-color); border-right:4px solid var(--gold); padding:0.9rem 1rem; border-radius:var(--radius-sm); white-space:pre-line; font-size:0.92rem; line-height:1.7;">
                            <?= sanitize($latestAndroid['changelog']) ?>
                        </div>
                    </div>
                <?php } ?>

                <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:0.75rem;">📋 خطوات التثبيت على أندرويد</h3>
                <ol class="step-list">
                    <li class="step-item"><span class="step-num">1</span><span>اضغط على زر <strong>تحميل لأجهزة Android (APK)</strong> أعلاه وانتظر اكتمال تنزيل الملف عبر الاتصال الآمن HTTPS.</span></li>
                    <li class="step-item"><span class="step-num">2</span><span>افتح ملف <code>deacons-school.apk</code> من شريط الإشعارات أو تطبيق <strong>الملفات / التنزيلات</strong>.</span></li>
                    <li class="step-item"><span class="step-num">3</span><span>عند ظهور رسالة الحماية لأول مرة، اختر <strong>الإعدادات ← السماح بتثبيت التطبيقات من هذا المصدر</strong> (للمتصفح أو مدير الملفات).</span></li>
                    <li class="step-item"><span class="step-num">4</span><span>اضغط <strong>تثبيت (Install)</strong> ثم افتح التطبيق وسجل الدخول بنفس حسابك في الموقع.</span></li>
                </ol>
            </div>

            <!-- iOS Distribution & PWA Instructions Card -->
            <div id="ios-install" class="glass-card" style="border-top:4px solid var(--royal-blue);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; margin-bottom:1rem;">
                    <h2 style="color:var(--royal-blue); font-weight:800; margin:0;">🍎 التثبيت على أجهزة آيفون (iOS)</h2>
                    <span class="badge badge-info">تطبيق ويب متقدم (PWA)</span>
                </div>

                <div class="alert-box alert-box-info" style="font-size:0.88rem;">
                    <span>ℹ️ نظراً لسياسات أمان شركة Apple، لا يمكن تثبيت ملفات <code>.ipa</code> مباشرة من متصفح الويب لأي مستخدم دون توقيع خاص. الطريقة الرسمية المدعومة لجميع هواتف iPhone هي تثبيت <strong>تطبيق الويب المتقدم (PWA)</strong> عبر متصفح Safari.</span>
                </div>

                <div style="font-size:0.86rem; color:var(--text-secondary); margin-bottom:1rem; background:var(--bg-primary); padding:0.75rem 0.9rem; border-radius:var(--radius-sm); border:1px solid var(--border-color);">
                    <strong>الحد الأدنى المدعوم للآيفون:</strong> <code>iOS 15.0+</code> (والإشعارات الفورية للـ PWA تتطلب <code>iOS 16.4+</code> بعد إضافة التطبيق للشاشة الرئيسية).
                    <?php if ($latestIos) { ?>
                        <div style="margin-top:0.35rem;">
                            <strong>إصدار iOS المسجل:</strong> v<?= sanitize($latestIos['version_name']) ?> (<?= format_arabic_date((string) $latestIos['release_date']) ?>)
                        </div>
                    <?php } ?>
                </div>

                <h3 style="color:var(--royal-blue); font-weight:800; margin-bottom:0.75rem;">📲 خطوات الإضافة إلى الشاشة الرئيسية (Safari)</h3>
                <ol class="step-list" style="margin-bottom:1.25rem;">
                    <li class="step-item"><span class="step-num">1</span><span>افتح موقع المدرسة في متصفح <strong>Safari</strong> على جهاز iPhone أو iPad.</span></li>
                    <li class="step-item"><span class="step-num">2</span><span>اضغط على أيقونة <strong>المشاركة (Share ⬆️)</strong> في شريط Safari السفلي.</span></li>
                    <li class="step-item"><span class="step-num">3</span><span>مرر للأسفل واختر <strong>إضافة إلى الشاشة الرئيسية (Add to Home Screen ➕)</strong>.</span></li>
                    <li class="step-item"><span class="step-num">4</span><span>اضغط <strong>إضافة (Add)</strong>؛ سيظهر التطبيق بأيقونته الكاملة ويعمل بوضع مستقل (Standalone) مع دعم الإشعارات والتصفح بدون إنترنت للصفحات المحفوظة.</span></li>
                </ol>

                <div style="background:var(--bg-primary); border:1px solid var(--border-color); border-radius:var(--radius-sm); padding:0.9rem 1rem; margin-bottom:1.1rem;">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:0.75rem; flex-wrap:wrap;">
                        <div>
                            <strong style="color:var(--royal-blue); font-size:0.9rem;">🔔 تفعيل الإشعارات الفورية (iPhone PWA والويب)</strong>
                            <div style="font-size:0.8rem; color:var(--text-muted); margin-top:0.2rem;">على iPhone يجب فتح التطبيق من أيقونة الشاشة الرئيسية أولاً ثم الضغط هنا (iOS 16.4+).</div>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm" data-enable-webpush="true">تفعيل الإشعارات</button>
                    </div>
                    <div id="webPushStatus" style="font-size:0.82rem; font-weight:700; margin-top:0.45rem;"></div>
                </div>

                <details style="background:var(--bg-primary); border:1px solid var(--border-color); border-radius:var(--radius-sm); padding:0.85rem 1rem;">
                    <summary style="cursor:pointer; font-weight:800; color:var(--royal-blue); font-size:0.9rem;">
                        🛠️ مسارات التوزيع الأصلية المستقبلية للآيفون (iOS Native Options)
                    </summary>
                    <div style="font-size:0.85rem; color:var(--text-secondary); line-height:1.7; margin-top:0.75rem;">
                        تم تجهيز مشروع Capacitor للآيفون (<code>ios/</code>) لدعم أي مسار مستقبلي عند توفر حساب مطور Apple وبيئة macOS/Xcode:
                        <ul style="padding-right:1.25rem; margin-top:0.4rem;">
                            <li><strong>Ad Hoc Distribution:</strong> يتطلب حساب Apple Developer (\$99/سنة) وتسجيل UDID كل جهاز (بحد أقصى 100 جهاز iPhone سنوياً).</li>
                            <li><strong>TestFlight:</strong> توزيع خاص بدون نشر عام على App Store حتى 10,000 مختبر عبر رابط دعوة رسمي.</li>
                            <li><strong>Apple Developer Enterprise Program:</strong> متاح فقط للمؤسسات المؤهلة رسمياً (\$299/سنة) لتوزيع التطبيق على موظفيها الداخليين حصراً (لا ينطبق على أولياء الأمور والطلاب الخارجيين وفق شروط Apple).</li>
                        </ul>
                    </div>
                </details>
            </div>
        </div>

        <!-- Release History -->
        <div class="glass-card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:1rem;">
                <h2 style="color:var(--royal-blue); font-weight:800; margin:0;">📜 سجل الإصدارات السابقة (Release History)</h2>
                <span class="badge badge-gold"><?= count($publishedAndroid) + count($publishedIos) ?> إصدار منشور</span>
            </div>

            <?php $allHistory = array_merge($publishedAndroid, $publishedIos); ?>
            <?php if (empty($allHistory)) { ?>
                <p style="text-align:center; color:var(--text-muted); padding:2rem; margin:0;">
                    لا توجد إصدارات منشورة في السجل حتى الآن.
                </p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>المنصة</th>
                                <th>الإصدار</th>
                                <th>تاريخ النشر</th>
                                <th>الحجم</th>
                                <th>أهم التحديثات</th>
                                <th>التحميل</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allHistory as $rel) {
                                $relUrl = ! empty($rel['file_path'])
                                    ? rtrim(BASE_URL, '/').'/app/download/'.$rel['id']
                                    : (string) ($rel['external_url'] ?? '');
                                ?>
                                <tr>
                                    <td>
                                        <span class="badge <?= $rel['platform'] === 'android' ? 'badge-success' : 'badge-info' ?>">
                                            <?= $rel['platform'] === 'android' ? 'Android' : strtoupper((string) $rel['platform']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong>v<?= sanitize($rel['version_name']) ?></strong>
                                        <div style="font-size:0.75rem; color:var(--text-muted);">Build <?= (int) $rel['version_code'] ?></div>
                                        <?php if ((int) ($rel['is_mandatory'] ?? 0) === 1) { ?>
                                            <span class="badge badge-danger" style="font-size:0.7rem;">تحديث إجباري</span>
                                        <?php } ?>
                                    </td>
                                    <td><?= format_arabic_date((string) $rel['release_date']) ?></td>
                                    <td><?= $formatBytes((int) $rel['file_size_bytes']) ?></td>
                                    <td style="max-width:340px; white-space:pre-line; font-size:0.86rem;"><?= sanitize($rel['changelog']) ?></td>
                                    <td>
                                        <?php if ($relUrl !== '') { ?>
                                            <a href="<?= sanitize($relUrl) ?>" class="btn btn-primary btn-sm">⬇️ تحميل</a>
                                        <?php } else { ?>
                                            <span style="color:var(--text-muted); font-size:0.82rem;">PWA</span>
                                        <?php } ?>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </div>

<?php if (isLoggedIn()) { ?>
    </main>
</div>
<?php } else { ?>
</div>
<?php } ?>

<script src="<?= BASE_URL ?>assets/js/qrcode.min.js?v=<?= file_exists(__DIR__.'/assets/js/qrcode.min.js') ? filemtime(__DIR__.'/assets/js/qrcode.min.js') : '2.0' ?>"></script>
<script>
    function copySha256() {
        const el = document.getElementById('sha256Text');
        if (!el) return;
        const text = el.textContent.trim();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => alert('تم نسخ بصمة SHA-256 بنجاح!'));
        } else {
            prompt('انسخ بصمة SHA-256:', text);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (window.QRCodeGenerator) {
            QRCodeGenerator.render('appDownloadQr', '<?= sanitize($downloadPageUrl) ?>', 165);
        }

        // Handle PWA Install Prompt if supported
        let deferredPrompt = null;
        const installBtn = document.getElementById('pwaInstallBtn');
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            if (installBtn) installBtn.style.display = 'inline-flex';
        });
        if (installBtn) {
            installBtn.addEventListener('click', async () => {
                if (!deferredPrompt) return;
                deferredPrompt.prompt();
                await deferredPrompt.userChoice;
                deferredPrompt = null;
                installBtn.style.display = 'none';
            });
        }

        // Dynamic version check if native shell provides installed build metadata
        const installedCode = Number(localStorage.getItem('deacons_app_version_code') || 0);
        if (installedCode > 0) {
            const baseUrl = document.querySelector('meta[name="base-url"]')?.getAttribute('content') || '/';
            fetch(baseUrl + 'api/v1/app/version-check?platform=android&version_code=' + installedCode)
                .then(r => r.json())
                .then(res => {
                    const info = res?.data;
                    if (info?.update_available && info?.latest_release) {
                        const banner = document.getElementById('liveUpdateBanner');
                        const text = document.getElementById('liveUpdateBannerText');
                        const btn = document.getElementById('liveUpdateBannerBtn');
                        if (banner && text && btn) {
                            text.textContent = (info.is_mandatory ? '🚨 تحديث إجباري: ' : '🔔 يتوفر إصدار جديد: ')
                                + 'v' + info.latest_release.version_name + ' (Build ' + info.latest_release.version_code + ')';
                            btn.href = info.latest_release.download_url || '#android-download';
                            banner.style.display = 'flex';
                        }
                    }
                })
                .catch(() => {});
        }
    });
</script>

<?php require_once __DIR__.'/includes/footer.php'; ?>
