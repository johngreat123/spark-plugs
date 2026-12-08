# ATL Console

**Vehicle data and VIN workflow platform** for managing vehicle reference data, trim pricing and spark-plug fitment, with a separate administration console for users, permissions, backups and security monitoring.

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-supported-4479A1?logo=mysql&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-vanilla-F7DF1E?logo=javascript&logoColor=black)
![Framework](https://img.shields.io/badge/framework-none-lightgrey)

---

## Contents

- [Overview](#overview)
- [Features](#features)
- [Technology](#technology)
- [Project structure](#project-structure)
- [Getting started](#getting-started)
- [Configuration](#configuration)
- [Deployment](#deployment)
- [Security](#security)
- [Documentation](#documentation)
- [License](#license)

---

## Overview

ATL Console is a web application used by data staff to decode VINs, maintain vehicle records and record which spark plugs fit which vehicle. It is built on plain PHP 8 and vanilla JavaScript with no framework and no build step, so it runs on standard shared hosting as well as on a local XAMPP installation.

The application has two entry points:

| Console | Path | Purpose |
|---|---|---|
| **Workflow Console** | `/dashboard` | Day-to-day data work: VINs, records, trims, plugs |
| **Admin Console** | `/access` | Users, roles, permissions, backups, activity and security |

---

## Features

### Workflow Console

- **VIN decoding**: resolves full or partial VINs against known patterns, with wildcards, and learns new patterns from saved records.
- **Supplementary records**: create, edit, duplicate, search and report on vehicle records, with bulk import from Excel or CSV.
- **Prefixes**: management of VIN prefix rows.
- **Trim and MSRP**: trims and prices by model year, replicated across a vehicle's production years.
- **Plug Master**: a staged workflow that links each vehicle to its spark plug, cross-references and Autoplus pricing.
- **Plug details and Apref**: row-by-row editing of plug reference data. System fields (personnel, dates, source) are filled in automatically.
- **MAYT and Incomplete VINs**: tracking of vehicles whose processes are not yet complete.
- **Live updates**: other users' changes appear without reloading the page.
- **Responsive layout**: scales from 1366×768 laptops to 4K and ultra-wide screens.

### Admin Console

- **Users and roles**: accounts, bulk upload from Excel or CSV, password resets and session control.
- **Permissions**: a role-by-module matrix with per-user overrides, enforced on every server request.
- **Table monitor**: browse, edit and export an approved list of tables. Sensitive columns are never shown.
- **Backups**: on-demand and scheduled database backups, optionally encrypted.
- **Activity log**: a filterable record of every administrative action, with print and export.
- **Notifications**: messages to all users or to one user, with read counts.
- **Security centre**: a live security log, IP bans and trusted addresses, guard settings, a file-integrity check and a schema health check.

---

## Technology

| Layer | Choice |
|---|---|
| Server | PHP 8 (`declare(strict_types=1)` throughout), no framework |
| Database | MySQL or MariaDB through PDO and [Medoo](https://medoo.in/) |
| Front end | Vanilla JavaScript and CSS single-page consoles |
| Real-time | Server-Sent Events |
| Web server | Apache or LiteSpeed. Every request is routed through `index.php` |

The same code runs on Windows and on case-sensitive Linux hosting: `TablePdo` resolves table names to the server's actual casing.

---

## Project structure

```
index.php           Front controller: routes every request
core/               Framework-free foundation: database, security headers,
                    threat protection, events, settings, application state
controllers/        Workflow Console endpoints (VIN, trim, Plug Master, account, events)
models/             Data access and business rules
views/              Page templates for the Workflow Console
js/, css/           Workflow Console scripts and styles
access/             Admin Console: its own controllers, models, views, scripts and styles
lib/, vendor/       Third-party libraries (DataTables, QR code, Medoo)
scripts/            Command-line tools: deployment build, key rotation, clean-up
storage/            Runtime data: sessions, backups, uploads (never served to the web)
```

---

## Getting started

### Requirements

- PHP 8.0 or later, with the `pdo_mysql`, `mbstring`, `openssl` and `zip` extensions
- MySQL 5.7+ or MariaDB 10.3+
- Apache with `mod_rewrite`, or LiteSpeed

### Installation

1. **Get the code** and place it in the web root, or in a sub-folder of it:
   ```bash
   git clone https://github.com/johngreat123/spark-plugs.git atl
   ```
2. **Create the database** and import the application's schema and reference data.
3. **Create the admin and security tables**:
   ```bash
   mysql -u <user> -p <database> < access/migration.sql
   ```
   The script is idempotent and safe to run more than once.
4. **Create the configuration file** `core/.env` (see [Configuration](#configuration)).
5. **Make `storage/` writable** by the web server.
6. **Open the application** at `/` for the Workflow Console, or at `/access` for the Admin Console.

The application creates any table it is missing the first time it is used.

---

## Configuration

Settings are read from a `.env` file. It is never committed to version control or included in a deployment package. On a server, keep it outside the web root, in an `atl_private/.env` folder one level above the site.

```ini
DB_HOST=localhost
DB_PORT=3306
DB_NAME=your_database
DB_USER=your_user
DB_PASS=your_password

APP_DEBUG=0                      # honoured only on localhost
APP_ENC_KEY=<base64, 32 bytes>   # encrypts two-factor secrets: keep a copy

# Optional
# ACCESS_IP_ALLOWLIST=203.0.113.10        # restrict the Admin Console
# BACKUP_ENC_KEY=<base64, 32 bytes>       # encrypt backups
# SECURITY_TRUSTED_IPS=203.0.113.10       # never rate-limited or banned
# ALERT_WEBHOOK_URL=https://...           # security alerts to Slack, Teams or Discord
```

Generate a key with:

```bash
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

---

## Deployment

A deployment package is built from an allowlist of the files the application needs:

```bash
php scripts/build-deploy.php          # builds doc/deploy/atl_deploy_<date>.zip
php scripts/build-deploy.php --list   # shows what would be included
```

The build:

- excludes configuration secrets, database dumps, logs, backups and uploads;
- clears local session and event files before packaging;
- stops if anything that looks like a secret would be included;
- writes `deploy-manifest.json`, which the Security centre uses to verify the files on the server.

To deploy, extract the package into the site folder on the server and run any database update script supplied with it. On the first request after an upload, the application clears the server's compiled code and page cache once, so the new version takes effect immediately.

---

## Security

Security is built in at every layer:

- **Authentication**: hashed passwords, two-factor authentication (TOTP) with recovery codes, password policy and history, temporary passwords that expire.
- **Sessions**: an isolated session cookie, idle and absolute timeouts, a session registry with remote sign-out, re-authentication before sensitive actions.
- **Requests**: CSRF protection on every write, a strict Content Security Policy and security headers, input validation against each column's type.
- **Threat protection**: login throttling and lockout, rate limiting, scanner and bot detection, automatic and manual IP bans. Each guard can be set to *off*, *monitor* or *enforce*.
- **Integrity**: a file-integrity check against the deployment manifest, a database schema health check and encrypted backups.
- **No caching of data**: no application data is cached on the server or in the browser. Every page and API response is marked not to be stored.

Full details are in [DOCUMENTATION.md](DOCUMENTATION.md#security).

---

## Documentation

[DOCUMENTATION.md](DOCUMENTATION.md) is the complete technical reference:

- module behaviour in detail;
- the database tables;
- every API route;
- the security model and the go-live checklist;
- the full change log.

---

## License

Proprietary. All rights reserved. This code may not be copied, modified or distributed without the owner's written permission.
