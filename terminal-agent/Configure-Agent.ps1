param([Parameter(Mandatory=$true)][string]$DataDirectory)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
Add-Type -AssemblyName System.Security
[System.Windows.Forms.Application]::EnableVisualStyles()

$form = New-Object System.Windows.Forms.Form
$form.Text = 'تنظیم Agent صندوق 3Food'
$form.Size = New-Object System.Drawing.Size(520,300)
$form.StartPosition = 'CenterScreen'
$form.RightToLeft = 'Yes'
$form.RightToLeftLayout = $true
$form.FormBorderStyle = 'FixedDialog'
$form.MaximizeBox = $false

$siteLabel = New-Object System.Windows.Forms.Label
$siteLabel.Text = 'آدرس سایت'
$siteLabel.Location = New-Object System.Drawing.Point(25,25)
$siteLabel.Size = New-Object System.Drawing.Size(450,24)
$form.Controls.Add($siteLabel)
$site = New-Object System.Windows.Forms.TextBox
$site.Text = 'https://pos.3food.ir/'
$site.Location = New-Object System.Drawing.Point(25,52)
$site.Size = New-Object System.Drawing.Size(450,28)
$site.RightToLeft = 'No'
$form.Controls.Add($site)

$tokenLabel = New-Object System.Windows.Forms.Label
$tokenLabel.Text = 'توکن یک‌بارنمایش Agent'
$tokenLabel.Location = New-Object System.Drawing.Point(25,95)
$tokenLabel.Size = New-Object System.Drawing.Size(450,24)
$form.Controls.Add($tokenLabel)
$token = New-Object System.Windows.Forms.TextBox
$token.Location = New-Object System.Drawing.Point(25,122)
$token.Size = New-Object System.Drawing.Size(450,28)
$token.UseSystemPasswordChar = $true
$token.RightToLeft = 'No'
$form.Controls.Add($token)

$hint = New-Object System.Windows.Forms.Label
$hint.Text = 'توکن به‌صورت رمزگذاری‌شده در ویندوز ذخیره می‌شود و در فایل متنی قرار نمی‌گیرد.'
$hint.Location = New-Object System.Drawing.Point(25,160)
$hint.Size = New-Object System.Drawing.Size(450,42)
$form.Controls.Add($hint)

$save = New-Object System.Windows.Forms.Button
$save.Text = 'ذخیره امن و ادامه نصب'
$save.Location = New-Object System.Drawing.Point(285,210)
$save.Size = New-Object System.Drawing.Size(190,34)
$save.DialogResult = [System.Windows.Forms.DialogResult]::OK
$form.Controls.Add($save)
$cancel = New-Object System.Windows.Forms.Button
$cancel.Text = 'انصراف'
$cancel.Location = New-Object System.Drawing.Point(175,210)
$cancel.Size = New-Object System.Drawing.Size(95,34)
$cancel.DialogResult = [System.Windows.Forms.DialogResult]::Cancel
$form.Controls.Add($cancel)
$form.AcceptButton = $save
$form.CancelButton = $cancel

if ($form.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK) { exit 1 }
$uri = $null
if (-not [Uri]::TryCreate($site.Text.Trim(),[UriKind]::Absolute,[ref]$uri) -or $uri.Scheme -ne 'https') {
    [System.Windows.Forms.MessageBox]::Show('آدرس سایت باید با https شروع شود.','خطا') | Out-Null
    exit 1
}
$secret = $token.Text.Trim()
if ($secret -notmatch '^[a-fA-F0-9]{64}$') {
    [System.Windows.Forms.MessageBox]::Show('توکن واردشده معتبر نیست. توکن ۶۴ کاراکتری را بررسی کن.','خطا') | Out-Null
    exit 1
}
$payload = @{ ApiBaseUrl = $uri.AbsoluteUri; Token = $secret } | ConvertTo-Json -Compress
$plain = [Text.Encoding]::UTF8.GetBytes($payload)
$entropy = [Text.Encoding]::UTF8.GetBytes('3Food.TerminalAgent.v1')
$protected = [Security.Cryptography.ProtectedData]::Protect($plain,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
New-Item -ItemType Directory -Force -Path $DataDirectory | Out-Null
[IO.File]::WriteAllBytes((Join-Path $DataDirectory 'agent.dat'),$protected)
[Array]::Clear($plain,0,$plain.Length)
$token.Clear()
$form.Dispose()
