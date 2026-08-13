# Getting started

A complete walkthrough, assuming no prior knowledge of private networking. By
the end you will have a server running the admin panel, and your machines able
to reach each other directly and privately, wherever they are.

Budget about an hour for the server and ten minutes per machine.

---

## What you are building

Three pieces, each with one job.

**The control plane** is the Laravel app in this repository. It runs on a server
with a public address and is the brain: it knows which machines exist, what
addresses they have, and who may talk to whom. It never carries your actual
traffic.

**The agent** is a small program on each of your machines. It asks the control
plane "what should my network look like?", then configures the machine to match.

**WireGuard** is the encryption. It is built into Linux, and installed as an app
on macOS and Windows. Your machines talk to each other *directly* over
WireGuard — your data never passes through the control plane.

That last point matters. If the server goes down, existing connections keep
working. The server hands out configuration; it is not in the middle.

### The private addresses

Each machine gets a permanent private address, like `100.100.0.3`. These
addresses only exist inside your network. Once set up, you type
`ssh you@100.100.0.3` and it works whether the machine is in the next room or
another country.

### A note on jargon

| Term | Meaning |
|---|---|
| **Control plane** | The server that decides things but carries no traffic |
| **Agent** | The program on each machine that applies the decisions |
| **Tailnet** | Your private network as a whole |
| **Peer** | Another machine on your tailnet |
| **ACL** | The rules for who may talk to whom |
| **Enrollment token** | A short-lived password used once to join a machine |

---

# Part 1 — The server

You need a Linux server with a public IP address and a domain name pointing at
it. Any cheap VPS works. This guide uses Ubuntu 24.04.

> **Prefer managed hosting?** [`deployment.md`](deployment.md) covers running the
> control plane on Laravel Cloud instead, which skips this entire part — no
> nginx, no certbot, no systemd — and puts the relay on a RunCloud server. Come
> back at Part 2 once it is up.

Log in over SSH, then work through the following.

## Step 1: Install the software

The app needs PHP 8.5, which is newer than Ubuntu ships, so add the PPA that
carries it.

```bash
sudo apt update
sudo apt install -y software-properties-common
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
```

Now install everything:

```bash
sudo apt install -y \
  php8.5-cli php8.5-fpm php8.5-pgsql php8.5-mbstring php8.5-xml \
  php8.5-curl php8.5-zip php8.5-bcmath php8.5-intl \
  postgresql nginx git unzip curl
```

What each part does:

- **php8.5-fpm** runs the app; **nginx** receives web requests and passes them to it.
- **php8.5-pgsql** lets PHP talk to PostgreSQL. Without it nothing connects.
- **postgresql** stores your devices, policy and audit log.

Add Composer (PHP's package manager) and Node (builds the admin panel's CSS):

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash -
sudo apt install -y nodejs
```

Check it worked:

```bash
php -v          # should say 8.5.x
psql --version  # should say 16.x
node -v         # should say v24.x
```

## Step 2: Create the database

PostgreSQL needs a database and a user for the app.

```bash
sudo -u postgres createuser tailnet_app --pwprompt
sudo -u postgres createdb tailnet_control -O tailnet_app
```

It will ask for a password. **Choose a strong one and write it down** — you need
it in the next step.

`-O tailnet_app` makes that user the owner, so the app can create its own tables.

## Step 3: Get the code

```bash
sudo mkdir -p /var/www
sudo chown $USER:$USER /var/www
cd /var/www

git clone https://github.com/josephmcgarvey/tailnet-control.git
cd tailnet-control
```

If the repository is private, GitHub will ask you to authenticate. The easiest
way is the GitHub CLI:

```bash
sudo apt install -y gh
gh auth login
```

Install the app's dependencies:

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build
```

`--no-dev` skips testing tools you do not need on a server.

## Step 4: Configure

Copy the example configuration and open it:

```bash
cp .env.example .env
nano .env
```

Change these lines (leave everything else alone):

```ini
APP_NAME="Tailnet Control"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tailnet.yourdomain.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=tailnet_control
DB_USERNAME=tailnet_app
DB_PASSWORD=the-password-you-chose-in-step-2

SESSION_SECURE_COOKIE=true
```

**`APP_DEBUG=false` is not optional.** With it on, errors return a full stack
trace showing file paths and configuration to anyone who triggers one.

Save with `Ctrl+O`, `Enter`, then exit with `Ctrl+X`.

Generate the encryption key and create the tables:

```bash
php artisan key:generate
php artisan migrate --force
```

`--force` confirms you meant to run migrations on a production system.

## Step 5: Set permissions

The web server runs as `www-data` and needs to write logs and caches:

```bash
sudo chown -R www-data:www-data /var/www/tailnet-control/storage
sudo chown -R www-data:www-data /var/www/tailnet-control/bootstrap/cache
```

## Step 6: Configure nginx

Create the site configuration:

```bash
sudo nano /etc/nginx/sites-available/tailnet-control
```

Paste this, replacing `tailnet.yourdomain.com` with your domain:

```nginx
server {
    listen 80;
    server_name tailnet.yourdomain.com;

    # Laravel serves everything through public/index.php
    root /var/www/tailnet-control/public;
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

Enable it and restart:

```bash
sudo ln -s /etc/nginx/sites-available/tailnet-control /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t          # checks for typos
sudo systemctl reload nginx
```

## Step 7: Turn on HTTPS

Agents send credentials to this server, so it must use HTTPS. Certbot gets a
free certificate and renews it automatically.

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d tailnet.yourdomain.com
```

Answer the prompts and choose to redirect HTTP to HTTPS when asked.

## Step 8: Start the background services

Two things run continuously: a queue worker and a scheduler. The scheduler is
what expires old keys and prunes the audit log — without it, key expiry is
displayed but never enforced.

```bash
sudo nano /etc/systemd/system/tailnet-control-queue.service
```

```ini
[Unit]
Description=Tailnet Control queue worker
After=network.target postgresql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/tailnet-control
ExecStart=/usr/bin/php8.5 artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

```bash
sudo nano /etc/systemd/system/tailnet-control-scheduler.service
```

```ini
[Unit]
Description=Tailnet Control scheduler
After=network.target postgresql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/tailnet-control
ExecStart=/usr/bin/php8.5 artisan schedule:work
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

Start both:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now tailnet-control-queue tailnet-control-scheduler
sudo systemctl status tailnet-control-queue --no-pager
```

## Step 9: Open the firewall

```bash
sudo ufw allow 22/tcp     # SSH, so you do not lock yourself out
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

## Step 10: Create your account

```bash
cd /var/www/tailnet-control
php artisan make:filament-user
```

It asks for a name, email and password. Then make yourself an admin, which is
needed for system settings:

```bash
php artisan tinker --execute="App\Models\User::where('email','you@example.com')->update(['role'=>'admin']);"
```

Visit **https://tailnet.yourdomain.com/admin** and log in.

The server is done.

---

# Part 2 — Set up your network

All of this happens in the admin panel.

## Create a network

Go to **Network → Networks → New network**.

| Field | Value | Why |
|---|---|---|
| Name | `Home` | Anything you like |
| Slug | `home` | Used internally; lowercase, no spaces |
| IPv4 pool | `100.100.0.0/24` | The address range your machines get |
| Credential lifetime | `180` | Days before a device must re-key |

`100.100.0.0/24` gives you 254 addresses (`100.100.0.1` to `100.100.0.254`).
This range is reserved for exactly this purpose and will not clash with your
home or office network.

Leave **Approve devices automatically** off. You want to see each machine before
it joins.

## Create tags

Tags are how you group machines so rules can refer to them.

Go to **Policy → Tags** and create two:

| Name | Slug |
|---|---|
| Laptops | `laptops` |
| Servers | `servers` |

## Create an access rule

Nothing can talk to anything until you say so. This is deliberate: an empty
policy means an empty network, not an open one.

Go to **Policy → ACL rules → New**:

| Field | Value |
|---|---|
| Network | Home |
| Position | `10` |
| Action | Allow |
| Sources | `tag:laptops` |
| Destinations | `tag:servers` |
| Protocol | TCP |
| Ports | `22` |

That reads: *laptops may reach servers, over SSH, and nothing else.*

To let everything talk freely while you are testing, use `*` for both sources
and destinations and set the protocol to **Any**. Tighten it later.

## Mint an enrollment token

This is the one-time password a machine uses to join.

Go to **Network → Enrollment tokens → Mint token**:

| Field | Value |
|---|---|
| Network | Home |
| Device tags | `laptops` (or `servers`) |
| Expires at | An hour from now |
| Reusable | On, if enrolling several machines |
| Max uses | The number of machines |

**The token is shown once, immediately after saving. Copy it now.** It cannot be
recovered — if you lose it, revoke it and mint another.

Tags come from the token rather than from the machine, so a machine cannot put
itself into a group you did not intend.

---

# Part 3 — Client machines

First, build the agent programs. Do this once on the server:

```bash
cd /var/www/tailnet-control/agent

sudo apt install -y golang-go
go version          # 1.22 or newer is enough

make release
ls ../dist/
```

That produces a binary for every platform in `/var/www/tailnet-control/dist/`.
Copy the right one to each machine.

## Linux

**1. Install WireGuard:**

```bash
sudo apt install -y wireguard-tools
```

**2. Copy the agent across.** From your laptop:

```bash
scp you@tailnet.yourdomain.com:/var/www/tailnet-control/dist/tailnet-agent-linux-amd64 .
chmod +x tailnet-agent-linux-amd64
```

Use `-arm64` instead if the machine is a Raspberry Pi or ARM server.

**3. Install and join:**

```bash
sudo ./tailnet-agent-linux-amd64 enroll \
  --server https://tailnet.yourdomain.com \
  --token tnc_paste-your-token-here \
  --ssh-user $USER \
  --state-dir /var/lib/tailnet-agent

sudo install -m 0755 tailnet-agent-linux-amd64 /usr/local/bin/tailnet-agent
```

It prints the address it was given, and that it is `pending` — waiting for you
to approve it.

**4. Run it in the background:**

```bash
sudo nano /etc/systemd/system/tailnet-agent.service
```

```ini
[Unit]
Description=Tailnet agent
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/tailnet-agent run --apply --interval 1m
Restart=always
RestartSec=5
AmbientCapabilities=CAP_NET_ADMIN

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now tailnet-agent
```

`--apply` is what makes it actually configure the machine. Without it the agent
only prints what it *would* do, which is useful for checking but connects
nothing.

## macOS

**1. Install WireGuard** (needs [Homebrew](https://brew.sh)):

```bash
brew install wireguard-tools wireguard-go
```

macOS has no built-in WireGuard, so `wireguard-go` provides it.

**2. Let the firewall rules apply.** Edit `/etc/pf.conf`:

```bash
sudo nano /etc/pf.conf
```

Add these two lines at the end:

```
anchor "tailnet"
load anchor "tailnet" from "/etc/pf.anchors/tailnet"
```

Then:

```bash
sudo pfctl -f /etc/pf.conf -e
```

Without this, macOS ignores the agent's rules — the tunnel still works, but your
port restrictions are not enforced.

**3. Copy the agent and join:**

```bash
scp you@tailnet.yourdomain.com:/var/www/tailnet-control/dist/tailnet-agent-darwin-arm64 .
chmod +x tailnet-agent-darwin-arm64
sudo install -m 0755 tailnet-agent-darwin-arm64 /usr/local/bin/tailnet-agent

sudo tailnet-agent enroll \
  --server https://tailnet.yourdomain.com \
  --token tnc_paste-your-token-here \
  --ssh-user $USER
```

Use `-amd64` for an Intel Mac.

**4. Run it at startup:**

```bash
sudo nano /Library/LaunchDaemons/com.mcgstrategic.tailnet-agent.plist
```

```xml
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.mcgstrategic.tailnet-agent</string>
    <key>ProgramArguments</key>
    <array>
        <string>/usr/local/bin/tailnet-agent</string>
        <string>run</string>
        <string>--apply</string>
        <string>--interval</string>
        <string>1m</string>
    </array>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
    <key>UserName</key><string>root</string>
    <key>StandardOutPath</key><string>/var/log/tailnet-agent.log</string>
    <key>StandardErrorPath</key><string>/var/log/tailnet-agent.log</string>
</dict>
</plist>
```

```bash
sudo launchctl load -w /Library/LaunchDaemons/com.mcgstrategic.tailnet-agent.plist
```

## Windows

**1. Install WireGuard.** Download and run the installer from
[wireguard.com/install](https://www.wireguard.com/install/). This provides the
driver plus the `wireguard.exe` and `wg.exe` tools the agent needs.

**2. Add it to your PATH.** Open PowerShell **as Administrator**:

```powershell
$wg = 'C:\Program Files\WireGuard'
[Environment]::SetEnvironmentVariable(
    'Path',
    [Environment]::GetEnvironmentVariable('Path', 'Machine') + ";$wg",
    'Machine'
)
```

Close and reopen PowerShell as Administrator, then check:

```powershell
wg version
```

**3. Copy `tailnet-agent-windows-amd64.exe`** from the server's `dist/` folder to
`C:\Program Files\Tailnet Agent\tailnet-agent.exe`. Create the folder first:

```powershell
New-Item -ItemType Directory -Force -Path 'C:\Program Files\Tailnet Agent'
```

**4. Join the network.**

> `tailnet-agent.exe` is a command-line tool, not an installer. Double-clicking
> it opens a console, prints its usage and closes again immediately — nothing is
> broken, it simply has nothing to do without arguments. Run it from PowerShell
> as shown below.

```powershell
cd 'C:\Program Files\Tailnet Agent'

.\tailnet-agent.exe enroll `
    --server https://tailnet.yourdomain.com `
    --token tnc_paste-your-token-here `
    --ssh-user $env:USERNAME
```

**5. Run it at startup:**

```powershell
$exe = 'C:\Program Files\Tailnet Agent\tailnet-agent.exe'
$args = 'run --apply --interval 1m'

$action = New-ScheduledTaskAction -Execute $exe -Argument $args
$trigger = New-ScheduledTaskTrigger -AtStartup
$principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' `
    -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1) `
    -ExecutionTimeLimit ([TimeSpan]::Zero)

Register-ScheduledTask -TaskName TailnetAgent -Action $action `
    -Trigger $trigger -Principal $principal -Settings $settings -Force

Start-ScheduledTask -TaskName TailnetAgent
```

> **One Windows limitation.** Windows enforces the *inbound* half of your rules —
> what may reach this machine. It cannot enforce the outbound half, because
> Windows Firewall always lets a block rule win over an allow rule, so
> "block everything except these" cannot be expressed. In practice this is fine:
> when a Windows machine connects to a Linux or Mac machine, that machine's own
> inbound rules still apply.

## Approve your machines

Back in the admin panel, go to **Network → Devices**. Each machine you enrolled
is listed as **Pending**, with an orange badge on the menu.

Click **Approve** on each. Within a minute the agents pick up their
configuration and the tunnels come up.

---

# Part 4 — Test it

In the panel, each device now shows an address like `100.100.0.2`. From one
machine, ping another:

```bash
ping 100.100.0.2
```

If your ACL allows SSH, connect:

```bash
ssh you@100.100.0.2
```

Click a device in the panel to see its page. It shows ready-made commands you
can copy:

```
ssh dev@100.100.0.2
ssh -t dev@100.100.0.2 'tmux new-session -A -s main'
```

The second one attaches to a persistent `tmux` session, creating it if it does
not exist — your work survives the connection dropping.

## Check the agent's view

On any machine:

```bash
sudo tailnet-agent status     # what it knows, no secrets printed
sudo wg show                  # the tunnel; look for "latest handshake"
```

A recent handshake means the tunnel is live.

---

# Part 5 — Optional: the relay

Skip this unless you need it.

**When you need it:** a machine that cannot accept incoming connections. Most
often this is a home connection where your ISP uses carrier-grade NAT, meaning
you have no public address to forward a port from.

**How to tell:** on the machine at home, run `curl ifconfig.me` and compare the
result with the WAN address on your router's status page. If they differ, you
are behind carrier-grade NAT and need the relay.

**If they match,** forward UDP port `41641` to that machine on your router
instead. That is simpler and faster, since traffic stays direct.

## Setting it up

On your server:

```bash
cd /var/www/tailnet-control

# Generate a secret and keep it somewhere safe
openssl rand -base64 32
```

```bash
sudo nano /etc/systemd/system/tailnet-relay.service
```

```ini
[Unit]
Description=Tailnet relay
After=network.target

[Service]
Type=simple
Environment=TAILNET_RELAY_SECRET=paste-the-generated-secret-here
ExecStart=/var/www/tailnet-control/dist/tailnet-relay-linux-amd64 --listen 0.0.0.0:3478 --health 127.0.0.1:3479
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now tailnet-relay
sudo ufw allow 3478/udp
```

Then in the panel:

1. **Administration → System settings**
   - Relay endpoint: `tailnet.yourdomain.com:3478`
   - Relay health URL: `http://127.0.0.1:3479`
   - Relay shared secret: the secret you generated
2. **Network → Networks → Home → Relay** — turn on *Use a relay when a direct
   connection fails*.

Machines never receive that shared secret. Each is issued a token derived from
its own key, so one machine cannot impersonate another at the relay.

The agent still tries a direct connection first and only falls back when one
does not work, re-testing every ten minutes. A relayed connection is slower,
because traffic takes a detour through your server — but it always connects.

---

# Troubleshooting

Work down this list.

### The device stays "pending"

You have not approved it. **Network → Devices → Approve**.

### The agent says "waiting for an operator to approve this device"

Same thing. This is normal and not an error.

### No connection, and `wg show` shows no handshake

There is no working path between the machines. Either forward UDP `41641` on the
router at one end, or set up the relay (Part 5).

### The tunnel is up but connections are refused

Your ACL does not permit that traffic. Anything not explicitly allowed is
denied. Check **Policy → ACL rules**, and remember rules are one-directional —
`laptops → servers` does not also allow `servers → laptops`.

To see what is actually installed on a machine:

```bash
sudo nft list table inet tailnet     # Linux
sudo pfctl -a tailnet -sr            # macOS
```

### Enrollment fails with "Enrollment token is not valid"

The token has expired, been used up, or been revoked. Mint a new one. The same
message is used for all of these on purpose, so someone guessing tokens learns
nothing from the response.

### The admin panel shows a blank page or a 500 error

```bash
tail -50 /var/www/tailnet-control/storage/logs/laravel.log
```

The usual cause is permissions:

```bash
sudo chown -R www-data:www-data /var/www/tailnet-control/storage
```

### Watching what the agent is doing

```bash
sudo journalctl -u tailnet-agent -f            # Linux
tail -f /var/log/tailnet-agent.log             # macOS
Get-ScheduledTask -TaskName TailnetAgent       # Windows
```

---

# Everyday tasks

**Add a machine.** Mint a token, run the enroll command on the new machine,
approve it.

**Remove a machine.** **Devices → Revoke.** Its credentials stop working
immediately. Its address stays reserved so it is not handed to something else.

**Change who can talk to whom.** Edit the ACL rules. Agents pick up the change
within a minute; you do not need to touch the machines.

**See what has happened.** **Policy → Audit log** records every sign-in, token
use, approval and revocation. It cannot be edited or deleted, and secrets are
stripped before anything is written.

**Update the server:**

```bash
cd /var/www/tailnet-control
git pull
composer install --no-dev --optimize-autoloader
npm install && npm run build
php artisan migrate --force
sudo systemctl restart tailnet-control-queue tailnet-control-scheduler
```

---

# Where to go next

- [`deployment.md`](deployment.md) — Laravel Cloud and RunCloud instead of a VPS
- [`install.md`](install.md) — reference detail, platform differences
- [`home-server.md`](home-server.md) — reaching a home machine and closing off SSH
- [`api-v1.md`](api-v1.md) — the protocol, if you want to write your own tooling
