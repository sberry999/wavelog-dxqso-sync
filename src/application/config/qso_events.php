<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
| -------------------------------------------------------------------------
| QSO event listeners
| -------------------------------------------------------------------------
| Models called when a QSO is added, changed or deleted. See
| application/libraries/Qso_events.php for the events and what each receives.
*/
$config['listeners'] = array(
	'dxqso_model',     // two-way sync with DxQSO
);
