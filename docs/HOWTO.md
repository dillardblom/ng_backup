# NG Backup how-to

Step by step: from first install to a tested restore. All commands run as the web user
(`sudo -u www-data php occ ...`, or `docker exec -u www-data <container> php occ ...` in
All-in-One and Docker setups). Replace names in `<angle brackets>` with your own.

## 1. Create the key and the recovery kit

```
occ backup:key:init --label="Main" --delete-delay-days=7
occ backup:key:kit --output=/var/tmp/ng_backup-kit.json
occ backup:key:confirm -u <your-admin-uid> --code=<code shown> --confirm="Yes, I confirm"
```

- The passphrase protects the backup: the location stores the key encrypted with it, so whoever
  can read the location can try to guess it. Use at least 16 characters (five or more random
  words work well) and keep it somewhere other than this server.
- Optional: extra passphrases for other people with `occ backup:key:slot:add --label="..."`.
  Any one passphrase is enough to restore. Removing a slot later does not revoke access for someone
  who kept an old kit and that passphrase (see "Known limitations" in the README).
- The recovery kit (`/var/tmp/ng_backup-kit.json` above) is also required for disaster recovery. The web
  user writes it there; then move it off the server as root, next to the passphrase, and delete the
  copy in `/var/tmp`. The location holds the same encrypted key, but keep the kit anyway: if
  someone damages or deletes the key on the location, the kit is the only way back in.

## 2. Add a backup location

NG Backup uses Nextcloud's External storage backends. Check what your server supports first:

```
occ backup:target:backends
```

Examples:

```
occ backup:target:add offsite amazons3 -a amazons3::accesskey -o bucket=<bucket> -o key=<key> -o secret=<secret>
occ backup:target:add nas sftp -a password::password -o host=<host> -o user=<user> -o password=<pw> -o root=home
occ backup:target:add local local -a null::null -o datadir=/mnt/backup
```

- **SFTP on a Hetzner Storage Box sub-account:** use `-o root=home`, not `/` (see README).
- **FTP:** use a server that accepts absolute paths (for example `pure-ftpd`).
- **SMB:** requires the native `smbclient` PHP extension. The CLI binary alone is not enough (see README).
  `backup:target:add` refuses SMB when the extension is missing.
- **NFS:** not a backend of its own. Mount the export on the server and use the `local` backend
  with the mount point as `datadir`.
- **Uploads at once (S3):** a backup to S3 has 2 uploads in flight by default, which helps over a
  long line or a slow connection. Set 1 to 4 (each upload holds a pack of 32 MB in memory) in the
  web interface (**Edit** next to the location) or with `occ backup:target:uploads offsite 4`.
  Other types of location upload one at a time.

Verify the location before relying on it:

```
occ backup:target:list
occ backup:status
```

A backup that hangs or takes far too long can be stopped. `backup:status` shows the run number;
the command waits until the step in progress is finished, then the process working on the run
stops, and the next cleanup removes what it stored:

```
occ backup:cancel 7
```

Changed password, new host name, or moved the repository? Edit the location instead of adding a
new one, so its history stays (in the web interface: **Edit** next to the location). The new
settings must lead to the same repository; options you do not pass keep their value:

```
occ backup:target:edit nas -o password=<new pw>
```

## 3. Run the first backup

```
occ backup:run offsite -l first
occ backup:list
```

Later runs upload only changed data. An unchanged run uploads (almost) nothing; the output shows
the number of uploaded bytes, so check that value when you test incremental behaviour.

Set when each location is backed up in the Administration settings, or with
`occ backup:target:schedule offsite 02:00` (once a day), `02:00/6` (every 6 hours from 02:00) or `off`.
Locations are backed up one after the other.

## 4. Check the backup regularly

```
occ backup:verify offsite <snapshot>          # shallow: all blocks are present
occ backup:verify offsite <snapshot> --deep   # also downloads and decrypts every block
```

Run the deep check at least once after setting up a location, and after changing it.

## 5. Restore files and folders

In the web interface, or with occ:

```
occ backup:browse offsite <snapshot>
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=new-folder
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=merge
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=replace
occ backup:restore offsite <snapshot> data/<uid>/files_trashbin/files
occ backup:restore offsite <snapshot> data/<uid>/files_versions/Docs
occ backup:restore offsite <snapshot> data/__groupfolders/<id>/files/Plans --mode=merge
occ backup:restore offsite <snapshot> config --to-directory=/var/tmp/restore-config
```

- `new-folder` (default): puts the files in "Restored <date>" in the user's files (or in the Team
  folder). Nothing existing is changed. Safest choice.
- `merge`: into the original place. Files that are there are overwritten and keep their old
  content as a version; other files stay.
- `replace`: like `merge`, and files that are not in the restore point go to the trash.
- Deleted files (`files_trashbin/files`) and older versions (`files_versions`) of a user go into a
  new folder only: "Restored <date> (deleted files)" or "Restored <date> (versions)", with the time
  they were deleted or saved in their names, such as `report (version 2026-11-30 14.05.12).odt`.
- Team folders: `data/__groupfolders/<id>/files/...` (or `data/__groupfolders/<id>/...` for a Team
  folder without separate storage), in all three modes. NG Backup writes through the files of a
  member who can change files in it, so versions and the trash work as for user files.
- `--to-directory`: writes raw files to a local directory (for example `config/`).

## 6. Only the database

For a repair without a full restore, for example after an update that failed halfway, or a
mistake in one table. Look first, then put back only what is needed:

```
occ backup:restore:db offsite <snapshot>                                        # the tables
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled -d /var/tmp/apps
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled      # put these rows back
```

- `-d`/`--to-directory`: one CSV file per table, with a header line; the database is not changed.
  Without `--tables`, all tables.
- Without `-d`, the rows of the tables in `-t`/`--tables` that match `-w`/`--where` (column=value,
  more than once: all must match) are replaced by those of the backup. Without `--where`, each
  table becomes as in the backup. One transaction: if anything fails, nothing changes.
- Nextcloud is in maintenance mode meanwhile, and the restore first waits until other sessions on
  the database are done, as `backup:restore:full` does. It asks first; in scripts, add `--force`.
- NG Backup's own tables and app settings are never restored. A backup of an older Nextcloud
  version works, as long as this installation has the columns of the backup's tables.

## 7. Back up and restore one user

Needs the `user_migration` app. NG Backup asks before installing it:

```
occ backup:user:backup offsite <uid>
occ backup:user:list offsite [<uid>]                                  # the exports and their manifest
occ backup:user:restore offsite users/<uid>/<exportId>               # replace (default)
occ backup:user:restore offsite users/<uid>/<exportId> --mode=as-backup
```

- `backup:user:restore` needs the manifest path that `backup:user:backup` prints at the end
  (`users/<uid>/<exportId>`); `backup:user:list` shows it again. A user id alone also works when
  that user has exactly one export on the location. With more (a `replace` restore adds a safety
  export), the command lists them and you pass one.

- If `user_migration` is missing, the command asks to install and enable it. For non-interactive
  use, add `--install-user-migration` to approve that explicitly. The command stops after the
  installation; run it once more.
- `replace` first makes a safety export of the current account, then recreates the user under the
  same id. When the account exists, the command asks first; in scripts, add `--force`. Shares to
  others and data of apps without a user_migration migrator are not restored, so prefer
  `as-backup` when in doubt: it restores into `<uid>-bak` and leaves the original untouched.
- A restore onto a server where the user does not exist works. Calendars and address books get an
  internal name with the prefix `migrated-` (for example `migrated-personal`). That prefix comes from
  user_migration and cannot be turned off. The user can change the display name of these calendars and
  address books in the app as usual; the internal name stays as it is.
- **Settings:** on restore, `user_migration` imports only the app settings on its own allowlist
  (for example calendar view and reminder settings). Other app settings of the user are skipped.
  NG Backup reuses `user_migration`'s importer, so this list is not extended.
- Keep the last few exports per user: `occ backup:retention --user-last=3`.

## 8. Disaster recovery: restore the whole server

Server lost? Follow the step-by-step [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md).

Use a fresh Nextcloud installation of the same major version, with NG Backup installed and
the same location available. For a test, use a **copy** of the location: two servers writing to one
location break each other's catalog.

```
occ backup:key:import /path/ng_backup-kit.json --passphrase-file=/path/passphrase
occ backup:target:add offsite <backend> ...          # same details as on the original server
occ backup:list offsite                              # the snapshots must be listed
occ backup:restore:full offsite <snapshot>
```

Without the kit, leave out `backup:key:import`: `backup:target:add` finds the backups and takes
the key from the location with a passphrase (`--passphrase-file=/path/passphrase`, or it asks).
Backups then wait until a new kit is downloaded and confirmed.

The command refuses on an installation that already has more than one user, and asks before it
starts; `--force` skips both (also needed to rerun it after it stopped halfway).

Afterwards, check that users, files and the database are complete, and run a backup of the restored
server. The restored installation keeps its own app configuration and secret.

Stuck? [Ensembia](https://www.ensembia.com), the developer of NG Backup, offers paid help with
restoring a backup after a crash. You keep your passphrase to yourself: it is never needed by
anyone helping you.

## 9. Retention

```
occ backup:retention --last=3 --daily=7 --weekly=4 --monthly=12
occ backup:prune offsite --dry-run   # show first
occ backup:prune offsite             # apply the policy; forgotten snapshots go to the trash first
occ backup:trash                  # list the trash
occ backup:trash:restore offsite <id>
occ backup:pin offsite <id>          # keep this restore point; --unpin to undo
occ backup:note offsite <id> "text"  # a note you can change later; without text it is removed
```

The retention policy leaves a pinned restore point alone, and a pinned one does not take the place of
a daily, weekly or monthly one. Pin and note are stored on the location, so a new server sees them too.

Snapshots are kept according to the policy, and their data is deleted only after the deletion delay
(set with `backup:key:init --delete-delay-days`). `occ backup:prune offsite --dry-run` shows what would be
removed without changing anything.

## 10. Checklist before you rely on it

- [ ] Key created, passphrase stored off-server, recovery kit stored off-server
- [ ] Location added; `backup:status` shows it reachable
- [ ] First backup done and listed in `backup:list`
- [ ] `backup:verify --deep` succeeds
- [ ] One file restore tested (`new-folder`)
- [ ] Disaster recovery tested on a second, fresh installation (or in a test environment)
