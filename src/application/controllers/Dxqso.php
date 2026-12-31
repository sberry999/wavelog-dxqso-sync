<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/*
 * Two-way sync with DxQSO. See application/models/Dxqso_model.php.
 *
 *   index.php/dxqso           (user)  settings: a DxQSO key and switches per station location
 *   index.php/dxqso/save      (user)  save the settings
 *   index.php/dxqso/upload    (cron)  send pending QSOs and deletes for every synced station
 *   index.php/dxqso/download  (cron)  apply DxQSO's changes to every synced station
 *   index.php/dxqso/sync      (user)  both, now, for the signed-in user's station locations
 *   php index.php dxqso listen (command line)  send QSO changes as Wavelog publishes them over
 *                                         MQTT (Wavelog 3.2.8 or later, $config['mqtt_server'])
 */
class Dxqso extends CI_Controller {

	function __construct() {
		parent::__construct();
		if (MAINTENANCE_MODE && $this->session->userdata('user_id') == '') {
			echo __("Maintenance Mode is active. Try again later.") . "\n";
			redirect('user/login');
		}
	}

	/* Settings: one row per station location of the signed-in user. */
	public function index() {
		$this->user_only();
		$this->load->library('form_validation');     // layout/messages shows validation errors
		$this->load->model('dxqso_model');
		$data['page_title'] = __("DxQSO Sync");
		$data['locations'] = $this->dxqso_model->user_locations($this->session->userdata('user_id'));
		$this->load->model('cron_model');
		$data['cron_enabled'] = array();
		foreach ($this->cron_model->get_crons() as $cron) {
			if (in_array($cron->id, array('dxqso_upload', 'dxqso_download'), true)) {
				$data['cron_enabled'][$cron->id] = ((string) $cron->enabled === '1');
			}
		}
		$data['mqtt_on'] = (($this->config->item('mqtt_server') ?? '') !== '');
		$this->load->view('interface_assets/header', $data);
		$this->load->view('dxqso/index', $data);
		$this->load->view('interface_assets/footer');
	}

	public function save() {
		$this->user_only();
		$this->load->model('dxqso_model');
		$this->load->model('stations');
		$posted = $this->input->post('location');
		$saved = 0;
		foreach ((is_array($posted) ? $posted : array()) as $station_id => $values) {
			if (!ctype_digit((string) $station_id) || !$this->stations->check_station_is_accessible($station_id)) {
				continue;
			}
			$this->dxqso_model->save_location((int) $station_id, $values['token'] ?? '',
				$values['realtime'] ?? 1, $values['download'] ?? 1);
			$saved++;
		}
		$this->session->set_flashdata('success', sprintf(_ngettext("DxQSO settings saved for %d station location.",
			"DxQSO settings saved for %d station locations.", $saved), $saved));
		redirect('dxqso');
	}

	public function upload() {
		$this->cron_only();
		$this->load->model('cron_model');
		$this->cron_model->set_last_run($this->router->class . '_' . $this->router->method);
		$this->load->model('dxqso_model');
		$this->dxqso_model->purge_orphans();
		foreach ($this->dxqso_model->stations() as $station) {
			$r = $this->dxqso_model->upload_station($station);
			$this->report('upload', $station, sprintf('%d sent, %d kept by DxQSO (confirmed), %d rejected, %d deleted', $r['sent'], $r['kept'], $r['rejected'], $r['deleted']), $r['errors']);
		}
	}

	public function download() {
		$this->cron_only();
		$this->load->model('cron_model');
		$this->cron_model->set_last_run($this->router->class . '_' . $this->router->method);
		$this->load->model('dxqso_model');
		foreach ($this->dxqso_model->stations() as $station) {
			if ((int) $station->dxqso_download !== 1) {
				continue;
			}
			$r = $this->dxqso_model->download_station($station);
			$this->report('download', $station, sprintf('%d new, %d updated, %d matched, %d deleted, %d skipped',
				$r['inserted'], $r['updated'], $r['linked'], $r['deleted'], $r['skipped']), $r['errors']);
		}
	}

	/* "Sync with DxQSO now" for the signed-in user: upload first, then download. JSON. */
	public function sync() {
		if (!$this->user_model->authorize(2)) {
			$this->output->set_status_header(403);
			return;
		}
		session_write_close();     // a long sync must not block the user's other pages
		$this->load->model('dxqso_model');
		$this->load->model('stations');
		$this->dxqso_model->purge_orphans();
		$out = array();
		foreach ($this->dxqso_model->stations() as $station) {
			if (!$this->stations->check_station_is_accessible($station->station_id)) {
				continue;
			}
			$up = $this->dxqso_model->upload_station($station);
			$down = ((int) $station->dxqso_download === 1) ? $this->dxqso_model->download_station($station)
				: array('inserted' => 0, 'updated' => 0, 'linked' => 0, 'deleted' => 0, 'skipped' => 0, 'errors' => array());
			$out[] = array('station' => $station->station_profile_name, 'callsign' => $station->station_callsign,
				'upload' => $up, 'download' => $down);
		}
		header('Content-Type: application/json');
		echo json_encode(array('stations' => $out));
	}

	/*
	 * Long-running: subscribe to Wavelog's QSO events on the MQTT broker and send each change to
	 * DxQSO a moment after it happens. Changes to one station location are gathered for
	 * LISTEN_GATHER seconds, so a batch edit of many QSOs goes up as one upload. Anything the
	 * listener misses (it was stopped, the broker was down) the scheduled upload still finds.
	 */
	const LISTEN_GATHER = 2;

	public function listen() {
		if (!is_cli()) {
			$this->output->set_status_header(403);
			return;
		}
		$server = (string) ($this->config->item('mqtt_server') ?? '');
		if ($server === '') {
			echo "DxQSO listener: \$config['mqtt_server'] is not set, so Wavelog publishes no QSO events. Not listening.\n";
			sleep(300);     // when run under a supervisor, do not restart in a tight loop
			exit(1);
		}
		require_once FCPATH . 'src/phpMQTT.php';
		$this->load->model('dxqso_model');
		$this->db->save_queries = false;     // a long-running process must not keep every query
		$prefix = (string) ($this->config->item('mqtt_prefix') ?? 'wavelog/');
		$port = (int) ($this->config->item('mqtt_port') ?? 1883);

		$mqtt = new Wavelog\phpMQTT($server, $port, uniqid('dxqso_'));
		while (!$mqtt->connect(true, null, $this->config->item('mqtt_username') ?? null, $this->config->item('mqtt_password') ?? null)) {
			echo date('c') . " DxQSO listener: cannot reach the MQTT broker at $server:$port, trying again in 30 s\n";
			sleep(30);
		}
		$waiting = array();      // station_id => ['due' => time, 'edited' => keys, 'deleted' => keys]
		$mqtt->subscribe(array($prefix . 'qso/#' => array('qos' => 0, 'function' =>
			function ($topic, $message) use (&$waiting, $prefix) {
				// qso/logged/<user>, qso/logged/api/<user>, qso/edited/<user>, qso/deleted/<user>
				$what = explode('/', substr($topic, strlen($prefix)))[1] ?? '';
				$qso = json_decode($message, true);
				if (!is_array($qso) || !in_array($what, array('logged', 'edited', 'deleted'), true)
					|| !ctype_digit((string) ($qso['station_id'] ?? ''))) {
					return;
				}
				$station_id = (int) $qso['station_id'];
				if (!isset($waiting[$station_id])) {
					$waiting[$station_id] = array('due' => time() + self::LISTEN_GATHER, 'edited' => array(), 'deleted' => array());
				}
				if ($what !== 'logged' && ctype_digit((string) ($qso['COL_PRIMARY_KEY'] ?? ''))) {
					$waiting[$station_id][$what][] = (int) $qso['COL_PRIMARY_KEY'];
				}
			})));
		echo date('c') . " DxQSO listener: subscribed to {$prefix}qso/# on $server:$port\n";

		while (true) {
			$mqtt->proc();      // one message, or a short sleep; reconnects by itself
			foreach ($waiting as $station_id => $w) {
				if ($w['due'] > time()) {
					continue;
				}
				unset($waiting[$station_id]);
				$this->db->reconnect();      // the connection may have timed out while idle
				$r = $this->dxqso_model->mqtt_changes($station_id, $w['edited'], $w['deleted']);
				if ($r !== null) {
					$station = $this->dxqso_model->station($station_id);
					$this->report('upload', $station ?: (object) array('station_callsign' => '?', 'station_id' => $station_id),
						sprintf('%d sent, %d kept by DxQSO (confirmed), %d rejected, %d deleted', $r['sent'], $r['kept'], $r['rejected'], $r['deleted']), $r['errors']);
				}
			}
		}
	}

	private function user_only() {
		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
	}

	private function cron_only() {
		$this->load->helper('cronauth');
		if (!cronauth_allowed(3)) {
			$this->output->set_status_header(403);
			exit();
		}
	}

	private function report($what, $station, $summary, $errors) {
		$line = sprintf('DxQSO %s, %s (station_id %d): %s', $what, $station->station_callsign, $station->station_id, $summary);
		echo $line . "\n";
		log_message('debug', $line);
		foreach ($errors as $e) {
			echo '  ' . $e . "\n";
			log_message('error', 'DxQSO ' . $what . ': ' . $e);
		}
	}
}
