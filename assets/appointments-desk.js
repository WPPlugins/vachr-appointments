(function () {
	'use strict';

	var PX = 1.2; // pixels per minute of the calendar

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text !== undefined) n.textContent = text;
		return n;
	}

	function pad(n) { return String(n).padStart(2, '0'); }
	function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function parse(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
	function hm(m) { return pad(Math.floor(m / 60)) + ':' + pad(m % 60); }

	function init(root) {
		var cfg = JSON.parse(root.getAttribute('data-config'));
		var T = cfg.i18n;
		var fmtDay = new Intl.DateTimeFormat(cfg.locale, { weekday: 'short', day: 'numeric', month: 'numeric' });
		var fmtFull = new Intl.DateTimeFormat(cfg.locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
		var fmtMonth = new Intl.DateTimeFormat(cfg.locale, { month: 'long', year: 'numeric' });
		var fmtRange = new Intl.DateTimeFormat(cfg.locale, { day: 'numeric', month: 'long', year: 'numeric' });
		var state = { provider: cfg.providers[0], service: cfg.providers[0].services[0], view: 'day', date: new Date(), data: null, modal: false, seq: 0 };

		function dayOf(d) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()); }
		function addDays(d, n) { return new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); }

		/** First day and number of days loaded for the current view. */
		function range() {
			var d = dayOf(state.date);
			if (state.view === 'day') return { start: d, days: 1 };
			if (state.view === 'week') return { start: weekStartOf(d), days: 7 };
			var first = new Date(d.getFullYear(), d.getMonth(), 1);
			var start = weekStartOf(first);
			var last = new Date(d.getFullYear(), d.getMonth() + 1, 0);
			var weeks = Math.ceil((Math.round((last - start) / 86400000) + 1) / 7);
			return { start: start, days: weeks * 7 };
		}

		function weekStartOf(d) {
			var diff = (d.getDay() - cfg.weekStart + 7) % 7;
			return new Date(d.getFullYear(), d.getMonth(), d.getDate() - diff);
		}

		function money(amount, currency) {
			try { return new Intl.NumberFormat(cfg.locale, { style: 'currency', currency: currency }).format(amount); }
			catch (e) { return amount + ' ' + currency; }
		}

		function call(path, opts) {
			opts = opts || {};
			opts.headers = Object.assign({}, opts.headers || {});
			opts.headers[cfg.header] = cfg.token;
			opts.cache = 'no-store';
			return fetch(cfg.restUrl + path, opts).then(function (r) {
				return r.json().then(function (body) { return { ok: r.ok, status: r.status, body: body }; });
			});
		}

		/* ---------- layout ---------- */
		var bar = el('div', 'vachr-desk-bar');
		var info = el('p', 'vachr-desk-hint', T.hint);
		var flash = el('div', 'vachr-desk-flash');
		flash.setAttribute('role', 'status');
		var scroller = el('div', 'vachr-desk-scroll');
		root.appendChild(bar);
		root.appendChild(info);
		root.appendChild(flash);
		root.appendChild(scroller);

		function select(label, options, value, onChange) {
			var wrap = el('label', 'vachr-desk-field');
			wrap.appendChild(el('span', '', label));
			var s = el('select');
			options.forEach(function (o) {
				var opt = el('option', '', o.label);
				opt.value = o.value;
				if (String(o.value) === String(value)) opt.selected = true;
				s.appendChild(opt);
			});
			s.addEventListener('change', function () { onChange(s.value); });
			wrap.appendChild(s);
			return wrap;
		}

		var rangeLabel = el('strong', 'vachr-desk-range');
		var delayBtn = null;
		var cancelDaysBtn = null;

		function updateDelayBtn() {
			if (!delayBtn) return;
			var d = state.data && state.data.delay;
			delayBtn.textContent = d && d.minutes > 0 ? T.delayActive.replace('%d', d.minutes) : T.delay;
			delayBtn.classList.toggle('is-active', !!(d && d.minutes > 0));
		}

		function renderBar() {
			bar.innerHTML = '';
			if (cfg.providers.length > 1) {
				bar.appendChild(select(T.provider, cfg.providers.map(function (p) { return { value: p.id, label: p.name }; }), state.provider.id, function (v) {
					state.provider = cfg.providers.filter(function (p) { return String(p.id) === v; })[0];
					state.service = state.provider.services[0];
					renderBar();
					load();
				}));
			}
			if (state.provider.services.length > 1) {
				bar.appendChild(select(T.service, state.provider.services.map(function (s) { return { value: s.id, label: s.label + ' (' + s.duration + ' ' + T.minutes + ')' }; }), state.service.id, function (v) {
					state.service = state.provider.services.filter(function (s) { return String(s.id) === v; })[0];
					load();
				}));
			}
			var views = el('div', 'vachr-desk-nav vachr-desk-views');
			[['day', T.viewDay], ['week', T.viewWeek], ['month', T.viewMonth]].forEach(function (v) {
				var btn = el('button', 'vachr-desk-btn' + (state.view === v[0] ? ' vachr-desk-btn--primary' : ''), v[1]);
				btn.type = 'button';
				btn.setAttribute('aria-pressed', state.view === v[0] ? 'true' : 'false');
				btn.addEventListener('click', function () { state.view = v[0]; renderBar(); load(); });
				views.appendChild(btn);
			});
			bar.appendChild(views);
			var nav = el('div', 'vachr-desk-nav');
			var labels = { day: [T.prevDay, T.nextDay], week: [T.prev, T.next], month: [T.prevMonth, T.nextMonth] }[state.view];
			function shift(dir) {
				var d = dayOf(state.date);
				state.date = state.view === 'day' ? addDays(d, dir) : state.view === 'week' ? addDays(d, 7 * dir) : new Date(d.getFullYear(), d.getMonth() + dir, 1);
				renderBar(); load();
			}
			var prev = el('button', 'vachr-desk-btn', '‹');
			prev.type = 'button'; prev.title = labels[0]; prev.setAttribute('aria-label', labels[0]);
			prev.addEventListener('click', function () { shift(-1); });
			var todayBtn = el('button', 'vachr-desk-btn', T.today);
			todayBtn.type = 'button';
			todayBtn.addEventListener('click', function () { state.date = new Date(); renderBar(); load(); });
			var next = el('button', 'vachr-desk-btn', '›');
			next.type = 'button'; next.title = labels[1]; next.setAttribute('aria-label', labels[1]);
			next.addEventListener('click', function () { shift(1); });
			nav.appendChild(prev); nav.appendChild(todayBtn); nav.appendChild(next);
			bar.appendChild(nav);
			var picker = el('input');
			picker.type = 'date';
			picker.value = ymd(state.date);
			picker.addEventListener('change', function () {
				if (!picker.value) return;
				state.date = parse(picker.value);
				renderBar(); load();
			});
			var pickWrap = el('label', 'vachr-desk-field');
			pickWrap.appendChild(el('span', '', T.date));
			pickWrap.appendChild(picker);
			bar.appendChild(pickWrap);
			delayBtn = el('button', 'vachr-desk-btn vachr-desk-btn--delay');
			delayBtn.type = 'button';
			delayBtn.addEventListener('click', openDelay);
			bar.appendChild(delayBtn);
			updateDelayBtn();
			cancelDaysBtn = el('button', 'vachr-desk-btn vachr-desk-btn--danger vachr-desk-btn--bar');
			cancelDaysBtn.type = 'button';
			cancelDaysBtn.addEventListener('click', openCancelDays);
			bar.appendChild(cancelDaysBtn);
			updateCancelDaysBtn();
			updateRange();
			bar.appendChild(rangeLabel);
		}

		function updateRange() {
			var r = range();
			if (state.view === 'day') rangeLabel.textContent = fmtFull.format(r.start);
			else if (state.view === 'month') rangeLabel.textContent = fmtMonth.format(state.date);
			else rangeLabel.textContent = fmtRange.format(r.start) + ' – ' + fmtRange.format(addDays(r.start, 6));
		}

		/* ---------- calendar ---------- */
		function bounds(days) {
			var lo = 8 * 60, hi = 18 * 60;
			days.forEach(function (d) {
				d.free.concat(d.sequence_override || []).forEach(function (s) {
					lo = Math.min(lo, s);
					hi = Math.max(hi, s + state.data.duration);
				});
				d.bookings.forEach(function (b) { lo = Math.min(lo, b.start); hi = Math.max(hi, b.end); });
			});
			return [Math.floor(lo / 60) * 60, Math.min(1440, Math.ceil(hi / 60) * 60)];
		}

		function render() {
			scroller.innerHTML = '';
			if (state.view === 'day') return renderDay();
			if (state.view === 'month') return renderMonth();
			renderWeek();
		}

		function bookingLine(bk) {
			var status = bk.status === 'awaiting_provider' ? T.awaiting : bk.status === 'pending' ? T.pending : bk.status === 'restore_pending' ? T.restorePending : '';
			return [bk.name || T.walkIn, bk.phone, status, bk.paid ? T.paid : (bk.partially_paid ? T.partiallyPaid : '')].filter(Boolean).join(' · ');
		}

		function renderDay() {
			var day = state.data.days[0];
			var list = el('div', 'vachr-desk-daylist');
			if (!day.free.length && !(day.sequence_override || []).length && !day.bookings.length) list.appendChild(el('p', 'vachr-desk-loading', T.noWork));
			else {
				if (!day.bookings.length) list.appendChild(el('p', 'vachr-desk-loading', T.noBookings));
				day.bookings.forEach(function (bk) {
					var row = el('button', 'vachr-desk-daybooking status-' + bk.status + (bk.overtime ? ' is-overtime' : ''));
					row.type = 'button';
					row.appendChild(el('strong', '', hm(bk.start) + '–' + hm(bk.end)));
					var body = el('span', 'vachr-desk-daybody');
					body.appendChild(el('b', '', bk.service || ''));
					body.appendChild(el('span', '', bookingLine(bk)));
					if (bk.note) body.appendChild(el('span', 'vachr-desk-note', bk.note));
					row.appendChild(body);
					row.addEventListener('click', function () { openDetail(day.date, bk); });
					list.appendChild(row);
				});
				if (day.free.length) {
					list.appendChild(el('h4', 'vachr-desk-subhead', T.freeTimes));
					var chips = el('div', 'vachr-desk-chips');
					day.free.forEach(function (s) {
						var chip = el('button', 'vachr-desk-chip', hm(s));
						chip.type = 'button';
						chip.title = T.free + ' ' + hm(s) + '–' + hm(s + state.data.duration);
						chip.addEventListener('click', function () { openModal(day.date, s); });
						chips.appendChild(chip);
					});
					list.appendChild(chips);
				}
				if ((day.sequence_override || []).length) {
					list.appendChild(el('h4', 'vachr-desk-subhead', T.overrideTimes));
					var overrideChips = el('div', 'vachr-desk-chips');
					day.sequence_override.forEach(function (s) {
						var chip = el('button', 'vachr-desk-chip vachr-desk-chip--override', hm(s) + ' ⚠');
						chip.type = 'button'; chip.title = T.overrideWarning;
						chip.addEventListener('click', function () { openModal(day.date, s, true); });
						overrideChips.appendChild(chip);
					});
					list.appendChild(overrideChips);
				}
			}
			scroller.appendChild(list);
		}

		function renderMonth() {
			var grid = el('div', 'vachr-desk-month');
			var todayKey = ymd(new Date()), month = state.date.getMonth();
			var wd = new Intl.DateTimeFormat(cfg.locale, { weekday: 'short' });
			for (var i = 0; i < 7; i++) grid.appendChild(el('div', 'vachr-desk-mhead', wd.format(parse(state.data.days[i].date))));
			state.data.days.forEach(function (day) {
				var d = parse(day.date);
				var cell = el('button', 'vachr-desk-mday' + (d.getMonth() !== month ? ' is-other' : '') + (day.date === todayKey ? ' is-today' : ''));
				cell.type = 'button';
				cell.appendChild(el('strong', '', String(d.getDate())));
				if (day.bookings.length) cell.appendChild(el('span', 'vachr-desk-count', day.bookings.length + ' ' + T.bookings));
				else if (day.free.length) cell.appendChild(el('span', 'vachr-desk-mfree', T.free));
				else if ((day.sequence_override || []).length) cell.appendChild(el('span', 'vachr-desk-moverride', T.overrideTimes));
				cell.addEventListener('click', function () { state.date = d; state.view = 'day'; renderBar(); load(); });
				grid.appendChild(cell);
			});
			scroller.appendChild(grid);
		}

		function renderWeek() {
			var days = state.data.days;
			var b = bounds(days), lo = b[0], hi = b[1];
			var height = (hi - lo) * PX;
			var todayKey = ymd(new Date());
			var grid = el('div', 'vachr-desk-grid');

			var gutter = el('div', 'vachr-desk-col vachr-desk-gutter');
			gutter.appendChild(el('div', 'vachr-desk-head', ' '));
			var gbody = el('div', 'vachr-desk-body');
			gbody.style.height = height + 'px';
			for (var h = lo; h < hi; h += 60) {
				var lab = el('span', 'vachr-desk-hour', hm(h));
				lab.style.top = ((h - lo) * PX) + 'px';
				gbody.appendChild(lab);
			}
			gutter.appendChild(gbody);
			grid.appendChild(gutter);

			days.forEach(function (day) {
				var col = el('div', 'vachr-desk-col' + (day.date === todayKey ? ' is-today' : ''));
				col.appendChild(el('div', 'vachr-desk-head', fmtDay.format(parse(day.date))));
				var body = el('div', 'vachr-desk-body');
				body.style.height = height + 'px';
				body.style.backgroundSize = '100% ' + (60 * PX) + 'px';

				day.free.forEach(function (s) {
					var zone = el('button', 'vachr-desk-free');
					zone.type = 'button';
					zone.style.top = ((s - lo) * PX) + 'px';
					zone.style.height = Math.max(14, Math.min(state.provider.step, 60) * PX) + 'px';
					zone.appendChild(el('span', '', hm(s)));
					zone.title = T.free + ' ' + hm(s) + '–' + hm(s + state.data.duration);
					zone.addEventListener('click', function () { openModal(day.date, s); });
					body.appendChild(zone);
				});
				(day.sequence_override || []).forEach(function (s) {
					var zone = el('button', 'vachr-desk-free vachr-desk-free--override');
					zone.type = 'button';
					zone.style.top = ((s - lo) * PX) + 'px';
					zone.style.height = Math.max(14, Math.min(state.provider.step, 60) * PX) + 'px';
					zone.appendChild(el('span', '', hm(s) + ' ⚠'));
					zone.title = T.overrideWarning;
					zone.setAttribute('aria-label', hm(s) + ' ' + T.overrideWarning);
					zone.addEventListener('click', function () { openModal(day.date, s, true); });
					body.appendChild(zone);
				});

				day.bookings.forEach(function (bk) {
					var card = el('div', 'vachr-desk-booking status-' + bk.status + (bk.overtime ? ' is-overtime' : ''));
					card.style.top = ((bk.start - lo) * PX) + 'px';
					card.style.height = Math.max(18, (bk.end - bk.start) * PX - 1) + 'px';
					card.appendChild(el('strong', '', hm(bk.start) + ' ' + (bk.service || '')));
					card.appendChild(el('span', '', [bk.name || T.walkIn, bk.phone].filter(Boolean).join(' · ')));
					if (bk.status === 'awaiting_provider') card.appendChild(el('em', '', T.awaiting));
					else if (bk.status === 'pending') card.appendChild(el('em', '', T.pending));
					else if (bk.status === 'restore_pending') card.appendChild(el('em', '', T.restorePending));
					if (bk.note) card.appendChild(el('span', 'vachr-desk-note', bk.note));
					card.title = [hm(bk.start) + '–' + hm(bk.end), bk.service, bk.name || T.walkIn, bk.phone, bk.email, bk.note].filter(Boolean).join('\n');
					card.tabIndex = 0;
					card.addEventListener('click', function () { openDetail(day.date, bk); });
					card.addEventListener('keydown', function (e) { if (e.key === 'Enter') openDetail(day.date, bk); });
					body.appendChild(card);
				});
				col.appendChild(body);
				grid.appendChild(col);
			});
			scroller.appendChild(grid);
		}

		var loadTimer = null;
		function load(silent) {
			var seq = ++state.seq;
			if (!silent) { scroller.innerHTML = ''; scroller.appendChild(el('p', 'vachr-desk-loading', T.loading)); }
			var r = range();
			call('desk/week?provider_id=' + state.provider.id + '&service_id=' + state.service.id + '&start=' + ymd(r.start) + '&days=' + r.days).then(function (res) {
				if (seq !== state.seq) return;
				if (!res.ok) { if (!silent) { scroller.innerHTML = ''; scroller.appendChild(el('p', 'vachr-desk-loading', T.loadError)); } return; }
				state.data = res.body;
				updateDelayBtn();
				updateCancelDaysBtn();
				if (!state.modal) render();
			}).catch(function () {
				if (!silent && seq === state.seq) { scroller.innerHTML = ''; scroller.appendChild(el('p', 'vachr-desk-loading', T.loadError)); }
			});
		}

		/* ---------- quick reservation ---------- */
		function showFlash(text, error) {
			flash.textContent = text;
			flash.className = 'vachr-desk-flash' + (error ? ' is-error' : ' is-ok');
			clearTimeout(showFlash.t);
			showFlash.t = setTimeout(function () { flash.textContent = ''; flash.className = 'vachr-desk-flash'; }, 6000);
		}

		function closeModal(overlay) {
			state.modal = false;
			overlay.remove();
			if (state.data) render();
		}

		function openDetail(date, bk) {
			state.modal = true;
			var overlay = el('div', 'vachr-desk-overlay');
			overlay.setAttribute('style', root.getAttribute('style') || '');
			var box = el('div', 'vachr-desk-modal');
			box.setAttribute('role', 'dialog');
			box.appendChild(el('h3', '', bk.service || T.bookTitle));
			box.appendChild(el('p', 'vachr-desk-when', fmtDay.format(parse(date)) + ' · ' + hm(bk.start) + '–' + hm(bk.end) + ' · ' + state.provider.name));
			var rows = [[T.name.replace(/ \(.*\)$/, ''), bk.name || T.walkIn], [T.phone.replace(/ \(.*\)$/, ''), bk.phone], [T.email.replace(/ \(.*\)$/, ''), bk.email], [T.language, bk.language], [T.note, bk.note]];
			if (bk.price > 0) rows.push([T.price, money(bk.price, bk.currency)]);
			if (bk.status === 'awaiting_provider') rows.push(['', T.awaiting]);
			else if (bk.status === 'pending') rows.push(['', T.pending]);
			else if (bk.status === 'restore_pending') rows.push(['', T.restorePending]);
			if (bk.paid) rows.push(['', T.paid]);
			else if (bk.partially_paid) rows.push(['', T.partiallyPaid]);
			if (bk.overtime) rows.push(['', T.overtime]);
			rows.forEach(function (r) {
				if (!r[1]) return;
				var p = el('p', 'vachr-desk-row');
				if (r[0]) p.appendChild(el('strong', '', r[0] + ': '));
				p.appendChild(document.createTextNode(r[1]));
				box.appendChild(p);
			});
			function showVisitCard() {
			var visit = el('section', 'vachr-desk-visit');
			visit.appendChild(el('h4', '', T.visitCard));
			var visitBody = el('div', '', T.loading);
			visit.appendChild(visitBody);
			box.appendChild(visit);
			call('desk/visit?id=' + bk.id).then(function (res) {
				if (!res.ok || !res.body) { visitBody.textContent = T.errors.generic; return; }
				visitBody.textContent = '';
				if (res.body.sections.attendance) visitBody.appendChild(el('p', 'vachr-desk-hint', T.visitHint));
				function rating(label, options, value) {
					var wrap = el('fieldset', 'vachr-desk-rating');
					wrap.appendChild(el('legend', '', label));
					var group = el('div', 'vachr-desk-rating-options');
					group.setAttribute('role', 'group'); group.setAttribute('aria-label', label);
					var current = value || '', buttons = [];
					Object.keys(options).forEach(function (key) {
						var button = el('button', 'vachr-desk-rating-button rating-' + (key || 'unset'), options[key]);
						button.type = 'button'; button.setAttribute('aria-pressed', key === current ? 'true' : 'false');
						button.addEventListener('click', function () {
							current = key;
							buttons.forEach(function (item) { item.button.setAttribute('aria-pressed', item.key === current ? 'true' : 'false'); });
						});
						buttons.push({ button: button, key: key }); group.appendChild(button);
					});
					wrap.appendChild(group); visitBody.appendChild(wrap);
					return function () { return current; };
				}
				var sections = res.body.sections;
				var attendance = sections.attendance ? rating(T.attendance, T.attendanceOptions, res.body.attendance) : null;
				var customer = res.body.customer, cooperation, reliability;
				if (customer) {
					if (customer.external_id) visitBody.appendChild(el('p', 'vachr-desk-row', T.externalId + ': ' + customer.external_id));
					if (sections.cooperation) cooperation = rating(T.cooperation, T.cooperationOptions, customer.cooperation);
					if (sections.reliability) reliability = rating(T.reliability, T.reliabilityOptions, customer.reliability);
				} else visitBody.appendChild(el('p', 'vachr-desk-hint', T.visitNoCustomer));
				var visitNote = null;
				if (sections.visit_note) {
				var noteWrap = el('label', 'vachr-desk-field vachr-desk-field--block');
				noteWrap.appendChild(el('span', '', T.visitNote));
				visitNote = el('textarea'); visitNote.rows = 3; visitNote.maxLength = 4000; visitNote.value = res.body.visit_note || '';
				noteWrap.appendChild(visitNote); visitBody.appendChild(noteWrap);
				visitBody.appendChild(el('p', 'vachr-desk-hint', T.visitNoteHint));
				}
				if (!attendance && !cooperation && !reliability && !visitNote) return;
				var feedback = el('p', 'vachr-desk-visit-feedback'); feedback.setAttribute('role', 'status');
				var saveVisit = el('button', 'vachr-desk-btn', T.visitSave); saveVisit.type = 'button';
				saveVisit.addEventListener('click', function () {
					saveVisit.disabled = true; feedback.textContent = '';
					var values = { customer_id: customer ? customer.id : 0 };
					if (attendance) values.attendance = attendance();
					if (cooperation) values.cooperation = cooperation();
					if (reliability) values.reliability = reliability();
					if (visitNote) values.visit_note = visitNote.value;
					call('desk/visit?id=' + bk.id, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(values) }).then(function (result) {
						feedback.textContent = result.ok && result.body && result.body.ok ? T.visitSaved : T.errors.generic;
						saveVisit.disabled = false;
					}).catch(function () { feedback.textContent = T.errors.generic; saveVisit.disabled = false; });
				});
				visitBody.appendChild(saveVisit); visitBody.appendChild(feedback);
			}).catch(function () { visitBody.textContent = T.errors.generic; });
			}
			if (cfg.visitCard) showVisitCard();
			var actions = el('div', 'vachr-desk-actions');
			var close = el('button', 'vachr-desk-btn vachr-desk-btn--primary', T.close);
			close.type = 'button';
			close.addEventListener('click', function () { closeModal(overlay); });
			var derr = el('p', 'vachr-desk-error');
			derr.setAttribute('role', 'alert');
			box.appendChild(derr);
			var mustCancel = bk.paid || bk.partially_paid || bk.cancel_only;
			var danger = el('button', 'vachr-desk-btn vachr-desk-btn--danger', mustCancel ? T.cancelBooking : T.delete);
			danger.type = 'button';
			danger.addEventListener('click', function () {
				if (!window.confirm(bk.paid ? T.confirmCancel : (mustCancel ? T.confirmCancelDeposit : T.confirmDelete))) return;
				danger.disabled = true;
				derr.textContent = '';
				call('desk/' + (mustCancel ? 'cancel' : 'delete') + '?id=' + bk.id, { method: 'POST' }).then(function (res) {
					if (res.ok && res.body && res.body.ok) { closeModal(overlay); load(true); return; }
					derr.textContent = T.errors[res.body && res.body.error] || T.errors.generic;
					danger.disabled = false;
				}).catch(function () { derr.textContent = T.errors.generic; danger.disabled = false; });
			});
			var edit = el('button', 'vachr-desk-btn', T.edit);
			edit.type = 'button';
			edit.addEventListener('click', function () { closeModal(overlay); openEdit(date, bk); });
			actions.appendChild(danger);
			actions.appendChild(edit);
			actions.appendChild(close);
			box.appendChild(actions);
			overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
			overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
			overlay.appendChild(box);
			document.body.appendChild(overlay);
			close.focus();
		}

		function openEdit(date, bk) {
			state.modal = true;
			var overlay = el('div', 'vachr-desk-overlay');
			overlay.setAttribute('style', root.getAttribute('style') || '');
			var form = el('form', 'vachr-desk-modal');
			form.setAttribute('role', 'dialog');
			form.appendChild(el('h3', '', T.editTitle));
			form.appendChild(el('p', 'vachr-desk-when', fmtDay.format(parse(date)) + ' · ' + hm(bk.start) + '–' + hm(bk.end) + ' · ' + state.provider.name));
			function field(label, input, value, max) {
				var w = el('label', 'vachr-desk-field vachr-desk-field--block');
				w.appendChild(el('span', '', label));
				input.value = value || '';
				input.maxLength = max;
				w.appendChild(input);
				form.appendChild(w);
				return input;
			}
			// Service and time: only the times that are really free (for the chosen service) can be picked.
			var services = state.provider.services.slice();
			if (!services.some(function (s) { return s.id === bk.service_id; })) services.unshift({ id: bk.service_id, label: bk.service, duration: bk.end - bk.start });
			var service = field(T.service, el('select'), '', 0);
			services.forEach(function (s) { var o = el('option', '', s.label + ' (' + s.duration + ' ' + T.minutes + ')'); o.value = s.id; service.appendChild(o); });
			service.value = bk.service_id;
			var dateInput = field(T.date, el('input'), date, 10);
			dateInput.type = 'date'; dateInput.required = true;
			var time = field(T.time, el('select'), '', 0);
			var slotSeq = 0;
			function loadSlots(keep) {
				var seq = ++slotSeq;
				time.disabled = true;
				submit.disabled = true;
				call('desk/slots?id=' + bk.id + '&service_id=' + service.value + '&date=' + encodeURIComponent(dateInput.value)).then(function (res) {
					if (seq !== slotSeq) return;
					var free = res.ok && res.body && res.body.free ? res.body.free : [];
					time.innerHTML = '';
					free.forEach(function (m) { var o = el('option', '', hm(m)); o.value = hm(m); time.appendChild(o); });
					if (!free.length) { var none = el('option', '', T.noFree); none.value = ''; time.appendChild(none); }
					if (keep && free.indexOf(keep) !== -1) time.value = hm(keep);
					time.disabled = !free.length;
					submit.disabled = !free.length && !(manual && manual.checked);
				}).catch(function () { if (seq === slotSeq) { err.textContent = T.errors.generic; } });
			}
			// Exact time typed by hand instead of one of the free slots.
			var manualLabel = el('label', 'vachr-desk-check');
			var manual = el('input');
			manual.type = 'checkbox';
			manualLabel.appendChild(manual);
			manualLabel.appendChild(el('span', '', ' ' + T.manualTime));
			form.appendChild(manualLabel);
			var manualTime = field(T.time, el('input'), hm(bk.start), 5);
			manualTime.type = 'time';
			function showManual() {
				// display is set directly: the .vachr-desk-field class (display: flex) overrides the hidden attribute.
				manualTime.parentNode.style.display = manual.checked ? '' : 'none';
				time.parentNode.style.display = manual.checked ? 'none' : '';
				submit.disabled = manual.checked ? false : !time.value;
			}
			manual.addEventListener('change', showManual);
			service.addEventListener('change', function () { loadSlots(0); });
			dateInput.addEventListener('change', function () { if (dateInput.value) loadSlots(0); });
			var first = field(T.firstName, el('input'), bk.first, 190);
			first.type = 'text'; first.autocomplete = 'off';
			var last = field(T.lastName, el('input'), bk.last, 190);
			last.type = 'text'; last.autocomplete = 'off';
			var email = field(T.email.replace(/ \(.*\)$/, ''), el('input'), bk.email, 190);
			email.type = 'email'; email.autocomplete = 'off';
			var phone = field(T.phone.replace(/ \(.*\)$/, ''), el('input'), bk.phone, 64);
			phone.type = 'tel'; phone.autocomplete = 'off';
			var note = field(T.note, el('textarea'), bk.note, 2000);
			note.rows = 3;
			var notifyLabel = el('label', 'vachr-desk-check');
			var notify = el('input');
			notify.type = 'checkbox'; notify.checked = true;
			notifyLabel.appendChild(notify);
			notifyLabel.appendChild(el('span', '', ' ' + T.notifyCustomer));
			form.appendChild(notifyLabel);
			var err = el('p', 'vachr-desk-error');
			err.setAttribute('role', 'alert');
			form.appendChild(err);
			var actions = el('div', 'vachr-desk-actions');
			var cancel = el('button', 'vachr-desk-btn', T.cancel);
			cancel.type = 'button';
			cancel.addEventListener('click', function () { closeModal(overlay); });
			var submit = el('button', 'vachr-desk-btn vachr-desk-btn--primary', T.save);
			submit.type = 'submit';
			showManual();
			actions.appendChild(cancel); actions.appendChild(submit);
			form.appendChild(actions);
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				submit.disabled = true;
				err.textContent = '';
				call('desk/update?id=' + bk.id, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ service_id: +service.value, date: dateInput.value, start: manual.checked ? manualTime.value : time.value, manual: manual.checked, first: first.value, last: last.value, email: email.value, phone: phone.value, note: note.value, notify: notify.checked })
				}).then(function (res) {
					if (res.ok && res.body && res.body.ok) { closeModal(overlay); showFlash(hm(bk.start) + ' ' + (first.value || T.walkIn) + ' ✓', false); load(true); return; }
					err.textContent = T.errors[res.body && res.body.error] || T.errors.generic;
					submit.disabled = false;
				}).catch(function () { err.textContent = T.errors.generic; submit.disabled = false; });
			});
			overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
			overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
			overlay.appendChild(form);
			document.body.appendChild(overlay);
			loadSlots(bk.start);
			first.focus();
		}

		function openDelay() {
			state.modal = true;
			var current = state.data && state.data.delay ? state.data.delay.minutes : 0;
			var overlay = el('div', 'vachr-desk-overlay');
			overlay.setAttribute('style', root.getAttribute('style') || '');
			var form = el('form', 'vachr-desk-modal');
			form.setAttribute('role', 'dialog');
			form.appendChild(el('h3', '', T.delayTitle + ' – ' + state.provider.name));
			form.appendChild(el('p', 'vachr-desk-what', T.delayHint));

			var quick = el('div', 'vachr-desk-chips');
			var minutes = el('input');
			minutes.type = 'number'; minutes.min = '0'; minutes.max = '240'; minutes.step = '1'; minutes.required = true;
			minutes.value = current || '';
			[5, 10, 15, 20, 30, 45, 60].forEach(function (m) {
				var b = el('button', 'vachr-desk-chip', '+' + m);
				b.type = 'button';
				b.addEventListener('click', function () { minutes.value = m; });
				quick.appendChild(b);
			});
			form.appendChild(quick);
			var w = el('label', 'vachr-desk-field vachr-desk-field--block');
			w.appendChild(el('span', '', T.delayMinutes));
			w.appendChild(minutes);
			form.appendChild(w);

			var count = el('select');
			[[0, T.delayAll], [1, '1'], [2, '2'], [3, '3'], [4, '4'], [5, '5']].forEach(function (c) { var o = el('option', '', c[1]); o.value = c[0]; count.appendChild(o); });
			var cw = el('label', 'vachr-desk-field vachr-desk-field--block');
			cw.appendChild(el('span', '', T.delayNotify));
			cw.appendChild(count);
			form.appendChild(cw);

			var mailLabel = el('label', 'vachr-desk-check');
			var mail = el('input');
			mail.type = 'checkbox'; mail.checked = true;
			mailLabel.appendChild(mail);
			mailLabel.appendChild(el('span', '', ' ' + T.delaySend));
			form.appendChild(mailLabel);

			var err = el('p', 'vachr-desk-error');
			err.setAttribute('role', 'alert');
			form.appendChild(err);
			var actions = el('div', 'vachr-desk-actions');
			var clear = el('button', 'vachr-desk-btn vachr-desk-btn--danger', T.delayClear);
			clear.type = 'button';
			clear.hidden = !current;
			var cancel = el('button', 'vachr-desk-btn', T.cancel);
			cancel.type = 'button';
			cancel.addEventListener('click', function () { closeModal(overlay); });
			var submit = el('button', 'vachr-desk-btn vachr-desk-btn--primary', T.delaySet);
			submit.type = 'submit';
			actions.appendChild(clear); actions.appendChild(cancel); actions.appendChild(submit);
			form.appendChild(actions);

			function send(value) {
				submit.disabled = true; clear.disabled = true;
				err.textContent = '';
				call('desk/delay', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ provider_id: state.provider.id, minutes: value, count: +count.value, email: mail.checked, language: cfg.language })
				}).then(function (res) {
					if (res.ok && res.body && res.body.ok) {
						closeModal(overlay);
						var msg = value > 0 ? [T.delaySaved.replace('%d', value)] : [T.delayCleared];
						if (value > 0) {
							msg.push(T.delayAffected.replace('%d', res.body.affected));
							if (mail.checked) msg.push(T.delayEmailed.replace('%d', res.body.emailed));
							if (res.body.no_email) msg.push(T.delayNoEmail.replace('%d', res.body.no_email));
						}
						showFlash(msg.join(' '), false);
						load(true);
						return;
					}
					err.textContent = T.errors[res.body && res.body.error] || T.errors.generic;
					submit.disabled = false; clear.disabled = false;
				}).catch(function () { err.textContent = T.errors.generic; submit.disabled = false; clear.disabled = false; });
			}
			clear.addEventListener('click', function () { send(0); });
			form.addEventListener('submit', function (e) { e.preventDefault(); send(Math.max(0, Math.min(240, parseInt(minutes.value, 10) || 0))); });
			overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
			overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
			overlay.appendChild(form);
			document.body.appendChild(overlay);
			minutes.focus();
		}

		/** Closed ranges that contain the day shown in the day view (none in the week and month view). */
		function closedForDay() {
			if (state.view !== 'day' || !state.data || !state.data.closed) return [];
			var d = ymd(state.date);
			return state.data.closed.filter(function (c) { return c.from <= d && d <= c.to; });
		}

		function updateCancelDaysBtn() {
			if (!cancelDaysBtn) return;
			cancelDaysBtn.textContent = closedForDay().length ? T.reopenDay : T.cancelDays;
		}

		function openCancelDays() {
			state.modal = true;
			var overlay = el('div', 'vachr-desk-overlay');
			overlay.setAttribute('style', root.getAttribute('style') || '');
			var form = el('form', 'vachr-desk-modal');
			form.setAttribute('role', 'dialog');
			var reopenOnly = closedForDay().length > 0;
			form.appendChild(el('h3', '', (reopenOnly ? T.reopenDay : T.cancelDaysTitle) + ' – ' + state.provider.name));
			if (!reopenOnly) {
				form.appendChild(el('p', 'vachr-desk-what', T.cancelDaysHint));
				form.appendChild(el('p', 'vachr-desk-what', T.cancelClosed));
			}
			var err = el('p', 'vachr-desk-error');
			err.setAttribute('role', 'alert');

			var closedList = reopenOnly ? closedForDay() : (state.data && state.data.closed ? state.data.closed : []);
			var offerBox = null, offerHours = null;
			if (closedList.length) {
				if (!reopenOnly) form.appendChild(el('h4', '', T.closedTitle));
				var offerLabel = el('label', 'vachr-desk-check');
				offerBox = el('input');
				offerBox.type = 'checkbox'; offerBox.checked = true;
				offerLabel.appendChild(offerBox);
				offerLabel.appendChild(el('span', '', ' ' + T.closedOffer));
				form.appendChild(offerLabel);
				var hoursWrap = el('label', 'vachr-desk-field vachr-desk-field--block');
				hoursWrap.appendChild(el('span', '', T.closedOfferHours));
				offerHours = el('input');
				offerHours.type = 'number'; offerHours.min = '1'; offerHours.max = '720'; offerHours.value = '24';
				hoursWrap.appendChild(offerHours);
				form.appendChild(hoursWrap);
				offerBox.addEventListener('change', function () { hoursWrap.hidden = !offerBox.checked; });
				closedList.forEach(function (c) {
					var row = el('div', 'vachr-desk-actions');
					var a = parse(c.from), b = parse(c.to);
					row.appendChild(el('span', '', c.from === c.to ? fmtFull.format(a) : fmtRange.format(a) + ' – ' + fmtRange.format(b)));
					var reopen = el('button', 'vachr-desk-btn', T.closedReopen);
					reopen.type = 'button';
					reopen.addEventListener('click', function () {
						reopen.disabled = true;
						call('desk/reopen', {
							method: 'POST',
							headers: { 'Content-Type': 'application/json' },
							body: JSON.stringify({ provider_id: state.provider.id, line: c.line, offer_hours: offerBox.checked ? Math.max(1, Math.min(720, parseInt(offerHours.value, 10) || 24)) : 0 })
						}).then(function (res) {
							if (res.ok && res.body && res.body.ok) {
								closeModal(overlay);
								showFlash(T.closedReopened + (res.body.offered ? ' ' + T.closedOffered.replace('%d', res.body.offered) : ''), false);
								load(true);
								return;
							}
							reopen.disabled = false;
							err.textContent = T.errors[res.body && res.body.error] || T.errors.generic;
						}).catch(function () { reopen.disabled = false; err.textContent = T.errors.generic; });
					});
					row.appendChild(reopen);
					form.appendChild(row);
				});
			}

			if (reopenOnly) {
				form.appendChild(err);
				var onlyActions = el('div', 'vachr-desk-actions');
				var onlyClose = el('button', 'vachr-desk-btn', T.close);
				onlyClose.type = 'button';
				onlyClose.addEventListener('click', function () { closeModal(overlay); });
				onlyActions.appendChild(onlyClose);
				form.appendChild(onlyActions);
				form.addEventListener('submit', function (e) { e.preventDefault(); });
				overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
				overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
				overlay.appendChild(form);
				document.body.appendChild(overlay);
				onlyClose.focus();
				return;
			}

			var today = ymd(state.view === 'day' ? state.date : new Date());
			function dateField(label, value) {
				var input = el('input');
				input.type = 'date'; input.required = true; input.value = value;
				var wrap = el('label', 'vachr-desk-field vachr-desk-field--block');
				wrap.appendChild(el('span', '', label));
				wrap.appendChild(input);
				form.appendChild(wrap);
				return input;
			}
			var from = dateField(T.cancelFrom, today);
			var to = dateField(T.cancelTo, today);
			from.addEventListener('change', function () { if (!to.value || to.value < from.value) to.value = from.value; });

			var msgWrap = el('label', 'vachr-desk-field vachr-desk-field--block');
			msgWrap.appendChild(el('span', '', T.cancelMessage));
			var msg = el('textarea');
			msg.rows = 3; msg.maxLength = 2000;
			msgWrap.appendChild(msg);
			form.appendChild(msgWrap);

			var mailLabel = el('label', 'vachr-desk-check');
			var mail = el('input');
			mail.type = 'checkbox'; mail.checked = true;
			mailLabel.appendChild(mail);
			mailLabel.appendChild(el('span', '', ' ' + T.cancelSend));
			form.appendChild(mailLabel);

			form.appendChild(err);
			var actions = el('div', 'vachr-desk-actions');
			var close = el('button', 'vachr-desk-btn', T.close);
			close.type = 'button';
			close.addEventListener('click', function () { closeModal(overlay); });
			var submit = el('button', 'vachr-desk-btn vachr-desk-btn--danger', T.cancelSubmit);
			submit.type = 'submit';
			actions.appendChild(close); actions.appendChild(submit);
			form.appendChild(actions);

			form.addEventListener('submit', function (e) {
				e.preventDefault();
				if (!window.confirm(T.cancelConfirm)) return;
				submit.disabled = true;
				err.textContent = '';
				call('desk/cancel-range', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ provider_id: state.provider.id, from: from.value, to: to.value, message: msg.value, email: mail.checked })
				}).then(function (res) {
					if (res.ok && res.body && res.body.ok) {
						closeModal(overlay);
						var out = [T.cancelDone.replace('%d', res.body.cancelled)];
						if (mail.checked) out.push(T.delayEmailed.replace('%d', res.body.emailed));
						if (res.body.no_email) out.push(T.delayNoEmail.replace('%d', res.body.no_email));
						showFlash(out.join(' '), false);
						load(true);
						return;
					}
					err.textContent = T.errors[res.body && res.body.error] || T.errors.generic;
					submit.disabled = false;
				}).catch(function () { err.textContent = T.errors.generic; submit.disabled = false; });
			});
			overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
			overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
			overlay.appendChild(form);
			document.body.appendChild(overlay);
			from.focus();
		}

		function openModal(date, start, needsOverride) {
			state.modal = true;
			var svc = state.service;
			var overlay = el('div', 'vachr-desk-overlay');
			overlay.setAttribute('style', root.getAttribute('style') || '');
			var form = el('form', 'vachr-desk-modal');
			form.setAttribute('role', 'dialog');
			form.appendChild(el('h3', '', T.bookTitle));
			form.appendChild(el('p', 'vachr-desk-when', fmtDay.format(parse(date)) + ' · ' + hm(start) + '–' + hm(start + svc.duration) + ' · ' + state.provider.name));
			form.appendChild(el('p', 'vachr-desk-what', svc.label + ' (' + svc.duration + ' ' + T.minutes + (svc.price > 0 ? ', ' + money(svc.price, svc.currency) : '') + ')'));

			function field(label, input) {
				var w = el('label', 'vachr-desk-field vachr-desk-field--block');
				w.appendChild(el('span', '', label));
				w.appendChild(input);
				form.appendChild(w);
				return input;
			}
			var customerId = 0;
			var search = field(T.contactSearch, el('input'));
			search.type = 'search'; search.maxLength = 100; search.autocomplete = 'off';
			var results = el('select');
			results.size = 4; results.hidden = true;
			results.className = 'vachr-desk-results';
			form.appendChild(results);
			var picked = el('p', 'vachr-desk-what');
			picked.hidden = true;
			var unpick = el('button', 'vachr-desk-btn', '×');
			unpick.type = 'button'; unpick.title = T.contactClear; unpick.setAttribute('aria-label', T.contactClear);
			form.appendChild(picked);
			var name = field(T.name, el('input'));
			name.type = 'text'; name.maxLength = 190; name.autocomplete = 'off';
			var email = field(T.email, el('input'));
			email.type = 'email'; email.maxLength = 190; email.autocomplete = 'off';
			var phone = field(T.phone, el('input'));
			phone.type = 'tel'; phone.maxLength = 64; phone.autocomplete = 'off';
			var notifyLabel = el('label', 'vachr-desk-check');
			var notify = el('input');
			notify.type = 'checkbox'; notify.checked = true;
			notifyLabel.appendChild(notify);
			notifyLabel.appendChild(el('span', '', ' ' + T.notifyCustomer));
			form.appendChild(notifyLabel);

			function setPicked(c) {
				customerId = c ? c.id : 0;
				[name, email, phone].forEach(function (i) { i.readOnly = !!c; });
				if (c) { name.value = c.name; email.value = c.email; phone.value = c.phone; }
				picked.hidden = !c;
				picked.textContent = c ? c.label + ' ' : '';
				if (c) picked.appendChild(unpick);
				results.hidden = true;
				if (c) search.value = '';
			}
			unpick.addEventListener('click', function () { setPicked(null); name.value = ''; email.value = ''; phone.value = ''; search.focus(); });
			var found = [];
			var searchTimer = null;
			search.addEventListener('input', function () {
				clearTimeout(searchTimer);
				var term = search.value.trim();
				if (term.length < 2) { results.hidden = true; return; }
				searchTimer = setTimeout(function () {
					call('desk/customers?q=' + encodeURIComponent(term)).then(function (res) {
						if (search.value.trim() !== term) return;
						found = res.ok && res.body && res.body.customers ? res.body.customers : [];
						results.innerHTML = '';
						found.forEach(function (c, i) { var o = el('option', '', c.label); o.value = i; results.appendChild(o); });
						if (!found.length) { var none = el('option', '', T.contactNone); none.disabled = true; results.appendChild(none); }
						results.hidden = false;
					});
				}, 300);
			});
			results.addEventListener('change', function () { if (found[+results.value]) setPicked(found[+results.value]); });
			var note = field(T.note, el('textarea'));
			note.rows = 2; note.maxLength = 2000;
			var method = null;
			if (svc.price > 0) {
				var methods = svc.methods.length ? svc.methods : ['cash'];
				method = el('select');
				methods.forEach(function (m) { var o = el('option', '', (T.methods[m] || m)); o.value = m; method.appendChild(o); });
				if (methods.indexOf('cash') !== -1) method.value = 'cash';
				if (methods.length > 1) field(T.payment, method);
			}
			var err = el('p', 'vachr-desk-error');
			err.setAttribute('role', 'alert');
			form.appendChild(err);
			var warning = el('div', 'vachr-desk-override-warning');
			warning.hidden = !needsOverride;
			warning.setAttribute('role', 'alert');
			warning.appendChild(el('p', '', T.overrideWarning));
			var confirmLabel = el('label', 'vachr-desk-check');
			var confirmOverride = el('input');
			confirmOverride.type = 'checkbox';
			confirmLabel.appendChild(confirmOverride);
			confirmLabel.appendChild(el('span', '', ' ' + T.overrideConfirm));
			warning.appendChild(confirmLabel);
			form.appendChild(warning);
			var actions = el('div', 'vachr-desk-actions');
			var cancel = el('button', 'vachr-desk-btn', T.cancel);
			cancel.type = 'button';
			cancel.addEventListener('click', function () { closeModal(overlay); });
			var submit = el('button', 'vachr-desk-btn vachr-desk-btn--primary', T.save);
			submit.type = 'submit';
			actions.appendChild(cancel); actions.appendChild(submit);
			form.appendChild(actions);

			form.addEventListener('submit', function (e) {
				e.preventDefault();
				if (needsOverride && !confirmOverride.checked) { confirmOverride.focus(); return; }
				submit.disabled = true;
				submit.textContent = T.saving;
				err.textContent = '';
				call('desk/book', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({
						provider_id: state.provider.id, service_id: svc.id, date: date, start: hm(start),
						name: name.value, email: email.value, phone: phone.value, note: note.value, customer_id: customerId, notify: notify.checked,
						payment_method: method ? method.value : '', currency: svc.currency, language: cfg.language,
						override_sequence: !!needsOverride && confirmOverride.checked
					})
				}).then(function (res) {
					if (res.ok && res.body && res.body.ok) {
						closeModal(overlay);
						showFlash(hm(start) + ' ' + (name.value || T.walkIn) + ' ✓', false);
						load(true);
						return;
					}
					var code = res.body && res.body.error;
					if (code === 'sequence_conflict') {
						needsOverride = true;
						warning.hidden = false;
						confirmOverride.checked = false;
						confirmOverride.focus();
					}
					err.textContent = code === 'sequence_conflict' ? '' : (T.errors[code] || T.errors.generic);
					submit.disabled = false;
					submit.textContent = T.save;
					if (code === 'slot_taken') { closeModal(overlay); showFlash(T.errors.slot_taken, true); load(true); }
				}).catch(function () {
					err.textContent = T.errors.generic;
					submit.disabled = false;
					submit.textContent = T.save;
				});
			});
			overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
			overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(overlay); });
			overlay.appendChild(form);
			document.body.appendChild(overlay);
			name.focus();
		}

		renderBar();
		load();
		// Other staff may book too: refresh quietly once a minute.
		setInterval(function () { if (!state.modal && !document.hidden) load(true); }, 60000);
	}

	document.querySelectorAll('.vachr-desk').forEach(init);
})();
