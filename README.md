# DxQSO Sync for Wavelog

An add-on for [Wavelog](https://www.wavelog.org) that keeps a Wavelog station location in step with
[DxQSO](https://dxqso.org), in both directions:

- QSOs you log in Wavelog are sent to DxQSO, as you save them or on a schedule.
- QSOs added, changed or deleted on DxQSO come back into Wavelog. That includes QSOs from LoTW®,
  QRZ, other logging programs and the DxQSO mobile app.
- Edits and deletes follow in both directions, and LoTW and QRZ confirmations flow back into
  Wavelog.

Each Wavelog station location is paired with one DxQSO Station. Wavelog stays your logger; the add-on
only keeps it in step.

Made for **Wavelog 3.2.6**.

> **You need a DxQSO membership.** The sync uses a DxQSO API key, and API keys come with a DxQSO
> membership. New DxQSO accounts get a **7-day trial**, so you can try the Wavelog sync and the rest of
> DxQSO before you decide.

> ⚠️ **Sync works both ways, including deletes.** Deleting a synced QSO in Wavelog deletes it on
> DxQSO too. Try it first with a new, empty DxQSO Station (see *Connect a station location*) until
> you are happy with it.

## What is in this repository

Only the add-on. Wavelog itself is not included.

| Path | What it is |
|---|---|
| `src/application/` | The add-on: a settings page, its controller, the sync model, and a small QSO events library with its config |
| `patches/wavelog-core-hooks.patch` | A small change to three Wavelog files (see below) |
| `install.sh` | Copies the add-on into a Wavelog folder and applies the patch |
| `Dockerfile` | The official Wavelog image with the add-on installed |

### Why there is a patch

Wavelog has no plugin system yet, so the add-on cannot hear when a QSO is added, edited or deleted
without a small change to Wavelog itself. The patch adds that and nothing DxQSO-specific:

- `application/models/Logbook_model.php`: four one-line calls that announce a QSO being added,
  edited or deleted, plus the id of a newly saved QSO;
- `application/config/autoload.php`: loads the events library;
- `application/views/interface_assets/header.php`: adds **DxQSO Sync** to the
  *Third-Party Services* menu.

If a listener ever fails, the failure is logged and Wavelog carries on; it can never stop a QSO being
saved or deleted. We would like to offer the Wavelog team general-purpose hook points, so that
add-ons like this one need no patch at all.

## Install

### With Docker (simplest)

Use the image in place of the official one. Everything else is the same as
[Wavelog's own Docker setup](https://docs.wavelog.org/getting-started/installation/docker/).

```yaml
services:
  wavelog-db:
    image: mariadb:11.8
    container_name: wavelog-db
    environment:
      MARIADB_RANDOM_ROOT_PASSWORD: "yes"
      MARIADB_DATABASE: wavelog
      MARIADB_USER: wavelog
      MARIADB_PASSWORD: choose-a-password
    volumes:
      - wavelog-dbdata:/var/lib/mysql
    restart: unless-stopped

  wavelog-main:
    image: ghcr.io/sberry999/wavelog-dxqso-sync:latest
    container_name: wavelog-main
    depends_on:
      - wavelog-db
    environment:
      CI_ENV: docker
    volumes:
      - wavelog-config:/var/www/html/application/config/docker
      - wavelog-uploads:/var/www/html/uploads
      - wavelog-userdata:/var/www/html/userdata
    ports:
      - "127.0.0.1:8086:80"
    restart: unless-stopped

volumes:
  wavelog-dbdata:
  wavelog-config:
  wavelog-uploads:
  wavelog-userdata:
```

Run `docker compose up -d`, open `http://127.0.0.1:8086/install/` and complete Wavelog's installer
(database host `wavelog-db`, database and user `wavelog`, and the password you chose).

Already running Wavelog in Docker? Change only the `image:` line of the Wavelog service and run
`docker compose up -d`. Your database and settings are kept.

> On a Mac, keep the database in a Docker volume as shown. In an ordinary folder it can be corrupted.

### Into an existing Wavelog folder

```bash
git clone https://github.com/sberry999/wavelog-dxqso-sync.git
sudo ./wavelog-dxqso-sync/install.sh /var/www/html     # your Wavelog folder
```

The script checks that the patch fits your Wavelog version before changing anything. Running it
again is safe.

You also need a DxQSO **vendor token** for Wavelog, which identifies the app to the DxQSO API (it is
not a password: your own key still controls access to your QSOs). The Docker image has one built in.
If you install into a folder, [ask us for it](https://dxqso.org/contact) and add it to
`application/config/config.php`:

```php
$config['dxqso_vendor_token'] = 'the-token-we-send-you';
```

**After upgrading Wavelog**, run `install.sh` again: an upgrade replaces the three patched files.

## Connect a station location

1. **Create a DxQSO account** at [dxqso.net](https://dxqso.net) if you don't have one. A new account
   starts with a 7-day trial that includes API keys; after the trial, the sync needs a DxQSO membership.
2. **Make a DxQSO Station.** On the
   [Stations page](https://dxqso.net/lotw/stations/), click **Create New Station** and give it the
   same callsign as your Wavelog station location, with your usual grid, DXCC, zones and state.
3. **Copy its key.** On the Station's card, click the key icon (*Generate API token*), then the copy
   icon. You can use an **account API key** from the top of the Stations page instead: it covers
   every Station on your account. A read-only key brings QSOs into Wavelog but never sends any.
4. **Paste it into Wavelog.** Click your callsign at the top right, then
   **Third-Party Services → DxQSO Sync**. On the station location's row:
   - **DxQSO key:** paste the token or key;
   - **Send QSOs to DxQSO:** *As each QSO is saved*, or *On the schedule only*;
   - **Bring DxQSO changes here:** *Yes*.

   Click **Save**. **Sync now** runs an upload and a download straight away and shows what happened.
5. **Turn on the scheduled sync.** In Wavelog's **Admin** menu, open **Cron Manager** and enable
   **`dxqso_upload`** and **`dxqso_download`**.

The first download fetches everything already in the Station; after that, each download fetches only
what changed.

## Good to know

- A QSO you already had in Wavelog that matches one already on DxQSO (same call, band and mode,
  close in time) is linked to it, not duplicated.
- Wavelog keeps one callsign per station location, so a QSO made under a different callsign is not
  imported into it.
- A location stops syncing automatically if DxQSO refuses its key, for example after the key is
  revoked. Choose a send option again to resume it.
- Wavelog's logs are under **Admin → Debug Information**.

## Uninstall

On the DxQSO Sync page, empty the key of each location and save. To remove the code, reverse the
patch and delete the add-on's files:

```bash
patch -d /var/www/html -p1 -R < patches/wavelog-core-hooks.patch
```

With Docker, switch the `image:` line back to `ghcr.io/wavelog/wavelog`.

## Help and feedback

Open an issue in this repository, or contact us through [dxqso.org](https://dxqso.org/contact).

## License

MIT, the same as Wavelog. See [LICENSE](LICENSE).

LoTW® is a registered trademark of the ARRL. QRZ and QRZ.com are trademarks of QRZ, LLC. Wavelog is
developed by the Wavelog team. DxQSO is not affiliated with or endorsed by the ARRL, QRZ, LLC or
Wavelog.
