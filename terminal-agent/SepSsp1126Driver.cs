using System.Diagnostics;
using System.Text.Json;

public sealed class SepSsp1126Driver : ITerminalDriver {
    private const int Ssp1126TcpPort = 1197;
    private static readonly TimeSpan PaymentTimeout = TimeSpan.FromSeconds(150);
    private readonly string driversDirectory;
    private readonly int amountMultiplier;
    public string Code => "sep_ssp1126";

    public SepSsp1126Driver(string driversDirectory, int amountMultiplier = 10) {
        this.driversDirectory = driversDirectory;
        this.amountMultiplier = amountMultiplier is 1 or 10 ? amountMultiplier : 10;
    }

    public async Task<TerminalResult> PayAsync(TerminalJob job, CancellationToken cancellationToken) {
        cancellationToken.ThrowIfCancellationRequested();
        if (job.Amount <= 0 || job.Amount > long.MaxValue / amountMultiplier)
            return Unknown("INVALID_AMOUNT", "مبلغ فاکتور برای تبدیل به ریال معتبر نیست.");
        if (string.IsNullOrWhiteSpace(job.Host) || job.Port != Ssp1126TcpPort)
            return Unknown("SSP1126_PORT_OR_HOST_INVALID", "درایور SSP1126 از IP شبکه و پورت 1197 استفاده می‌کند؛ تنظیمات کارت‌خوان را بررسی کنید.");

        var bridgePath = Path.Combine(driversDirectory, "Ssp1126Bridge.exe");
        var sdkPath = Path.Combine(driversDirectory, "SSP1126.PcPos.dll");
        var loggerPath = Path.Combine(driversDirectory, "Sep.Logger.dll");
        if (!File.Exists(bridgePath) || !File.Exists(sdkPath) || !File.Exists(loggerPath))
            return Unknown("SSP1126_SDK_FILES_MISSING", "فایل‌های Ssp1126Bridge.exe، SSP1126.PcPos.dll و Sep.Logger.dll باید در پوشه drivers باشند.");

        // POS/API amounts remain in toman. Convert exactly once at the vendor SDK boundary.
        var amountRial = checked(job.Amount * (long)amountMultiplier);
        var request = JsonSerializer.Serialize(new { host = job.Host, amountRial, timeoutMs = 120000 });
        using var process = new Process {
            StartInfo = new ProcessStartInfo {
                FileName = bridgePath, Arguments = "pay", WorkingDirectory = driversDirectory,
                UseShellExecute = false, CreateNoWindow = true,
                RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true
            },
            EnableRaisingEvents = true
        };

        try {
            if (!process.Start()) return Unknown("SSP1126_BRIDGE_START_FAILED", "پل اجرای SDK سامان‌کیش اجرا نشد.");
            await process.StandardInput.WriteLineAsync(request);
            process.StandardInput.Close();
            var stdoutTask = process.StandardOutput.ReadToEndAsync();
            var stderrTask = ReadBridgeProgressAsync(process.StandardError);
            using var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            timeout.CancelAfter(PaymentTimeout);
            try { await process.WaitForExitAsync(timeout.Token); }
            catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested) {
                TryKill(process);
                return Unknown("SSP1126_PAYMENT_TIMEOUT", "مهلت پاسخ کارت‌خوان تمام شد؛ وضعیت تراکنش نامشخص است. قبل از تلاش مجدد، وضعیت را روی دستگاه/رسید بررسی کنید.");
            }

            var stdout = await stdoutTask;
            await stderrTask;
            if (process.ExitCode != 0 || string.IsNullOrWhiteSpace(stdout))
                return Unknown("SSP1126_BRIDGE_FAILED", "پل SDK بدون نتیجه معتبر خاتمه یافت؛ وضعیت پرداخت باید بررسی شود.");

            using var document = JsonDocument.Parse(stdout.Trim());
            var root = document.RootElement;
            var status = GetString(root, "status") ?? "unknown";
            var responseCode = GetString(root, "responseCode");
            var responseMessage = GetString(root, "responseMessage");
            var rrn = GetString(root, "rrn");
            var trace = GetString(root, "traceNumber");
            long? confirmedRial = root.TryGetProperty("confirmedAmountRial", out var amountNode) &&
                                  amountNode.TryGetInt64(out var parsedAmount) ? parsedAmount : null;
            Console.WriteLine("SEP SSP1126 final response: status=" + status +
                "; code=" + (responseCode ?? "(null)") +
                "; confirmedAmountRial=" + (confirmedRial.HasValue ? confirmedRial.Value.ToString(System.Globalization.CultureInfo.InvariantCulture) : "(null)") +
                "; RRN=" + (!string.IsNullOrWhiteSpace(rrn) ? "present" : "empty") +
                "; Trace=" + (!string.IsNullOrWhiteSpace(trace) ? "present" : "empty") +
                "; message=" + Safe(responseMessage ?? "(null)"));

            if (status == "approved") {
                if (confirmedRial != amountRial ||
                    (string.IsNullOrWhiteSpace(rrn) && string.IsNullOrWhiteSpace(trace)))
                    return Unknown("SSP1126_APPROVAL_NOT_RECONCILED", "پاسخ موفق SDK با مبلغ فاکتور یا شناسه پیگیری تطبیق ندارد؛ پرداخت را دستی بررسی کنید.");
                return new TerminalResult {
                    Status = "approved", ConfirmedAmount = job.Amount,
                    ExternalTransactionId = rrn, RetrievalReferenceNumber = rrn, TraceNumber = trace,
                    ResponseCode = responseCode, ResponseMessage = responseMessage ?? "پرداخت توسط کارت‌خوان تأیید شد."
                };
            }
            if (status == "declined" || status == "cancelled")
                return new TerminalResult {
                    Status = status, ResponseCode = responseCode,
                    ResponseMessage = responseMessage ?? (status == "cancelled" ? "پرداخت توسط دارنده کارت لغو شد." : "کارت‌خوان پرداخت را نپذیرفت.")
                };
            return Unknown(responseCode ?? "SSP1126_RESULT_UNKNOWN",
                responseMessage ?? "پاسخ قطعی از کارت‌خوان دریافت نشد؛ وضعیت تراکنش باید بررسی شود.");
        } catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested) {
            TryKill(process);
            throw;
        } catch (JsonException ex) {
            TryKill(process);
            return Unknown("SSP1126_INVALID_BRIDGE_RESPONSE", "پاسخ پل SDK قابل‌خواندن نیست: " + Safe(ex.Message));
        } catch (Exception ex) {
            TryKill(process);
            return Unknown("SSP1126_DRIVER_ERROR", "خطا در اجرای SDK سامان‌کیش: " + Safe(ex.Message));
        }
    }

    private static async Task ReadBridgeProgressAsync(StreamReader reader) { while (true) { var line = await reader.ReadLineAsync(); if (line == null) break; Console.WriteLine("DIAGNOSTIC " + line); } }

    private static string? GetString(JsonElement root, string name) =>
        root.TryGetProperty(name, out var value) && value.ValueKind == JsonValueKind.String ? value.GetString() : null;
    private static TerminalResult Unknown(string code, string message) =>
        new() { Status = "unknown", ResponseCode = code, ResponseMessage = message };
    private static string Safe(string value) =>
        string.Join(" ", value.Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
    private static void TryKill(Process process) {
        try { if (!process.HasExited) process.Kill(true); } catch { }
    }
}
