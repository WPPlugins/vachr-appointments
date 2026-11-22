(function () {
	'use strict';
	document.querySelectorAll('.vachr-appointment-status[data-url]').forEach(function (box) {
		var seconds = parseInt(box.getAttribute('data-refresh'), 10) || 60;
		setInterval(function () {
			if (document.hidden) return;
			fetch(box.getAttribute('data-url'), { cache: 'no-store' })
				.then(function (r) { return r.ok ? r.json() : null; })
				.then(function (data) { if (data && typeof data.html === 'string') box.innerHTML = data.html; })
				.catch(function () {});
		}, seconds * 1000);
	});
})();
