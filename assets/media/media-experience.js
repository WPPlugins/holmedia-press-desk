/* Progressive enhancement. All fields remain ordinary HTML form controls. */
(function () {
	'use strict';
	const d = document;
	// A failed private image should display a compact fallback, never its caption as broken-image text.
	for (const img of d.querySelectorAll('img[data-hpmp-image]')) {
		// Some hosts block wp-admin file responses for front-end reviewers. Retry once
		// using the existing protected Press Room route; never switch to a different photo.
		const fail = () => {
			const legacy = img.dataset.hpmpLegacySrc;
			if (legacy && !img.dataset.hpmpTriedLegacy && legacy !== img.src) {
				img.dataset.hpmpTriedLegacy = '1';
				img.src = legacy;
				return;
			}
			img.hidden = true;
			const fallback = img.parentElement?.querySelector('.hpmp-image-fallback');
			if (fallback) fallback.hidden = false;
		};
		img.addEventListener('error', fail);
		if (img.complete && img.naturalWidth === 0) fail();
	}

	// Each existing image has a dedicated replacement picker. It previews the chosen
	// bytes instantly and uses the SAME media save form, so metadata remains editable.
	for (const input of d.querySelectorAll('input[data-hpmp-reupload]')) {
		const card = input.closest('[data-asset-card]');
		const region = card?.querySelector('[data-hpmp-reupload-control]');
		const preview = card?.querySelector('.hpmp-edit-preview');
		const status = region?.querySelector('.hpmp-reupload-status');
		const cancel = region?.querySelector('[data-hpmp-reupload-cancel]');
		if (!region || !preview) continue;
		let objectUrl = '';
		let thumbnail = null;
		const reset = () => {
			if (objectUrl) URL.revokeObjectURL(objectUrl);
			objectUrl = '';
			thumbnail?.remove();
			thumbnail = null;
			input.value = '';
			region.classList.remove('has-replacement');
			if (status) status.textContent = 'Re-upload the original to repair it, or choose a different photo.';
			if (cancel) cancel.hidden = true;
			const original = preview.querySelector('img[data-hpmp-image]');
			if (original) original.hidden = false;
			const fallback = preview.querySelector('.hpmp-image-fallback');
			if (fallback) fallback.hidden = !!original && original.complete && original.naturalWidth > 0;
		};
		input.addEventListener('change', () => {
			if (objectUrl) URL.revokeObjectURL(objectUrl);
			objectUrl = '';
			thumbnail?.remove();
			thumbnail = null;
			const f = input.files?.[0];
			if (!f) {
				reset();
				return;
			}
			if (!/^image\/(?:jpeg|png)$/.test(f.type) || f.size <= 0 || f.size > 20 * 1024 * 1024) {
				reset();
				if (status) status.textContent = 'Choose a JPG or PNG under 20 MB.';
				return;
			}
			objectUrl = URL.createObjectURL(f);
			thumbnail = d.createElement('img');
			thumbnail.className = 'hpmp-new-replacement-preview';
			thumbnail.alt = 'Replacement preview: ' + f.name;
			thumbnail.src = objectUrl;
			preview.append(thumbnail);
			const original = preview.querySelector('img[data-hpmp-image]');
			if (original) original.hidden = true;
			const fallback = preview.querySelector('.hpmp-image-fallback');
			if (fallback) fallback.hidden = true;
			region.classList.add('has-replacement');
			if (status)
				status.textContent = 'Selected: ' + f.name + '. Save media changes to apply this replacement.';
			if (cancel) cancel.hidden = false;
		});
		cancel?.addEventListener('click', reset);
	}
	// Link from review lands on its exact image card, with fields already expanded.
	if (location.hash.startsWith('#hpmp-edit-')) {
		const card = d.getElementById(location.hash.slice(1));
		if (card) card.querySelector('details.hpmp-metadata-details')?.setAttribute('open', '');
	}
	const assetList = d.getElementById('hpmp-asset-list');
	const assetCards = () => (assetList ? Array.from(assetList.querySelectorAll('[data-asset-card]')) : []);
	function renumberAssets() {
		assetCards().forEach((card, i) => {
			const n = card.querySelector('input[name$="[order]"]');
			if (n) n.value = i;
		});
	}
	if (assetList) {
		assetList.addEventListener('change', (e) => {
			if (e.target.matches('input[name="include[]"]'))
				e.target.closest('[data-asset-card]')?.classList.toggle('is-included', e.target.checked);
			if (e.target.matches('input[name="primary_image"]')) {
				const card = e.target.closest('[data-asset-card]');
				const cb = card?.querySelector('input[name="include[]"]');
				if (cb) {
					cb.checked = true;
					card.classList.add('is-included');
				}
			}
		});
		assetList.addEventListener('click', (e) => {
			const b = e.target.closest('[data-move]');
			if (!b) return;
			const card = b.closest('[data-asset-card]');
			const dir = b.dataset.move;
			if (!card) return;
			const other = dir === 'up' ? card.previousElementSibling : card.nextElementSibling;
			if (!other || !other.matches('[data-asset-card]')) return;
			if (dir === 'up') assetList.insertBefore(card, other);
			else assetList.insertBefore(other, card);
			renumberAssets();
			b.focus();
		});
	}
	const drop = d.getElementById('hpmp-dropzone'),
		file = d.getElementById('hpmp-upload-input');
	if (drop && file) {
		const queue = d.getElementById('hpmp-upload-queue'),
			status = d.getElementById('hpmp-queue-status');
		const replace = d.getElementById('hpmp-replace-select');
		const replaceGroup = d.querySelector('[data-hpmp-replace-package]');
		const existingLead = !!d.querySelector('#hpmp-asset-list input[name="primary_image"]:checked');
		const selected = new Map();
		let blobUrls = [],
			valid = true;
		const key = (f) => [f.name, f.size, f.lastModified].join('|');
		function priorMetadata() {
			const map = new Map();
			queue?.querySelectorAll('[data-queue-key]').forEach((card) => {
				const vals = {};
				card.querySelectorAll('input[name],select[name]').forEach((n) => {
					const field =
						n.name === 'upload_primary_index' ? 'upload_primary_index' : n.name.match(/\[([^\]]+)\]$/)?.[1];
					if (field) vals[field] = n.type === 'radio' ? n.checked : n.value;
				});
				map.set(card.dataset.queueKey, vals);
			});
			return map;
		}
		function syncFileInput() {
			if (typeof DataTransfer === 'undefined') {
				status.textContent = 'This browser cannot combine separate selections. Choose all files together.';
				return false;
			}
			try {
				const dt = new DataTransfer();
				selected.forEach((f) => dt.items.add(f));
				file.files = dt.files;
				return true;
			} catch (_) {
				status.textContent = 'Unable to combine files in this browser. Choose all files in one selection.';
				return false;
			}
		}
		function field(label, name, value = '', placeholder = '') {
			const wrap = d.createElement('label');
			wrap.className = 'hpmp-field';
			const title = d.createElement('span');
			title.textContent = label;
			wrap.append(title);
			const input = d.createElement('input');
			input.name = name;
			input.value = value;
			input.placeholder = placeholder;
			wrap.append(input);
			return wrap;
		}
		function render() {
			const preserved = priorMetadata();
			blobUrls.forEach((u) => URL.revokeObjectURL(u));
			blobUrls = [];
			queue?.replaceChildren();
			const files = Array.from(selected.values()),
				total = files.reduce((a, f) => a + f.size, 0);
			valid =
				files.length <= 12 &&
				total <= 80 * 1024 * 1024 &&
				files.every((f) => f.size > 0 && f.size <= 20 * 1024 * 1024 && /\.(jpe?g|png|pdf)$/i.test(f.name));
			if (status) {
				status.classList.toggle('is-invalid', !valid);
				status.textContent = !files.length
					? 'Choose one or several photos. You can add more before saving.'
					: !valid
						? 'Up to 12 JPG, PNG or PDF files, 20 MB per file and 80 MB total.'
						: files.length +
							' files queued · ' +
							(total / 1048576).toFixed(1) +
							' MB · You can add more or remove individual files.';
			}
			const label = drop.querySelector('strong');
			if (label) label.textContent = 'Add photos and files';
			if (replace) {
				replace.disabled = files.length > 1;
				if (files.length > 1) replace.value = '';
			}
			files.forEach((f, i) => {
				const k = key(f),
					p = preserved.get(k) || {};
				const card = d.createElement('article');
				card.className = 'hpmp-queued-asset';
				card.dataset.queueKey = k;
				const preview = d.createElement('div');
				preview.className = 'hpmp-queued-preview';
				if (/\.(jpe?g|png)$/i.test(f.name)) {
					const img = d.createElement('img');
					img.alt = '';
					img.className = 'hpmp-queued-image';
					const u = URL.createObjectURL(f);
					blobUrls.push(u);
					img.src = u;
					img.addEventListener(
						'error',
						() => {
							img.remove();
							preview.textContent = 'Cannot preview this image. Please verify the original file.';
						},
						{ once: true },
					);
					preview.append(img);
				} else {
					const badge = d.createElement('span');
					badge.className = 'hpmp-file-mark';
					badge.textContent = 'PDF';
					preview.append(badge);
				}
				const data = d.createElement('div');
				data.className = 'hpmp-queued-data';
				const head = d.createElement('div');
				head.className = 'hpmp-queue-head';
				const name = d.createElement('strong');
				name.className = 'hpmp-queued-name';
				name.textContent = f.name;
				head.append(name);
				const remove = d.createElement('button');
				remove.type = 'button';
				remove.className = 'hpmp-queue-remove';
				remove.textContent = 'Remove';
				remove.setAttribute('aria-label', 'Remove ' + f.name + ' from upload queue');
				remove.addEventListener('click', () => {
					selected.delete(k);
					syncFileInput();
					render();
				});
				head.append(remove);
				data.append(head);
				const size = d.createElement('small');
				size.textContent = (f.size / 1048576).toFixed(2) + ' MB · New file';
				data.append(size);
				data.append(
					field(
						'Image caption',
						'batch_meta[' + i + '][caption]',
						p.caption || '',
						'What is shown in this image?',
					),
				);
				if (/\.(jpe?g|png)$/i.test(f.name))
					data.append(
						field('Alt text', 'batch_meta[' + i + '][alt_text]', p.alt_text || '', 'Accessible description'),
					);
				data.append(
					field(
						'Photo credit',
						'batch_meta[' + i + '][credit]',
						p.credit || '',
						'Photographer or copyright owner',
					),
				);
				const actions = d.createElement('div');
				actions.className = 'hpmp-queued-actions';
				const rights = d.createElement('label');
				rights.className = 'hpmp-field';
				rights.append(d.createElement('span'));
				rights.firstChild.textContent = 'Usage rights';
				const select = d.createElement('select');
				select.name = 'batch_meta[' + i + '][rights]';
				[
					['pending', 'Pending verification'],
					['confirmed', 'Confirmed'],
					['restricted', 'Restricted'],
				].forEach(([v, l]) => {
					const opt = d.createElement('option');
					opt.value = v;
					opt.textContent = l;
					opt.selected = v === (p.rights || 'pending');
					select.append(opt);
				});
				rights.append(select);
				actions.append(rights);
				if (/\.(jpe?g|png)$/i.test(f.name)) {
					const lead = d.createElement('label');
					lead.className = 'hpmp-primary-radio';
					const radio = d.createElement('input');
					radio.type = 'radio';
					radio.name = 'upload_primary_index';
					radio.value = i;
					if (
						p.upload_primary_index === true ||
						(!Array.from(preserved.values()).some((m) => m.upload_primary_index) &&
							i === 0 &&
							(!existingLead || replaceGroup?.checked))
					)
						radio.checked = true;
					lead.append(radio, d.createTextNode('Lead image'));
					actions.append(lead);
				}
				data.append(actions);
				card.append(preview, data);
				queue?.append(card);
			});
		}
		function addFiles(list) {
			for (const f of Array.from(list || [])) selected.set(key(f), f);
			if (!syncFileInput()) {
				selected.clear();
				Array.from(file.files || []).forEach((f) => selected.set(key(f), f));
			}
			render();
		}
		file.addEventListener('change', (e) => {
			const f = Array.from(file.files || []);
			addFiles(f);
		});
		if (replaceGroup) replaceGroup.addEventListener('change', render);
		['dragenter', 'dragover'].forEach((type) =>
			drop.addEventListener(type, (e) => {
				e.preventDefault();
				drop.classList.add('is-dragging');
			}),
		);
		['dragleave', 'drop'].forEach((type) =>
			drop.addEventListener(type, (e) => {
				e.preventDefault();
				drop.classList.remove('is-dragging');
			}),
		);
		drop.addEventListener('drop', (e) => {
			if (e.dataTransfer?.files?.length) addFiles(e.dataTransfer.files);
		});
		drop.addEventListener('click', (e) => {
			if (e.target !== file && !e.target.closest('button') && !e.target.closest('input')) file.click();
		});
		const form = d.getElementById('hpmp-media-form');
		if (form)
			form.addEventListener('submit', (e) => {
				if (!valid) {
					e.preventDefault();
					status?.scrollIntoView({ block: 'center' });
					file.focus();
					return;
				}
				if (
					replaceGroup?.checked &&
					!Array.from(selected.values()).some((f) => /\.(jpe?g|png)$/i.test(f.name))
				) {
					e.preventDefault();
					status.textContent = 'Choose at least one new photo before replacing the current package photos.';
					status.classList.add('is-invalid');
				}
			});
		render();
	}
	const addVideo = d.getElementById('hpmp-add-video'),
		tpl = d.getElementById('hpmp-video-template'),
		videoList = d.getElementById('hpmp-video-list');
	if (addVideo && tpl && videoList) {
		let next = videoList.querySelectorAll('[data-video-card]').length;
		addVideo.addEventListener('click', () => {
			const id =
				typeof crypto !== 'undefined' && crypto.randomUUID
					? crypto.randomUUID()
					: 'video-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
			const h = tpl.innerHTML.replaceAll('__INDEX__', String(next++)).replaceAll('__ID__', id);
			const t = d.createElement('template');
			t.innerHTML = h.trim();
			const node = t.content.firstElementChild;
			if (!node) return;
			videoList.appendChild(node);
			node.querySelector('input[type="url"]')?.focus();
		});
	}
	// Video input feedback: the old editor silently discarded metadata from a blank URL row.
	// Never submit a partially filled video card without a URL or a secure URL with an invalid host.
	const mediaForm = d.getElementById('hpmp-media-form');
	if (mediaForm) {
		const videoCards = () => Array.from(mediaForm.querySelectorAll('[data-video-card]'));
		function videoStatus(card) {
			let note = card.querySelector('[data-hpmp-video-status]');
			if (!note) {
				note = d.createElement('p');
				note.dataset.hpmpVideoStatus = '';
				note.className = 'hpmp-video-status';
				const fields = card.querySelector('.hpmp-video-fields');
				if (fields) fields.prepend(note);
			}
			return note;
		}
		function checkVideo(card) {
			const input = card.querySelector('input[type="url"]');
			if (!input) return true;
			const url = input.value.trim(),
				note = videoStatus(card);
			const extra = Array.from(
				card.querySelectorAll('input[name*="[title]"],input[name*="[credit]"],textarea[name*="[caption]"]'),
			).some((el) => el.value.trim());
			if (!url) {
				note.textContent = extra ? 'Add a video URL or clear the draft fields before saving.' : '';
				note.classList.toggle('is-invalid', extra);
				return !extra;
			}
			try {
				const parsed = new URL(url);
				if (parsed.protocol !== 'https:') throw new Error();
			} catch (e) {
				note.textContent = 'Use a secure HTTPS video link.';
				note.classList.add('is-invalid');
				return false;
			}
			note.textContent =
				'Video link added. Preview after saving, and confirm usage rights before wire export.';
			note.classList.remove('is-invalid');
			return true;
		}
		mediaForm.addEventListener('input', (e) => {
			const card = e.target.closest('[data-video-card]');
			if (card) checkVideo(card);
		});
		mediaForm.addEventListener(
			'submit',
			(e) => {
				for (const card of videoCards()) {
					if (card.querySelector('input[name^="video_remove"]:checked')) continue;
					if (!checkVideo(card)) {
						e.preventDefault();
						card.querySelector('input[type="url"]')?.focus();
						card.scrollIntoView({ block: 'center', behavior: 'smooth' });
						return;
					}
				}
			},
			true,
		);
	}
	for (const check of d.querySelectorAll('[data-hpmp-delete-checkbox]')) {
		check.addEventListener('change', () => {
			const card = check.closest('[data-asset-card]');
			card?.classList.toggle('is-pending-delete', check.checked);
			if (check.checked) {
				const include = card?.querySelector('input[name="include[]"]');
				if (include) include.checked = false;
			}
		});
	}
	for (const deleteForm of d.querySelectorAll('[data-asset-delete-form]')) {
		deleteForm.addEventListener('submit', (e) => {
			const btn = deleteForm.querySelector('[data-hpmp-confirm-delete]');
			const name = btn?.dataset.hpmpConfirmDelete || 'this photo';
			if (
				!window.confirm(
					'Remove ' +
						name +
						' from this release?\n\nThe file will no longer appear in this release media package. Protected original bytes are retained for audit. A new approval will be required.',
				)
			)
				e.preventDefault();
		});
	}
	const form = d.getElementById('hpmp-media-form');
	if (form) {
		let dirty = false,
			submitting = false;
		form.addEventListener('input', () => {
			dirty = true;
		});
		form.addEventListener('change', () => {
			dirty = true;
		});
		form.addEventListener('submit', (e) => {
			if (e.defaultPrevented) return;
			const deletions = Array.from(form.querySelectorAll('input[name="delete_asset[]"]:checked'));
			if (
				deletions.length &&
				!window.confirm(
					'Delete ' +
						deletions.length +
						' file' +
						(deletions.length === 1 ? '' : 's') +
						' from this release?\n\nThese files will be removed from the release inventory, but the protected originals remain stored for audit. New client approval will be required.',
				)
			) {
				e.preventDefault();
				return;
			}
			submitting = true;
			const b = d.querySelector('.hpmp-save-button');
			if (b) {
				b.disabled = true;
				b.textContent = 'Saving package…';
			}
		});
		window.addEventListener('beforeunload', (e) => {
			if (dirty && !submitting) {
				e.preventDefault();
				e.returnValue = '';
			}
		});
	}
	// A media panel printed in the page footer belongs inside the article column.
	const relocate = d.querySelector('#hpmp-inline[data-hpmp-relocate="article"]');
	const articleColumn = d.querySelector('.hmcp-article-content');
	if (relocate && articleColumn) articleColumn.appendChild(relocate);
	// The media editor can be embedded in the review page; tell the parent a save completed.
	if (d.querySelector('[data-hpmp-saved]') && window.parent !== window) {
		window.parent.postMessage({ type: 'holpress-media-saved' }, window.location.origin);
	}
})();
