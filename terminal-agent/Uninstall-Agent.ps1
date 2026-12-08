$ErrorActionPreference = 'Stop'
$serviceName = '3FoodTerminalAgent'
$service = Get-Service -Name $serviceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne 'Stopped') { Stop-Service -Name $serviceName -Force }
    & sc.exe delete $serviceName | Out-Null
}
Write-Host 'Service removed. Secure credentials and driver files were kept.' -ForegroundColor Yellow
Write-Host 'To remove them manually, delete %ProgramData%\3Food\TerminalAgent and %ProgramFiles%\3Food\TerminalAgent after confirming they are no longer needed.'
