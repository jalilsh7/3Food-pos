# ماتریس ممیزی ماژولار بودن قابلیت‌ها — V2

تاریخ ایجاد: 2026-12-06  
شاخه مرجع: `main`  
قاعده: فقط بررسی واقعی فایل‌ها و قراردادها می‌تواند وضعیت را از «بررسی نشده» تغییر دهد. این جدول ادعای ممیزی انجام‌شده نیست.

## وضعیت حوزه‌ها

| حوزه | فایل‌ها/مسیرهای مرجع اولیه | وضعیت ممیزی | نکته/قدم بعدی |
|---|---|---|---|
| پوسته و مسیریابی Frontend | `src/main.tsx`, `src/router.tsx`, `src/routes/`, `src/features/pos/app.tsx` | بررسی نشده | مرز orchestration و صفحه‌ها، وابستگی‌ها و اندازه app بررسی شود |
| فروش و سفارش | `src/features/pos/app.tsx`, `src/lib/pos/`, `php-backend/private/routes/orders*.php` | نیازمند اصلاح | بازبینی محدود انجام شد: create/edit/status جدا هستند اما در scope مشترک dispatcher اجرا می‌شوند. در edit قبلاً اثر موجودی محصول restore/re-apply و ledger جدید ثبت نمی‌شد؛ اصلاح `635c188` انجام شد. جداسازی service/domain و ممیزی کامل تراکنش‌ها هنوز باز است. تست اجرا نشده است |
| محصولات و منو | `src/features/pos/app.tsx`, `src/lib/pos/model.ts`, `php-backend/private/routes/records-bootstrap.php` | بررسی نشده | فرم‌ها، مدل، API و persistence از هم تفکیک شوند |
| رسپی و بهای تمام‌شده | `private/services/recipe-cost.php` و مسیرهای سفارش | نیازمند اصلاح | محاسبه بهای تمام‌شده، resolver/اعتبارسنجی رسپی مؤثر، تجمیع مصرف مواد پایه و افزودنی‌های انتخابی به سرویس مشترک منتقل شد؛ create/edit از آن استفاده می‌کنند. ثبت و معکوس‌سازی اثرات موجودی هنوز در routeهاست. تست نشده |
| انبار و موجودی | routes/inventory.php، inventory-backup.php و order routes | نیازمند اصلاح | مسیر دستی مواد اولیه و محصول هر دو endpoint مستقل manager/CSRF/transaction/row-lock/audit دارند. CRUD محصول stock جاری را حفظ می‌کند؛ محصول جدید با صفر آغاز می‌شود. restore effect محصول را می‌پذیرد. ledger service، import/backup و WooCommerce و ممیزی کامل هنوز باز است |
| مشتریان و وفاداری | `src/features/pos/customers-screen.tsx`, `private/services/customer-loyalty-ledger.php`, order routes | نیازمند اصلاح | ثبت و بازگردانی اثر سفارش به سرویس مشترک منتقل شده؛ قواعد tier/discount و صفحه مشتریان هنوز جداگانه ممیزی کامل نشده‌اند. تست گردش کامل امتیاز اجرا نشده است |
| تخفیف‌ها و کدها | صفحه کدها، مدل و مسیرهای سفارش | بررسی نشده | اعتبارسنجی و رزرو/بازگشت مصرف کد بررسی شود |
| هزینه‌ها و تأمین‌کنندگان | `src/features/pos/suppliers-screen.tsx`, `src/features/pos/expenses-screen.tsx`, `php-backend/private/routes/records-bootstrap.php`, `private/services/supplier-inventory-ledger.php` | نیازمند اصلاح | ثبت فاکتور چندقلمی، خرید تکی و پرداخت در transaction با قفل تأمین‌کننده انجام می‌شود؛ تغییر مانده فقط از مسیر مالی انجام می‌شود و CRUD عمومی مانده سرور را حفظ می‌کند. اصلاح/ابطال خرید به دلیل نبود ledger معکوس موجودی/میانگین بها امن نیست و فعلاً پشتیبانی نمی‌شود. ارتباط هزینه‌ها با پرداخت تأمین‌کننده و تطبیق مالی هنوز ممیزی کامل نشده است. |
| گزارش‌ها و خروجی‌ها | `src/features/pos/reports-screen.tsx`, `src/features/pos/expenses-screen.tsx`, order bootstrap | نیازمند بررسی | گزارش‌های مالی و هزینه در رابط تجمیع می‌شوند؛ منبع داده، فیلتر بازه، حذف هزینه‌ها، سود/بهای تمام‌شده و سازگاری خروجی XLSX هنوز به‌صورت کامل ردیابی نشده است |
| تنظیمات عمومی | `src/features/pos/settings-screen.tsx`, `records-bootstrap.php` | بررسی نشده | namespace، default، validation و مالک هر تنظیم مشخص شود |
| ظاهر و تم | `appearance-settings.tsx`, `appearance.php`, `src/lib/appearance.tsx` | بررسی نشده | adapter و استقلال از تنظیمات عمومی بررسی شود |
| پیامک | `sms-screen.tsx`, `reports-sms.php`, ماژول‌های private SMS | بررسی نشده | provider adapter، خط عادی/خدماتی، template، event، campaign و delivery جداگانه بررسی شوند |
| WooCommerce | `woocommerce-settings.tsx`, `routes/woocommerce.php` | نیازمند اصلاح | بازبینی محدود: تنظیمات اتصال و catalog/link/sync/conflict در یک فایل route بزرگ تجمیع شده‌اند؛ stock push قبلاً در `sales_only` هم اجرا می‌شد و اصلاح شد تا در این حالت موجودی سایت را بازنویسی نکند. adapter/service مستقل و ممیزی کامل باز است |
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
