# نقشه معماری و مالکیت فایل‌ها — PersiaCoder POS V2

> این سند نقشه عملیاتی ساختار فعلی مخزن است؛ فهرست فایل‌ها بر اساس شاخه `main` در تاریخ 2026-12-06 تهیه شده است. این نقشه به معنی ایده‌آل یا نهایی بودن تمام مرزبندی‌های فعلی نیست. هر تغییر معماری باید به‌تدریج و با حفظ رفتار موجود انجام شود.

## 1) مرزهای اصلی سیستم

- **رابط کاربری (Frontend):** React + TypeScript در `src/`. مسئول نمایش، تعامل کاربر، وضعیت موقت رابط و فراخوانی API است.
- **لایه ارتباط با سرور:** `src/lib/api/php-client.ts`. قرارداد HTTP سمت مرورگر با API PHP؛ نباید منطق تجاری یا دسترسی مستقیم دیتابیس در آن قرار گیرد.
- **منطق و مدل مشترک Frontend:** `src/lib/pos/`. مدل داده، store و formatterهای دامنه.
- **API عمومی:** `php-backend/public/api/index.php`. ورودی HTTP و dispatch؛ منطق هر قابلیت باید در ماژول route مربوط قرار بگیرد.
- **منطق خصوصی Backend:** `php-backend/private/`. bootstrap، پیکربندی نمونه و route handlerها. فایل واقعی config و secrets نباید commit شوند.
- **پایگاه داده:** `php-backend/schema.sql` برای نصب تازه و `php-backend/migrations/` برای ارتقای دیتابیس‌های موجود.
- **ابزار و بسته‌بندی:** `scripts/`، `terminal-agent/` و workflowهای `.github/`.
- **مستندات:** `docs/v2/` مرجع تصمیم‌ها، وضعیت کار، قراردادها و راهنمای توسعه V2.

## 2) نقشه فایل‌های Frontend

### نقطه ورود و مسیریابی
| فایل | مسئولیت | قاعده تغییر |
|---|---|---|
| `src/main.tsx` | نقطه ورود برنامه | فقط bootstrap و اتصال provider/router؛ منطق صفحه اضافه نشود |
| `src/router.tsx` | ساخت router | تغییر مسیرها با توجه به route tree |
| `src/routeTree.gen.ts` | خروجی تولیدشده مسیرها | دستی ویرایش نشود؛ منبع تولید را تغییر دهید |
| `src/routes/` | تعریف routeهای برنامه | route فقط اتصال مسیر به صفحه/قابلیت باشد |

### قابلیت‌های POS
| فایل | مسئولیت |
|---|---|
| `src/features/pos/app.tsx` | پوسته و هماهنگ‌کننده اصلی POS و جریان‌های اصلی رابط |
| `src/features/pos/pos-data.ts` | داده/تعریف‌های مورد استفاده رابط POS |
| `src/features/pos/bits.tsx` | اجزای کوچک و مشترک رابط POS |
| `src/features/pos/auth-screens.tsx` | صفحات ورود و احراز هویت |
| `src/features/pos/appearance-settings.tsx` | تنظیمات ظاهر |
| `src/features/pos/settings-screen.tsx` | تنظیمات عمومی فروشگاه و تنظیمات اصلی |
| `src/features/pos/sms-screen.tsx` | تنظیمات، رویدادها و کمپین پیامک |
| `src/features/pos/woocommerce-settings.tsx` | تنظیمات و اتصال WooCommerce |
| `src/features/pos/terminal-settings.tsx` | تنظیمات پایانه/کارتخوان |
| `src/features/pos/codes-screen.tsx` | کدها و تخفیف‌ها |
| `src/features/pos/customers-screen.tsx` | مشتریان |
| `src/features/pos/expenses-screen.tsx` | هزینه‌ها |
| `src/features/pos/reports-screen.tsx` | گزارش‌ها |
| `src/features/pos/suppliers-screen.tsx` | تأمین‌کنندگان |
| `src/features/pos/users-screen.tsx` | کاربران و نقش‌ها در رابط |
| `src/features/pos/receipt.tsx` | نمایش/چاپ رسید |
| `src/features/pos/receipt-qr.tsx` | QR رسید |

### مدل و زیرساخت Frontend
| فایل | مسئولیت |
|---|---|
| `src/lib/pos/model.ts` | نوع‌ها و مدل دامنه POS؛ تغییر مدل باید با API و ذخیره‌سازی هماهنگ شود |
| `src/lib/pos/store.ts` | store و سازگاری state؛ محل تعریف قواعد UI تجاری جدید نیست |
| `src/lib/pos/formatters.ts` | قالب‌بندی مقادیر |
| `src/lib/api/php-client.ts` | ارتباط با API PHP و تبدیل درخواست/پاسخ |
| `src/lib/appearance.tsx` | زیرساخت ظاهر و تم |
| `src/lib/iranian-date.ts` | تاریخ شمسی |
| `src/lib/xlsx-export.ts` | خروجی Excel |
| `src/lib/error-component.tsx` | نمایش خطا |
| `src/lib/multiplayer/` | قابلیت‌های همگام‌سازی/چندکاربره |
| `src/lib/vendor/` | کدهای vendor؛ فقط با دلیل روشن تغییر کند |

**قاعده مهم:** `app.tsx` در حال حاضر فایل هماهنگ‌کننده بزرگی است. قابلیت جدید را بدون ضرورت داخل آن انباشته نکنید. ابتدا مرزهای موجود را بررسی کنید؛ منطق مستقل را در فایل/ماژول دامنه خودش قرار دهید و فقط اتصال آن را در app نگه دارید. استخراج بخش‌های قدیمی از app باید تدریجی، قابل بازبینی و بدون تغییر رفتار باشد.

## 3) نقشه Backend

| مسیر | مسئولیت |
|---|---|
| `php-backend/public/api/index.php` | ورودی عمومی API، بررسی درخواست و dispatch |
| `php-backend/private/api-bootstrap.php` | bootstrap مشترک API، توابع زیرساختی و بارگذاری سرویس‌های دامنه |
| `php-backend/private/routes/auth-users.php` | احراز هویت، کاربران و مجوزها |
| `php-backend/private/routes/records-bootstrap.php` | دریافت/ذخیره داده‌ها و تنظیمات اصلی |
| `php-backend/private/routes/orders.php` | تجمیع/مسیر سفارش‌ها |
| `php-backend/private/routes/orders-create.php` | ثبت سفارش و orchestration اثرات تراکنشی آن |
| `php-backend/private/routes/orders-edit.php` | ویرایش سفارش و orchestration بازگردانی/اعمال اثرات |
| `php-backend/private/routes/orders-status.php` | تغییر وضعیت سفارش |
| `php-backend/private/routes/appearance.php` | تنظیمات ظاهری |
| `php-backend/private/routes/inventory.php` | تغییر دستی موجودی محصول و مواد اولیه با کنترل مجوز، تراکنش و audit |
| `php-backend/private/routes/inventory-backup.php` | خروجی/بازیابی پشتیبان و انتقال داده legacy |
| `php-backend/private/routes/reports.php` | گزارش مالی و انبار؛ endpoint خلاصه گزارش با داده سروری و فیلتر بازه |\n| `php-backend/private/routes/reports-sms.php` | تنظیمات، diagnostics، دریافت inbox و عملیات پیامکی؛ route گزارش از این فایل جدا شده است |
| `php-backend/private/routes/terminals.php` | پایانه‌های پرداخت |
| `php-backend/private/services/woocommerce-client.php` | رمزگشایی/رمزگذاری credential، درخواست HTTP به WooCommerce و خواندن/نوشتن mapping محصول |\n| `php-backend/private/routes/woocommerce.php` | endpointهای تنظیمات، catalog، اتصال محصول، حل تعارض و sync؛ orchestration و مجوز مدیر | اتصال و همگام‌سازی WooCommerce؛ در وضعیت فعلی config، HTTP client، catalog، mapping، conflict و sync هنوز در یک route module تجمیع شده‌اند و باید به adapter/serviceهای مستقل تفکیک شوند |
| `php-backend/private/birthday-sms.php` و `birthday-sms-inbox.php` | پردازش پیامک‌های مناسبتی/ورودی |
| `php-backend/private/config.example.php` | نمونه تنظیمات؛ فاقد اطلاعات محرمانه واقعی |

### سرویس‌های دامنه مستقل
| مسیر | مسئولیت |
|---|---|
| `php-backend/private/services/recipe-cost.php` | محاسبه بهای تمام‌شده، اعتبارسنجی/حل ارث‌بری یک‌سطحی رسپی و تجمیع مصرف مواد اولیه سفارش |
| `php-backend/private/services/product-stock-ledger.php` | اعمال تغییرات موجودی محصول در تراکنش سفارش |
| `php-backend/private/services/order-effects-ledger.php` | قفل، تجمیع، ثبت و برگشت اثرهای موجودی سفارش |
| `php-backend/private/services/ingredient-stock-ledger.php` | اعمال/بازگردانی مصرف مواد اولیه و policy کمبود در تراکنش سفارش |
| `php-backend/private/services/customer-loyalty-ledger.php` | بازگردانی اثر امتیاز/هزینه/مراجعه مشتری در ویرایش یا لغو سفارش |
| `php-backend/private/services/supplier-inventory-ledger.php` | ثبت ورود مواد اولیه از فاکتور و خرید تأمین‌کننده و محاسبه بهای میانگین |

### قواعد Backend
- route handler فقط مسئول حوزه خودش باشد؛ توابع عمومی مشترک در bootstrap یا ماژول زیرساختی مناسب نگهداری شوند.
- وضعیت فعلی سفارش: `orders.php` سه فایل create/edit/status را در scope مشترک dispatcher بارگذاری می‌کند. این جداسازی فایل‌ها هنوز service/domain مستقل نیست؛ استخراج سرویس‌های سفارش، موجودی، رسپی و دفتر اثرات باید مرحله‌ای و با حفظ قراردادها انجام شود.
- در بازبینی 2026-12-06، مسیر ویرایش سفارش برای بازگردانی اثر محصول قدیمی، اعمال مقدار جدید بر اساس `inventoryMode` و ثبت ledger محصول اصلاح شد (commit `635c188`). این اصلاح هنوز با تست اجرایی تأیید نشده است.
- سرویس محاسبه بهای تمام‌شده، resolver مشترک رسپی و تجمیع مصرف رسپی به `private/services/recipe-cost.php` منتقل شدند؛ create/edit از توابع مشترک استفاده می‌کنند و snapshot محصول مادر و مصرف افزودنی‌های انتخابی را در orchestration نگه می‌دارند.
- اعتبارسنجی، مجوز و محاسبات حساس در سرور انجام شود؛ به داده ارسالی مرورگر اعتماد نشود.
- سفارش، پرداخت، موجودی و دفتر اثرات باید در تراکنش و با invariantهای فعلی سازگار بمانند.
- خطاهای داخلی، SQL، مسیر فایل و secrets در پاسخ عمومی افشا نشوند.
- API موجود یک قرارداد است؛ تغییر آن باید هم‌زمان در PHP، `php-client.ts` و مستند قرارداد ثبت شود.
- در ممیزی 2026-12-06، sync ووکامرس برای `inventoryMode=sales_only` از push موجودی منع شد؛ sync اطلاعات کاتالوگ همچنان مجاز است. Commit: `7e4800d` و `438828e`.

## 4) دیتابیس و ارتقا

- `php-backend/schema.sql`: ساختار دیتابیس نصب تازه.
- `php-backend/migrations/002-*.sql` تا `011-*.sql`: مهاجرت‌های نسخه‌دار موجود.
- `php-backend/migrations/README-FA.md`: روش اجرای migrationها.

قواعد:
1. migration اعمال‌شده را ویرایش یا حذف نکنید؛ migration جدید با شماره بعدی بسازید.
2. migration باید برای دیتابیس دارای داده واقعی امن و تا حد امکان قابل اجرای مجدد/تشخیص وضعیت باشد.
3. تغییر schema نصب تازه و مسیر ارتقای نصب موجود را با هم هماهنگ کنید.
4. migration مخرب، حذف ستون/داده یا تبدیل غیرقابل بازگشت نیازمند برنامه انتقال، backup و تأیید مالک است.
5. مدل Frontend، payload API، schema و migration را یک مجموعه تغییر مرتبط در نظر بگیرید.

## 5) ساختار هدف برای توسعه آینده

این ساختار هدف تدریجی است، نه مجوز برای جابه‌جایی یک‌باره فایل‌ها:

```text
src/
  features/
    pos/
      orders/
      inventory/
      products/
      customers/
      reports/
      settings/
      sms/
      integrations/
  lib/
    api/
    domain/
    shared/
php-backend/
  public/api/
  private/
    routes/
    services/
    domain/
  migrations/
docs/
  v2/
```

- ابتدا ماژول‌های جدید را با مرزبندی درست ایجاد کنید.
- استخراج فایل‌های فعلی فقط وقتی انجام شود که یک تغییر واقعی به آن نیاز دارد یا بدهی فنی مانع توسعه شده است.
- در هر استخراج، مسیر importها، قراردادها، رفتار و rollback را حفظ کنید.
- از ایجاد پوشه‌های خالی یا معماری لایه‌ای نمایشی که استفاده واقعی ندارد خودداری کنید.

## 6) مرجع‌های لازم قبل از تغییر

1. `AGENTS.md` — قوانین اجباری عامل توسعه.
2. `docs/v2/AI-DEVELOPMENT-RULES-FA.md` — روال کامل کار، ثبت اطلاعات و تحویل.
3. همین فایل — مالکیت فایل‌ها و مرزبندی معماری.
4. `docs/v2/IMPLEMENTATION-STATUS-FA.md` — وضعیت واقعی قابلیت‌ها و کارهای باز.
5. `docs/v2/V2-PROJECT-HANDBOOK-FA.md` — تصمیم‌های محصول و فنی.
6. قرارداد مرتبط مثل `docs/v2/php-api-client-contract.md` و راهنمای migration.

در صورت تعارض، امنیت و قراردادهای عملیاتی اولویت دارند؛ تصمیم جدید محصول فقط با ثبت صریح در مستندات مرجع معتبر است.


## الحاقیه معماری — استخراج افزودنی‌های سفارش و مسیر دستی انبار (2026-12-06)
- `private/services/recipe-cost.php` اکنون علاوه بر محاسبه بهای تمام‌شده، resolver رسپی، aggregation رسپی پایه و aggregation افزودنی‌های انتخابی را ارائه می‌کند. مسیرهای create/edit نتیجه سرویس را به قیمت، برچسب سفارش و snapshot وصل می‌کنند.
- ثبت و reverse کردن ledger اثرات موجودی هنوز در routeهای سفارش قرار دارد و در این مرحله استخراج نشده است؛ این کار به بررسی یکپارچه ترتیب قفل‌های product/ingredient/customer و مرز transaction نیاز دارد.
- مسیر دستی تغییر موجودی مواد اولیه در `routes/inventory-backup.php` با نقش manager، CSRF، تراکنش، `SELECT ... FOR UPDATE`، کنترل مقدار و عدم منفی‌شدن موجودی و audit محافظت شده است. در همین فایل endpoint دستی محصول وجود ندارد؛ مسیر محصول باید جداگانه در API رکوردها و UI ردیابی شود.


### مالکیت موجودی محصول — 2026-12-06
- مالک تغییر دستی موجودی محصول: endpoint POST /products/{id}/stock در routes/inventory-backup.php؛ این مسیر manager-only، CSRF-protected و transaction/row-lock/audit based است.
- records-bootstrap.php مالک ذخیره مشخصات محصول است، نه تغییر موجودی؛ برای محصول موجود مقدار stock را از رکورد قفل‌شده حفظ می‌کند و برای محصول جدید مقدار صفر می‌نویسد.
- UI منو تغییر موجودی را به‌عنوان عملیات مستقل نمایش می‌دهد و از phpApi.adjustProductStock استفاده می‌کند. قرارداد مسیر در docs/v2/php-api-client-contract.md ثبت شده است.
- موجودی منفی می‌تواند از سیاست فروش/کمبود قبلی باقی بماند؛ افزایش دستی می‌تواند آن را به‌تدریج اصلاح کند، اما کاهش دستی اجازه ایجاد موجودی منفی جدید نمی‌دهد.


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


### تفکیک گزارش از SMS — 2026-12-06
- `GET /reports/summary` مالکیت مستقل در `private/routes/reports.php` دارد؛ `public/api/index.php` هر دو فایل `reports.php` و `reports-sms.php` را جداگانه load می‌کند.
- فایل `reports-sms.php` فقط مسیرهای SMS و helperهای رمزنگاری تنظیمات gateway را نگه می‌دارد. هیچ URL یا schema پاسخ گزارش تغییر نکرده است.


### مرزبندی WooCommerce — 2026-12-06
- `services/woocommerce-client.php` adapter/persistence helperهای مستقل از route را مالک است؛ `routes/woocommerce.php` مجوز و orchestration API را نگه می‌دارد.
- مسیرهای `/woocommerce/*` و schema پاسخ حفظ شده‌اند. چرخه mapping/sync هنوز کامل به service/domain مستقل منتقل نشده است و ریسک‌های رقابت mapping و بازنویسی payload محصول در ممیزی ماتریس ثبت شده‌اند.


### ایمن‌سازی نوشتن mapping و حل تعارض WooCommerce — 2026-12-06
- مسیر `POST /woocommerce/links` پس از دریافت remote و خارج از transaction، mapping را با `FOR UPDATE` می‌خواند و هم‌زمان ردیف محصول POS را قفل می‌کند؛ baseline از payload تازه ساخته می‌شود و ذخیره mapping و `woocommerceId` محصول در یک transaction انجام می‌شود.
- هنگام جایگزینی مقصد یک لینک، شناسه WooCommerce از محصول قبلی پاک می‌شود؛ مگر آنکه همان محصول هنوز لینک اصلی دیگری داشته باشد. لینک تکراری یک محصول POS به کلید WooCommerce متفاوت رد می‌شود.
- مسیر حل تعارض نیز پس از I/O شبکه، mapping و محصول را دوباره داخل transaction قفل و تازه‌خوانی می‌کند؛ فقط فیلد name یا price تغییر می‌کند و سایر فیلدها از جمله stock حفظ می‌شوند. اگر snapshot تعارض در فاصله درخواست تغییر کرده باشد، پاسخ 409 `conflict_changed` برمی‌گردد.
- درخواست‌های HTTP درون transaction اجرا نمی‌شوند. ریسک باقی‌مانده: در انتخاب `pos` برای حل تعارض، PUT remote پیش از قفل/اعتبارسنجی نهایی انجام می‌شود؛ در رقابت بسیار نزدیک ممکن است remote تغییر کند ولی ثبت محلی با 409 رد شود. این مسیر نیازمند تست اتصال واقعی و بررسی جبرانی مستقل است.
- Commitها: `d0bd263c83ee1eeb89ab981f4df051055ecbddb1` (link)، `c6f2de49757f0cf3b23a3f8396de8a67e111cc41` (conflict). سورس مجدداً fetch شد؛ هیچ تست، PHP lint، Build، typecheck یا CI اجرا نشده است.


### الزام رضایت پیامکی کمپین در سمت سرور — 2026-12-06
- مسیر `/sms/send` برای رویدادهای `campaign` و `birthday_prompt` اکنون `customerId` اجباری می‌گیرد و رکورد مشتری را از MySQL می‌خواند؛ فقط در صورت `smsConsent === true` و تطبیق شماره پرونده با شماره مقصد اجازه ارسال می‌دهد. خطای عدم رضایت با 403 و نبود شناسه مشتری با 422 برمی‌گردد.
- صفحه کمپین و ارسال درخواست تاریخ تولد، شناسه مشتری و نوع رویداد را به API می‌فرستند. ارسال دستی همچنان رویداد `manual` است و به این کنترل رضایت کمپین وابسته نیست. همه این ارسال‌ها از خط عادی اختصاصی استفاده می‌کنند.
- ثبت audit ارسال اکنون نوع رویداد و شناسه مشتری کمپین/درخواست تولد را هم ثبت می‌کند. کنترل سمت UI حفظ شده و کنترل مستقل سمت سرور اضافه شده است.
- Commitها: `94eb2eaacf4b84e3331c302d926438035cdc5dc2` (سرور)، `82fa8728f1c3a184ed3cfb55d980276c64858cc1` (ارسال UI)، `348c5d3cb1157b88beed30a31b5c78a6e4ddf634` (SMS screen)، `72b1096325aac062ff5829b3c1d7bbdfccf5cca0` (API type)، `73fb95aa444bfc582d7412ea54544debf6fc9f9e` (forward identity).
- مستندات بازرسی و handoff همگام شدند. سورس‌ها پس از ثبت fetch شدند؛ هیچ تست، lint، build، typecheck یا CI اجرا نشده است.
