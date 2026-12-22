# ISPConfig REST API

A modern, contract-first REST API for [ISPConfig 3.3 and 3.4](https://www.ispconfig.org/), built on Laravel 12. It exposes ISPConfig's full administration surface — clients, DNS, mail, sites, servers, monitoring, and system configuration — as ~270 industry-standard REST endpoints, while remaining a first-class citizen of ISPConfig's own change-management system.

## How it works

The API connects directly to ISPConfig's `dbispconfig` MySQL database, but **never modifies ISPConfig tables directly**. Every write is journaled through ISPConfig's `sys_datalog` table in the exact byte format the legacy interface produces, so ISPConfig's server daemons pick up and apply changes precisely as if they came from the built-in panel. Behavioral parity with the legacy interface (validation rules, derived fields, side effects, cascades) is reverse-engineered from the ISPConfig source and enforced by tests.

The OpenAPI 3 contract in [`api/`](api/) is the source of truth — the PHP implements it, not the other way around. Explore it live at `/api/documentation` (Swagger UI).

See the [changelog](CHANGELOG.md) for release notes and upgrade requirements.

## Requirements

- PHP ≥ 8.3
- Composer
- Network access to an ISPConfig 3.3 or 3.4 MySQL database (`dbispconfig`) — reverse-engineered against 3.3.0p1,
  validated live against 3.3.1p1 and 3.3.2p1, tested against the schemas of 3.3.2p1 and 3.4.0

## Extensions

Features beyond ISPConfig's own administration surface ship as extensions (spec 058), installed into
`extensions/NAME` and loaded when compatible with this release:

- [ispconfig-rest-hosting](https://github.com/FELDSAM-INC/ispconfig-rest-hosting): database import/export/copy,
  website logs and runtime/PHP settings, scheduled task output logs, file manager and WordPress tools, website WAF,
  product PHP policies and PHP-FPM limits, DNS catalog zones for secondaries, and the server tools that install
  their workers on the ISPConfig servers. These were part of this repository up to 1.0.7.

```bash
sudo ispconfig-rest extension:install hosting [--branch NAME | --tag VERSION]
```

An extension describes itself in `extension.json` (version, supported releases, PSR-4 autoload, service providers,
command-line files); its providers add routes, migrations and hooks (`App\Extensions\Hooks`) to core resources,
and its `api/` directory adds paths and fields to the served OpenAPI document.

Related projects:

- [DNS challenges with certbot and acme.sh](https://github.com/FELDSAM-INC/ispconfig-acme-dns): plugins for servers
  outside ISPConfig that obtain Let's Encrypt certificates (also wildcards) for domains whose zones ISPConfig hosts,
  with keys limited to that.
- [ispconfig-ansible](https://github.com/FELDSAM-INC/ispconfig-ansible) installs ISPConfig multiserver setups (panel
  with this API, web, database and DNS servers) with the ISPConfig autoinstaller, and secondary DNS servers.

## Install on an ISPConfig server (recommended)

Run the installer on your existing ISPConfig 3.3 or 3.4 host and it wires everything up:

```bash
curl -sSL https://raw.githubusercontent.com/FELDSAM-INC/ispconfig-rest/main/install.sh | sudo bash
```

What it does:

- **Reads the runtime database credentials** from ISPConfig's own config
  (`/usr/local/ispconfig/interface/lib/config.inc.php`).
- **Creates the API-owned `api_keys` table using a privileged (root) DB login** —
  by default MySQL root over the local unix socket, exactly as ISPConfig's own
  installer does — so the runtime user needs no `CREATE` right and nothing about
  ISPConfig is modified. If root needs a password, use `--db-admin-pass-file`
  with a root-owned mode-0600 file containing one password line. Runtime overrides
  can use `--db-pass-file`; interactive runtime passwords use a hidden prompt.
  Password contents must not be passed as command-line arguments. Runtime overrides preserve
  unspecified ISPConfig connection fields. A dedicated runtime DB user is required; `root`
  is accepted only for privileged migrations, never as the runtime account.
- **Detects your web server** (Apache or nginx) and creates a **dedicated
  php-fpm pool plus an isolated web-server instance** on its own HTTPS port (default 8090) that
  **reuses the ISPConfig panel SSL certificate** (`ispserver.crt`/`.key`/`.bundle`) —
  the same php-fpm serving model ISPConfig uses for its own sites. The vhost is
  standalone under `ispconfig-rest-web.service`, with its own configuration, PID and logs.
  Its workers use the API account and connect to a mode-0600 FPM socket. Only `public/index.php`
  is exposed as a PHP entry point. Existing API vhosts are disabled when rerunning the installer;
  ISPConfig's interface (8080), apps (8081) and tenant vhosts keep their own services. Both web-server modes require
  php-fpm and use the dedicated `ispconfig-rest` account by default. Never share
  the API account with other sites or tenant code; it can read the API's database credentials.
- **Opens the port in ISPConfig's own firewall** — it adds the port to the
  server's `firewall` record through the datalog, so ISPConfig's firewall plugin
  (bastille/ufw) reconfigures natively. It never creates a firewall record where
  none exists (that would restrict the firewall to only this port); if ISPConfig
  isn't managing the firewall it falls back to an active ufw/firewalld.
- **Aligns the API timezone with the server** — `APP_TIMEZONE` follows the system
  timezone, because ISPConfig writes traffic dates in local time; `--timezone TZ` sets it
  explicitly. `ispconfig-rest update` keeps an automatically chosen timezone in sync (after upgrading
  from a release without it, run `update` twice) and `ispconfig-rest status` shows it.
- **Registers `ispconfig-rest`** in your PATH and offers to mint an admin key.
- **Optionally installs extensions** with `--extension hosting` (or `hosting@v1.0.0`), whose tables are
  created with the same privileged login.

Every prompt has a flag and `ISPC_REST_*` env var for unattended installs — see
`sudo ./install.sh --help`. Reference templates live in [`deploy/`](deploy/):
[Isolated Apache configuration](deploy/apache-vhost.conf.example),
[Isolated nginx configuration](deploy/nginx-vhost.conf.example),
[php-fpm pool](deploy/php-fpm-pool.conf.example).

### Managing the installation

```bash
ispconfig-rest status                        # service state, version, DB connectivity
ispconfig-rest update                        # update the registered branch or release
ispconfig-rest update --branch main          # select stable updates
ispconfig-rest update --tag v1.4.1            # select a specific release
ispconfig-rest key:create "my integration"   # mint an admin key
ispconfig-rest key:create "acme" --client-id 42   # mint a client-scoped key
ispconfig-rest key:list --client-id 42       # list keys (never shows secrets)
ispconfig-rest key:revoke 17                 # revoke (deactivate) a key
ispconfig-rest firewall:allow 8090           # open a port in the ISPConfig firewall
ispconfig-rest extension:install hosting     # add an extension (also: extension:update, extension:list, extension:remove)
ispconfig-rest restart | logs -f | version | uninstall
```

`update` also updates installed extensions, each on its own channel (branch or pinned release). Commands an
extension adds (for example `server-tools` of the hosting extension) are listed by `ispconfig-rest help`; they
run as root only from copies of its verified published commit, never from the web-owned checkout.

Pending migrations of the API and its extensions (`update`, `extension:install`, `extension:update`) run with a
privileged database login, because the runtime user has no `CREATE` right: as root, from a fresh copy of the
verified published commits with their own dependencies, never from the web-owned checkout or its `.env`. The login
is the MariaDB maintenance login of `/etc/mysql/debian.cnf` (the ISPConfig autoinstaller keeps root's password
there), otherwise MySQL root over the local socket; give another with `--db-admin-user NAME` and
`--db-admin-pass-file FILE` (a root-owned mode-0600 file with one line). The database comes from
`/etc/ispconfig-rest/install.conf` (`DB_HOST`, `DB_PORT`, `DB_NAME`, recorded by the installer since 1.4.4) or
ISPConfig's interface configuration. A root-owned `composer` in `PATH` is required for this step.

The updater follows the branch or tag recorded in root-owned
`/etc/ispconfig-rest/install.conf`. Use `--branch main` to follow stable updates,
or `--tag VERSION` to select a pinned release. Manual changes to the runtime
checkout cannot change this registered channel. `version` and `status` still
report the actual checkout. Root-executed manager and extension files must match
the exact commit fetched from the registered trusted ref; an older ancestor is
rejected. Updates preserve local edits and reject divergent local commits.
Untracked runtime files such as `.env` and `.composer/` are preserved.

**Updating an older manager:** install the verified v1.4.1 manager before using these
security checks. Versions v1.0.2–v1.4.0 inferred channels from the writable checkout;
v1.4.1 uses root-owned channel state and explicit flags. See the [release upgrade
notes](CHANGELOG.md) for migrating existing web services and runtime identities.

## Manual / development installation

```bash
git clone https://github.com/FELDSAM-INC/ispconfig-rest.git && cd ispconfig-rest
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env` with your ISPConfig database credentials (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`), then create the API's own key table and mint a key:

```bash
php artisan migrate            # creates API-owned tables only — ISPConfig tables are never migrated
php artisan api:key:create "my integration"
```

Run the development server with `php artisan serve`.

## Authentication

Every request requires an API key in the `X-API-Key` header. Keys are stored SHA-256-hashed and bound to an ISPConfig `sys_userid`/`sys_groupid`, which all datalogged changes are attributed to.

```
X-API-Key: isp_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

For local development, setting `API_DEV_KEY` in `.env` enables a fixed key that authenticates as the ISPConfig admin (local/development/testing environments only).

### Permission scope

Each key is bound to an ISPConfig user, and access follows ISPConfig's own `sys_perm_*` model:

- A key for the **admin** user (`sys_userid` 1) has unrestricted access — the default when you mint a key without `--client-id`.
- A key bound to a **client or reseller** (`php artisan api:key:create "label" --client-id=N`) sees and mutates only the rows that user's AUTHSQL grants (own rows, rows in its groups, world-readable rows). Rows it cannot read return `404`; rows it can read but not modify return `403`. The admin-only modules — `servers`, `system`, `monitor`, and `resellers` — return `403` in full. On create, the key's identity is stamped onto the row; client-supplied `sys_userid`/`sys_groupid` values are ignored.

Scoped keys are also bound by their client's **resource limits** (`client.limit_*`): creating past a booked cap (e.g. `limit_maildomain`, or `limit_dns_record` for DNS records counted by the account's group) returns `403`, and quota-sum limits (mailbox/web/database quota) are enforced on create and update. Resellers are additionally capped by their own limits. Admin keys are unaffected.

Scoped keys may only place new websites (vhosts), mail domains, databases and DNS zones on servers assigned to their account (`web_servers`, `mail_servers`, `db_servers`, `dns_servers` on the client row; resellers use their own row). When `server_id` is omitted, the first assigned server is used; an unassigned or nonexistent server returns `422` on `server_id` with the same message. Secondary DNS zones always use the account's `default_slave_dnsserver`, fetchmail jobs the destination mailbox's server, and fetchmail destinations must be mailboxes the key can read. Scoped keys cannot move DNS zones or secondary zones to another server. `GET /api/v1/me/servers` lists the servers a key may use, with the default marked. Resellers created through the API have no server lists until an admin assigns them.

Scoped keys are also bound by their plan's **website options**, as in the ISPConfig interface (the acting account's own client row; resellers use their own):

- `ssl`, `ssl_letsencrypt`, `cgi`, `ssi`, `perl`, `ruby`, `python`, `errordocs`, `directive_snippets_id` and `subdomain: "*"` need the matching `limit_*` option, and `suexec: false` is refused when `force_suexec` is set (`422` on the field). Options outside the plan are also switched off on every save, as the interface does.
- `php` must be one of the modes allowed by the system and client `web_php_options`; when omitted on create, `fast-cgi` is used if allowed, else the first allowed mode. `server_php_id` must be an active version on the website's server, public or the account's own, that supports the mode; when the server hides the default version, a real version is required and the first available one is used when omitted.
- The Options-tab settings (`allow_override`, `pm*`, `php_open_basedir`, `custom_php_ini`, `*_directives`, ports, `log_retention`, jailkit fields…) cannot be changed unless the key is a reseller and `reseller_can_use_options` is enabled; the SSL-tab fields (`ssl_state` … `ssl_domain`) need `limit_ssl`. Plain client keys cannot change `domain`, `ip_address`, `ipv6_address` or `vhost_type` of a website.
- Uploading or deleting a certificate (`/ssl`) returns `403` without `limit_ssl`; renewing also needs `limit_ssl_letsencrypt`.

Only values that differ from the stored (or default) value are checked, so repeating a website's current settings is accepted. Admin keys are unaffected.

A panel can read these rules with the customer's own key: `GET /api/v1/me/capabilities` returns the plan's website options, the allowed PHP modes (and the mode a new website gets) and whether the account is locked or canceled; `GET /api/v1/me/php-versions` lists the PHP versions the account's websites may use per web server and mode (`server_id`, `mode`), starting with the server's default version unless the server hides it. Reseller keys may pass `client_id` for one of their clients; admin keys must pass it.

The capabilities also carry `mail`: whether autoresponders and mail filters can be changed, whether a spam filter level can be chosen, whether DKIM is available on the account's mail servers, whether mailboxes log in with a custom name, and the mailbox password policy. `GET /api/v1/me/mail-settings` returns what a mail program needs for each mail server of the account (server name, IMAP 993 and POP3 995 with SSL/TLS, SMTP 587 with STARTTLS and 465 with SSL/TLS, webmail address) plus the same password policy. Client and reseller keys cannot write autoresponders or mail filter settings when the installation hides those mailbox tabs (403 `feature-not-allowed`), and never custom mail filter scripts (`custom_mailfilter`, administrator keys only). `GET /api/v1/usage/summary` also counts catch-all addresses, mail alias domains, mail filter rules and fetchmail accounts.

The capabilities further carry `sites`: the name prefixes new databases, database users, FTP, SSH and WebDAV accounts of the account receive (already resolved, so a panel can show the full name before the first entry exists), the plan's database quota cap and remote-access permission, whether SSH access is available, with which isolation modes and which credential the installation accepts for SSH accounts (`sites.shell.authentication`: `password_or_key`, `password` or `key`), and which kinds of scheduled task the account may create with which shortest interval. Those task rules are enforced: for client and reseller keys a schedule running more often than `limit_cron_frequency` is refused with 403 `limit-reached`, and a command that is not a URL is refused with 403 `feature-not-allowed` (`limit_cron_type`) when the plan allows URL tasks only. `GET /api/v1/usage/summary` counts database users against `limit_database_user`, the cap that endpoint already enforced.

`GET /api/v1/me/hosting-addresses` gives a panel what it needs to point domains at the hosting: per web and mail server of the account the public IPv4 and IPv6 addresses for A and AAAA records (the server's addresses shared with all clients or dedicated to this client; private, loopback, link-local and reserved addresses and other clients' dedicated addresses are never listed) and the mail server name for MX records, plus for each DNS server the name servers to hand to a registrar (the server and its mirrors, then the installation's external DNS servers, as ISPConfig's zone import composes them). Reseller keys may pass `client_id` for one of their clients; admin keys must pass it.

`GET /api/v1/me/hosting-links` returns the two tool addresses a panel offers next to databases and FTP accounts: the database administration address per database server of the account (the installation's `phpmyadmin_url` with `[SERVERNAME]` resolved — a `[DATABASENAME]` placeholder is left for the consumer to replace with the database's own prefixed name), and the web file manager address verbatim (`webftp_url`). Each part carries `available`, which follows the interface's own switch (`dblist_phpmyadmin_link`) and whether an address is configured, so a panel hides a button instead of showing a dead link. No other system configuration becomes readable for scoped keys.

DNS zones and records follow the panel's own rules (spec 033): the dynamic update ACL (`update_acl`) can only be set with an administrator key, and renaming a zone (`origin`) needs an administrator or reseller key — a scoped key that changes either gets `422` with `error_types.<field>` = `feature-not-allowed`, while re-sending the stored value is accepted (`xfer`, `also_notify` and the DNSSEC fields stay writable for every key). For every key type the API also refuses, as the ISPConfig forms do, an identical MX, TLSA or DKIM record in the zone and a second SPF record for the same name.

`GET /api/v1/dns/zone-templates` lists the zone templates the DNS wizard offers: every key sees the templates marked visible, whoever owns them, exactly as the ISPConfig wizard does, while `/api/v1/dns/templates` keeps its row-level scoping and administrator-only writes. `POST /api/v1/dns/soa/from-template` expands one of them into a complete zone — placeholders replaced, the zone written inactive, every template record created, then the zone activated — in one transaction and one `X-Change-Set-Id`. Every placeholder the template declares must be supplied (legacy writes a literal `{IP}` into the zone when one is missing), and the account's DNS zone and DNS record limits are both enforced for the whole batch before anything is written, unlike the ISPConfig wizard, which checks only the zone limit. `dkim` adds the published DKIM record of the domain's mail domain when the key can read one, and `dnssec` creates the zone with signing requested.

`GET /api/v1/dns/soa/{id}/dnssec` reports whether a zone is signed and returns the DS record its registrar needs — parsed out of the notes ISPConfig's DNS server writes — together with the published DNSKEY records. `state` is `off`, `pending`, `signed`, or `unavailable` when the zone's DNS server is mirrored: ISPConfig signs on the master only, so the panel hides DNSSEC there and the API refuses to switch it on, with `422` and `error_types.dnssec_wanted` = `feature-not-allowed` (switching it off, and re-sending the stored value, stay accepted). Signing is still switched with `PUT /api/v1/dns/soa/{id}` and `dnssec_wanted`; switching it off keeps the keys ISPConfig generated, so the DS record stays valid if it is switched back on. The raw `dnssec_info` column is returned to administrator keys only — on PowerDNS installations it carries a log of the commands the server ran, so client and reseller keys get `null` and read the parsed records instead.

Customer keys can choose the spam filter level of their mailboxes and mail domains: `PUT /api/v1/mail/users/{id}/spamfilter` with `policy_id` (0 = inherit) and `POST`/`PUT /api/v1/mail/domains` with `spamfilter_policy_id` (0 = no policy); both are also returned on reads. Only levels listed by `GET /api/v1/mail/spamfilter/policies` for that key are accepted. The level is stored in the mailbox's or domain's spam filter user row, as ISPConfig does.

`POST /api/v1/mail/domains/{id}/dkim` generates a DKIM key pair on the server (key size from the mail server's `dkim_strength`, optional `selector`), switches DKIM on and publishes the TXT record when the domain's DNS zone is hosted here; `GET /api/v1/mail/domains/{id}/dkim` returns the status, public key and DNS record. Generation returns `409` when the mail server has no DKIM key directory. Switch DKIM off with `PUT /api/v1/mail/domains/{id}` `{"dkim": false}`. The private key is never returned to client and reseller keys, neither by the DKIM endpoints nor by the mail domain resource.

Mailboxes expose `disableimap`, `disablepop3`, `disablesmtp` and `disabledeliver` (switching IMAP off also disables Sieve, switching delivery off also sets the LDA/LMTP flags); customer keys of a locked account cannot switch sending back on. Mailbox passwords on `POST /api/v1/mail/users`, `PUT /api/v1/mail/users/{id}` and `PUT /api/v1/mail/users/{id}/password` must satisfy the installation password policy for every key type (`min_password_length`, default 8, and `min_password_strength` with the ISPConfig strength scale, or ASCII-only mode); refusals use the ISPConfig messages.

References inside a request body follow the same read scope: for client and reseller keys, the mail domain of a mailbox, forward, alias, catch-all or alias domain, an alias's destination mailboxes, the parent website of subdomains, FTP/shell/WebDAV users, cron jobs, protected folders and databases, a database's users, a folder user's folder, a DNS record's zone and an allow/deny list entry's spam filter user must all be visible to the key. A reference the key cannot see is rejected exactly like a nonexistent one (`400`, `404` or `422` as for a missing value).

Only administrators may change a customer's parent reseller or grant/change reseller capacity. Resellers may
assign templates they can read to clients they can update. Retrieving a website's TLS private key through `/ssl`
requires update permission; the SSL status endpoint remains available with read permission.

### Keys limited to ACME challenges

`ispconfig-rest key:create NAME --acme [--zone example.com]... [--client-id N]` creates a key that can only publish
DNS-01 challenges (`/dns/acme-challenges`) and read their change status and its own identity; every other request
returns `403`. It keeps the bound identity, so with `--client-id` it only uses that client's zones, and `--zone`
narrows it to the listed zones. Over HTTP: `POST /system/api-keys` with `access: "acme"` and `zones`. Keys report
`access` (`full` or `acme`) and `zones` in `/system/api-keys` and `/me`. The certbot and acme.sh clients are in
[ispconfig-acme-dns](https://github.com/FELDSAM-INC/ispconfig-acme-dns).

Change status is limited to changes created by that exact ACME key. Treat the returned change ID as opaque;
IDs created before key binding was introduced are unavailable to ACME keys after upgrading. A full key with
the appropriate identity can still read those older changes.

### Managing keys over HTTP

Admin keys manage keys remotely under `/system/api-keys` (client and reseller keys receive `403`):

- `POST /system/api-keys` with `{"name": "...", "client_id": 42}` creates a key bound to the client's
  control-panel identity; omit `client_id` for an admin key. The plaintext `key` is returned **only in this
  response**.
- `GET /system/api-keys` lists keys (filters `client_id`, `active`, and `name` with `*` wildcards);
  `GET /system/api-keys/{id}` shows one. The key and its hash are never returned.
- `PUT /system/api-keys/{id}` renames a key or sets `active` to revoke or re-activate it;
  `DELETE /system/api-keys/{id}` deletes it. A key cannot revoke or delete itself (`409`).
- Deleting a client with `DELETE /clients/{id}` deactivates the client's keys.

Any valid key can call `GET /me` to read its own identity and scope.

The response also includes `panel_url`, the public ISPConfig login address. The API discovers the protocol and port
from the master's active ISPConfig Apache/nginx vhost and uses its explicit server name or the hostname in `APP_URL`.
It never uses the incoming Host header. If the vhost cannot be read or the result is ambiguous, the field is null.
For a reverse proxy or a custom public address, set `ISPCONFIG_PANEL_URL` in the API's `.env` and rebuild the config
cache. This exposes only the login URL, without credentials or other ISPConfig configuration.

Domain names on ISPConfig's domain blacklist (`/usr/local/ispconfig/security/domain.blacklist`, or the `.custom` file
next to it) cannot be used for zones, mail domains, transports, websites or client domains, by any key (ISPConfig 3.4).
ISPConfig 3.4 keeps that folder readable for root and its own group only. When the API cannot read the list, or on
ISPConfig 3.3, which has none, the list that ISPConfig 3.4 ships applies. To use an own list, copy it to a file the
API can read and set `API_DOMAIN_BLACKLIST` to its path.

Apache, nginx and proxy directives of client and reseller keys (resellers with the Options tab) pass ISPConfig's
directive blacklists (`apache_directives.blacklist` and `nginx_directives.blacklist`, or their `.custom` files) in
`API_DIRECTIVE_BLACKLIST_DIR` (default `/usr/local/ispconfig/security`). When the API cannot read them, the patterns
ISPConfig 3.4 ships apply. Admin keys are exempt, as ISPConfig's remote API users are.

## Conventions

- **Lists**: `GET /api/v1/{module}/{resource}?limit=25&offset=0&sort=domain&order=asc` returns `{ "data": [...], "meta": { "total", "limit", "offset" } }`. Unknown query parameters are rejected with `400` — filters are never silently ignored.
- **Errors**: RFC 9457 `application/problem+json` — `{ "type", "title", "status", "detail" }`, plus an `errors` map on validation failures (`422`).
- **Problem types**: refusals an integration acts on carry a stable `type` URI instead of `about:blank` (spec 023, [docs/problems.md](docs/problems.md)): `…/docs/problems.md#account-locked`, `#limit-reached` and `#quota-exceeded` (403, with a `limit` member — `name`, `scope`, `max`, `used`, plus `unit` and `requested` for quotas), `#feature-not-allowed` (403, with `feature`, the client limit column) and `#validation-failed` (422), whose `error_types` map marks fields refused as `feature-not-allowed` or `server-not-assigned`. Status codes, titles and details are unchanged; compare the `type`, not the text.
- **Status codes**: `200` read/update, `201` create, `204` delete, `400/401/404/409/422` as problem+json.
- **Let's Encrypt outcome**: `GET /api/v1/sites/web-domains/{id}/ssl/status` reports `none`, `requested`, `issued` or `failed` for a website's free certificate. ISPConfig switches Let's Encrypt back off without a journal entry when issuance fails, so the state is derived from the enabling change, its processing status and the current flags. Failure reasons (`domain_not_reachable`, `issuance_failed`, `certificate_not_found`, `client_unavailable`) need the server log level set to Warning or Debug (System → Server Config → Server → Log level); otherwise the reason is `unknown`. Certificate validity is returned only when the API can read `<document_root>/ssl/<domain>-le.crt` (single-server installations).
- **Async writes**: a successful write confirms the `sys_datalog` journal entry; ISPConfig's daemons apply it within their next cycle (typically ≤ 1 minute). Every write that journaled at least one entry returns an `X-Change-Set-Id` header; any key polls `GET /api/v1/changes/{id}` until the status is `applied`, `failed` or `stalled`, or lists its pending and failed changes with `GET /api/v1/changes?status=pending`. No-change updates, validation failures and writes to API-owned data (API keys) return no header. `/monitor/data-logs` stays the admin view of journal payloads.
- **Booleans**: ISPConfig's `y/n` enum columns are exposed as JSON booleans and stored in the column's native case.

## Modules

| Module | Resources |
|--------|-----------|
| `clients` | clients, resellers, client domains, templates, template assignments, circles |
| `dns` | zones (SOA), records (incl. SPF/DKIM/DMARC stored as TXT like legacy), slave zones, templates |
| `mail` | domains, mailboxes (+ autoresponder/cc/filters/password/spamfilter sub-resources), forwards, alias domains, fetchmail, transports, relay domains/recipients, access rules, content filters, spamfilter config/policies/users/wblist |
| `sites` | web domains (+ SSL, Let's Encrypt status, backups, backup jobs and backup settings sub-resources), child domains, FTP/shell users, databases, database users, cron jobs, web folders/folder users, WebDAV users |
| `servers` | servers, per-section server config, firewall, IP addresses, IP mappings, PHP versions |
| `system` | global config panels, directive snippets, DNS CAA policies, resync |
| `changes` | processing status of journaled writes: change sets, pending/failed list, record view (every key) |
| `me` | what the calling key's account is and may do: identity, assigned servers, capabilities, PHP versions, mail settings, hosting addresses and links, and a backup overview of the account's websites — all read-only (every key) |
| `usage` | read-only usage statistics: plan summary against limits, website/mailbox/database usage, traffic history, and collector freshness (how often each figure is collected, when it last was, when the next run is due) — every key |
| `monitor` | datalog journal, per-server status, system logs |

## Client lock and cancel

`locked` and `canceled` on `POST/PUT /clients` and `/resellers` carry ISPConfig's lock and cancel side effects:

- **Lock** (`locked` false → true): every website, mail domain, mailbox (receiving and sending), forward, fetchmail entry, database, FTP/shell/WebDAV user, protected folder and cron job of the client is disabled through the datalog, and the previous states are kept in the client's lock snapshot (`client.tmp_data`, legacy format — locks are interchangeable with the ISPConfig interface). **Unlock** restores them.
- **Cancel** (`canceled`): disables or enables the client's ISPConfig interface login; services and API keys are not affected. `canceled: true` on create starts with the login disabled.
- Side effects run only when the value changes. Reseller locks affect only the reseller's own services.
- While a client is locked, client and reseller keys cannot re-enable its services or add new ones for it (`403`); admin keys can.
- While a client is locked, client and reseller keys also cannot start, restore or delete its website backups or change backup settings (`403`); listing backups and preparing downloads still work.

## Testing

```bash
php artisan test
```

The suite runs against an in-memory SQLite database with ISPConfig-shaped schemas and asserts, among other things, the exact byte format of every `sys_datalog` payload. CI checks PHP 8.3, 8.4 and 8.5 on `main` pushes and pull requests (`.github/workflows/tests.yml`). The core suite never loads extensions checked out in `extensions/`; each extension runs its own suite inside a core checkout.

## Known deviations from legacy ISPConfig

Deliberate and documented in code where they occur:

- **Interface-session behaviors are not replicated**: `use_domain_module` first-enable domain seeding, `maintenance_mode` session purge, and `session_timeout` → `sys_config` sync are legacy UI-session concerns with no REST equivalent.
- **`resync_client` does not raise the interface plugin event** `client:client:on_after_update` (un-raisable outside the legacy interface); datalog re-emission is performed.
- **`server.config` has two write disciplines, both legacy-faithful**: the server-config endpoints datalog their updates (as `server_config_edit.php` does); the mail `spamfilter/config` endpoint writes without datalog (as the legacy spamfilter panel does).
- **Directive-snippet in-use checks use exact ID matching** — legacy's REGEXP substring-matches (snippet 5 matches "15"); a regression test documents the divergence.
- **DNS CAA policy writes are datalogged** although legacy writes `dns_ssl_ca` with direct SQL (whose insert is broken upstream) — a documented superset.

- **Client cancel applies on create**: `canceled: true` creates the control-panel login inactive; legacy ignores both flags on insert.
- **Client lock and cancel run only when the flag changes** (legacy panel behavior); the legacy remote API re-runs them on every update.
- **Locked clients' services cannot be re-enabled or extended by client and reseller keys** (`403`); legacy allows both.
- **Backups can be downloaded over HTTP** — an addition, not a parity gap: ISPConfig has no HTTP download at all, it only copies an archive into the website's `backup` folder for FTP/SSH. `GET`/`HEAD /sites/web-domains/{id}/backups/{backup_id}/download` streams that copy. It works because ISPConfig adds the web server user to every client group (how Apache serves the 0750 client directories), so the copy is readable by the API; the archives under the server's `backup_dir` stay root-only and are never touched. Where that does not hold — hardened permissions, a different runtime user, or a backup stored on another server — the endpoint answers `409 download-not-readable` and the backup reports `download.http: false`. HTTP streaming also requires a canonical document root and Linux `/proc/self/fd` access to verify the opened archive; if descriptor verification is unavailable, use FTP/SSH. The API never changes permissions to make itself able to read, and it refuses any path that leaves the website's backup folder.
- **Website plan options are refused explicitly**: client and reseller keys get `422` for options outside their plan and for administrator-only settings, which the interface only hides or silently resets; PHP mode and version lists, read-only domain fields and the SSL tab are enforced server-side (legacy enforces them in the form only).

## Upgrade notes

### Password policy for non-mail credentials

From this version the API applies the installation's password policy — `min_password_length` (default 8) and
`min_password_strength` (default 0, no strength requirement) from the system configuration — to every credential
ISPConfig's own forms validate, not only to mailboxes:

| Endpoint | Field |
|---|---|
| `POST /api/v1/clients`, `PUT /api/v1/clients/{id}` | `password` |
| `POST /api/v1/resellers`, `PUT /api/v1/resellers/{id}` | `password` |
| `POST`/`PUT /api/v1/sites/ftp-users` | `password` |
| `POST`/`PUT /api/v1/sites/shell-users` | `password` |
| `POST`/`PUT /api/v1/sites/webdav-users` | `password` |
| `POST`/`PUT /api/v1/sites/web-folder-users` | `password` |
| `POST`/`PUT /api/v1/sites/database-users` | `database_password` |
| `POST`/`PUT /api/v1/sites/web-domains` | `stats_password` |

A weaker value is refused with `422` on that field, carrying ISPConfig's own message, and nothing is written. An
absent or empty value is not judged (optional password fields stay optional, and a blank password on a client update
still means "no change"). Mailbox behaviour is unchanged.

**A compliant generator** produces at least `min_length` characters and reaches `min_strength` on ISPConfig's 1–5
scale, which grows with length and with the number of character classes used (lowercase, uppercase, digits,
symbols) — mixing at least three classes over 12+ characters reaches 5. There is no ASCII restriction for these
credentials (that option applies to mailboxes only). The values in force are readable per account as
`sites.password_policy` of `GET /api/v1/me/capabilities`.

**Before upgrading a production installation**: provisioning integrations that generate weak passwords start failing
immediately, so rolling this out is the operator's decision. Audit the generator against the two values above first.

## Project governance

Engineering rules live in [`.specify/memory/constitution.md`](.specify/memory/constitution.md); per-module specifications in [`specs/`](specs/). The legacy ISPConfig source used as the parity reference is expected (untracked) at `source_code/`.

Security checks, local Codex subscription scans, CI release gates and coverage limits are documented in
[Security checks](docs/security-checks.md). Report vulnerabilities using [the security policy](SECURITY.md).

Web-domain responses include read-only `auto_alias`: the alternate hostname resolved from the hosting server's Website auto alias template, or null when unset/non-linkable. It supports the same four placeholders as ISPConfig's Apache/nginx plugins and each vhost's own ID and domain. The field is available with ordinary website read access; no server configuration is exposed. It does not imply DNS readiness or certificate coverage. See [spec 046](specs/046-website-autoalias/spec.md).

## License

BSD-3-Clause — see the LICENSE file for details.

### Website alias DNS and mail services (045)

Alias creation/update accepts `dns_sync` and `mail_service`. Sending either opts into coordinated services:
a DNS zone is always created or reused under the website's owning client, independently of the mail switch.
The alias DNS zone starts as a copy of the primary when available, or with assigned name servers and web
addresses. Synchronization requires an existing primary zone; it copies record and SOA changes and rejects
direct edits to the alias zone. Disable synchronization to keep and independently edit the copied records.
Opaque TXT/CAA payloads retain their bytes; domain-valued record names and targets are translated to the
alias. DNSSEC keys and signatures are independently generated for each zone. Primary-zone deletion is
refused while synchronized aliases depend on it. Managed website aliases cannot be renamed/reparented.

Mail creates `@alias` → `@primary` routing and requires an existing active primary mail domain. Account
limits and ownership checks apply to every created resource; any failure rolls back the whole operation.
`alias_services` on web domains, `alias_sync` on DNS zones and `domain_alias` on mail domains expose their
relationships. No ISPConfig schema changes are made; links live in `api_alias_services`.

Run migrations before deploying a consuming panel. The database login needs permission to create the
API-owned table (use the installer's privileged migration path when needed). Install/update registers
`/etc/cron.d/ispconfig-rest`, which runs the Laravel scheduler as the API service user every minute.
For an existing installation updated by an older manager, run `ispconfig-rest schedule:install` once.
`php artisan aliases:sync-dns` also performs reconciliation manually. API DNS changes propagate within the
same transaction; changes made directly in ISPConfig are picked up by the next successful scheduled run.
Failures are reported in the API log and retried on the next run; unchanged zones create no datalog noise.

### Combined domain creation

`GET/POST /sites/domain-services` and `POST /sites/domain-services/activate` support
client-account domain registration with optional Webhosting, Mail, DNS, or a shared
alias. No hosting uses the native client-domain registry without provisioning a
vhost. Selected resources and their datalog records are transactional. Existing
services are reused and activation is idempotent. See
[the contract](api/modules/sites/domain-services.yaml). Run migrations first; alias
service metadata now permits a missing DNS zone when DNS was left unchecked.
