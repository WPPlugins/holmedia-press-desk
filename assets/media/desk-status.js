/**
 * Labels pending releases on the Press Center dashboard with their real approval
 * state (window.hmpdDeskStates, keyed by release ID) and the next useful action.
 */
(function () {
	'use strict';
	var states = window.hmpdDeskStates || {};

	function show() {
		document.querySelectorAll('.hmcp-dash-row').forEach(function (row) {
			var article = row.querySelector('a[href*="/my-newsroom/article/"]');
			if (!article) {
				return;
			}
			var match = article.href.match(/\/my-newsroom\/article\/(\d+)/);
			var data = match ? states[match[1]] : null;
			if (!data) {
				return;
			}
			var badge = row.querySelector('.hmcp-status');
			if (badge) {
				badge.textContent = data.label;
				badge.classList.remove('hmcp-status-pending');
				badge.classList.add(data.class === 'approved' ? 'hmcp-status-approved' : 'hmcp-status-needs-verification');
			}
			if (row.querySelector('.hpmp-desk-next')) {
				return;
			}
			var next = document.createElement('a');
			next.className = 'hpmp-desk-next';
			next.textContent = data.action;
			next.href = data.url;
			(row.querySelector('.hmcp-dash-actions') || row).appendChild(next);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', show, { once: true });
	} else {
		show();
	}
})();
