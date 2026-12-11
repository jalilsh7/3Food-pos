using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Text;
using System.Web.Script.Serialization;

internal static class Program {
    private static readonly JavaScriptSerializer Json = new JavaScriptSerializer();

    private static int Main(string[] args) {
        var output = Console.Out;
        Console.SetOut(TextWriter.Null);
        try {
            if (args.Length == 1 && String.Equals(args[0], "inspect", StringComparison.OrdinalIgnoreCase)) {
                return InspectSdk(output);
            }
            if (args.Length != 1 || !String.Equals(args[0], "pay", StringComparison.OrdinalIgnoreCase)) {
                Write(output, Unknown("INVALID_COMMAND", "فرمان پل SDK معتبر نیست."));
                return 2;
            }
            Report("INPUT", "درخواست ورودی دریافت شد.");
            var input = Json.Deserialize<Dictionary<string, object>>(Console.In.ReadToEnd());
            var host = ReadString(input, "host");
            var amountRial = ReadInt64(input, "amountRial");
            var timeoutMs = ReadInt32(input, "timeoutMs", 120000);
            if (!IsPrivateIPv4(host) || amountRial < 1000 || timeoutMs < 1000 || timeoutMs > 180000) {
                Write(output, Unknown("INVALID_INPUT", "IP خصوصی، مبلغ ریالی یا مهلت اجرای SDK معتبر نیست."));
                return 2;
            }

            Report("VALIDATION", "IP و مبلغ بررسی شدند.");
            var sdkPath = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "SSP1126.PcPos.dll");
            if (!File.Exists(sdkPath) || !File.Exists(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "Sep.Logger.dll"))) {
                Write(output, Unknown("SDK_DEPENDENCY_MISSING", "فایل‌های رسمی SDK در پوشه drivers پیدا نشدند."));
                return 3;
            }
            AppDomain.CurrentDomain.AssemblyResolve += ResolveDependency;
            Report("SDK_LOAD_START", "بارگذاری SDK آغاز شد.");
            var assembly = Assembly.LoadFrom(sdkPath);
            Report("SDK_LOAD_OK", "SDK بارگذاری شد؛ نسخه " + assembly.GetName().Version + ".");
            var factoryType = assembly.GetType("SSP1126.PcPos.BaseClasses.PcPosFactory", true);
            Report("FACTORY_START", "ساخت PcPosFactory آغاز شد.");
            var factory = Activator.CreateInstance(factoryType);
            Report("FACTORY_OK", "PcPosFactory ساخته شد.");
            if (factory == null) throw new InvalidOperationException("PcPosFactory could not be created.");
            var contract = factoryType.GetInterfaces().FirstOrDefault(i => i.Name == "IPcPosFactory1");
            if (contract == null) throw new TypeLoadException("PcPosFactory does not implement IPcPosFactory1.");

            try {
                // Invoke through the vendor contract. Explicit interface implementations are not
                // necessarily visible as public methods on the concrete factory type.
                Report("SETLAN_START", "SetLan آغاز شد.");
                var setLan = contract.GetMethod("SetLan", new[] { typeof(string) });
                if (setLan == null || !(bool)setLan.Invoke(factory, new object[] { host }))
                    throw new InvalidOperationException("IPcPosFactory1.SetLan rejected the terminal IP.");

                Report("SETLAN_OK", "SetLan موفق بود.");
                var languageType = assembly.GetType("SSP1126.PcPos.Infrastructure.ResponseLanguage", true);
                var asyncType = assembly.GetType("SSP1126.PcPos.Infrastructure.AsyncType", true);
                var language = Enum.Parse(languageType, "Persian", true);
                var sync = Enum.Parse(asyncType, "Sync", true);

                var initialize = contract.GetMethod("Initialization", new[] { languageType, typeof(int), asyncType });
                if (initialize == null) throw new MissingMethodException("IPcPosFactory1.Initialization(language, timeout, asyncType) was not found.");
                Report("INITIALIZATION_START", "Initialization آغاز شد؛ timeout=" + timeoutMs + "ms.");
                initialize.Invoke(factory, new object[] { language, timeoutMs, sync });
                Report("INITIALIZATION_OK", "Initialization بدون exception پایان یافت.");

                var connectionTest = contract.GetMethod("ConnectionTest", Type.EmptyTypes);
                if (connectionTest == null) throw new MissingMethodException("IPcPosFactory1.ConnectionTest() was not found.");
                Report("CONNECTION_TEST_START", "ConnectionTest آغاز شد.");
                var connectionResult = connectionTest.Invoke(factory, null);
                Report("CONNECTION_TEST_RETURNED", "ConnectionTest پاسخ برگرداند.");
                var connectionCode = ReadProperty(connectionResult, "ResponseCode");
                var connectionMessage = FirstNonEmpty(ReadProperty(connectionResult, "ResponseDescriptionFromPos"),
                                                       ReadProperty(connectionResult, "ResponseDescription"));
                Report("CONNECTION_TEST_RESULT", "کد اتصال=" + (connectionCode ?? "(null)") + "؛ پیام=" + (connectionMessage ?? "(خالی)"));
                if (NormalizeCode(connectionCode) != "00") {
                    Write(output, Unknown(connectionCode ?? "SSP1126_CONNECTION_NOT_CONFIRMED",
                        connectionMessage ?? "SDK نتوانست اتصال کارت‌خوان را تأیید کند؛ فرمان خرید ارسال نشد."));
                    return 0;
                }

                Report("PURCHASE_INVOKE_START", "فراخوانی PcStarterPurchase؛ مبلغ ریالی=" + amountRial.ToString(CultureInfo.InvariantCulture) + ".");
                // PC-started purchase: cashier knows the amount before card presentation.
                // PurchaseID is deliberately empty: ordinary purchase, not identified purchase (DE63).
                // TLB: mainAmount, amounts, additionalData, referenceData, ValidTerminalID,
                // PurchaseID, ReserveData, ReserveFlag, Amount_Iban, totalAmount.
                var purchase = contract.GetMethods()
                    .FirstOrDefault(m => m.Name == "PcStarterPurchase" && m.GetParameters().Length == 10);
                if (purchase == null) throw new MissingMethodException("IPcPosFactory1.PcStarterPurchase with the supplied TLB signature was not found.");
                var parameters = purchase.GetParameters();
                if (parameters[0].ParameterType != typeof(string) || parameters[1].ParameterType != typeof(string) ||
                    parameters[2].ParameterType != typeof(string) || parameters[3].ParameterType != typeof(string) ||
                    parameters[9].ParameterType != typeof(long))
                    throw new InvalidOperationException("PcStarterPurchase parameter types do not match the supplied TLB.");

                Report("PURCHASE_METHOD", "متد انتخاب‌شده=" + DescribeMethod(purchase) +
                    "؛ نوع بازگشتی تعریف‌شده=" + purchase.ReturnType.FullName + ".");
                Report("PURCHASE_ARGUMENTS", "۱۰ پارامتر مطابق امضای DLL؛ mainAmount=" +
                    amountRial.ToString(CultureInfo.InvariantCulture) +
                    "؛ amounts/additionalData/referenceData/ValidTerminalID/PurchaseID/ReserveData/Amount_Iban خالی؛ ReserveFlag=-1؛ totalAmount=-1.");

                object result = null;
                var purchaseClock = Stopwatch.StartNew();
                try {
                    result = purchase.Invoke(factory, new object[] {
                        amountRial.ToString(CultureInfo.InvariantCulture),
                        null, null, null, null, null, null, -1, null, -1L
                    });
                    purchaseClock.Stop();
                    Report("PURCHASE_RETURNED", "فراخوانی متد برگشت؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ خروجی=" +
                        (result == null ? "NULL" : result.GetType().AssemblyQualifiedName) + ".");
                } catch (TargetInvocationException tie) {
                    purchaseClock.Stop();
                    var inner = tie.InnerException ?? tie;
                    Report("PURCHASE_THROWN", "متد SDK exception داد؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ نوع=" +
                        inner.GetType().FullName + "؛ پیام=" + Safe(inner.Message));
                    throw;
                } catch (Exception invokeError) {
                    purchaseClock.Stop();
                    Report("PURCHASE_INVOKE_ERROR", "خطای Reflection؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ نوع=" +
                        invokeError.GetType().FullName + "؛ پیام=" + Safe(invokeError.Message));
                    throw;
                }

                if (result == null) {
                    var returnContract = purchase.ReturnType;
                    var returnProperties = returnContract.GetProperties()
                        .Select(p => p.Name + ":" + p.PropertyType.FullName).ToArray();
                    Report("PURCHASE_NULL_DIAG", "SDK مقدار null برگرداند؛ نوع قراردادی=" +
                        returnContract.FullName + "؛ propertyهای قرارداد=" +
                        String.Join(";", returnProperties) + ".");
                    Write(output, new Dictionary<string, object> {
                        { "status", "unknown" },
                        { "responseCode", "SSP1126_EMPTY_PURCHASE_RESULT" },
                        { "responseMessage", "متد PcStarterPurchase بدون exception برگشت اما خروجی آن null بود؛ هیچ تأیید پرداختی دریافت نشد." },
                        { "diagnosticStage", "PURCHASE_RETURNED_NULL" },
                        { "method", DescribeMethod(purchase) },
                        { "elapsedMs", purchaseClock.ElapsedMilliseconds },
                        { "sdkVersion", assembly.GetName().Version.ToString() }
                    });
                    return 0;
                }
                var responseCode = ReadProperty(result, "ResponseCode");
                var message = FirstNonEmpty(ReadProperty(result, "ResponseDescriptionFromPos"),
                                             ReadProperty(result, "ResponseDescription"));
                var rrn = ReadProperty(result, "RRN");
                var trace = ReadProperty(result, "TraceNumber");
                var paidAmount = ParseAmount(ReadProperty(result, "PaidAmount"));
                var code = NormalizeCode(responseCode);
                Report("PURCHASE_RESULT", "کد=" + (responseCode ?? "(null)") + "؛ مبلغ=" + (paidAmount.HasValue ? paidAmount.Value.ToString(CultureInfo.InvariantCulture) : "(null)") + "؛ RRN=" + (!String.IsNullOrWhiteSpace(rrn) ? "موجود" : "خالی") + "؛ Trace=" + (!String.IsNullOrWhiteSpace(trace) ? "موجود" : "خالی"));

                if (code == "00") {
                    if (paidAmount != amountRial || (String.IsNullOrWhiteSpace(rrn) && String.IsNullOrWhiteSpace(trace))) {
                        Write(output, Unknown("SSP1126_APPROVAL_AMOUNT_MISMATCH",
                            "کد پاسخ موفق است اما مبلغ پرداخت‌شده یا شناسه پیگیری با فاکتور تطبیق ندارد."));
                        return 0;
                    }
                    Write(output, new Dictionary<string, object> {
                        { "status", "approved" }, { "confirmedAmountRial", paidAmount },
                        { "responseCode", code }, { "responseMessage", message ?? "Successful Transaction" },
                        { "rrn", rrn }, { "traceNumber", trace }
                    });
                    return 0;
                }
                if (String.IsNullOrWhiteSpace(code)) {
                    Write(output, Unknown("SSP1126_NO_FINAL_RESPONSE_CODE", message ?? "کد پاسخ نهایی از کارت‌خوان دریافت نشد."));
                    return 0;
                }
                var status = code == "98" ? "cancelled" : "declined";
                Write(output, new Dictionary<string, object> {
                    { "status", status }, { "responseCode", code },
                    { "responseMessage", message ?? (status == "cancelled" ? "Operation cancelled by user" : "Transaction declined") },
                    { "rrn", rrn }, { "traceNumber", trace }
                });
                return 0;
            } finally {
                var disposable = factory as IDisposable;
                if (disposable != null) disposable.Dispose();
            }
        } catch (Exception ex) {
            Report("EXCEPTION", ex.GetBaseException().GetType().FullName + ": " + Safe(ex.GetBaseException().Message));
            Write(output, Unknown("SSP1126_SDK_EXCEPTION", Safe(ex.GetBaseException().Message)));
            return 0;
        }
    }

    private static int InspectSdk(TextWriter output) {
        try {
            var baseDir = AppDomain.CurrentDomain.BaseDirectory;
            var sdkPath = Path.Combine(baseDir, "SSP1126.PcPos.dll");
            var loggerPath = Path.Combine(baseDir, "Sep.Logger.dll");
            var tlbPath = Path.Combine(baseDir, "SSP1126.PcPos.tlb");
            var missing = new[] { sdkPath, loggerPath, tlbPath }.Where(p => !File.Exists(p)).ToArray();
            if (missing.Length > 0) {
                Write(output, new Dictionary<string, object> {
                    { "status", "failed" }, { "code", "SDK_FILES_MISSING" },
                    { "baseDirectory", baseDir }, { "missingFiles", missing.Select(Path.GetFileName).ToArray() },
                    { "message", "یک یا چند فایل رسمی SDK در پوشه drivers پیدا نشد." }
                });
                return 3;
            }

            AppDomain.CurrentDomain.AssemblyResolve += ResolveDependency;
            var assembly = Assembly.LoadFrom(sdkPath);
            var factoryType = assembly.GetType("SSP1126.PcPos.BaseClasses.PcPosFactory", false);
            if (factoryType == null) {
                Write(output, new Dictionary<string, object> {
                    { "status", "failed" }, { "code", "FACTORY_TYPE_MISSING" },
                    { "sdkVersion", assembly.GetName().Version.ToString() },
                    { "message", "نوع PcPosFactory در DLL رسمی پیدا نشد." }
                });
                return 4;
            }

            var interfaces = factoryType.GetInterfaces();
            var contract = interfaces.FirstOrDefault(i => i.Name == "IPcPosFactory1");
            var connection = contract == null ? null : contract.GetMethod("ConnectionTest", Type.EmptyTypes);
            var purchase = contract == null ? null : contract.GetMethods()
                .FirstOrDefault(m => m.Name == "PcStarterPurchase" && m.GetParameters().Length == 10);

            var allContractMethods = interfaces.SelectMany(i => i.GetMethods())
                .GroupBy(DescribeMethod).Select(g => g.Key).OrderBy(s => s).ToArray();
            var factoryMethods = factoryType.GetMethods(BindingFlags.Public | BindingFlags.Instance | BindingFlags.DeclaredOnly)
                .Select(DescribeMethod).OrderBy(s => s).ToArray();
            var factoryProperties = DescribeProperties(factoryType);
            var factoryEvents = DescribeEvents(factoryType);

            var resultType = purchase == null ? null : purchase.ReturnType;
            var resultInterfaces = resultType == null ? new Type[0] : resultType.GetInterfaces();
            var resultProperties = resultType == null ? new string[0] : DescribeProperties(resultType);
            var resultMethods = resultType == null ? new string[0] :
                resultType.GetMethods(BindingFlags.Public | BindingFlags.Instance | BindingFlags.DeclaredOnly)
                    .Select(DescribeMethod).OrderBy(s => s).ToArray();
            var resultEvents = resultType == null ? new string[0] : DescribeEvents(resultType);

            // Include SDK-defined event/delegate contracts that may carry an asynchronous response.
            var sdkTypes = assembly.GetTypes();
            var eventContracts = sdkTypes
                .Where(t => t.Name.IndexOf("event", StringComparison.OrdinalIgnoreCase) >= 0 ||
                            t.Name.IndexOf("response", StringComparison.OrdinalIgnoreCase) >= 0 ||
                            t.Name.IndexOf("result", StringComparison.OrdinalIgnoreCase) >= 0 ||
                            typeof(Delegate).IsAssignableFrom(t))
                .Select(t => t.FullName + " | " + (typeof(Delegate).IsAssignableFrom(t)
                    ? "delegate " + DescribeDelegate(t)
                    : "properties=[" + String.Join("; ", DescribeProperties(t)) + "]"))
                .OrderBy(s => s).ToArray();

            var enumTypes = sdkTypes.Where(t => t.IsEnum)
                .Select(t => t.FullName + " = " + String.Join(", ", Enum.GetNames(t)))
                .OrderBy(s => s).ToArray();

            Write(output, new Dictionary<string, object> {
                { "status", contract != null && connection != null && purchase != null ? "ok" : "failed" },
                { "sdkVersion", assembly.GetName().Version.ToString() },
                { "factoryType", factoryType.FullName },
                { "implementedInterfaces", interfaces.Select(i => i.FullName).ToArray() },
                { "contractFound", contract != null },
                { "contractMethods", contract == null ? new string[0] : contract.GetMethods()
                    .Select(DescribeMethod).OrderBy(s => s).ToArray() },
                { "allInterfaceMethods", allContractMethods },
                { "factoryMethods", factoryMethods },
                { "factoryProperties", factoryProperties },
                { "factoryEvents", factoryEvents },
                { "connectionTestFound", connection != null },
                { "connectionTestReturnType", connection == null ? null : connection.ReturnType.FullName },
                { "pcStarterPurchaseFound", purchase != null },
                { "pcStarterPurchaseParameters", purchase == null ? 0 : purchase.GetParameters().Length },
                { "pcStarterPurchaseSignature", purchase == null ? null : DescribeMethod(purchase) },
                { "purchaseParameterMetadata", purchase == null ? new string[0] : DescribeParameters(purchase) },
                { "purchaseReturnType", resultType == null ? null : resultType.FullName },
                { "purchaseReturnInterfaces", resultInterfaces.Select(i => i.FullName).ToArray() },
                { "purchaseResultProperties", resultProperties },
                { "purchaseResultMethods", resultMethods },
                { "purchaseResultEvents", resultEvents },
                { "sdkResponseAndDelegateContracts", eventContracts },
                { "sdkEnums", enumTypes },
                { "sdkDirectory", baseDir },
                { "message", "ساختار DLL، قراردادهای نتیجه و رویدادها بررسی شدند؛ هیچ اتصال یا تراکنش مالی اجرا نشد." }
            });
            return contract != null && connection != null && purchase != null ? 0 : 5;
        } catch (Exception ex) {
            Write(output, new Dictionary<string, object> {
                { "status", "failed" }, { "code", "SDK_INSPECTION_EXCEPTION" },
                { "message", Safe(ex.GetBaseException().Message) }
            });
            return 6;
        }
    }

    private static string[] DescribeParameters(MethodInfo method) {
        return method.GetParameters().Select(p => {
            var defaultValue = "(none)";
            if (p.HasDefaultValue) {
                var value = p.DefaultValue;
                defaultValue = value == null ? "null" :
                    value == Missing.Value ? "(Missing)" :
                    value == DBNull.Value ? "(DBNull)" :
                    Convert.ToString(value, CultureInfo.InvariantCulture);
            }
            return p.Position + ":" + p.Name + " | " + p.ParameterType.FullName +
                " | optional=" + p.IsOptional + " | hasDefault=" + p.HasDefaultValue +
                " | default=" + defaultValue;
        }).ToArray();
    }
    private static string[] DescribeProperties(Type type) {
        return type.GetProperties(BindingFlags.Public | BindingFlags.Instance | BindingFlags.Static)
            .Select(p => p.Name + " : " + p.PropertyType.FullName +
                " [get=" + (p.GetGetMethod(true) != null) + ", set=" + (p.GetSetMethod(true) != null) + "]")
            .OrderBy(s => s).ToArray();
    }
    private static string[] DescribeEvents(Type type) {
        return type.GetEvents(BindingFlags.Public | BindingFlags.Instance | BindingFlags.Static)
            .Select(e => e.Name + " : " + (e.EventHandlerType == null ? "(unknown)" : e.EventHandlerType.FullName))
            .OrderBy(s => s).ToArray();
    }
    private static string DescribeDelegate(Type type) {
        var invoke = type.GetMethod("Invoke");
        return invoke == null ? type.FullName : DescribeMethod(invoke);
    }
    private static string DescribeMethod(MethodInfo method) {
        return method.DeclaringType.FullName + "." + method.Name + "(" +
            String.Join(", ", method.GetParameters().Select(p =>
                p.ParameterType.FullName + " " + p.Name)) + ") -> " + method.ReturnType.FullName;
    }
    private static Assembly ResolveDependency(object sender, ResolveEventArgs args) {
        var file = new AssemblyName(args.Name).Name + ".dll";
        var path = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, file);
        return File.Exists(path) ? Assembly.LoadFrom(path) : null;
    }
    private static string ReadString(Dictionary<string, object> input, string key) {
        object value;
        return input != null && input.TryGetValue(key, out value) ? Convert.ToString(value, CultureInfo.InvariantCulture) : null;
    }
    private static long ReadInt64(Dictionary<string, object> input, string key) {
        object value;
        return input != null && input.TryGetValue(key, out value) ? Convert.ToInt64(value, CultureInfo.InvariantCulture) : 0L;
    }
    private static int ReadInt32(Dictionary<string, object> input, string key, int fallback) {
        object value;
        return input != null && input.TryGetValue(key, out value) ? Convert.ToInt32(value, CultureInfo.InvariantCulture) : fallback;
    }
    private static string ReadProperty(object instance, string name) {
        if (instance == null) return null;
        var property = instance.GetType().GetProperty(name, BindingFlags.Public | BindingFlags.Instance);
        if (property == null) {
            var contract = instance.GetType().GetInterfaces().SelectMany(i => i.GetProperties())
                .FirstOrDefault(p => p.Name == name);
            if (contract != null) property = instance.GetType().GetProperty(contract.Name);
        }
        var value = property == null ? null : property.GetValue(instance, null);
        return value == null ? null : Convert.ToString(value, CultureInfo.InvariantCulture);
    }
    private static string FirstNonEmpty(params string[] values) =>
        values.FirstOrDefault(v => !String.IsNullOrWhiteSpace(v));
    private static string NormalizeCode(string value) {
        if (String.IsNullOrWhiteSpace(value)) return null;
        var code = new string(value.Where(Char.IsDigit).ToArray());
        return code.Length == 1 ? "0" + code : code;
    }
    private static long? ParseAmount(string value) {
        if (String.IsNullOrWhiteSpace(value)) return null;
        var normalized = value.Trim().Replace(",", "").Replace("٬", "").Replace("٫", "")
            .Replace('۰','0').Replace('۱','1').Replace('۲','2').Replace('۳','3').Replace('۴','4')
            .Replace('۵','5').Replace('۶','6').Replace('۷','7').Replace('۸','8').Replace('۹','9')
            .Replace('٠','0').Replace('١','1').Replace('٢','2').Replace('٣','3').Replace('٤','4')
            .Replace('٥','5').Replace('٦','6').Replace('٧','7').Replace('٨','8').Replace('٩','9');
        var digits = new string(normalized.Where(Char.IsDigit).ToArray());
        long parsed;
        return Int64.TryParse(digits, NumberStyles.None, CultureInfo.InvariantCulture, out parsed) ? (long?)parsed : null;
    }
    private static bool IsPrivateIPv4(string host) {
        System.Net.IPAddress address;
        if (!System.Net.IPAddress.TryParse(host, out address) ||
            address.AddressFamily != System.Net.Sockets.AddressFamily.InterNetwork) return false;
        var b = address.GetAddressBytes();
        return b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) ||
               (b[0] == 192 && b[1] == 168) || (b[0] == 169 && b[1] == 254);
    }
    private static Dictionary<string, object> Unknown(string code, string message) =>
        new Dictionary<string, object> { { "status", "unknown" }, { "responseCode", code }, { "responseMessage", message } };
    private static string Safe(string value) =>
        String.Join(" ", (value ?? "").Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
    private static void Report(string stage, string message) {
        Console.Error.WriteLine(DateTime.Now.ToString("HH:mm:ss.fff", CultureInfo.InvariantCulture) + " | " + stage + " | " + Safe(message));
        Console.Error.Flush();
    }
    private static void Write(TextWriter output, object value) {
        output.WriteLine(Json.Serialize(value));
        output.Flush();
    }
}
