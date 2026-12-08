using System.Diagnostics;
using System.Text.Json;

public sealed class SepSsp1126Driver : ITerminalDriver {
    private readonly string _driversDirectory;
    public string Code => "sep_ssp1126";

    public SepSsp1126Driver(string driversDirectory) => _driversDirectory = driversDirectory;

    public async Task<TerminalResult> PayAsync(TerminalJob job, CancellationToken cancellationToken) {
        var sdkPath = Path.Combine(_driversDirectory, "SSP1126.PcPos.dll");
        var bridgePath = Path.Combine(_driversDirectory, "Ssp1126Bridge.exe");
        if (!File.Exists(sdkPath))
            return Unknown("SSP1126_SDK_MISSING", "فایل SSP1126.PcPos.dll در پوشه drivers پیدا نشد.");
        if (!File.Exists(bridgePath))
            return Unknown("SSP1126_BRIDGE_MISSING", "پل اجرای SDK سامان‌کیش نصب نیست؛ بسته کامل عامل ویندوز را نصب کنید.");

        using var process = new Process {
            StartInfo = new ProcessStartInfo {
                FileName = bridgePath,
                WorkingDirectory = _driversDirectory,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardInput = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true
            }
        };

        try {
            if (!process.Start())
                return Unknown("SSP1126_BRIDGE_START_FAILED", "اجرای پل SDK سامان‌کیش شروع نشد.");

            var outputTask = process.StandardOutput.ReadToEndAsync();
            var errorTask = process.StandardError.ReadToEndAsync();
            var request = JsonSerializer.Serialize(new {
                host = job.Host,
                port = job.Port,
                amount = job.Amount,
                reference = job.Id
            });
            await process.StandardInput.WriteLineAsync(request);
            process.StandardInput.Close();

            try {
                await process.WaitForExitAsync(cancellationToken);
            } catch (OperationCanceledException) {
                try { process.Kill(entireProcessTree: true); } catch { }
                return Unknown("SSP1126_AGENT_CANCELLED", "عامل هنگام انتظار برای پاسخ کارت‌خوان متوقف شد؛ وضعیت پرداخت نامشخص است و باید استعلام شود.");
            }

            var output = await outputTask;
            _ = await errorTask;
            if (process.ExitCode != 0)
                return Unknown("SSP1126_BRIDGE_FAILED", "پل SDK سامان‌کیش با خطا متوقف شد؛ وضعیت پرداخت باید استعلام شود.");
            var result = JsonSerializer.Deserialize<TerminalResult>(output,
                new JsonSerializerOptions { PropertyNameCaseInsensitive = true });
            return result ?? Unknown("SSP1126_EMPTY_RESULT", "پل SDK نتیجه قابل خواندن برنگرداند.");
        } catch (OperationCanceledException) {
            return Unknown("SSP1126_AGENT_CANCELLED", "عامل هنگام اجرای SDK متوقف شد؛ وضعیت پرداخت نامشخص است و باید استعلام شود.");
        } catch (Exception ex) {
            try { if (!process.HasExited) process.Kill(entireProcessTree: true); } catch { }
            return Unknown("SSP1126_BRIDGE_ERROR", SafeMessage(ex.Message));
        }
    }

    private static TerminalResult Unknown(string code, string message) =>
        new() { Status = "unknown", ResponseCode = code, ResponseMessage = message };

    private static string SafeMessage(string value) =>
        string.Join(" ", value.Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
}
