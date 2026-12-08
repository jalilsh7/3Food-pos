using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Web.Script.Serialization;

internal static class Program {
    private static string driversDirectory = AppDomain.CurrentDomain.BaseDirectory;

    private static int Main() {
        var serializer = new JavaScriptSerializer { MaxJsonLength = 4096 };
        object response;
        object factory = null;
        try {
            var line = Console.ReadLine();
            if (String.IsNullOrWhiteSpace(line)) throw new InvalidOperationException("درخواست خالی است.");
            var request = serializer.Deserialize<Dictionary<string, object>>(line);
            var host = Convert.ToString(request["host"], CultureInfo.InvariantCulture);
            var port = Convert.ToInt32(request["port"], CultureInfo.InvariantCulture);
            var amount = Convert.ToInt64(request["amount"], CultureInfo.InvariantCulture);
            var reference = Convert.ToString(request["reference"], CultureInfo.InvariantCulture);
            var sdkPath = Path.Combine(driversDirectory, "SSP1126.PcPos.dll");
            if (!File.Exists(sdkPath)) throw new FileNotFoundException("فایل SSP1126.PcPos.dll پیدا نشد.");

            AppDomain.CurrentDomain.AssemblyResolve += ResolveDependency;
            var sdk = Assembly.LoadFrom(sdkPath);
            var factoryType = sdk.GetType("SSP1126.PcPos.BaseClasses.PcPosFactory", true);
            factory = Activator.CreateInstance(factoryType);
            Invoke(factory, "SetLan", host);

            var channel = GetProperty(factory, "Channel");
            if (channel != null) {
                var setHost = channel.GetType().GetMethods(BindingFlags.Instance | BindingFlags.Public)
                    .FirstOrDefault(m => m.Name == "setHost" && m.GetParameters().Length == 2);
                if (setHost != null) setHost.Invoke(channel, new object[] { host, port });
                else if (port != 1197) throw new InvalidOperationException("این SDK پورت سفارشی را پشتیبانی نمی‌کند؛ پورت 1197 را تنظیم کنید.");
            } else if (port != 1197) {
                throw new InvalidOperationException("این SDK پورت سفارشی را پشتیبانی نمی‌کند؛ پورت 1197 را تنظیم کنید.");
            }

            var init = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "Initialization" && m.GetParameters().Length == 3);
            if (init == null) throw new MissingMethodException("متد Initialization در SDK پیدا نشد.");
            var initParameters = init.GetParameters();
            var initArgs = new object[] {
                Enum.ToObject(initParameters[0].ParameterType.GetElementType() ?? initParameters[0].ParameterType, 0),
                90000,
                Enum.ToObject(initParameters[2].ParameterType.GetElementType() ?? initParameters[2].ParameterType, 0)
            };
            init.Invoke(factory, initArgs);

            var purchase = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "PcStarterPurchase" && m.GetParameters().Length == 10);
            if (purchase == null) throw new MissingMethodException("امضای مورد انتظار PcStarterPurchase در SDK پیدا نشد.");
            purchase.Invoke(factory, new object[] { amount.ToString(CultureInfo.InvariantCulture), "", "", reference, "", null, null, 0, "", amount });

            var wait = factoryType.GetMethods(BindingFlags.Instance | BindingFlags.Public)
                .FirstOrDefault(m => m.Name == "PosWaitForResult" && m.GetParameters().Length == 0);
            if (wait == null) throw new MissingMethodException("متد PosWaitForResult در SDK پیدا نشد.");
            var result = wait.Invoke(factory, null);
            if (result == null) throw new InvalidOperationException("کارت‌خوان نتیجه‌ای برنگرداند.");

            var code = ReadString(result, "ResponseCode");
            var description = ReadString(result, "ResponseDescription") ?? ReadString(result, "ResponseDescriptionFromPos");
            var paid = ParseAmount(ReadString(result, "PaidAmount"));
            var trace = ReadString(result, "TraceNumber");
            var rrn = ReadString(result, "RRN");
            var status = "unknown";
            if (code == "00" && paid == amount && (!String.IsNullOrWhiteSpace(trace) || !String.IsNullOrWhiteSpace(rrn))) status = "approved";
            else if (code == "98") status = "cancelled";
            else if (!String.IsNullOrWhiteSpace(code) && code != "15" && code != "17" && code != "00") status = "declined";

            response = new Dictionary<string, object> {
                { "Status", status },
                { "ConfirmedAmount", status == "approved" ? (object)paid : null },
                { "ExternalTransactionId", ReadString(result, "SerialId") },
                { "TraceNumber", trace },
                { "RetrievalReferenceNumber", rrn },
                { "ResponseCode", code },
                { "ResponseMessage", description ?? (status == "approved" ? "پرداخت با موفقیت تأیید شد." : "پاسخ قطعی پرداخت دریافت نشد.") }
            };
        } catch (Exception ex) {
            var message = ex is TargetInvocationException && ex.InnerException != null ? ex.InnerException.Message : ex.Message;
            response = new Dictionary<string, object> {
                { "Status", "unknown" }, { "ResponseCode", "SSP1126_BRIDGE_ERROR" },
                { "ResponseMessage", Safe(message) }
            };
        } finally {
            if (factory != null) {
                try { Invoke(factory, "Dispose"); } catch { }
            }
        }
        Console.Out.WriteLine(serializer.Serialize(response));
        return 0;
    }

    private static Assembly ResolveDependency(object sender, ResolveEventArgs args) {
        var name = new AssemblyName(args.Name).Name + ".dll";
        var path = Path.Combine(driversDirectory, name);
        return File.Exists(path) ? Assembly.LoadFrom(path) : null;
    }

    private static void Invoke(object target, string name, params object[] args) {
        var method = target.GetType().GetMethods(BindingFlags.Instance | BindingFlags.Public)
            .FirstOrDefault(m => m.Name == name && m.GetParameters().Length == args.Length);
        if (method == null) throw new MissingMethodException(target.GetType().FullName, name);
        method.Invoke(target, args);
    }

    private static object GetProperty(object target, string name) {
        var property = target.GetType().GetProperty(name, BindingFlags.Instance | BindingFlags.Public);
        return property == null ? null : property.GetValue(target, null);
    }

    private static string ReadString(object target, string name) {
        var value = GetProperty(target, name);
        return value == null ? null : Convert.ToString(value, CultureInfo.InvariantCulture).Trim();
    }

    private static long? ParseAmount(string value) {
        if (String.IsNullOrWhiteSpace(value)) return null;
        var digits = new String(value.Where(Char.IsDigit).ToArray());
        long amount;
        return Int64.TryParse(digits, NumberStyles.None, CultureInfo.InvariantCulture, out amount) ? (long?)amount : null;
    }

    private static string Safe(string value) {
        return String.Join(" ", (value ?? "").Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
    }
}
