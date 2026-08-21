# Getting started

This document is a complete walkthrough of installing Hyperlocal, written for a
reader with no prior knowledge of private networking. When you have finished, you
will have a server running the administration panel and a set of machines that
can reach one another directly and privately from any location.

Allow approximately one hour for the server and approximately ten minutes for
each machine you add.

## How to read this document

Every step begins with a line naming the machine on which you perform it. The
machines referred to are the following.

| Machine | What it is |
|---|---|
| **The control plane server** | The Linux server that runs the administration panel |
| **Your workstation** | The computer you are sitting at while you work through this guide |
| **The admin panel** | The web interface, opened in a browser on your workstation |
| **A client machine** | Each machine that you are adding to the private network |
| **The relay server** | An optional additional server, covered in Part 5 |

Where a step is performed on your workstation but affects a remote machine, both
are named.

---

## What you are building

The system consists of three components, each of which performs a distinct
function.

**The control plane** is the Laravel application in this repository. It runs on a
server with a public address and holds the record of which machines exist, which
address each machine has been assigned, and what policy governs communication
between them. It never carries your traffic.

**The agent** is a small program that runs on each of your machines. At a regular
interval it asks the control plane what the machine's network configuration
should be, and then applies that configuration locally.

**WireGuard** provides the encryption. It is built into Linux and is installed as
an application on macOS and Windows. Your machines establish encrypted tunnels
directly to one another, which means that your data does not pass through the
control plane at any point.

That last point has a practical consequence. Because the control plane
distributes configuration rather than relaying traffic, connections that are
already established continue to work if the server becomes unavailable. Machines
will not receive policy changes until it returns, but existing tunnels are
unaffected.

### The private addresses

Each machine is assigned a permanent private address, such as `100.100.0.3`.
These addresses exist only within your network. Once installation is complete,
the command `ssh you@100.100.0.3` connects to that machine whether it is in the
next room or in another country.

### Terminology

| Term | Definition |
|---|---|
| **Control plane** | The server that distributes configuration but carries no traffic |
| **Agent** | The program on each machine that applies the configuration it receives |
| **Network** | Your private network considered as a whole |
| **Peer** | Another machine that your machine is permitted to communicate with |
| **ACL** | The ordered set of rules determining which machines may communicate |
| **Enrollment token** | A short-lived credential presented once by a machine in order to join |

---

# Part 1 — The control plane server

You need a Linux server with a public IP address, and a domain name whose DNS
record points at that address. Any inexpensive virtual private server is
sufficient. This guide assumes Ubuntu 24.04.

> **If you would prefer managed hosting,** [`deployment.md`](deployment.md)
> describes running the control plane on Laravel Cloud instead. That approach
> replaces this entire part of the guide, since it requires no nginx, no certbot
> and no systemd configuration. Return here at Part 2 once the control plane is
> running.

**Perform every step in this part on:** the control plane server, over SSH.

Connect to the server before you begin.

## Step 1: Install the software

The application requires PHP 8.5, which is newer than the version Ubuntu ships,
so you must first add the package repository that provides it.

```bash
sudo apt update
sudo apt install -y software-properties-common
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
```

Now install the application's dependencies.

```bash
sudo apt install -y \
  php8.5-cli php8.5-fpm php8.5-pgsql php8.5-mbstring php8.5-xml \
  php8.5-curl php8.5-zip php8.5-bcmath php8.5-intl \
  postgresql nginx git unzip curl
```

The most important of those packages perform the following roles.

- **php8.5-fpm** executes the application, and **nginx** receives web requests
  and passes them to it.
- **php8.5-pgsql** allows PHP to communicate with PostgreSQL. Without this
  extension the application cannot connect to its database at all.
- **postgresql** stores your devices, your policy and your audit log.

Next install Composer, which is PHP's package manager, and Node.js, which builds
the administration panel's stylesheets.

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash -
sudo apt install -y nodejs
```

Confirm that each installation succeeded before continuing.

```bash
php -v          # should report 8.5.x
psql --version  # should report 16.x
node -v         # should report v24.x
```

If PHP reports a version earlier than 8.5, the repository added above was not
applied. Run `sudo apt update` again and reinstall.

## Step 2: Create the database

PostgreSQL requires a database and a database user for the application.

```bash
sudo -u postgres createuser hyperlocal_app --pwprompt
sudo -u postgres createdb hyperlocal_control -O hyperlocal_app
```

The first command prompts you for a password. **Choose a strong password and
record it**, because you must enter it in Step 4.

The `-O hyperlocal_app` option makes that user the owner of the database, which
is what allows the application to create its own tables during migration.

## Step 3: Obtain the code

Create the directory the application will live in, then clone the repository into
it.

```bash
sudo mkdir -p /var/www
sudo chown $USER:$USER /var/www
cd /var/www

git clone https://github.com/josephmcgarvey/hyperlocal-control.git
cd hyperlocal-control
```

If the repository is private, GitHub will ask you to authenticate. The most
straightforward method is the GitHub command-line tool.

```bash
sudo apt install -y gh
gh auth login
```

Now install the application's dependencies and build its assets.

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build
```

The `--no-dev` option omits the testing tools, which are not needed on a server.

## Step 4: Configure the application

Copy the example configuration file and open it for editing.

```bash
cp .env.example .env
nano .env
```

Change the following values, and leave every other line as it is. Substitute your
own domain name, and the database password you chose in Step 2.

```ini
APP_NAME="Hyperlocal"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://hyperlocal.yourdomain.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=hyperlocal_control
DB_USERNAME=hyperlocal_app
DB_PASSWORD=the-password-you-chose-in-step-2

SESSION_SECURE_COOKIE=true
```

**Setting `APP_DEBUG` to `false` is required rather than recommended.** The agent
API must be reachable from the public internet so that devices can enrol. If
debug mode is enabled, any malformed request to that API returns a full stack
trace, disclosing your file paths and configuration to whoever sent it.

Save the file with `Ctrl+O` followed by `Enter`, then exit with `Ctrl+X`.

Generate the application's encryption key and create its database tables.

```bash
php artisan key:generate
php artisan migrate --force
```

The `--force` option confirms that you intend to run migrations against a
production system, which the command otherwise refuses to do without an
interactive prompt.

## Step 5: Set the file permissions

The web server runs as the `www-data` user and must be able to write the
application's logs and caches.

```bash
sudo chown -R www-data:www-data /var/www/hyperlocal-control/storage
sudo chown -R www-data:www-data /var/www/hyperlocal-control/bootstrap/cache
```

## Step 6: Configure nginx

Create the site configuration file.

```bash
sudo nano /etc/nginx/sites-available/hyperlocal-control
```

Paste the following configuration into it, replacing `hyperlocal.yourdomain.com`
with your own domain name.

```nginx
server {
    listen 80;
    server_name hyperlocal.yourdomain.com;

    # Laravel serves every request through public/index.php
    root /var/www/hyperlocal-control/public;
    index index.php;

    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # Never serve dotfiles such as .env
    location ~ /\.(?!well-known).* {
        deny all;
    }

    client_max_body_size 20M;
}
```

Enable the site, remove the default site, check the configuration for errors, and
reload nginx.

```bash
sudo ln -s /etc/nginx/sites-available/hyperlocal-control /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t          # reports any syntax errors
sudo systemctl reload nginx
```

Do not proceed until `nginx -t` reports that the configuration is successful.

## Step 7: Enable HTTPS

Agents transmit their credentials to this server on every heartbeat, so the
server must use HTTPS. Certbot obtains a free certificate and renews it
automatically.

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d hyperlocal.yourdomain.com
```

Answer the prompts, and choose to redirect HTTP to HTTPS when you are asked.

Certbot requires that your domain's DNS record already resolves to this server.
If it fails, confirm that the record has propagated before trying again.

## Step 8: Start the background services

Two processes run continuously: a queue worker and a scheduler. The scheduler is
required rather than optional, because it runs the task that revokes expired
device keys. Without it, key expiry dates are displayed in the interface but are
never enforced. The scheduler also prunes the audit log and the stored
idempotency records.

Create the queue worker service.

```bash
sudo nano /etc/systemd/system/hyperlocal-control-queue.service
```

```ini
[Unit]
Description=Hyperlocal queue worker
After=network.target postgresql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/hyperlocal-control
ExecStart=/usr/bin/php8.5 artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

Then create the scheduler service.

```bash
sudo nano /etc/systemd/system/hyperlocal-control-scheduler.service
```

```ini
[Unit]
Description=Hyperlocal scheduler
After=network.target postgresql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/hyperlocal-control
ExecStart=/usr/bin/php8.5 artisan schedule:work
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

Enable and start both services, then confirm that they are running.

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now hyperlocal-control-queue hyperlocal-control-scheduler
sudo systemctl status hyperlocal-control-queue --no-pager
```

The status output should report `active (running)`.

## Step 9: Open the firewall

Permit the ports the server needs and enable the firewall. Note that the SSH rule
must come first, because enabling the firewall without it would close your own
connection.

```bash
sudo ufw allow 22/tcp     # SSH, so that you are not locked out
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

## Step 10: Create your administrator account

Create the account, which prompts you for a name, an email address and a
password.

```bash
cd /var/www/hyperlocal-control
php artisan make:filament-user
```

The account this creates has the `operator` role, which cannot reach system
settings. Promote it to `admin` with the following command, substituting the
email address you just used.

```bash
php artisan tinker --execute="App\Models\User::where('email','you@example.com')->update(['role'=>'admin']);"
```

Open **https://hyperlocal.yourdomain.com/admin** in a browser and sign in.

The control plane is now complete.

---

# Part 2 — Configure your network

**Perform every step in this part in:** the admin panel, in a browser on your
workstation.

Complete this part before installing the agent on any machine, because each
machine requires an enrollment token that you create in the final step.

## Create a network

Navigate to **Network → Networks** and select **New network**. Complete the form
using the following values.

| Field | Suggested value | What it does |
|---|---|---|
| Name | `Home` | A label for your own reference; any value is acceptable |
| Slug | `home` | Used internally and in the API; use lowercase letters and hyphens only |
| IPv4 pool | `10.99.0.0/24` | The range from which machine addresses are allocated |
| Credential lifetime | `180` | The number of days before a device must renew its key |

The suggested pool `10.99.0.0/24` provides 254 usable addresses, from
`10.99.0.1` to `10.99.0.254`. It is chosen to avoid three ranges that are
commonly already in use on exactly the machines this runs on: Tailscale claims
all of `100.64.0.0/10`, Docker allocates from `172.16.0.0/12`, and home routers
almost always use `192.168.0.0/16` or the low end of `10.0.0.0/8`.

> **Do not use `100.64.0.0/10` if any machine runs Tailscale.** Tailscale
> installs a firewall rule that drops packets sourced from that range arriving
> on any interface but its own, so your tunnel will handshake and then carry
> nothing. The traffic is discarded before it reaches the service you are
> connecting to, which looks exactly like a firewall problem on the far end.

Leave **Approve devices automatically** disabled. When it is disabled, each
machine that enrols must be approved by you before it receives any configuration,
which allows you to confirm the identity of each machine before it joins.

## Create tags

Tags group machines so that a single rule can refer to several of them.

Navigate to **Policy → Tags** and create the following two tags.

| Name | Slug |
|---|---|
| Laptops | `laptops` |
| Servers | `servers` |

Rules refer to tags by their slug, so the slug is the value you will use when
writing policy.

## Create an access rule

No machine may contact any other machine until you create a rule that permits it.
This behaviour is deliberate: an empty policy produces a network in which nothing
can communicate, rather than one in which everything can.

Navigate to **Policy → ACL rules** and select **New**. The values below permit
machines tagged `laptops` to connect to machines tagged `servers` over SSH, and
permit nothing else.

| Field | Value |
|---|---|
| Network | Home |
| Position | `10` |
| Action | Allow |
| Sources | `tag:laptops` |
| Destinations | `tag:servers` |
| Protocol | TCP |
| Ports | `22` |

If you would prefer to permit all traffic while you confirm that the network
functions, enter `*` for both the sources and the destinations, and set the
protocol to **Any**. You can then narrow the rule once connectivity is
established.

## Create an enrollment token

An enrollment token is a short-lived credential that a machine presents once in
order to join the network.

Navigate to **Network → Enrollment tokens** and select **Mint token**.

| Field | Value to enter |
|---|---|
| Network | Home |
| Device tags | The tag to apply to machines using this token, such as `laptops` |
| Expires at | One hour from now is sufficient for most installations |
| Reusable | Enable this if you intend to enrol more than one machine |
| Max uses | The number of machines you intend to enrol |

**The token value is displayed only once, immediately after you save the record.
Copy it at that point.** It cannot be retrieved afterwards, because the control
plane stores only a hash of it. If you lose it, revoke the token and create
another.

Note that tags are applied by the token rather than declared by the machine. A
machine therefore cannot place itself into a policy group that you did not intend
it to join.

---

# Part 3 — Client machines

## Build the agent binaries

**Perform these steps on:** the control plane server.

Each client machine requires the agent binary compiled for its operating system
and processor architecture. Build all of them once, on the server.

```bash
cd /var/www/hyperlocal-control/agent

sudo apt install -y golang-go
go version          # 1.22 or newer is required

make release
ls ../dist/
```

That produces a binary for every supported platform in
`/var/www/hyperlocal-control/dist/`. Copy the appropriate one to each machine,
as described in the sections that follow.

The correct file for each platform is listed below.

| Target machine | File |
|---|---|
| Linux, Intel or AMD processor | `hyperlocal-agent-linux-amd64` |
| Linux, ARM processor, including Raspberry Pi | `hyperlocal-agent-linux-arm64` |
| macOS, Apple Silicon | `hyperlocal-agent-darwin-arm64` |
| macOS, Intel processor | `hyperlocal-agent-darwin-amd64` |
| Windows, Intel or AMD processor | `hyperlocal-agent-windows-amd64.exe` |

> **The agent is a command-line program, not a graphical installer.** It is
> operated from a terminal. On Windows in particular, double-clicking the
> executable opens a console window, prints usage information and closes again,
> because the program has nothing to do without arguments. Nothing is broken when
> this happens. Run it from a terminal as shown below.

## Linux

**Perform these steps on:** each Linux client machine.

### 1. Install WireGuard

Install the WireGuard userspace tools. The kernel module itself is included in
all currently supported Linux distributions.

```bash
sudo apt install -y wireguard-tools
```

If the machine runs a host firewall, permit inbound UDP 51827 as well. A router
port forward alone is not enough: the packet reaches the machine and is then
dropped by the host, which looks identical to the forward not working.

```bash
sudo ufw status                  # skip the next line if this reports inactive
sudo ufw allow 51827/udp
```

### 2. Copy the agent onto the machine

Run this command on the client machine to fetch the binary from the control plane
server. Substitute `-arm64` for `-amd64` if the machine is a Raspberry Pi or
another ARM server.

```bash
scp you@hyperlocal.yourdomain.com:/var/www/hyperlocal-control/dist/hyperlocal-agent-linux-amd64 .
chmod +x hyperlocal-agent-linux-amd64
```

### 3. Enrol the machine and install the binary

Enrol the machine using the token you created in Part 2, then install the binary
to a permanent location.

```bash
sudo ./hyperlocal-agent-linux-amd64 enroll \
  --server https://hyperlocal.yourdomain.com \
  --token hl_paste-your-token-here \
  --ssh-user $USER \
  --state-dir /var/lib/hyperlocal-agent

sudo install -m 0755 hyperlocal-agent-linux-amd64 /usr/local/bin/hyperlocal-agent
```

The command prints the private address that has been allocated to this machine,
together with the status `pending`. The machine is now registered but will not
receive any configuration until you approve it, which you will do at the end of
this part.

### 4. Run the agent continuously

Create a systemd service unit so that the agent starts at boot and is restarted
if it stops.

```bash
sudo nano /etc/systemd/system/hyperlocal-agent.service
```

```ini
[Unit]
Description=Hyperlocal agent
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/hyperlocal-agent run --apply --interval 1m
Restart=always
RestartSec=5
AmbientCapabilities=CAP_NET_ADMIN

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now hyperlocal-agent
```

The `--apply` option is what instructs the agent to configure the machine. If it
is omitted, the agent prints the configuration that it would install but makes no
changes, which is useful for inspection but establishes no connectivity.

## macOS

**Perform these steps on:** each macOS client machine.

### 1. Install WireGuard

macOS does not include a WireGuard kernel module, so the userspace implementation
is required in addition to the tools. Both are available through
[Homebrew](https://brew.sh).

```bash
brew install wireguard-tools wireguard-go
```

### 2. Enable the firewall anchor

The macOS packet filter consults the agent's rules only if the main ruleset
references the anchor into which those rules are loaded. Open the packet filter
configuration.

```bash
sudo nano /etc/pf.conf
```

Add the following two lines at the end of the file.

```
anchor "hyperlocal"
load anchor "hyperlocal" from "/etc/pf.anchors/hyperlocal"
```

Then reload the configuration and enable the packet filter.

```bash
sudo pfctl -f /etc/pf.conf -e
```

If you omit this step, the tunnel will still be established and traffic will
flow, but the protocol and port restrictions defined in your policy will not be
enforced on this machine.

### 3. Copy the agent onto the machine and enrol it

Substitute `-amd64` for `-arm64` if the machine has an Intel processor.

```bash
scp you@hyperlocal.yourdomain.com:/var/www/hyperlocal-control/dist/hyperlocal-agent-darwin-arm64 .
chmod +x hyperlocal-agent-darwin-arm64
sudo install -m 0755 hyperlocal-agent-darwin-arm64 /usr/local/bin/hyperlocal-agent

sudo hyperlocal-agent enroll \
  --server https://hyperlocal.yourdomain.com \
  --token hl_paste-your-token-here \
  --ssh-user $USER
```

### 4. Run the agent at startup

Create a launchd daemon definition.

```bash
sudo nano /Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist
```

```xml
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.mcgstrategic.hyperlocal-agent</string>
    <key>ProgramArguments</key>
    <array>
        <string>/usr/local/bin/hyperlocal-agent</string>
        <string>run</string>
        <string>--apply</string>
        <string>--interval</string>
        <string>1m</string>
    </array>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
    <key>UserName</key><string>root</string>
    <key>StandardOutPath</key><string>/var/log/hyperlocal-agent.log</string>
    <key>StandardErrorPath</key><string>/var/log/hyperlocal-agent.log</string>
</dict>
</plist>
```

```bash
sudo launchctl load -w /Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist
```

The daemon runs as `root` because creating a utun device and loading packet
filter rules both require administrative privileges.

## Windows

**Perform these steps on:** each Windows client machine, in an elevated
PowerShell prompt.

### 1. Install WireGuard

Download and run the installer from
[wireguard.com/install](https://www.wireguard.com/install/). This package
provides the signed kernel driver together with the `wireguard.exe` and `wg.exe`
programs, both of which the agent invokes.

### 2. Add WireGuard to the system path

Open PowerShell **as Administrator** and run the following.

```powershell
$wg = 'C:\Program Files\WireGuard'
[Environment]::SetEnvironmentVariable(
    'Path',
    [Environment]::GetEnvironmentVariable('Path', 'Machine') + ";$wg",
    'Machine'
)
```

Close the PowerShell window and open a new one as Administrator, then confirm
that the change has taken effect.

```powershell
wg version
```

### 3. Copy the agent onto the machine

Create the installation directory, then copy
`hyperlocal-agent-windows-amd64.exe` from the server's `dist/` folder to
`C:\Program Files\Hyperlocal Agent\hyperlocal-agent.exe`.

```powershell
New-Item -ItemType Directory -Force -Path 'C:\Program Files\Hyperlocal Agent'
```

If Windows reports that the file is blocked because it was downloaded from the
internet, run `Unblock-File .\hyperlocal-agent.exe` before continuing.

### 4. Enrol the machine

```powershell
cd 'C:\Program Files\Hyperlocal Agent'

.\hyperlocal-agent.exe enroll `
    --server https://hyperlocal.yourdomain.com `
    --token hl_paste-your-token-here `
    --ssh-user $env:USERNAME
```

### 5. Run the agent at startup

Register a scheduled task that runs the agent as the `SYSTEM` account at startup
and restarts it if it fails.

```powershell
$exe = 'C:\Program Files\Hyperlocal Agent\hyperlocal-agent.exe'
$args = 'run --apply --interval 1m'

$action = New-ScheduledTaskAction -Execute $exe -Argument $args
$trigger = New-ScheduledTaskTrigger -AtStartup
$principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' `
    -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1) `
    -ExecutionTimeLimit ([TimeSpan]::Zero)

Register-ScheduledTask -TaskName HyperlocalAgent -Action $action `
    -Trigger $trigger -Principal $principal -Settings $settings -Force

Start-ScheduledTask -TaskName HyperlocalAgent
```

> **Windows does not enforce the outbound half of your policy.** Windows Firewall
> always gives an explicit block rule precedence over an explicit allow rule, so
> the rule structure that nftables and pf both express directly, in which the
> tunnel is blocked and specific flows are then permitted, cannot be constructed.
> A blanket outbound block rule would take precedence over every allow rule and
> would disable the tunnel entirely.
>
> The practical effect is limited. What a machine will accept is determined by
> that machine's own inbound rules, which it enforces itself, so a Windows
> machine connecting to a Linux or macOS machine is still subject to your policy,
> enforced at the receiving end.

## Approve your machines

**Perform this step in:** the admin panel.

Navigate to **Network → Devices**. Every machine that has enrolled is listed with
the status **Pending**, and the navigation menu displays a badge showing how many
are awaiting approval.

Select **Approve** for each machine that you recognise. Each agent collects its
configuration at its next poll, which occurs within one minute, and the tunnels
are then established.

---

# Part 4 — Verify the network

**Perform these steps on:** any two client machines.

Each device now displays an allocated address such as `100.100.0.2` on its page
in the admin panel. From one machine, contact another.

```bash
ping 100.100.0.2
```

If your policy permits SSH, connect.

```bash
ssh you@100.100.0.2
```

Each device page in the admin panel also displays connection commands that you
can copy directly.

```
ssh dev@100.100.0.2
ssh -t dev@100.100.0.2 'tmux new-session -A -s main'
```

The second command attaches to a persistent `tmux` session and creates that
session if it does not already exist, so that your work survives the connection
dropping.

## Inspect the agent's state

Run the following commands on any client machine to see what the agent believes
about its own configuration, and whether a tunnel has been established.

```bash
sudo hyperlocal-agent status     # the configuration in use; secrets are not printed
sudo wg show                  # tunnel state; look for "latest handshake"
```

A recent handshake is the only reliable evidence that a tunnel is functioning. A
peer that is configured but has never completed a handshake is not reachable.

---

# Part 5 — The relay (optional)

Complete this part only if a machine on your network cannot accept an incoming
connection. If every machine can either accept an incoming connection or reach
one that can, the relay is unnecessary.

## Determine whether you need one

**Perform this check on:** the client machine you suspect cannot be reached,
together with your router's status page.

A machine cannot accept an incoming connection most commonly because its internet
provider places its customers behind carrier-grade NAT. To determine whether this
applies, run the following command on the machine in question and compare the
address it returns with the WAN address shown on your router's status page.

```bash
curl ifconfig.me
```

If the two addresses are identical, the machine can accept incoming connections.
Forward UDP port `51827` to it on your router and omit the relay entirely, which
is both simpler and faster because traffic then remains direct.

If the two addresses differ, your provider is using carrier-grade NAT, there is
no public address to forward from, and you need the relay.

## Install the relay

**Perform these steps on:** the control plane server, or on any other server with
a stable public address.

The relay is a single statically linked Go binary. It has no runtime
dependencies, requiring neither PHP, nor a database, nor any additional system
packages, and it uses approximately 20 MB of memory while running.

Generate a shared secret and record it, because you must enter it into the admin
panel in the next step.

```bash
cd /var/www/hyperlocal-control

openssl rand -base64 32
```

Create the service definition, substituting the secret you just generated.

```bash
sudo nano /etc/systemd/system/hyperlocal-relay.service
```

```ini
[Unit]
Description=Hyperlocal relay
After=network.target

[Service]
Type=simple
Environment=HYPERLOCAL_RELAY_SECRET=paste-the-generated-secret-here
ExecStart=/var/www/hyperlocal-control/dist/hyperlocal-relay-linux-amd64 --listen 0.0.0.0:3478 --health 127.0.0.1:3479
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Enable the service and open the port it listens on.

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now hyperlocal-relay
sudo ufw allow 3478/udp
```

Confirm that the relay has started by querying its health endpoint, which should
return JSON containing `"status":"ok"`.

```bash
curl -s http://127.0.0.1:3479/health
```

## Point the control plane at the relay

**Perform these steps in:** the admin panel.

Navigate to **Administration → System settings** and enter the following values.

| Setting | Value |
|---|---|
| Relay endpoint | `hyperlocal.yourdomain.com:3478` |
| Relay health URL | `http://127.0.0.1:3479` |
| Relay shared secret | The secret you generated above |

Then navigate to **Network → Networks**, open your network, and enable **Use a
relay when a direct connection fails**.

Machines are never given the shared secret itself. Each machine is issued a token
derived from its own public key, which means that a machine can register with the
relay as itself and as nothing else.

The agent continues to attempt a direct connection first and falls back to the
relay only when no direct connection can be established, re-testing the direct
path every ten minutes. A relayed connection is slower than a direct one, because
traffic takes a detour through your server, but it connects in circumstances
where a direct connection cannot.

---

# Troubleshooting

Work through the following in order.

### A machine remains in the pending state

The machine has enrolled but has not been approved. Navigate to
**Network → Devices** in the admin panel and approve it.

### The agent reports "waiting for an operator to approve this device"

This message indicates the same condition as above, and is not an error.

### There is no connectivity, and `wg show` reports no handshake

There is no usable network path between the two machines. Either forward UDP port
`51827` to one of them on its router, or install the relay as described in
Part 5.

### The tunnel is established but connections are refused

Your policy does not permit that traffic. Anything that is not explicitly allowed
is denied. Review **Policy → ACL rules**, and note that rules apply in one
direction only: a rule permitting `laptops → servers` does not also permit the
reverse.

To inspect the rules that the agent has actually installed on a machine, run the
command for its platform.

```bash
sudo nft list table inet hyperlocal     # Linux
sudo pfctl -a hyperlocal -sr            # macOS
```

### Enrolment fails with "Enrollment token is not valid"

The token has expired, has reached its usage limit, or has been revoked. Create a
new token in the admin panel. The same message is returned in all three cases
deliberately, so that an attacker submitting arbitrary tokens learns nothing from
the response.

### The admin panel returns a blank page or a 500 error

Read the application log on the control plane server.

```bash
tail -50 /var/www/hyperlocal-control/storage/logs/laravel.log
```

The most common cause is incorrect file permissions, which the following command
corrects.

```bash
sudo chown -R www-data:www-data /var/www/hyperlocal-control/storage
```

### Inspecting what the agent is doing

Run the command for the platform of the machine you are inspecting.

```bash
sudo journalctl -u hyperlocal-agent -f            # Linux
tail -f /var/log/hyperlocal-agent.log             # macOS
Get-ScheduledTask -TaskName HyperlocalAgent       # Windows
```

---

# Everyday tasks

**To add a machine,** create an enrollment token in the admin panel, run the
enrolment command on the new machine, then approve the machine in the admin
panel.

**To remove a machine,** revoke it under **Devices** in the admin panel. Its
credentials stop working immediately, and its address remains reserved so that it
is not reissued to a different machine.

**To change which machines may communicate,** edit the ACL rules in the admin
panel. Agents apply the change at their next poll, so no action is required on
the machines themselves.

**To review activity,** consult **Policy → Audit log**, which records every
sign-in, token use, approval and revocation. The log cannot be edited or deleted,
and secrets are removed before any entry is written.

**To update the control plane,** run the following on the control plane server.

```bash
cd /var/www/hyperlocal-control
git pull
composer install --no-dev --optimize-autoloader
npm install && npm run build
php artisan migrate --force
sudo systemctl restart hyperlocal-control-queue hyperlocal-control-scheduler
```

---

# Further reading

- [`deployment.md`](deployment.md) — running the control plane on Laravel Cloud
  and the relay on RunCloud, instead of on a single server
- [`install.md`](install.md) — reference detail on the agent and the differences
  between platforms
- [`home-server.md`](home-server.md) — reaching a machine at home and closing the
  SSH port on your router
- [`team-access.md`](team-access.md) — giving other people access to a server
  without sharing credentials
- [`api-v1.md`](api-v1.md) — the agent protocol, if you intend to write your own
  tooling
