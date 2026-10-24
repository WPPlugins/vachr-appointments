(function () {
	'use strict';
	var cfg = window.VAPBookingsAdmin;
	if (!cfg) return;
	var dialog = document.querySelector('[data-vap-booking-dialog]');
	if (!dialog || !dialog.showModal) return;
	var form = dialog.querySelector('[data-vap-booking-form]');
	var calendar = dialog.querySelector('[data-vap-calendar]');
	var times = dialog.querySelector('[data-vap-times]');
	var provider = dialog.querySelector('[data-vap-provider]');
	var customFields = dialog.querySelector('[data-vap-custom-fields]');
	var current = null;
	var month = null;
	var days = {};
	var titleLabel = q('[data-vap-title]').textContent;
	function q(selector) { return dialog.querySelector(selector); }
	function ymd(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
	function request(path) { return fetch(cfg.restUrl + path, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.restNonce } }).then(function (r) { return r.json(); }); }
	var linkSearch = q('[data-vap-link-search]');
	var linkSelect = q('[data-vap-link]');
	var linkTimer = null;
	function resetLink() {
		linkSearch.value = '';
		linkSelect.innerHTML = '<option value="0">—</option>';
	}
	linkSearch.addEventListener('input', function () {
		clearTimeout(linkTimer);
		var term = linkSearch.value.trim();
		if (term.length < 2) return;
		linkTimer = setTimeout(function () {
			request('staff/customers?q=' + encodeURIComponent(term)).then(function (data) {
				linkSelect.innerHTML = '<option value="0">—</option>';
				var customers = data.customers || [];
				customers.forEach(function (customer) { var option = document.createElement('option'); option.value = customer.id; option.textContent = customer.label; linkSelect.appendChild(option); });
				if (!customers.length) { var none = document.createElement('option'); none.value = '0'; none.textContent = cfg.labels.noCustomer; linkSelect.appendChild(none); }
				else linkSelect.value = String(customers[0].id);
			});
		}, 300);
	});
	function addCustomField(field) {
		field = field || {};
		var row = document.createElement('div'); row.className = 'vap-booking-custom-fields__row';
		row.dataset.key = field.key || ''; row.dataset.type = field.type || 'text';
		var nameLabel = document.createElement('label'); nameLabel.textContent = cfg.labels.fieldName;
		var nameInput = document.createElement('input'); nameInput.type = 'text'; nameInput.value = field.name || ''; nameInput.maxLength = 100; nameLabel.appendChild(nameInput);
		var valueLabel = document.createElement('label'); valueLabel.textContent = cfg.labels.fieldValue;
		var valueInput;
		if (field.type === 'checkbox') { valueInput = document.createElement('input'); valueInput.type = 'checkbox'; valueInput.checked = field.value === '1' || field.value === true; }
		else { valueInput = document.createElement('textarea'); valueInput.rows = 2; valueInput.maxLength = 2000; valueInput.value = field.value || ''; }
		valueLabel.appendChild(valueInput);
		var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'button-link-delete'; remove.textContent = cfg.labels.removeField;
		remove.addEventListener('click', function () { row.remove(); });
		row.append(nameLabel, valueLabel, remove); customFields.appendChild(row);
	}
	function populateCustomFields(fields) {
		customFields.innerHTML = '';
		(fields || []).forEach(addCustomField);
	}
	function serializeCustomFields() {
		var fields = Array.prototype.map.call(customFields.querySelectorAll('.vap-booking-custom-fields__row'), function (row) {
			var valueInput = row.querySelector('textarea, input[type="checkbox"]');
			return { key: row.dataset.key, type: row.dataset.type, name: row.querySelector('label input[type="text"]').value.trim(), value: valueInput.type === 'checkbox' ? (valueInput.checked ? '1' : '0') : valueInput.value };
		}).filter(function (field) { return field.name !== ''; });
		q('[data-vap-custom-fields-json]').value = JSON.stringify(fields);
	}
	function query() { return 'service_id=' + current.service + '&provider_id=' + provider.value + '&exclude_booking_id=' + current.id; }
	function loadMonth() {
		var ym = month.getFullYear() + '-' + String(month.getMonth() + 1).padStart(2, '0');
		days = {};
		renderCalendar();
		request('appointments/days?' + query() + '&month=' + ym).then(function (data) {
			if (!current || ym !== month.getFullYear() + '-' + String(month.getMonth() + 1).padStart(2, '0')) return;
			days = data.days || {};
			renderCalendar();
		});
	}
	function renderCalendar() {
		calendar.innerHTML = '';
		var head = document.createElement('div'); head.className = 'vap-booking-calendar__head';
		var prev = document.createElement('button'); prev.type = 'button'; prev.className = 'button'; prev.textContent = '‹'; prev.setAttribute('aria-label', cfg.labels.previous);
		var title = document.createElement('strong'); title.textContent = new Intl.DateTimeFormat(cfg.locale, { month: 'long', year: 'numeric' }).format(month);
		var next = document.createElement('button'); next.type = 'button'; next.className = 'button'; next.textContent = '›'; next.setAttribute('aria-label', cfg.labels.next);
		head.append(prev, title, next); calendar.appendChild(head);
		var grid = document.createElement('div'); grid.className = 'vap-booking-calendar__grid';
		var ws = cfg.weekStart % 7;
		for (var i = 0; i < 7; i++) { var wd = new Date(2024, 0, 7 + ((ws + i) % 7)); var label = document.createElement('span'); label.textContent = new Intl.DateTimeFormat(cfg.locale, { weekday: 'short' }).format(wd); grid.appendChild(label); }
		var first = new Date(month.getFullYear(), month.getMonth(), 1);
		for (var blank = 0; blank < (first.getDay() - ws + 7) % 7; blank++) grid.appendChild(document.createElement('span'));
		var total = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
		for (var day = 1; day <= total; day++) {
			var key = ymd(new Date(first.getFullYear(), first.getMonth(), day));
			var button = document.createElement('button'); button.type = 'button'; button.className = 'vap-booking-calendar__day'; button.textContent = String(day);
			if (key === q('[data-vap-date]').value) button.classList.add('is-selected');
			if (days[key] && days[key].status === 'available') button.classList.add('is-available');
			else if (key !== q('[data-vap-date]').value) button.disabled = true;
			button.addEventListener('click', (function (date) { return function () { q('[data-vap-date]').value = date; q('[data-vap-time]').value = ''; renderCalendar(); loadTimes(date); }; })(key));
			grid.appendChild(button);
		}
		calendar.appendChild(grid);
		prev.disabled = month <= new Date(new Date().getFullYear(), new Date().getMonth(), 1);
		prev.addEventListener('click', function () { month = new Date(month.getFullYear(), month.getMonth() - 1, 1); loadMonth(); });
		next.addEventListener('click', function () { month = new Date(month.getFullYear(), month.getMonth() + 1, 1); loadMonth(); });
	}
	function renderTimeOptions(list, date, breaks) {
		breaks = breaks || [];
		times.innerHTML = '';
		var heading = document.createElement('strong'); heading.textContent = date; times.appendChild(heading);
		var selected = q('[data-vap-time]').value;
		if (current && date === current.date && !list.some(function (tm) { return tm.start === current.start && tm.available; })) {
			var existing = document.createElement('button'); existing.type = 'button'; existing.className = 'button vap-booking-time is-selected'; existing.textContent = current.start + ' (' + cfg.labels.unavailable + ')';
			existing.addEventListener('click', function () { q('[data-vap-time]').value = current.start; });
			times.appendChild(existing);
			if (!selected) q('[data-vap-time]').value = current.start;
		}
		if (!list.length && !(current && date === current.date)) { var none = document.createElement('p'); none.textContent = cfg.labels.noTimes; times.appendChild(none); return; }
		var breakIndex = 0;
		list.forEach(function (tm) {
			if (!tm.available || Number(tm.provider_id) !== Number(provider.value)) return;
			while (breakIndex < breaks.length && breaks[breakIndex].start <= tm.start) {
				if (times.querySelector('.vap-booking-time')) { var pause = document.createElement('span'); pause.className = 'vap-booking-break'; pause.textContent = cfg.labels.breakTime + ' ' + breaks[breakIndex].start + '–' + breaks[breakIndex].end; times.appendChild(pause); }
				breakIndex++;
			}
			var button = document.createElement('button'); button.type = 'button'; button.className = 'button vap-booking-time' + (selected === tm.start ? ' is-selected' : ''); button.textContent = tm.start + '–' + tm.end;
			button.addEventListener('click', function () { q('[data-vap-time]').value = tm.start; current.start = tm.start; current.date = date; renderTimeOptions(list, date, breaks); });
			times.appendChild(button);
		});
	}
	function loadTimes(date) {
		times.innerHTML = '<p>' + cfg.labels.loading + '</p>';
		request('appointments/times?' + query() + '&date=' + encodeURIComponent(date)).then(function (data) { renderTimeOptions(data.times || [], date, data.breaks || []); });
	}
	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-vap-booking-edit]');
		if (!button) return;
		event.preventDefault();
		current = JSON.parse(button.getAttribute('data-vap-booking-edit'));
		q('[data-vap-title]').textContent = titleLabel + ' #' + current.id;
		q('[data-vap-id]').value = current.id; q('[data-vap-nonce]').value = current.nonce;
		q('[data-vap-date]').value = current.date; q('[data-vap-time]').value = current.start;
		q('[data-vap-name]').value = current.name; q('[data-vap-lastname]').value = current.lastname;
		q('[data-vap-email]').value = current.email; q('[data-vap-phone]').value = current.phone; q('[data-vap-note]').value = current.note;
		populateCustomFields(current.custom_fields);
		resetLink();
		provider.innerHTML = '';
		Object.keys(current.providers).forEach(function (id) { var option = document.createElement('option'); option.value = id; option.textContent = current.providers[id]; option.selected = Number(id) === Number(current.provider); provider.appendChild(option); });
		month = new Date(current.date + 'T00:00:00'); month = new Date(month.getFullYear(), month.getMonth(), 1);
		loadMonth(); loadTimes(current.date); dialog.showModal();
	});
	provider.addEventListener('change', function () { q('[data-vap-time]').value = ''; current.provider = Number(provider.value); current.date = ''; current.start = ''; days = {}; month = new Date(new Date().getFullYear(), new Date().getMonth(), 1); loadMonth(); times.innerHTML = '<p>' + cfg.labels.chooseDate + '</p>'; });
	q('[data-vap-close]').addEventListener('click', function () { dialog.close(); });
	q('[data-vap-add-field]').addEventListener('click', function () { addCustomField(); });
	dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
	form.addEventListener('submit', function (event) { serializeCustomFields(); if (!q('[data-vap-date]').value || !q('[data-vap-time]').value) { event.preventDefault(); times.setAttribute('aria-live', 'polite'); times.appendChild(document.createTextNode(cfg.labels.chooseTime)); } });
})();
