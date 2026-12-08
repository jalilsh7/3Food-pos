# Run this script as Administrator from the extracted Agent package.
$ErrorActionPreference = 'Stop'
$serviceName = '3FoodTerminalAgent'
$installDir = Join-Path $env:ProgramFiles '3Food\TerminalAgent'
$dataDir = Join-Path $env:ProgramData '3Food\TerminalAgent'
$sourceDir = Split-Path -Parent $MyInvocation.MyCommand.Path

if (-not ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Right-click Install-Agent.ps1 and choose Run with PowerShell as Administrator.'
}
if (-not (Test-Path (Join-Path $sourceDir '3Food.TerminalAgent.exe')) -or
    -not (Test-Path (Join-Path $sourceDir '3Food.TerminalAgent.ServiceHost.exe'))) {
    throw 'Agent package is incomplete. Extract the complete ZIP before running this installer.'
}

$existing = Get-Service -Name $serviceName -ErrorAction SilentlyContinue
if ($existing) {
    if ($existing.Status -ne 'Stopped') { Stop-Service -Name $serviceName -Force; $existing.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(20)) }
    & sc.exe delete $serviceName | Out-Null
    Start-Sleep -Seconds 2
}
$manualAgent = Get-Process -Name '3Food.TerminalAgent' -ErrorAction SilentlyContinue
if ($manualAgent) {
    throw 'The manually started Agent is still running. Return to its CMD window, press Ctrl+C, confirm it stops, then run this installer again.'
}
New-Item -ItemType Directory -Force -Path $installDir,$dataDir | Out-Null
Get-ChildItem -LiteralPath $sourceDir -Force | Where-Object { $_.Name -notin @('Install-Agent.ps1','Configure-Agent.ps1','Uninstall-Agent.ps1') } |
    ForEach-Object {
        if ($_.PSIsContainer) {
            $targetDirectory = Join-Path $installDir $_.Name
            New-Item -ItemType Directory -Force -Path $targetDirectory | Out-Null
            Copy-Item -LiteralPath (Join-Path $_.FullName '*') -Destination $targetDirectory -Recurse -Force
        } else {
            Copy-Item -LiteralPath $_.FullName -Destination $installDir -Force
        }
    }

# Restrict the credential store to LocalSystem and local Administrators.
$acl = New-Object System.Security.AccessControl.DirectorySecurity
$acl.SetAccessRuleProtection($true,$false)
$system = New-Object System.Security.Principal.NTAccount('SYSTEM')
$admins = New-Object System.Security.Principal.NTAccount('BUILTIN','Administrators')
$inherit = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit'
$prop = [System.Security.AccessControl.PropagationFlags]::None
$full = [System.Security.AccessControl.FileSystemRights]::FullControl
$allow = [System.Security.AccessControl.AccessControlType]::Allow
$acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($system,$full,$inherit,$prop,$allow)))
$acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($admins,$full,$inherit,$prop,$allow)))
Set-Acl -LiteralPath $dataDir -AclObject $acl

& (Join-Path $sourceDir 'Configure-Agent.ps1') -DataDirectory $dataDir
if (-not (Test-Path (Join-Path $dataDir 'agent.dat'))) { throw 'Configuration was not saved; service was not installed.' }

$serviceExe = Join-Path $installDir '3Food.TerminalAgent.ServiceHost.exe'
& sc.exe create $serviceName binPath= ('"' + $serviceExe + '"') start= auto obj= LocalSystem DisplayName= '3Food POS Terminal Agent' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Windows service creation failed.' }
& sc.exe description $serviceName 'Runs the 3Food POS terminal agent in the background.' | Out-Null
& sc.exe failure $serviceName reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null
Start-Service -Name $serviceName
Write-Host '3Food Agent installed and started. No CMD window is needed.' -ForegroundColor Green
Write-Host 'Health check: http://127.0.0.1:17845/health'
