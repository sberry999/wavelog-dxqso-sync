# Changelog

Each version is named after the Wavelog version it is made for, and matches a tag of the Docker
image `ghcr.io/sberry999/wavelog-dxqso-sync`.

## 3.2.8-dxqso.4 (2027-01-02)

- **Only a real QRZ confirmation marks a QSO as QRZ confirmed.** In ADIF, the field
  `QRZCOM_QSO_DOWNLOAD_STATUS` means "downloaded from QRZ", not "confirmed by QRZ". Wavelog's own
  ADIF export carries it, the add-on sent it to DxQSO, and downloads copied it back into the column
  Wavelog shows as *QRZ received*. QSOs that QRZ never confirmed could show as confirmed, with no
  date, in Wavelog and in other loggers on the same DxQSO account. The add-on no longer sends that
  field, and downloads no longer copy it, on edits or on new QSOs. DxQSO's QRZ confirmation, with
  its date, is the only thing that sets it.
- QSOs already marked this way are not changed by this update. A mark with no date that you did not
  get from Wavelog's own QRZ download is most likely one of these, or came from an ADIF import.

## 3.2.8-dxqso.3 (2027-01-01)

- **QRZ confirmations from DxQSO now show in Wavelog.** They were being dropped. The first download
  after you update reads your whole log once to fill in the ones you missed.
- **LoTW and QRZ confirmations Wavelog already has are kept.** The first sync could turn a
  LoTW-confirmed QSO back to unconfirmed. Ones already cleared are not put back by this update: they
  return when DxQSO downloads them from LoTW, or when you run Wavelog's own LoTW download again.
- **Setup works on MySQL 8 and later.** Opening the DxQSO Sync page the first time failed there, and
  the scheduled jobs were not added. MariaDB was not affected.

## 3.2.8-dxqso.2 (2026-12-31)

- **Confirmed QSOs are no longer reported as rejected.** DxQSO never overwrites a confirmed QSO; it
  keeps its own confirmed record, which comes back to Wavelog on the download. Wavelog changes
  confirmed QSOs itself (its LoTW and QRZ downloads, its upgrades), and each such change used to
  show as a rejection. It now counts as *kept by DxQSO (confirmed)* and is not retried.
- **The settings page's "waiting" count includes edited QSOs**, using the same test as the upload.
  It used to show only QSOs never sent.

## 3.2.8-dxqso.1 (2026-12-31)

Needs **Wavelog 3.2.8 or later**. Wavelog 3.2.8 announces QSOs being logged, edited and deleted
over MQTT, so the add-on no longer changes any Wavelog file.

- **No patch.** The change to three Wavelog files, and the QSO events library it loaded, are
  gone. Upgrading Wavelog no longer breaks the add-on.
- **The scheduled upload finds every change by itself**, with or without MQTT: edits (a QSO
  changed since it was last sent) and deletes (a synced QSO that is gone), whatever made them.
- **Optional real-time sending over MQTT.** A listener (`php index.php dxqso listen`) sends each
  change about two seconds after it happens. The Docker image starts it next to Wavelog; set
  `DXQSO_LISTENER=false` to turn it off. If the listener or the broker is down, the next scheduled
  upload catches up.
- **Downloaded QSOs are saved by the add-on itself**, so their DxQSO id is always recorded on the
  right QSO.
- **A QSO deleted here is not brought back** by a download that arrives before its delete reaches
  DxQSO.
- **The settings page** says when Wavelog's MQTT is not set up. It has no menu entry any more
  (that came from the patch): open `index.php/dxqso`.
- **`install.sh`** refuses Wavelog versions before 3.2.8 and removes the earlier version's QSO
  events library.
- Existing settings and sync state carry over the first time the new version runs. See
  *Upgrading from the add-on for Wavelog 3.2.6* in the README.

## 3.2.6-dxqso.1 (2026-12-16)

First release, for Wavelog 3.2.6.

- Two-way sync between a Wavelog station location and a DxQSO Station: uploads as each QSO is
  saved or on a schedule, downloads of DxQSO's changes, and edits and deletes in both directions.
- A small patch to three Wavelog files let the add-on hear QSOs being added, edited and deleted,
  and added **DxQSO Sync** to the *Third-Party Services* menu.
