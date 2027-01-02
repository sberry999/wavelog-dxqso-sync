<?php

/*
 * Two-way sync with DxQSO (https://dxqso.org, API: https://dxqso.org/api).
 *
 * Each Wavelog station location that has a DxQSO station token is kept in step with that
 * DxQSO Station:
 *   - upload:   QSOs not yet sent (status N, or NULL/"") and QSOs edited since (M). An edited
 *               QSO is sent WITH its DxQSO id, so DxQSO updates it instead of adding another.
 *   - download: everything changed on DxQSO since the last download (qso_since). A known id
 *               updates the local QSO, an unknown one is matched by call/time/band/mode or
 *               imported, and a deletion on DxQSO deletes the local QSO.
 *   - deletes:  deleting a synced QSO here deletes it on DxQSO (queued when DxQSO is
 *               unreachable, sent by the next upload).
 *
 * The DxQSO id stored for each QSO is what stops a QSO echoing back and forth: a QSO this log
 * uploaded comes back in the next download with an id it already holds.
 *
 * Everything lives in tables of its own, created on first use (ensure_schema), so Wavelog's own
 * tables and migrations are untouched:
 *   dxqso_station          station location -> DxQSO key, switches, how far downloads have got,
 *                          whether older QRZ confirmations have been fetched
 *   dxqso_qso              QSO -> DxQSO id and upload status (N new, Y sent, M changed since,
 *                          R rejected). A QSO with no row has never been sent.
 *   dxqso_pending_deletes  deletes waiting for DxQSO to be reachable
 *
 * No change to Wavelog is needed. The scheduled upload finds everything itself: a QSO with no
 * dxqso_qso row is new, one whose last_modified is later than its uploaded_at was edited, and
 * a dxqso_qso row whose QSO is gone was deleted (purge_orphans queues its delete). When Wavelog
 * publishes QSO events over MQTT (Wavelog 3.2.8 or later, $config['mqtt_server'] set), the
 * listener (index.php/dxqso/listen, see mqtt_changes) sends them as they happen instead.
 */
class Dxqso_model extends CI_Model {

	// Filled in when the Docker image is built (DXQSO_VENDOR_TOKEN); $config['dxqso_vendor_token']
	// overrides it. The vendor token names the app, it is not a secret: access rests on the
	// operator's own station token or account key.
	const BUILT_IN_VENDOR_TOKEN = '';

	const UPLOAD_BATCH = 500;          // DxQSO accepts up to 2000 per request
	const DELETE_BATCH = 1000;         // DxQSO accepts up to 2000 per request
	const DOWNLOAD_OVERLAP = 120;      // seconds re-read on each download, for clock skew

	private $columns = null;
	private static $schema_ready = false;

	/* ── Settings ─────────────────────────────────────────────────────────────────── */

	function api_url() {
		return rtrim($this->config->item('dxqso_api_url') ?: 'https://api.dxqso.net', '/');
	}

	function vendor_token() {
		return (string) ($this->config->item('dxqso_vendor_token') ?: self::BUILT_IN_VENDOR_TOKEN);
	}

	/* Station locations that sync, all or one. dxqso_realtime -1 = disabled. */
	function stations($station_id = null) {
		$this->ensure_schema();
		$this->db->select('sp.station_id, sp.station_profile_name, sp.station_callsign, sp.user_id,' .
			' ds.station_token as dxqso_station_token, ds.realtime as dxqso_realtime,' .
			' ds.download as dxqso_download, ds.synced_until as dxqso_synced_until, ds.qrz_fetched as dxqso_qrz_fetched', false);
		$this->db->from('dxqso_station ds');
		$this->db->join('station_profile sp', 'sp.station_id = ds.station_id');
		$this->db->where("ds.station_token <> ''", null, false);
		$this->db->where('ds.realtime >=', 0);
		if ($station_id !== null) {
			$this->db->where('ds.station_id', $station_id);
		}
		return $this->db->get()->result();
	}

	function station($station_id) {
		$rows = $this->stations($station_id);
		return $rows ? $rows[0] : null;
	}

	function disable_station($station_id, $reason) {
		$this->db->where('station_id', $station_id)->update('dxqso_station', array('realtime' => -1));
		log_message('error', 'DxQSO sync disabled for station_id ' . $station_id . ': ' . $reason);
	}

	/* ── Settings page ─────────────────────────────────────────────────────────────── */

	/* The user's station locations with their DxQSO settings and counts (settings page). */
	function user_locations($user_id) {
		$this->ensure_schema();
		$table = $this->config->item('table_name');
		return $this->db->query(
			'select sp.station_id, sp.station_profile_name, sp.station_callsign, sp.station_gridsquare,' .
			' coalesce(ds.station_token, "") as station_token, coalesce(ds.realtime, 1) as realtime,' .
			' coalesce(ds.download, 1) as download, ds.synced_until,' .
			' (select count(*) from ' . $table . ' q left join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			// Same test as upload_station(): new, marked as changed, or edited since it was sent.
			'   where q.station_id = sp.station_id and (x.qso_key is null or x.status in ("N", "M")' .
			'   or (x.status in ("Y", "R") and q.last_modified > x.uploaded_at))) as waiting,' .
			' (select count(*) from ' . $table . ' q join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			'   where q.station_id = sp.station_id and x.status = "Y" and not q.last_modified > x.uploaded_at) as synced,' .
			' (select count(*) from ' . $table . ' q join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			'   where q.station_id = sp.station_id and x.status = "R" and not q.last_modified > x.uploaded_at) as rejected' .
			' from station_profile sp left join dxqso_station ds on ds.station_id = sp.station_id' .
			' where sp.user_id = ? order by sp.station_profile_name', array($user_id))->result();
	}

	/*
	 * What a key is, for the settings page: read from its own claims, never verified here
	 * (DxQSO does that). Ends with the key's last 6 characters, as DxQSO's Stations page
	 * lists keys, so the two can be matched by eye.
	 */
	function describe_key($token) {
		$token = trim((string) $token);
		if ($token === '') {
			return '';
		}
		$parts = explode('.', $token);
		$claims = (count($parts) === 3) ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
		$end = '…' . substr($token, -6);
		if (!is_array($claims)) {
			return sprintf(__("Not a DxQSO key (%s)"), $end);
		}
		$expires = isset($claims['exp']) ? gmdate('Y-m-d', (int) $claims['exp']) : '?';
		if (($claims['token_type'] ?? '') === 'account') {
			// DxQSO no longer limits account keys to callsigns (an old key may still carry a
			// 'callsigns' claim, which the server ignores): every account key covers every callsign.
			return sprintf(__("Account key, %s, %s, expires %s (%s)"),
				(($claims['scope'] ?? '') === 'account_read') ? __("read-only") : __("read-write"),
				__("every callsign"), $expires, $end);
		}
		return sprintf(__("Station token, expires %s (%s)"), $expires, $end);
	}

	/*
	 * Mappings whose QSO is gone, and settings whose station location is gone. Deleting a QSO one at a time removes its mapping (and
	 * deletes it on DxQSO); Wavelog's bulk deletes (a whole station location's QSOs) do not
	 * go through the QSO events, and are not sent to DxQSO. Their mappings are cleared here.
	 */
	function purge_orphans() {
		$this->ensure_schema();
		// A deleted station location's settings and queued deletes go with it. Done first, so
		// that the QSOs Wavelog removed with the location are not deleted on DxQSO below.
		foreach (array('dxqso_station', 'dxqso_pending_deletes') as $t) {
			$this->db->query('delete d from ' . $t . ' d left join station_profile sp on sp.station_id = d.station_id' .
				' where sp.station_id is null');
		}
		return $this->queue_gone(null);
	}

	/*
	 * QSOs that were synced and have since been deleted here (all of them, or the listed keys):
	 * queue their delete for DxQSO and forget them. Only for station locations that still sync.
	 * A QSO that still exists is left alone, whatever an MQTT message said about it.
	 * Returns how many were forgotten.
	 */
	function queue_gone($keys) {
		if ($keys !== null && !$keys) {
			return 0;
		}
		$table = $this->config->item('table_name');
		$only = ($keys === null) ? '' : ' and x.qso_key in ?';
		$args = ($keys === null) ? array() : array(array_map('intval', $keys));
		$this->db->query('insert into dxqso_pending_deletes (station_id, qso_id, created_at)' .
			' select x.station_id, x.qso_id, now() from dxqso_qso x' .
			' join dxqso_station ds on ds.station_id = x.station_id' .
			' left join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key' .
			' where q.COL_PRIMARY_KEY is null and coalesce(x.qso_id, "") <> ""' . $only, $args);
		$this->db->query('delete x from dxqso_qso x left join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key' .
			' where q.COL_PRIMARY_KEY is null' . $only, $args);
		return $this->db->affected_rows();
	}

	/*
	 * Save one location's settings. An empty key stops syncing it (its QSOs keep their DxQSO ids,
	 * so turning it back on does not send them twice). A new key starts downloads afresh.
	 */
	function save_location($station_id, $token, $realtime, $download) {
		$this->ensure_schema();
		$token = trim((string) $token);
		$old = $this->db->where('station_id', $station_id)->get('dxqso_station')->row();
		if ($token === '') {
			$this->db->where('station_id', $station_id)->delete('dxqso_station');
			return;
		}
		$row = array('station_token' => $token, 'realtime' => max(-1, min(1, (int) $realtime)),
			'download' => ((int) $download === 1) ? 1 : 0);
		if (!$old) {
			$this->db->insert('dxqso_station', array_merge($row, array('station_id' => $station_id)));
			return;
		}
		if ($old->station_token !== $token) {
			$row['synced_until'] = null;
		}
		$this->db->where('station_id', $station_id)->update('dxqso_station', $row);
	}

	/* ── Schema (own tables, created on first use) ─────────────────────────────────── */

	function ensure_schema() {
		if (self::$schema_ready) {
			return;
		}
		$have = array();
		foreach ($this->db->query("show tables like 'dxqso\\_%'")->result_array() as $r) {
			$have[reset($r)] = true;
		}
		$table = $this->config->item('table_name');

		if (!isset($have['dxqso_station'])) {
			$this->db->query('create table if not exists dxqso_station (' .
				' station_id int unsigned not null primary key,' .
				' station_token varchar(512) not null,' .
				// 1 = send each QSO when it is saved, 0 = scheduled upload only, -1 = disabled
				// (set automatically when DxQSO refuses the key).
				' realtime tinyint not null default 1,' .
				' download tinyint not null default 1,' .
				// The DxQSO time of the last completed download (ISO-8601, UTC). NULL = never.
				' synced_until varchar(40) null default null,' .
				// 1 = a full download has brought the QRZ confirmations. See fetch_qrz_confirmations.
				' qrz_fetched tinyint not null default 0' .
				') engine=InnoDB default charset=utf8mb4');
			// Earlier builds kept these on station_profile: carry them over once.
			if ($this->db->field_exists('dxqso_station_token', 'station_profile')) {
				$this->db->query('insert ignore into dxqso_station (station_id, station_token, realtime, download, synced_until)' .
					' select station_id, dxqso_station_token, dxqso_realtime, dxqso_download, dxqso_synced_until' .
					" from station_profile where coalesce(dxqso_station_token, '') <> ''");
			}
			if ($this->db->table_exists('cron')) {
				$jobs = array(
					array('dxqso_upload', 'Upload QSOs and deletes to DxQSO', 'index.php/dxqso/upload', '*/10 * * * *'),
					array('dxqso_download', 'Download QSO changes from DxQSO', 'index.php/dxqso/download', '5-59/15 * * * *'),
				);
				foreach ($jobs as $job) {
					$this->db->query('insert ignore into cron (id, enabled, status, description, `function`, expression, modified)' .
						' values (?, "0", "pending", ?, ?, ?, ?)', array($job[0], $job[1], $job[2], $job[3], date('Y-m-d H:i:s')));
				}
			}
		}
		if (isset($have['dxqso_station']) && !$this->db->field_exists('qrz_fetched', 'dxqso_station')) {
			$this->db->query('alter table dxqso_station add column qrz_fetched tinyint not null default 0');
		}
		if (!isset($have['dxqso_qso'])) {
			$this->db->query('create table if not exists dxqso_qso (' .
				' qso_key bigint unsigned not null primary key,' .
				' qso_id varchar(64) null default null,' .
				' status char(1) not null,' .
				// The station location it was synced from, so a delete here can be sent
				// with the right key after the QSO itself is gone.
				' station_id int unsigned null default null,' .
				' uploaded_at datetime null default null,' .
				' key idx_dxqso_qso_id (qso_id)' .
				') engine=InnoDB default charset=utf8mb4');
			// Earlier builds kept these on the QSO table: carry them over once.
			if ($this->db->field_exists('COL_DXQSO_QSO_ID', $table)) {
				$this->db->query('insert ignore into dxqso_qso (qso_key, qso_id, status, uploaded_at)' .
					' select COL_PRIMARY_KEY, nullif(COL_DXQSO_QSO_ID, ""),' .
					' if(COL_DXQSO_UPLOAD_STATUS in ("M", "R"), COL_DXQSO_UPLOAD_STATUS, "Y"), COL_DXQSO_UPLOAD_DATE from ' . $table .
					' where COL_DXQSO_UPLOAD_STATUS in ("Y", "M", "R")' .
					' or (COL_DXQSO_QSO_ID is not null and COL_DXQSO_QSO_ID <> "")');
			}
		}
		if (isset($have['dxqso_qso']) && !$this->db->field_exists('station_id', 'dxqso_qso')) {
			// Earlier builds had no station_id: add it and fill it in from the QSOs.
			$this->db->query('alter table dxqso_qso add column station_id int unsigned null default null after status');
			$this->db->query('update dxqso_qso x join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key set x.station_id = q.station_id');
		}
		if (!isset($have['dxqso_pending_deletes'])) {
			$this->db->query('create table if not exists dxqso_pending_deletes (' .
				' id int unsigned not null auto_increment primary key,' .
				' station_id int unsigned not null,' .
				' qso_id varchar(64) not null,' .
				' created_at datetime not null' .
				') engine=InnoDB default charset=utf8mb4');
		}
		self::$schema_ready = true;
	}

	/* ── MQTT (Wavelog 3.2.8 or later) ─────────────────────────────────────────────── */

	/*
	 * The listener heard that QSOs of one station location were logged, edited or deleted.
	 * Edited ones are marked to be sent again, deleted ones are queued for DxQSO, and a
	 * location that sends in real time uploads straight away. Returns upload_station()'s result,
	 * or null when the location does not sync or only sends on the schedule.
	 */
	function mqtt_changes($station_id, $edited, $deleted) {
		$this->ensure_schema();
		if ($edited) {
			// Already covered by last_modified; this also catches an edit made in the same
			// second as the upload before it.
			$this->db->where_in('qso_key', array_map('intval', $edited))->where_in('status', array('Y', 'R'))
				->update('dxqso_qso', array('status' => 'M'));
		}
		$this->queue_gone($deleted);
		$station = $this->station($station_id);
		if (!$station || (int) $station->dxqso_realtime !== 1) {
			return null;
		}
		return $this->upload_station($station);
	}

	/* Record what DxQSO said about one QSO. A null id keeps the one already held. */
	private function set_qso_state($qso_key, $station_id, $status, $qso_id = null) {
		// now() is the database's clock, the same one that sets the QSO's last_modified.
		if ($qso_id !== null && $qso_id !== '') {
			$this->db->query('insert into dxqso_qso (qso_key, qso_id, status, station_id, uploaded_at) values (?, ?, ?, ?, now())' .
				' on duplicate key update qso_id = values(qso_id), status = values(status),' .
				' station_id = values(station_id), uploaded_at = values(uploaded_at)',
				array($qso_key, $qso_id, $status, $station_id));
		} else {
			$this->db->query('insert into dxqso_qso (qso_key, status, station_id, uploaded_at) values (?, ?, ?, now())' .
				' on duplicate key update status = values(status), station_id = values(station_id), uploaded_at = values(uploaded_at)',
				array($qso_key, $status, $station_id));
		}
	}

	/* ── HTTP ──────────────────────────────────────────────────────────────────────── */

	/*
	 * One API call. Returns ['code' => int, 'body' => decoded JSON|null, 'next' => X-Next-Token|null,
	 * 'error' => string|null]. Never throws.
	 */
	function request($method, $path, $station_token, $query = array(), $body = null) {
		$url = $this->api_url() . $path . ($query ? '?' . http_build_query($query) : '');
		$headers = array(
			'Authorization: Bearer ' . $this->vendor_token(),
			'dxqso-station-token: Bearer ' . $station_token,
			'Accept: application/json',
		);
		$next = null;
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 120);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog/' . ($this->optionslib->get_option('version') ?? '') . ' DxQSO-sync');
		if ($method === 'POST') {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
			$headers[] = 'Content-Type: application/json';
		}
		if (isset($query['__next'])) {
			unset($query['__next']);
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$next) {
			if (stripos($line, 'x-next-token:') === 0) {
				$value = trim(substr($line, strlen('x-next-token:')));
				$next = ($value === '') ? null : $value;
			}
			return strlen($line);
		});
		$raw = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = ($raw === false) ? curl_error($ch) : null;
		curl_close($ch);
		$decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
		return array('code' => $code, 'body' => $decoded, 'next' => $next, 'error' => $error,
			'raw' => is_string($raw) ? substr($raw, 0, 500) : '');
	}

	/*
	 * Is the token itself refused, so syncing this station location should stop? Every 401 is,
	 * and a 403 only for a revoked or inactive token. Any other 403 is about the request, not
	 * the token: READ_ONLY_KEY (a read-only account key asked to upload or delete) must not
	 * switch off the download as well. The call is reported and retried instead.
	 */
	const TOKEN_REFUSED_403 = array('STATION_REVOKED', 'STATION_INACTIVE', 'ACCOUNT_KEY_REVOKED',
		'VENDOR_INACTIVE', 'VENDOR_EXPIRED');

	private function auth_failed($response) {
		if ($response['code'] === 401) {
			return true;
		}
		if ($response['code'] === 403) {
			$code = is_array($response['body']) ? ($response['body']['error'] ?? '') : '';
			return in_array($code, self::TOKEN_REFUSED_403, true);
		}
		return false;
	}

	/* ── Upload ────────────────────────────────────────────────────────────────────── */

	/*
	 * Send one station's pending QSOs and deletes. Returns
	 * ['sent' => n, 'rejected' => n, 'deleted' => n, 'errors' => [...]].
	 */
	function upload_station($station) {
		$result = array('sent' => 0, 'kept' => 0, 'rejected' => 0, 'deleted' => 0, 'errors' => array());
		$result['deleted'] = $this->flush_deletes($station, $result['errors']);

		if (!$this->load->is_loaded('AdifHelper')) {
			$this->load->library('AdifHelper');
		}
		$table = $this->config->item('table_name');
		$last_key = 0;
		while (true) {
			$rows = $this->db->query(
				'select q.*, sp.*, d.name as station_country, x.qso_id as dxqso_qso_id from ' . $table . ' q' .
				' left join station_profile sp on q.station_id = sp.station_id' .
				' left outer join dxcc_entities d on q.col_my_dxcc = d.adif' .
				' left join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
				' where q.station_id = ? and q.COL_PRIMARY_KEY > ?' .
				// New, marked as changed, or edited since it was last sent (or rejected).
				' and (x.qso_key is null or x.status in ("N", "M")' .
				' or (x.status in ("Y", "R") and q.last_modified > x.uploaded_at))' .
				' order by q.COL_PRIMARY_KEY limit ' . self::UPLOAD_BATCH,
				array($station->station_id, $last_key))->result();
			if (!$rows) {
				break;
			}
			$last_key = end($rows)->COL_PRIMARY_KEY;
			if (!$this->upload_rows($station, $rows, $result)) {
				break;     // auth failure or DxQSO unreachable: try again next run
			}
		}
		return $result;
	}

	/* Returns false when the run should stop (auth failure, DxQSO unreachable). */
	private function upload_rows($station, $rows, &$result) {
		$payload = array();
		foreach ($rows as $row) {
			$payload[] = $this->qso_payload($row);
		}
		$response = $this->request('POST', '/upload', $station->dxqso_station_token, array(), array('qsos' => $payload));
		if ($this->auth_failed($response)) {
			$this->disable_station($station->station_id, 'DxQSO refused the station token (HTTP ' . $response['code'] . ')');
			$result['errors'][] = sprintf(__("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled."), $station->station_callsign);
			return false;
		}
		$results = $response['body']['results'] ?? null;
		if ($response['code'] !== 200 || !is_array($results)) {
			$result['errors'][] = sprintf(__("DxQSO upload for %s failed: %s"), $station->station_callsign,
				$response['error'] ?: ('HTTP ' . $response['code'] . ' ' . ($response['body']['message'] ?? $response['body']['error'] ?? $response['raw'])));
			return false;
		}
		foreach ($rows as $i => $row) {
			$r = $this->match_result($results, $i, $payload[$i]);
			if ($r === null) {
				continue;   // no verdict for this QSO: leave it pending, the next run retries
			}
			if (($r['action'] ?? '') === 'rejected' && stripos($r['reason'] ?? '', 'confirmed') !== false) {
				// DxQSO never overwrites a confirmed QSO: it keeps its own confirmed record, which
				// comes back here on the download. Nothing to fix and nothing to retry. Wavelog
				// changes confirmed QSOs itself (its LoTW and QRZ downloads), so this is common.
				$this->set_qso_state($row->COL_PRIMARY_KEY, $row->station_id, 'Y');
				$result['kept']++;
				continue;
			}
			if (($r['action'] ?? '') === 'rejected') {
				// 'R' = DxQSO rejected it; an edit here sets it back to M and it is tried again.
				$this->set_qso_state($row->COL_PRIMARY_KEY, $row->station_id, 'R');
				$result['rejected']++;
				$result['errors'][] = sprintf(__("DxQSO rejected %s on %s %s: %s"), $row->COL_CALL,
					$row->COL_TIME_ON, $row->COL_BAND, $r['reason'] ?? '');
				continue;
			}
			$this->set_qso_state($row->COL_PRIMARY_KEY, $row->station_id, 'Y', $r['qso_id'] ?? null);
			$result['sent']++;
		}
		return true;
	}

	/*
	 * The result for the i-th QSO sent. DxQSO returns one result per record in order; the
	 * echoed call/date/time/band confirm the pairing, and a mismatch falls back to a search.
	 */
	private function match_result($results, $i, $sent) {
		$same = function ($r) use ($sent) {
			return strtoupper($r['call'] ?? '') === strtoupper($sent['call'] ?? '')
				&& ($r['qso_date'] ?? '') === ($sent['qso_date'] ?? '')
				&& substr($r['time_on'] ?? '', 0, 4) === substr($sent['time_on'] ?? '', 0, 4);
		};
		if (isset($results[$i]) && $same($results[$i])) {
			return $results[$i];
		}
		foreach ($results as $r) {
			if ($same($r)) {
				return $r;
			}
		}
		return null;
	}

	/* A QSO as DxQSO's JSON upload takes it: every ADIF field Wavelog exports, lower-case. */
	function qso_payload($row) {
		$fields = $this->parse_adif_record($this->adifhelper->getAdifLine($row));
		// Wavelog's ADIF export carries its own QRZ download flag. Sent to DxQSO, it came back
		// to every other logger on the account looking like a QRZ confirmation. DxQSO gets its
		// QRZ confirmations from QRZ itself, so the flag is not sent.
		unset($fields['QRZCOM_QSO_DOWNLOAD_STATUS'], $fields['QRZCOM_QSO_DOWNLOAD_DATE']);
		$qso = array();
		foreach ($fields as $name => $value) {
			$qso[strtolower($name)] = $value;
		}
		if (!empty($row->dxqso_qso_id)) {
			$qso['qso_id'] = $row->dxqso_qso_id;        // edit that record, do not add another
		}
		return $qso;
	}

	/* {NAME: value} from one ADIF record. Field lengths are honoured, so values may hold '<'. */
	function parse_adif_record($adif) {
		$fields = array();
		$pos = 0;
		while (preg_match('/<([A-Za-z0-9_]+):(\d+)(?::[^>]*)?>/', $adif, $m, PREG_OFFSET_CAPTURE, $pos)) {
			$name = strtoupper($m[1][0]);
			$len = (int) $m[2][0];
			$start = $m[0][1] + strlen($m[0][0]);
			$fields[$name] = substr($adif, $start, $len);
			$pos = $start + $len;
		}
		return $fields;
	}

	/* ── Deletes ───────────────────────────────────────────────────────────────────── */

	/* Send this station's queued deletes. Returns how many DxQSO accepted. */
	function flush_deletes($station, &$errors) {
		$done = 0;
		while (true) {
			$pending = $this->db->where('station_id', $station->station_id)->order_by('id')
				->limit(self::DELETE_BATCH)->get('dxqso_pending_deletes')->result();
			if (!$pending) {
				return $done;
			}
			$ids = array_values(array_unique(array_map(function ($p) { return $p->qso_id; }, $pending)));
			$response = $this->request('POST', '/logbook/delete', $station->dxqso_station_token, array(), array('qso_ids' => $ids));
			if ($this->auth_failed($response)) {
				$this->disable_station($station->station_id, 'DxQSO refused the station token on delete (HTTP ' . $response['code'] . ')');
				$errors[] = sprintf(__("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled."), $station->station_callsign);
				return $done;
			}
			if ($response['code'] !== 200) {
				$errors[] = sprintf(__("Deleting QSOs on DxQSO for %s failed (HTTP %s); they will be sent again on the next upload."),
					$station->station_callsign, $response['code'] . ' ' . ($response['body']['message'] ?? $response['body']['error'] ?? ''));
				return $done;
			}
			// Every id DxQSO answered is settled: deleted, not found, or a confirmed QSL it
			// refuses to delete (that QSO comes back on the next download).
			$this->db->where('station_id', $station->station_id)->where_in('qso_id', $ids)->delete('dxqso_pending_deletes');
			foreach (($response['body']['results'] ?? array()) as $r) {
				if (($r['action'] ?? '') === 'deleted') {
					$done++;
				} elseif (($r['action'] ?? '') === 'rejected') {
					$errors[] = sprintf(__("DxQSO kept QSO %s: %s"), $r['qso_id'] ?? '', $r['reason'] ?? '');
				}
			}
		}
	}

	/* ── Download ──────────────────────────────────────────────────────────────────── */

	/*
	 * Apply everything that changed on DxQSO since the last download. Returns
	 * ['inserted' => n, 'updated' => n, 'linked' => n, 'deleted' => n, 'skipped' => n, 'errors' => [...]].
	 * The "synced until" mark only moves when every page was read.
	 */
	function download_station($station) {
		$result = array('inserted' => 0, 'updated' => 0, 'linked' => 0, 'deleted' => 0, 'skipped' => 0, 'errors' => array());
		$started = time();
		$query = array('format' => 'json');
		if (!empty($station->dxqso_synced_until)) {
			$query['qso_since'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($station->dxqso_synced_until) - self::DOWNLOAD_OVERLAP);
		}
		$next = null;
		do {
			$response = $this->request_page($station, $query, $next);
			if ($this->auth_failed($response)) {
				$this->disable_station($station->station_id, 'DxQSO refused the station token on download (HTTP ' . $response['code'] . ')');
				$result['errors'][] = sprintf(__("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled."), $station->station_callsign);
				return $result;
			}
			if ($response['code'] !== 200 || !is_array($response['body'])) {
				$result['errors'][] = sprintf(__("DxQSO download for %s failed: %s"), $station->station_callsign,
					$response['error'] ?: ('HTTP ' . $response['code']));
				return $result;
			}
			foreach (($response['body']['qsos'] ?? array()) as $record) {
				$this->apply_record($station, $record, $result);
			}
			$next = $response['next'] ?: ($response['body']['next_token'] ?? null);
		} while (!empty($next));

		$done = array('synced_until' => gmdate('Y-m-d\TH:i:s\Z', $started));
		if (empty($query['qso_since'])) {
			$done['qrz_fetched'] = 1;      // that was everything, QRZ confirmations included
		}
		$this->db->where('station_id', $station->station_id)->update('dxqso_station', $done);
		if (empty($done['qrz_fetched']) && empty($station->dxqso_qrz_fetched)) {
			$this->fetch_qrz_confirmations($station, $result);
		}
		return $result;
	}

	/*
	 * Once per location that synced with an earlier version, which dropped QRZ confirmations: read
	 * the whole log and fill them in on the QSOs already linked. Nothing else is touched, and
	 * "synced until" stays where it is: a full download leaves out deleted QSOs, so it must not
	 * stand in for a normal one.
	 */
	private function fetch_qrz_confirmations($station, &$result) {
		$table = $this->config->item('table_name');
		$next = null;
		do {
			$response = $this->request_page($station, array('format' => 'json'), $next);
			if ($response['code'] !== 200 || !is_array($response['body'])) {
				$result['errors'][] = sprintf(__("Older QRZ confirmations for %s not fetched, will try again: %s"),
					$station->station_callsign, $response['error'] ?: ('HTTP ' . $response['code']));
				return;
			}
			foreach (($response['body']['qsos'] ?? array()) as $record) {
				$record = array_change_key_case($record, CASE_UPPER);
				$qrz = $this->qrz_columns($record);
				if (!$qrz || empty($record['QSO_ID'])) {
					continue;
				}
				$local = $this->db->query('select q.COL_PRIMARY_KEY, (x.status = "Y" and not q.last_modified > x.uploaded_at) as in_step' .
					' from dxqso_qso x join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key' .
					' where x.qso_id = ? and q.station_id = ? limit 1', array($record['QSO_ID'], $station->station_id))->row();
				if ($local) {
					$this->db->where('COL_PRIMARY_KEY', $local->COL_PRIMARY_KEY)->update($table, $qrz);
					if ((int) $local->in_step === 1) {
						// This write moved last_modified: without this the QSO would read as edited
						// and go back to DxQSO. One with an edit still to send keeps waiting.
						$this->set_qso_state($local->COL_PRIMARY_KEY, $station->station_id, 'Y');
					}
				}
			}
			$next = $response['next'] ?: ($response['body']['next_token'] ?? null);
		} while (!empty($next));
		$this->db->where('station_id', $station->station_id)->update('dxqso_station', array('qrz_fetched' => 1));
	}

	private function request_page($station, $query, $next) {
		if (empty($next)) {
			return $this->request('GET', '/logbook/download', $station->dxqso_station_token, $query);
		}
		// The page cursor travels as a request header.
		$saved = $this->vendor_token();
		$url = $this->api_url() . '/logbook/download?' . http_build_query($query);
		$ch = curl_init($url);
		$found = null;
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $saved,
				'dxqso-station-token: Bearer ' . $station->dxqso_station_token,
				'Accept: application/json', 'X-Next-Token: ' . $next),
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$found) {
				if (stripos($line, 'x-next-token:') === 0) {
					$v = trim(substr($line, strlen('x-next-token:')));
					$found = ($v === '') ? null : $v;
				}
				return strlen($line);
			},
		));
		$raw = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = ($raw === false) ? curl_error($ch) : null;
		curl_close($ch);
		return array('code' => $code, 'body' => $raw ? json_decode($raw, true) : null, 'next' => $found,
			'error' => $error, 'raw' => is_string($raw) ? substr($raw, 0, 500) : '');
	}

	/* One downloaded record: delete, update, link or insert. */
	function apply_record($station, $record, &$result) {
		$record = array_change_key_case($record, CASE_UPPER);
		$qso_id = $record['QSO_ID'] ?? '';
		if ($qso_id === '') {
			$result['skipped']++;
			return;
		}
		$table = $this->config->item('table_name');
		$local = $this->db->query('select q.COL_PRIMARY_KEY, q.COL_LOTW_QSL_RCVD, q.COL_QRZCOM_QSO_DOWNLOAD_STATUS, x.status from dxqso_qso x join ' . $table .
			' q on q.COL_PRIMARY_KEY = x.qso_key where x.qso_id = ? and q.station_id = ? limit 1',
			array($qso_id, $station->station_id))->row();

		if (!empty($record['DELETED'])) {
			if ($local) {
				$this->load->model('logbook_model');
				$this->logbook_model->delete($local->COL_PRIMARY_KEY, $station->user_id);
				// Forget it at once: a dxqso_qso row whose QSO is gone reads as deleted here,
				// and its delete would be sent straight back to DxQSO.
				$this->db->where('qso_key', $local->COL_PRIMARY_KEY)->delete('dxqso_qso');
				$result['deleted']++;
			}
			return;
		}

		if ($local) {
			if ($local->status === 'M') {
				$result['skipped']++;    // edited here and not yet sent: this side's edit wins
				return;
			}
			$columns = $this->record_columns($record);
			// DxQSO answers N for every new QSO, before it has ever asked LoTW, and can hand back an
			// old copy of Wavelog's own QRZ status. Neither may undo a confirmation this log has.
			foreach (array('COL_LOTW_QSL_RCVD' => 'COL_LOTW_QSLRDATE',
				'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => 'COL_QRZCOM_QSO_DOWNLOAD_DATE') as $status => $date) {
				if ($local->$status === 'Y' && ($columns[$status] ?? '') !== 'Y') {
					unset($columns[$status], $columns[$date]);
				}
			}
			$this->db->where('COL_PRIMARY_KEY', $local->COL_PRIMARY_KEY)->update($table, $columns);
			$this->set_qso_state($local->COL_PRIMARY_KEY, $station->station_id, 'Y');
			$result['updated']++;
			return;
		}

		// Deleted here and not yet deleted on DxQSO (queued, or not yet noticed): do not bring it back.
		$gone = $this->db->query('select 1 from dxqso_pending_deletes where qso_id = ? and station_id = ?' .
			' union all select 1 from dxqso_qso x left join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key' .
			' where x.qso_id = ? and q.COL_PRIMARY_KEY is null limit 1',
			array($qso_id, $station->station_id, $qso_id))->row();
		if ($gone) {
			$result['skipped']++;
			return;
		}

		// Not known by id: the same QSO may already be here, logged before this sync existed.
		$this->load->model('logbook_model');
		$time_on = $this->adif_datetime($record['QSO_DATE'] ?? '', $record['TIME_ON'] ?? '');
		$match = $this->logbook_model->import_check($time_on, $record['CALL'] ?? '', $record['BAND'] ?? '',
			$record['MODE'] ?? '', $record['PROP_MODE'] ?? '', $record['SAT_NAME'] ?? '',
			$station->station_callsign, (string) $station->station_id);
		if (($match[0] ?? '') === 'Found') {
			$existing = $this->db->where('qso_key', $match[1])->get('dxqso_qso')->row();
			if (!$existing || empty($existing->qso_id)) {
				$qrz = $this->qrz_columns($record);
				if ($qrz) {
					$this->db->where('COL_PRIMARY_KEY', $match[1])->update($table, $qrz);
				}
				$this->set_qso_state($match[1], $station->station_id, 'Y', $qso_id);
				$result['linked']++;
				return;
			}
			// The match already carries a DxQSO id, so it is a DIFFERENT DxQSO record: the same
			// station worked again (or logged twice) within the 15-minute window. Import this one
			// too. Skipping it left it out of the log for good (250 of one operator's QSOs).
		}

		$adif = array();
		foreach ($record as $name => $value) {
			// QRZCOM_QSO_DOWNLOAD_*: see record_columns(). Wavelog's import reads it as a QRZ
			// confirmation, so it stays out; the real one is added from qrz_columns() below.
			if (in_array($name, array('QSO_ID', 'DELETED', 'DELETED_AT', 'QRZCOM_QSO_DOWNLOAD_STATUS',
					'QRZCOM_QSO_DOWNLOAD_DATE'), true) || is_array($value)) {
				continue;
			}
			$value = (string) $value;
			// ADIF dates are YYYYMMDD; DxQSO sends some (LOTW_QSLRDATE) as "YYYY-MM-DD hh:mm:ss",
			// which a strict import refuses along with the whole QSO.
			if (substr($name, -4) === 'DATE' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
				$value = $m[1] . $m[2] . $m[3];
			}
			$adif[strtolower($name)] = $value;
		}
		if (empty($adif['station_callsign'])) {
			$adif['station_callsign'] = $station->station_callsign;
		}
		// Parameters, in order: skipDuplicate, markClublog, markLotw, dxccAdif, markQrz, markEqsl,
		// markHrd, markDcl, skipexport (true: never echo a download back out), operatorName,
		// apicall (false: no "QSO logged" MQTT event for a download), skipStationCheck,
		// batchmode (true: hand back the row instead of saving it), station_id_ok (true: no
		// session in cron), station_profile, station_qslmsg, skipGridCheck (true: the Station
		// keeps its QSOs).
		$prepared = $this->logbook_model->import($adif, $station->station_id, true, false, false, false, false,
			false, false, false, true, false, false, false, true, true, null, null, true);
		$error = is_array($prepared) ? ($prepared['error'] ?? '') : (string) $prepared;
		if ($error !== '') {
			$result['errors'][] = strip_tags($error);
			return;
		}
		$row = $prepared['raw_qso'] ?? null;
		if (!is_array($row) || !$row) {
			$result['errors'][] = sprintf('%s %s %s %s not added: Wavelog prepared no QSO', $record['CALL'] ?? '?',
				$time_on, $record['BAND'] ?? '', $record['MODE'] ?? '');
			return;
		}
		// The import fills MY_* (grid, park, city, zones...) from this station location. A
		// download is DxQSO's record, made wherever the operator was: keep its own values.
		// (Matters most with an account key, where one location receives every Station.)
		// Wavelog's import does not know DxQSO's QRZ confirmation, so that is added here too.
		$row = array_merge($row, $this->my_columns($record), $this->qrz_columns($record));
		// Saved here, so the new QSO's id comes from this insert and nowhere else: a match by
		// call/time/band can land on a neighbour, and this record's DxQSO id would go onto it.
		if (!$this->db->insert($table, $row)) {
			$e = $this->db->error();
			$result['errors'][] = sprintf('%s %s %s %s not added: %s', $record['CALL'] ?? '?', $time_on,
				$record['BAND'] ?? '', $record['MODE'] ?? '', $e['message'] ?? 'insert refused');
			return;
		}
		$id = (int) $this->db->insert_id();
		$this->set_qso_state($id, $station->station_id, 'Y', $qso_id);
		$result['inserted']++;
	}

	/* The record's own MY_* columns (only those it carries and the log has). */
	private function my_columns($record) {
		$out = array();
		foreach ($this->record_columns($record) as $col => $value) {
			if (strpos($col, 'COL_MY_') === 0) {
				$out[$col] = $value;
			}
		}
		return $out;
	}

	/* The QSO table's columns: name => true when numeric (INT, DOUBLE...), false otherwise. */
	private function log_columns() {
		if ($this->columns === null) {
			$this->columns = array();
			foreach ($this->db->field_data($this->config->item('table_name')) as $field) {
				$this->columns[$field->name] = (bool) preg_match('/int|double|float|decimal|real/i', (string) $field->type);
			}
		}
		return $this->columns;
	}

	/*
	 * DxQSO's QRZ confirmation, in the columns Wavelog's own QRZ download fills. ADIF has no
	 * standard field for it, so DxQSO sends APP_DXQSO_QRZ_*. Only a confirmation is written: with
	 * none to report DxQSO sends nothing, and one Wavelog fetched from QRZ itself must stand.
	 */
	private function qrz_columns($record) {
		if (strtoupper((string) ($record['APP_DXQSO_QRZ_QSL_RCVD'] ?? '')) !== 'Y') {
			return array();
		}
		$out = array('COL_QRZCOM_QSO_DOWNLOAD_STATUS' => 'Y');
		$date = preg_replace('/\D/', '', (string) ($record['APP_DXQSO_QRZ_QSLRDATE'] ?? ''));
		if (strlen($date) >= 8) {
			$out['COL_QRZCOM_QSO_DOWNLOAD_DATE'] = substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2);
		}
		return array_intersect_key($out, $this->log_columns());
	}

	/* COL_* values for an update from a downloaded record: only columns the log has. */
	private function record_columns($record) {
		$this->log_columns();
		// QRZCOM_QSO_DOWNLOAD_* is only ever written by qrz_columns(), from DxQSO's own QRZ
		// confirmation. In ADIF that field means "downloaded from QRZ", not "confirmed", and
		// ADIF imports carry it that way; copied in, Wavelog showed it as confirmed.
		$never = array('COL_PRIMARY_KEY' => 1, 'COL_DXQSO_QSO_ID' => 1, 'COL_DXQSO_UPLOAD_STATUS' => 1,
			'COL_DXQSO_UPLOAD_DATE' => 1, 'COL_TIME_ON' => 1, 'COL_TIME_OFF' => 1,
			'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => 1, 'COL_QRZCOM_QSO_DOWNLOAD_DATE' => 1);
		$out = array();
		foreach ($record as $name => $value) {
			$col = 'COL_' . $name;
			if (isset($this->columns[$col]) && !isset($never[$col]) && !is_array($value)) {
				if ($value === '' || $value === null) {
					$out[$col] = null;
				} elseif ($this->columns[$col]) {
					// Wavelog keeps some ADIF Booleans (QSO_RANDOM, SWL...) in number columns, and
					// MariaDB refuses 'Y'/'N' there, which used to fail the whole download.
					$v = strtoupper(trim((string) $value));
					if ($v === 'Y') {
						$out[$col] = 1;
					} elseif ($v === 'N') {
						$out[$col] = 0;
					} elseif (is_numeric($v)) {
						$out[$col] = $value;
					}
					// Anything else is not a number: leave the column as it is.
				} else {
					$out[$col] = $value;
				}
			}
		}
		if (!empty($record['QSO_DATE']) && !empty($record['TIME_ON'])) {
			$out['COL_TIME_ON'] = $this->adif_datetime($record['QSO_DATE'], $record['TIME_ON']);
		}
		if (!empty($record['TIME_OFF'])) {
			$out['COL_TIME_OFF'] = $this->adif_datetime($record['QSO_DATE_OFF'] ?? ($record['QSO_DATE'] ?? ''), $record['TIME_OFF']);
		}
		return array_merge($out, $this->qrz_columns($record));
	}

	/* '20261010' + '1405[30]' -> '2026-10-10 14:05:30' */
	function adif_datetime($date, $time) {
		$time = str_pad(preg_replace('/\D/', '', (string) $time), 6, '0');
		$date = preg_replace('/\D/', '', (string) $date);
		if (strlen($date) !== 8) {
			return '';
		}
		return substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2) . ' ' .
			substr($time, 0, 2) . ':' . substr($time, 2, 2) . ':' . substr($time, 4, 2);
	}
}
