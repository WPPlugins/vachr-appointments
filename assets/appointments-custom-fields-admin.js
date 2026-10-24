(function () {
	'use strict';
	var cfg = window.VAPCustomFieldsAdmin;
	var root = document.querySelector('[data-vap-custom-fields-builder]');
	if (!cfg || !root) return;
	var hidden = document.querySelector('[data-vap-custom-fields-config]');
	var addFieldButton = document.querySelector('[data-vap-add-booking-field]');
	var form = root.closest('form');
	var types = ['text', 'textarea', 'number', 'select', 'checkbox', 'date'];

	function makeKey(prefix) {
		return prefix + '_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
	}

	function makeLabel(text, control) {
		var label = document.createElement('label');
		label.className = 'vap-custom-field-builder__label';
		var caption = document.createElement('span'); caption.textContent = text;
		label.appendChild(caption); label.appendChild(control);
		return label;
	}

	function makeButton(text, className, handler) {
		var button = document.createElement('button');
		button.type = 'button'; button.className = className || 'button'; button.textContent = text;
		button.addEventListener('click', handler);
		return button;
	}

	function addOption(container, option) {
		option = option || {};
		var row = document.createElement('div'); row.className = 'vap-custom-field-builder__option';
		row.dataset.key = option.key || makeKey('option');
		var translations = option.translations || {};
		cfg.languages.forEach(function (language) {
			var input = document.createElement('input'); input.type = 'text'; input.maxLength = 100;
			input.value = translations[language] || ''; input.setAttribute('aria-label', language);
			row.appendChild(makeLabel(language, input));
		});
		row.appendChild(makeButton(cfg.labels.remove, 'button-link-delete', function () { row.remove(); }));
		container.appendChild(row);
	}

	function addField(field) {
		field = field || {};
		var card = document.createElement('section'); card.className = 'vap-custom-field-builder__card';
		card.dataset.key = field.key || makeKey('field');
		var toolbar = document.createElement('div'); toolbar.className = 'vap-custom-field-builder__toolbar';
		var type = document.createElement('select');
		types.forEach(function (typeName) {
			var option = document.createElement('option'); option.value = typeName; option.textContent = cfg.labels[typeName]; type.appendChild(option);
		});
		type.value = types.indexOf(field.type) >= 0 ? field.type : 'text';
		toolbar.appendChild(makeLabel(cfg.labels.type, type));
		var requiredWrap = document.createElement('label'); requiredWrap.className = 'vap-custom-field-builder__required';
		var required = document.createElement('input'); required.type = 'checkbox'; required.checked = !!field.required;
		requiredWrap.append(required, document.createTextNode(' ' + cfg.labels.required)); toolbar.appendChild(requiredWrap);
		toolbar.appendChild(makeButton(cfg.labels.remove, 'button-link-delete', function () { card.remove(); }));
		card.appendChild(toolbar);

		var translationsWrap = document.createElement('div'); translationsWrap.className = 'vap-custom-field-builder__translations';
		var translations = field.translations || {};
		cfg.languages.forEach(function (language) {
			var translation = translations[language] || {};
			var group = document.createElement('fieldset'); group.className = 'vap-custom-field-builder__language';
			var legend = document.createElement('legend'); legend.textContent = language; group.appendChild(legend);
			var labelInput = document.createElement('input'); labelInput.type = 'text'; labelInput.maxLength = 100; labelInput.value = translation.label || '';
			group.appendChild(makeLabel(cfg.labels.fieldName, labelInput));
			var description = document.createElement('textarea'); description.rows = 2; description.maxLength = 500; description.value = translation.description || '';
			group.appendChild(makeLabel(cfg.labels.description, description));
			translationsWrap.appendChild(group);
		});
		card.appendChild(translationsWrap);

		var optionsWrap = document.createElement('fieldset'); optionsWrap.className = 'vap-custom-field-builder__options';
		var optionsLegend = document.createElement('legend'); optionsLegend.textContent = cfg.labels.options; optionsWrap.appendChild(optionsLegend);
		var optionsList = document.createElement('div'); optionsList.className = 'vap-custom-field-builder__option-list'; optionsWrap.appendChild(optionsList);
		(field.options || []).forEach(function (option) { addOption(optionsList, option); });
		optionsWrap.appendChild(makeButton(cfg.labels.addOption, 'button', function () { addOption(optionsList); }));
		optionsWrap.hidden = type.value !== 'select';
		type.addEventListener('change', function () { optionsWrap.hidden = type.value !== 'select'; });
		card.appendChild(optionsWrap);
		root.appendChild(card);
	}

	function serialize() {
		var fields = Array.prototype.map.call(root.querySelectorAll('.vap-custom-field-builder__card'), function (card) {
			var translations = {};
			Array.prototype.forEach.call(card.querySelectorAll('.vap-custom-field-builder__language'), function (group) {
				var language = group.querySelector('legend').textContent;
				translations[language] = {
					label: group.querySelector('input').value,
					description: group.querySelector('textarea').value
				};
			});
			var type = card.querySelector('.vap-custom-field-builder__toolbar select').value;
			var options = [];
			if (type === 'select') {
				options = Array.prototype.map.call(card.querySelectorAll('.vap-custom-field-builder__option'), function (row) {
					var labels = {};
					Array.prototype.forEach.call(row.querySelectorAll('label'), function (label) { labels[label.querySelector('span').textContent] = label.querySelector('input').value; });
					return { key: row.dataset.key, translations: labels };
				});
			}
			return {
				key: card.dataset.key,
				type: type,
				required: card.querySelector('.vap-custom-field-builder__required input').checked ? 1 : 0,
				translations: translations,
				options: options
			};
		});
		hidden.value = JSON.stringify(fields);
	}

	(cfg.fields || []).forEach(addField);
	addFieldButton.addEventListener('click', function () { addField(); });
	form.addEventListener('submit', serialize);
})();
