(function () {
	'use strict';
	function ready(fn) {
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
		else fn();
	}
	ready(function () {
		const config = window.hpmpBodyConfig;
		const dialog = document.getElementById('hpmp-body-dialog');
		const toolRow = document.getElementById('hpmp-body-tools');
		if (!config || !dialog || !toolRow) return;
		const wrap =
			document.querySelector('.wp-editor-wrap') || document.querySelector('[id^="wp-"][id$="-wrap"]');
		if (!wrap) {
			toolRow.hidden = true;
			return;
		}
		wrap.parentNode.insertBefore(toolRow, wrap);
		const existingShelf = document.getElementById('hpmp-body-shelf');
		if (existingShelf) wrap.parentNode.insertBefore(existingShelf, wrap);
		const editorId =
			wrap.id && /^wp-(.+)-wrap$/.test(wrap.id) ? wrap.id.substring(3, wrap.id.length - 5) : '';
		const field =
			document.getElementById(editorId) ||
			wrap.querySelector('textarea') ||
			document.querySelector('textarea[name="content"],textarea[name="post_content"]');
		const message = document.getElementById('hpmp-body-message');
		const assetList = document.getElementById('hpmp-inline-asset-list');
		const videoList = document.getElementById('hpmp-inline-video-list');
		const fileInput = document.getElementById('hpmp-body-files');
		const queue = document.getElementById('hpmp-body-file-queue');
		const uploadButton = document.getElementById('hpmp-inline-upload-button');
		const videoForm = document.getElementById('hpmp-body-video-form');
		let pickedFiles = [];
		let activeTab = 'image';
		let bookmark = null;
		let busy = false;

		function el(tag, className, content) {
			const node = document.createElement(tag);
			if (className) node.className = className;
			if (content !== undefined) node.textContent = content;
			return node;
		}
		function editor() {
			if (!window.tinymce) return null;
			return (
				window.tinymce.get(editorId) ||
				(window.tinymce.activeEditor && window.tinymce.activeEditor.id === editorId
					? window.tinymce.activeEditor
					: null)
			);
		}
		function isVisual() {
			return wrap.classList.contains('tmce-active') && editor() && !editor().isHidden();
		}
		function notify(text, error) {
			message.textContent = text || '';
			message.className = error ? 'hpmp-body-message-error' : 'hpmp-body-message-good';
		}
		function shortcode(kind, key) {
			return kind === 'image'
				? '[hpmp_image release="' + config.releaseId + '" sha="' + key + '"]'
				: '[hpmp_video release="' + config.releaseId + '" id="' + key + '"]';
		}
		function esc(text) {
			return String(text == null ? '' : text)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#39;');
		}
		function find(kind, key) {
			const arr = kind === 'image' ? config.assets : config.videos;
			return arr.find((item) => String(kind === 'image' ? item.sha : item.id) === String(key));
		}
		function preview(kind, key) {
			const item = find(kind, key);
			if (!item)
				return '<span class="hpmp-editor-missing">Media selection unavailable. Open the media package.</span>';
			if (kind === 'image')
				return (
					'<img src="' +
					esc(item.preview) +
					'" alt="' +
					esc(item.alt || item.caption) +
					'" />' +
					'<figcaption>' +
					esc(item.caption || item.filename) +
					(item.credit ? '<small>' + esc(item.credit) + '</small>' : '') +
					'</figcaption>'
				);
			return (
				'<div class="hpmp-editor-video-icon" aria-hidden="true">▶</div><figcaption>' +
				esc(item.title || 'Video reference') +
				'<small>Video: ' +
				esc(item.url || '') +
				'</small></figcaption>'
			);
		}
		function editorMarkup(kind, key) {
			return (
				'<figure class="hpmp-editor-embed hpmp-editor-' +
				kind +
				'" contenteditable="false"' +
				' data-hpmp-kind="' +
				kind +
				'" data-hpmp-key="' +
				esc(key) +
				'" data-hpmp-release="' +
				config.releaseId +
				'">' +
				preview(kind, key) +
				'</figure><p></p>'
			);
		}
		function expandShortcodes(html) {
			return String(html || '').replace(
				/\[hpmp_(image|video)\s+([^\]\r\n]{1,500})\]/g,
				function (all, kind, params) {
					const release = /\brelease=["']?([0-9]+)["']?/i.exec(params);
					const key =
						kind === 'image'
							? /\bsha=["']?([a-f0-9]{64})["']?/i.exec(params)
							: /\bid=["']?([a-zA-Z0-9-]{8,64})["']?/i.exec(params);
					return release && key && +release[1] === +config.releaseId ? editorMarkup(kind, key[1]) : all;
				},
			);
		}
		function collapsePreviews(html) {
			return String(html || '').replace(
				/<figure\b([^>]*\bdata-hpmp-kind=["'](?:image|video)["'][^>]*)>[\s\S]*?<\/figure>(?:<p>\s*<\/p>)?/gi,
				function (all, attrs) {
					const kind = /data-hpmp-kind=["'](image|video)["']/.exec(attrs);
					const key = /data-hpmp-key=["']([^"']+)["']/.exec(attrs);
					const release = /data-hpmp-release=["']([0-9]+)["']/.exec(attrs);
					return kind && key && release && +release[1] === +config.releaseId
						? shortcode(kind[1], key[1])
						: all;
				},
			);
		}
		function bindEditor(ed) {
			if (!ed || ed.__hpmpInlineBound) return;
			ed.__hpmpInlineBound = true;
			ed.on('BeforeSetContent', function (event) {
				if (typeof event.content === 'string') event.content = expandShortcodes(event.content);
			});
			ed.on('GetContent', function (event) {
				if (typeof event.content === 'string') event.content = collapsePreviews(event.content);
			});
			function refresh() {
				if (!ed.initialized) return;
				try {
					const current = ed.getContent({ format: 'html' });
					if (current.indexOf('[hpmp_') !== -1) ed.setContent(expandShortcodes(current));
				} catch (_) {
					/* editor remains usable; shortcodes are the safe fallback */
				}
			}
			if (ed.initialized) refresh();
			else ed.on('init', refresh);
		}
		// Bind to the actual WordPress Visual editor, not to a separate iframe editor.
		function connectEditor() {
			const ed = editor();
			if (ed) bindEditor(ed);
		}
		connectEditor();
		if (window.tinymce && window.tinymce.on) {
			window.tinymce.on('AddEditor', function (event) {
				if (event.editor && event.editor.id === editorId) bindEditor(event.editor);
			});
		}
		if (window.MutationObserver) {
			const obs = new MutationObserver(function () {
				connectEditor();
			});
			obs.observe(wrap, { attributes: true, attributeFilter: ['class'] });
		}
		function insert(kind, key) {
			const text = shortcode(kind, key);
			const ed = editor();
			if (isVisual()) {
				bindEditor(ed);
				ed.focus();
				try {
					if (bookmark) ed.selection.moveToBookmark(bookmark);
				} catch (_) {
					/* insert at current cursor */
				}
				ed.insertContent(editorMarkup(kind, key));
				ed.nodeChanged();
			} else if (field) {
				const start = Number.isInteger(field.selectionStart) ? field.selectionStart : field.value.length;
				const end = Number.isInteger(field.selectionEnd) ? field.selectionEnd : start;
				field.setRangeText(text + '\n', start, end, 'end');
				field.dispatchEvent(new Event('input', { bubbles: true }));
				field.focus();
			} else {
				notify('Editor not ready. Switch to Code and retry.', true);
				return false;
			}
			bookmark = null;
			return true;
		}
		function showTab(kind) {
			activeTab = kind;
			['image', 'video'].forEach(function (name) {
				const panel = document.getElementById('hpmp-panel-' + name);
				const tab = document.getElementById('hpmp-tab-' + name);
				panel.hidden = name !== kind;
				tab.setAttribute('aria-selected', name === kind ? 'true' : 'false');
			});
		}
		function open(kind) {
			const ed = editor();
			bookmark = null;
			if (isVisual()) {
				try {
					bookmark = ed.selection.getBookmark(2, true);
				} catch (_) {}
			}
			showTab(kind);
			notify('');
			renderAssets();
			renderVideos();
			if (typeof dialog.showModal === 'function') dialog.showModal();
			else dialog.setAttribute('open', '');
		}
		function close() {
			if (typeof dialog.close === 'function') dialog.close();
			else dialog.removeAttribute('open');
		}
		window.hpmpInlineOpen = open;
		document.querySelectorAll('[data-hpmp-open]').forEach(function (button) {
			button.addEventListener('click', function () {
				open(button.getAttribute('data-hpmp-open'));
			});
		});
		document.getElementById('hpmp-dialog-close').addEventListener('click', close);
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog) close();
		});
		dialog.addEventListener('close', function () {
			bookmark = null;
		});
		document.querySelectorAll('[data-hpmp-tab]').forEach(function (tab) {
			tab.addEventListener('click', function () {
				showTab(tab.getAttribute('data-hpmp-tab'));
			});
		});
		function renderAssets() {
			assetList.textContent = '';
			document.getElementById('hpmp-image-count').textContent = config.assets.length + ' available';
			if (!config.assets.length)
				assetList.appendChild(
					el('p', 'hpmp-body-empty', 'No photographs uploaded for this release. Add them below.'),
				);
			config.assets.forEach(function (item) {
				const card = el('article', 'hpmp-picker-card');
				let img;
				if (item.available !== false) {
					img = el('img');
					img.src = item.preview;
					img.alt = item.alt || item.caption || item.filename;
					img.loading = 'lazy';
					img.addEventListener('error', function () {
						if (item.previewFallback && !img.dataset.triedFallback) {
							img.dataset.triedFallback = '1';
							img.src = item.previewFallback;
							return;
						}
						img.replaceWith(
							el(
								'div',
								'hpmp-picker-unavailable',
								'Preview unavailable. Open this file in the Media Library or replace it.',
							),
						);
					});
				} else
					img = el(
						'div',
						'hpmp-picker-unavailable',
						'Original unavailable. Replace or remove the old photo.',
					);
				const details = el('div', 'hpmp-picker-details');
				details.appendChild(el('strong', null, item.filename));
				details.appendChild(el('p', null, item.caption || 'Caption not supplied'));
				details.appendChild(
					el(
						'small',
						null,
						(item.credit || 'Credit pending') +
							' · ' +
							(item.rights === 'confirmed' ? 'Rights confirmed' : 'Rights not cleared'),
					),
				);
				if (item.available !== false) {
					const action = el(
						'button',
						'hpmp-dialog-secondary',
						item.selected ? 'Insert into release' : 'Add to media and insert',
					);
					action.type = 'button';
					action.addEventListener('click', async function () {
						if (busy) return;
						if (!item.selected) {
							busy = true;
							action.disabled = true;
							notify('Linking this existing photograph to the release…');
							try {
								const form = postData('hpmp_inline_select_existing');
								form.append('sha', item.sha);
								const data = await request(form);
								if (Array.isArray(data.asset)) config.assets = data.asset;
								item.selected = true;
							} catch (error) {
								notify(error.message, true);
								action.disabled = false;
								busy = false;
								return;
							}
							busy = false;
						}
						if (insert('image', item.sha)) close();
					});
					details.appendChild(action);
				} else
					details.appendChild(
						el(
							'p',
							'hpmp-editor-missing',
							'The protected original is missing. Use Manage media package to upload a replacement.',
						),
					);
				card.appendChild(img);
				card.appendChild(details);
				assetList.appendChild(card);
			});
		}
		function renderVideos() {
			videoList.textContent = '';
			if (!config.videos.length)
				videoList.appendChild(el('p', 'hpmp-body-empty', 'No video references yet. Add one below.'));
			config.videos.forEach(function (item) {
				const card = el('article', 'hpmp-picker-video');
				const details = el('div');
				details.appendChild(el('strong', null, item.title || 'Video'));
				details.appendChild(el('p', null, item.url));
				if (item.embedUrl) {
					const frame = el('iframe', 'hpmp-video-picker-frame');
					frame.src = item.embedUrl;
					frame.title = item.title || 'Video preview';
					frame.loading = 'lazy';
					frame.allowFullscreen = true;
					frame.referrerPolicy = 'strict-origin-when-cross-origin';
					details.appendChild(frame);
				}
				const link = el('a', 'hpmp-video-source', 'Open original video');
				link.href = item.url;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				details.appendChild(link);
				const button = el('button', 'hpmp-dialog-secondary', 'Insert video');
				button.type = 'button';
				button.addEventListener('click', function () {
					if (insert('video', item.id)) close();
				});
				card.appendChild(el('span', 'hpmp-picker-video-mark', '▶'));
				card.appendChild(details);
				card.appendChild(button);
				videoList.appendChild(card);
			});
		}
		function uploadQueue(incoming, dropIndex) {
			const previous = new Map();
			queue.querySelectorAll('[data-index]').forEach(function (card) {
				const item = pickedFiles[+card.dataset.index];
				if (!item) return;
				const values = {};
				card.querySelectorAll('[data-field]').forEach(function (n) {
					values[n.dataset.field] = n.value;
				});
				previous.set(item.name + '|' + item.size + '|' + item.lastModified, values);
			});
			const chosen = new Map(
				pickedFiles
					.filter((_, idx) => idx !== dropIndex)
					.map((f) => [f.name + '|' + f.size + '|' + f.lastModified, f]),
			);
			Array.from(incoming || []).forEach((f) => chosen.set(f.name + '|' + f.size + '|' + f.lastModified, f));
			pickedFiles = Array.from(chosen.values());
			queue.textContent = '';
			uploadButton.disabled = !pickedFiles.length || pickedFiles.length > 12;
			pickedFiles.forEach(function (file, i) {
				const card = el('div', 'hpmp-upload-card');
				card.dataset.index = i;
				const image = el('img');
				image.alt = '';
				image.src = URL.createObjectURL(file);
				image.addEventListener(
					'load',
					function () {
						URL.revokeObjectURL(image.src);
					},
					{ once: true },
				);
				const meta = el('div', 'hpmp-upload-card-meta');
				const header = el('div', 'hpmp-upload-card-head');
				header.appendChild(el('strong', null, file.name));
				const remove = el('button', 'hpmp-upload-remove', 'Remove');
				remove.type = 'button';
				remove.addEventListener('click', function () {
					uploadQueue([], i);
				});
				header.appendChild(remove);
				meta.appendChild(header);
				const saved = previous.get(file.name + '|' + file.size + '|' + file.lastModified) || {};
				function input(label, name, value) {
					const container = el('label');
					container.appendChild(el('span', null, label));
					const field = el('input');
					field.dataset.field = name;
					field.value = value;
					field.required = true;
					container.appendChild(field);
					meta.appendChild(container);
				}
				const suggested = file.name.replace(/\.[^.]+$/, '').replace(/[-_]+/g, ' ');
				input('Caption', 'caption', saved.caption || suggested);
				input('Alt text', 'alt', saved.alt || suggested);
				input('Photo credit', 'credit', saved.credit || '');
				const label = el('label');
				label.appendChild(el('span', null, 'Usage rights'));
				const rights = el('select');
				rights.dataset.field = 'rights';
				['pending', 'confirmed', 'restricted'].forEach(function (v) {
					const option = el(
						'option',
						null,
						v === 'confirmed' ? 'Confirmed' : v === 'pending' ? 'Pending verification' : 'Restricted',
					);
					option.value = v;
					option.selected = v === (saved.rights || 'pending');
					rights.appendChild(option);
				});
				label.appendChild(rights);
				meta.appendChild(label);
				card.appendChild(image);
				card.appendChild(meta);
				queue.appendChild(card);
			});
			if (pickedFiles.length > 12)
				notify('Upload a maximum of 12 images per batch. Remove extras before uploading.', true);
		}
		fileInput.addEventListener('change', function () {
			uploadQueue(fileInput.files);
			fileInput.value = '';
		});
		async function request(formData) {
			const response = await fetch(config.endpoint, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin',
				redirect: 'follow',
			});
			let data;
			try {
				data = await response.json();
			} catch (_) {
				throw new Error('The server did not return a valid media result.');
			}
			if (!response.ok || !data.success)
				throw new Error((data.data && data.data.message) || 'Media could not be saved.');
			if (data.data.version) config.version = data.data.version;
			return data.data;
		}
		function postData(action) {
			const form = new FormData();
			form.append('action', action);
			form.append('release_id', config.releaseId);
			form.append('nonce', config.nonce);
			form.append('expected_version', config.version);
			return form;
		}
		uploadButton.addEventListener('click', async function () {
			if (busy || !pickedFiles.length) return;
			busy = true;
			uploadButton.disabled = true;
			let uploaded = 0;
			try {
				for (let i = 0; i < pickedFiles.length; i++) {
					const card = queue.querySelector('[data-index="' + i + '"]');
					const metadata = {};
					card.querySelectorAll('[data-field]').forEach(function (field) {
						metadata[field.dataset.field] = field.value.trim();
					});
					if (!metadata.caption || !metadata.alt || !metadata.credit)
						throw new Error('Complete the caption, alt text and credit for ' + pickedFiles[i].name + '.');
					const form = postData('hpmp_inline_upload');
					form.append('inline_image', pickedFiles[i]);
					['caption', 'alt', 'credit', 'rights'].forEach(function (key) {
						form.append(key, metadata[key]);
					});
					notify('Uploading image ' + (i + 1) + ' of ' + pickedFiles.length + '…');
					const data = await request(form);
					if (data.asset && !find('image', data.asset.sha)) config.assets.push(data.asset);
					if (data.asset) insert('image', data.asset.sha);
					uploaded++;
				}
				notify(
					uploaded +
						' image' +
						(uploaded === 1 ? '' : 's') +
						' inserted. Save the article when you finish editing.',
				);
				fileInput.value = '';
				pickedFiles = [];
				queue.textContent = '';
				renderAssets();
				renderShelf();
				close();
			} catch (error) {
				notify((uploaded ? uploaded + ' image(s) saved. ' : '') + error.message, true);
			} finally {
				busy = false;
				uploadButton.disabled = !pickedFiles.length;
			}
		});
		videoForm.addEventListener('submit', async function (event) {
			event.preventDefault();
			if (busy) return;
			busy = true;
			const button = videoForm.querySelector('button[type="submit"]');
			button.disabled = true;
			const form = postData('hpmp_inline_video_add');
			new FormData(videoForm).forEach(function (value, key) {
				form.append(key, value);
			});
			notify('Adding video to this release…');
			try {
				const data = await request(form);
				if (data.video) {
					config.videos.push(data.video);
					renderVideos();
					renderShelf();
					insert('video', data.video.id);
				}
				videoForm.reset();
				notify('Video inserted. Save the article when finished.');
				close();
			} catch (error) {
				notify(error.message, true);
			} finally {
				busy = false;
				button.disabled = false;
			}
		});
		function renderShelf() {
			const shelf = document.getElementById('hpmp-body-shelf');
			const items = document.getElementById('hpmp-body-shelf-items');
			if (!shelf || !items) return;
			items.textContent = '';
			if (!config.assets.length && !config.videos.length) {
				items.appendChild(
					el('p', 'hpmp-body-empty', 'No uploaded media yet. Select Insert image or Insert video above.'),
				);
				return;
			}
			config.assets.forEach(function (item) {
				const card = el('div', 'hpmp-shelf-card');
				const visual = el('img');
				visual.src = item.preview;
				visual.alt = item.alt || item.caption || item.filename;
				visual.addEventListener('error', function () {
					if (item.previewFallback && !visual.dataset.fallback) {
						visual.dataset.fallback = '1';
						visual.src = item.previewFallback;
						return;
					}
					visual.replaceWith(el('span', 'hpmp-shelf-missing', 'Image preview unavailable'));
				});
				const copy = el('div', 'hpmp-shelf-copy');
				copy.appendChild(el('strong', null, item.filename));
				copy.appendChild(
					el('span', null, item.selected ? 'Included in release media' : 'Uploaded to this release'),
				);
				const button = el(
					'button',
					'hpmp-dialog-secondary',
					item.selected ? 'Insert into article' : 'Select and insert',
				);
				button.type = 'button';
				button.addEventListener('click', async function () {
					if (busy) return;
					if (!item.selected) {
						busy = true;
						button.disabled = true;
						try {
							const form = postData('hpmp_inline_select_existing');
							form.append('sha', item.sha);
							const data = await request(form);
							if (Array.isArray(data.asset)) config.assets = data.asset;
							item.selected = true;
						} catch (error) {
							open('image');
							notify(error.message, true);
							button.disabled = false;
							busy = false;
							return;
						}
						busy = false;
					}
					insert('image', item.sha);
					renderAssets();
					renderShelf();
				});
				copy.appendChild(button);
				card.appendChild(visual);
				card.appendChild(copy);
				items.appendChild(card);
			});
			config.videos.forEach(function (item) {
				const card = el('div', 'hpmp-shelf-card');
				card.appendChild(el('span', 'hpmp-shelf-video', '▶'));
				const copy = el('div', 'hpmp-shelf-copy');
				copy.appendChild(el('strong', null, item.title || 'Release video'));
				copy.appendChild(el('span', null, 'Hosted video added to this release'));
				const button = el('button', 'hpmp-dialog-secondary', 'Insert into article');
				button.type = 'button';
				button.addEventListener('click', function () {
					insert('video', item.id);
				});
				copy.appendChild(button);
				card.appendChild(copy);
				items.appendChild(card);
			});
		}
		renderAssets();
		renderVideos();
		renderShelf();
	});
})();
