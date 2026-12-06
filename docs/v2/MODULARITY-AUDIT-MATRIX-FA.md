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
| انبار و موجودی | مسیرهای inventory/backup و order routes | نیازمند اصلاح | بازبینی محدود: لغو سفارش اثر محصول را برمی‌گرداند؛ ویرایش سفارش برای product ledger اصلاح شده؛ restore پشتیبان effect_type محصول را می‌پذیرد. مسیر دستی مواد اولیه در `inventory-backup.php` با نقش manager، CSRF، تراکنش، `FOR UPDATE` و audit محافظت شده است؛ این فایل مسیر دستی محصول ندارد. مسیر دستی محصول، policyها، ledger service و ممیزی کامل انبار هنوز باز است |
| مشتریان و وفاداری | صفحه مشتریان، مدل و API رکوردها/سفارش | بررسی نشده | مالکیت داده حساس، مجوز و به‌روزرسانی تراکنشی بررسی شود |
| تخفیف‌ها و کدها | صفحه کدها، مدل و مسیرهای سفارش | بررسی نشده | اعتبارسنجی و رزرو/بازگشت مصرف کد بررسی شود |
| هزینه‌ها و تأمین‌کنندگان | صفحه‌های expenses/suppliers و API رکوردها | بررسی نشده | جداسازی سرویس و گزارش‌های وابسته بررسی شود |
| گزارش‌ها و خروجی‌ها | `src/features/pos/reports-screen.tsx`, `php-backend/private/routes/reports-sms.php` | بررسی نشده | تجمیع سرور، قرارداد گزارش و وابستگی به snapshot بررسی شود |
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
