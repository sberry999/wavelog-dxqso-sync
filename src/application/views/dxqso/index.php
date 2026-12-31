<?php
/* DxQSO two-way sync settings: one row per station location. See controllers/Dxqso.php. */
$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$schedule_off = array_filter(array('dxqso_upload', 'dxqso_download'), function ($id) use ($cron_enabled) {
	return empty($cron_enabled[$id]);
});
?>
<div class="container">

	<h2><?= $h($page_title); ?></h2>

	<?php $this->load->view('layout/messages'); ?>

	<div class="card mb-3">
		<div class="card-body">
			<p><?= __("Keeps a station location in step with DxQSO, both ways: QSOs logged here are sent to DxQSO, and QSOs added, changed or deleted on DxQSO (from LoTW, QRZ, other loggers or apps) come back here."); ?></p>
			<p class="mb-0 text-muted small"><?= sprintf(__("Paste a key from your %s: a Station's API token keeps this location in step with that one Station; an account API key covers every Station on the account. Leave the key empty to stop syncing a location."),
				"<a href='https://dxqso.net/lotw/stations/' target='_blank' rel='noopener'>" . __("DxQSO Stations page") . "</a>"); ?></p>
		</div>
	</div>

	<?php if ($schedule_off) { ?>
	<div class="alert alert-warning" role="alert">
		<?= __("The scheduled DxQSO jobs are switched off, so QSOs are only exchanged as they are saved (with MQTT) and when you press Sync now."); ?>
		<?php if ($this->session->userdata('user_type') == 99) { ?>
			<?= sprintf(__("Switch on %s in the %s."), '<em>dxqso_upload</em> / <em>dxqso_download</em>',
				"<a href='" . site_url('cron') . "'>" . __("Cron Manager") . "</a>"); ?>
		<?php } else { ?>
			<?= __("Ask your Wavelog administrator to switch them on in the Cron Manager."); ?>
		<?php } ?>
	</div>
	<?php } ?>

	<?php if (!$mqtt_on) { ?>
	<div class="alert alert-info" role="alert">
		<?= __("Wavelog's MQTT is not set up, so QSOs go to DxQSO on the schedule even when a location is set to send them as each QSO is saved."); ?>
		<a href="https://github.com/sberry999/wavelog-dxqso-sync#send-qsos-as-you-save-them-mqtt" target="_blank" rel="noopener"><?= __("How to set it up"); ?></a>
	</div>
	<?php } ?>

	<?php if (!$locations) { ?>
		<p><?= sprintf(__("You have no station locations yet. Create one in %s first."), "<a href='" . site_url('stationsetup') . "'>" . __("Station Setup") . "</a>"); ?></p>
	<?php } else { ?>
	<form method="post" action="<?= site_url('dxqso/save'); ?>" autocomplete="off">
		<div class="table-responsive">
		<table class="table table-striped align-middle">
			<thead>
				<tr>
					<th><?= __("Station location"); ?></th>
					<th style="min-width: 18em;"><?= __("DxQSO key"); ?></th>
					<th><?= __("Send QSOs to DxQSO"); ?></th>
					<th><?= __("Bring DxQSO changes here"); ?></th>
					<th><?= __("Status"); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ($locations as $loc) {
				$n = 'location[' . (int) $loc->station_id . ']';
				$on = ($loc->station_token !== ''); ?>
				<tr>
					<td>
						<?= $h($loc->station_profile_name); ?><br>
						<span class="callsign small"><?= $h($loc->station_callsign); ?></span>
						<?php if ($loc->station_gridsquare) { ?><span class="text-muted small"> · <?= $h($loc->station_gridsquare); ?></span><?php } ?>
					</td>
					<td>
						<div class="input-group input-group-sm">
							<input type="password" class="form-control" name="<?= $n; ?>[token]" value="<?= $h($loc->station_token); ?>" aria-label="<?= __("DxQSO key"); ?>">
							<span class="input-group-btn"><button class="btn btn-default btn-pwd-showhide" type="button"><i class="fa fa-eye-slash"></i></button></span>
						</div>
						<?php if ($on) { ?><div class="form-text small"><?= $h($this->dxqso_model->describe_key($loc->station_token)); ?></div><?php } ?>
					</td>
					<td>
						<select class="form-select form-select-sm" name="<?= $n; ?>[realtime]">
							<option value="1" <?= ((int) $loc->realtime === 1) ? 'selected' : ''; ?>><?= __("As each QSO is saved"); ?></option>
							<option value="0" <?= ((int) $loc->realtime === 0) ? 'selected' : ''; ?>><?= __("On the schedule only"); ?></option>
							<option value="-1" <?= ((int) $loc->realtime === -1) ? 'selected' : ''; ?>><?= __("Paused"); ?></option>
						</select>
					</td>
					<td>
						<select class="form-select form-select-sm" name="<?= $n; ?>[download]">
							<option value="1" <?= ((int) $loc->download === 1) ? 'selected' : ''; ?>><?= __("Yes"); ?></option>
							<option value="0" <?= ((int) $loc->download === 0) ? 'selected' : ''; ?>><?= __("No"); ?></option>
						</select>
					</td>
					<td class="small">
						<?php if (!$on) { ?>
							<span class="text-muted"><?= __("Not synced"); ?></span>
						<?php } else { ?>
							<?php if ((int) $loc->realtime === -1) { ?><span class="badge text-bg-warning"><?= __("Paused"); ?></span><br><?php } ?>
							<?= sprintf(__("%d synced"), $loc->synced); ?>,
							<?= sprintf(__("%d waiting"), $loc->waiting); ?><?php if ($loc->rejected) { ?>,
							<span class="text-danger"><?= sprintf(__("%d rejected"), $loc->rejected); ?></span><?php } ?><br>
							<span class="text-muted"><?= __("Last download"); ?>: <?= $loc->synced_until ? $h(str_replace(array('T', 'Z'), array(' ', ' UTC'), $loc->synced_until)) : __("never"); ?></span>
						<?php } ?>
					</td>
				</tr>
			<?php } ?>
			</tbody>
		</table>
		</div>
		<p class="text-muted small"><?= __("A location is paused automatically when DxQSO refuses its key. Choose a send option again to resume it."); ?></p>
		<button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?= __("Save"); ?></button>
		<button type="button" class="btn btn-secondary ms-2" id="dxqso-sync-now"><i class="fas fa-sync"></i> <?= __("Sync now"); ?></button>
	</form>
	<pre class="mt-3 small" id="dxqso-sync-result" style="display: none; white-space: pre-wrap;"></pre>
	<?php } ?>
</div>

<script>
document.getElementById('dxqso-sync-now')?.addEventListener('click', async function () {
	const button = this, out = document.getElementById('dxqso-sync-result');
	button.disabled = true;
	out.style.display = 'block';
	out.textContent = <?= json_encode(__("Syncing with DxQSO…")); ?>;
	try {
		const response = await fetch(<?= json_encode(site_url('dxqso/sync')); ?>, {method: 'POST', credentials: 'same-origin'});
		const body = await response.json();
		const lines = [];
		for (const s of (body.stations || [])) {
			const u = s.upload, d = s.download;
			lines.push(s.station + ' (' + s.callsign + '): ' +
				<?= json_encode(__("sent")); ?> + ' ' + u.sent + ', ' +
				(u.kept ? <?= json_encode(__("kept by DxQSO (confirmed)")); ?> + ' ' + u.kept + ', ' : '') +
				<?= json_encode(__("rejected")); ?> + ' ' + u.rejected + ', ' +
				<?= json_encode(__("deleted on DxQSO")); ?> + ' ' + u.deleted + ' · ' +
				<?= json_encode(__("new")); ?> + ' ' + d.inserted + ', ' + <?= json_encode(__("updated")); ?> + ' ' + d.updated + ', ' +
				<?= json_encode(__("matched")); ?> + ' ' + d.linked + ', ' + <?= json_encode(__("deleted here")); ?> + ' ' + d.deleted);
			for (const e of [...(u.errors || []), ...(d.errors || [])]) {
				lines.push('    ' + e);
			}
		}
		out.textContent = lines.length ? lines.join('\n') : <?= json_encode(__("No station location has a DxQSO key yet.")); ?>;
	} catch (e) {
		out.textContent = <?= json_encode(__("Sync failed:")); ?> + ' ' + e;
	}
	button.disabled = false;
});
</script>
