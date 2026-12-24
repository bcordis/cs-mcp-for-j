<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Cybersalt\Component\Csmcpforj\Administrator\View\Catalog\HtmlView $this */

// Bootstrap's modal script, for the install / update / uninstall lock-out.
HTMLHelper::_('bootstrap.modal');

/** data-csmcpforj-lock attribute: the lock-out modal's heading for this action on this add-on. */
$lockAttr = static fn (string $key, array $addon): string => ' data-csmcpforj-lock="'
	. htmlspecialchars(Text::sprintf($key, (string) ($addon['name'] ?? '')), ENT_QUOTES, 'UTF-8') . '"';

$endpoint   = htmlspecialchars($this->sourceUrl, ENT_QUOTES, 'UTF-8');
$optionsUrl = htmlspecialchars(\Cybersalt\Component\Csmcpforj\Administrator\Helper\OptionsLink::url('catalog', 'index.php?option=com_csmcpforj&view=catalog'), ENT_QUOTES, 'UTF-8');
$refreshUrl = Route::_('index.php?option=com_csmcpforj&task=catalog.refresh&' . Session::getFormToken() . '=1');

$sourceLabels = [
	'remote'   => Text::_('COM_CSMCPFORJ_CATALOG_SOURCE_REMOTE'),
	'cache'    => Text::_('COM_CSMCPFORJ_CATALOG_SOURCE_CACHE'),
	'fallback' => Text::_('COM_CSMCPFORJ_CATALOG_SOURCE_FALLBACK'),
	'empty'    => Text::_('COM_CSMCPFORJ_CATALOG_SOURCE_EMPTY'),
];
$sourceLabel = $sourceLabels[$this->catalogSource] ?? $this->catalogSource;

$fetchedLine = '';
if ($this->fetchedAt) {
	$fetchedLine = Text::sprintf(
		'COM_CSMCPFORJ_CATALOG_FETCHED_LINE',
		HTMLHelper::_('date', '@' . $this->fetchedAt, Text::_('DATE_FORMAT_LC2'))
	);
}
?>
<style>
/*
 * Advisory disclosure — theme-aware (Atum light + dark) styling.
 * Bootstrap's stock `alert-warning` (etc.) uses hardcoded bright hues that
 * don't respect Atum dark mode, so on a dark card background the title
 * washes out, inline <code> tags fade into the alert bg, and the whole
 * block over-attracts the eye. This ruleset uses Bootstrap 5.3's semantic
 * theme tokens (--bs-*-bg-subtle, --bs-*-text-emphasis, --bs-body-bg,
 * --bs-tertiary-bg) which flip automatically under [data-bs-theme="dark"].
 */
.csmcpforj-advisory {
	background: var(--bs-tertiary-bg);
	color: var(--bs-body-color);
}
.csmcpforj-advisory summary {
	color: var(--bs-emphasis-color);
	list-style: none;
}
.csmcpforj-advisory summary::-webkit-details-marker { display: none; }
.csmcpforj-advisory summary::before {
	content: '▸';
	display: inline-block;
	margin-right: .35em;
	transition: transform .15s ease;
}
.csmcpforj-advisory[open] summary::before { transform: rotate(90deg); }
.csmcpforj-advisory-info    { border-left: 4px solid var(--bs-info-border-subtle) !important; }
.csmcpforj-advisory-warning { border-left: 4px solid var(--bs-warning-border-subtle) !important; }
.csmcpforj-advisory-danger  { border-left: 4px solid var(--bs-danger-border-subtle) !important; }
/* !important because Atum's dark-mode default color on <summary>/bold text
 * has higher-specificity or later-loaded rules that would otherwise beat
 * our theme-token color. Confirmed 2026-07-09 — without !important the
 * summary rendered as plain white in dark mode instead of the accent hue. */
.csmcpforj-advisory-info    summary { color: var(--bs-info) !important; }
.csmcpforj-advisory-warning summary { color: var(--bs-warning) !important; }
.csmcpforj-advisory-danger  summary { color: var(--bs-danger) !important; }
.csmcpforj-advisory .csmcpforj-advisory-body {
	color: var(--bs-body-color);
}
.csmcpforj-advisory .csmcpforj-advisory-body code {
	background: var(--bs-body-bg);
	color: var(--bs-emphasis-color);
	padding: .1em .35em;
	border-radius: .2em;
	font-size: .95em;
	border: 1px solid var(--bs-border-color);
}
.csmcpforj-advisory .csmcpforj-advisory-body a {
	color: var(--bs-link-color) !important;
	text-decoration: underline;
}
/* Atum dark-mode explicit fallback in case its stylesheet suppresses
 * --bs-link-color at higher specificity than our rule. Confirmed 2026-07-21
 * that under Atum dark the advisory body link (e.g. the GitHub feedback link
 * in the StageIt experimental warning) rendered stubbornly bright default
 * blue instead of picking up Bootstrap 5.3's softer dark-theme link color. */
[data-bs-theme="dark"] .csmcpforj-advisory .csmcpforj-advisory-body a {
	color: #6ea8fe !important;
}

/*
 * Collapsible per-add-on card. Wraps the whole card body in a native
 * <details>/<summary> so it starts collapsed and expands on click. As the
 * catalog grows (2026-07 shipped ~7 entries; more coming) an all-expanded
 * grid becomes hard to scan — Tim 2026-07-21 asked for name + tier badge
 * as the collapsed summary, everything else (installed state, description,
 * advisory, buttons) inside the expanded body.
 *
 * Uses native <details> instead of Bootstrap's collapse component:
 *  - no JS needed to toggle
 *  - accessible by default (keyboard, screen readers)
 *  - state persists on browser refresh via the open= attribute if we ever
 *    want to add that later (currently: always collapsed on load)
 */
.csmcpforj-card-details {
	display: block;
}
.csmcpforj-card-details > summary {
	cursor: pointer;
	list-style: none;
	padding: .75rem 1rem;
	display: flex;
	align-items: center;
	gap: .5rem;
	flex-wrap: wrap; /* badges wrap to a 2nd row on narrow cards instead of overflowing */
	user-select: none;
	transition: background-color .1s ease;
}
.csmcpforj-card-details > summary:hover {
	background-color: var(--bs-tertiary-bg);
}
.csmcpforj-card-details > summary::-webkit-details-marker { display: none; }
.csmcpforj-card-details > summary::marker { content: ''; }
.csmcpforj-card-details[open] > summary {
	border-bottom: 1px solid var(--bs-border-color);
}
.csmcpforj-card-chevron {
	display: inline-block;
	transition: transform .15s ease;
	color: var(--bs-secondary-color);
	font-size: .8em;
	flex-shrink: 0;
}
.csmcpforj-card-details[open] > summary .csmcpforj-card-chevron {
	transform: rotate(90deg);
}
.csmcpforj-card-title {
	font-weight: 600;
	font-size: 1.05rem;
	flex-grow: 1;
	min-width: 0; /* lets ellipsis kick in when badges eat the available width */
	color: var(--bs-body-color);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
</style>
<div class="container-fluid">
	<div class="row">
		<div class="col-12">

			<div class="card mb-3">
				<div class="card-body">
					<div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
						<div>
							<h3 class="card-title"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_INTRO_HEADING'); ?></h3>
							<p class="card-text mb-2">
								<?php echo Text::_('COM_CSMCPFORJ_CATALOG_INTRO_BODY'); ?>
							</p>
						</div>
						<div>
							<a href="<?php echo $refreshUrl; ?>" class="btn btn-primary">
								<span class="icon-loop" aria-hidden="true"></span>
								<?php echo Text::_('COM_CSMCPFORJ_CATALOG_REFRESH_BUTTON'); ?>
							</a>
						</div>
					</div>
					<p class="card-text mb-0">
						<small class="text-body-secondary">
							<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_ENDPOINT_LINE', '<code>' . $endpoint . '</code>'); ?>
							<a href="<?php echo $optionsUrl; ?>" class="ms-2"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_CHANGE_ENDPOINT'); ?></a>
							<span class="ms-2 badge bg-secondary"><?php echo htmlspecialchars($sourceLabel, ENT_QUOTES, 'UTF-8'); ?></span>
							<?php if ($fetchedLine) : ?>
								<span class="ms-2"><?php echo $fetchedLine; ?></span>
							<?php endif; ?>
						</small>
					</p>
				</div>
			</div>

			<?php if ($this->catalogError) : ?>
				<div class="alert alert-warning">
					<strong><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FETCH_WARNING'); ?></strong>
					<?php echo htmlspecialchars($this->catalogError, ENT_QUOTES, 'UTF-8'); ?>
				</div>
			<?php endif; ?>

			<?php if (empty($this->addons)) : ?>
				<div class="alert alert-info">
					<h4 class="alert-heading"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_EMPTY_HEADING'); ?></h4>
					<p class="mb-0"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_EMPTY_BODY'); ?></p>
				</div>
			<?php else : ?>
				<div class="js-stools clearfix mb-3">
					<div class="d-flex flex-wrap gap-2 align-items-center justify-content-end">
						<div class="js-stools-container-bar">
							<label for="catalog-search" class="visually-hidden">
								<?php echo Text::_('JSEARCH_FILTER'); ?>
							</label>
							<div class="btn-group">
								<input type="search"
									name="catalog_search"
									id="catalog-search"
									class="js-stools-search-string form-control"
									placeholder="<?php echo Text::_('JSEARCH_FILTER'); ?>"
									autocomplete="off">
								<button type="button" class="btn btn-primary" id="catalog-search-trigger"
									aria-label="<?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?>">
									<span class="icon-search" aria-hidden="true"></span>
								</button>
							</div>
						</div>
						<div class="js-stools-container-list d-flex gap-2">
							<button type="button" class="btn btn-primary js-stools-btn-filter" id="catalog-toggle-filters"
								aria-expanded="false">
								<?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_OPTIONS'); ?>
								<span class="icon-caret-down" aria-hidden="true"></span>
							</button>
							<button type="button" class="btn btn-secondary" id="catalog-clear-filters">
								<?php echo Text::_('JSEARCH_FILTER_CLEAR'); ?>
							</button>
						</div>
					</div>

					<div class="js-stools-container-filters d-none d-flex flex-wrap gap-2" id="catalog-filters-panel">
						<div class="js-stools-field-filter" style="flex: 0 1 auto; min-width: 180px;">
							<select class="form-select catalog-filter-select" id="filter-tier" aria-label="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_TIER_LABEL'); ?>">
								<option value=""><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_TIER_PLACEHOLDER'); ?></option>
								<option value="free"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_TIER_FREE'); ?></option>
								<option value="pro"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_TIER_PRO'); ?></option>
							</select>
						</div>

						<div class="js-stools-field-filter" style="flex: 0 1 auto; min-width: 180px;">
							<select class="form-select catalog-filter-select" id="filter-installed" aria-label="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_INSTALLED_LABEL'); ?>">
								<option value=""><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_INSTALLED_PLACEHOLDER'); ?></option>
								<option value="yes"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_INSTALLED_YES'); ?></option>
								<option value="no"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_INSTALLED_NO'); ?></option>
							</select>
						</div>

						<div class="js-stools-field-filter" style="flex: 0 1 auto; min-width: 180px;">
							<select class="form-select catalog-filter-select" id="filter-enabled" aria-label="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_ENABLED_LABEL'); ?>">
								<option value=""><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_ENABLED_PLACEHOLDER'); ?></option>
								<option value="yes"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_ENABLED_YES'); ?></option>
								<option value="no"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_ENABLED_NO'); ?></option>
							</select>
						</div>

						<div class="js-stools-field-filter" style="flex: 0 1 auto; min-width: 180px;">
							<select class="form-select catalog-filter-select" id="filter-update" aria-label="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_UPDATE_LABEL'); ?>">
								<option value=""><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_UPDATE_PLACEHOLDER'); ?></option>
								<option value="yes"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_UPDATE_YES'); ?></option>
								<option value="no"><?php echo Text::_('COM_CSMCPFORJ_CATALOG_FILTER_UPDATE_NO'); ?></option>
							</select>
						</div>
					</div>
				</div>

				<div class="row row-cols-1 row-cols-md-2 g-3" id="catalog-cards">
					<?php foreach ($this->addons as $addon) : ?>
						<?php
						$name             = htmlspecialchars((string) ($addon['name'] ?? ''), ENT_QUOTES, 'UTF-8');
						$desc             = htmlspecialchars((string) ($addon['short_description'] ?? ''), ENT_QUOTES, 'UTF-8');
						$version          = htmlspecialchars((string) ($addon['version'] ?? ''), ENT_QUOTES, 'UTF-8');
						$tier             = !empty($addon['requires_pro_membership']) ? 'pro' : 'free';
						$tierLabel        = $tier === 'pro' ? Text::_('COM_CSMCPFORJ_CATALOG_TIER_PRO') : Text::_('COM_CSMCPFORJ_CATALOG_TIER_FREE');
						$tierClass        = $tier === 'pro' ? 'bg-warning text-dark' : 'bg-success';
						$isInstalled      = !empty($addon['installed']);
						$isEnabled        = !empty($addon['enabled']);
						$extensionId      = (int) ($addon['extension_id'] ?? 0);
						$installedVersion = htmlspecialchars((string) ($addon['installed_version'] ?? ''), ENT_QUOTES, 'UTF-8');
						$addonKey         = (string) ($addon['key'] ?? '');
						$downloadUrl      = (string) ($addon['download_url'] ?? '');
						$isSuperseded     = !empty($addon['superseded']);
						$supersededByName = htmlspecialchars((string) ($addon['superseded_by_name'] ?? ''), ENT_QUOTES, 'UTF-8');

						// Build the install URL once if we have a key + URL to send to.
						$installUrl = '';
						if ($this->canManageAddons && $addonKey !== '' && $downloadUrl !== '') {
							$installUrl = Route::_(
								'index.php?option=com_csmcpforj&task=catalog.installAddon'
								. '&addon_key=' . rawurlencode($addonKey)
								. '&' . Session::getFormToken() . '=1'
							);
						}

						// Catalog-vs-installed version compare detects available updates.
						$rawInstalledVersion = (string) ($addon['installed_version'] ?? '');
						$rawCatalogVersion   = (string) ($addon['version'] ?? '');
						$updateAvailable     = $isInstalled
							&& $rawInstalledVersion !== ''
							&& $rawCatalogVersion !== ''
							&& version_compare($rawCatalogVersion, $rawInstalledVersion, '>');

						// $canUpdate — hoisted from the card-body install/update block
						// so the collapsed summary row can render an "Update" badge
						// (Tim 2026-08-15). Same condition as the "Update to vX" button
						// deeper in the body: update present, not superseded, install URL
						// resolvable, and either free or the user's Pro membership is active.
						$canUpdate = $updateAvailable && !$isSuperseded && $installUrl !== ''
							&& (empty($addon['requires_pro_membership']) || !empty($addon['has_pro_membership']));

						if ($isInstalled) {
							$toggleTask     = $isEnabled ? '0' : '1';
							$toggleLabelKey = $isEnabled ? 'COM_CSMCPFORJ_CATALOG_DISABLE_BUTTON' : 'COM_CSMCPFORJ_CATALOG_ENABLE_BUTTON';
							// Solid buttons only: btn-outline-* fades into Atum's dark card background.
							$toggleBtnClass = $isEnabled ? 'btn-secondary' : 'btn-success';
							$toggleUrl      = Route::_(
								'index.php?option=com_csmcpforj&task=catalog.toggleAddon'
								. '&extension_id=' . $extensionId
								. '&enabled=' . $toggleTask
								. '&' . Session::getFormToken() . '=1'
							);
						}
						?>
						<?php
						// Build the uninstall URL when an addon is installed.
						$uninstallUrl = '';
						if ($isInstalled && $extensionId > 0) {
							$uninstallUrl = Route::_(
								'index.php?option=com_csmcpforj&task=catalog.uninstallAddon'
								. '&extension_id=' . $extensionId
								. '&' . Session::getFormToken() . '=1'
							);
						}
						?>
						<div class="col catalog-card"
							data-name="<?php echo htmlspecialchars(strtolower((string) ($addon['name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
							data-tier="<?php echo $tier; ?>"
							data-installed="<?php echo $isInstalled ? 'yes' : 'no'; ?>"
							data-enabled="<?php echo $isInstalled && $isEnabled ? 'yes' : 'no'; ?>"
							data-update="<?php echo $updateAvailable ? 'yes' : 'no'; ?>">
							<div class="card h-100">
								<?php
								// Native <details> so each card starts collapsed and expands on click.
								// Collapsed view shows only name + tier badge (Tim 2026-07-21 —
								// keep summary lean so the grid scans easily as the catalog grows).
								// Everything else (badges, description, advisory, buttons) lives in
								// the expanded card-body below.
								?>
								<details class="csmcpforj-card-details">
									<summary>
										<span class="csmcpforj-card-chevron" aria-hidden="true">&#9656;</span>
										<span class="csmcpforj-card-title"><?php echo $name; ?></span>
										<?php
										// ALL badges live in the summary so they're visible collapsed
										// (Tim 2026-08-05: "all the little tags to appear in the row before
										// they're when it's uncollapsed"). Previously only tier badge showed
										// collapsed — NEW / EXPERIMENTAL / installed-state / superseded lived
										// inside card-body and only appeared on expand. flex-shrink-0 on each
										// so the title truncates before badges do; flex-wrap on the container
										// so multi-badge stacks wrap to a second line rather than overflow.
										?>
										<span class="badge <?php echo $tierClass; ?> ms-2 flex-shrink-0"><?php echo htmlspecialchars($tierLabel, ENT_QUOTES, 'UTF-8'); ?></span>
										<?php if (!empty($addon['is_new'])) : ?>
											<span class="badge bg-success-subtle text-success-emphasis border border-success flex-shrink-0" title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_BADGE_NEW_HINT'); ?>">
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_BADGE_NEW'); ?>
											</span>
										<?php endif; ?>
										<?php if (!empty($addon['is_experimental'])) : ?>
											<span class="badge bg-warning text-dark flex-shrink-0" title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_BADGE_EXPERIMENTAL_HINT'); ?>">
												<span class="icon-flag" aria-hidden="true"></span>
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_BADGE_EXPERIMENTAL'); ?>
											</span>
										<?php endif; ?>
										<?php
										// Installed-state badge — always present, exactly one of four states.
										// Colour grammar (Tim 2026-08-05):
										//   installed+enabled  → bright green (bg-success)     "you have it, it's on"
										//   installed+disabled → muted green (subtle+emphasis) "you have it, but paused" —
										//                        same colour family as active so the eye reads it as
										//                        "still installed" but dimmed so it doesn't compete with
										//                        the active state
										//   superseded         → info blue                     "there's a better one, look at X"
										//   not installed      → neutral grey (bg-secondary)   "you don't have this yet"
										// Prior versions rendered no badge for not-installed; making the state explicit
										// makes the grid scannable — every card advertises its state without the reader
										// having to note absence of a badge.
										?>
										<?php if ($isInstalled && $isEnabled) : ?>
											<span class="badge bg-success flex-shrink-0" title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_INSTALLED_ACTIVE_HINT'); ?>">
												<span class="icon-checkmark" aria-hidden="true"></span>
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_INSTALLED_ACTIVE'); ?>
											</span>
										<?php elseif ($isInstalled) : ?>
											<span class="badge bg-success-subtle text-success-emphasis border border-success flex-shrink-0" title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_INSTALLED_DISABLED_HINT'); ?>">
												<span class="icon-pause" aria-hidden="true"></span>
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_INSTALLED_DISABLED'); ?>
											</span>
										<?php elseif ($isSuperseded) : ?>
											<span class="badge text-bg-info flex-shrink-0" title="<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_SUPERSEDED_HINT', $supersededByName); ?>">
												<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_SUPERSEDED_BY', $supersededByName); ?>
											</span>
										<?php else : ?>
											<span class="badge bg-secondary flex-shrink-0" title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_NOT_INSTALLED_HINT'); ?>">
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_STATE_NOT_INSTALLED'); ?>
											</span>
										<?php endif; ?>
										<?php
										// Update-available badge — appears in the collapsed summary row
										// alongside the installed-state badge (Tim 2026-08-15: he wants
										// to see at a glance which installed add-ons have a new version,
										// AND to be able to trigger the install from that badge without
										// first expanding the card). onclick stopPropagation prevents the
										// enclosing <summary>'s click-to-toggle from also firing when the
										// user clicks the badge, so the click goes straight to the install
										// action rather than toggling the details open.
										?>
										<?php if ($canUpdate) : ?>
											<a href="<?php echo $installUrl; ?>"
												class="badge bg-warning text-dark flex-shrink-0 text-decoration-none"
												onclick="event.stopPropagation();"
												title="<?php echo $this->escape(Text::sprintf('COM_CSMCPFORJ_CATALOG_UPDATE_BADGE_HINT', 'v' . $version)); ?>">
												<span class="icon-upload" aria-hidden="true"></span>
												<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_UPDATE_BADGE', 'v' . $version); ?>
											</a>
										<?php endif; ?>
									</summary>
								<div class="card-body pt-2">
									<?php if ($version) : ?>
										<p class="text-body-secondary mb-1"><small>
											<?php echo Text::_('COM_CSMCPFORJ_CATALOG_CATALOG_VERSION'); ?> v<?php echo $version; ?>
											<?php if ($isInstalled && $installedVersion && $installedVersion !== $version) : ?>
												<span class="ms-2 text-warning">
													(<?php echo Text::_('COM_CSMCPFORJ_CATALOG_INSTALLED_VERSION'); ?> v<?php echo $installedVersion; ?>)
												</span>
											<?php endif; ?>
										</small></p>
									<?php endif; ?>
									<p class="card-text"><?php echo $desc; ?></p>

									<?php
									// Advisory disclosure. Renders when catalog_metadata.advisory
									// is populated for this add-on. Uses native <details> so it's
									// collapsed by default (no visual weight on cards that don't
									// need it) but the summary bar is always visible so prospective
									// users see the "read before install" cue. Bootstrap alert-*
									// classes drive the colour by severity. The message may carry
									// simple formatting and https links (CatalogHtml::advisory);
									// any other markup from the remote feed shows as text.
									$advisory = $addon['advisory'] ?? null;
									if (is_array($advisory) && (string) ($advisory['message'] ?? '') !== '') :
										$sev = (string) ($advisory['severity'] ?? 'info');
										if (!in_array($sev, ['info', 'warning', 'danger'], true)) { $sev = 'info'; }
										// Border accent stays bright per-severity (small enough to read
										// on both light and dark card bg). Summary text + icon now use
										// Bootstrap 5.3's `--bs-*-emphasis` tokens which auto-flip under
										// [data-bs-theme="dark"] — so on Atum light the summary is a
										// dark yellow-brown (readable on white) and on Atum dark it's a
										// soft warm yellow (readable on charcoal). Prior version (v2.3.3)
										// hardcoded #ffc107 for text and clashed against dark card bg
										// combined with the default-blue link inside the message body
										// — Tim 2026-07-21.
										$sevAccent = $sev === 'danger'  ? '#dc3545'
												   : ($sev === 'warning' ? '#ffc107'
												   : '#0dcaf0');
										$sevEmphasisVar = $sev === 'danger'  ? '--bs-danger-emphasis'
														: ($sev === 'warning' ? '--bs-warning-emphasis'
														: '--bs-info-emphasis');
										$sevIcon  = $sev === 'danger'  ? 'icon-warning-circle'
												  : ($sev === 'warning' ? 'icon-warning'
												  : 'icon-info-circle');
										$advTitle = trim((string) ($advisory['title'] ?? '')) !== ''
											? htmlspecialchars((string) $advisory['title'], ENT_QUOTES, 'UTF-8')
											: Text::_('COM_CSMCPFORJ_CATALOG_ADVISORY_DEFAULT_TITLE');
									?>
										<details class="csmcpforj-advisory csmcpforj-advisory-<?php echo $sev; ?> border rounded py-2 px-3 mb-2 small" style="border-left: 4px solid <?php echo $sevAccent; ?> !important;">
											<summary class="fw-bold" style="cursor: pointer; color: var(<?php echo $sevEmphasisVar; ?>);">
												<span class="<?php echo $sevIcon; ?>" aria-hidden="true" style="color: var(<?php echo $sevEmphasisVar; ?>);"></span>
												<span style="color: var(<?php echo $sevEmphasisVar; ?>);"><?php echo $advTitle; ?></span>
											</summary>
											<div class="csmcpforj-advisory-body mt-2"><?php echo \Cybersalt\Component\Csmcpforj\Administrator\Helper\CatalogHtml::advisory((string) $advisory['message']); ?></div>
										</details>
									<?php endif; ?>

									<?php
									// Vendor-independence disclosure. Surface a small one-liner
									// for every add-on whose target_extension declares a vendor
									// that isn't Cybersalt — makes it explicit that we built the
									// MCP tools without any involvement from the target
									// extension's owner. Link points at a single web page on
									// cybersalt.com that explains the development policy in
									// more detail; URL is supplied by the catalog feed (top-level
									// `independence_notice_url`) with a sensible default in the
									// view layer.
									$vendorName = (string) (($addon['target_extension']['vendor_name'] ?? '') ?: '');
									if ($vendorName !== '' && strcasecmp($vendorName, 'Cybersalt') !== 0) :
										$vendorEscaped = htmlspecialchars($vendorName, ENT_QUOTES, 'UTF-8');
										$noticeUrl     = htmlspecialchars($this->independenceNoticeUrl, ENT_QUOTES, 'UTF-8');
										// The developer's site, one click away for every third-party add-on, free or Pro (Tim, 2026-12-15). https only.
										$vendorUrl     = (string) ($addon['target_extension']['vendor_url'] ?? '');
										$vendorUrl     = str_starts_with($vendorUrl, 'https://') ? htmlspecialchars($vendorUrl, ENT_QUOTES, 'UTF-8') : '';
									?>
										<p class="card-text mb-2">
											<small class="text-body-secondary">
												<span class="icon-info-circle" aria-hidden="true"></span>
												<?php // A vendor we build with in partnership (catalog_metadata target_extension.partner) gets that wording instead. ?>
												<?php echo Text::sprintf(($addon['target_extension']['partner'] ?? false) === true ? 'COM_CSMCPFORJ_CATALOG_PARTNER_NOTE' : 'COM_CSMCPFORJ_CATALOG_INDEPENDENCE_NOTE', $vendorEscaped); ?>
												<?php if ($vendorUrl !== '') : ?>
													<a href="<?php echo $vendorUrl; ?>" target="_blank" rel="noopener noreferrer" class="ms-1"><?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_VENDOR_SITE', $vendorEscaped); ?><span class="visually-hidden"> <?php echo Text::_('COM_CSMCPFORJ_CATALOG_VENDOR_SITE_NEW_TAB'); ?></span></a>
												<?php endif; ?>
												<?php if ($this->independenceNoticeUrl !== '') : ?>
													<a href="<?php echo $noticeUrl; ?>" target="_blank" rel="noopener" class="ms-1">
														<?php echo Text::_('COM_CSMCPFORJ_CATALOG_INDEPENDENCE_LEARN_MORE'); ?>
													</a>
												<?php endif; ?>
											</small>
										</p>
									<?php endif; ?>

									<?php
									// Vendor-dependency notice (Phase 1): every Pro add-on wraps a
									// third-party extension the buyer must own separately. Surface it
									// on the card so nobody installs a Pro add-on expecting the
									// vendor's product to come with it.
									if (!empty($addon['requires_pro_membership'])) :
										$depExt    = htmlspecialchars((string) ($addon['target_extension']['display_name'] ?? ''), ENT_QUOTES, 'UTF-8');
										$depVendor = htmlspecialchars((string) ($addon['target_extension']['vendor_name'] ?? ''), ENT_QUOTES, 'UTF-8');
										// The developer's site link is in the independence note above.
										if ($depExt !== '' && $depVendor !== '') :
									?>
										<p class="card-text mb-2">
											<small class="text-warning-emphasis">
												<span class="icon-warning-2" aria-hidden="true"></span>
												<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_VENDOR_DEPENDENCY', $depExt, $depVendor); ?>
											</small>
										</p>
									<?php endif; endif; ?>

									<div class="d-flex gap-1 flex-wrap">
										<?php if ($isInstalled && $this->canManageAddons) : ?>
											<a href="<?php echo $toggleUrl; ?>" class="btn btn-sm <?php echo $toggleBtnClass; ?>">
												<span class="icon-<?php echo $isEnabled ? 'remove' : 'checkmark'; ?>" aria-hidden="true"></span>
												<?php echo Text::_($toggleLabelKey); ?>
											</a>
											<?php if ($uninstallUrl !== '') : ?>
												<a href="<?php echo $uninstallUrl; ?>"
													class="btn btn-sm btn-danger"<?php echo $lockAttr('COM_CSMCPFORJ_CATALOG_LOCK_UNINSTALL', $addon); ?>
													onclick="return confirm('<?php echo Text::_('COM_CSMCPFORJ_CATALOG_UNINSTALL_CONFIRM_JS', true); ?>');">
													<span class="icon-trash" aria-hidden="true"></span>
													<?php echo Text::_('COM_CSMCPFORJ_CATALOG_UNINSTALL_BUTTON'); ?>
												</a>
											<?php endif; ?>
										<?php endif; ?>
										<?php
										// Supersede gate: if a larger version of this thing is already
										// installed (e.g. Akeeba Backup Pro present → Core wrapper
										// superseded), refuse all install/update CTAs. The user already
										// has the bigger version covered by a different MCP wrapper or
										// doesn't need a wrapper at all; pushing them to install the
										// smaller free wrapper would create confusing duplicate tool
										// surfaces. Toggle/uninstall on an ALREADY-installed superseded
										// row stays available so they can clean up if they want.
										$canInstall = !$isInstalled && !$isSuperseded && $installUrl !== ''
											&& (empty($addon['requires_pro_membership']) || !empty($addon['has_pro_membership']));
										$proLocked  = !$isInstalled && !$isSuperseded && !empty($addon['requires_pro_membership'])
											&& empty($addon['has_pro_membership']);
										$canUpdate  = $updateAvailable && !$isSuperseded && $installUrl !== ''
											&& (empty($addon['requires_pro_membership']) || !empty($addon['has_pro_membership']));
										?>
										<?php if ($canInstall) : ?>
											<?php $isPro = !empty($addon['requires_pro_membership']); ?>
											<a href="<?php echo $installUrl; ?>"<?php echo $lockAttr('COM_CSMCPFORJ_CATALOG_LOCK_INSTALL', $addon); ?>
												class="btn btn-sm <?php echo $isPro ? 'btn-success' : 'btn-primary'; ?>"
												<?php if ($isPro) : ?>title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_PRO_ACTIVE_HINT'); ?>"<?php endif; ?>>
												<span class="icon-<?php echo $isPro ? 'checkmark' : 'download'; ?>" aria-hidden="true"></span>
												<?php if ($isPro) : ?>
													<?php echo Text::_('COM_CSMCPFORJ_CATALOG_INSTALL_PRO_ACTIVE'); ?>
												<?php else : ?>
													<?php echo Text::_('COM_CSMCPFORJ_CATALOG_INSTALL'); ?>
												<?php endif; ?>
											</a>
										<?php elseif ($proLocked) : ?>
											<?php
											// Not entitled to this Pro add-on (not part of the linked
											// account's plan, or no account linked yet). Per-add-on
											// entitlement (#25) makes this an actionable "Get it" link to
											// the membership store rather than a dead locked pill.
											// Solid bright-yellow #ffd60a (one notch above Bootstrap's
											// --bs-warning) stays readable in both Atum light + dark.
											?>
											<a href="https://www.cybersalt.com/membership-plans"
												target="_blank" rel="noopener"
												class="btn btn-sm fw-bold"
												style="background-color: #ffd60a; color: #1f1f1f; border-color: #d4b106;"
												title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_PRO_MANUAL_HINT'); ?>">
												<span class="icon-cart" aria-hidden="true"></span>
												<?php echo Text::_('COM_CSMCPFORJ_CATALOG_PRO_MANUAL_INSTALL'); ?>
											</a>
										<?php elseif ($canUpdate) : ?>
											<?php $isPro = !empty($addon['requires_pro_membership']); ?>
											<a href="<?php echo $installUrl; ?>"<?php echo $lockAttr('COM_CSMCPFORJ_CATALOG_LOCK_UPDATE', $addon); ?>
												class="btn btn-sm <?php echo $isPro ? 'btn-success' : 'btn-warning'; ?>"
												<?php if ($isPro) : ?>title="<?php echo Text::_('COM_CSMCPFORJ_CATALOG_PRO_ACTIVE_HINT'); ?>"<?php endif; ?>>
												<span class="icon-<?php echo $isPro ? 'checkmark' : 'upload'; ?>" aria-hidden="true"></span>
												<?php if ($isPro) : ?>
													<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_UPDATE_PRO_ACTIVE', 'v' . $version); ?>
												<?php else : ?>
													<?php echo Text::sprintf('COM_CSMCPFORJ_CATALOG_UPDATE_TO', 'v' . $version); ?>
												<?php endif; ?>
											</a>
										<?php endif; ?>
									</div>
								</div>
								</details>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<script>
				(function () {
					// Client-side filter mirroring Joomla's standard searchtools (.js-stools)
					// shell — search box + magnifying-glass + X clear button, with a
					// collapsible "Filter Options" panel of dropdowns below.
					//
					// Pure DOM toggle on .d-none. No form submission, no reload.
					// Reads data-* attributes each card carries and matches against
					// the dropdowns + search input.

					var searchEl      = document.getElementById('catalog-search');
					var searchTrigger = document.getElementById('catalog-search-trigger');
					var clearBtn      = document.getElementById('catalog-clear-filters');
					var toggleBtn     = document.getElementById('catalog-toggle-filters');
					var panelEl       = document.getElementById('catalog-filters-panel');
					var selects       = document.querySelectorAll('.catalog-filter-select');
					var cards         = document.querySelectorAll('.catalog-card');

					// Map of <select id> → card data-attribute it filters on.
					// Empty value ("") means the placeholder is selected → "don't
					// filter on this dimension." Matches Joomla's searchtools
					// convention where the first option of each filter is
					// "- Select Foo -" with value="".
					var SELECT_MAP = {
						'filter-tier':      'data-tier',
						'filter-installed': 'data-installed',
						'filter-enabled':   'data-enabled',
						'filter-update':    'data-update'
					};

					function apply() {
						var query = (searchEl.value || '').trim().toLowerCase();

						var filters = {};
						Object.keys(SELECT_MAP).forEach(function (id) {
							var el = document.getElementById(id);
							filters[id] = el ? el.value : '';
						});

						cards.forEach(function (card) {
							var name      = card.getAttribute('data-name') || '';
							var nameMatch = !query || name.indexOf(query) !== -1;

							var allMatch = nameMatch;
							if (allMatch) {
								for (var id in SELECT_MAP) {
									var wanted = filters[id];
									if (!wanted) continue;
									var actual = card.getAttribute(SELECT_MAP[id]) || '';
									if (actual !== wanted) {
										allMatch = false;
										break;
									}
								}
							}

							if (allMatch) {
								card.classList.remove('d-none');
							} else {
								card.classList.add('d-none');
							}
						});
					}

					function toggleFilterPanel(forceOpen) {
						if (!panelEl || !toggleBtn) return;
						// Use Bootstrap's d-none/d-flex class swap rather than inline
						// style.display, because Bootstrap's display utilities use
						// !important and would override an inline display:none.
						var isOpen   = !panelEl.classList.contains('d-none');
						var willOpen = (typeof forceOpen === 'boolean') ? forceOpen : !isOpen;
						if (willOpen) {
							panelEl.classList.remove('d-none');
						} else {
							panelEl.classList.add('d-none');
						}
						toggleBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
					}

					searchEl.addEventListener('input', apply);
					searchEl.addEventListener('keydown', function (e) {
						if (e.key === 'Enter') { e.preventDefault(); apply(); }
					});

					if (searchTrigger) {
						searchTrigger.addEventListener('click', apply);
					}

					if (clearBtn) {
						clearBtn.addEventListener('click', function () {
							searchEl.value = '';
							selects.forEach(function (el) { el.value = ''; });
							apply();
						});
					}

					if (toggleBtn) {
						toggleBtn.addEventListener('click', function () { toggleFilterPanel(); });
					}

					selects.forEach(function (el) { el.addEventListener('change', apply); });

					apply();
				})();
				</script>

				<?php // Lock-out modal while an add-on installs, updates or uninstalls (standards): the request can take a minute. ?>
				<div class="modal fade" id="csmcpforj-catalog-lock" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="csmcpforj-catalog-lock-title" aria-hidden="true">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content">
							<div class="modal-header">
								<h3 class="modal-title fs-5" id="csmcpforj-catalog-lock-title"></h3>
							</div>
							<div class="modal-body p-3"><?php // Atum gives modal bodies no padding. ?>
								<p class="mb-0">
									<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
									<?php echo Text::_('COM_CSMCPFORJ_CATALOG_LOCK_BODY'); ?>
								</p>
							</div>
						</div>
					</div>
				</div>
				<script>
				(function () {
					// Static backdrop, no Esc: the page stays locked until the install
					// request answers with the next page. Delegated, so it runs after the
					// Uninstall link's own confirm(); a cancelled confirm stays cancelled.
					// Looked up on click: Joomla loads Bootstrap's modal script deferred,
					// after this inline script has run.
					var modalEl = document.getElementById('csmcpforj-catalog-lock');
					var modal   = function () {
						return modalEl && window.bootstrap && window.bootstrap.Modal ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;
					};

					document.addEventListener('click', function (e) {
						var link = e.target.closest ? e.target.closest('a[data-csmcpforj-lock]') : null;
						if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || !modal()) { return; }
						document.getElementById('csmcpforj-catalog-lock-title').textContent = link.getAttribute('data-csmcpforj-lock');
						modal().show();
					});

					// Back button from the result page: don't come back to a locked screen.
					window.addEventListener('pageshow', function (e) { if (e.persisted && modal()) { modal().hide(); } });
				})();
				</script>
			<?php endif; ?>

		</div>
	</div>
</div>
