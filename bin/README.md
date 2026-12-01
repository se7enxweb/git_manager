# Backup Manager CLI Scripts

Quick and easy command-line tools for managing backup captions.

## Location
`extension/git_manager/bin/php/`

## Scripts

### 📦 backup-create.php
Create new backup captions.

**Usage:**
```bash
php backup-create.php [type] [options]
```

**Types:**
- `full` - Create full backup (DB + var)
- `db` - Create database backup only
- `var` - Create var directory backup only

**Options:**
- `-d "description"` - Add description
- `-e` - Encrypt backup
- `-p "passphrase"` - Encryption passphrase (required with -e)

**Examples:**
```bash
# Simple full backup
php backup-create.php full

# Database with description
php backup-create.php db -d "Before update"

# Encrypted full backup
php backup-create.php full -e -p "mySecretPass123" -d "Encrypted backup"

# Files only with description
php backup-create.php var -d "Files only"
```

---

### 📋 backup-list.php
List all backup captions.

**Usage:**
```bash
php backup-list.php [options]
```

**Options:**
- `-v` - Verbose (show file details)
- `-s` - Show sizes in human readable format

**Examples:**
```bash
# Simple list
php backup-list.php

# Detailed list with sizes
php backup-list.php -v -s
```

---

### ℹ️ backup-info.php
Show detailed information about a specific backup.

**Usage:**
```bash
php backup-info.php <timestamp>
```

**Examples:**
```bash
php backup-info.php 2026-06-21_20-20-49
```

---

### 🗑️ backup-delete.php
Delete backup captions.

**Usage:**
```bash
php backup-delete.php <timestamp> [options]
```

**Options:**
- `-f` - Force deletion without confirmation
- `-a` - Delete all backups (use with caution!)

**Examples:**
```bash
# Delete specific backup (with confirmation)
php backup-delete.php 2026-06-21_20-20-49

# Force delete without confirmation
php backup-delete.php 2026-06-21_20-20-49 -f

# Delete all backups (requires typing 'DELETE ALL')
php backup-delete.php -a
```

---

### remote.php

The remotes of the installation's git repository: the same as the dashboard's
"Remotes and push" section, with the same checks (names and addresses
validated, a push never forced, git never waiting for a password).

```bash
php extension/git_manager/bin/php/remote.php list
php extension/git_manager/bin/php/remote.php add upstream https://github.com/owner/repository.git
php extension/git_manager/bin/php/remote.php set-url upstream git@github.com:owner/repository.git
php extension/git_manager/bin/php/remote.php rename upstream mirror
php extension/git_manager/bin/php/remote.php remove mirror
php extension/git_manager/bin/php/remote.php fetch origin
php extension/git_manager/bin/php/remote.php push origin [branch]
```

`list` shows each remote's address (without a user name, password or token)
and how the checked out branch stands against it.

### submodule.php

The submodules of the installation's git repository: the same as the
dashboard's "Submodules" section. Adding, changing and removing stage the
change; commit it to keep it.

```bash
php extension/git_manager/bin/php/submodule.php list
php extension/git_manager/bin/php/submodule.php add https://github.com/owner/repo.git extension/repo [branch]
php extension/git_manager/bin/php/submodule.php set-url extension/repo git@github.com:owner/repo.git
php extension/git_manager/bin/php/submodule.php set-branch extension/repo main
php extension/git_manager/bin/php/submodule.php update [extension/repo]
php extension/git_manager/bin/php/submodule.php remove extension/repo
```

## Quick Reference

```bash
# Create full backup with encryption
php backup-create.php full -e -p "pass123" -d "Production backup"

# List all backups
php backup-list.php -v -s

# Get details about specific backup
php backup-info.php 2026-06-21_20-20-49

# Delete old backup
php backup-delete.php 2026-06-21_20-20-49 -f
```

## Notes

- All scripts require eZ Publish environment
- Run from the eZ Publish root directory
- Encrypted backups require passphrase to decrypt
- Timestamps use format: YYYY-MM-DD_HH-MM-SS
- Scripts provide clear error messages and validation

---

### workingcopy.php

The git working copy of one package or extension (`extension/<name>`, a source install below `vendor/`): clone it at
a tag, read its state, update it to another tag with a record for the rollback, roll back, stash. The App Store
(exp_app_store) installs and updates apps with git through the same class, `GitManagerWorkingCopy`.

```bash
php extension/git_manager/bin/php/workingcopy.php status extension/eztags [--json]
php extension/git_manager/bin/php/workingcopy.php tags extension/eztags
php extension/git_manager/bin/php/workingcopy.php clone https://github.com/se7enxweb/eztags.git extension/eztags --ref=v2.4.9 --operation=eztags-install-01
php extension/git_manager/bin/php/workingcopy.php update extension/eztags --ref=v2.4.10 --operation=eztags-update-01 [--local-changes=stash]
php extension/git_manager/bin/php/workingcopy.php rollback --operation=eztags-update-01
php extension/git_manager/bin/php/workingcopy.php stash extension/eztags
php extension/git_manager/bin/php/workingcopy.php records
```

- `update` refuses to run over local changes (it lists them) unless `--local-changes=stash`; the stash stays in
  `git stash list`, named after the operation.
- `--operation=<id>` (8 to 64 letters, digits, `-`, `_`) records what was checked out before in
  `var/git_manager/workingcopies/<id>.json`; `rollback` goes back to it, or moves a clone aside to
  `<path>.rolled-back-<id>` (nothing is deleted).
- `--key=<secret>`: a private repository's SSH private key or HTTPS token, by its name in the secret store
  (Setup > Secrets). It is written to a 0600 file only for the git call that needs it, removed after it, and masked
  in all output.
