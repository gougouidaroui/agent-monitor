#Requires -RunAsAdministrator
<#
.SYNOPSIS
  Remove the LanMonAgent Windows Service. Pass -Purge to also delete C:\ProgramData\LanMonAgent.
#>
param(
    [switch]$Purge
)

$ErrorActionPreference = "Stop"
$ServiceName = "LanMonAgent"
$InstallDir  = "C:\Program Files\LanMonAgent"
$DataDir     = "C:\ProgramData\LanMonAgent"
$VenvPy      = Join-Path $InstallDir "venv\Scripts\python.exe"

$Existing = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($Existing) {
    if ($Existing.Status -ne "Stopped") {
        Stop-Service -Name $ServiceName -Force
        $Existing.WaitForStatus("Stopped", [TimeSpan]::FromSeconds(15))
    }
    if (Test-Path $VenvPy) {
        & $VenvPy -m lanmon_agent.win_service remove
    } else {
        & sc.exe delete $ServiceName | Out-Null
    }
}

if (Test-Path $InstallDir) {
    Remove-Item -Recurse -Force $InstallDir
}
if ($Purge -and (Test-Path $DataDir)) {
    Remove-Item -Recurse -Force $DataDir
}

Write-Host "LanMonAgent removed (Purge=$Purge)"
