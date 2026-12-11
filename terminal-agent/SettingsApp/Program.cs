// Copyright (c) 2026 PersiaCoder. All rights reserved in this original component.
// Product: PERSIACODER-POS | Component: PCPOS-TERMINAL-SETTINGS
using System.Diagnostics;
using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using System.Drawing;
using System.Windows.Forms;

internal static class Program
{
    [STAThread]
    private static void Main()
    {
        ApplicationConfiguration.Initialize();
        Application.Run(new SettingsForm());
    }
}

internal sealed class SettingsForm : Form
{
    private readonly TextBox server = new() { Text = "https://pos.3food.ir/" };
    private readonly TextBox token = new() { UseSystemPasswordChar = true };
    private readonly TextBox host = new() { Text = "192.168.1.100" };
    private readonly NumericUpDown port = new() { Minimum = 1, Maximum = 65535, Value = 1197 };
    private readonly NumericUpDown testAmount = new() { Minimum = 1000, Maximum = 999999999, Value = 10000, ThousandsSeparator = true };
    private readonly CheckBox multiplyByTen = new() { Text = "مبلغ ورودی تومان است؛ برای SDK در ۱۰ ضرب شود (تومان ← ریال)", Checked = true, AutoSize = true };
    private readonly Label status = new() { AutoSize = true, Text = "وضعیت عامل: بررسی نشده" };
    private readonly TextBox output = new() { Multiline = true, ReadOnly = true, ScrollBars = ScrollBars.Vertical, WordWrap = true };
    private readonly string dataDirectory = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "PersiaCoder", "TerminalAgent");
    private readonly string configPath;
    private readonly string agentPath;
    private readonly string bridgePath;

    public SettingsForm()
    {
        Text = "تنظیمات عامل کارتخوان | PersiaCoder POS";
        StartPosition = FormStartPosition.CenterScreen;
        MinimumSize = new Size(720, 640);
        Size = new Size(820, 720);
        Font = new Font("Segoe UI", 9.5f);
        RightToLeft = RightToLeft.Yes;
        RightToLeftLayout = true;
        configPath = Path.Combine(dataDirectory, "terminal-agent.json");
        agentPath = Path.Combine(AppContext.BaseDirectory, "3Food.TerminalAgent.exe");
        bridgePath = Path.Combine(AppContext.BaseDirectory, "drivers", "Ssp1126Bridge.exe");

        var root = new TableLayoutPanel { Dock = DockStyle.Fill, Padding = new Padding(18), ColumnCount = 2, RowCount = 13 };
        root.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute, 145));
        root.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        for (int i = 0; i < 5; i++) root.RowStyles.Add(new RowStyle(SizeType.Absolute, 48));
        for (int i = 0; i < 6; i++) root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        Controls.Add(root);
        AddHeader(root, "تنظیمات اتصال و کنترل عامل کارتخوان");
        AddField(root, "آدرس سرور POS", server);
        AddField(root, "توکن عامل", token);
        AddField(root, "IP کارتخوان", host);
        AddField(root, "پورت کارتخوان", port);
        AddField(root, "مبلغ تست (عدد)", testAmount);
        AddField(root, "تبدیل مبلغ", multiplyByTen);

        var actions = new FlowLayoutPanel { Dock = DockStyle.Fill, AutoSize = true, WrapContents = true, FlowDirection = FlowDirection.RightToLeft };
        AddButton(actions, "ذخیره امن تنظیمات", SaveSettings);
        AddButton(actions, "تست دسترسی سرور", TestServer);
        AddButton(actions, "تست TCP کارتخوان", TestTerminal);
        AddButton(actions, "بررسی فایل‌های SDK", InspectSdk);
        AddButton(actions, "ارسال مبلغ تستی به کارتخوان", SendTestPurchase);
        root.Controls.Add(actions, 0, 7); root.SetColumnSpan(actions, 2);

        var agentActions = new FlowLayoutPanel { Dock = DockStyle.Fill, AutoSize = true, WrapContents = true, FlowDirection = FlowDirection.RightToLeft };
        AddButton(agentActions, "شروع عامل در پس‌زمینه", StartAgent);
        AddButton(agentActions, "توقف عامل", StopAgent);
        AddButton(agentActions, "بررسی وضعیت عامل", CheckAgent);
        AddButton(agentActions, "نمایش گزارش Agent", ShowAgentLog);
        root.Controls.Add(agentActions, 0, 8); root.SetColumnSpan(agentActions, 2);
        root.Controls.Add(status, 0, 9); root.SetColumnSpan(status, 2);
        var logLabel = new Label { Text = "گزارش آخرین بررسی‌ها", AutoSize = true, Anchor = AnchorStyles.Right };
        root.Controls.Add(logLabel, 0, 10); root.SetColumnSpan(logLabel, 2);
        output.Dock = DockStyle.Fill;
        output.MinimumSize = new Size(0, 180);
        root.Controls.Add(output, 0, 11); root.SetColumnSpan(output, 2);
        LoadSettings();
        Append("رابط تنظیمات مستقل از فرایند Agent است؛ بستن این پنجره عامل را متوقف نمی‌کند.");
        CheckAgent();
    }

    private static void AddHeader(TableLayoutPanel panel, string title)
    {
        var label = new Label { Text = title, AutoSize = true, Font = new Font("Segoe UI", 13, FontStyle.Bold), Padding = new Padding(0, 0, 0, 12) };
        panel.Controls.Add(label, 0, 0); panel.SetColumnSpan(label, 2);
    }

    private static void AddField(TableLayoutPanel panel, string caption, Control control)
    {
        int row = (panel.Controls.Count + 1) / 2;
        var label = new Label { Text = caption, AutoSize = true, Anchor = AnchorStyles.Right, Padding = new Padding(0, 7, 0, 0) };
        control.Dock = DockStyle.Fill;
        control.Margin = new Padding(4, 4, 4, 8);
        panel.Controls.Add(label, 0, row);
        panel.Controls.Add(control, 1, row);
    }

    private static void AddButton(FlowLayoutPanel panel, string text, Action action)
    {
        var button = new Button { Text = text, AutoSize = true, Height = 36, Margin = new Padding(5), Padding = new Padding(8, 2, 8, 2) };
        button.Click += (_, _) => { try { action(); } catch (Exception ex) { MessageBox.Show(ex.Message, "خطا", MessageBoxButtons.OK, MessageBoxIcon.Error); } };
        panel.Controls.Add(button);
    }

    private void LoadSettings()
    {
        try
        {
            if (!File.Exists(configPath)) return;
            using var doc = JsonDocument.Parse(File.ReadAllText(configPath));
            if (doc.RootElement.TryGetProperty("api_base_url", out var url)) server.Text = url.GetString() ?? server.Text;
            if (doc.RootElement.TryGetProperty("terminal_host", out var savedHost)) host.Text = savedHost.GetString() ?? host.Text;
            if (doc.RootElement.TryGetProperty("terminal_port", out var savedPort) && savedPort.TryGetInt32(out var parsedPort) && parsedPort >= 1 && parsedPort <= 65535) port.Value = parsedPort;
            if (doc.RootElement.TryGetProperty("terminal_amount_multiplier", out var savedMultiplier) && savedMultiplier.TryGetInt32(out var multiplier)) multiplyByTen.Checked = multiplier == 10;
            if (doc.RootElement.TryGetProperty("token_protected", out var encrypted) && !string.IsNullOrWhiteSpace(encrypted.GetString()))
                token.Text = Encoding.UTF8.GetString(ProtectedData.Unprotect(Convert.FromBase64String(encrypted.GetString()!), null, DataProtectionScope.CurrentUser));
        }
        catch (Exception ex) { Append("بازیابی تنظیمات رمزگذاری‌شده ناموفق بود: " + ex.Message); }
    }

    private void SaveSettings()
    {
        if (!Uri.TryCreate(server.Text.Trim(), UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
            throw new InvalidOperationException("آدرس سرور باید HTTPS معتبر باشد.");
        if (!Regex.IsMatch(token.Text.Trim(), "^[a-fA-F0-9]{64}$"))
            throw new InvalidOperationException("توکن باید دقیقاً ۶۴ کاراکتر هگزادسیمال باشد.");
        Directory.CreateDirectory(dataDirectory);
        var protectedToken = Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(token.Text.Trim().ToLowerInvariant()), null, DataProtectionScope.CurrentUser));
        var json = JsonSerializer.Serialize(new { api_base_url = uri.ToString(), terminal_host = host.Text.Trim(), terminal_port = (int)port.Value, terminal_amount_multiplier = multiplyByTen.Checked ? 10 : 1, token_protected = protectedToken }, new JsonSerializerOptions { WriteIndented = true });
        File.WriteAllText(configPath, json, new UTF8Encoding(false));
        Append("تنظیمات ذخیره شد؛ توکن با Windows DPAPI و در محدوده همین حساب ویندوز رمزگذاری شد.");
    }


    private async void SendTestPurchase()
    {
        if (!IPAddress.TryParse(host.Text.Trim(), out var address) || !IsPrivate(address) || address.AddressFamily != AddressFamily.InterNetwork)
            throw new InvalidOperationException("برای تست SSP1126 یک IP خصوصی IPv4 معتبر وارد کنید.");
        if ((int)port.Value != 1197) throw new InvalidOperationException("پورت فعلی SSP1126 باید 1197 باشد.");
        if (!File.Exists(bridgePath)) throw new FileNotFoundException("پل SDK در پوشه drivers پیدا نشد.", bridgePath);
        var enteredAmount = (long)testAmount.Value;
        var multiplier = multiplyByTen.Checked ? 10L : 1L;
        var amountRial = checked(enteredAmount * multiplier);
        var prompt = $"این فرمان خرید واقعی است و ممکن است از کارت بانکی برداشت شود.\n\nمبلغ ورودی: {enteredAmount:N0}\nضریب تبدیل: ×{multiplier}\nمبلغ ارسالی به SDK: {amountRial:N0} ریال\n\nادامه می‌دهید؟";
        if (MessageBox.Show(prompt, "تأیید خرید آزمایشی", MessageBoxButtons.YesNo, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2) != DialogResult.Yes) {
            Append("تست خرید لغو شد؛ هیچ فرمان خریدی ارسال نشد."); return;
        }
        Append("===== شروع نشست تشخیصی خرید =====");
        Append($"مبلغ ورودی={enteredAmount} | ضریب={multiplier} | مبلغ SDK={amountRial} ریال | IP={host.Text.Trim()} | Port={(int)port.Value}");
        var request = JsonSerializer.Serialize(new { host = host.Text.Trim(), amountRial, timeoutMs = 120000 });
        var startInfo = new ProcessStartInfo(bridgePath, "pay") { WorkingDirectory = Path.GetDirectoryName(bridgePath)!, UseShellExecute = false, CreateNoWindow = true, RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true };
        using var process = new Process { StartInfo = startInfo };
        if (!process.Start()) { Append("خطا: Bridge اجرا نشد."); return; }
        await process.StandardInput.WriteLineAsync(request); process.StandardInput.Close();
        var stdoutTask = process.StandardOutput.ReadToEndAsync();
        var stderrTask = ReadProgressAsync(process.StandardError);
        using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(150));
        try { await process.WaitForExitAsync(timeout.Token); }
        catch (OperationCanceledException) {
            try { process.Kill(true); } catch { }
            Append("TIMEOUT: مهلت ۱۵۰ ثانیه تمام شد. وضعیت تراکنش نامشخص است؛ تکرار نکنید و رسید/سوابق بانکی را بررسی کنید.");
            return;
        }
        var stdout = await stdoutTask;
        await stderrTask;
        if (string.IsNullOrWhiteSpace(stdout)) { Append($"Bridge خروجی JSON نداد؛ ExitCode={process.ExitCode}. وضعیت تراکنش نامشخص است."); return; }
        try {
            using var doc = JsonDocument.Parse(stdout.Trim()); var root = doc.RootElement;
            string Read(string n) => root.TryGetProperty(n, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() ?? "" : "";
            var amount = root.TryGetProperty("confirmedAmountRial", out var a) && a.TryGetInt64(out var av) ? av.ToString("N0") : "نامشخص";
            Append($"نتیجه نهایی: Status={Read("status")} | Code={Read("responseCode")} | PaidAmount={amount} ریال | RRN={Read("rrn")} | Trace={Read("traceNumber")} | Message={Read("responseMessage")} | Exit={process.ExitCode}");
            if (Read("status") == "unknown") Append("نتیجه نامشخص است؛ تا تطبیق رسید/بانک خرید را تکرار نکنید.");
        } catch (Exception ex) { Append("پاسخ نهایی قابل‌خواندن نیست: " + ex.Message); }
        Append("===== پایان نشست تشخیصی =====");
    }

    private async Task ReadProgressAsync(StreamReader reader)
    {
        while (true) {
            var line = await reader.ReadLineAsync();
            if (line == null) break;
            Append("SDK: " + line);
        }
    }

    private void TestServer()
    {
        if (!Uri.TryCreate(server.Text.Trim(), UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
            throw new InvalidOperationException("آدرس HTTPS معتبر وارد کنید.");
        using var client = new HttpClient { Timeout = TimeSpan.FromSeconds(8) };
        using var response = client.GetAsync(uri).GetAwaiter().GetResult();
        Append($"سرور قابل دسترسی است؛ TLS برقرار شد و پاسخ HTTP {(int)response.StatusCode} دریافت شد. این تست احراز هویت توکن یا API عامل را تأیید نمی‌کند.");
    }

    private void TestTerminal()
    {
        if (!IPAddress.TryParse(host.Text.Trim(), out var address) || !IsPrivate(address))
            throw new InvalidOperationException("برای کارتخوان فقط IP خصوصی شبکه وارد کنید.");
        using var client = new TcpClient(address.AddressFamily);
        using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(3));
        var watch = Stopwatch.StartNew();
        client.ConnectAsync(address, (int)port.Value, timeout.Token).GetAwaiter().GetResult();
        Append($"اتصال TCP برقرار شد ({watch.ElapsedMilliseconds} ms). این تست فقط باز بودن پورت را نشان می‌دهد و آزمون پروتکل/SDK یا پرداخت نیست.");
    }

    private void InspectSdk()
    {
        if (!File.Exists(bridgePath)) throw new FileNotFoundException("پل بررسی SDK در بسته پیدا نشد.", bridgePath);
        var start = new ProcessStartInfo(bridgePath, "inspect") { WorkingDirectory = Path.GetDirectoryName(bridgePath)!, UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true };
        using var process = Process.Start(start) ?? throw new InvalidOperationException("اجرای ابزار بررسی SDK ناموفق بود.");
        string stdout = process.StandardOutput.ReadToEnd();
        string stderr = process.StandardError.ReadToEnd();
        process.WaitForExit(15000);
        if (!string.IsNullOrWhiteSpace(stdout))
        {
            try
            {
                using var document = JsonDocument.Parse(stdout.Trim());
                var root = document.RootElement;
                string Read(string name) => root.TryGetProperty(name, out var value) && value.ValueKind == JsonValueKind.String
                    ? value.GetString() ?? "" : "";
                var sdkStatus = Read("status");
                Append($"نتیجه بررسی SDK: {sdkStatus} | نسخه: {Read("sdkVersion")} | نوع Factory: {Read("factoryType")}");
                Append($"IPcPosFactory1 موجود: {root.TryGetProperty("contractFound", out var contract) && contract.ValueKind == JsonValueKind.True} | ConnectionTest: {root.TryGetProperty("connectionTestFound", out var connection) && connection.ValueKind == JsonValueKind.True} | PcStarterPurchase: {root.TryGetProperty("pcStarterPurchaseFound", out var purchase) && purchase.ValueKind == JsonValueKind.True}");
                if (root.TryGetProperty("contractMethods", out var methods) && methods.ValueKind == JsonValueKind.Array)
                    foreach (var method in methods.EnumerateArray()) Append("امضای SDK: " + method.GetString());
                Append(Read("message"));
                if (root.TryGetProperty("missingFiles", out var missing) && missing.ValueKind == JsonValueKind.Array)
                    Append("فایل‌های مفقود: " + string.Join(", ", missing.EnumerateArray().Select(x => x.GetString())));
            }
            catch { Append(stdout.Trim()); }
        }
        if (!string.IsNullOrWhiteSpace(stderr)) Append(stderr.Trim());
        if (process.ExitCode == 0)
            Append("بررسی ساختار و امضای SDK تمام شد؛ هیچ اتصال یا تراکنش مالی اجرا نشد.");
        else
            Append($"بررسی SDK شکست خورد (کد خروج {process.ExitCode}). مسیر بررسی: {bridgePath}");
    }

    private void StartAgent()
    {
        if (Process.GetProcessesByName("3Food.TerminalAgent").Length > 0) {
            status.Text = "وضعیت عامل: از قبل فعال است";
            Append("یک نمونه از Agent از قبل در حال اجراست؛ نمونه دوم اجرا نشد.");
            return;
        }
        if (!File.Exists(agentPath)) throw new FileNotFoundException("فایل Agent در بسته نصب پیدا نشد.", agentPath);
        if (!File.Exists(configPath)) SaveSettings();
        var start = new ProcessStartInfo(agentPath, $"\"{configPath}\"") { WorkingDirectory = AppContext.BaseDirectory, UseShellExecute = false, CreateNoWindow = true };
        Process.Start(start);
        status.Text = "وضعیت عامل: فرمان اجرا ارسال شد";
        Append("Agent به‌صورت فرایند مستقل و بدون پنجره شروع شد. می‌توانید این پنجره را ببندید.");
    }

    private void StopAgent()
    {
        foreach (var process in Process.GetProcessesByName("3Food.TerminalAgent"))
        {
            process.Kill(true);
            process.WaitForExit(3000);
            process.Dispose();
        }
        status.Text = "وضعیت عامل: متوقف شد";
        Append("فرایند Agent متوقف شد.");
    }

    private void ShowAgentLog()
    {
        var path = Path.Combine(dataDirectory, "logs", "agent.log");
        if (!File.Exists(path)) { Append("هنوز فایل گزارش Agent ایجاد نشده است."); return; }

        // Agent keeps this file open for continuous appends. Permit concurrent reads and writes.
        var lines = new Queue<string>();
        using (var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
        using (var reader = new StreamReader(stream, Encoding.UTF8, true))
        {
            string? line;
            while ((line = reader.ReadLine()) is not null)
            {
                lines.Enqueue(line);
                if (lines.Count > 120) lines.Dequeue();
            }
        }

        Append("----- آخرین گزارش Agent -----");
        foreach (var line in lines) Append(line);
    }

    private void CheckAgent()
    {
        try
        {
            using var client = new HttpClient { Timeout = TimeSpan.FromSeconds(2) };
            var json = client.GetStringAsync("http://127.0.0.1:17845/health").GetAwaiter().GetResult();
            status.Text = "وضعیت عامل: فعال (پاسخ محلی دریافت شد)";
            Append("Health endpoint پاسخ داد: " + json);
        }
        catch { status.Text = "وضعیت عامل: پاسخ Health دریافت نشد"; }
    }

    private void Append(string message)
    {
        if (output.InvokeRequired) { output.Invoke(() => Append(message)); return; }
        output.AppendText($"[{DateTime.Now:HH:mm:ss}] {message}{Environment.NewLine}");
    }

    private static bool IsPrivate(IPAddress ip)
    {
        var b = ip.GetAddressBytes();
        if (ip.AddressFamily == AddressFamily.InterNetwork)
            return b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) || (b[0] == 192 && b[1] == 168) || (b[0] == 169 && b[1] == 254);
        return ip.AddressFamily == AddressFamily.InterNetworkV6 && (ip.IsIPv6UniqueLocal || ip.IsIPv6LinkLocal);
    }
}
