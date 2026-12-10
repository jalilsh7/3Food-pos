using System.Diagnostics;
using System.Net.Sockets;
using System.Net.Http;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace PersiaCoder.TerminalAgent.Settings;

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
    private readonly TextBox _server = new() { PlaceholderText = "https://your-pos-domain.com" };
    private readonly TextBox _token = new() { UseSystemPasswordChar = true, PlaceholderText = "کلید ۶۴ کاراکتری Agent" };
    private readonly TextBox _host = new() { Text = "192.168.1.100" };
    private readonly NumericUpDown _port = new() { Minimum = 1, Maximum = 65535, Value = 1197 };
    private readonly Label _status = new() { AutoSize = true, Text = "تنظیمات را وارد و ذخیره کنید." };
    private readonly Button _save = new() { Text = "ذخیره امن تنظیمات", AutoSize = true };
    private readonly Button _testServer = new() { Text = "تست سرور", AutoSize = true };
    private readonly Button _testTerminal = new() { Text = "تست شبکه کارتخوان", AutoSize = true };
    private readonly Button _start = new() { Text = "اجرای Agent", AutoSize = true };
    private readonly Button _stop = new() { Text = "توقف Agent", AutoSize = true, Enabled = false };
    private readonly Button _inspectSdk = new() { Text = "بررسی SDK کارتخوان", AutoSize = true };
    private readonly Button _testSdkConnection = new() { Text = "تست ارتباط واقعی SDK", AutoSize = true };
    private readonly Button _copySdk = new() { Text = "کپی گزارش", AutoSize = true, Enabled = false };
    private readonly Button _saveSdk = new() { Text = "ذخیره گزارش", AutoSize = true, Enabled = false };
    private readonly TextBox _sdkOutput = new() { Multiline = true, ReadOnly = true, ScrollBars = ScrollBars.Vertical, Height = 130, Dock = DockStyle.Fill, Font = new Font("Consolas", 9) };
    private readonly System.Windows.Forms.Timer _timer = new() { Interval = 1000 };
    private Process? _agent;
    private readonly string _configPath = Path.Combine(AppContext.BaseDirectory, "terminal-agent.json");
    private readonly string _uiSettingsPath = Path.Combine(AppContext.BaseDirectory, "terminal-agent-ui.json");

    public SettingsForm()
    {
        Text = "PersiaCoder Agent";
        Width = 680;
        Height = 600;
        MinimumSize = new Size(600, 540);
        StartPosition = FormStartPosition.CenterScreen;
        RightToLeft = RightToLeft.Yes;
        RightToLeftLayout = true;
        Font = new Font("Segoe UI", 10);
        BuildLayout();
        LoadSettings();
        _save.Click += async (_, _) => await SaveSettingsAsync();
        _testServer.Click += async (_, _) => await TestServerAsync();
        _testTerminal.Click += async (_, _) => await TestTerminalAsync();
        _start.Click += (_, _) => StartAgent();
        _stop.Click += (_, _) => StopAgent();
        _inspectSdk.Click += async (_, _) => await InspectSdkAsync();
        _testSdkConnection.Click += async (_, _) => await TestSdkConnectionAsync();
        _copySdk.Click += (_, _) => CopySdkReport();
        _saveSdk.Click += (_, _) => SaveSdkReport();
        _timer.Tick += (_, _) => RefreshAgentState();
        _timer.Start();
        FormClosing += (_, _) => { _timer.Stop(); };
    }

    private void BuildLayout()
    {
        var ink = Color.FromArgb(25, 38, 58);
        var accent = Color.FromArgb(0, 150, 136);
        var canvas = Color.FromArgb(242, 245, 249);
        BackColor = canvas;
        ForeColor = ink;
        Width = 900;
        Height = 820;
        MinimumSize = new Size(760, 680);
        Font = new Font("Segoe UI", 9.5f);

        var root = new TableLayoutPanel { Dock = DockStyle.Fill, Padding = new Padding(22), ColumnCount = 1, RowCount = 2, BackColor = canvas, AutoScroll = true };
        root.RowStyles.Add(new RowStyle(SizeType.Absolute, 104));
        root.RowStyles.Add(new RowStyle(SizeType.Percent, 100F));
        Controls.Add(root);

        var hero = new Panel { Dock = DockStyle.Fill, BackColor = ink, Padding = new Padding(22), Margin = new Padding(0, 0, 0, 16) };
        hero.Controls.Add(new Label { Text = "PersiaCoder Agent", AutoSize = true, ForeColor = Color.White, Font = new Font("Segoe UI", 17, FontStyle.Bold), Location = new Point(18, 14) });
        hero.Controls.Add(new Label { Text = "پیکربندی امن، بررسی ارتباط و مدیریت سرویس پایانه", AutoSize = true, ForeColor = Color.FromArgb(195, 210, 224), Font = new Font("Segoe UI", 9.5f), Location = new Point(20, 54) });
        root.Controls.Add(hero, 0, 0);

        var contentPanel = new FlowLayoutPanel { Dock = DockStyle.Fill, AutoSize = false, AutoScroll = true, FlowDirection = FlowDirection.TopDown, WrapContents = false, BackColor = canvas, Padding = new Padding(0), Margin = new Padding(0) };
        root.Controls.Add(contentPanel, 0, 1);

        StyleInput(_server);
        StyleInput(_token);
        StyleInput(_host);
        StyleInput(_port);
        _sdkOutput.BackColor = Color.FromArgb(248, 250, 252);
        _sdkOutput.ForeColor = ink;
        _sdkOutput.BorderStyle = BorderStyle.FixedSingle;

        var serverGroup = CreateCard("01  اتصال به سرور", "نشانی سرویس و کلید اختصاصی Agent");
        var serverGrid = Grid();
        AddField(serverGrid, "آدرس سرور (HTTPS)", _server);
        AddField(serverGrid, "کلید اتصال Agent", _token);
        var serverButtons = new FlowLayoutPanel { AutoSize = true, Dock = DockStyle.Fill, FlowDirection = FlowDirection.RightToLeft, Padding = new Padding(0, 8, 0, 0) };
        StyleButton(_save, accent, Color.White);
        StyleButton(_testServer, Color.FromArgb(225, 235, 243), ink);
        serverButtons.Controls.AddRange([_save, _testServer]);
        serverGrid.Controls.Add(serverButtons, 1, 2);
        ((TableLayoutPanel)serverGroup.Tag!).Controls.Add(serverGrid, 0, 1);
        contentPanel.Controls.Add(serverGroup);

        var terminalGroup = CreateCard("02  شبکه کارتخوان", "تنظیمات محلی برای بررسی دسترسی شبکه");
        var terminalGrid = Grid();
        AddField(terminalGrid, "نشانی IP کارتخوان", _host);
        AddField(terminalGrid, "پورت ارتباطی", _port);
        StyleButton(_testTerminal, accent, Color.White);
        terminalGrid.Controls.Add(_testTerminal, 1, 2);
        var note = new Label { Text = "توجه: پورت ۱۱۹۷ صرفاً مقدار اولیه است. پورت صحیح را از شرکت پرداخت یا تنظیمات دستگاه دریافت کنید. این بررسی فقط اتصال TCP را می‌سنجد و هیچ فرمان پرداختی ارسال نمی‌کند.", AutoSize = true, MaximumSize = new Size(740, 0), ForeColor = Color.FromArgb(92, 108, 124), Padding = new Padding(4, 10, 4, 4) };
        terminalGrid.Controls.Add(note, 0, 3);
        terminalGrid.SetColumnSpan(note, 2);
        ((TableLayoutPanel)terminalGroup.Tag!).Controls.Add(terminalGrid, 0, 1);
        contentPanel.Controls.Add(terminalGroup);

        var sdkGroup = CreateCard("03  ابزارهای SDK", "بررسی کتابخانه رسمی SSP1126 و تست ارتباط؛ بدون تراکنش مالی");
        var sdkLayout = new TableLayoutPanel { Dock = DockStyle.Top, AutoSize = true, ColumnCount = 1, RowCount = 3 };
        var sdkActions = new FlowLayoutPanel { AutoSize = true, Dock = DockStyle.Fill, FlowDirection = FlowDirection.RightToLeft };
        StyleButton(_inspectSdk, Color.FromArgb(225, 235, 243), ink);
        StyleButton(_testSdkConnection, accent, Color.White);
        sdkActions.Controls.AddRange([_inspectSdk, _testSdkConnection]);
        sdkLayout.Controls.Add(sdkActions, 0, 0);
        _sdkOutput.Margin = new Padding(3, 10, 3, 8);
        sdkLayout.Controls.Add(_sdkOutput, 0, 1);
        var reportButtons = new FlowLayoutPanel { AutoSize = true, Dock = DockStyle.Fill, FlowDirection = FlowDirection.RightToLeft };
        StyleButton(_copySdk, Color.FromArgb(225, 235, 243), ink);
        StyleButton(_saveSdk, Color.FromArgb(225, 235, 243), ink);
        reportButtons.Controls.AddRange([_copySdk, _saveSdk]);
        sdkLayout.Controls.Add(reportButtons, 0, 2);
        ((TableLayoutPanel)sdkGroup.Tag!).Controls.Add(sdkLayout, 0, 1);
        contentPanel.Controls.Add(sdkGroup);

        var footer = new Panel { Width = 810, Height = 104, BackColor = Color.White, Padding = new Padding(14), Margin = new Padding(0, 4, 0, 0) };
        var actionRow = new FlowLayoutPanel { Dock = DockStyle.Top, AutoSize = true, FlowDirection = FlowDirection.RightToLeft };
        StyleButton(_start, accent, Color.White);
        StyleButton(_stop, Color.FromArgb(253, 232, 232), Color.FromArgb(160, 45, 45));
        _start.Width = 150;
        _stop.Width = 130;
        actionRow.Controls.AddRange([_start, _stop]);
        footer.Controls.Add(actionRow);
        _status.Dock = DockStyle.Bottom;
        _status.Height = 36;
        _status.TextAlign = ContentAlignment.MiddleRight;
        _status.ForeColor = Color.FromArgb(75, 91, 108);
        _status.Padding = new Padding(4, 5, 4, 2);
        footer.Controls.Add(_status);
        contentPanel.Controls.Add(footer);\n\n        void FitCards()\n        {\n            var availableWidth = Math.Max(560, contentPanel.ClientSize.Width - SystemInformation.VerticalScrollBarWidth - 8);\n            foreach (Control item in contentPanel.Controls)\n            {\n                item.Width = availableWidth;\n                item.Anchor = AnchorStyles.Top | AnchorStyles.Left | AnchorStyles.Right;\n            }\n        }\n        contentPanel.SizeChanged += (_, _) => FitCards();\n        Shown += (_, _) => FitCards();
    }

    private static void StyleInput(Control input)
    {
        input.Font = new Font("Segoe UI", 10);
        input.BackColor = Color.White;
        input.ForeColor = Color.FromArgb(25, 38, 58);
        input.Margin = new Padding(4, 7, 4, 7);
        if (input is TextBox textBox) textBox.BorderStyle = BorderStyle.FixedSingle;
        if (input is TextBox || input is NumericUpDown) input.Height = 34;
    }

    private static void StyleButton(Button button, Color background, Color foreground)
    {
        button.AutoSize = false;
        button.Height = 38;
        button.MinimumSize = new Size(112, 38);
        button.Padding = new Padding(12, 4, 12, 4);
        button.Margin = new Padding(5, 6, 5, 6);
        button.FlatStyle = FlatStyle.Flat;
        button.FlatAppearance.BorderSize = 0;
        button.BackColor = background;
        button.ForeColor = foreground;
        button.Font = new Font("Segoe UI", 9.5f, FontStyle.Bold);
        button.Cursor = Cursors.Hand;
    }

    private static GroupBox CreateCard(string heading, string description)
    {
        var card = new GroupBox { Text = heading, Width = 810, AutoSize = true, Padding = new Padding(16, 18, 16, 14), Margin = new Padding(0, 0, 0, 14), BackColor = Color.White, ForeColor = Color.FromArgb(25, 38, 58), Font = new Font("Segoe UI", 10, FontStyle.Bold) };
        var inner = new TableLayoutPanel { Dock = DockStyle.Top, AutoSize = true, ColumnCount = 1, RowCount = 2, BackColor = Color.White, Padding = new Padding(4) };
        inner.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        inner.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        inner.Controls.Add(new Label { Text = description, AutoSize = true, ForeColor = Color.FromArgb(105, 120, 136), Font = new Font("Segoe UI", 8.5f), Padding = new Padding(3, 0, 3, 8) }, 0, 0);
        card.Controls.Add(inner);
        card.Tag = inner;
        return card;
    }

    private static TableLayoutPanel Grid()
    {
        var grid = new TableLayoutPanel { Dock = DockStyle.Top, AutoSize = true, ColumnCount = 2, RowCount = 1, Padding = new Padding(4) };
        grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 34));
        grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 66));
        return grid;
    }

    private static void AddField(TableLayoutPanel grid, string label, Control input)
    {
        var row = grid.RowCount++;
        grid.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        grid.Controls.Add(new Label { Text = label, AutoSize = true, Anchor = AnchorStyles.Right, Padding = new Padding(4, 8, 4, 4) }, 0, row);
        input.Dock = DockStyle.Top;
        input.Margin = new Padding(4, 5, 4, 5);
        grid.Controls.Add(input, 1, row);
    }

    private void LoadSettings()
    {
        try
        {
            if (File.Exists(_configPath))
            {
                var config = JsonSerializer.Deserialize<AgentUiConfig>(File.ReadAllText(_configPath));
                if (config is not null)
                {
                    _server.Text = config.ApiBaseUrl;
                    if (!string.IsNullOrWhiteSpace(config.TokenProtected))
                    {
                        var clear = ProtectedData.Unprotect(Convert.FromBase64String(config.TokenProtected), null, DataProtectionScope.CurrentUser);
                        _token.Text = Encoding.UTF8.GetString(clear);
                    }
                }
            }
            if (File.Exists(_uiSettingsPath))
            {
                var settings = JsonSerializer.Deserialize<LocalUiSettings>(File.ReadAllText(_uiSettingsPath));
                if (settings is not null)
                {
                    _host.Text = settings.Host;
                    _port.Value = Math.Clamp(settings.Port, 1, 65535);
                }
            }
            _status.Text = "تنظیمات بارگذاری شد. کلید اتصال با حساب ویندوز فعلی رمزگذاری شده است.";
        }
        catch (Exception ex) { _status.Text = "خواندن تنظیمات انجام نشد: " + ex.Message; }
    }

    private async Task SaveSettingsAsync()
    {
        try
        {
            var url = _server.Text.Trim().TrimEnd('/');
            if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
                throw new InvalidOperationException("آدرس سرور باید معتبر و با HTTPS باشد.");
            if (!System.Text.RegularExpressions.Regex.IsMatch(_token.Text.Trim(), "^[a-f0-9]{64}$"))
                throw new InvalidOperationException("کلید Agent باید دقیقاً ۶۴ کاراکتر هگزادسیمال باشد.");
            var encrypted = ProtectedData.Protect(Encoding.UTF8.GetBytes(_token.Text.Trim()), null, DataProtectionScope.CurrentUser);
            var config = new AgentUiConfig { ApiBaseUrl = url, TokenProtected = Convert.ToBase64String(encrypted) };
            await File.WriteAllTextAsync(_configPath, JsonSerializer.Serialize(config, new JsonSerializerOptions { WriteIndented = true }));
            var local = new LocalUiSettings { Host = _host.Text.Trim(), Port = (int)_port.Value };
            await File.WriteAllTextAsync(_uiSettingsPath, JsonSerializer.Serialize(local, new JsonSerializerOptions { WriteIndented = true }));
            _status.Text = "تنظیمات ذخیره شد. کلید با DPAPI ویندوز و مخصوص همین حساب کاربری رمزگذاری شده است.";
        }
        catch (Exception ex) { _status.Text = "ذخیره انجام نشد: " + ex.Message; }
    }

    private async Task TestServerAsync()
    {
        _testServer.Enabled = false;
        try
        {
            var url = _server.Text.Trim().TrimEnd('/');
            if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
                throw new InvalidOperationException("آدرس HTTPS معتبر وارد کنید.");
            using var client = new HttpClient { Timeout = TimeSpan.FromSeconds(8) };
            using var response = await client.GetAsync(url + "/api/v1/health");
            response.EnsureSuccessStatusCode();
            _status.Text = "سرور تجاری پرشیا کدر پاسخ می‌دهد. برای اتصال Agent، کلید را ذخیره و Agent را اجرا کنید.";
        }
        catch (Exception ex) { _status.Text = "تست سرور ناموفق بود: " + ex.Message; }
        finally { _testServer.Enabled = true; }
    }

    private async Task TestTerminalAsync()
    {
        _testTerminal.Enabled = false;
        try
        {
            if (!System.Net.IPAddress.TryParse(_host.Text.Trim(), out var ip) || !IsPrivate(ip))
                throw new InvalidOperationException("IP باید یک نشانی معتبر در شبکه خصوصی باشد.");
            using var tcp = new TcpClient(ip.AddressFamily);
            using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(3));
            await tcp.ConnectAsync(ip, (int)_port.Value, timeout.Token);
            _status.Text = $"اتصال TCP به {_host.Text}:{_port.Value} برقرار شد. این نتیجه فقط دسترسی شبکه را تأیید می‌کند، نه پروتکل پرداخت را.";
        }
        catch (Exception ex) { _status.Text = "تست شبکه کارتخوان ناموفق بود: " + ex.Message; }
        finally { _testTerminal.Enabled = true; }
    }

    private static bool IsPrivate(System.Net.IPAddress ip)
    {
        if (ip.AddressFamily != AddressFamily.InterNetwork) return ip.IsIPv6UniqueLocal || ip.IsIPv6LinkLocal;
        var b = ip.GetAddressBytes();
        return b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) || (b[0] == 192 && b[1] == 168) || (b[0] == 169 && b[1] == 254);
    }

    private async Task InspectSdkAsync()
    {
        _inspectSdk.Enabled = false;
        _sdkOutput.Text = "در حال بررسی فایل‌های SDK...";
        try
        {
            var bridge = Path.Combine(AppContext.BaseDirectory, "drivers", "Ssp1126Bridge.exe");
            if (!File.Exists(bridge)) throw new FileNotFoundException("پل بررسی SDK در پوشه drivers پیدا نشد.", bridge);
            var start = new ProcessStartInfo(bridge, "inspect")
            {
                WorkingDirectory = Path.GetDirectoryName(bridge)!,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                StandardOutputEncoding = Encoding.UTF8,
                StandardErrorEncoding = Encoding.UTF8
            };
            using var process = Process.Start(start) ?? throw new InvalidOperationException("اجرای ابزار بررسی SDK شروع نشد.");
            var stdoutTask = process.StandardOutput.ReadToEndAsync();
            var stderrTask = process.StandardError.ReadToEndAsync();
            await process.WaitForExitAsync();
            var stdout = await stdoutTask;
            var stderr = await stderrTask;
            _sdkOutput.Text = (stdout + Environment.NewLine + stderr).Trim();
            _copySdk.Enabled = _sdkOutput.Text.Length > 0;
            _saveSdk.Enabled = _sdkOutput.Text.Length > 0;
            if (process.ExitCode != 0) _status.Text = "بررسی SDK کامل نشد. خروجی خطا را در بخش بررسی SDK ببینید.";
            else _status.Text = "اطلاعات SDK استخراج شد. خروجی را برای تکمیل اتصال SSP1126 ارسال کنید؛ هیچ تراکنش مالی انجام نشده است.";
        }
        catch (Exception ex)
        {
            _sdkOutput.Text = ex.ToString();
            _status.Text = "اجرای بررسی SDK ناموفق بود.";
        }
        finally { _inspectSdk.Enabled = true; }
    }

    private async Task TestSdkConnectionAsync()
    {
        _testSdkConnection.Enabled = false;
        _sdkOutput.Text = "در حال اجرای ConnectionTest از طریق SDK رسمی؛ تراکنش خرید اجرا نمی‌شود...";
        try
        {
            if (!System.Net.IPAddress.TryParse(_host.Text.Trim(), out var ip) ||
                ip.AddressFamily != AddressFamily.InterNetwork || !IsPrivate(ip))
                throw new InvalidOperationException("برای تست SDK یک IPv4 خصوصی معتبر وارد کنید.");
            var bridge = Path.Combine(AppContext.BaseDirectory, "drivers", "Ssp1126Bridge.exe");
            if (!File.Exists(bridge)) throw new FileNotFoundException("ابزار SDK در پوشه drivers پیدا نشد.", bridge);
            var start = new ProcessStartInfo(bridge)
            {
                WorkingDirectory = Path.GetDirectoryName(bridge)!,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                StandardOutputEncoding = Encoding.UTF8,
                StandardErrorEncoding = Encoding.UTF8
            };
            start.ArgumentList.Add("connection-test");
            start.ArgumentList.Add(ip.ToString());
            using var process = Process.Start(start) ?? throw new InvalidOperationException("اجرای تست SDK شروع نشد.");
            var stdoutTask = process.StandardOutput.ReadToEndAsync();
            var stderrTask = process.StandardError.ReadToEndAsync();
            await process.WaitForExitAsync();
            var stdout = await stdoutTask;
            var stderr = await stderrTask;
            _sdkOutput.Text = (stdout + Environment.NewLine + stderr).Trim();
            _status.Text = process.ExitCode == 0
                ? "تست ارتباط SDK پایان یافت. نتیجه را بررسی کنید؛ هیچ خرید یا پرداختی ارسال نشده است."
                : "تست ارتباط SDK ناموفق بود. خروجی خطا در گزارش نمایش داده شده است.";
        }
        catch (Exception ex)
        {
            _sdkOutput.Text = ex.ToString();
            _status.Text = "اجرای تست ارتباط SDK ناموفق بود.";
        }
        finally { _testSdkConnection.Enabled = true; }
    }

    private void CopySdkReport()
    {
        if (string.IsNullOrWhiteSpace(_sdkOutput.Text)) return;
        try { Clipboard.SetText(_sdkOutput.Text); _status.Text = "گزارش SDK کپی شد؛ آن را در گفتگو ارسال کنید."; }
        catch (Exception ex) { _status.Text = "کپی گزارش انجام نشد: " + ex.Message; }
    }

    private void SaveSdkReport()
    {
        if (string.IsNullOrWhiteSpace(_sdkOutput.Text)) return;
        using var dialog = new SaveFileDialog { Filter = "Text report (*.txt)|*.txt", FileName = "ssp1126-sdk-report.txt", Title = "ذخیره گزارش SDK" };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;
        try { File.WriteAllText(dialog.FileName, _sdkOutput.Text, new UTF8Encoding(true)); _status.Text = "گزارش SDK ذخیره شد."; }
        catch (Exception ex) { _status.Text = "ذخیره گزارش انجام نشد: " + ex.Message; }
    }

    private void StartAgent()
    {
        try
        {
            if (!File.Exists(_configPath)) throw new InvalidOperationException("ابتدا تنظیمات را ذخیره کنید.");
            if (_agent is { HasExited: false }) { _status.Text = "Agent در حال اجراست."; return; }
            var exe = Path.Combine(AppContext.BaseDirectory, "PersiaCoder.TerminalAgent.exe");
            if (!File.Exists(exe)) throw new FileNotFoundException("فایل PersiaCoder.TerminalAgent.exe کنار برنامه تنظیمات پیدا نشد.");
            _agent = Process.Start(new ProcessStartInfo(exe) { WorkingDirectory = AppContext.BaseDirectory, UseShellExecute = false, CreateNoWindow = true, WindowStyle = ProcessWindowStyle.Hidden });
            _status.Text = "Agent اجرا شد. وضعیت سلامت محلی: http://127.0.0.1:17845/health";
            RefreshAgentState();
        }
        catch (Exception ex) { _status.Text = "اجرای Agent انجام نشد: " + ex.Message; }
    }

    private void StopAgent()
    {
        try { if (_agent is { HasExited: false }) _agent.Kill(true); _status.Text = "درخواست توقف Agent ارسال شد."; }
        catch (Exception ex) { _status.Text = "توقف Agent انجام نشد: " + ex.Message; }
        RefreshAgentState();
    }

    private void RefreshAgentState()
    {
        var running = _agent is { HasExited: false };
        _start.Enabled = !running;
        _stop.Enabled = running;
        if (_agent is { HasExited: true }) _status.Text = "Agent متوقف شده است. در صورت نیاز گزارش خطا را بررسی کنید.";
    }
}

internal sealed class AgentUiConfig
{
    [JsonPropertyName("api_base_url")] public string ApiBaseUrl { get; set; } = "";
    [JsonPropertyName("token_protected")] public string TokenProtected { get; set; } = "";
}
internal sealed class LocalUiSettings
{
    [JsonPropertyName("host")] public string Host { get; set; } = "192.168.1.100";
    [JsonPropertyName("port")] public int Port { get; set; } = 1197;
}
