// Copyright (c) 2026 PersiaCoder. All rights reserved in this original component.
// Product: PERSIACODER-POS | Component: PCPOS-TERMINAL-AGENT
using System.Net;
using System.Net.Sockets;
using System.Net.Http.Json;
using System.Reflection;
using System.Runtime.Loader;
using System.Text.Json;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;

const string Version = "0.6.2";
var logDirectory = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "PersiaCoder", "TerminalAgent", "logs");
Directory.CreateDirectory(logDirectory);
var logPath = Path.Combine(logDirectory, "agent.log");
var logWriter = new StreamWriter(new FileStream(logPath, FileMode.Append, FileAccess.Write, FileShare.ReadWrite)) { AutoFlush = true };
Console.SetOut(logWriter);
Console.SetError(logWriter);
Console.WriteLine("============================================================");
Console.WriteLine($"Agent startup UTC={DateTimeOffset.UtcNow:O}; version={Version}; processId={Environment.ProcessId}; baseDirectory={AppContext.BaseDirectory}");
Console.WriteLine("Diagnostic log path: " + logPath);
using var singleInstance = new Semaphore(1, 1, @"Local\PersiaCoder.TerminalAgent", out var isFirstInstance);
if (!isFirstInstance) {
    Console.WriteLine("A PersiaCoder Terminal Agent instance is already running for this Windows session.");
    return 0;
}
var configPath = args.Length > 0 ? Path.GetFullPath(args[0]) : Path.Combine(AppContext.BaseDirectory, "terminal-agent.json");
if (!File.Exists(configPath)) {
    Console.Error.WriteLine("terminal-agent.json was not found. Copy terminal-agent.example.json and set the token.");
    return 2;
}
AgentConfig? config;
try { config = JsonSerializer.Deserialize<AgentConfig>(await File.ReadAllTextAsync(configPath)); }
catch (Exception ex) { Console.Error.WriteLine("Invalid configuration: " + Safe(ex.Message)); return 2; }
if (config is null) {
    Console.Error.WriteLine("Configuration is missing.");
    return 2;
}
string token;
try {
    token = !string.IsNullOrWhiteSpace(config.ProtectedToken)
        ? Encoding.UTF8.GetString(ProtectedData.Unprotect(Convert.FromBase64String(config.ProtectedToken), null, DataProtectionScope.CurrentUser))
        : config.Token; // Legacy plaintext configuration remains supported for migration only.
} catch (Exception ex) {
    Console.Error.WriteLine("Could not decrypt the saved token for this Windows user: " + Safe(ex.Message));
    return 2;
}
if (!Uri.TryCreate(config.ApiBaseUrl, UriKind.Absolute, out var apiUri) ||
    apiUri.Scheme != Uri.UriSchemeHttps || !Regex.IsMatch(token, "^[a-f0-9]{64}$")) {
    Console.Error.WriteLine("A valid HTTPS API URL and 64-character token are required.");
    return 2;
}
using var client = new HttpClient { BaseAddress = new Uri(apiUri.ToString().TrimEnd('/') + "/"), Timeout = TimeSpan.FromSeconds(20) };
client.DefaultRequestHeaders.Add("X-Terminal-Agent-Token", token);
client.DefaultRequestHeaders.Add("X-Terminal-Agent-Version", Version);
var driversDirectory = Path.Combine(AppContext.BaseDirectory, "drivers");
var drivers = LoadDrivers(driversDirectory);
var amountMultiplier = config.TerminalAmountMultiplier is 1 or 10 ? config.TerminalAmountMultiplier : 10;
drivers["sep_ssp1126"] = new SepSsp1126Driver(driversDirectory, amountMultiplier);
Console.WriteLine($"SEP amount multiplier: x{amountMultiplier}.");
Console.WriteLine($"PersiaCoder POS terminal agent {Version}; loaded {drivers.Count} driver(s). Press Ctrl+C to stop.");
using var stop = new CancellationTokenSource();
var localHealthTask = RunLocalHealthServerAsync(apiUri.GetLeftPart(UriPartial.Authority), stop.Token);
Console.CancelKeyPress += (_, e) => { e.Cancel = true; stop.Cancel(); };
while (!stop.IsCancellationRequested) {
    try {
        using var response = await client.GetAsync("api/v1/terminal-agent/next", stop.Token);
        response.EnsureSuccessStatusCode();
        var poll = await response.Content.ReadFromJsonAsync<AgentPollResponse>(cancellationToken: stop.Token);
        if (poll?.Ok != true) throw new InvalidOperationException("Invalid response from POS API.");
        if (poll.Payment is null) { await Task.Delay(2000, stop.Token); continue; }
        var job = poll.Payment;
        Console.WriteLine($"Payment request {job.Id}; amount {job.Amount}; terminal {job.TerminalName}.");
        TerminalResult result;
        if (job.ConnectionMode == "central_pcpos") {
            result = new TerminalResult { Status = "unknown", ResponseCode = "CENTRAL_PCPOS_NOT_CONFIGURED",
                ResponseMessage = "Central PC-POS transport is not implemented or securely configured; no payment command was sent." };
        } else if (job.ConnectionMode != "lan_ssp1126") {
            result = new TerminalResult { Status = "unknown", ResponseCode = "UNSUPPORTED_CONNECTION_MODE",
                ResponseMessage = "Unsupported terminal connection mode; no payment command was sent." };
        } else if (job.Host is null || job.Port is null || !IsPrivateTerminalAddress(job.Host) || job.Port.Value < 1 || job.Port.Value > 65535) {
            result = new TerminalResult { Status = "unknown", ResponseCode = "INVALID_TERMINAL_ADDRESS",
                ResponseMessage = "Terminal address is not a permitted private LAN address; no network command was sent." };
        } else if (!drivers.TryGetValue(job.DriverCode, out var driver)) {
            result = new TerminalResult { Status = "unknown", ResponseCode = "DRIVER_NOT_INSTALLED",
                ResponseMessage = $"No certified driver is installed for '{job.DriverCode}'. No payment command was sent." };
        } else {
            try { result = await driver.PayAsync(job, stop.Token); }
            catch (OperationCanceledException) when (stop.IsCancellationRequested) { throw; }
            catch (Exception ex) {
                result = new TerminalResult { Status = "unknown", ResponseCode = "DRIVER_TRANSPORT_UNKNOWN",
                    ResponseMessage = "Terminal response could not be confirmed: " + Safe(ex.Message) };
            }
        }
        if (!new[] { "approved", "declined", "cancelled", "unknown" }.Contains(result.Status, StringComparer.Ordinal) ||
            (result.Status == "approved" &&
             (result.ConfirmedAmount != job.Amount ||
              (string.IsNullOrWhiteSpace(result.ExternalTransactionId) &&
               string.IsNullOrWhiteSpace(result.TraceNumber) &&
               string.IsNullOrWhiteSpace(result.RetrievalReferenceNumber))))) {
            result = new TerminalResult { Status = "unknown", ResponseCode = "INVALID_DRIVER_RESULT",
                ResponseMessage = "Driver result is incomplete or unsupported; manual reconciliation is required." };
        }
        var payload = new TerminalResultRequest {
            Status = result.Status, Amount = result.Status == "approved" ? result.ConfirmedAmount!.Value : job.Amount,
            ExternalTransactionId = Limit(result.ExternalTransactionId, 120),
            TraceNumber = Limit(result.TraceNumber, 80),
            RetrievalReferenceNumber = Limit(result.RetrievalReferenceNumber, 80),
            ResponseCode = Limit(result.ResponseCode, 40),
            ResponseMessage = Limit(result.ResponseMessage, 240),
            ProviderCode = Limit(job.ProviderCode, 64) ?? "unknown"
        };
        await SubmitResult(client, job.Id, payload, stop.Token);
        Console.WriteLine($"Payment {job.Id} result reported: {result.Status}.");
    } catch (OperationCanceledException) when (stop.IsCancellationRequested) { break; }
      catch (Exception ex) {
        Console.Error.WriteLine("Agent communication error: " + Safe(ex.Message));
        try { await Task.Delay(4000, stop.Token); } catch (OperationCanceledException) { break; }
    }
}
stop.Cancel();
try { await localHealthTask; } catch (Exception ex) { Console.Error.WriteLine("Local health service stopped: " + Safe(ex.Message)); }
Console.WriteLine("Agent stopped.");
return 0;

static Dictionary<string, ITerminalDriver> LoadDrivers(string directory) {
    var drivers = new Dictionary<string, ITerminalDriver>(StringComparer.OrdinalIgnoreCase);
    if (!Directory.Exists(directory)) return drivers;
    foreach (var file in Directory.EnumerateFiles(directory, "*.dll")) {
        if (Path.GetFileName(file).Equals("SSP1126.PcPos.dll", StringComparison.OrdinalIgnoreCase) ||
            Path.GetFileName(file).Equals("Sep.Logger.dll", StringComparison.OrdinalIgnoreCase)) continue;
        try {
            var assembly = AssemblyLoadContext.Default.LoadFromAssemblyPath(Path.GetFullPath(file));
            foreach (var type in assembly.GetTypes().Where(t => !t.IsAbstract && !t.IsInterface && typeof(ITerminalDriver).IsAssignableFrom(t))) {
                if (Activator.CreateInstance(type) is ITerminalDriver driver && Regex.IsMatch(driver.Code, "^[a-z0-9_-]{1,80}$", RegexOptions.IgnoreCase))
                    drivers[driver.Code] = driver;
            }
        } catch (Exception ex) { Console.Error.WriteLine($"Could not load driver {Path.GetFileName(file)}: {Safe(ex.Message)}"); }
    }
    return drivers;
}
static async Task SubmitResult(HttpClient client, string id, TerminalResultRequest payload, CancellationToken ct) {
    var path = "api/v1/terminal-agent/payments/" + Uri.EscapeDataString(id) + "/result";
    Exception? last = null;
    for (var i = 0; i < 4; i++) {
        try { using var response = await client.PostAsJsonAsync(path, payload, ct); response.EnsureSuccessStatusCode(); return; }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException) {
            last = ex; if (i < 3) await Task.Delay(1000 + i * 1000, ct);
        }
    }
    throw new InvalidOperationException("Could not deliver terminal result to POS API.", last);
}
static string? Limit(string? value, int max) {
    if (string.IsNullOrWhiteSpace(value)) return null;
    var clean = Regex.Replace(value.Trim(), @"[\r\n\t]+", " ");
    return clean.Length <= max ? clean : clean[..max];
}
static string Safe(string value) => Regex.Replace(value, @"[\r\n\t]+", " ");


static async Task RunLocalHealthServerAsync(string allowedOrigin, CancellationToken cancellationToken) {
    using var listener = new HttpListener();
    listener.Prefixes.Add("http://127.0.0.1:17845/");
    try {
        listener.Start();
        Console.WriteLine("Local health endpoint: http://127.0.0.1:17845/health");
    } catch (Exception ex) {
        Console.Error.WriteLine("Could not start local health endpoint: " + Safe(ex.Message));
        return;
    }
    using var registration = cancellationToken.Register(() => {
        try { listener.Stop(); } catch { }
    });
    while (listener.IsListening && !cancellationToken.IsCancellationRequested) {
        HttpListenerContext context;
        try { context = await listener.GetContextAsync(); }
        catch (HttpListenerException) when (cancellationToken.IsCancellationRequested) { break; }
        catch (ObjectDisposedException) when (cancellationToken.IsCancellationRequested) { break; }
        try {
            var request = context.Request;
            var response = context.Response;
            var origin = request.Headers["Origin"];
            var allowed = string.Equals(origin, allowedOrigin, StringComparison.OrdinalIgnoreCase);
            response.Headers["Vary"] = "Origin";
            response.Headers["Cache-Control"] = "no-store";
            response.Headers["X-Content-Type-Options"] = "nosniff";
            if (allowed) {
                response.Headers["Access-Control-Allow-Origin"] = allowedOrigin;
                response.Headers["Access-Control-Allow-Methods"] = "GET, POST, OPTIONS";
                response.Headers["Access-Control-Allow-Headers"] = "Content-Type";
                response.Headers["Access-Control-Allow-Private-Network"] = "true";
            }
            if (request.HttpMethod == "OPTIONS") {
                response.StatusCode = allowed ? 204 : 403;
                response.Close();
                continue;
            }
            if (request.HttpMethod == "POST" && request.Url?.AbsolutePath == "/terminal-test") {
                if (!allowed) {
                    response.StatusCode = 403;
                    response.Close();
                    continue;
                }
                using var document = await JsonDocument.ParseAsync(request.InputStream);
                var root = document.RootElement;
                var host = root.TryGetProperty("host", out var hostElement) ? hostElement.GetString() : null;
                var port = root.TryGetProperty("port", out var portElement) && portElement.TryGetInt32(out var parsedPort) ? parsedPort : 0;
                if (host is null || !IPAddress.TryParse(host, out var address) ||
                    !IsPrivateTerminalAddress(host) || port < 1 || port > 65535) {
                    await WriteLocalJsonAsync(response, 400, new { ok = false, code = "INVALID_TERMINAL_ADDRESS", message = "IP خصوصی یا شماره پورت معتبر نیست." });
                    continue;
                }
                var stopwatch = System.Diagnostics.Stopwatch.StartNew();
                try {
                    using var tcp = new TcpClient(address.AddressFamily);
                    using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(3));
                    await tcp.ConnectAsync(address, port, timeout.Token);
                    stopwatch.Stop();
                    await WriteLocalJsonAsync(response, 200, new {
                        ok = true, test = "tcp_connect", host, port,
                        latencyMs = stopwatch.ElapsedMilliseconds,
                        message = "اتصال TCP به IP و پورت برقرار شد. این تست فرمانی به پروتکل پرداخت نمی‌فرستد."
                    });
                } catch (OperationCanceledException) {
                    await WriteLocalJsonAsync(response, 504, new { ok = false, code = "TCP_CONNECT_TIMEOUT", host, port, message = "در مهلت ۳ ثانیه اتصال TCP برقرار نشد." });
                } catch (SocketException ex) {
                    await WriteLocalJsonAsync(response, 502, new { ok = false, code = "TCP_CONNECT_FAILED", host, port, socketError = ex.SocketErrorCode.ToString(), message = "اتصال TCP برقرار نشد: " + Safe(ex.Message) });
                }
                continue;
            }
            if (request.HttpMethod != "GET" || request.Url?.AbsolutePath != "/health") {
                response.StatusCode = 404;
                response.Close();
                continue;
            }
            await WriteLocalJsonAsync(response, 200, new {
                ok = true,
                service = "3food-terminal-agent",
                version = Version
            });
        } catch (Exception ex) {
            Console.Error.WriteLine("Local health request failed: " + Safe(ex.Message));
            try { context.Response.Abort(); } catch { }
        }
    }
}

static async Task WriteLocalJsonAsync(HttpListenerResponse response, int statusCode, object value) {
    var body = JsonSerializer.SerializeToUtf8Bytes(value);
    response.StatusCode = statusCode;
    response.ContentType = "application/json; charset=utf-8";
    response.ContentLength64 = body.Length;
    await response.OutputStream.WriteAsync(body);
    response.Close();
}

static bool IsPrivateTerminalAddress(string host) {
    if (!IPAddress.TryParse(host, out var address)) return false;
    if (address.AddressFamily == AddressFamily.InterNetwork) {
        var b = address.GetAddressBytes();
        return b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) ||
               (b[0] == 192 && b[1] == 168) || (b[0] == 169 && b[1] == 254);
    }
    return address.AddressFamily == AddressFamily.InterNetworkV6 &&
           (address.IsIPv6UniqueLocal || address.IsIPv6LinkLocal);
}
