/**
 * Private press desk interactions: copying sign-in-required article links and
 * recording a review decision without leaving the article page.
 */
(function () {
	'use strict';

	function copyLink(button) {
		var link = button.getAttribute('data-share');
		var fallback = function () {
			window.prompt('Copy private review link (sign-in required)', link);
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(link).then(function () {
				button.textContent = 'Private link copied';
			}).catch(fallback);
		} else {
			fallback();
		}
	}

	function submitReview(form, event) {
		if (!window.fetch) {
			return;
		}
		var button = event.submitter;
		if (!button) {
			return;
		}
		event.preventDefault();
		var data = new FormData(form);
		data.append('hm_review_action', button.value);
		button.disabled = true;
		var message = document.querySelector('.hmcp-form-result');
		var say = function (text) {
			if (message) {
				message.textContent = text;
			}
		};
		say('Recording the decision…');
		fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', redirect: 'follow' })
			.then(function (response) {
				if (!response.ok || response.url.indexOf('/wp-login.php') !== -1) {
					throw new Error('Review not recorded (' + response.status + '). Check authentication, version and access.');
				}
				say('Recorded. Reloading the current article…');
				window.location.reload();
			})
			.catch(function (error) {
				say(error.message + ' You may also submit through the complete review page.');
				button.disabled = false;
			});
	}

	function init() {
		document.querySelectorAll('.hmcp-copy-link').forEach(function (button) {
			button.addEventListener('click', function () {
				copyLink(button);
			});
		});
		document.querySelectorAll('.hmcp-article-review-form').forEach(function (form) {
			form.addEventListener('submit', function (event) {
				submitReview(form, event);
			});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
})();
