<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/*
 * QSO events: lets an add-on react to QSOs being added, changed or deleted without editing
 * Logbook_model. Logbook_model fires the event; every model listed in
 * application/config/qso_events.php that has a method named on_<event> is called.
 *
 *   qso_after_insert   ($qso_key, $data)   after a QSO is saved, real-time exports only
 *                                            (not for imports run with skipexport)
 *   qso_after_update   ($qso_key)          after a QSO is edited
 *   qso_before_delete  ($row)              before a QSO is deleted; $row is the full QSO row
 *
 * A listener may return a list of messages to show the user, each
 * ['provider' => name, 'message' => text]. Only qso_after_insert shows them. A listener that
 * throws is logged and skipped: an add-on must never stop a QSO being saved or deleted.
 */
class Qso_events {

	private $CI;
	private $listeners = null;

	function __construct() {
		$this->CI = &get_instance();
	}

	public function fire($event, ...$args) {
		$messages = array();
		foreach ($this->listeners() as $model) {
			try {
				$this->CI->load->model($model);
				$name = strtolower(basename($model));
				$method = 'on_' . $event;
				if (!method_exists($this->CI->$name, $method)) {
					continue;
				}
				foreach ((array) $this->CI->$name->$method(...$args) as $m) {
					if (is_array($m) && isset($m['message'])) {
						$text = preg_replace('/\s+/', ' ', strip_tags((string) $m['message']));
						$messages[] = array('provider' => (string) ($m['provider'] ?? $name),
							'message' => mb_substr(htmlspecialchars($text), 0, 120) . (mb_strlen($text) > 120 ? '…' : ''));
					}
				}
			} catch (Throwable $e) {
				log_message('error', 'QSO event ' . $event . ' failed in ' . $model . ': ' . $e->getMessage());
			}
		}
		return $messages;
	}

	private function listeners() {
		if ($this->listeners === null) {
			$this->CI->config->load('qso_events', TRUE, TRUE);
			$this->listeners = (array) ($this->CI->config->item('listeners', 'qso_events') ?: array());
		}
		return $this->listeners;
	}
}
