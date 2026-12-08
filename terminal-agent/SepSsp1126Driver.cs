using System.Globalization;
using System.Reflection;
using System.Runtime.Loader;

public sealed class SepSsp1126Driver : ITerminalDriver {
    private readonly string _driversDirectory;
    public string Code => "sep_ssp1126";

    public SepSsp1126Driver(string driversDirectory) => _driversDirectory = driversDirectory;

    public Task<TerminalResult> PayAsync(TerminalJob job, CancellationToken cancellationToken) =>
        Task.Run(() => Pay(job, cancellationToken), cancellationToken);

    private TerminalResult Pay(TerminalJob job, CancellationToken cancellationToken) {
        cancellationToken.ThrowIfCancellationRequested();
        var sdkPath = Path.Combine(_driversDirectory, "SSP1126.PcPos.dll");
        if (!File.Exists(sdkPath))
            return Unknown("SSP1126_SDK_MISSING", "فایل SSP1126.PcPos.dll در پوشه drivers پیدا نشد.");

        AssemblyLoadContext.Default.Resolving -= ResolveVendorDependency;
        AssemblyLoadContext.Default.Resolving += ResolveVendorDependency;
        object? factory = null;
        try {
            var sdk = AssemblyLoadContext.Default.LoadFromAssemblyPath(Path.GetFullPath(sdkPath));
            var factoryType = sdk.GetType("SSP1126.PcPos.BaseClasses.PcPosFactory", throwOnError: true)!;
            factory = Activator.CreateInstance(factoryType)
                ?? throw new InvalidOperationException("ساخت نمونه PcPosFactory ناموفق بود.");

            Invoke(factory, "SetLan", job.Host!);
            var channel = GetProperty(factory, "Channel");
            if (channel is not null) {
                var setHost = channel.GetType().GetMethods(BindingFlags.Instance | BindingFlags.Public)
                    .FirstOrDefault(m => m.Name == "setHost" && m.GetParameters().Length == 2);
                if (setHost is not null) setHost.Invoke(channel, new object?[] { job.Host, job.Port!.Value });
                else if (job.Port.Value != 1197)
                    return Unknown("SSP1126_PORT_UNSUPPORTED", "نسخه SDK امکان تنظیم پورت سفارشی را ارائه نکرد؛ پورت 1197 را تنظیم کنید.");
            } else if (job.Port != 1197) {
                return Unknown("SSP1126_PORT_UNSUPPORTED", "نسخه SDK امکان تنظیم پورت سفارشی را ارائه نکرد؛ پورت 1197 را تنظیم کنید.");
            }

            var init = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "Initialization" && m.GetParameters().Length == 3)
                ?? throw new MissingMethodException("متد Initialization در SDK پیدا نشد.");
            var initParameters = init.GetParameters();
            var initArgs = new object?[] {
                Enum.ToObject(initParameters[0].ParameterType.GetElementType() ?? initParameters[0].ParameterType, 0),
                90000,
                Enum.ToObject(initParameters[2].ParameterType.GetElementType() ?? initParameters[2].ParameterType, 0)
            };
            init.Invoke(factory, initArgs);

            cancellationToken.ThrowIfCancellationRequested();
            var purchase = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "PcStarterPurchase" && m.GetParameters().Length == 10)
                ?? throw new MissingMethodException("متد PcStarterPurchase با امضای مورد انتظار در SDK پیدا نشد.");
            var amount = job.Amount.ToString(CultureInfo.InvariantCulture);
            var purchaseArgs = new object?[] {
                amount, "", "", job.Id, "", null, null, 0, "", job.Amount
            };
            purchase.Invoke(factory, purchaseArgs);

            cancellationToken.ThrowIfCancellationRequested();
            var wait = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "PosWaitForResult" && m.GetParameters().Length == 0)
                ?? throw new MissingMethodException("متد PosWaitForResult در SDK پیدا نشد.");
            var result = wait.Invoke(factory, null);
            if (result is null)
                return Unknown("SSP1126_EMPTY_RESULT", "کارت‌خوان نتیجه‌ای برنگرداند؛ وضعیت پرداخت باید دستی بررسی شود.");

            var responseCode = ReadString(result, "ResponseCode");
            var description = ReadString(result, "ResponseDescription")
                ?? ReadString(result, "ResponseDescriptionFromPos");
            var paidAmountText = ReadString(result, "PaidAmount");
            var trace = ReadString(result, "TraceNumber");
            var rrn = ReadString(result, "RRN");
            var paidAmount = ParseAmount(paidAmountText);
            if (responseCode == "00") {
                if (paidAmount != job.Amount ||
                    (string.IsNullOrWhiteSpace(trace) && string.IsNullOrWhiteSpace(rrn)))
                    return Unknown("SSP1126_RESULT_INCOMPLETE", "پاسخ موفق دریافت شد اما مبلغ یا شناسه پیگیری با درخواست تطبیق ندارد.");
                return new TerminalResult {
                    Status = "approved", ConfirmedAmount = paidAmount,
                    TraceNumber = trace, RetrievalReferenceNumber = rrn,
                    ExternalTransactionId = ReadString(result, "SerialId"),
                    ResponseCode = responseCode, ResponseMessage = description ?? "پرداخت با موفقیت تأیید شد."
                };
            }
            if (responseCode == "98")
                return new TerminalResult { Status = "cancelled", ResponseCode = responseCode,
                    ResponseMessage = description ?? "عملیات توسط کاربر روی کارت‌خوان لغو شد." };
            if (!string.IsNullOrWhiteSpace(responseCode) && responseCode is not "15" and not "17")
                return new TerminalResult { Status = "declined", ResponseCode = responseCode,
                    ResponseMessage = description ?? "کارت‌خوان پرداخت را تأیید نکرد." };
            return Unknown("SSP1126_RESULT_UNKNOWN", description ?? "پاسخ نهایی و قابل اتکای پرداخت دریافت نشد.");
        } catch (TargetInvocationException ex) {
            var cause = ex.InnerException ?? ex;
            return Unknown("SSP1126_SDK_ERROR", SafeMessage(cause.Message));
        } catch (Exception ex) {
            return Unknown("SSP1126_SDK_ERROR", SafeMessage(ex.Message));
        } finally {
            if (factory is not null) {
                try { Invoke(factory, "Dispose"); } catch { }
            }
        }
    }

    private Assembly? ResolveVendorDependency(AssemblyLoadContext context, AssemblyName name) {
        var path = Path.Combine(_driversDirectory, name.Name + ".dll");
        return File.Exists(path) ? context.LoadFromAssemblyPath(Path.GetFullPath(path)) : null;
    }

    private static void Invoke(object target, string name, params object?[] args) {
        var method = target.GetType().GetMethods(BindingFlags.Instance | BindingFlags.Public)
            .FirstOrDefault(m => m.Name == name && m.GetParameters().Length == args.Length)
            ?? throw new MissingMethodException(target.GetType().FullName, name);
        method.Invoke(target, args);
    }

    private static object? GetProperty(object target, string name) =>
        target.GetType().GetProperty(name, BindingFlags.Instance | BindingFlags.Public)?.GetValue(target);

    private static string? ReadString(object target, string name) {
        var value = GetProperty(target, name);
        return value is null ? null : Convert.ToString(value, CultureInfo.InvariantCulture)?.Trim();
    }

    private static long? ParseAmount(string? value) {
        if (string.IsNullOrWhiteSpace(value)) return null;
        var digits = new string(value.Where(char.IsDigit).ToArray());
        return long.TryParse(digits, NumberStyles.None, CultureInfo.InvariantCulture, out var amount) ? amount : null;
    }

    private static TerminalResult Unknown(string code, string message) =>
        new() { Status = "unknown", ResponseCode = code, ResponseMessage = message };

    private static string SafeMessage(string value) =>
        string.Join(" ", value.Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
}
