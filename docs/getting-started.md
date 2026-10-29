# Getting started

This document is a complete walkthrough of installing Hyperlocal, written for a
reader with no prior knowledge of private networking. When you have finished, you
will have a server running the administration panel and a set of machines that
can reach one another directly and privately from any location.

Allow approximately one hour for the server and approximately ten minutes for
each machine you add.

This document tells you what to do. [`architecture.md`](architecture.md) tells
you how the system works, in diagrams; read it if you would rather understand
the mechanism before following the steps.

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

Each machine is assigned a permanent private address, such as `10.99.0.3`.
These addresses exist only within your network. Once installation is complete,
the command `ssh you@10.99.0.3` connects to that machine whether it is in the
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

Open **https://hyperlocal.yourdomain.com** in a browser and sign in.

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

# Part 3 — Add your machines

Adding a machine takes one command. The control plane serves an installer with
its own address already substituted in, so the machine needs no prior
configuration and nothing has to be copied onto it.

## Before you start

**Perform this step in:** the admin panel.

The installer downloads the agent from your control plane, so the control plane
needs to know where the builds are published. Go to **Administration → System
settings → Agents** and set the release repository and a read-only access token
for it. Leave the release tag blank to track the newest build.

The token stays on the control plane. It resolves each download on the device's
behalf, so no machine ever holds a credential for your repository.

Confirm it works before touching a machine. A `302` is what you want; a `424`
means the setting is missing or the token cannot see the repository, and the
response body says which.

```bash
curl -s -o /dev/null -w "%{http_code}\n" \
  https://hyperlocal.yourdomain.com/agent/download/linux-amd64
```

## Run the installer

**Perform this step on:** each machine you are adding.

```bash
curl -fsSL https://hyperlocal.yourdomain.com/install.sh | sudo sh
```

```powershell
# Windows, from an elevated PowerShell
irm https://hyperlocal.yourdomain.com/install.ps1 | iex
```

The installer works out which build the machine needs, installs WireGuard if it
is missing, downloads the agent, registers a service so it survives a reboot,
and opens the tunnel port in the host firewall when one is active. On macOS it
also adds the packet-filter anchor the agent's rules load into.

Re-running it on a machine that has already joined upgrades in place, keeping
that device's identity, address and keys.

## Approve the code it shows you

**Perform this step in:** the admin panel.

The machine prints a short code and waits.

```
To add this machine, open:

    https://hyperlocal.yourdomain.com/activate

and enter this code:

    UYTU-9W7Y

Waiting for approval — this code expires in 15 minutes.
```

Open that page, type the code, and choose the network and tags the machine joins
with. It connects within a few seconds.

The code uses an alphabet with no characters that look alike, so it survives
being read aloud to somebody sitting at the machine. Because you choose the tags
at approval, a machine still cannot place itself into a policy group.

> **Approve only a machine you are expecting.** An activation request is
> unauthenticated — that is what lets a machine with no credential ask to join —
> so the hostname and operating system shown are what that machine claimed, not
> anything verified.

## Machines with nobody at a keyboard

**Perform this step in:** the admin panel, then on the machine.

For an unattended install, create an enrollment token under **Network →
Enrollment tokens** and pass it instead. The machine joins without waiting.

```bash
curl -fsSL https://hyperlocal.yourdomain.com/install.sh | sudo sh -s -- --token hl_YOURTOKEN
```

```powershell
$env:HYPERLOCAL_TOKEN = 'hl_YOURTOKEN'; irm https://hyperlocal.yourdomain.com/install.ps1 | iex
```

A token carries the tags it was created with, so a machine using one joins the
policy group you chose in advance. Its value is shown once and cannot be
retrieved afterwards.

## Devices that cannot run the agent

**Perform this step in:** the admin panel.

A tablet, a phone or a router speaks WireGuard but has nowhere to put a daemon.
Go to **Network → Add a device by QR code**, choose the network and tags, and
scan the code with the WireGuard app.

The key pair is generated in your browser and only the public half is sent, so
the control plane holds nothing that could build a tunnel.

Such a device is an ordinary peer — it appears in the other machines' peer maps,
which is what makes their firewalls grant it. What it does not get is what the
agent provides: the configuration is a snapshot, so export again after a policy
change, and nothing on the device enforces the outbound half of a rule. See
[`install.md`](install.md) for the full comparison.

## Building the agent yourself

**Perform this step on:** any machine with Go 1.22 or newer.

Only if you would rather not use a published build. The installer downloads one
by default.

```bash
cd agent
make release
ls ../dist/
```

That produces a binary for every supported platform. `install.sh` accepts
`--binary` to point at one of them.


# Part 4 — Verify the network

**Perform these steps on:** any two client machines.

Each device now displays an allocated address such as `10.99.0.2` on its page
in the admin panel. From one machine, contact another.

```bash
ping 10.99.0.2
```

If your policy permits SSH, connect.

```bash
ssh you@10.99.0.2
```

Each device page in the admin panel also displays connection commands that you
can copy directly.

```
ssh dev@10.99.0.2
ssh -t dev@10.99.0.2 'tmux new-session -A -s main'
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

### A machine is reachable but its last heartbeat never updates

The tunnel and the agent are separate. On Windows the tunnel is a service
installed by `wireguard.exe /installtunnelservice`, on Linux it is the `wg0`
interface, and both keep carrying traffic with the agent stopped. A machine you
can still reach over SSH but which never reports is almost always an agent that
is not running.

```bash
sudo systemctl status hyperlocal-agent                          # Linux
Get-ScheduledTask -TaskName HyperlocalAgent | Get-ScheduledTaskInfo   # Windows
```

On Windows, `Start-ScheduledTask -TaskName HyperlocalAgent` from an elevated
prompt restarts it; if the task is missing altogether, re-run the installer.
Heartbeats arrive every minute, so the panel catches up within about a minute.

A Windows laptop set up by an earlier version of the installer has one more
cause: its task was registered with Task Scheduler's defaults, which stop the
agent when the charger is unplugged and refuse to start it on battery. The
symptom is a machine that works at home and times out elsewhere, because the
tunnel keeps pointing at the address it used on your own network. Re-running
the installer replaces the task with one that runs on battery and restarts the
agent within five minutes of it stopping, and keeps the device's identity.

A machine's clock no longer causes this. Liveness is measured by the control
plane's clock, so a heartbeat that arrives counts however wrong the device
believes the time to be. Earlier versions took the device's word for it and
refused anything older than the last heartbeat stored, which meant a clock that
slipped backwards left a device permanently offline in the panel while its
tunnel carried traffic perfectly well.

A clock that is out is now shown rather than acted on: the device page carries a
**Clock** badge reading, for instance, `3 weeks behind`, once the difference
exceeds two minutes. It is still worth fixing — timestamps in that machine's
logs will not line up with the rest — but it no longer hides the device.

```bash
timedatectl set-local-rtc 0 && timedatectl set-ntp true   # Linux
w32tm /resync                                             # Windows
```

`timedatectl` is usually the fix when a machine dual-boots or keeps local time
in its hardware clock: the operating system reads that clock as UTC and the
device reports hours out.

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
