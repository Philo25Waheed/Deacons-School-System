<?php

use App\Events\NotificationCreated;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

// Helper Functions

require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/database.php';

/**
 * XSS Sanitization helper
 */
if (! function_exists('sanitize')) {
    function sanitize(?string $data): string
    {
        if ($data === null) {
            return '';
        }

        return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
    }
}

/**
 * CSV Formula Injection (DDE) Neutralization helper
 * Prevents execution of formulas starting with =, +, -, @, \t, \r in Microsoft Excel / LibreOffice
 */
if (! function_exists('sanitize_csv_cell')) {
    function sanitize_csv_cell($value): string
    {
        if ($value === null) {
            return '';
        }

        $str = (string) $value;
        $trimmed = ltrim($str);

        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }
}

if (! function_exists('sanitize_csv_row')) {
    function sanitize_csv_row(array $row): array
    {
        return array_map('sanitize_csv_cell', $row);
    }
}

if (! function_exists('log_action')) {
    function log_action(?int $userId, string $action, string $details = ''): void
    {
        try {
            if (function_exists('getDB')) {
                $db = getDB();
                $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
                $stmt = $db->prepare('INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $action, $details, $ip]);
            }
        } catch (Throwable $e) {
            // Silently fail logging if DB issues occur to avoid breaking execution
        }
    }
}

if (! function_exists('normalize_phone')) {
    /**
     * Normalize phone numbers (convert Arabic/Persian digits, strip formatting, normalize +20/20 Egyptian prefix).
     */
    function normalize_phone(?string $phone): string
    {
        if ($phone === null) {
            return '';
        }

        $trimmed = trim($phone);
        if ($trimmed === '') {
            return '';
        }

        $arabicDigits = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $latinDigits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $converted = str_replace($arabicDigits, $latinDigits, $trimmed);

        $digits = preg_replace('/[^0-9]/', '', $converted) ?? '';
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0020') && strlen($digits) >= 14) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $digits = substr($digits, 1);
        } elseif (str_starts_with($digits, '1') && strlen($digits) === 10) {
            $digits = '0'.$digits;
        }

        return $digits;
    }
}

if (! function_exists('phone_lookup_variants')) {
    /**
     * Build common stored variants for a normalized phone number to match legacy unnormalized rows.
     *
     * @return array<int, string>
     */
    function phone_lookup_variants(string $normalizedPhone): array
    {
        if ($normalizedPhone === '') {
            return [];
        }

        $variants = [$normalizedPhone];
        if (str_starts_with($normalizedPhone, '0') && strlen($normalizedPhone) === 11) {
            $variants[] = '2'.$normalizedPhone;
            $variants[] = '+2'.$normalizedPhone;
            $variants[] = '002'.$normalizedPhone;
        }

        return array_values(array_unique($variants));
    }
}

if (! function_exists('is_valid_egyptian_phone')) {
    /**
     * Validate that a normalized phone number is a valid 11-digit Egyptian mobile number.
     */
    function is_valid_egyptian_phone(string $normalizedPhone): bool
    {
        return preg_match('/^01[0125][0-9]{8}$/', $normalizedPhone) === 1;
    }
}

if (! function_exists('dispatch_mobile_push')) {
    /**
     * Dispatch queued push notification (FCM + APNs + Web Push) when Laravel container is booted.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     */
    function dispatch_mobile_push(array $userIds, string $title, string $message, string $url = '/', array $data = []): void
    {
        try {
            if (! class_exists(Container::class)) {
                return;
            }
            $container = Container::getInstance();
            if (! $container || ! $container->bound('events')) {
                return;
            }

            if (class_exists(NotificationCreated::class)) {
                foreach ($userIds as $uid) {
                    $uid = (int) $uid;
                    if ($uid > 0) {
                        $container->make('events')->dispatch(
                            new NotificationCreated($uid, $title, $message, $url)
                        );
                    }
                }
            }

            if (class_exists(SendPushNotificationJob::class) && function_exists('dispatch')) {
                dispatch(new SendPushNotificationJob($userIds, $title, $message, $url, $data));
            }
        } catch (Throwable $e) {
            // Non-blocking realtime/push dispatch
        }
    }
}

if (! function_exists('send_notification')) {
    /**
     * Insert a notification for a specific user and forward to realtime/push channels.
     */
    function send_notification(int $userId, string $title, string $message, ?PDO $db = null): void
    {
        try {
            $db = $db ?? getDB();
            $db->prepare('INSERT INTO notifications (user_id, title, message) VALUES (?, ?, ?)')
                ->execute([$userId, $title, $message]);
        } catch (Throwable $e) {
            // Silently fail notification insert
        }

        dispatch_mobile_push([$userId], $title, $message, '/student/notifications.php', ['type' => 'notification']);
    }
}

if (! function_exists('notify_admins')) {
    /**
     * Send a notification to all active admin users.
     */
    function notify_admins(string $title, string $message, ?PDO $db = null): void
    {
        try {
            $db = $db ?? getDB();
            $adminIds = $db->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($adminIds as $adminId) {
                send_notification((int) $adminId, $title, $message, $db);
            }
        } catch (Throwable $e) {
            // Silently fail admin notification
        }
    }
}

if (! function_exists('auto_link_parents')) {
    function auto_link_parents(int $userId): void
    {
        try {
            $db = getDB();
            $stmt = $db->prepare('SELECT id, full_name, role, phone, father_phone, mother_phone FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (! $user) {
                return;
            }

            if ($user['role'] === 'student') {
                $linkByPhone = static function (string $rawPhone, string $relationship) use ($db, $user): void {
                    $normalized = normalize_phone($rawPhone);
                    $variants = phone_lookup_variants($normalized);
                    if ($variants === []) {
                        return;
                    }

                    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
                    $pStmt = $db->prepare("SELECT id FROM users WHERE role = 'parent' AND phone IN ({$placeholders}) LIMIT 1");
                    $pStmt->execute($variants);
                    $parentId = $pStmt->fetchColumn();

                    if ($parentId) {
                        $insStmt = $db->prepare('INSERT IGNORE INTO parent_student (parent_id, student_id, relationship) VALUES (?, ?, ?)');
                        $insStmt->execute([$parentId, $user['id'], $relationship]);
                        if ($insStmt->rowCount() > 0) {
                            send_notification(
                                (int) $parentId,
                                'تم ربط حساب ابنكم تلقائياً 👨‍👩‍👦',
                                "تم ربط حسابكم بحساب الشماس/الطالب ({$user['full_name']}) بنجاح عن طريق رقم الهاتف.",
                                $db
                            );
                        }
                    }
                };

                if (! empty($user['father_phone'])) {
                    $linkByPhone((string) $user['father_phone'], 'والد (أب)');
                }

                if (! empty($user['mother_phone'])) {
                    $linkByPhone((string) $user['mother_phone'], 'والدة (أم)');
                }
            } elseif ($user['role'] === 'parent') {
                $normalizedParentPhone = normalize_phone((string) ($user['phone'] ?? ''));
                $variants = phone_lookup_variants($normalizedParentPhone);
                if ($variants === []) {
                    return;
                }

                $placeholders = implode(', ', array_fill(0, count($variants), '?'));
                $sStmt = $db->prepare("SELECT id, full_name, father_phone, mother_phone FROM users WHERE role = 'student' AND (father_phone IN ({$placeholders}) OR mother_phone IN ({$placeholders}))");
                $sStmt->execute(array_merge($variants, $variants));
                $matchedStudents = $sStmt->fetchAll();

                foreach ($matchedStudents as $stu) {
                    $rel = (normalize_phone((string) ($stu['father_phone'] ?? '')) === $normalizedParentPhone)
                        ? 'والد (أب)'
                        : 'والدة (أم)';
                    $insStmt = $db->prepare('INSERT IGNORE INTO parent_student (parent_id, student_id, relationship) VALUES (?, ?, ?)');
                    $insStmt->execute([$user['id'], $stu['id'], $rel]);
                    if ($insStmt->rowCount() > 0) {
                        send_notification(
                            (int) $user['id'],
                            'تم ربط حساب ابنكم تلقائياً 👨‍👩‍👦',
                            "تم ربط حسابكم بحساب الشماس/الطالب ({$stu['full_name']}) بنجاح عن طريق رقم الهاتف.",
                            $db
                        );
                    }
                }
            }
        } catch (Throwable $e) {
            // Silently catch mapping error
        }
    }
}

if (! function_exists('sync_all_parent_student_links')) {
    /**
     * Re-run auto_link_parents across all student accounts and return count of new links created.
     */
    function sync_all_parent_student_links(?PDO $db = null): int
    {
        try {
            $db = $db ?? getDB();
            $before = (int) $db->query('SELECT COUNT(*) FROM parent_student')->fetchColumn();
            $studentIds = $db->query("SELECT id FROM users WHERE role = 'student'")->fetchAll(PDO::FETCH_COLUMN);

            foreach ($studentIds as $studentId) {
                auto_link_parents((int) $studentId);
            }

            $after = (int) $db->query('SELECT COUNT(*) FROM parent_student')->fetchColumn();

            return max(0, $after - $before);
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (! function_exists('send_json')) {
    function send_json(array $response, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (! function_exists('build_whatsapp_link')) {
    function build_whatsapp_link(string $phone, string $message): string
    {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (! str_starts_with($cleanPhone, '20') && strlen($cleanPhone) === 11) {
            $cleanPhone = '2'.$cleanPhone;
        }

        return 'https://api.whatsapp.com/send?phone='.urlencode($cleanPhone).'&text='.urlencode($message);
    }
}

if (! function_exists('format_arabic_date')) {
    function format_arabic_date(string $dateStr): string
    {
        $time = strtotime($dateStr);
        $months = [
            'Jan' => 'يناير', 'Feb' => 'فبراير', 'Mar' => 'مارس', 'Apr' => 'أبريل',
            'May' => 'مايو', 'Jun' => 'يونيو', 'Jul' => 'يوليو', 'Aug' => 'أغسطس',
            'Sep' => 'سبتمبر', 'Oct' => 'أكتوبر', 'Nov' => 'نوفمبر', 'Dec' => 'ديسمبر',
        ];
        $monthEn = date('M', $time);
        $monthAr = $months[$monthEn] ?? $monthEn;

        return date('d', $time).' '.$monthAr.' '.date('Y', $time);
    }
}

/**
 * Get assigned class IDs for a servant
 *
 * @return int[]
 */
if (! function_exists('get_servant_assigned_class_ids')) {
    function get_servant_assigned_class_ids(int $servantId): array
    {
        try {
            $db = getDB();
            $stmt = $db->prepare('SELECT class_id FROM servant_classes WHERE servant_id = ?');
            $stmt->execute([$servantId]);
            $assigned = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

            // Also include direct class_id from users table if assigned
            $uStmt = $db->prepare('SELECT class_id FROM users WHERE id = ?');
            $uStmt->execute([$servantId]);
            $directClass = $uStmt->fetchColumn();
            if ($directClass && ! in_array((int) $directClass, $assigned, true)) {
                $assigned[] = (int) $directClass;
                try {
                    $db->prepare('INSERT IGNORE INTO servant_classes (servant_id, class_id) VALUES (?, ?)')->execute([$servantId, (int) $directClass]);
                } catch (Throwable $e) {
                    // Ignore duplicate or foreign key errors
                }
            }

            return $assigned;
        } catch (Exception $e) {
            return [];
        }
    }
}

/**
 * Get accessible class IDs for current or specified user
 * Returns null for admin (unrestricted full access), or array of class IDs for servant
 *
 * @return int[]|null
 */
if (! function_exists('get_user_accessible_class_ids')) {
    function get_user_accessible_class_ids(?array $user = null): ?array
    {
        $user = $user ?? ($_SESSION['user'] ?? null);
        if (! $user) {
            return [];
        }

        if (($user['role'] ?? '') === 'admin') {
            return null; // Full unrestricted access
        }

        return get_servant_assigned_class_ids((int) $user['id']);
    }
}

/**
 * Check if a servant/admin has access to a specific class
 */
if (! function_exists('can_servant_access_class')) {
    function can_servant_access_class(int $userId, ?int $classId, string $role = 'servant'): bool
    {
        if ($role === 'admin') {
            return true;
        }

        if (! $classId) {
            return false;
        }

        $assignedClassIds = get_servant_assigned_class_ids($userId);

        return in_array($classId, $assignedClassIds, true);
    }
}

/**
 * Check if a servant/admin has access to a specific student
 */
if (! function_exists('can_servant_access_student')) {
    function can_servant_access_student(int $userId, int $studentId, string $role = 'servant'): bool
    {
        if ($role === 'admin') {
            return true;
        }

        try {
            $db = getDB();
            $stmt = $db->prepare('SELECT class_id FROM users WHERE id = ? AND role = "student"');
            $stmt->execute([$studentId]);
            $studentClassId = $stmt->fetchColumn();

            if (! $studentClassId) {
                return false;
            }

            return can_servant_access_class($userId, (int) $studentClassId, $role);
        } catch (Exception $e) {
            return false;
        }
    }
}

/**
 * Generate a unique user code (3 letters + 4 digits: e.g. STU-1024, SRV-2015, PRN-3012, ADM-1001)
 */
if (! function_exists('generate_unique_user_code')) {
    function generate_unique_user_code(string $role = 'student', ?PDO $db = null): string
    {
        $db = $db ?? getDB();
        $prefix = match ($role) {
            'student' => 'STU',
            'servant' => 'SRV',
            'parent' => 'PRN',
            'admin' => 'ADM',
            default => 'USR',
        };

        for ($i = 0; $i < 100; $i++) {
            $digits = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
            $code = "{$prefix}-{$digits}";
            $stmt = $db->prepare('SELECT COUNT(*) FROM users WHERE qr_code_token = ?');
            $stmt->execute([$code]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $code;
            }
        }

        $stmtMax = $db->prepare('SELECT qr_code_token FROM users WHERE qr_code_token LIKE ? ORDER BY id DESC LIMIT 1');
        $stmtMax->execute(["{$prefix}-%"]);
        $lastCode = $stmtMax->fetchColumn();
        $lastNum = $lastCode ? (int) substr($lastCode, 4) : 1000;

        return "{$prefix}-".($lastNum + 1);
    }
}

/**
 * Trigger daily birthday notifications for students whose birthday is today:
 * 1. Personal congratulation notification to the birthday student.
 * 2. Notification to classmates in the same class to congratulate their friend.
 * 3. Notification to the servant(s) responsible for that class.
 */
if (! function_exists('trigger_daily_birthday_notifications')) {
    function trigger_daily_birthday_notifications(?PDO $db = null, bool $force = false): void
    {
        static $alreadyRunInRequest = false;
        if (! $force && $alreadyRunInRequest) {
            return;
        }
        $alreadyRunInRequest = true;

        try {
            $db = $db ?? getDB();
            $todayMD = date('m-d');
            $todayYear = date('Y');

            // For cross-database compatibility (MySQL vs SQLite date formatting)
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $dateCondition = ($driver === 'mysql')
                ? "DATE_FORMAT(u.dob, '%m-%d') = ?"
                : "strftime('%m-%d', u.dob) = ?";

            $stmt = $db->prepare("
                SELECT u.id, u.full_name, u.email, u.class_id, u.dob, c.name_ar as class_name, g.name_ar as grade_name
                FROM users u
                LEFT JOIN classes c ON u.class_id = c.id
                LEFT JOIN grades g ON u.grade_id = g.id
                WHERE u.role = 'student' 
                  AND u.status = 'active'
                  AND u.dob IS NOT NULL 
                  AND {$dateCondition}
            ");
            $stmt->execute([$todayMD]);
            $birthdayStudents = $stmt->fetchAll();

            if (empty($birthdayStudents)) {
                return;
            }

            // Prepared check and insert statements
            $checkNotifStmt = $db->prepare('
                SELECT COUNT(*) FROM notifications 
                WHERE user_id = ? AND title = ? AND created_at >= ?
            ');
            $insertNotifStmt = $db->prepare('
                INSERT INTO notifications (user_id, title, message) 
                VALUES (?, ?, ?)
            ');

            $todayStart = date('Y-m-d 00:00:00');

            foreach ($birthdayStudents as $student) {
                $studentId = (int) $student['id'];
                $studentName = $student['full_name'];
                $classId = (int) ($student['class_id'] ?? 0);
                $className = ($student['grade_name'] ? $student['grade_name'].' - ' : '').($student['class_name'] ?? 'الفصل');

                // 1. Notification & Email to the Birthday Student
                $titleToStudent = '🎂 سنة حلوة مع بابا يسوع! 🎉';
                $checkNotifStmt->execute([$studentId, $titleToStudent, $todayStart]);
                if ((int) $checkNotifStmt->fetchColumn() === 0) {
                    $msgToStudent = "كل سنة وأنت طيب وبخير يا شماسنا المبارك {$studentName}! 🌟 أسرة مدرسة الشهيد إسطفانوس تتمنى لك عاماً سعيداً ملئ بالبركة والنعمة والنمو الروحي في خدمة كنيستنا المقدسة. 🎈";
                    $insertNotifStmt->execute([$studentId, $titleToStudent, $msgToStudent]);
                    if (! empty($student['email'])) {
                        send_system_email((string) $student['email'], $titleToStudent, $msgToStudent, (string) $studentName);
                    }
                }

                if ($classId > 0) {
                    // 2. Notification to Classmates in the same class (excluding birthday student)
                    $cmStmt = $db->prepare("
                        SELECT id FROM users 
                        WHERE role = 'student' 
                          AND status = 'active' 
                          AND class_id = ? 
                          AND id != ?
                    ");
                    $cmStmt->execute([$classId, $studentId]);
                    $classmateIds = $cmStmt->fetchAll(PDO::FETCH_COLUMN);

                    $titleToClassmates = "🎂 عيد ميلاد زميلكم {$studentName}! 🎈";
                    $msgToClassmates = "النهارده عيد ميلاد صديقكم وزميلكم في الفصل الشماس {$studentName} ({$className})! 🎉 متنسوش تباركوا له وتقولوا له كل سنة وأنت طيب وبخير! 🌟";

                    foreach ($classmateIds as $cId) {
                        $checkNotifStmt->execute([(int) $cId, $titleToClassmates, $todayStart]);
                        if ((int) $checkNotifStmt->fetchColumn() === 0) {
                            $insertNotifStmt->execute([(int) $cId, $titleToClassmates, $msgToClassmates]);
                        }
                    }

                    // 3. Notification to Servant(s) responsible for this class
                    $srvStmt = $db->prepare("
                        SELECT DISTINCT u.id 
                        FROM users u
                        LEFT JOIN servant_classes sc ON u.id = sc.servant_id
                        WHERE u.role = 'servant' 
                          AND u.status = 'active'
                          AND (sc.class_id = ? OR u.class_id = ?)
                    ");
                    $srvStmt->execute([$classId, $classId]);
                    $servantIds = $srvStmt->fetchAll(PDO::FETCH_COLUMN);

                    $titleToServant = "🎂 عيد ميلاد مخدومك: {$studentName} 🎉";
                    $msgToServant = "تنبيه خادم الفصل: اليوم يوافق عيد ميلاد الشماس المبارك {$studentName} في فصل ({$className}). 🎈 يرجى الافتقاد وتهنئته تليفونياً أو في الكنيسة. 🕊️";

                    foreach ($servantIds as $sId) {
                        $checkNotifStmt->execute([(int) $sId, $titleToServant, $todayStart]);
                        if ((int) $checkNotifStmt->fetchColumn() === 0) {
                            $insertNotifStmt->execute([(int) $sId, $titleToServant, $msgToServant]);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Silently fail to avoid breaking page render
        }
    }
}

/**
 * Check if Tayo Exhibition / Store is visible & enabled for students
 */
if (! function_exists('is_store_enabled')) {
    function is_store_enabled(?PDO $db = null): bool
    {
        try {
            $db = $db ?? getDB();
            $stmt = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "store_enabled"');
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val === false || $val === null) {
                return true; // Default is enabled (visible)
            }

            return (string) $val === '1';
        } catch (Throwable $e) {
            return true; // Fallback to enabled
        }
    }
}

/**
 * Set Tayo Exhibition / Store visibility (Admin toggle)
 */
if (! function_exists('set_store_enabled')) {
    function set_store_enabled(bool $enabled, ?PDO $db = null): bool
    {
        try {
            $db = $db ?? getDB();
            $db->exec('CREATE TABLE IF NOT EXISTS system_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT NULL
            )');
            $stmt = $db->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES ("store_enabled", ?)');

            return $stmt->execute([$enabled ? '1' : '0']);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (! function_exists('is_post_request')) {
    /**
     * Check whether the current HTTP request is a POST request.
     */
    function is_post_request(): bool
    {
        $isLaravelBound = function_exists('app') && app()->bound('request');

        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || ($isLaravelBound && request()->isMethod('POST'));
    }
}

if (! function_exists('get_client_ip')) {
    /**
     * Resolve the current client IP address.
     */
    function get_client_ip(): string
    {
        if (function_exists('app') && app()->bound('request')) {
            return (string) request()->ip();
        }

        return (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    }
}

if (! function_exists('rate_limit_check')) {
    /**
     * Return remaining lockout seconds if rate-limited, or 0 if allowed.
     */
    function rate_limit_check(string $key, int $maxAttempts = 5, int $decaySeconds = 900): int
    {
        if (function_exists('app') && app()->bound('rate_limiter') && class_exists(RateLimiter::class)) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                return max(1, (int) RateLimiter::availableIn($key));
            }

            return 0;
        }

        $attempts = $_SESSION['rate_limits'][$key] ?? ['count' => 0, 'last_attempt' => 0];
        $elapsed = time() - (int) $attempts['last_attempt'];
        if ((int) $attempts['count'] >= $maxAttempts && $elapsed < $decaySeconds) {
            return max(1, $decaySeconds - $elapsed);
        }

        return 0;
    }
}

if (! function_exists('rate_limit_hit')) {
    /**
     * Record an attempt against the given rate-limit key.
     */
    function rate_limit_hit(string $key, int $decaySeconds = 900): void
    {
        if (function_exists('app') && app()->bound('rate_limiter') && class_exists(RateLimiter::class)) {
            RateLimiter::hit($key, $decaySeconds);

            return;
        }

        $prev = $_SESSION['rate_limits'][$key] ?? ['count' => 0, 'last_attempt' => 0];
        $expired = (time() - (int) $prev['last_attempt']) >= $decaySeconds;
        $_SESSION['rate_limits'][$key] = [
            'count' => $expired ? 1 : ((int) $prev['count'] + 1),
            'last_attempt' => time(),
        ];
    }
}

if (! function_exists('rate_limit_clear')) {
    /**
     * Clear attempts for the given rate-limit key.
     */
    function rate_limit_clear(string $key): void
    {
        if (function_exists('app') && app()->bound('rate_limiter') && class_exists(RateLimiter::class)) {
            RateLimiter::clear($key);
        }

        unset($_SESSION['rate_limits'][$key]);
    }
}

if (! function_exists('upload_profile_image')) {
    /**
     * Validate and store an uploaded profile image.
     *
     * @param  array<string, mixed>  $file
     * @return array{filename: ?string, error: ?string}
     */
    function upload_profile_image(array $file, string $prefix = 'avatar'): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['filename' => null, 'error' => null];
        }

        $tmpFile = (string) ($file['tmp_name'] ?? '');
        $fileSize = (int) ($file['size'] ?? 0);
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        $finfoMime = function_exists('mime_content_type') ? mime_content_type($tmpFile) : 'image/jpeg';

        if ($fileSize > 3 * 1024 * 1024) {
            return ['filename' => null, 'error' => 'حجم الصورة الشخصية يجب ألا يتجاوز 3 ميجابايت.'];
        }

        if (! in_array($ext, $allowedExts, true) || ! in_array($finfoMime, $allowedMimes, true) || @getimagesize($tmpFile) === false) {
            return ['filename' => null, 'error' => 'نوع ملف الصورة غير صالح. يرجى اختيار صورة حقيقية بصيغة JPG أو PNG أو WebP فقط.'];
        }

        $profileDir = (defined('UPLOAD_PATH') ? UPLOAD_PATH : __DIR__.'/../uploads/').'profile/';
        if (! is_dir($profileDir)) {
            mkdir($profileDir, 0777, true);
        }

        $filename = $prefix.'_'.time().'_'.bin2hex(random_bytes(4)).'.'.$ext;
        if (! move_uploaded_file($tmpFile, $profileDir.$filename)) {
            return ['filename' => null, 'error' => 'تعذر حفظ الصورة الشخصية على السيرفر.'];
        }

        return ['filename' => $filename, 'error' => null];
    }
}

if (! function_exists('send_system_email')) {
    /**
     * Send an RTL Arabic HTML email via Laravel Mailer (with PHP mail() fallback).
     */
    function send_system_email(string $toEmail, string $subject, string $bodyText, string $recipientName = ''): bool
    {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $safeName = $recipientName !== '' ? sanitize($recipientName) : 'عزيزي المشترك';
        $safeSubject = sanitize($subject);
        $safeBody = nl2br(sanitize($bodyText));
        $appUrl = defined('BASE_URL') ? BASE_URL : '/';

        $html = '<!DOCTYPE html><html dir="rtl" lang="ar"><body style="font-family:Tahoma,Arial,sans-serif;background:#f8fafc;padding:24px;color:#1e293b;">'
            .'<div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;border:1px solid #e2e8f0;overflow:hidden;">'
            .'<div style="background:#1e3a8a;color:#ffffff;padding:18px 24px;text-align:center;">'
            .'<h2 style="margin:0;font-size:18px;">مدرسة الشهيد إسطفانوس للألحان والتسبحة</h2>'
            .'</div>'
            .'<div style="padding:24px;line-height:1.8;font-size:15px;">'
            ."<p style=\"margin-top:0;\">سلام ونعمة يا <strong>{$safeName}</strong>،</p>"
            ."<h3 style=\"color:#1e3a8a;margin:12px 0;\">{$safeSubject}</h3>"
            ."<div style=\"background:#f1f5f9;padding:14px 16px;border-radius:8px;margin:14px 0;\">{$safeBody}</div>"
            ."<p style=\"margin-bottom:0;text-align:center;margin-top:20px;\"><a href=\"{$appUrl}\" style=\"display:inline-block;background:#d97706;color:#ffffff;text-decoration:none;padding:10px 22px;border-radius:8px;font-weight:bold;\">الدخول إلى منصة المدرسة</a></p>"
            .'</div></div></body></html>';

        try {
            if (function_exists('app') && app()->bound('mailer') && class_exists(Mail::class)) {
                Mail::html($html, static function ($message) use ($toEmail, $recipientName, $subject): void {
                    $message->to($toEmail, $recipientName !== '' ? $recipientName : null)->subject($subject);
                });

                return true;
            }

            $headers = "MIME-Version: 1.0\r\nContent-type: text/html; charset=UTF-8\r\n";

            return @mail($toEmail, '=?UTF-8?B?'.base64_encode($subject).'?=', $html, $headers);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (! function_exists('notify_and_email_users')) {
    /**
     * Send internal notifications and emails to a list of user rows (id, full_name, email).
     *
     * @param  array<int, array<string, mixed>>  $users
     */
    function notify_and_email_users(array $users, string $title, string $message, ?PDO $db = null, bool $sendInternal = true): int
    {
        $emailsSent = 0;
        $seenUserIds = [];

        foreach ($users as $u) {
            $uid = (int) ($u['id'] ?? 0);
            if ($uid > 0 && isset($seenUserIds[$uid])) {
                continue;
            }
            if ($uid > 0) {
                $seenUserIds[$uid] = true;
            }

            if ($sendInternal && $uid > 0) {
                send_notification($uid, $title, $message, $db);
            }

            $email = trim((string) ($u['email'] ?? ''));
            if ($email !== '' && send_system_email($email, $title, $message, (string) ($u['full_name'] ?? ''))) {
                $emailsSent++;
            }
        }

        return $emailsSent;
    }
}

if (! function_exists('get_student_and_parents_recipients')) {
    /**
     * Fetch a student and their linked active parents as notification/email recipients.
     *
     * @return array<int, array<string, mixed>>
     */
    function get_student_and_parents_recipients(int $studentId, ?PDO $db = null): array
    {
        try {
            $db = $db ?? getDB();
            $stuStmt = $db->prepare("SELECT id, full_name, email FROM users WHERE id = ? AND status = 'active'");
            $stuStmt->execute([$studentId]);
            $student = $stuStmt->fetch();
            if (! $student) {
                return [];
            }

            $parStmt = $db->prepare("
                SELECT DISTINCT p.id, p.full_name, p.email
                FROM users p
                JOIN parent_student ps ON p.id = ps.parent_id
                WHERE ps.student_id = ?
                  AND p.status = 'active'
            ");
            $parStmt->execute([$studentId]);

            return array_merge([$student], $parStmt->fetchAll());
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (! function_exists('admin_reset_user_password')) {
    /**
     * Reset a user's password to a temporary one, notify them, and return info + WhatsApp link.
     *
     * @return array{full_name: string, phone: string, temp_password: string, whatsapp_url: string}|null
     */
    function admin_reset_user_password(int $targetUserId, int $adminUserId, ?PDO $db = null): ?array
    {
        $db = $db ?? getDB();
        $uStmt = $db->prepare('SELECT id, full_name, phone FROM users WHERE id = ?');
        $uStmt->execute([$targetUserId]);
        $targetUser = $uStmt->fetch();
        if (! $targetUser) {
            return null;
        }

        $tempPassword = 'Deac@'.random_int(1000, 9999);
        $hashedTemp = password_hash($tempPassword, PASSWORD_DEFAULT);
        $db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$hashedTemp, $targetUserId]);

        log_action($adminUserId, 'ADMIN_PASSWORD_RESET', "Reset password for user ID {$targetUserId}");
        send_notification(
            $targetUserId,
            'تم إعادة تعيين كلمة المرور 🔑',
            'قامت إدارة المدرسة بإعادة تعيين كلمة المرور الخاصة بك. يرجى تغييرها بعد تسجيل الدخول.',
            $db
        );

        $waMsg = "سلام ونعمة يا {$targetUser['full_name']}، تم إعادة تعيين كلمة المرور الخاصة بحسابك في مدرسة الشهيد إسطفانوس.\nكلمة المرور المؤقتة: {$tempPassword}";

        return [
            'full_name' => (string) $targetUser['full_name'],
            'phone' => (string) $targetUser['phone'],
            'temp_password' => $tempPassword,
            'whatsapp_url' => build_whatsapp_link((string) $targetUser['phone'], $waMsg),
        ];
    }
}

if (! function_exists('user_needs_password_change')) {
    /**
     * Check if the user has an admin-issued password reset newer than their last password change.
     */
    function user_needs_password_change(int $userId, ?PDO $db = null): bool
    {
        try {
            $db = $db ?? getDB();
            $resetStmt = $db->prepare("SELECT MAX(id) FROM audit_logs WHERE action = 'ADMIN_PASSWORD_RESET' AND details LIKE ?");
            $resetStmt->execute(["%user ID {$userId}"]);
            $lastResetId = (int) ($resetStmt->fetchColumn() ?: 0);

            if ($lastResetId === 0) {
                return false;
            }

            $changedStmt = $db->prepare("SELECT MAX(id) FROM audit_logs WHERE user_id = ? AND action = 'PASSWORD_CHANGED'");
            $changedStmt->execute([$userId]);
            $lastChangedId = (int) ($changedStmt->fetchColumn() ?: 0);

            return $lastResetId > $lastChangedId;
        } catch (Throwable $e) {
            return false;
        }
    }
}
