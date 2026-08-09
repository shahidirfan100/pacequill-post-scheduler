(function () {
	'use strict';

	/**
	 * Add presentation hooks to the existing settings table.
	 *
	 * This deliberately does not rename, move, disable, or otherwise alter any
	 * form controls. The PHP form remains the source of truth for all actions.
	 */
	function enhanceSettingsPage() {
		var root = document.querySelector('.aps');
		var table = root ? root.querySelector('fieldset.options table') : null;

		if (!root || !table) {
			return;
		}

		root.classList.add('aps-enhanced');

		var groups = [
			{ start: 'aps_next', end: 'aps_start_delay' },
			{ start: 'aps_post_types', end: 'aps_keyword_search' },
			{ start: 'aps_hours_mon', end: 'aps_excludes' },
			{ start: 'aps_drafts', end: 'aps_recycle_onthisday' },
			{ start: 'aps_batch', end: 'aps_debug' }
		];
		var rows = Array.prototype.slice.call(table.querySelectorAll('tr'));
		var rowIndexes = {};

		rows.forEach(function (row, index) {
			var field = row.querySelector('[name]');

			if (!field) {
				return;
			}

			var name = field.getAttribute('name').replace(/\[\]$/, '');
			rowIndexes[name] = index;
			row.classList.add('aps-setting-row');
			row.setAttribute('data-aps-setting', name);
		});

		groups.forEach(function (group) {
			var start = rowIndexes[group.start];
			var end = rowIndexes[group.end];

			if (typeof start !== 'number' || typeof end !== 'number') {
				return;
			}

			rows.forEach(function (row, index) {
				if (index >= start && index <= end) {
					row.classList.add('aps-settings-group');
				}
			});

			rows[start].classList.add('aps-section-start');
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', enhanceSettingsPage);
	} else {
		enhanceSettingsPage();
	}
}());
