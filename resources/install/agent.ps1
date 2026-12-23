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

function Say  { param($m) Write-Host "==> $m" }
function Warn { param($m) Write-Warning $m }

# Put a new binary where the old one is, even if the old one is still held.
#
# Windows will rename a file that is open — including one it is executing —
# but will not overwrite or delete it. Moving the old binary aside therefore
# succeeds whatever still has hold of it, where overwriting in place fails
# with a file-already-exists error naming a path the installer had every
# reason to think was free.
#
# It is moved rather than deleted so the step can be undone: deleting first
# and then failing to move would leave the machine with no agent at all, which
# is worse than an upgrade that did not happen.
function Install-Binary {
    param([string] $From, [string] $To)

    $retired = "$To.previous"

    Remove-Item $retired -Force -ErrorAction SilentlyContinue

    if (Test-Path $To) {
        Move-Item -Path $To -Destination $retired -Force
    }

    try {
        Move-Item -Path $From -Destination $To -Force
    }
    catch {
        if (Test-Path $retired) {
            Move-Item -Path $retired -Destination $To -Force -ErrorAction SilentlyContinue
        }

        throw
    }

    # Best effort: the old agent may not have let go yet, and a stale copy
    # beside the real one is harmless. The next install clears it.
    Remove-Item $retired -Force -ErrorAction SilentlyContinue
}

# PowerShell 7.4 turns a non-zero exit from a native command into a terminating
# error while $ErrorActionPreference is Stop. That would abort this script at the
# first `& $Staged ...` that reports something through its exit status, before the
# explicit checks below could say anything useful. Those checks are the intended
# error handling.
$PSNativeCommandUseErrorActionPreference = $false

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
#
# Windows holds a lock on a running executable, so an upgrade cannot simply
# write over it — the download fails with a file-in-use error partway through.
# Anything already running has to be stopped first. Linux needs no equivalent:
# writing a new inode leaves the running process on the old one.
#
# That stop is the point after which a failure stops being harmless. The tunnel
# is its own Windows service and keeps running perfectly without the agent, so
# an install that gives up after the stop leaves a machine that is reachable,
# looks healthy, and never heartbeats again — the least visible way this can
# break. So the work is ordered to keep the agent running through everything
# that can fail: the download and the enrollment both happen while the old
# agent is still up, from a binary parked beside the real one. Only the file
# swap and the task registration run with it stopped, and if even those fail,
# whatever was running is put back.

$Staged = Join-Path $InstallDir 'hyperlocal-agent.new.exe'

Say "Downloading the agent from $Server"

New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null

$url = "$Server/agent/download/windows-$arch"
if ($Token) { $url = "$url`?token=$Token" }

try {
    Invoke-WebRequest -Uri $url -OutFile $Staged -UseBasicParsing
}
catch {
    throw "Could not download the agent from $Server. ($_)"
}

# Refuse anything that is not a Windows program. A misconfigured download once
# handed back GitHub's JSON description of the file instead of the file.
$magic = [System.IO.File]::ReadAllBytes($Staged) | Select-Object -First 2
if ($magic.Count -lt 2 -or $magic[0] -ne 0x4D -or $magic[1] -ne 0x5A) {
    Remove-Item $Staged -Force -ErrorAction SilentlyContinue
    throw "The download from $url is not an agent program. Check the release settings under System settings, Agents."
}

Unblock-File $Staged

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

# An identity outranks a token — but only an identity the control plane still
# honours. Deleting a device in the panel leaves the machine holding one that can
# never authenticate again, and simply keeping it is how a machine ends up
# installed, running and permanently unable to rejoin. `verify` asks the server
# which case this is, and reports the answer in its exit status.
$StateFile = Join-Path $StateDir 'state.json'
$Identity  = 'none'

if (Test-Path $StateFile) {
    & $Staged verify --server $Server --state-dir $StateDir

    $Identity = switch ($LASTEXITCODE) {
        0       { 'valid' }
        3       { 'rejected' }
        4       { 'revoked' }
        default { 'unknown' }
    }
}

if ($Identity -eq 'valid') {
    Say "Already enrolled, keeping this device's identity"

    if ($Token) {
        Say 'Ignoring HYPERLOCAL_TOKEN: this machine has already joined'
    }
}
elseif ($Identity -eq 'unknown') {
    # The control plane could not be reached, so nothing is known about this
    # identity. Keep it: throwing away a working enrollment because the network
    # was down once is far worse than leaving the question to the next run.
    Warn 'Could not reach the control plane to check this identity, so it has been left alone.'
}
elseif ($Identity -eq 'revoked') {
    # Revocation is a decision somebody made. Re-enrolling here would quietly
    # overturn it, and an installer is the wrong place to overrule an operator.
    Warn 'This device has been revoked. Delete it in the panel first if you intend this machine to rejoin.'
}
else {
    if ($Identity -eq 'rejected') {
        Say 'The control plane does not recognise this machine, so it is enrolling again'
        Remove-Item $StateFile -Force
    }

    if ($Token) {
        Say "Enrolling with $Server"
        & $Staged enroll --server $Server --token $Token --ssh-user $SshUser --state-dir $StateDir
        if ($LASTEXITCODE -ne 0) { Remove-Item $Staged -Force -ErrorAction SilentlyContinue; throw 'Enrollment failed.' }
    }
    else {
        # No token and no usable identity: ask to be let in instead. The agent
        # prints a short code to type into the panel, so nothing secret is
        # copied onto this machine.
        & $Staged activate --server $Server --ssh-user $SshUser --state-dir $StateDir
        if ($LASTEXITCODE -ne 0) { Remove-Item $Staged -Force -ErrorAction SilentlyContinue; throw 'Activation failed.' }
    }
}

# ---------------------------------------------------------------------------
# Service
# ---------------------------------------------------------------------------
#
# A scheduled task rather than a Windows service: a service must implement the
# Service Control Manager protocol, and a task run as SYSTEM is privileged and
# automatic without that dependency.
#
# The task is written out as XML rather than assembled from the ScheduledTasks
# cmdlets, because the cmdlets fill every setting left unspecified with Task
# Scheduler's defaults, and those defaults suit a chore, not a daemon. Two of
# them killed agents on laptops: a task will not start on battery, and a running
# one is stopped the moment the charger comes out. Restart-on-failure does not
# undo a stop the scheduler made itself, the boot trigger does not fire again
# until a reboot, and the WireGuard tunnel service carries on with the last
# configuration it was given — so the machine keeps working at home and times
# out everywhere else. Every setting the agent depends on is stated here.
#
# Two triggers: at boot, and every five minutes from install onward. The second
# is the safety net. With IgnoreNew it does nothing while the agent is running,
# and starts it again within five minutes of it stopping for any reason.

$AgentWasInstalled = [bool] (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue)

try {
    if ($AgentWasInstalled) {
        Say 'Stopping the running agent'

        # Disabled, not merely stopped. Stopping ends the instance that is
        # running; it does nothing about the next trigger, and this task has
        # two that will fire during the swap: a repetition every five minutes,
        # and a restart a minute after any failure — which is exactly what
        # killing the process below looks like to the scheduler. Either one
        # brings the agent back mid-install, holding the executable being
        # replaced.
        Disable-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue | Out-Null
        Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    }

    Get-Process -Name 'hyperlocal-agent' -ErrorAction SilentlyContinue | ForEach-Object {
        Stop-Process -Id $_.Id -Force -ErrorAction SilentlyContinue

        # The lock on the executable outlives the kill by a moment, and the swap
        # below fails while it is held.
        $_ | Wait-Process -Timeout 10 -ErrorAction SilentlyContinue
    }

    Install-Binary -From $Staged -To $Binary

    Say 'Registering the agent task'

    $StartBoundary = (Get-Date).ToString('s')
    $CommandXml    = [Security.SecurityElement]::Escape($Binary)
    $ArgumentsXml  = [Security.SecurityElement]::Escape(
        "run --apply --interval 1m --interface $Interface --state-dir `"$StateDir`"")

    # S-1-5-18 is LocalSystem. A Duration left out of Repetition repeats forever.
    $taskXml = @"
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <RegistrationInfo>
    <Description>Hyperlocal agent: keeps this device's WireGuard tunnel and firewall in step with the control plane.</Description>
  </RegistrationInfo>
  <Triggers>
    <BootTrigger>
      <Enabled>true</Enabled>
    </BootTrigger>
    <TimeTrigger>
      <Repetition>
        <Interval>PT5M</Interval>
        <StopAtDurationEnd>false</StopAtDurationEnd>
      </Repetition>
      <StartBoundary>$StartBoundary</StartBoundary>
      <Enabled>true</Enabled>
    </TimeTrigger>
  </Triggers>
  <Principals>
    <Principal id="Author">
      <UserId>S-1-5-18</UserId>
      <RunLevel>HighestAvailable</RunLevel>
    </Principal>
  </Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <StartWhenAvailable>true</StartWhenAvailable>
    <Enabled>true</Enabled>
    <ExecutionTimeLimit>PT0S</ExecutionTimeLimit>
    <RestartOnFailure>
      <Interval>PT1M</Interval>
      <Count>999</Count>
    </RestartOnFailure>
  </Settings>
  <Actions Context="Author">
    <Exec>
      <Command>$CommandXml</Command>
      <Arguments>$ArgumentsXml</Arguments>
    </Exec>
  </Actions>
</Task>
"@

    Register-ScheduledTask -TaskName $TaskName -Xml $taskXml -Force | Out-Null

    # Stated rather than relied upon. The XML asks for an enabled task, and
    # registering replaces the definition — but the task was disabled a moment
    # ago, and the cost of being wrong about that is an agent that never starts
    # again on its own.
    Enable-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue | Out-Null

    Start-ScheduledTask -TaskName $TaskName
}
catch {
    # Never exit with the agent stopped. Restarting the old task is worth doing
    # even if it is the old binary: an agent reporting its previous version is
    # visible in the panel, and a missing one is not.
    if ($AgentWasInstalled) {
        Say 'Install failed. Restarting the agent that was already here'

        # Re-enabled as well as started: it was disabled above, and a task left
        # disabled would never fire its own triggers again — the agent would
        # run until the next reboot and then stay down for good.
        Enable-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue | Out-Null
        Start-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    }

    Remove-Item $Staged -Force -ErrorAction SilentlyContinue

    throw
}

Write-Host ''
Say 'Installed.'
& $Binary status --state-dir $StateDir
