# دليل توزيع وتشغيل تطبيق الموبايل — مدرسة الشهيد إسطفانوس

يغطي هذا الدليل البنية التقنية المعتمدة لتشغيل وتحديث وتوزيع تطبيق **مدرسة الشهيد إسطفانوس للشمامسة** على أجهزة Android و iPhone مباشرةً عبر الموقع دون الاعتماد على متجر Google Play أو Apple App Store.

---

## 1. البنية المعمارية للمشروع
- **الخادم المركزي (Laravel 10 + PHP 8.5 + MySQL `deacons_db`)**: يظل المالك الوحيد للبيانات وقواعد التحقق والمصادقة.
- **المصادقة الموحدة (`auth.hybrid`)**: تجمع بين جلسات الموقع الحالية (`$_SESSION['user']`) ورموز `Laravel Sanctum` لحسابات الموبايل والـ WebSockets.
- **المشروع الهجين عبر Capacitor 7 (`org.ststephen.deaconsschool`)**:
  - يفتح واجهة الموقع عبر HTTPS (`server.url` في [capacitor.config.json](file:///d:/Sites/Deacons%20School%20System/capacitor.config.json)) مع احتفاظ كامل بتصميم الموقع (RTL، خط Cairo، الوضع الليلي والنهاري، وصلاحيات الأدوار).
  - يتضمن غلاف أوفلاين مدمج في [`mobile-shell/`](file:///d:/Sites/Deacons%20School%20System/mobile-shell/offline.html) وصفحة [`offline.html`](file:///d:/Sites/Deacons%20School%20System/offline.html) مع Service Worker [`sw.js`](file:///d:/Sites/Deacons%20School%20System/sw.js) للقراءة فقط دون إنترنت (يُحظر تخزين صفحات تسجيل الدخول والإدارة والامتحانات والمتجر والـ APIs الحساسة، ويتم مسح الكاش الخاص فوراً عند تسجيل الخروج).

---

## 2. متطلبات البيئة (`.env`)
أضف/حدّث القيم التالية في ملف `.env` الإنتاجي (راجع [`.env.example`](file:///d:/Sites/Deacons%20School%20System/.env.example)):

```env
APP_URL=https://your-production-domain.com
CAPACITOR_SERVER_URL=https://your-production-domain.com

# مكان حفظ ملفات APK الموقّعة (local private disk أو s3)
FILESYSTEM_APK_DISK=releases
APK_MAX_UPLOAD_MB=150
APK_REQUIRE_SIGNATURE=true

# التزامن اللحظي عبر Laravel Reverb (WebSockets / WSS)
BROADCAST_CONNECTION=reverb
BROADCAST_DRIVER=reverb
REVERB_APP_ID=deacons-school
REVERB_APP_KEY=<random-key>
REVERB_APP_SECRET=<random-secret>
REVERB_HOST=your-production-domain.com
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8080

# إشعارات Firebase Cloud Messaging (HTTP v1)
FIREBASE_PROJECT_ID=<your-firebase-project-id>
FIREBASE_CREDENTIALS=storage/app/firebase/service-account.json
# أو بدلاً من الملف في الاستضافات السحابية مثل Render:
# FIREBASE_CREDENTIALS_JSON='{"type":"service_account",...}'

# إشعارات الويب و iPhone Home Screen PWA (VAPID)
VAPID_SUBJECT=mailto:admin@your-domain.com
VAPID_PUBLIC_KEY=<vapid-public-key>
VAPID_PRIVATE_KEY=<vapid-private-key>
```

---

## 3. توزيع Android عبر ملف APK موقّع (Direct Distribution)

### 3.1 مفاتيح التوقيع (Signing Keystore)
- **لا تحفظ أبداً** ملف `.jks` أو `android/keystore.properties` داخل Git (كلاهما محظور في [`.gitignore`](file:///d:/Sites/Deacons%20School%20System/.gitignore)).
- تم توليد مفتاح التوقيع خارج المستودع وقراءته عبر `android/keystore.properties` أو متغيرات البيئة في CI/CD:
  - `ANDROID_KEYSTORE_PATH`
  - `ANDROID_KEYSTORE_PASS`
  - `ANDROID_KEY_ALIAS`
  - `ANDROID_KEY_PASS`

### 3.2 خطوات بناء نسخة Release APK موقّعة
1. اضبط رابط الخادم الإنتاجي في `CAPACITOR_SERVER_URL` ثم نفذ المزامنة:
   ```powershell
   $env:CAPACITOR_SERVER_URL = "https://your-production-domain.com"
   npm run mobile:sync
   ```
2. ابنِ ملف الـ APK الموقّع باستخدام OpenJDK 21 (`Android Studio\jbr`):
   ```powershell
   $env:JAVA_HOME = "C:\Program Files\Android\Android Studio\jbr"
   $env:ANDROID_HOME = "$env:LOCALAPPDATA\Android\Sdk"
   cd android
   .\gradlew.bat assembleRelease --no-daemon
   ```
   سيظهر الملف الموقّع في `android\app\build\outputs\apk\release\app-release.apk`.
3. التحقق من التوقيع وبصمة SHA-256 ونشره في مركز التحميل (`/download-app`):
   - **من لوحة الإدارة**: افتح `/admin/app_releases.php` وارفع ملف `.apk` الموقّع (يرفض الخادم تلقائياً أي ملف غير `.apk` أو غير موقّع).
   - **أو من سطر الأوامر**:
     ```powershell
     php artisan app:publish-apk android\app\build\outputs\apk\release\app-release.apk --version-name=1.0.0 --version-code=100
     ```

---

## 4. استراتيجية توزيع iPhone (iOS)

بسبب سياسات أمان Apple (iOS لا يسمح بتثبيت ملفات `.ipa` عامة عبر رابط ويب لأي مستخدم كما في Android):
1. **الحل الأساسي الفوري لجميع المستخدمين (PWA عبر Safari)**:
   - يفتح المستخدم صفحة `/download-app` من متصفح Safari على iPhone ثم يختار **Share ⬆️ ← Add to Home Screen ➕**.
   - تم تهيئة [`manifest.json`](file:///d:/Sites/Deacons%20School%20System/manifest.json) ووسوم Apple في [`includes/header.php`](file:///d:/Sites/Deacons%20School%20System/includes/header.php) والأيقونات في `assets/images/icons/` لدعم الوضع المستقل (Standalone)، والوضع غير المتصل للقراءة فقط عبر `sw.js`، وإشعارات Web Push على **iOS 16.4+** بعد الإضافة للشاشة الرئيسية.
2. **مسارات التوزيع الأصلية المستقبلية (ملف Xcode جاهز في `ios/`)**:
   - **Ad Hoc Distribution**: يتطلب macOS + Xcode + حساب Apple Developer (\$99/سنة) + تسجيل UDID كل جهاز iPhone يدوياً (بحد أقصى 100 جهاز سنوياً لكل فئة أجهزة).
   - **TestFlight**: توزيع خاص بدعوة أو رابط عام محدود (حتى 10,000 مختبر) دون نشر عام على App Store؛ يتطلب حساب Apple Developer (\$99/سنة) ومراجعة Beta أولية من Apple.
   - **Apple Developer Enterprise Program**: مخصص للمؤسسات المؤهلة (\$299/سنة) لتوزيع التطبيق على موظفيها الداخليين حصراً (لا ينطبق على أولياء الأمور والطلاب الخارجيين طبقاً لشروط Apple).

---

## 5. إعداد إشعارات Push و التزامن اللحظي (Reverb + FCM + APNs + Web Push)

1. **Firebase (Android FCM + iOS APNs)**:
   - من Firebase Console أنشئ مشروعاً، أضف تطبيق Android بحزمة `org.ststephen.deaconsschool` وحمّل `google-services.json` داخل `android/app/` (غير مرفوع لـ Git).
   - للنسخة iOS الأصلية مستقبلاً: ارفع مفتاح **APNs `.p8`** داخل Firebase Console ثم ضع `GoogleService-Info.plist` داخل `ios/App/App/`.
   - أنشئ Service Account JSON من Firebase (`Project Settings → Service Accounts → Generate new private key`) وضعه خارج المستودع في `storage/app/firebase/service-account.json` (أو داخل متغير `FIREBASE_CREDENTIALS_JSON`).
2. **مفاتيح VAPID لإشعارات الويب و iPhone PWA**:
   - ولّد زوج مفاتيح VAPID (عبر `Minishlink\WebPush\VAPID::createVapidKeys()`) وضع المفتاحين في `VAPID_PUBLIC_KEY` و`VAPID_PRIVATE_KEY` في `.env`.
3. **تشغيل خادم WebSockets و Queue Worker في الإنتاج**:
   ```bash
   php artisan reverb:start --host=0.0.0.0 --port=8080
   php artisan queue:work --tries=3 --sleep=3
   ```
   - في الإنتاج يُنصح بإدارة العمليتين عبر `Supervisor` وتوجيه `wss://your-domain/app/...` عبر Nginx Reverse Proxy إلى المنفذ `8080` مع شهادة TLS.

---

## 6. قيود الاستضافة المهمة
- إذا كانت الاستضافة تستخدم نظام ملفات مؤقت (مثل Render Free Tier)، استخدم قرص تخزين دائم أو `s3` / Cloudflare R2 عبر متغير `FILESYSTEM_APK_DISK=s3` حتى لا تضيع ملفات الـ APK عند إعادة التشغيل.
- ميزة WebSockets المستمرة تتطلب استضافة لا تُطفئ العمليات الخلفية (VPS / Forge / Render Paid Worker).
