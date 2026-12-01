#Requires -RunAsAdministrator
<#
.SYNOPSIS
  Install or upgrade lanmon-agent as a native Windows Service on a target Windows host.
.EXAMPLE
  .\install.ps1 -ServerUrl "https://monitor.lan:8443" -Token "enr_..." -CaFile ".\ca.crt"
#>
param(
    [string]$ServerUrl = "",
    [string]$Token = "",
    [string]$CaFile = "",
    [string]$Wheel = "",
    [string]$PythonExe = "python"
)

$ErrorActionPreference = "Stop"

$InstallDir = "C:\Program Files\LanMonAgent"
$VenvDir    = Join-Path $InstallDir "venv"
$DataDir    = "C:\ProgramData\LanMonAgent"
$ConfigPath = Join-Path $DataDir "agent.toml"
$ServiceName = "LanMonAgent"

$Src = if ($Wheel) { $Wheel } else { (Resolve-Path (Join-Path $PSScriptRoot "..\..")).Path }

New-Item -ItemType Directory -Force -Path $InstallDir, $DataDir | Out-Null

# Lock down DataDir ACL (SYSTEM and Administrators only) so identity.json and client.key stay private
& icacls $DataDir /inheritance:r /grant:r "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" | Out-Null

if (-not (Test-Path $VenvDir)) {
    & $PythonExe -m venv $VenvDir
}
$VenvPy = Join-Path $VenvDir "Scripts\python.exe"
$AgentExe = Join-Path $VenvDir "Scripts\lanmon-agent.exe"

& $VenvPy -m pip install --upgrade --no-cache-dir $Src

if ($CaFile) {
    Copy-Item -Force $CaFile (Join-Path $DataDir "ca.crt")
}

if (-not (Test-Path $ConfigPath)) {
    if (-not $ServerUrl) {
        throw "-ServerUrl is required on first install."
    }
    $CaLine = if (Test-Path (Join-Path $DataDir "ca.crt")) { 'ca_file = "ca.crt"' } else { "" }
    @"
server_url = "$ServerUrl"
enrollment_token = "$Token"
data_dir = "data"
sample_interval = 10
default_interval = 30
$CaLine
request_cert = "auto"
log_level = "INFO"
"@ | Set-Content -Encoding UTF8 $ConfigPath
}

if ($Token -and -not (Test-Path (Join-Path $DataDir "data\identity.json"))) {
    & $AgentExe --config $ConfigPath enroll
    (Get-Content $ConfigPath) -replace '^enrollment_token = .*', 'enrollment_token = ""' | Set-Content -Encoding UTF8 $ConfigPath
}

& $AgentExe --config $ConfigPath check-config

# Stop existing service if upgrading
$Existing = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($Existing -and $Existing.Status -ne "Stopped") {
    Stop-Service -Name $ServiceName -Force
    $Existing.WaitForStatus("Stopped", [TimeSpan]::FromSeconds(15))
}

if (-not $Existing) {
    & $VenvPy -m lanmon_agent.win_service --startup=auto install
}

# Store config path in service Parameters key and enable automatic crash recovery
$ParamKey = "HKLM:\SYSTEM\CurrentControlSet\Services\$ServiceName\Parameters"
New-Item -Path $ParamKey -Force | Out-Null
Set-ItemProperty -Path $ParamKey -Name "ConfigPath" -Value $ConfigPath

& sc.exe failure $ServiceName reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null
Start-Service -Name $ServiceName
Get-Service -Name $ServiceName
