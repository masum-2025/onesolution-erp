# Release আর আপডেট (RELEASE-1)

প্রতিটা release-এর একটা নম্বর থাকে, `MAJOR.MINOR.PATCH` (যেমন `1.4.2`):

| বদল | কোন অংশ বাড়ে | উদাহরণ |
|---|---|---|
| শুধু bug fix | PATCH | 0.9.0 → 0.9.1 |
| নতুন feature, পুরোনো কিছু ভাঙে না | MINOR | 0.9.1 → 0.10.0 |
| বড় বদল, পুরোনো ব্যবহার ভাঙতে পারে | MAJOR | 0.10.0 → 1.0.0 |

- নম্বরের একমাত্র উৎস: প্রজেক্টের মূল ফোল্ডারের `VERSION` ফাইল। অ্যাপ `config('app.version')` আর health report-এ এটা দেখায়।
- `CHANGELOG.md`: প্রতিটা release-এ কী বদলেছে। নতুন নোট সবসময় `## Unreleased`-এর নিচে লিখুন।
- Git tag `vX.Y.Z`: কোন zip কোন কোড থেকে এসেছে, এটা দেখে বোঝা যায়।

---

## ১. Release বানানো (নিজের কম্পিউটারে, One Solutions)

1. সব কাজ commit করুন। `CHANGELOG.md`-এ `## Unreleased`-এর নিচে বদলগুলো লিখুন।
2. চালান:
   ```bash
   php artisan release:make patch      # বা minor, major, বা ঠিক নম্বর: release:make 1.0.0
   ```
   এটা যা করে:
   - commit না করা বদল থাকলে থেমে যায়। একই নম্বর দুবার release করতে দেয় না।
   - `VERSION` বাড়ায়, CHANGELOG-এ নতুন নম্বরের শিরোনাম বসায়, তারপর commit আর tag `vX.Y.Z` করে।
   - tag-এর পরিষ্কার কপি নেয়, তারপর:
     - `composer install --no-dev` চালায়
     - `npm run build` চালায়
   - zip বানায় প্রজেক্টের পাশের `releases` ফোল্ডারে (`--out=` দিয়ে জায়গা বদলানো যায়):
     - `onesolution-erp-X.Y.Z.zip`: যেটা আপলোড করবেন
     - `onesolution-erp-X.Y.Z.zip.sha256`: checksum
     - `onesolution-erp-X.Y.Z.json`: নম্বর, commit, তারিখ, PHP-র চাহিদা
3. zip-এ **কখনো থাকে না**:
   - `.env`
   - log
   - install token আর lock
   - session/cache
   - `node_modules`, `tests`, `.git`
   - ডেভেলপার টুলের ফাইল: `.claude`, `.kilo`, `.vscode`, `.idea`, `CLAUDE.md`
4. push হয় না। সব ঠিক থাকলে: `git push origin main vX.Y.Z`

প্রথম release (`VERSION` এখন `0.9.0`, কিন্তু tag নেই): `php artisan release:make 0.9.0`। এটা নম্বর না বাড়িয়ে শুধু tag আর zip বানায়।

কোনো ধাপ ব্যর্থ হলে (যেমন composer বা npm), বার্তা পড়ে ঠিক করুন। tag থেকে যায়। শুধু zip আবার বানাতে tag মুছে (`git tag -d vX.Y.Z`) একই নম্বর দিন।

## ২. নতুন সার্ভারে install

zip খুলে [server-setup.md](server-setup.md)-এর "০. ইনস্টলার" অংশ অনুসরণ করুন। install হওয়ার সময় নম্বর `storage/app/installed.lock`-এ লেখা থাকে।

hosting-এ যা লাগে:
- zip-এর `release.json`-এ লেখা PHP সংস্করণ
- extension: `intl`, `sodium`, `zip`, `gd`, `bcmath`, `mbstring`, `pdo_mysql`

### Shared hosting: ফোল্ডারে বসানো (SUBDIR-1)

একই zip ডোমেইনের মূল ঠিকানায় চলে, যেকোনো ফোল্ডারেও চলে। আলাদা build লাগে না।

1. zip খুলুন ফোল্ডারে, যেমন `public_html/erp/`। ঠিকানা হবে `https://example.com/erp/`।
2. ব্রাউজারে `https://example.com/erp/install` খুলুন। "অ্যাপের ঠিকানা" ঘরে ফোল্ডারসহ ঠিকানা আগে থেকে বসানো থাকে (`https://example.com/erp`)। এটাই `APP_URL`।
3. hosting-এ Apache-এর `mod_rewrite` আর `.htaccess` (AllowOverride) চালু থাকতে হবে। প্রায় সব cPanel hosting-এ থাকে।

কীভাবে কাজ করে:
- **ফাইল লুকানো:** zip-এর মূল `.htaccess` সব ঠিকানা `public/`-এ পাঠায়। তাই `.env`, `storage`, `vendor` আর কোড ব্রাউজার থেকে খোলা যায় না, অ্যাপের 404 আসে। dot-file (`.env`, `.git`) সরাসরি 403 পায়। `mod_rewrite` না থাকলে ফোল্ডারের কিছুই দেখানো হয় না।
- **ফোল্ডার চেনা:** [bootstrap/subfolder.php](../../bootstrap/subfolder.php) ওয়েব সার্ভারের দেওয়া মান থেকে ফোল্ডার (`/erp`) চেনে। request-এর header থেকে কখনো নেয় না।
- **লিংক:** পেজে `<meta name="app-base">` থাকে। ফ্রন্টএন্ড সব API, ছবি, service worker আর পেজ-লিংক এই ফোল্ডার দিয়ে বানায় ([basePath.js](../../resources/js/lib/basePath.js))। নতুন কোডে `fetch('/…')` বা `href="/…"` সরাসরি লিখলে `FrontendSourceTest` ফেল করে।

একই ডোমেইনে আরেকটা অ্যাপ বা আরেকটা কপি থাকলে `.env`-এ দিন:
```
SESSION_PATH=/erp
SESSION_COOKIE=erp_session
```
এতে দুই অ্যাপের লগইন কুকি মিশে যায় না।

নিজের সার্ভারে (VPS) ফোল্ডারের দরকার নেই। site-এর root `public/`-এ রাখাই সবচেয়ে নিরাপদ, তখন মূল `.htaccess` পড়াই হয় না। Nginx `.htaccess` পড়ে না: সেখানে আলাদা (সাব)ডোমেইন `public/`-এ দিন। Nginx-এ ফোল্ডারে বসানো এখনো পরীক্ষা করা হয়নি।

### কোথায় বসাবেন: চার রকম ঠিকানা (RELEASE-2)

একই zip চার জায়গাতেই চলে:

| ঠিকানা | কোথায় zip খুলবেন | install খুলুন |
|---|---|---|
| নিজের কম্পিউটার (Laragon) | `C:/laragon/www/erp` | `http://erp.test/install` |
| মূল ডোমেইন | `public_html/` (অথবা VPS-এ site root = `public/`) | `https://example.com/install` |
| সাবডোমেইন | cPanel-এ সাবডোমেইন বানান, তার ফোল্ডারে (যেমন `public_html/erp.example.com/`) | `https://erp.example.com/install` |
| ফোল্ডার | `public_html/erp/` | `https://example.com/erp/install` |

**কোম্পানির ওয়েবসাইট আগে:** উইজার্ডে "ঠিকানা খুললে আগে কোম্পানির ওয়েবসাইট দেখাবে" টিক দেওয়া থাকে। তখন:
- অতিথি `/` খুললে ওয়েবসাইট দেখবেন। ওয়েবসাইটটা অ্যাপের ভেতরেই `/site`-এ থাকে, ফোল্ডার থাকলে `/erp/site`-এ।
- সাইন ইন থাকে `/login`-এ।
- ওয়েবসাইট কনসোলের "ওয়েবসাইট" পাতা থেকে বদলাবেন।
- পরে আলাদা ডোমেইন দিতে চাইলে `.env`-এ `MARKETING_HOSTS=www.example.com` দিন।
- `.env`-এর দুটো সেটিং:
  - `MARKETING_HOME_REDIRECT=false` দিলে `/` আবার সাইন ইন পাতা খুলবে।
  - `MARKETING_ON_APP_HOST=false` দিলে `/site` বন্ধ হবে।

**প্রোডাক্টের ডেমো:** উইজার্ডে "প্রোডাক্টের ডেমো যোগ করুন" টিক দিলে ডেমো স্কুল, হাসপাতাল আর দোকান তৈরি হয়। পরে যোগ করতে চাইলে `php artisan demo:prepare` চালান।
- ওয়েবসাইটের কার্ডে "ডেমো দেখুন" → `/demo/school`, `/demo/university`, `/demo/madrasa`, `/demo/hospital`, `/demo/retail`। কলেজ (`/demo/college`) ও কোচিং (`/demo/coaching`) শিক্ষার অন্য ডেমোর পাতা থেকেও খোলে।
- ডেমো পাতায় দুটি বোতাম: "ওয়েবসাইট দেখুন" (যেমন `/s/demo-school`) আর "ডেমো লগইন"। ওয়েবসাইট না থাকলে শুধু "ডেমো লগইন"।
- ডেমো গ্রুপের কোনো বিল হয় না (`organizations.is_demo`)। `demo:prepare` আবার চালালে শুধু যে ডেমো নেই সেটা যোগ হয়।
- ক্লায়েন্টের নিজের ঠিকানায় আগে তার প্রকাশিত ওয়েবসাইট খোলে, তাতে লগইন লিংক থাকে। ওয়েবসাইট না থাকলে, বন্ধ থাকলে বা একাধিক থাকলে সাইন ইন পাতা খোলে।
- ডেমো অ্যাকাউন্ট শুধু দেখতে পারে। সব সেভ, মুছে ফেলা আর পাঠানো আটকানো (`DemoReadOnly`)। আসল সার্ভারে ডেমো লোকদের পাসওয়ার্ড কেউ জানে না।
- ডেমো শুধু প্ল্যাটফর্মের নিজের ঠিকানায় খোলে, পার্টনারের ঠিকানায় খোলে না।
- প্রতি মিনিটে এক ঠিকানা থেকে কতবার ঢোকা যাবে: `DEMO_PER_MINUTE` (ডিফল্ট ১০)।
- কোন প্রোডাক্টের ডেমো কোন প্রতিষ্ঠান, সেটা `platform_demos` টেবিলে থাকে। কোনো ডেমো বন্ধ করতে সেই সারির `is_active` = 0 দিন।

**দুর্বল shared hosting (install মাঝপথে থেমে যায়):** zip-এর `database/install.sql`-এ সব টেবিল আর মূল তথ্য আছে, কোনো মানুষ নেই।
1. cPanel → MySQL Databases-এ একটা খালি ডাটাবেস আর ইউজার বানান।
2. phpMyAdmin → সেই ডাটাবেস → Import → `install.sql`।
3. `/install` খুলে একই ডাটাবেস দিন। migration করার কিছু থাকবে না, উইজার্ড শুধু বাকি তথ্য আর মালিকের অ্যাকাউন্ট যোগ করবে।

release বানানোর সময় `install.sql` নিজে থেকে তৈরি হয় (`release:sql`, MySQL + mysqldump লাগে)। mysqldump PATH-এ না থাকলে `.env`-এ `MYSQLDUMP=C:/laragon/bin/mysql/mysql-8.0.40-winx64/bin/mysqldump.exe` দিন, অথবা `--no-sql` দিয়ে বাদ দিন।

## ৩. চালু সার্ভারে আপডেট

1. **ফাইল বসান:** নতুন zip-এর ফাইলগুলো পুরোনোগুলোর ওপর বসান। তবে সার্ভারের এগুলো **বদলাবেন না**:
   - `.env`
   - `storage/` ফোল্ডার
   - `public/brand` (আপলোড করা logo)
2. **আপডেট চালান:**
   ```bash
   php artisan app:upgrade
   ```
   এটা যা করে:
   1. পুরোনো সংস্করণে নামতে দেয় না।
   2. আগের মতো একই নম্বর হলে কিছুই করে না (জোর করে চালাতে `--force`)।
   3. `backup:run` দিয়ে backup নেয়। backup ব্যর্থ হলে কিছুই বদলায় না।
   4. সাইট maintenance mode-এ নেয়।
   5. এগুলো চালায়:
      - `migrate`, `tenants:migrate`
      - `rules:sync`, `access:sync`
      - `accounting:map-postings`, `addons:sync-prices`
      - `optimize:clear`, `queue:restart`
   6. সাইট আবার চালু করে।
   7. নতুন নম্বর lock-এ লেখে আর audit log-এ রাখে (`app.upgraded`)।
   8. সাইট চালু হওয়ার পরে, কপিতে ডেমো থাকলে `demo:prepare` চালায়: নতুন release ডেমোতে যা যোগ করেছে শুধু তা আসে, আর কিছু বদলায় না। এই ধাপ ব্যর্থ হলে শুধু সতর্কবার্তা আসে, সাইট চালুই থাকে; পরে `php artisan demo:prepare` আবার চালান।
3. **SSH নেই (cPanel):** "Cron Jobs"-এ একবারের জন্য `php /home/USER/APP/artisan app:upgrade --no-interaction` যোগ করুন, কয়েক মিনিট পরের সময় দিয়ে। চলা শেষ হলে cron-টা মুছে দিন। ফলাফল `storage/logs` বা ইমেইলে আসে। browser থেকে আপডেট চালানোর কোনো পথ ইচ্ছে করেই রাখা হয়নি।
4. **নিজের backup থাকলে** `--no-backup` দিতে পারেন, কিন্তু দায় আপনার।

### কোনো ধাপ ব্যর্থ হলে
- সাইট **maintenance mode-এ থেকে যায়**, যাতে কেউ আধা-আপডেট ডাটাবেসে কাজ না করে।
- সংস্করণ নম্বর পুরোনোটাই থাকে। audit log-এ `app.upgrade_failed` আর কোন ধাপে থেমেছে সেটা লেখা থাকে।
- সমস্যা ঠিক করে আবার `php artisan app:upgrade` চালান। যে ধাপগুলো শেষ হয়েছিল সেগুলো আবার চালালে ক্ষতি নেই।
- ফিরে যেতে চাইলে: পুরোনো zip-এর ফাইল আবার বসান, [rollback-plan.md](../rollback-plan.md) অনুযায়ী backup থেকে ডাটাবেস ফিরিয়ে আনুন, তারপর `php artisan up` চালান।

## ভবিষ্যৎ
- নতুন দেশ, সেক্টর বা partner-এর জন্য এখানে কোড বদলাতে হয় না: zip একটাই, brand আর নিয়ম install বা console-এ data হিসেবে আসে।
- পরে যোগ করা যায়: zip-এ digital signature (checksum-এর বদলে), CI থেকে release বানানো।
