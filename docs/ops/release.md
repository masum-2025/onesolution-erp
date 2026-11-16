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
4. push হয় না। সব ঠিক থাকলে: `git push origin main vX.Y.Z`

প্রথম release (`VERSION` এখন `0.9.0`, কিন্তু tag নেই): `php artisan release:make 0.9.0`। এটা নম্বর না বাড়িয়ে শুধু tag আর zip বানায়।

কোনো ধাপ ব্যর্থ হলে (যেমন composer বা npm), বার্তা পড়ে ঠিক করুন। tag থেকে যায়। শুধু zip আবার বানাতে tag মুছে (`git tag -d vX.Y.Z`) একই নম্বর দিন।

## ২. নতুন সার্ভারে install

zip খুলে [server-setup.md](server-setup.md)-এর "০. ইনস্টলার" অংশ অনুসরণ করুন। install হওয়ার সময় নম্বর `storage/app/installed.lock`-এ লেখা থাকে।

hosting-এ যা লাগে:
- zip-এর `release.json`-এ লেখা PHP সংস্করণ
- extension: `intl`, `sodium`, `zip`, `gd`, `bcmath`, `mbstring`, `pdo_mysql`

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
