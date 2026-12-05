# رفع FreshMarket على الإنترنت

الخادم يشغّل Laravel (الـ API) والموقع (React) معاً من نفس المشروع ونفس الدومين.

## 1. ما تحتاجه من الاستضافة

| المطلوب | لماذا |
|---|---|
| PHP 8.3 أو أحدث | Laravel 13 |
| إضافات PHP: `pdo_mysql`, `mbstring`, `gd`, `zip`, `xml`, `intl`, `bcmath`, `fileinfo` | قاعدة البيانات، صور المنتجات والإيصالات، Excel و PDF |
| MySQL 8 أو MariaDB 10.6+ | قاعدة البيانات |
| Composer و SSH (أو Terminal في لوحة التحكم) | تثبيت المكتبات وأوامر artisan |
| دومين مع شهادة HTTPS (Let's Encrypt مجانية) | **إلزامي**: تثبيت الموقع كتطبيق والعمل دون اتصال لا يعملان إلا على https |
| Cron | النسخ الاحتياطي اليومي |
| `mysqldump` و `gzip` | النسخ الاحتياطي (موجودان عادةً على Linux) |

استضافة مشتركة فيها cPanel و SSH تكفي لمحل واحد. VPS صغير (1 GB RAM) أفضل إن كان عندك أكثر من فرع.

## 2. على جهازك قبل الرفع

```powershell
cd C:\wamp64\www\freshmarket-api
php artisan test
npm run typecheck
npm run build
git add -A
git commit -m "..."
git push
```

`npm run build` ينشئ `public\build`. إذا لم يكن Node متاحاً على الخادم ارفع هذا المجلد مع المشروع.
احذف `public\hot` إن وُجد: وجوده على الخادم يجعل الصفحة بيضاء.

## 3. على الخادم

```bash
# 1) المشروع
cd ~
git clone https://github.com/Yousef-Douhan/freshmarket-api.git
cd freshmarket-api
composer install --no-dev --optimize-autoloader

# 2) الإعدادات
cp docs/env.production.example .env
nano .env            # APP_URL، بيانات قاعدة البيانات، ADMIN_INITIAL_PASSWORD
php artisan key:generate

# 3) قاعدة بيانات جديدة نظيفة (بدون البيانات التجريبية)
php artisan migrate --force
php artisan db:seed --force          # الفرع، الوحدات، الفئات، الصندوق، الأدوار، حساب admin
php artisan storage:link

# 4) الواجهة: إن كان Node موجوداً على الخادم
npm ci && npm run build              # وإلا ارفع public/build من جهازك

# 5) تسريع
php artisan optimize

# 6) الصلاحيات
chmod -R 775 storage bootstrap/cache
```

بعد أول دخول:

1. احذف `ADMIN_INITIAL_PASSWORD` من `.env`.
2. غيّر كلمة مرور admin من صفحة «المستخدمون».

## 4. توجيه الدومين

يجب أن يشير الدومين إلى مجلد **`public`** فقط، وليس إلى مجلد المشروع.

- **cPanel:** Domains ← اختر الدومين ← Document Root = `freshmarket-api/public`.
- **Nginx (VPS):**

```nginx
server {
    server_name shop.example.com;
    root /home/USER/freshmarket-api/public;
    index index.php;
    client_max_body_size 8M;          # صور المنتجات والإيصالات

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    location = /sw.js { add_header Cache-Control "no-cache"; }
    location /build/ { expires 1y; add_header Cache-Control "public, immutable"; }
}
```

ثم فعّل الشهادة: `sudo certbot --nginx -d shop.example.com`.

## 5. النسخ الاحتياطي

أضف هذا السطر في Cron (cPanel ← Cron Jobs، أو `crontab -e`):

```
* * * * * cd /home/USER/freshmarket-api && php artisan schedule:run >> /dev/null 2>&1
```

- كل ليلة الساعة 2:30 تُحفظ نسخة في `storage/app/backups`، ويبقى منها آخر 14 نسخة.
- نسخة يدوية في أي وقت: `php artisan freshmarket:backup`.
- **انسخ مجلد backups خارج الخادم من وقت لآخر.** النسخة على نفس الخادم لا تحميك إن ضاع الخادم.

## 6. تحديث الموقع لاحقاً

```bash
cd ~/freshmarket-api
php artisan down
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci && npm run build      # أو ارفع public/build
php artisan optimize
php artisan up
```

الأجهزة المفتوحة تأخذ النسخة الجديدة تلقائياً عند فتح الموقع التالي. الفواتير التي سُجّلت دون اتصال تبقى في الجهاز وتُرفع بعد التحديث.

## 7. على أجهزة المحل

1. افتح `https://shop.example.com` من Chrome على الجوال أو الكمبيوتر.
2. سجّل الدخول. كل جهاز يأخذ كوداً (A01, A02...) يدخل في أرقام فواتيره.
3. ثبّت الموقع: من بطاقة «ثبّت التطبيق» في الرئيسية، أو قائمة Chrome ← «تثبيت التطبيق». على iPhone: Safari ← مشاركة ← «إضافة إلى الشاشة الرئيسية».
4. إن ضاع جهاز أو سُرق: «المستخدمون» ← «الأجهزة» ← «إيقاف».

## 8. البيانات التجريبية

- البيانات التجريبية لا تُضاف على الخادم أصلاً، لأن `DemoDataSeeder` ليس ضمن `db:seed`.
- إن جرّبت على الخادم وأردت البدء من الصفر قبل الافتتاح: `php artisan migrate:fresh --seed --force`.
- **هذا يمسح كل شيء.** لا تشغّله بعد بدء البيع الحقيقي.
