# Eir

Deploy tool for Lux/Ivory Environments. Successor-style port of Lunae.

This repository is the tool only. The glossary and ADRs live in the Development workspace, which submodules this repo at `app/`. Environments still receive an `AGENTS.md` from `files/workspace.AGENTS.md` during install.

## Create an Environment

This repository must be **public**. GitHub SSH is not required to fetch Eir; it is required afterwards for private remotes (skills, Application).

```bash
php -r "copy('https://raw.githubusercontent.com/MarkVinkNL/lux__eir/main/install.php', 'install.php');"
php install.php
```

`install.php` runs `git init`, adds this repo as an HTTPS submodule at `eir/`, then `php eir/scripts/setup-workspace.php`:

1. Writes `.config` (local vs server template, then Application git URL) — not committed
2. Ensures GitHub SSH (reuses an existing key, or generates `~/.ssh/id_ed25519` and prints the public key)
3. Adds skill submodules
4. Writes `.gitignore`, `AGENTS.md`, `README.md`, `images/.gitkeep`, `files/.gitkeep`
5. Commits `Setting up workspace`

The copy of `install.php` in the Environment root is not committed. Edit `.config` (database, URL, secrets), then `php eir/run.php`.

Servers always start this way. Do not clone a local workspace onto a server.

## Layout

Eir lives as a git submodule at `eir/` inside an Environment folder:

```
{environment}/
  .config          # secrets + Eir settings (not in git)
  eir/             # this tool
  app/             # Application (own git repo)
  images/
  files/
  last_commit
  deploy.log
  backup/          # previous app/ after Deploy
  new_app/         # ephemeral during Deploy
```

The Environment git repo is a **local workspace**. Locally `app/` is a submodule of that repo so editors show Application git. On servers `app/` is a plain clone so Deploy can swap the directory.

## Usage

```bash
php eir/run.php          # initial install if no app/; else local refresh or server Deploy
php eir/run.php -u       # upgrade Eir (workspace pull only if a remote exists; does not touch app/)
php eir/run.php -f       # force Deploy (ignore last_commit gate)
php eir/run.php -r       # rollback: swap backup/ ↔ app/
php eir/run.php -i       # Import: dump remote MySQL into local DB_* (local only)
php eir/run.php -m       # Import: copy remote images/ and files/ (local only)
php eir/run.php -s       # silent
php eir/run.php -h       # help
```

### Monorepo (`EIR_GIT_SUBDIR`)

When the Application lives in a folder of a larger repository (designs, prototypes, Eir itself next to it), set `EIR_GIT_SUBDIR` to that folder, e.g. `app`. Empty (default) means the repository root is the Application.

- Clone: shallow, sparse clone of only that folder into `{site}--repo/`, then the folder is moved to `EIR_SITE_FOLDER`. The deployed folder has no `.git`.
- Git older than 2.25 has no sparse clone: Eir then makes a shallow clone and checks out only that folder via `core.sparseCheckout`. Same result, larger download.
- Submodules are initialised only inside that folder.
- `last_commit` holds the commit on line 1 and the tree hash of the folder on line 2.
- Commit gate: compares that tree hash with the remote (one-commit, tree-only fetch into `{new}--probe/`), so commits outside the folder do not Deploy. If the probe fails, Deploy proceeds.
- Local: no submodule registration (the folder is either tracked by the workspace itself, or a subdir clone without `.git`).

### First run

If `{environment}/.config` is missing, Eir copies `files/.config.local` or `files/.config.server` and exits. Edit `.config`, then run again.

### Initial install (`app/` missing)

1. Clone `EIR_GIT_REPOSITORY` @ `EIR_GIT_REMOTE_BRANCH` → `app/`
2. Local only: register `app/` as a workspace submodule
3. Compile `.env`
4. `composer install`
5. Local only: optional Import (prompt, or auto when `-i` / `-m`) — dump remote MySQL into `DB_*` and/or copy remote `images/` + `files/`
6. `artisan migrate --force` + `cache:clear` (catch-up after database Import, or empty migrate)
7. Write `last_commit`

### Import (local only)

`php eir/run.php -i` dumps a remote MySQL/MariaDB (`EIR_IMPORT_DB_*`) into this Environment’s `DB_*` database, then runs `migrate --force` for catch-up. Once the dump has succeeded, **all** existing tables and views in the local database are dropped before loading, including tables that do not exist in the source.

`php eir/run.php -m` copies a remote Environment’s media folders (`EIR_IMPORT_SSH_*`) over SSH into this Environment. Enter the path you `cd` to after login, e.g. `production`. Remote `public_images` / `public_files` are used when `images` / `files` are absent, and land in the local `images` / `files` folders. SSH key authentication only (no password prompt). Combine with `-i` to do both.

Interactive only (cannot combine with `-s`). Source settings never enter `app/.env`. Set `EIR_SYS_MYSQL` / `EIR_SYS_MYSQLDUMP` / `EIR_SYS_SSH` / `EIR_SYS_TAR` if those binaries are not on PATH.

Also accepted: `-import`, `-media`, `-import-media`.

### Local (`EIR_SYS_ENV=local`, `app/` exists)

Register `app/` as a workspace submodule if it is not one yet. Compile `.env`; `composer install` if `vendor/` is missing.

### Server (`staging` / `production`, `app/` exists)

Commit gate → clone to `new_app/` → env → composer → migrate → swap `app/` ↔ `backup/`.

Migrate failure aborts without swap. Rollback leaves `last_commit` unchanged.

## Upgrade Eir

Resets `eir/` to `origin/main`. Pulls the workspace only when that git repo has a remote. Does **not** touch Application (`app/`).

```bash
php eir/run.php -u
```

Also accepted: `-upgrade`.

A local workspace may have a remote for backup or another machine. Servers typically have none; `-u` still updates Eir.
