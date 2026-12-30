/* Scoped to the private Press Center release editor by PHP mce_external_plugins. */
(function () {
	'use strict';
	if (!window.tinymce || !tinymce.PluginManager) return;
	tinymce.PluginManager.add('hpmp_inline', function (editor) {
		editor.addButton('hpmp_media_image', {
			text: 'Image',
			icon: false,
			title: 'Insert release image',
			onclick: function () {
				if (typeof window.hpmpInlineOpen === 'function') window.hpmpInlineOpen('image');
			},
		});
		editor.addButton('hpmp_media_video', {
			text: 'Video',
			icon: false,
			title: 'Insert release video',
			onclick: function () {
				if (typeof window.hpmpInlineOpen === 'function') window.hpmpInlineOpen('video');
			},
		});
	});
})();
