(function () {
	'use strict';

	/** Group the existing rows and associate their visible headings with controls. */
	function enhanceSettingsPage() {
		var root = document.querySelector('.pacequill');
		var table = root ? root.querySelector('fieldset.options table') : null;

		if (!root || !table) {
			return;
		}

		root.classList.add('pacequill-enhanced');

		var groups = [
			{ start: 'pacequill_next', end: 'pacequill_start_delay' },
			{ start: 'pacequill_post_types', end: 'pacequill_keyword_search' },
			{ start: 'pacequill_hours_mon', end: 'pacequill_excludes' },
			{ start: 'pacequill_drafts', end: 'pacequill_recycle_onthisday' },
			{ start: 'pacequill_batch', end: 'pacequill_debug' }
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
			row.classList.add('pacequill-setting-row');
			row.setAttribute('data-pacequill-setting', name);
			var heading = row.querySelector('strong');
			if (heading) {
				heading.id = 'pacequill-label-' + index;
				Array.prototype.forEach.call(row.querySelectorAll('input, select, textarea'), function (control) {
					if (control.name.indexOf('pacequill_hours_') === 0 && control.previousElementSibling) {
						control.setAttribute('aria-label', heading.textContent.trim() + ' ' + control.previousElementSibling.textContent.trim());
					} else if (control.type === 'radio' || (control.type === 'checkbox' && row.querySelectorAll('input[type="checkbox"]').length > 1)) {
						var unit = control.nextSibling ? control.nextSibling.textContent.trim() : control.value;
						control.setAttribute('aria-label', heading.textContent.trim() + ' ' + unit);
					} else {
						control.setAttribute('aria-labelledby', heading.id);
					}
				});
			}
		});

		groups.forEach(function (group) {
			var start = rowIndexes[group.start];
			var end = rowIndexes[group.end];

			if (typeof start !== 'number' || typeof end !== 'number') {
				return;
			}

			rows.forEach(function (row, index) {
				if (index >= start && index <= end) {
					row.classList.add('pacequill-settings-group');
				}
			});

			rows[start].classList.add('pacequill-section-start');
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', enhanceSettingsPage);
	} else {
		enhanceSettingsPage();
	}
}());
