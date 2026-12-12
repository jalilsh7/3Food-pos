using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Text;
using System.Threading;
using System.Linq.Expressions;
using System.Web.Script.Serialization;

internal static class Program {
    private static readonly JavaScriptSerializer Json = new JavaScriptSerializer();

    private static int Main(string[] args) {
        var output = Console.Out;
        Console.SetOut(TextWriter.Null);
        Report("BRIDGE_START", "پل SSP1126 آغاز شد؛ نسخه اسمبلی=" +
            (Assembly.GetExecutingAssembly().GetName().Version == null ? "(unknown)" : Assembly.GetExecutingAssembly().GetName().Version.ToString()) +
            "؛ مسیر SDK=" + AppDomain.CurrentDomain.BaseDirectory +
            "؛ گزارش مستقل در LocalAppData/PersiaCoder/TerminalAgent/logs/ssp1126-bridge.log ثبت می‌شود.");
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

                // Do not run ConnectionTest immediately before a purchase.
                // SSP1126 is a multi-step, one-transaction-per-connection protocol. A completed
                // probe closes its session; some terminal firmware needs a recovery gap before
                // accepting the next session. Running the probe here can consume that first
                // session and leave PcStarterPurchase waiting without displaying the amount.
                Report("CONNECTION_TEST_SKIPPED",
                    "آزمون جداگانه ConnectionTest از مسیر خرید حذف شد؛ فرمان خرید اولین تبادل پروتکل SSP1126 خواهد بود.");
                Report("POS_RECONNECT_GUARD_START", "مهلت بازیابی اتصال SSP1126: 600ms.");
                Thread.Sleep(600);
                Report("POS_RECONNECT_GUARD_END", "مهلت بازیابی پایان یافت؛ ارسال فرمان خرید آغاز می‌شود.");

                Report("PURCHASE_INVOKE_START", "فراخوانی PcStarterPurchase از قرارداد IPcPosFactory1؛ مبلغ ریالی=" + amountRial.ToString(CultureInfo.InvariantCulture) + ".");
                // PcPosFactory implements IPcPosFactory1. The ten-parameter method is
                // the only purchase method exposed by the actual factory contract.
                var purchase = contract.GetMethods().FirstOrDefault(m =>
                    m.Name == "PcStarterPurchase" && m.GetParameters().Length == 10);
                if (purchase == null)
                    throw new MissingMethodException("IPcPosFactory1.PcStarterPurchase(10 parameters) was not found.");

                var resultCapture = new SdkResultCapture();
                var resultEvent = contract.GetEvent("PosResultReceived");
                Delegate resultHandler = null;
                if (resultEvent != null && resultEvent.EventHandlerType != null) {
                    resultHandler = CreateResultHandler(resultEvent.EventHandlerType, resultCapture);
                    resultEvent.AddEventHandler(factory, resultHandler);
                    Report("RESULT_EVENT_SUBSCRIBED", "رویداد PosResultReceived متصل شد.");
                } else {
                    Report("RESULT_EVENT_UNAVAILABLE", "رویداد PosResultReceived در قرارداد SDK پیدا نشد.");
                }

                object result = null;
                var purchaseClock = Stopwatch.StartNew();
                try {
                    // Preserve the vendor defaults explicitly. PurchaseID remains empty:
                    // this is the documented PC-started purchase flow, not a DE63 request.
                    var purchaseArgs = new object[] {
                        amountRial.ToString(CultureInfo.InvariantCulture),
                        String.Empty, String.Empty, String.Empty,
                        String.Empty, String.Empty, String.Empty,
                        -1, String.Empty, -1L
                    };
                    Report("PURCHASE_ARGUMENTS", "۱۰ پارامتر IPcPosFactory1؛ mainAmount=" +
                        amountRial.ToString(CultureInfo.InvariantCulture) +
                        " ریال؛ PurchaseID خالی؛ ReserveFlag=-1؛ totalAmount=-1.");
                    AppendPurchaseReport("REQUEST", amountRial, null,
                        "درخواست خرید به SDK ارسال می‌شود؛ مبلغ ورودی پل بر حسب ریال است.");
                    result = purchase.Invoke(factory, purchaseArgs);
                    Report("PURCHASE_RETURNED", "فراخوانی SDK برگشت؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ خروجی=" +
                        (result == null ? "NULL" : result.GetType().FullName) + ".");

                    // Some SSP1126 builds return the final result directly; others deliver it
                    // through PosResultReceived / PosWaitForResult. Never treat a null return
                    // as a completed transaction.
                    if (result == null || String.IsNullOrWhiteSpace(ReadProperty(result, "ResponseCode"))) {
                        if (resultCapture.WaitOne(Math.Min(750, timeoutMs))) {
                            result = resultCapture.Result;
                            if (result != null) Report("PURCHASE_EVENT_RESULT", "نتیجه از رویداد PosResultReceived دریافت شد.");
                        }
                    }
                    if (result == null || String.IsNullOrWhiteSpace(ReadProperty(result, "ResponseCode"))) {
                        var waitForResult = contract.GetMethod("PosWaitForResult", Type.EmptyTypes);
                        if (waitForResult != null) {
                            Report("POS_WAIT_START", "PosWaitForResult برای دریافت پاسخ نهایی فراخوانی می‌شود.");
                            var waited = waitForResult.Invoke(factory, null);
                            if (waited != null) {
                                result = waited;
                                Report("POS_WAIT_RESULT", "PosWaitForResult نتیجه برگرداند.");
                            } else {
                                Report("POS_WAIT_NULL", "PosWaitForResult مقدار null برگرداند.");
                            }
                        }
                    }
                    if (result == null || String.IsNullOrWhiteSpace(ReadProperty(result, "ResponseCode"))) {
                        var remaining = Math.Max(0, timeoutMs - (int)Math.Min(Int32.MaxValue, purchaseClock.ElapsedMilliseconds));
                        if (remaining > 0 && resultCapture.WaitOne(remaining)) {
                            result = resultCapture.Result;
                            if (result != null) Report("PURCHASE_EVENT_RESULT", "نتیجه نهایی از رویداد SDK دریافت شد.");
                        }
                    }
                    if (result == null || String.IsNullOrWhiteSpace(ReadProperty(result, "ResponseCode"))) {
                        var isDataReceived = contract.GetMethod("IsDataRecieved", Type.EmptyTypes);
                        var getResult = contract.GetMethod("getResult", Type.EmptyTypes);
                        if (isDataReceived != null && getResult != null) {
                            var received = Convert.ToInt32(isDataReceived.Invoke(factory, null), CultureInfo.InvariantCulture);
                            Report("SDK_DATA_RECEIVED", "IsDataRecieved=" + received + ".");
                            if (received > 0) {
                                var polled = getResult.Invoke(factory, null);
                                if (polled != null) {
                                    result = polled;
                                    Report("SDK_GET_RESULT", "نتیجه از getResult دریافت شد.");
                                }
                            }
                        }
                    }
                } catch (TargetInvocationException tie) {
                    purchaseClock.Stop();
                    var inner = tie.InnerException ?? tie;
                    Report("PURCHASE_THROWN", "متد SDK exception داد؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ نوع=" +
                        inner.GetType().FullName + "؛ پیام=" + Safe(inner.Message));
                    throw;
                } catch (Exception invokeError) {
                    purchaseClock.Stop();
                    Report("PURCHASE_INVOKE_ERROR", "خطای اجرای SDK؛ مدت=" +
                        purchaseClock.ElapsedMilliseconds + "ms؛ نوع=" +
                        invokeError.GetType().FullName + "؛ پیام=" + Safe(invokeError.Message));
                    throw;
                } finally {
                    purchaseClock.Stop();
                    if (resultEvent != null && resultHandler != null) {
                        try { resultEvent.RemoveEventHandler(factory, resultHandler); }
                        catch (Exception detachError) { Report("RESULT_EVENT_DETACH_WARNING", Safe(detachError.Message)); }
                    }
                    resultCapture.Dispose();
                }

                if (result == null || String.IsNullOrWhiteSpace(ReadProperty(result, "ResponseCode"))) {
                    var returnContract = purchase.ReturnType;
                    var returnProperties = returnContract.GetProperties()
                        .Select(p => p.Name + ":" + p.PropertyType.FullName).ToArray();
                    Report("PURCHASE_RESULT_UNKNOWN", "پاسخ نهایی SDK دریافت نشد؛ خروجی اولیه=" +
                        (result == null ? "NULL" : result.GetType().FullName) +
                        "؛ قرارداد=" + returnContract.FullName +
                        "؛ propertyها=" + String.Join(";", returnProperties) + ".");
                    AppendPurchaseReport("NO_FINAL_RESULT", amountRial, result,
                        "پاسخ نهایی دارای ResponseCode از SDK دریافت نشد؛ وضعیت بانکی نامشخص است.");
                    Write(output, new Dictionary<string, object> {
                        { "status", "unknown" },
                        { "responseCode", "SSP1126_NO_FINAL_PURCHASE_RESULT" },
                        { "responseMessage", "فرمان خرید از مسیر IPcPosFactory1 ارسال شد، اما پاسخ نهایی SDK دریافت نشد؛ وضعیت بانکی نامشخص است و نباید خرید را تکرار کنید." },
                        { "diagnosticStage", "PURCHASE_RESULT_NOT_RECEIVED" },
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
                var rawPaidAmount = ReadProperty(result, "PaidAmount");
                var paidAmount = ParseAmount(rawPaidAmount);
                var code = NormalizeCode(responseCode);
                Report("PURCHASE_RESULT", "نوع نتیجه=" + result.GetType().FullName +
                    "؛ کد=" + (responseCode ?? "(null)") +
                    "؛ مبلغ درخواستی ریال=" + amountRial.ToString(CultureInfo.InvariantCulture) +
                    "؛ PaidAmount خام=" + SafeDiagnosticValue(rawPaidAmount) +
                    "؛ مبلغ تبدیل‌شده=" + (paidAmount.HasValue ? paidAmount.Value.ToString(CultureInfo.InvariantCulture) : "(null)") +
                    "؛ RRN=" + (!String.IsNullOrWhiteSpace(rrn) ? "موجود" : "خالی") +
                    "؛ Trace=" + (!String.IsNullOrWhiteSpace(trace) ? "موجود" : "خالی") + ".");
                Report("PURCHASE_RESULT_FIELDS", DescribeResultFields(result));
                AppendPurchaseReport("FINAL_RESULT", amountRial, result,
                    "نتیجه نهایی SDK دریافت شد؛ جزئیات فیلدهای مبلغ و شناسه‌ها در همین گزارش آمده است.");

                if (code == "00") {
                    if (!paidAmount.HasValue) {
                        Write(output, Unknown("SSP1126_APPROVAL_AMOUNT_UNAVAILABLE",
                            "کارت‌خوان کد موفق داده است، اما مقدار PaidAmount قابل‌خواندن یا تبدیل به عدد نیست؛ رسید و سوابق بانکی را بررسی کنید."));
                        return 0;
                    }
                    if (paidAmount.Value != amountRial) {
                        Write(output, Unknown("SSP1126_APPROVAL_AMOUNT_MISMATCH",
                            "کد پاسخ موفق است اما مبلغ ریالی اعلام‌شده توسط SDK با مبلغ درخواستی یکسان نیست؛ رسید و سوابق بانکی را بررسی کنید."));
                        return 0;
                    }
                    if (String.IsNullOrWhiteSpace(rrn) && String.IsNullOrWhiteSpace(trace)) {
                        Write(output, Unknown("SSP1126_APPROVAL_IDENTIFIERS_MISSING",
                            "کارت‌خوان کد موفق و مبلغ منطبق داده است، اما RRN و Trace از فیلدهای شناخته‌شده SDK خوانده نشدند؛ رسید را برای تطبیق نگه دارید."));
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


    private static Delegate CreateResultHandler(Type handlerType, SdkResultCapture capture) {
        var invoke = handlerType.GetMethod("Invoke");
        if (invoke == null) throw new InvalidOperationException("SDK result event delegate has no Invoke method.");
        var parameters = invoke.GetParameters()
            .Select(p => Expression.Parameter(p.ParameterType, p.Name)).ToArray();
        if (parameters.Length != 1)
            throw new InvalidOperationException("Unexpected SSP1126 PosResultReceived delegate signature.");
        var callback = typeof(SdkResultCapture).GetMethod("OnResult", BindingFlags.Public | BindingFlags.Instance);
        var body = Expression.Call(Expression.Constant(capture), callback,
            Expression.Convert(parameters[0], typeof(object)));
        return Expression.Lambda(handlerType, body, parameters).Compile();
    }

    private sealed class SdkResultCapture : IDisposable {
        private readonly ManualResetEvent _signal = new ManualResetEvent(false);
        private object _result;
        public object Result { get { return Interlocked.CompareExchange(ref _result, null, null); } }
        public void OnResult(object value) {
            if (value != null) Interlocked.Exchange(ref _result, value);
            _signal.Set();
        }
        public bool WaitOne(int milliseconds) { return _signal.WaitOne(milliseconds); }
        public void Dispose() { _signal.Dispose(); }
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
        var normalized = value.Trim()
            .Replace(",", "").Replace("٬", "").Replace('٫', '.')
            .Replace('۰','0').Replace('۱','1').Replace('۲','2').Replace('۳','3').Replace('۴','4')
            .Replace('۵','5').Replace('۶','6').Replace('۷','7').Replace('۸','8').Replace('۹','9')
            .Replace('٠','0').Replace('١','1').Replace('٢','2').Replace('٣','3').Replace('٤','4')
            .Replace('٥','5').Replace('٦','6').Replace('٧','7').Replace('٨','8').Replace('٩','9');
        decimal amount;
        if (Decimal.TryParse(normalized, NumberStyles.Number, CultureInfo.InvariantCulture, out amount) &&
            amount >= 0m && amount <= Int64.MaxValue && Decimal.Truncate(amount) == amount)
            return Decimal.ToInt64(amount);

        // Textual SDK values may include a currency suffix (for example, "100000 Rial").
        // Do not strip decimal separators: doing so can turn 100000.00 into 10000000.
        if (normalized.IndexOf('.') >= 0) return null;
        var digits = new string(normalized.Where(Char.IsDigit).ToArray());
        long parsed;
        return Int64.TryParse(digits, NumberStyles.None, CultureInfo.InvariantCulture, out parsed) ? (long?)parsed : null;
    }
    private static string DescribeResultFields(object result) {
        if (result == null) return "(نتیجه null)";
        var candidates = result.GetType().GetProperties(BindingFlags.Public | BindingFlags.Instance)
            .Concat(result.GetType().GetInterfaces().SelectMany(i => i.GetProperties()))
            .GroupBy(p => p.Name, StringComparer.OrdinalIgnoreCase)
            .Select(g => g.First())
            .Where(p => p.GetIndexParameters().Length == 0 &&
                System.Text.RegularExpressions.Regex.IsMatch(p.Name,
                    "(amount|rrn|trace|reference|retrieval|approval|auth|response.?code|stan|transaction.?id)",
                    System.Text.RegularExpressions.RegexOptions.IgnoreCase) &&
                !System.Text.RegularExpressions.Regex.IsMatch(p.Name,
                    "(pan|card|account|token|password|track.?2)",
                    System.Text.RegularExpressions.RegexOptions.IgnoreCase))
            .OrderBy(p => p.Name, StringComparer.Ordinal)
            .ToArray();
        if (candidates.Length == 0) return "فیلد مرتبط عمومی پیدا نشد؛ نوع=" + result.GetType().FullName + ".";
        return String.Join("؛ ", candidates.Select(p => {
            string value;
            try {
                var raw = p.GetValue(result, null);
                value = raw == null ? "(null)" : SafeDiagnosticValue(Convert.ToString(raw, CultureInfo.InvariantCulture));
            } catch (Exception ex) { value = "(getter-error:" + ex.GetBaseException().GetType().Name + ")"; }
            return p.Name + ":" + p.PropertyType.Name + "=" + value;
        }));
    }
    private static void AppendPurchaseReport(string stage, long requestedAmountRial, object result, string note) {
        try {
            var directory = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "PersiaCoder", "TerminalAgent", "logs");
            Directory.CreateDirectory(directory);
            var path = Path.Combine(directory, "ssp1126-purchase-report.txt");
            var lines = new List<string> {
                "============================================================",
                DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss.fff", CultureInfo.InvariantCulture) + " | " + stage,
                "RequestedAmountRial=" + requestedAmountRial.ToString(CultureInfo.InvariantCulture),
                "ResultType=" + (result == null ? "(null)" : result.GetType().FullName),
                "Note=" + Safe(note)
            };
            var fields = new[] {
                "ResponseCode", "ResponseDescriptionFromPos", "ResponseDescription",
                "PaidAmount", "ReqAmount", "OrginalAmount", "SettelAmount", "SubsidiseAmount",
                "RRN", "TraceNumber", "TerminalId", "TxnDate", "SerialId"
            };
            foreach (var name in fields) {
                var value = SafeReadProperty(result, name);
                lines.Add(name + "=" + (String.IsNullOrWhiteSpace(value) ? "(empty/null)" : SafeDiagnosticValue(value)));
            }
            if (result != null) lines.Add("MatchedResultProperties=" + DescribeResultFields(result));
            lines.Add("ReportPath=" + path);
            File.AppendAllLines(path, lines, new UTF8Encoding(false));
        } catch (Exception ex) {
            Report("PURCHASE_REPORT_WRITE_FAILED", ex.GetBaseException().GetType().Name + ": " + Safe(ex.GetBaseException().Message));
        }
    }

    private static string SafeReadProperty(object instance, string name) {
        try { return ReadProperty(instance, name); }
        catch (Exception ex) {
            return "(getter-error:" + ex.GetBaseException().GetType().Name + ")";
        }
    }

    private static string SafeDiagnosticValue(string value) {
        if (String.IsNullOrWhiteSpace(value)) return "(خالی)";
        var clean = Safe(value);
        return clean.Length <= 100 ? clean : clean.Substring(0, 100) + "...";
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
        var line = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss.fff", CultureInfo.InvariantCulture) +
            " | " + stage + " | " + Safe(message);
        Console.Error.WriteLine(line);
        Console.Error.Flush();
        try {
            var logDirectory = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "PersiaCoder", "TerminalAgent", "logs");
            Directory.CreateDirectory(logDirectory);
            var logPath = Path.Combine(logDirectory, "ssp1126-bridge.log");
            lock (LogSync) File.AppendAllText(logPath, line + Environment.NewLine, new UTF8Encoding(false));
        } catch { /* stderr remains available to the parent agent if file logging is unavailable. */ }
    }
    private static readonly object LogSync = new object();
    private static void Write(TextWriter output, object value) {
        output.WriteLine(Json.Serialize(value));
        output.Flush();
    }
}
