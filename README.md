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

Made for **Wavelog 3.2.8 or later**. No Wavelog file is changed.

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
| `src/application/` | The add-on: a settings page, its controller and the sync model |
| `install.sh` | Copies the add-on into a Wavelog folder |
| `Dockerfile`, `docker/` | The official Wavelog image with the add-on installed and the listener started |
| `CHANGELOG.md` | What changed in each version |

### How your changes reach DxQSO

- **On the schedule (always).** The scheduled upload finds every QSO that is new, edited or
  deleted since the last one, whatever made the change: the QSO screen, an ADIF import, a batch
  edit, the API or Wavelog's own LoTW and QRZ downloads.
- **As they happen (optional, with MQTT).** Wavelog 3.2.8 and later can announce each QSO
  logged, edited or deleted on an [MQTT broker](https://docs.wavelog.org/developer/mqtt/). The
  add-on's listener hears those and sends the change to DxQSO about two seconds later. If the
  listener or the broker is down for a while, nothing is lost: the next scheduled upload catches
  up.

DxQSO's own changes come back into Wavelog on the scheduled download.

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
      - wavelog-mqtt
    environment:
      CI_ENV: docker
    volumes:
      - wavelog-config:/var/www/html/application/config/docker
      - wavelog-uploads:/var/www/html/uploads
      - wavelog-userdata:/var/www/html/userdata
    ports:
      - "127.0.0.1:8086:80"
    restart: unless-stopped

  # Optional: lets QSOs reach DxQSO as you save them (see "Send QSOs as you save them").
  # Reachable only by the other containers here; no port is opened on your computer.
  wavelog-mqtt:
    image: eclipse-mosquitto:2
    container_name: wavelog-mqtt
    command: mosquitto -c /mosquitto-no-auth.conf
    restart: unless-stopped

volumes:
  wavelog-dbdata:
  wavelog-config:
  wavelog-uploads:
  wavelog-userdata:
```

Run `docker compose up -d`, open `http://127.0.0.1:8086/install/` and complete Wavelog's installer
(database host `wavelog-db`, database and user `wavelog`, and the password you chose).

Already running Wavelog in Docker? Change the `image:` line of the Wavelog service, add the
`wavelog-mqtt` service if you want QSOs sent as you save them, and run `docker compose up -d`.
Your database and settings are kept.

> On a Mac, keep the database in a Docker volume as shown. In an ordinary folder it can be corrupted.

### Into an existing Wavelog folder

```bash
git clone https://github.com/sberry999/wavelog-dxqso-sync.git
sudo ./wavelog-dxqso-sync/install.sh /var/www/html     # your Wavelog folder
```

The script checks that your Wavelog is 3.2.8 or later before changing anything. Running it
again is safe.

You also need a DxQSO **vendor token** for Wavelog, which identifies the app to the DxQSO API (it is
not a password: your own key still controls access to your QSOs). The Docker image has one built in.
If you install into a folder, [ask us for it](https://dxqso.org/contact) and add it to
`application/config/config.php`:

```php
$config['dxqso_vendor_token'] = 'the-token-we-send-you';
```

**After upgrading Wavelog**, run `install.sh` again if the upgrade removed the add-on's files.

## Connect a station location

1. **Create a DxQSO account** at [dxqso.net](https://dxqso.net) if you don't have one. A new account
   starts with a 7-day trial that includes API keys; after the trial, the sync needs a DxQSO membership.
2. **Make a DxQSO Station.** On the
   [Stations page](https://dxqso.net/lotw/stations/), click **Create New Station** and give it the
   same callsign as your Wavelog station location, with your usual grid, DXCC, zones and state.
3. **Copy its key.** On the Station's card, click the key icon (*Generate API token*), then the copy
   icon. You can use an **account API key** from the top of the Stations page instead: it covers
   every Station on your account. A read-only key brings QSOs into Wavelog but never sends any.
4. **Paste it into Wavelog.** Open the DxQSO Sync page at `index.php/dxqso` on your Wavelog, for
   example `http://127.0.0.1:8086/index.php/dxqso` (bookmark it: Wavelog has no menu entry for
   add-ons). On the station location's row:
   - **DxQSO key:** paste the token or key;
   - **Send QSOs to DxQSO:** *As each QSO is saved* (needs MQTT, see below; without it QSOs go on
     the schedule), or *On the schedule only*;
   - **Bring DxQSO changes here:** *Yes*.

   Click **Save**. **Sync now** runs an upload and a download straight away and shows what happened.
5. **Turn on the scheduled sync.** In Wavelog's **Admin** menu, open **Cron Manager** and enable
   **`dxqso_upload`** and **`dxqso_download`**.

The first download fetches everything already in the Station; after that, each download fetches only
what changed.

## Send QSOs as you save them (MQTT)

Optional. Without it everything still syncs, on the schedule.

1. **A broker.** With Docker, add the `wavelog-mqtt` service shown above. Otherwise install
   [Mosquitto](https://mosquitto.org) or use one you already run.
2. **Tell Wavelog about it.** Add to Wavelog's `config.php` (with Docker,
   `application/config/docker/config.php` in the `wavelog-config` volume):

   ```php
   $config['mqtt_server'] = 'wavelog-mqtt';   // or your broker's address
   $config['mqtt_port'] = 1883;
   // $config['mqtt_username'] = '...';  $config['mqtt_password'] = '...';  if your broker needs them
   ```

3. **Start the listener.** The Docker image starts it by itself (restart the container after
   changing `config.php`, or wait five minutes). In a Wavelog folder, run it as the user Wavelog
   runs as, and keep it running, for example with systemd:

   ```ini
   # /etc/systemd/system/wavelog-dxqso-listener.service
   [Unit]
   Description=DxQSO Sync listener for Wavelog
   After=network-online.target mariadb.service mosquitto.service

   [Service]
   User=www-data
   WorkingDirectory=/var/www/html
   ExecStart=/usr/bin/php index.php dxqso listen
   Restart=always
   RestartSec=10

   [Install]
   WantedBy=multi-user.target
   ```

   Then `sudo systemctl enable --now wavelog-dxqso-listener`.

The listener prints a line for each upload it makes. With Docker, see them with
`docker logs wavelog-main`. To turn it off in Docker, set `DXQSO_LISTENER: "false"` on the Wavelog
service.

## Upgrading from the add-on for Wavelog 3.2.6

That version patched three Wavelog files; this one changes none.

- **Docker:** use the new image (`latest`, or a `3.2.8-dxqso` tag). Nothing else to do.
- **Wavelog folder:** take the old patch out before you upgrade Wavelog, then upgrade Wavelog to
  3.2.8 or later and run the new `install.sh`:

  ```bash
  git -C wavelog-dxqso-sync show f183eea:patches/wavelog-core-hooks.patch | patch -d /var/www/html -p1 -R
  ```

Your settings and sync state are kept and carried over the first time the new version runs.

## Good to know

- A QSO you already had in Wavelog that matches one already on DxQSO (same call, band and mode,
  close in time) is linked to it, not duplicated.
- Wavelog keeps one callsign per station location, so a QSO made under a different callsign is not
  imported into it.
- A location stops syncing automatically if DxQSO refuses its key, for example after the key is
  revoked. Choose a send option again to resume it.
- Wavelog's logs are under **Admin → Debug Information**.

## Uninstall

On the DxQSO Sync page, empty the key of each location and save. To remove the code, delete the
add-on's files (`application/controllers/Dxqso.php`, `application/models/Dxqso_model.php` and
`application/views/dxqso/`) and stop the listener if you run one. The add-on's own `dxqso_*`
tables can then be dropped.

With Docker, switch the `image:` line back to `ghcr.io/wavelog/wavelog`.

## Help and feedback

Open an issue in this repository, or contact us through [dxqso.org](https://dxqso.org/contact).

## License

MIT, the same as Wavelog. See [LICENSE](LICENSE).

LoTW® is a registered trademark of the ARRL. QRZ and QRZ.com are trademarks of QRZ, LLC. Wavelog is
developed by the Wavelog team. DxQSO is not affiliated with or endorsed by the ARRL, QRZ, LLC or
Wavelog.
