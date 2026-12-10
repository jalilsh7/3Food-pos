# راهنمای تحویل و ادامه توسعه PersiaCoder POS

> **وضعیت این سند:** محتوای تاریخی پایین‌تر ممکن است با وضعیت فعلی main ناسازگار باشد. برای شروع هر نوبت، ابتدا `AI-START-HERE-FA.md` و سپس آخرین بخش `IMPLEMENTATION-STATUS-FA.md` را بخوانید. سورس و commit جاری بر متن تاریخی مقدم‌اند. موارد متناقض این سند به‌تدریج باید اصلاح شوند؛ آن‌ها را بدون بررسی کد، حقیقت جاری فرض نکنید.

آخرین بازبینی: 2026-11-25  
مخزن: `jalilsh7/3Food-pos`  
شاخه فعال V2 برای ادامه کار: `main`  
شاخه مرجع: `main`  
تجمیع V2 در PR شماره 19 انجام و در main ادغام شده است.

> این سند وضعیت فعلی را خلاصه می‌کند؛ قبل از هر تغییر، شاخه و آخرین commit را از GitHub بررسی کنید. وجود کد یا build در GitHub به معنی استقرار روی هاست نیست.
>
> **دستور ادامه فعلی مالک:** از این پس فقط شاخه `main` مبنای کار V2 است؛ شاخه‌های موقت انتقال دیگر مبنای توسعه نیستند. این مخزن/شاخه فقط V2 را پوشش می‌دهد؛ کد و مستندات V3 خارج از محدوده‌اند. هدف، نسخه V2 مرتب و قابل استفاده به‌همراه ZIP آپدیت cPanel است؛ کوچک‌سازی فایل‌ها هدف مستقل نیست. تست جامع، build و اعتبارسنجی ZIP در پایان فاز پیامک اجرا شوند.

## 1) هدف و الزامات مالک

ساخت POS مستقل PersiaCoder روی `pos.3food.ir` با رابط React و بک‌اند PHP/MySQL برای استفاده چنددستگاهی.

الزامات قطعی:
- ورود همه کاربران با username/password و احراز هویت واقعی سمت سرور.
- نقش‌ها: `manager`، `cashier`، `kitchen` و کنترل مجوزها در PHP.
- مدیر اولیه فقط با setup token امن و یک‌بارمصرف ساخته شود؛ ثبت‌نام عمومی وجود نداشته باشد.
- MySQL منبع حقیقت داده‌های عملیاتی باشد؛ localStorage/sessionStorage محل نگهداری رمز، session ID، setup token، CSRF یا API secret نیست.
- ثبت سفارش، قیمت‌گذاری، تخفیف، مالیات، موجودی، امتیاز و idempotency در سمت سرور و در تراکنش امن انجام شوند.
- پیامک فقط با تنظیم خصوصی سرور و به‌صورت opt-in فعال شود.
- بکاپ/بازیابی، گزارش‌ها، سفارش‌ها، انبار، مشتریان و گردش آشپزخانه حفظ شوند.
- پیش از انتشار اصلی، staging و تست end-to-end واقعی الزامی است.

## 2) معماری فعال cPanel

- فرانت‌اند: React 19 + TypeScript + Vite + TanStack Router؛ ورودی مرورگر `src/main.tsx` و پوسته استاتیک `index.html`.
- بک‌اند: PHP API در `php-backend/public/api/index.php` با مسیر same-origin زیر `/api/v1`.
- دیتابیس عملیاتی: MySQL.
- احراز هویت: session سمت PHP با cookie امن HttpOnly؛ CSRF در حافظه کلاینت نگهداری می‌شود.
- build قابل استقرار: `npm run build:cpanel`؛ بسته ترکیبی در `dist-cpanel/` تولید می‌شود.
- هاست مقصد cPanel/LiteSpeed با PHP 8.2 و MySQL است؛ Node فقط در محیط build/CI لازم است.

در build فعال cPanel نباید runtime یا اتصال به Grok، App Builder، PreviewHostBridge، OAuth broker، TanStack Start/Nitro server، PostgreSQL یا PGLite وارد bundle مرورگر شود. هیچ script، stylesheet یا فونت از CDN خارجی بارگیری نشود.

## 3) وضعیت شاخه پاک‌سازی

شاخه `main` بر پایه `main` ساخته شده و PR شماره 1 باز است؛ این شاخه هنوز merge نشده است.

تغییرات پاک‌سازی موجود:
- کدهای متروک Better Auth، OAuth broker/Grok، PGLite/PostgreSQL، TanStack Start server functions و App Builder connector از سورس حذف شده‌اند؛ این مسیرها متعلق به معماری قدیمی بودند و از entrypoint فعال React/PHP استفاده نمی‌شدند.
- migration قدیمی Better Auth و تست‌های مرتبط با app-data/auth حذف شده‌اند؛ قرارداد احراز هویت فعلی PHP session و MySQL است.
- وابستگی‌های مستقیم `@electric-sql/pglite`, `@tanstack/react-start`, `better-auth`, `jose`, `kysely`, `nitro`, `pg` و `@types/pg` از manifest حذف شده‌اند.
- اعتبارنامه‌ی preview OAuth که در نسخه‌های قدیمی Git وجود داشته، با حذف فایل از HEAD از تاریخچه commitها پاک نمی‌شود؛ اگر در سرویس خارجی هنوز فعال است باید در همان سرویس revoke/rotate شود. تاریخچه Git در این پاک‌سازی بازنویسی نشده است.
- lockfile با npm بررسی و تأیید شد؛ manifest و `package-lock.json` همگام هستند.
- تست TypeScriptهای حذف‌شده‌ی ماژول‌های قدیمی از script تست خارج شده‌اند؛ تست‌های مستقل PHP/API و اسکریپت‌های فعال حفظ شده‌اند.
- حذف فایل‌ها و افزونه‌های PWA/Preview وابسته به Grok و نشانگرهای مربوط به آن‌ها.
- حذف shell مخصوص TanStack Start از route ریشه‌ی SPA.
- حذف ارجاع routeTree به مسیر ناموجود `/api/sms` و حذف type registration قدیمی TanStack Start از routeTree.
- افزودن ممیزی زنجیره import واقعی مرورگر پیش از build.
- افزودن ممیزی خروجی تولیدشده برای نشانگرهای Grok/App Builder و assetهای HTML/CSS از راه دور.
- بازنویسی `AGENTS.md`؛ دستورالعمل قدیمی App Builder/Grok با معماری واقعی cPanel جایگزین شده است.
- دستور `build:cpanel` اکنون ممیزی source graph، build، ممیزی خروجی و بسته‌بندی را پشت سر هم اجرا می‌کند.

**وضعیت حذف legacy و CI:** فایل‌های runtime مربوط به Better Auth، OAuth، TanStack Start server helpers، app-data connector، PGLite/PostgreSQL و helperهای preview قدیمی از شاخه پاک‌سازی حذف شده‌اند. وابستگی‌های مستقیم قدیمی و کتابخانه‌های UI بلااستفاده نیز از manifest و lockfile خارج شده‌اند. اجرای کامل GitHub Actions در run `44279040124` موفق شده است: PHP syntax، MySQL schema، PHP API integration، TypeScript، تست‌ها، lint، build مستقل cPanel و بارگذاری artifact.

## 4) وضعیت فنی و موارد باقی‌مانده

- فرم ورود PHP در `src/components/grill/app.tsx` هنگام تایپ فقط state محلی React را تغییر می‌دهد؛ درخواست شبکه فقط هنگام submit اجرا می‌شود. بنابراین هنگ‌کردن مرورگر با تایپ هنوز ریشه‌یابی قطعی نشده و نباید با حدس به فرم نسبت داده شود.
- API health و auth/me در هاست قبلاً پاسخ داده‌اند؛ نشست کاربر در وضعیت unauthenticated و setup در وضعیت setup_required بوده است.
- Playwright روی بسته نهایی cPanel در CI اجرا شد؛ صفحه با HTTP 200 بالا آمد و تایپ حرف‌به‌حرف ۴۶ نویسه در هر دو viewport دسکتاپ و موبایل اندازه‌گیری شد: نام کاربری ۴۲ms و رمز عبور ۳۲ms، بدون کندی یا خطای کنسول. این نتیجه مربوط به runner CI است و جایگزین تست روی مرورگر و هاست واقعی کاربر نیست.
- وضعیت داده‌ها و عملیات چنددستگاهی باید با بررسی کد فعلی و تست MySQL واقعی تأیید شود؛ polling دوره‌ای به‌تنهایی اثبات همگام‌سازی کامل نیست.
- CI کامل شامل PHP syntax، API/MySQL integration، typecheck، unit tests، lint، build و artifact upload موفق شده است. تست مرورگر واقعی و staging cPanel همچنان باقی است.
- باید روی staging واقعی، ورود، ساخت مدیر، نقش‌ها، ثبت سفارش، هم‌زمانی، موجودی، تخفیف، بکاپ/بازیابی و SMS تست شوند.
- نسخه production هاست نباید بدون تأیید مالک و backup دستکاری شود.

## 5) قواعد امنیت و استقرار

- هرگز از مالک `private/config.php`، setup token، app_key، رمز دیتابیس یا session cookie نخواهید.
- `private/config.php` باید خارج از Document Root و خارج از Git بماند.
- secrets را در source، ZIP عمومی، logs یا مستندات قرار ندهید.
- هیچ تغییری در دیتابیس یا فایل‌های زنده cPanel بدون مجوز صریح و برنامه rollback انجام نشود.
- build موفق معادل تست واقعی Apache/PHP/MySQL یا تأیید آمادگی production نیست.
- هر گزارش باید بین «تغییر در GitHub»، «تست موفق»، «ساخت artifact» و «استقرار روی هاست» تفکیک قائل شود.

## 6) روال ادامه کار

1. وضعیت PR و آخرین commit شاخه پاک‌سازی را بررسی کنید.
2. CI را تا پایان دنبال کنید و هر خطا را در کد اصلاح کنید؛ تا وقتی سبز نشده، ادعای موفقیت نکنید.
3. ممیزی import graph را کامل کنید و فقط فایل‌های legacy اثبات‌شده‌ی بدون مصرف را حذف کنید.
4. وابستگی‌های بلااستفاده را با lockfile به‌روز حذف کنید؛ هیچ dependency صرفاً با حدس حذف نشود.
5. پس از هر تغییر، typecheck، تست، lint و `npm run build:cpanel` را اجرا کنید.
6. تست مرورگر واقعی را روی artifact نهایی اجرا کنید؛ `scripts/browser-smoke.mjs` اکنون تایپ حرف‌به‌حرف در فیلدهای ورود را اندازه می‌گیرد.
7. artifact را فقط پس از موفقیت کامل CI به‌عنوان خروجی آماده staging معرفی کنید.
8. استقرار cPanel و تست عملیاتی را جداگانه و فقط با اجازه مالک انجام دهید.

## 7) فایل‌های مرجع

- `AGENTS.md`: دستورالعمل معماری cPanel و امنیت.
- `README.md`: خلاصه پروژه و وضعیت انتشار.
- `IMPLEMENTATION-STATUS-FA.md`: قابلیت‌ها و backlog.
- `docs/v2/SOURCE-AUDIT-PHP-MYSQL-FA.md` و `docs/*`: گزارش‌های تاریخی؛ تاریخ و زمینه هر گزارش را در نظر بگیرید.
- `src/lib/api/php-client.ts`: قرارداد کلاینت PHP API.
- `php-backend/README-FA.md`: راهنمای backend و نصب.
- `scripts/audit-cpanel-source.mjs`: ممیزی import graph مرورگر.
- `scripts/audit-cpanel.mjs`: ممیزی bundle تولیدشده.


## آخرین بسته — سایدبار بدون گروه‌بندی (2026-12-08)
- شاخه مرجع: `main`.
- همه مقصدهای مجاز سایدبار اکنون در یک فهرست پیوسته نمایش داده می‌شوند؛ گروه‌بندی و تیتر داخلی WORKSPACE حذف شده‌اند.
- فاصله بالای متن/آیتم‌ها اصلاح شده و پنل سایدبار دسکتاپ از لبه بالایی به زیر هدر متصل است.
- نقش‌ها، ترتیب منوها، شرط نمایش گزارش سایت و عملکرد تغییر صفحه حفظ شده‌اند.
- فایل‌ها: `src/features/pos/app.tsx` و `src/styles.css`؛ ثبت تاریخچه در `IMPLEMENTATION-STATUS-FA.md`.
- تست، Build، lint، CI و استقرار اجرا نشده‌اند؛ صحت اجرایی و نمایش روی هاست تأیید نشده است.
- قدم بعدی: بازبینی ظاهری در viewportهای دسکتاپ و موبایل پس از مجوز اجرای تست/Build.


## آخرین بسته — سایدبار آیکونی باریک (2026-12-08)
- دسکتاپ: ستون 76px با آیکون‌های مستطیلی 48px؛ نام هر منو در tooltip مستطیلی کنار آیکون با hover و keyboard focus نمایش داده می‌شود.
- نشان کوچک PersiaCoder در انتهای ستون قرار گرفته است.
- موبایل و تبلت: فهرست متنی قبلی حفظ شده است.
- فایل‌ها: `src/features/pos/app.tsx` و `src/styles.css`؛ جزئیات در IMPLEMENTATION-STATUS-FA ثبت شده است.
- تست، Build، CI و استقرار اجرا نشده‌اند.


## آخرین پرداخت بصری — سایدبار مینیمال PersiaCoder (2026-12-08)
- ظاهر دسکتاپ با زبان بصری مینیمال روشن پروژه هماهنگ شد: سطح سفید، مرزهای لطیف، آیکون‌های خطی، حالت فعال سبز ملایم و نشانگر باریک کناری.
- tooltip مستطیلی هنگام hover یا focus با حرکت کوتاه ظاهر می‌شود؛ title بومی حذف شد تا tooltip تکراری مرورگر نداشته باشیم.
- نقش‌ها، ترتیب منو و رفتار موبایل/تبلت دست‌نخورده‌اند.
- تغییرات فقط در `src/features/pos/app.tsx` و `src/styles.css`؛ تست/Build/CI و بازبینی واقعی مرورگر اجرا نشده‌اند.
