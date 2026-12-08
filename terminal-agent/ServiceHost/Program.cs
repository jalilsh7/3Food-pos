using System.Diagnostics;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;
using System.Text.Json;

const string ServiceName = "3FoodTerminalAgent";
const string DataFile = "agent.dat";
var service = new AgentService();
if (Environment.UserInteractive && args.Contains("--console", StringComparer.OrdinalIgnoreCase)) {
    Console.WriteLine("3Food Terminal Agent service host (console diagnostic mode).");
    service.RunConsole();
} else {
    ServiceBase.Run(service);
}

sealed class AgentService : ServiceBase {
    private const string DataFile = "agent.dat";
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("3Food.TerminalAgent.v1");
    private CancellationTokenSource? _stop;
    private Task? _worker;
    private Process? _child;

    public AgentService() {
        ServiceName = "3FoodTerminalAgent";
        CanStop = true;
        CanShutdown = true;
        AutoLog = true;
    }

    protected override void OnStart(string[] args) {
        _stop = new CancellationTokenSource();
        _worker = Task.Run(() => RunAsync(_stop.Token));
    }

    protected override void OnStop() {
        _stop?.Cancel();
        try { _child?.Kill(entireProcessTree: true); } catch { }
        try { _worker?.Wait(TimeSpan.FromSeconds(15)); } catch { }
        _stop?.Dispose();
        _stop = null;
    }

    protected override void OnShutdown() => OnStop();

    public void RunConsole() {
        using var cts = new CancellationTokenSource();
        Console.CancelKeyPress += (_, e) => { e.Cancel = true; cts.Cancel(); };
        RunAsync(cts.Token).GetAwaiter().GetResult();
    }

    private async Task RunAsync(CancellationToken cancellationToken) {
        var baseDirectory = AppContext.BaseDirectory;
        var agentPath = Path.Combine(baseDirectory, "3Food.TerminalAgent.exe");
        var dataPath = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
            "3Food", "TerminalAgent", DataFile);
        while (!cancellationToken.IsCancellationRequested) {
            try {
                if (!File.Exists(dataPath)) throw new FileNotFoundException("Secure Agent configuration is missing.", dataPath);
                if (!File.Exists(agentPath)) throw new FileNotFoundException("Agent executable is missing.", agentPath);
                var protectedBytes = await File.ReadAllBytesAsync(dataPath, cancellationToken);
                var plainBytes = ProtectedData.Unprotect(protectedBytes, Entropy, DataProtectionScope.LocalMachine);
                var config = JsonSerializer.Deserialize<AgentCredentials>(plainBytes)
                    ?? throw new InvalidDataException("Secure Agent configuration is invalid.");
                CryptographicOperations.ZeroMemory(plainBytes);
                if (string.IsNullOrWhiteSpace(config.ApiBaseUrl) || string.IsNullOrWhiteSpace(config.Token))
                    throw new InvalidDataException("Secure Agent configuration is incomplete.");

                var start = new ProcessStartInfo(agentPath) {
                    WorkingDirectory = baseDirectory,
                    UseShellExecute = false,
                    CreateNoWindow = true,
                    RedirectStandardOutput = true,
                    RedirectStandardError = true
                };
                start.Environment["THREEFOOD_API_BASE_URL"] = config.ApiBaseUrl;
                start.Environment["THREEFOOD_TOKEN"] = config.Token;
                using var process = new Process { StartInfo = start, EnableRaisingEvents = true };
                process.OutputDataReceived += (_, e) => { if (!string.IsNullOrWhiteSpace(e.Data)) WriteLog(e.Data); };
                process.ErrorDataReceived += (_, e) => { if (!string.IsNullOrWhiteSpace(e.Data)) WriteLog(e.Data); };
                if (!process.Start()) throw new InvalidOperationException("Could not start Agent process.");
                _child = process;
                process.BeginOutputReadLine();
                process.BeginErrorReadLine();
                await process.WaitForExitAsync(cancellationToken);
                _child = null;
                WriteLog("Agent process exited with code " + process.ExitCode + ".");
            } catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested) { break; }
              catch (Exception ex) { WriteLog("Service host error: " + ex.Message); }
            try { await Task.Delay(TimeSpan.FromSeconds(5), cancellationToken); }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested) { break; }
        }
        try { _child?.Kill(entireProcessTree: true); } catch { }
    }

    private static void WriteLog(string message) {
        try {
            var directory = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "3Food", "TerminalAgent", "Logs");
            Directory.CreateDirectory(directory);
            File.AppendAllText(Path.Combine(directory, "agent-service.log"),
                DateTimeOffset.Now.ToString("O") + " " + message + Environment.NewLine);
        } catch { }
    }

    private sealed class AgentCredentials {
        public AgentCredentials() { }
        public string ApiBaseUrl { get; set; } = "";
        public string Token { get; set; } = "";
    }
}
