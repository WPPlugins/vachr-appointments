(function () {
	'use strict';
	var cfg = window.VAPCustomersAdmin;
	var table = document.querySelector('[data-vap-contact-windows]');
	if (!cfg || !table) return;
	var list = table.querySelector('[data-vap-contact-window-list]');
	var addButton = document.querySelector('[data-vap-add-contact-window]');
	var nextIndex = parseInt(table.dataset.nextIndex || '0', 10);

	function addWindow() {
		var index = nextIndex++;
		var row = document.createElement('tr');
		var dayCell = document.createElement('td');
		var day = document.createElement('select');
		day.name = 'contact_windows[' + index + '][weekday]';
		Object.keys(cfg.weekdays).forEach(function (number) {
			var option = document.createElement('option');
			option.value = number;
			option.textContent = cfg.weekdays[number];
			day.appendChild(option);
		});
		dayCell.appendChild(day);
		row.appendChild(dayCell);

		['start', 'end'].forEach(function (part) {
			var cell = document.createElement('td');
			var time = document.createElement('input');
			time.type = 'time';
			time.name = 'contact_windows[' + index + '][' + part + ']';
			time.required = true;
			cell.appendChild(time);
			row.appendChild(cell);
		});

		var removeCell = document.createElement('td');
		var remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button-link-delete';
		remove.textContent = cfg.labels.remove;
		remove.addEventListener('click', function () { row.remove(); });
		removeCell.appendChild(remove);
		row.appendChild(removeCell);
		list.appendChild(row);
	}

	addButton.addEventListener('click', addWindow);
	list.addEventListener('click', function (event) {
		var button = event.target.closest('[data-vap-remove-contact-window]');
		if (button) button.closest('tr').remove();
	});
})();
