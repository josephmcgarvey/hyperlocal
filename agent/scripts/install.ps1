<#
.SYNOPSIS
    Install the hyperlocal agent on Windows, enrol it, and run it at boot.

.DESCRIPTION
    Run from an elevated PowerShell prompt:

        .\install.ps1 -Server https://control.example -Token hl_...

    Requires WireGuard for Windows, which provides the signed kernel driver
    plus wireguard.exe and wg.exe. Download it from https://www.wireguard.com/install/
    if it is not already present.

    The agent is registered as a scheduled task running as SYSTEM at startup,
    rather than a Windows service. A service would need the agent to implement
    the Service Control Manager protocol; the scheduled task achieves the same
    result — privileged, automatic, restarted on failure — without it.

.PARAMETER Server
    Control plane base URL.

.PARAMETER Token
    Enrollment token. Omit if this device is already enrolled.

.PARAMETER SshUser
    SSH user to advertise for copyable commands. Defaults to the current user.

.PARAMETER TunnelName
    WireGuard tunnel name. Defaults to "hyperlocal".

.PARAMETER Binary
    Path to hyperlocal-agent.exe. Defaults to one beside this script.
#>

[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$Server,
    [string]$Token,
    [string]$SshUser = $env:USERNAME,
    [string]$TunnelName = 'hyperlocal',
    [string]$Binary
)

$ErrorActionPreference = 'Stop'

$InstallDir = Join-Path $env:ProgramFiles 'Hyperlocal Agent'
$StateDir = Join-Path $env:ProgramData 'hyperlocal-agent'
$TaskName = 'HyperlocalAgent'

function Assert-Administrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)

    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'This must run from an elevated PowerShell prompt: it installs a service and configures a network adapter.'
    }
}

function Resolve-Binary {
    if ($Binary) { return (Resolve-Path $Binary).Path }

    foreach ($candidate in @(
        (Join-Path $PSScriptRoot 'hyperlocal-agent.exe'),
        (Join-Path $PSScriptRoot '..\..\bin\hyperlocal-agent.exe'),
        '.\hyperlocal-agent.exe'
    )) {
        if (Test-Path $candidate) { return (Resolve-Path $candidate).Path }
    }

    throw 'Could not find hyperlocal-agent.exe. Pass -Binary <path>.'
}

Assert-Administrator

Write-Host '==> Checking prerequisites'

# The agent drives these; without them it cannot create or configure a tunnel.
foreach ($tool in @('wireguard.exe', 'wg.exe')) {
    if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) {
        throw "$tool was not found. Install WireGuard for Windows from https://www.wireguard.com/install/ and make sure it is on PATH (usually C:\Program Files\WireGuard)."
    }
}

$source = Resolve-Binary

Write-Host "==> Installing to $InstallDir"
New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null
$destination = Join-Path $InstallDir 'hyperlocal-agent.exe'
Copy-Item -Path $source -Destination $destination -Force

Write-Host "==> Preparing $StateDir"
New-Item -ItemType Directory -Force -Path $StateDir | Out-Null

# The state file holds the WireGuard private key and the bearer credential, so
# only SYSTEM and Administrators should be able to read it.
$acl = Get-Acl $StateDir
$acl.SetAccessRuleProtection($true, $false)
$acl.Access | ForEach-Object { $acl.RemoveAccessRule($_) | Out-Null }

foreach ($account in @('NT AUTHORITY\SYSTEM', 'BUILTIN\Administrators')) {
    $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule(
        $account, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
    ))) | Out-Null
}

Set-Acl -Path $StateDir -AclObject $acl

if ($Token) {
    Write-Host '==> Enrolling'
    & $destination enroll --server $Server --token $Token --ssh-user $SshUser --state-dir $StateDir
    if ($LASTEXITCODE -ne 0) { throw 'Enrollment failed.' }
} else {
    Write-Host '==> No token given, assuming this device is already enrolled'
}

Write-Host '==> Registering the startup task'

# run, not sync: a relayed peer needs the agent resident, because the agent is
# what proxies its packets.
$arguments = "run --apply --interval 1m --interface $TunnelName --state-dir `"$StateDir`""

$action = New-ScheduledTaskAction -Execute $destination -Argument $arguments
$trigger = New-ScheduledTaskTrigger -AtStartup
$principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest

$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1) `
    -ExecutionTimeLimit ([TimeSpan]::Zero)

Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings -Force | Out-Null

Start-ScheduledTask -TaskName $TaskName

Write-Host ''
Write-Host 'Installed. This device''s address and status:'
& $destination status --state-dir $StateDir

Write-Host ''
Write-Host 'Approve it in the admin panel if it is still pending, then:'
Write-Host "  Get-ScheduledTask -TaskName $TaskName"
Write-Host '  wg show'
Write-Host ''
Write-Host 'Note: Windows enforces the inbound half of your ACL policy. Outbound'
Write-Host 'narrowing is not applied here — see docs/install.md.'
