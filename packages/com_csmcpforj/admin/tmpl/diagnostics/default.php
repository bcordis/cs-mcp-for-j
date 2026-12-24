<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

/**
 * Diagnostics view (2.19.0). Bootstrap utilities and Atum variables only, so
 * it is readable in the dark theme too.
 *
 * @var \Cybersalt\Component\Csmcpforj\Administrator\View\Diagnostics\HtmlView $this
 */

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ConnectionDiagnostics;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$e      = fn ($s): string => $this->escape((string) $s);
$f      = $this->facts;
$s      = $f['settings'];
$v      = $f['versions'];
$hc     = $f['header_check'];
$yesNo  = static fn ($b): string => Text::_($b ? 'JYES' : 'JNO');
$date   = static fn (?string $utc): string => $utc ? HTMLHelper::_('date', $utc, Text::_('DATE_FORMAT_LC5')) : '–';
$logs   = Route::_('index.php?option=com_csmcpforj&view=logs', false);
$alerts = ['danger' => 'alert-danger', 'warning' => 'alert-warning', 'ok' => 'alert-success', 'info' => 'alert-info'];
// text-bg-* picks a readable text colour for each background, in light and
// dark mode (WCAG 1.4.3; bg-info text-dark was 2.79:1 on Atum's blue).
$status = [
	'active'       => 'text-bg-success',
	'renewable'    => 'text-bg-info',
	'ended'        => 'text-bg-secondary',
	'disconnected' => 'text-bg-dark',
];
?>
<div class="csmcpforj-diagnostics">

	<p class="lead"><?php echo Text::_('COM_CSMCPFORJ_DIAG_INTRO'); ?></p>

	<form action="<?php echo Route::_('index.php?option=com_csmcpforj&view=diagnostics'); ?>" method="post" class="mb-4">
		<input type="hidden" name="probe" value="1">
		<?php echo HTMLHelper::_('form.token'); ?>
		<button type="submit" class="btn btn-primary">
			<span class="icon-loop" aria-hidden="true"></span>
			<?php echo Text::_('COM_CSMCPFORJ_DIAG_RUN_BTN'); ?>
		</button>
		<span class="small text-body-secondary ms-2"><?php echo Text::_('COM_CSMCPFORJ_DIAG_RUN_HINT'); ?></span>
	</form>

	<h2 class="h4"><?php echo Text::_('COM_CSMCPFORJ_DIAG_FINDINGS'); ?></h2>
	<?php foreach ($this->findings as $finding) : ?>
		<div class="alert <?php echo $alerts[$finding['level']] ?? 'alert-info'; ?>" role="status">
			<?php // Language strings may hold markup (links, <code>); the arguments are escaped. ?>
			<?php echo ConnectionDiagnostics::sentences($finding, static fn (string $key, array $args, ?int $count): string => ConnectionDiagnostics::findingText($key, array_map($e, $args), $count)); ?>
		</div>
	<?php endforeach; ?>

	<div class="row g-4 mt-1">
		<div class="col-lg-6">
			<h2 class="h4"><?php echo Text::_('COM_CSMCPFORJ_DIAG_SETUP'); ?></h2>
			<table class="table table-sm">
				<tbody>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_SITE_URL'); ?></th><td><code><?php echo $e($s['site_url']); ?></code></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_MCP_URL'); ?></th><td><code><?php echo $e($s['mcp_url']); ?></code></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_VERSIONS'); ?></th><td>MCP for J <?php echo $e($v['mcp_for_j']); ?> · Joomla <?php echo $e($v['joomla']); ?> · PHP <?php echo $e($v['php']); ?> (<?php echo $e($v['php_sapi']); ?>)</td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_SERVER'); ?></th><td><?php echo $e($v['server'] !== '' ? $v['server'] : '–'); ?> · <?php echo $e($v['database']); ?></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_OAUTH'); ?></th><td><?php echo $yesNo($s['oauth_enabled']); ?> · <?php echo Text::sprintf('COM_CSMCPFORJ_DIAG_LIFETIMES', Text::plural('COM_CSMCPFORJ_DIAG_LIFETIME_ACCESS', (int) $s['access_ttl']), Text::plural('COM_CSMCPFORJ_DIAG_LIFETIME_REFRESH', (int) $s['refresh_days'])); ?></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_LOG_LEVEL'); ?></th><td><?php echo Text::_('COM_CSMCPFORJ_CONFIG_LOG_LEVEL_' . strtoupper($s['log_level'])); ?></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_LIVE_SITE'); ?></th><td><?php echo $yesNo($s['live_site']); ?></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_HTACCESS'); ?></th><td><?php echo $f['htaccess']['exists'] ? Text::sprintf('COM_CSMCPFORJ_DIAG_HTACCESS_RULE', $yesNo($f['htaccess']['auth_rule'])) : Text::_('COM_CSMCPFORJ_DIAG_HTACCESS_NONE'); ?></td></tr>
					<tr><th scope="row"><?php echo Text::_('COM_CSMCPFORJ_DIAG_CLOCK'); ?></th><td><?php echo $f['clock_skew_s'] === null ? '–' : Text::plural('COM_CSMCPFORJ_DIAG_CLOCK_VALUE', abs((int) $f['clock_skew_s'])); ?></td></tr>
					<tr>
						<th scope="row"><?php echo Text::_('COM_CSMCPFORJ_CHECK_AUTH_HEADER'); ?></th>
						<td>
							<?php if ($hc === null) : ?>
								<span class="text-body-secondary"><?php echo Text::_('COM_CSMCPFORJ_DIAG_NOT_RUN'); ?></span>
							<?php else : ?>
								<span class="<?php echo $hc['ok'] ? 'text-success' : 'text-danger'; ?>"><?php echo $hc['ok'] ? '&#10003;' : '&#10007;'; ?></span>
								<?php echo $e($hc['detail']); ?>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<div class="col-lg-6">
			<h2 class="h4"><?php echo Text::plural('COM_CSMCPFORJ_DIAG_COUNTS', ConnectionDiagnostics::DAYS); ?></h2>
			<?php if ($f['counts'] === []) : ?>
				<p class="text-body-secondary"><?php echo Text::_('COM_CSMCPFORJ_DIAG_NO_LOG'); ?></p>
			<?php else : ?>
				<table class="table table-sm">
					<tbody>
						<?php foreach ($f['counts'] as $kind => $count) : ?>
							<tr>
								<th scope="row" class="fw-normal"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COUNT_' . strtoupper($kind)); ?></th>
								<td class="text-end<?php echo $count > 0 && in_array($kind, ['refresh_reuse', 'server_errors', 'token_address'], true) ? ' text-danger fw-bold' : ''; ?>"><?php echo (int) $count; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
	</div>

	<h2 class="h4 mt-3" id="csmcpforj-diag-connections-title"><?php echo Text::_('COM_CSMCPFORJ_DIAG_CONNECTIONS'); ?></h2>
	<?php if ($f['connections'] === []) : ?>
		<p class="text-body-secondary"><?php echo Text::_('COM_CSMCPFORJ_DIAG_NO_CONNECTIONS'); ?></p>
	<?php else : ?>
		<?php // Scrolls sideways on narrow screens: focusable so the keyboard can scroll it (WCAG 2.1.1). ?>
		<div class="table-responsive" tabindex="0" role="region" aria-labelledby="csmcpforj-diag-connections-title">
			<table class="table table-sm table-striped align-middle">
				<thead>
					<tr>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_APP'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_USER'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_STATUS'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_FIRST'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_LAST_ISSUED'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_LAST_USED'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_ACCESS'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_REFRESH'); ?></th>
						<th scope="col" class="text-end"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_RENEWALS'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($f['connections'] as $row) : ?>
						<tr>
							<td><?php echo $e($row['client_name'] !== '' ? $row['client_name'] : $row['client_id']); ?></td>
							<td><?php echo $e($row['username'] ?? ('#' . (int) $row['user_id'])); ?></td>
							<td><span class="badge <?php echo $status[$row['status']] ?? 'text-bg-secondary'; ?>"><?php echo Text::_('COM_CSMCPFORJ_DIAG_STATUS_' . strtoupper($row['status'])); ?></span></td>
							<td><?php echo $date($row['first_seen']); ?></td>
							<td><?php echo $date($row['last_issued']); ?></td>
							<td><?php echo $date($row['last_used']); ?></td>
							<td><?php echo $date($row['access_until']); ?></td>
							<td><?php echo $date($row['refresh_until']); ?></td>
							<td class="text-end"><?php echo (int) $row['renewals']; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="small text-body-secondary"><?php echo Text::_('COM_CSMCPFORJ_DIAG_CONNECTIONS_HINT'); ?></p>
	<?php endif; ?>

	<h2 class="h4 mt-3" id="csmcpforj-diag-problems-title"><?php echo Text::_('COM_CSMCPFORJ_DIAG_PROBLEMS'); ?></h2>
	<?php if ($f['problems'] === []) : ?>
		<p class="text-body-secondary"><?php echo Text::_('COM_CSMCPFORJ_DIAG_NO_PROBLEMS'); ?></p>
	<?php else : ?>
		<div class="table-responsive" tabindex="0" role="region" aria-labelledby="csmcpforj-diag-problems-title">
			<table class="table table-sm align-middle">
				<thead>
					<tr>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_WHEN'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_EVENT'); ?></th>
						<th scope="col"><?php echo Text::_('COM_CSMCPFORJ_DIAG_COL_WHAT'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($f['problems'] as $p) : ?>
						<tr>
							<td class="text-nowrap"><?php echo $date($p['created']); ?></td>
							<td class="text-nowrap">
								<span class="badge <?php echo $p['status'] === 'error' ? 'text-bg-danger' : 'text-bg-warning'; ?>"><?php echo $e($p['event']); ?></span>
							</td>
							<td>
								<?php echo $e($p['summary']); ?>
								<?php if ($p['request_id'] !== '') : ?>
									<a class="small ms-1" href="<?php echo $e($logs . '&filter[request_id]=' . rawurlencode((string) $p['request_id'])); ?>"><?php echo Text::_('COM_CSMCPFORJ_DIAG_IN_LOGS'); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>

	<h2 class="h4 mt-3" id="csmcpforj-diag-report-title"><?php echo Text::_('COM_CSMCPFORJ_DIAG_REPORT'); ?></h2>
	<p class="small" id="csmcpforj-diag-report-hint"><?php echo Text::_('COM_CSMCPFORJ_DIAG_REPORT_HINT'); ?></p>
	<textarea id="csmcpforj-diag-report" class="form-control font-monospace small" rows="14" readonly aria-labelledby="csmcpforj-diag-report-title" aria-describedby="csmcpforj-diag-report-hint"><?php echo $e($this->report); ?></textarea>
	<button type="button" class="btn btn-secondary mt-2" id="csmcpforj-diag-copy">
		<span class="icon-copy" aria-hidden="true"></span>
		<?php echo Text::_('COM_CSMCPFORJ_DIAG_COPY_BTN'); ?>
	</button>
	<?php // Empty until a copy: a live region that is hidden when its text arrives isn't announced (WCAG 4.1.3). ?>
	<span class="small text-success-emphasis ms-2" id="csmcpforj-diag-copied" role="status" data-text="<?php echo $e(Text::_('COM_CSMCPFORJ_DIAG_COPIED')); ?>"></span>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
	var btn = document.getElementById('csmcpforj-diag-copy');
	var box = document.getElementById('csmcpforj-diag-report');
	var ok  = document.getElementById('csmcpforj-diag-copied');
	if (!btn || !box) { return; }

	btn.addEventListener('click', function () {
		// Cleared first, so a second copy is announced again.
		var done = function () {
			ok.textContent = '';
			window.setTimeout(function () { ok.textContent = ok.getAttribute('data-text'); }, 100);
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(box.value).then(done, function () { box.select(); document.execCommand('copy'); done(); });
		} else {
			box.select();
			document.execCommand('copy');
			done();
		}
	});
});
</script>
