# ماتریس ممیزی ماژولار بودن قابلیت‌ها — V2

تاریخ ایجاد: 2026-12-06  
شاخه مرجع: `main`  
قاعده: فقط بررسی واقعی فایل‌ها و قراردادها می‌تواند وضعیت را از «بررسی نشده» تغییر دهد. این جدول ادعای ممیزی انجام‌شده نیست.

## وضعیت حوزه‌ها

| حوزه | فایل‌ها/مسیرهای مرجع اولیه | وضعیت ممیزی | نکته/قدم بعدی |
|---|---|---|---|
| پوسته و مسیریابی Frontend | `src/main.tsx`, `src/router.tsx`, `src/routes/`, `src/features/pos/app.tsx` | بررسی نشده | مرز orchestration و صفحه‌ها، وابستگی‌ها و اندازه app بررسی شود |
| فروش و سفارش | `src/features/pos/app.tsx`, `src/lib/pos/`, `php-backend/private/routes/orders*.php` | نیازمند اصلاح | بازبینی محدود انجام شد: create/edit/status جدا هستند اما در scope مشترک dispatcher اجرا می‌شوند. در edit قبلاً اثر موجودی محصول restore/re-apply و ledger جدید ثبت نمی‌شد؛ اصلاح `635c188` انجام شد. جداسازی service/domain و ممیزی کامل تراکنش‌ها هنوز باز است. تست اجرا نشده است |
| محصولات و منو | `src/features/pos/app.tsx`, `src/lib/pos/model.ts`, `records-bootstrap.php`, `inventory-backup.php`, WooCommerce | نیازمند بررسی | CRUD محصول stock جاری را حفظ می‌کند و stock دستی endpoint مستقل دارد؛ backup/restore و legacy import از نظر مرجع موجودی و transaction بازبینی شدند. UI منو، variationها، import جزئی و قرارداد Woo mapping هنوز کامل ممیزی نشده‌اند |
| رسپی و بهای تمام‌شده | `private/services/recipe-cost.php` و مسیرهای سفارش | نیازمند اصلاح | محاسبه بهای تمام‌شده، resolver/اعتبارسنجی رسپی مؤثر، تجمیع مصرف مواد پایه و افزودنی‌های انتخابی به سرویس مشترک منتقل شد؛ create/edit از آن استفاده می‌کنند. ثبت و معکوس‌سازی اثرات موجودی هنوز در routeهاست. تست نشده |
| انبار و موجودی | routes/inventory.php، inventory-backup.php و order routes | نیازمند اصلاح | مسیر دستی مواد اولیه و محصول هر دو endpoint مستقل manager/CSRF/transaction/row-lock/audit دارند. CRUD محصول stock جاری را حفظ می‌کند؛ محصول جدید با صفر آغاز می‌شود. restore effect محصول را می‌پذیرد. ledger service، import/backup و WooCommerce و ممیزی کامل هنوز باز است |
| مشتریان و وفاداری | `src/features/pos/customers-screen.tsx`, `private/services/customer-loyalty-ledger.php`, order routes | نیازمند اصلاح | ثبت و بازگردانی اثر سفارش به سرویس مشترک منتقل شده؛ قواعد tier/discount و صفحه مشتریان هنوز جداگانه ممیزی کامل نشده‌اند. تست گردش کامل امتیاز اجرا نشده است |
| تخفیف‌ها و کدها | `src/features/pos/codes-screen.tsx`, `orders-create.php`, `orders-edit.php`, `orders-status.php`, `pos_discount_redemptions` | نیازمند اصلاح | اعتبارسنجی قواعد در سفارش، قفل کد و سقف کل/هر مشتری از ledger و برگشت مصرف در edit/cancel بازبینی شد؛ JSX فرم کد جدید و پیش‌فرض تاریخ تهران اصلاح شد. یکتایی کد نرمال‌شده و حفظ شمارنده مصرف در ذخیره backend اضافه شد؛ محدودیت هر مشتری برای سفارش مهمان قابل اعمال نیست |
| هزینه‌ها و تأمین‌کنندگان | `src/features/pos/suppliers-screen.tsx`, `src/features/pos/expenses-screen.tsx`, `php-backend/private/routes/records-bootstrap.php`, `private/services/supplier-inventory-ledger.php` | نیازمند اصلاح | ثبت فاکتور چندقلمی، خرید تکی و پرداخت در transaction با قفل تأمین‌کننده انجام می‌شود؛ تغییر مانده فقط از مسیر مالی انجام می‌شود و CRUD عمومی مانده سرور را حفظ می‌کند. اصلاح/ابطال خرید به دلیل نبود ledger معکوس موجودی/میانگین بها امن نیست و فعلاً پشتیبانی نمی‌شود. ارتباط هزینه‌ها با پرداخت تأمین‌کننده و تطبیق مالی هنوز ممیزی کامل نشده است. |
| گزارش‌ها و خروجی‌ها | `src/features/pos/reports-screen.tsx`, `src/features/pos/expenses-screen.tsx`, `private/routes/reports.php` | نیازمند اصلاح | منبع سروری، نقش manager، بازه تهران/UTC، حذف سفارش لغوشده، تفکیک تخفیف/مالیات/COGS/هزینه و ساختار XLSX بازبینی شد؛ route گزارش از فایل ترکیبی SMS جدا شد. محدودیت legacy COGS و دسته‌بندی تاریخی محصول و عدم تخصیص تخفیف به ریزمحصولات هنوز باز است؛ تست اجرا نشده است |
| تنظیمات عمومی | `src/features/pos/settings-screen.tsx`, `records-bootstrap.php` | بررسی نشده | namespace، default، validation و مالک هر تنظیم مشخص شود |
| ظاهر و تم | `appearance-settings.tsx`, `appearance.php`, `src/lib/appearance.tsx` | بررسی نشده | adapter و استقلال از تنظیمات عمومی بررسی شود |
| پیامک | `sms-screen.tsx`, `reports-sms.php`, ماژول‌های private SMS | بررسی نشده | provider adapter، خط عادی/خدماتی، template، event، campaign و delivery جداگانه بررسی شوند |
| WooCommerce | `woocommerce-settings.tsx`, `routes/woocommerce.php`, `services/woocommerce-client.php` | نیازمند اصلاح | helperهای رمزنگاری credential، ارتباط HTTP و persistence اتصال محصول از route به service مشترک منتقل شدند؛ route از 280 به 240 خط رسید. چرخه catalog/link/conflict/sync همچنان در یک handler file است؛ یکپارچگی concurrent mapping و stale product payload در link/conflict نیازمند اصلاح است |
| کارتخوان/پایانه | `terminal-settings.tsx`, `routes/terminals.php` | بررسی نشده | provider adapter، وضعیت پرداخت و خطای ارتباط بررسی شود |
| کاربران و مجوزها | `auth-screens.tsx`, `routes/auth-users.php` | بررسی نشده | RBAC سمت سرور، session version و policyها بررسی شود |
| API و bootstrap | `public/api/index.php`, `private/api-bootstrap.php`, `src/lib/api/php-client.ts` | بررسی نشده | dispatch، route ownership، قرارداد و وابستگی مشترک بررسی شود |
| دیتابیس و migration | `schema.sql`, `migrations/` | بررسی نشده | مالکیت جدول، نسخه‌بندی و ارتقای نصب قدیمی بررسی شود |
| پشتیبان‌گیری و بازیابی | مسیرهای inventory-backup و migration | بررسی نشده | جداسازی، مجوز مدیر، transaction و مسیر rollback بررسی شود |
| همگام‌سازی چنددستگاهی | `src/lib/multiplayer/` و bootstrap API | بررسی نشده | polling، تعارض، retry و وابستگی به featureها بررسی شود |
| ابزارها و بسته‌بندی | `scripts/`, `terminal-agent/`, `.github/workflows/` | بررسی نشده | وابستگی build و deploy به ساختار ماژول‌ها بررسی شود |

## قالب ثبت نتیجه هر حوزه

برای هر ردیف، پس از بررسی واقعی این اطلاعات اضافه شود:

- تاریخ و commit بررسی‌شده:
- فایل‌های واقعی بررسی‌شده:
- مرز ماژول و مالکیت داده:
- نتیجه چک‌لیست: تأیید شد / نیازمند اصلاح / نامرتبط / بررسی نشده
- وابستگی‌های نامناسب:
- اصلاحات لازم با اولویت:
- commitهای اصلاح:
- تست/Build/CI اجراشده یا اجرا‌نشده:
- موارد باز:

## ترتیب پیشنهادی ممیزی

1. سفارش، موجودی، رسپی و محصولات؛ چون یکپارچگی داده و تراکنش در آن‌ها مهم است.
2. تنظیمات، کاربران و مجوزها.
3. پیامک و WooCommerce به‌عنوان integrationهای مستقل.
4. مشتریان، تخفیف، هزینه، تأمین‌کننده و گزارش‌ها.
5. ظاهر، چنددستگاهی، backup/restore و ابزارهای انتشار.

این ترتیب صرفاً اولویت ممیزی است و به معنی تأیید یا رد هیچ ماژولی نیست. پس از هر ممیزی، هم این ماتریس و هم نقشه معماری به‌روز شوند.


### یافته تکمیلی ممیزی موجودی محصول — 2026-12-06
در `records-bootstrap.php`، مسیر عمومی ذخیره محصول مقدار `stock` ارسالی را اعتبارسنجی و همراه payload ذخیره می‌کند؛ برای محصول موجود، قبل از upsert قفل `FOR UPDATE` روی خود رکورد محصول مشاهده نشد و مسیر اختصاصی تغییر دستی موجودی محصول نیز در فایل‌های بررسی‌شده پیدا نشد. در عین حال مسیر لغو سفارش محصول را با قفل سطری به‌روزرسانی می‌کند. این تفاوت مسیرها ریسک بازنویسی موجودی هم‌زمان هنگام ویرایش مشخصات محصول را ایجاد می‌کند. اصلاح امن نیازمند endpoint اختصاصی موجودی محصول، حفظ stock در CRUD عمومی و اتصال UI به endpoint جدید است؛ در این مرحله برای جلوگیری از شکستن فرم محصول، تغییری اعمال نشد. وضعیت انبار همچنان «نیازمند اصلاح» است.


### به‌روزرسانی ممیزی موجودی محصول — 2026-12-06
- مسیر دستی POST /products/{id}/stock در routes/inventory-backup.php اضافه شد؛ نقش manager، CSRF، تراکنش، row lock، اعتبارسنجی delta و audit دارد.
- مسیر عمومی ذخیره محصول در records-bootstrap.php اکنون ابتدا رکورد محصول را قفل می‌کند و stock را از مقدار جاری سرور حفظ می‌کند؛ محصول جدید با stock صفر ساخته می‌شود. ترتیب قفل محصول پیش از مواد اولیه با مسیر ثبت سفارش هم‌راستا است.
- UI منو موجودی را فقط نمایش می‌دهد و تغییر آن را از دکمه مستقل به API جدید می‌فرستد؛ فیلد stock از فرم ویرایش/ایجاد حذف شده است.
- وضعیت حوزه انبار همچنان «نیازمند اصلاح» است؛ ledger service، بررسی کامل مسیرهای import/backup و WooCommerce، ترتیب قفل در همه مسیرهای سفارش و ممیزی کامل هنوز باز هستند. هیچ تست اجرایی انجام نشده است.


### هم‌راستاسازی ترتیب قفل موجودی سفارش — 2026-12-06
- در ویرایش سفارش، قفل/بازگردانی موجودی محصول پیش از قفل مواد اولیه قرار گرفت؛ در لغو سفارش نیز قفل و بازگردانی محصول پیش از مواد اولیه انجام می‌شود.
- این ترتیب با ثبت سفارش و ذخیره مشخصات محصول هم‌راستاست: product rows سپس ingredient rows؛ هدف کاهش deadlock بین ویرایش منو، ثبت سفارش، ویرایش سفارش و لغو است.
- Commitها: 1371d679536dfcbf49c8bd2319f6edb37761fa63 (orders-edit.php)، a9614773298ad8c8153cad57d0c216c4f269e727 (orders-status.php).
- ترتیب قفل فقط با بازخوانی کد مقایسه شده؛ آزمون رقابت هم‌زمان MySQL اجرا نشده است.


### حفاظت حذف محصول دارای سابقه — 2026-12-06
- حذف محصول اکنون با تراکنش و قفل ردیف خود محصول انجام می‌شود تا با ثبت/ویرایش/لغو سفارش و تغییر مشخصات محصول رقابت ناامن نداشته باشد.
- حذف در صورت وجود ارجاع از سفارش‌های ثبت‌شده، ledger اثر محصول، محصول فرزند دارای recipe inheritance یا اتصال WooCommerce با خطای 409 رد می‌شود؛ راهکار رابط/عملیاتی غیرفعال‌کردن محصول است.
- Commitها: 390bb98507ad8c1cd6d4a6dc29eaea69aeab0cba و c5cbc397514facff6c0bdf9b5667465458867ea3.
- این محافظت با بازخوانی سورس کنترل شده؛ تست API و رقابت هم‌زمان اجرا نشده است.


### تفکیک routeهای انبار از backup/restore — 2026-12-06
- مسیرهای تغییر دستی موجودی محصول و مواد اولیه از inventory-backup.php به ماژول مستقل private/routes/inventory.php منتقل شدند.
- inventory-backup.php اکنون فقط مسیرهای backup/export، backup/restore و انتقال داده legacy را نگه می‌دارد. public/api/index.php هر دو ماژول را ثبت می‌کند.
- Commitها: 6e67eb8920f103e706f86f364cd0edc8988ad39a (ساخت inventory.php)، 9a6f5785dc8bc1748de0e07a33934466526bf2a9 (تفکیک backup)، d44d21b7ac27945720c19fa93f1e67535bd6193a (ثبت route).
- این تفکیک با بازخوانی فایل‌ها کنترل شده؛ هیچ تست یا build اجرا نشده است.


### استخراج سرویس مشترک دفتر موجودی محصول — 2026-12-06
- منطق تغییر stock محصول از سه route سفارش به private/services/product-stock-ledger.php منتقل شد. تابع apply_product_stock_deltas تراکنش فعال را الزام می‌کند، شناسه‌ها را مرتب می‌کند، ردیف محصول را با FOR UPDATE می‌خواند، مقدار را اعتبارسنجی می‌کند و تغییرات را بدون commit مستقل ذخیره می‌کند.
- orders-create.php برای کسر محصول، orders-edit.php برای معکوس‌سازی اثر قبلی و اعمال اثر جدید، و orders-status.php برای لغو سفارش از همین سرویس استفاده می‌کنند.
- قفل snapshot محصول در create/edit نیز با شناسه مرتب‌شده انجام می‌شود. ترتیب کلی محصول پیش از مواد اولیه در چرخه موجودی حفظ شده است.
- Commitها: cf5725f2ae9b5d88014f26f1e13fe0129b632a9e (service)، 01e92d26ca455c681eedf398c21217840c46ad3f (bootstrap)، 458feb62efa2812abbe2fc935ef1c5768b9cf979 (create)، 752c1aa615d22b61cf164e0d66216f19215c430e (edit)، f87a2d6ba133e9215100e42250375603483a4607 (cancel)، bc81b388a805511ec996fd08d0894604712d0ec2 و e1905084627494b05a3538cbe46cd3687ce796bc (مرتب‌سازی snapshot locks)، 2d15404225ead687e34f5b94008564b3b27a9a87 (اعتبارسنجی service).
- این refactor با بازخوانی سورس کنترل شده است؛ هیچ تست، build، lint، typecheck یا CI اجرا نشده و رقابت هم‌زمان MySQL تأیید نشده است.


### استخراج سرویس مشترک دفتر اثرهای سفارش — 2026-12-06
- فایل private/services/order-effects-ledger.php اضافه شد: قفل اثرهای فعال سفارش، تجمیع مقدار effectهای ingredient/product، ثبت effectهای موجودی برای create/edit و علامت‌گذاری برگشت اثرها در edit/cancel.
- orders-create.php، orders-edit.php و orders-status.php از توابع مشترک استفاده می‌کنند. درج اثر customer همچنان در route باقی مانده تا منطق امتیاز/مبلغ/مراجعه به‌صورت ناخواسته تغییر نکند.
- تابع‌ها تراکنش را commit نمی‌کنند؛ مالکیت transaction همچنان با route سفارش است. lock rowها و تغییر موجودی نیز در همان تراکنش انجام می‌شود.
- Commitها: f1b9c0efe2522150ee35e827c23c9da055880fa6 (service)، d90f9527b38b000c3ffae0b031c94202b677b104 (bootstrap)، fac94fd0666e2d698c85f2414db9c9494ed2a878 (create)، 38c60fc9694e51400a4912a691e305dcdcd85482 (edit)، a15eca48634e701a4afc31ec0649f0ca89f0e1eb (cancel).
- این refactor با بازخوانی سورس کنترل شده؛ هیچ تست، build، lint، typecheck یا CI اجرا نشده است.


### استخراج سرویس مشترک دفتر موجودی مواد اولیه — 2026-12-06
- private/services/ingredient-stock-ledger.php اضافه شد. تابع apply_ingredient_stock_effects ابتدا اثرهای بازگشتی قبلی را اعمال می‌کند، سپس مصرف جدید را بررسی/اعمال می‌کند؛ همه ردیف‌ها با شناسه مرتب و FOR UPDATE قفل می‌شوند و تابع transaction را commit/rollback نمی‌کند.
- orders-create.php کسر مواد و policy کمبود را به سرویس سپرد؛ orders-edit.php بازگردانی اثر قبلی و مصرف جدید را در یک مرحله اتمیک انجام می‌دهد؛ orders-status.php در لغو، اثر مواد را با همان سرویس برمی‌گرداند.
- محاسبه بهای تمام‌شده پس از قفل/اعمال مواد باقی مانده تا مقدارگذاری تاریخی سفارش با همان snapshot انبار انجام شود.
- Commitها: e585e87f30bbb8067d56cdd0a95aa95c97828c25 (service)، c79dae27592ddd7290c491c26f1865be4a0cf957 (bootstrap)، 8743fa7ac3fee1a952b74e70df3c264f5d090915 (create)، 6360e71b0f45150e50ec9cd8ff048a17f6b3495d (edit)، 647cbd632e92754925836be24a90a581bb5aca8e (cancel).
- بازبینی فقط با خواندن سورس انجام شده؛ تست تراکنش، رقابت هم‌زمان، Build و CI اجرا نشده‌اند.


### استخراج بازگردانی اثرهای باشگاه مشتریان — 2026-12-06
- private/services/customer-loyalty-ledger.php اضافه شد؛ تابع reverse_customer_order_effect ردیف مشتری را با FOR UPDATE می‌خواند، امکان بازگردانی امتیاز را بررسی می‌کند و points/totalSpent/visits را در همان transaction به‌روزرسانی می‌کند.
- orders-edit.php و orders-status.php از تابع مشترک استفاده می‌کنند؛ خطای خرج‌شدن قبلی امتیاز همچنان با 409 و همان error code برمی‌گردد.
- ثبت اثر جدید مشتری و محاسبه امتیاز در create/edit فعلاً در routeها باقی مانده؛ استخراج کامل چرخه loyalty هنوز تمام نشده است.
- Commitها: 3c3b0cf488784b229c6cfd33647771bf4a39f9c0 (service)، 888b32530051cc76cddc7ddb67ceb9eb6a4e63d6 (bootstrap)، 2c9cc1afd3be0477a5421dab0a19ea4ea1a18074 (edit)، 4b7ce305514c3c037d2d2630cf2bc270011c1310 (cancel). تست/Build/CI اجرا نشده است.


### ممیزی خرید تأمین‌کننده و محافظت همگام‌سازی WooCommerce — 2026-12-06
- private/services/supplier-inventory-ledger.php اضافه شد. apply_supplier_ingredient_receipts ورود مواد اولیه و محاسبه weighted average را یکپارچه می‌کند؛ هر دو مسیر فاکتور چندقلمی و خرید تکی از سرویس مشترک استفاده می‌کنند. سرویس transaction را مالک نمی‌شود و ردیف مواد را با شناسه مرتب و FOR UPDATE قفل می‌کند.
- سازگاری موجودی منفی حفظ شد: خرید جدید می‌تواند موجودی منفی مجاز ناشی از فروش با سیاست allow_negative را به سمت صفر/مثبت برگرداند؛ بهای قبلی منفی به صفر clamp می‌شود، مشابه رفتار قبلی.
- در WooCommerce sync، pull نام/قیمت قبلاً payload محصول را از snapshot ابتدای sync کامل بازنویسی می‌کرد و می‌توانست stock هم‌زمان تغییرکرده را از بین ببرد. اکنون پس از دریافت remote، محصول POS با FOR UPDATE دوباره خوانده می‌شود و فقط فیلدهای catalog واقعاً pull‌شده merge می‌شوند؛ transaction DB کوتاه است و درخواست شبکه داخل transaction انجام نمی‌شود.
- Commitها: 251d20c20f4329765f9135ca150f6055e3ce286e (supplier service)، a1b437a438b5ce342b282af5e3edb02d5b00716d (bootstrap)، 2520f46559b7c0be3bb6660bcc727004a167ff22 (purchase/invoice integration)، f405fb949245b96e3b5426573a1b5c82795d7ed0 (negative stock compatibility)، ec91c70d1d01d4db873ea809fd0fb6b4fe77bc43 و 8b40de5e12654ed9b36ae4bff9b844ecbb805c93 (WooCommerce stale-payload protection).
- بازخوانی سورس انجام شده؛ تست خرید چندقلمی، میانگین بهای خرید، موجودی منفی، رقابت هم‌زمان و اتصال واقعی WooCommerce اجرا نشده‌اند.



### تکمیل اعمال اثر جدید باشگاه مشتریان — 2026-12-06
- تابع apply_customer_order_effect به private/services/customer-loyalty-ledger.php اضافه شد. تابع فقط در transaction فعال کار می‌کند و انتظار دارد route پیش‌تر ردیف مشتری را با FOR UPDATE قفل کرده و کنترل‌های اعتبارسنجی/قیمت‌گذاری امتیاز را انجام داده باشد.
- orders-create.php و orders-edit.php برای تغییر points/totalSpent/visits از سرویس مشترک استفاده می‌کنند؛ منطق تعیین pointsToSpend، pointsEarned، تنظیمات نرخ تبدیل و خطای customer_changed_requote در route باقی مانده تا قرارداد فعلی تغییر نکند.
- پاسخ‌های API و ثبت pos_order_effects بدون تغییر باقی مانده‌اند. سرویس transaction را commit نمی‌کند.
- Commitها: 4cfa1a007ee0d4dfdb015618614b7af7fd329960 (service)، 52cbf0c938d38708b27234e77e80ef616acde79d (create)، a9d4d093708fb117da3856b448ebce62c78f321a (edit).
- بازخوانی سورس لازم است؛ تست امتیاز، ویرایش سفارش، لغو و رقابت هم‌زمان اجرا نشده‌اند.



### بازبینی تکمیلی چرخه تأمین‌کننده، وفاداری و گزارش — 2026-12-06
- تأمین‌کننده: ثبت فاکتور چندقلمی و خرید تکی، پرداخت/تسویه و به‌روزرسانی مانده در transaction انجام می‌شوند؛ ردیف تأمین‌کننده پیش از مواد اولیه قفل می‌شود. CRUD عمومی پروفایل مانده مالی را از مقدار فعلی سرور حفظ می‌کند و حذف مستقیم سوابق دفتر خرید/تسویه مسدود است.
- اصلاح/ابطال خرید موجود نیست. حذف یا ویرایش خریدی که موجودی و weighted average را تغییر داده، بدون نگهداری اثر معکوس و محاسبه مجدد زنجیره خریدهای بعدی خطرناک است؛ بنابراین افزودن endpoint ساده DELETE/PATCH در این مرحله تصمیم ایمن نیست.
- تسویه به تأمین‌کننده غیرفعال مجاز است، اما خرید جدید فقط برای تأمین‌کننده فعال ثبت می‌شود.
- وفاداری: ثبت اثر جدید و معکوس‌سازی آن اکنون در customer-loyalty-ledger.php متمرکز است؛ محاسبه نرخ تبدیل و tier همچنان در مسیرهای فعلی باقی مانده تا قرارداد رفتاری تغییر نکند.
- گزارش/هزینه: صفحه هزینه مستقل وجود دارد و گزارش‌ها در ReportsScreen مصرف می‌شوند؛ ممیزی کامل فرمول‌های سود، COGS، فیلترها و XLSX همچنان باز است.
- یادداشت ممیزی انبار: وضعیت فعلی برخلاف مشاهده قدیمی در بندهای پیشین همین سند است؛ endpoint موجودی محصول در routes/inventory.php قرار دارد، CRUD عمومی stock جاری را حفظ می‌کند، و UI تغییر موجودی را از مسیر endpoint مستقل انجام می‌دهد. یادداشت قدیمی مسیر inventory-backup.php و نبود endpoint را نباید وضعیت فعلی تلقی کرد.
- این مرحله صرفاً بازخوانی سورس بود؛ هیچ تست/Build/CI اجرا نشده است.


### ممیزی گزارش‌ها و جداسازی route گزارش — 2026-12-06
- GET `/reports/summary` اکنون در `private/routes/reports.php` قرار دارد و `public/api/index.php` آن را به‌صورت مستقل بارگذاری می‌کند؛ `reports-sms.php` فقط مسئولیت‌های SMS را نگه می‌دارد. قرارداد URL و JSON پاسخ تغییری نکرده است.
- گزارش فقط برای manager است؛ تاریخ‌ها ISO معتبر، حداکثر بازه 366 روز و بر مبنای روز تهران هستند. بازه روز تهران پیش از query سفارش‌ها به UTC تبدیل می‌شود. سفارش لغوشده از فروش/COGS/تعداد معتبر کنار گذاشته می‌شود و جداگانه شمرده می‌شود.
- فروش گزارش از subtotal پس از کسر tier/code/points discount محاسبه می‌شود و tax جداست؛ سود ناخالص = فروش گزارش - COGS و سود خالص = سود ناخالص - هزینه عملیاتی. هزینه دسته «مواد اولیه» از هزینه عملیاتی کنار گذاشته و در خرید مواد اولیه گزارش می‌شود.
- COGS سفارش‌های جدید/ویرایش‌شده از snapshot `items[].unitCost` ذخیره‌شده استفاده می‌کند؛ برای سفارش legacy فاقد این فیلد، fallback به `products.cost` فعلی وجود دارد و ممکن است بهای تاریخی دقیق نباشد. دسته محصول نیز از دسته‌بندی فعلی محصول resolve می‌شود، نه snapshot سفارش؛ تغییر دسته می‌تواند طبقه‌بندی گذشته را جابه‌جا کند.
- فروش محصول/دسته بر مبنای قیمت ردیف پیش از تخصیص تخفیف سفارش گزارش می‌شود؛ بنابراین جمع این بخش الزاماً با فروش خالص headline برابر نیست. در این مرحله تخصیص تخفیف به ریزمحصولات یا بازسازی تاریخچه انجام نشد.
- Excel از همان پاسخ server summary ساخته می‌شود و export/print تا دریافت summary غیرفعال است. هزینه‌ها صفحه مستقل دارند و حذف/تغییر نام دسته در backend نیز استفاده و rename سوابق را کنترل می‌کند.
- Commitهای جداسازی route: `fa07e898288a818515050bc77ca4a49de63a778d` (reports.php)، `fc5e56cabb39facd3177412890d9ee94c8ae9954` (reports-sms.php)، `e30030094cc3b3475ab6e78a4463242334c21950` (route registration).
- بازخوانی سورس و fetch مجدد انجام شد؛ هیچ تست، PHP lint، Build، typecheck یا CI اجرا نشده است.


### ممیزی کد تخفیف و چرخه مصرف — 2026-12-06
- هنگام ثبت سفارش، قواعد کد شامل نوع/مقدار، بازه تاریخ تهران، حداقل سفارش، سقف کل، مخاطب و سطح مشتری در PHP بررسی می‌شود؛ در transaction ردیف کد با `FOR UPDATE` قفل و تعداد مصرف از بیشینه شمارنده ذخیره‌شده و redemptionهای فعال محاسبه می‌شود.
- سقف هر مشتری از `pos_discount_redemptions` و شناسه مشتری محاسبه می‌شود؛ سفارش مهمان شناسه مشتری ندارد و این محدودیت برای مهمان قابل اعمال نیست.
- در ویرایش سفارش، redemption قبلی در همان transaction برگشت داده می‌شود و در صورت استفاده مجدد از کد، رکورد موجود دوباره فعال یا رکورد جدید درج می‌شود. در لغو نیز redemption یک‌بار برگشت داده و شمارنده کم می‌شود.
- فرم کد جدید یک شرط JSX نامعتبر داشت که نمایش فرم ایجاد کد را مختل می‌کرد؛ ساختار شرط اصلاح شد. تاریخ شروع پیش‌فرض اکنون با روز تهران است و تاریخ پایان به انتهای همان سال میلادی تهران تنظیم می‌شود.
- مورد باز: لایه ذخیره عمومی `discounts` هنوز یکتایی کد نرمال‌شده را به‌صورت مستقل enforce نمی‌کند؛ duplicate code می‌تواند باعث انتخاب اولین رکورد هم‌نام در lookup سفارش شود. این مورد برای اصلاح backend در بسته بعدی ثبت شد.
- Commit اصلاح UI: `6e7ea85286493c52038e82ab141956a43a4e1ede`. fetch مجدد سورس انجام شد؛ تست، Build، lint و typecheck اجرا نشده‌اند.


### تکمیل محافظت ذخیره کد تخفیف — 2026-12-06
- ذخیره `discounts` در API اکنون manager-only است؛ code به uppercase/trim canonical می‌شود و قالب/نوع/مقدار/سقف‌ها/audience/date range اعتبارسنجی می‌شوند.
- در transaction، رکوردهای کد با `FOR UPDATE` خوانده می‌شوند؛ کد تکراری با مقایسه نرمال‌شده رد می‌شود و `usedCount` از payload مرورگر پذیرفته نمی‌شود؛ مقدار سرور حفظ می‌شود.
- Commitها: `43ed906219461eefcd013466a43a996dddaa7a4e` و `a7685c835a63875e19616d8ab5beca2e66c89d9a`.
- بازخوانی سورس لازم است؛ تست API، رقابت هم‌زمان ایجاد کد، Build/lint/typecheck اجرا نشده‌اند.


### ممیزی مسیرهای import و backup محصول — 2026-12-06
- خروجی backup شامل تمام `pos_records` (از جمله products و supplier ledger)، سفارش‌ها، order effects، discount redemptions و counters است؛ تنظیمات محرمانه gateway SMS صادر نمی‌شود. اطلاعات secret عامل کارتخوان نیز صادر نمی‌شود.
- restore فقط روی دیتابیس کاملاً خالی و در transaction اجرا می‌شود؛ سفارش‌ها، effects و redemptions نیز برگردانده می‌شوند. عامل‌های کارتخوان غیرفعال بازسازی می‌شوند و پرداخت‌های queued/processing به unknown تبدیل می‌شوند.
- legacy import فقط manager+CSRF و دیتابیس خالی است؛ تاریخچه سفارش‌ها وارد نمی‌شود. مسیر پیش از این فقط خالی بودن records/orders را می‌سنجید؛ اکنون counter و تمام جدول‌های POS/terminal را قفل و خالی بودن کل مجموعه را بررسی می‌کند تا با restore/درخواست موازی رقابت نکند.
- در import اولیه، stock موجود در رکورد legacy محصول به‌عنوان وضعیت اولیه منتقل می‌شود؛ این مسیر جایگزین ledger adjustment روزمره نیست. restore نیز بازسازی کامل وضعیت روی دیتابیس خالی است و نباید با endpoint تغییر دستی stock اشتباه گرفته شود.
- Commit اصلاح import: `478b22121866fcd9ff5b6827d70aa617b3faf4d3`.
- بازمانده: ممیزی کامل فرم‌های منو، محصول متغیر/variation، ارتباط با WooCommerce و داده‌های legacy خارج از محدوده import حاضر. تست restore/import و رقابت هم‌زمان اجرا نشده است.


### استخراج adapter پایه WooCommerce — 2026-12-06
- `private/services/woocommerce-client.php` مالک helperهای `threefood_wc_read/save`, `threefood_wc_request`, `threefood_wc_links_read/save` است؛ شامل رمزنگاری AES-256-GCM اعتبارنامه، ذخیره mapping و درخواست cURL با TLS verification و timeout است.
- `private/routes/woocommerce.php` این سرویس را require می‌کند و orchestration/authorization endpointهای settings/catalog/links/conflicts/sync را نگه می‌دارد. مسیر API و payload تغییر نکرده است.
- Commitها: `e186d1f1c92ba7e601cedced55b467309cf4410e` (service)، `bab7808febcc8b4d7f00a78c43e43ab82a49b414` (route).
- یافته‌های باز: mapping به‌صورت یک JSON system_meta کامل read-modify-write می‌شود و قفل تراکنشی ندارد؛ درخواست‌های هم‌زمان می‌توانند تغییر یکدیگر را overwrite کنند. در link/conflict نیز product payload ابتدا خوانده و پس از remote HTTP request کامل بازنویسی می‌شود؛ برخلاف اصلاح sync، این مسیرها هنوز احتمال overwrite کردن stock هم‌زمان را دارند. تغییر mapping به POS product دیگر نیز باید stale `woocommerceId` محصول قبلی را پاک کند و یکتایی سمت WooCommerce را enforce کند. در این مرحله اصلاح رفتاری انجام نشد تا بدون آزمون API/رقابت، اتصال‌های موجود آسیب نبینند.
- fetch مجدد service و route انجام شد؛ تست، PHP lint، Build، typecheck و CI اجرا نشده‌اند.


### ایمن‌سازی نوشتن mapping و حل تعارض WooCommerce — 2026-12-06
- مسیر `POST /woocommerce/links` پس از دریافت remote و خارج از transaction، mapping را با `FOR UPDATE` می‌خواند و هم‌زمان ردیف محصول POS را قفل می‌کند؛ baseline از payload تازه ساخته می‌شود و ذخیره mapping و `woocommerceId` محصول در یک transaction انجام می‌شود.
- هنگام جایگزینی مقصد یک لینک، شناسه WooCommerce از محصول قبلی پاک می‌شود؛ مگر آنکه همان محصول هنوز لینک اصلی دیگری داشته باشد. لینک تکراری یک محصول POS به کلید WooCommerce متفاوت رد می‌شود.
- مسیر حل تعارض نیز پس از I/O شبکه، mapping و محصول را دوباره داخل transaction قفل و تازه‌خوانی می‌کند؛ فقط فیلد name یا price تغییر می‌کند و سایر فیلدها از جمله stock حفظ می‌شوند. اگر snapshot تعارض در فاصله درخواست تغییر کرده باشد، پاسخ 409 `conflict_changed` برمی‌گردد.
- درخواست‌های HTTP درون transaction اجرا نمی‌شوند. ریسک باقی‌مانده: در انتخاب `pos` برای حل تعارض، PUT remote پیش از قفل/اعتبارسنجی نهایی انجام می‌شود؛ در رقابت بسیار نزدیک ممکن است remote تغییر کند ولی ثبت محلی با 409 رد شود. این مسیر نیازمند تست اتصال واقعی و بررسی جبرانی مستقل است.
- Commitها: `d0bd263c83ee1eeb89ab981f4df051055ecbddb1` (link)، `c6f2de49757f0cf3b23a3f8396de8a67e111cc41` (conflict). سورس مجدداً fetch شد؛ هیچ تست، PHP lint، Build، typecheck یا CI اجرا نشده است.


### اصلاح کنترل پیامک‌های وضعیت و مجوز الگوها — 2026-12-06
- رویداد `order_dispatched` در UI و چرخه تغییر وضعیت سفارش وجود داشت اما در allowlist سرور برای الزام الگوی خدماتی نبود؛ به فهرست رویدادهای محافظت‌شده اضافه شد تا این وضعیت نیز نتواند به متن آزاد/پیامک عادی fallback کند. Commit: `74c372562b5490808d4c431c13f99e9745801d32`.
- نوشتن resource `templates` از API عمومی رکوردها اکنون manager-only است؛ cashier همچنان می‌تواند الگوها را بخواند اما نمی‌تواند شناسه/وضعیت الگوی خدماتی را تغییر دهد. Commit: `315cbb89062390c4ffdec48d4bca730d46f74f4c`.
- UI رویدادهای سفارش شامل order_dispatched بود؛ کنترل سرور با آن هم‌تراز شد. ذخیره تنظیمات gateway همچنان endpoint مجزای manager-only و رمزگذاری‌شده است.
- سورس fetch شد؛ تست ارسال واقعی، تست نقش‌ها، PHP lint، Build، typecheck و CI اجرا نشده‌اند.


### الزام رضایت پیامکی کمپین در سمت سرور — 2026-12-06
- مسیر `/sms/send` برای رویدادهای `campaign` و `birthday_prompt` اکنون `customerId` اجباری می‌گیرد و رکورد مشتری را از MySQL می‌خواند؛ فقط در صورت `smsConsent === true` و تطبیق شماره پرونده با شماره مقصد اجازه ارسال می‌دهد. خطای عدم رضایت با 403 و نبود شناسه مشتری با 422 برمی‌گردد.
- صفحه کمپین و ارسال درخواست تاریخ تولد، شناسه مشتری و نوع رویداد را به API می‌فرستند. ارسال دستی همچنان رویداد `manual` است و به این کنترل رضایت کمپین وابسته نیست. همه این ارسال‌ها از خط عادی اختصاصی استفاده می‌کنند.
- ثبت audit ارسال اکنون نوع رویداد و شناسه مشتری کمپین/درخواست تولد را هم ثبت می‌کند. کنترل سمت UI حفظ شده و کنترل مستقل سمت سرور اضافه شده است.
- Commitها: `94eb2eaacf4b84e3331c302d926438035cdc5dc2` (سرور)، `82fa8728f1c3a184ed3cfb55d980276c64858cc1` (ارسال UI)، `348c5d3cb1157b88beed30a31b5c78a6e4ddf634` (SMS screen)، `72b1096325aac062ff5829b3c1d7bbdfccf5cca0` (API type)، `73fb95aa444bfc582d7412ea54544debf6fc9f9e` (forward identity).
- مستندات بازرسی و handoff همگام شدند. سورس‌ها پس از ثبت fetch شدند؛ هیچ تست، lint، build، typecheck یا CI اجرا نشده است.


### همسان‌سازی ارسال عادی با مستند SmartSMS ملی‌پیامک — 2026-12-06
- با مراجعه به فایل مرجع پیوست‌شده `webservice-Smart.pdf`، مسیر REST ارسال عادی/تبلیغاتی باید `https://rest.payamak-panel.com/api/SmartSMS/Send` باشد، نه `.../api/SendSMS/SendSMS`. هر دو مسیر تست اتصال و ارسال عادی/کمپین به SmartSMS تغییر کردند.
- پاسخ موفق SmartSMS طبق سند JSON شامل `RetStatus=1`، `StrRetStatus=Ok` و `Value` غیرخالی است؛ parser ارسال عادی با این قرارداد تطبیق داده شد. شرط شناسه بیش از ۱۵ رقم فقط برای سرویس خدماتی `BaseServiceNumber` باقی ماند؛ چون سند SharedNumber برای آن قرارداد جداگانه تعریف کرده است.
- ارسال خدماتی همچنان روی REST `.../api/SendSMS/BaseServiceNumber` باقی است و پارامترهای username/password/to/text/bodyId را مطابق `webservice-SharedNumber.pdf` می‌فرستد.
- Commit: `fedae98eb5edcb06d6007dcc38dcdc72dca80f51`. این اصلاح بر اساس مستندات PDF آپلودشده انجام شد؛ ارسال واقعی و تست provider اجرا نشده است.


### محدودسازی نقش برای ارسال دستی و کمپین پیامک — 2026-12-06
- رویدادهای `manual`، `campaign` و `birthday_prompt` در API ارسال پیامک اکنون فقط برای نقش manager مجازند. صندوق‌دار همچنان می‌تواند از مسیرهای مجاز اعلان وضعیت سفارش استفاده کند، اما نمی‌تواند با فراخوانی مستقیم endpoint ارسال دستی/کمپین تبلیغاتی اجرا کند.
- این محدودیت مکمل کنترل رضایت مشتری برای رویدادهای campaign و birthday_prompt است. ارسال دستی مدیر عمداً از کنترل رضایت کمپین جداست؛ بنابراین مدیر باید استفاده دستی را فقط در موارد مجاز کسب‌وکار انجام دهد.
- Commit: `a05cedc5c8c0d8758f1738d208f6b57a33e75118`. هیچ تستی اجرا نشده است.


### مقاوم‌سازی انتقال HTTP پیامک برای هاست cPanel — 2026-12-06
- ارسال پیامک اکنون در صورت وجود cURL از آن با timeout اتصال ۸ ثانیه، timeout کل ۲۰ ثانیه و اعتبارسنجی TLS استفاده می‌کند؛ اگر cURL موجود نباشد، به stream با TLS verification و `ignore_errors` fallback می‌کند. کد وضعیت HTTP در هر دو مسیر به‌صورت یکسان ثبت می‌شود.
- این تغییر وابستگی ارسال پیامک به فعال بودن `allow_url_fopen` را در هاست‌هایی که cURL دارند برطرف می‌کند. Commitها: `6dd3e30839a0c9766391e3307c6bcccf53598a71` و اصلاح header fallback در `4896ab7c4ac7365aebd4b449461e49f584f96ff6`.
- سورس مجدداً fetch شد؛ تست شبکه و ارسال واقعی اجرا نشده است.


### اعمال پسوند لغو الزامی SmartSMS — 2026-12-06
- طبق `webservice-Smart.pdf`، پاسخ خطای SmartSMS با کد 15 برای نبود عبارت `لغو11` در انتهای متن تعریف شده است. API سرور اکنون برای تمام پیامک‌های عادی (تست، دستی و کمپین) در صورت نبود این پسوند، آن را خودکار اضافه می‌کند؛ پیامک خدماتی BaseServiceNumber تحت این قاعده نیست.
- طول پیام پس از افزودن پسوند کنترل می‌شود و متن نهایی ارسال‌شده در `effectiveText` به کلاینت برمی‌گردد تا در لاگ همان متن ثبت شود.
- Commitها: `00c0c98549142d4ea66b5fd19a9757d6ae66eb4f` (سرور)، `82d6d3b0146cdb089018ed13bbea5c367be4063b` (API type)، `34ed616d2e61be7e01c3932eb137dbbe5c0d5873` (لاگ UI). هیچ ارسال واقعی انجام نشده است.


### بستن مسیرهای دورزدن کنترل رویداد و فعال‌بودن پیامک وضعیت — 2026-12-06
- API ارسال پیامک اکنون فقط رویدادهای شناخته‌شده `manual`، `campaign`، `birthday_prompt` و هفت رویداد وضعیت سفارش را می‌پذیرد؛ رشته دلخواه یا event ناشناخته با 422 رد می‌شود. مقادیر قدیمی مدل `points_earned` و `discount_used` در حال حاضر از مسیر ارسال فعال پشتیبانی نمی‌شوند و تا زمان پیاده‌سازی کامل در UI/سرور نباید از API پذیرفته شوند.
- برای پیامک‌های وضعیت سفارش، فقط `enabled=true` اجازه ارسال به مشتری می‌دهد؛ `managerEnabled` به‌تنهایی دیگر نمی‌تواند جایگزین روشن‌بودن اعلان مشتری شود. این جداسازی مانع ارسال به مشتری در حالی می‌شود که رویداد مشتری خاموش است.
- لاگ audit ارسال شامل شناسه مشتری کمپین/درخواست تولد نیز هست. Commitها: `a818df7ba46142580a3717cb1be0e59d75fd0e63` و `66ef4378d13f31000ae49e14d20dcd95f43bf8e5`.
- بررسی متنی و fetch انجام شد؛ هیچ تست، lint، build، typecheck یا CI اجرا نشده است.


### تفکیک وضعیت آمادگی پیامک خدماتی و عادی در Diagnostics — 2026-12-06
- خروجی `/sms/diagnostics` قبلاً نبودن سرشماره را به‌عنوان مشکل کلی تنظیمات گزارش می‌کرد، در حالی که ارسال خدماتی BaseServiceNumber به سرشماره اختصاصی نیاز ندارد. اکنون `serviceReady` (فعال بودن درگاه + نام کاربری + API Key) و `standardReady` (همان موارد + سرشماره اختصاصی) جداگانه برگردانده می‌شوند.
- مقدار `reason=service_ready_standard_sender_missing` یعنی ارسال خدماتی آماده است ولی ارسال عادی/SmartSMS هنوز سرشماره ندارد؛ خطا یا عدم آمادگی ارسال خدماتی محسوب نمی‌شود.
- Commit: `328bd5fb048d7c07410feae5d69a129de5143060`. تست provider یا اتصال زنده انجام نشده است.
