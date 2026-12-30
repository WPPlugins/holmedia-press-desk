/** Shows the headline and summary fields only when the editor opts into changing them. */
(function () {
	'use strict';
	function init() {
		var toggle = document.getElementById('hpmp-edit-identity');
		var fields = document.getElementById('hpmp-identity-fields');
		if (!toggle || !fields) {
			return;
		}
		toggle.addEventListener('change', function () {
			fields.hidden = !toggle.checked;
		});
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
})();
