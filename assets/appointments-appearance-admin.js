(function () {
	'use strict';
	function init() {
		var root = document.querySelector('[data-vap-appearance]');
		var config = window.VAPAppearance;
		if (!root || !config) return;
		var sample = root.querySelector('[data-vap-appearance-sample]');
		var stage = root.querySelector('.vap-appearance__stage');
		var presetInput = root.querySelector('[data-vap-preset-input]');
		var fields = {};
		root.querySelectorAll('[data-vap-field]').forEach(function (input) { fields[input.dataset.vapField] = input; });
		var inherits = {};
		root.querySelectorAll('[data-vap-inherit]').forEach(function (input) { inherits[input.dataset.vapInherit] = input; });

		function render() {
			var style = sample.style;
			var design = config.designs[fields.design.value] || config.designs.classic;
			Object.keys(config.colorVars).forEach(function (key) { style.setProperty(config.colorVars[key], fields[key].value); });
			var hasBackground = false;
			Object.keys(config.inheritVars).forEach(function (key) {
				if (inherits[key].checked) {
					style.removeProperty(config.inheritVars[key]);
				} else {
					style.setProperty(config.inheritVars[key], fields[key].value);
					if (key === 'background') hasBackground = true;
				}
			});
			var fontSize = parseInt(fields.font_size.value, 10) || 0;
			if (fontSize) style.setProperty('--vap-font-size', Math.max(12, Math.min(22, fontSize)) + 'px');
			else style.removeProperty('--vap-font-size');
			style.setProperty('--vap-radius', (parseInt(fields.radius.value, 10) || 0) + 'px');
			style.setProperty('--vap-width', (parseInt(fields.width.value, 10) || 680) + 'px');
			style.setProperty('--vap-bw', design.bw);
			style.setProperty('--vap-shadow', design.shadow);
			style.setProperty('--vap-pad', design.pad !== '0' ? design.pad : (hasBackground ? '20px' : '0'));
		}

		function setActivePreset(key) {
			presetInput.value = key;
			root.querySelectorAll('[data-vap-preset]').forEach(function (button) {
				button.classList.toggle('is-active', button.dataset.vapPreset === key);
			});
		}

		function applyPreset(key) {
			var preset = config.presets[key];
			if (!preset) return;
			Object.keys(fields).forEach(function (name) {
				if (name === 'width' || name === 'font_size' || preset[name] === undefined) return;
				if (inherits[name]) return;
				fields[name].value = preset[name];
			});
			Object.keys(inherits).forEach(function (name) {
				var empty = preset[name] === '';
				inherits[name].checked = empty;
				fields[name].disabled = empty;
				if (!empty) fields[name].value = preset[name];
			});
			setActivePreset(key);
			render();
		}

		root.querySelectorAll('[data-vap-preset]').forEach(function (button) {
			button.addEventListener('click', function () { applyPreset(button.dataset.vapPreset); });
		});
		Object.keys(inherits).forEach(function (name) {
			inherits[name].addEventListener('change', function () {
				fields[name].disabled = inherits[name].checked;
				setActivePreset('custom');
				render();
			});
		});
		root.querySelector('.vap-appearance__fields').addEventListener('input', function (event) {
			if (!event.target.matches('[data-vap-field]')) return;
			setActivePreset('custom');
			render();
		});
		root.querySelector('.vap-appearance__fields').addEventListener('change', function (event) {
			if (!event.target.matches('[data-vap-field]')) return;
			setActivePreset('custom');
			render();
		});
		root.querySelectorAll('[data-vap-preview-width]').forEach(function (button) {
			button.addEventListener('click', function () {
				root.querySelectorAll('[data-vap-preview-width]').forEach(function (item) { item.classList.toggle('is-active', item === button); });
				stage.classList.toggle('is-mobile', button.dataset.vapPreviewWidth === 'mobile');
			});
		});
		render();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
}());
