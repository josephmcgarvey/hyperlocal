# Hyperlocal agent installer for Windows.
#
# Served by the control plane, which substitutes its own URL below:
#
#   irm __SERVER_URL__/install.ps1 | iex
#
# With no token it prints a short code to type into the panel. To join without
# anyone at a keyboard, set a token first, because a piped script takes no
# arguments:
#
#   $env:HYPERLOCAL_TOKEN = 'hl_YOURTOKEN'; irm __SERVER_URL__/install.ps1 | iex
#
# Run from an elevated PowerShell: it installs a machine-wide scheduled task.

$ErrorActionPreference = 'Stop'

$Server     = '__SERVER_URL__'
$Token      = $env:HYPERLOCAL_TOKEN
$SshUser    = if ($env:HYPERLOCAL_SSH_USER) { $env:HYPERLOCAL_SSH_USER } else { $env:USERNAME }
$Interface  = if ($env:HYPERLOCAL_INTERFACE) { $env:HYPERLOCAL_INTERFACE } else { 'wg0' }
$InstallDir = Join-Path $env:ProgramFiles 'Hyperlocal Agent'
$StateDir   = Join-Path $env:ProgramData 'hyperlocal-agent'
$TaskName   = 'HyperlocalAgent'
$Binary     = Join-Path $InstallDir 'hyperlocal-agent.exe'

function Say { param($m) Write-Host "==> $m" }

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object Security.Principal.WindowsPrincipal($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this from an elevated PowerShell: it installs a machine-wide service.'
}

$arch = if ($env:PROCESSOR_ARCHITECTURE -eq 'ARM64') { 'arm64' } else { 'amd64' }
Say "Installing the Hyperlocal agent for windows-$arch"

# ---------------------------------------------------------------------------
# WireGuard
# ---------------------------------------------------------------------------
#
# WireGuard for Windows supplies the signed kernel driver plus wireguard.exe and
# wg.exe, both of which the agent drives. There is no way to tunnel without it.

$wgDir = Join-Path $env:ProgramFiles 'WireGuard'

if (-not (Get-Command wg.exe -ErrorAction SilentlyContinue)) {
    if (Test-Path (Join-Path $wgDir 'wg.exe')) {
        Say 'Adding WireGuard to the system PATH'
        $machinePath = [Environment]::GetEnvironmentVariable('Path', 'Machine')
        [Environment]::SetEnvironmentVariable('Path', "$machinePath;$wgDir", 'Machine')
        $env:Path = "$env:Path;$wgDir"
    }
    elseif (Get-Command winget -ErrorAction SilentlyContinue) {
        Say 'Installing WireGuard via winget'
        winget install --id WireGuard.WireGuard --silent --accept-package-agreements --accept-source-agreements
        $env:Path = "$env:Path;$wgDir"
    }
    else {
        throw "WireGuard for Windows is required. Install it from https://www.wireguard.com/install/ and run this again."
    }
}

# ---------------------------------------------------------------------------
# The binary
# ---------------------------------------------------------------------------

# Windows holds a lock on a running executable, so an upgrade cannot simply
# write over it — the download fails with a file-in-use error partway through.
# Anything already running is stopped first. Linux needs no equivalent: writing
# a new inode leaves the running process on the old one.

if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
    Say 'Stopping the running agent'
    Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
}

Get-Process -Name 'hyperlocal-agent' -ErrorAction SilentlyContinue |
    Stop-Process -Force -ErrorAction SilentlyContinue

Say "Downloading the agent from $Server"

New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null

$url = "$Server/agent/download/windows-$arch"
if ($Token) { $url = "$url`?token=$Token" }

try {
    Invoke-WebRequest -Uri $url -OutFile $Binary -UseBasicParsing
}
catch {
    throw "Could not download the agent from $Server. ($_)"
}

Unblock-File $Binary

# The state directory holds this device's private key, so it is restricted to
# SYSTEM and Administrators — inheritance from ProgramData is not enough.
New-Item -ItemType Directory -Force -Path $StateDir | Out-Null
$acl = Get-Acl $StateDir
$acl.SetAccessRuleProtection($true, $false)
foreach ($who in 'SYSTEM', 'Administrators') {
    $acl.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule(
        $who, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')))
}
Set-Acl -Path $StateDir -AclObject $acl

# ---------------------------------------------------------------------------
# Enrol
# ---------------------------------------------------------------------------

if ($Token) {
    Say "Enrolling with $Server"
    & $Binary enroll --server $Server --token $Token --ssh-user $SshUser --state-dir $StateDir
    if ($LASTEXITCODE -ne 0) { throw 'Enrollment failed.' }
}
elseif (Test-Path (Join-Path $StateDir 'state.json')) {
    Say "Already enrolled, keeping this device's identity"
}
else {
    # No token and no identity: ask to be let in instead. The agent prints a
    # short code to type into the panel, so nothing secret is copied here.
    & $Binary activate --server $Server --ssh-user $SshUser --state-dir $StateDir
    if ($LASTEXITCODE -ne 0) { throw 'Activation failed.' }
}

# ---------------------------------------------------------------------------
# Service
# ---------------------------------------------------------------------------
#
# A scheduled task rather than a Windows service: a service must implement the
# Service Control Manager protocol, and a startup task run as SYSTEM is
# privileged, automatic and restarted on failure without that dependency.

Say 'Registering the startup task'

$arguments = "run --apply --interval 1m --interface $Interface --state-dir `"$StateDir`""

$action    = New-ScheduledTaskAction -Execute $Binary -Argument $arguments
$trigger   = New-ScheduledTaskTrigger -AtStartup
$principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1) -ExecutionTimeLimit ([TimeSpan]::Zero)

Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings -Force | Out-Null

Start-ScheduledTask -TaskName $TaskName

Write-Host ''
Say 'Installed.'
& $Binary status --state-dir $StateDir
