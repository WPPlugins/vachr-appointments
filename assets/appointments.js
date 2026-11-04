(function () {
	'use strict';

	var A = window.VAPAppointments;
	if (!A) return;

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text !== undefined) n.textContent = text;
		return n;
	}

	function api(path, opts) {
		return fetch(A.restUrl + path, opts).then(function (r) {
			return r.json().then(function (body) { return { ok: r.ok, body: body }; });
		});
	}

	function ymd(d) {
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	}

	function init(root) {
		var cfg = JSON.parse(root.getAttribute('data-config'));
		var T = cfg.i18n;
		var app = root.querySelector('.vachr-appointment-app');
		var today = new Date();
		var state = { service: null, provider: null, month: new Date(today.getFullYear(), today.getMonth(), 1), date: '', time: null, days: {}, times: null, waitlist: { on: false, anytime: false, slots: [] } };
		var providerChoiceEnabled = cfg.allowProviderChoice !== false;

		function money(amount, currency) {
			try { return new Intl.NumberFormat(cfg.locale, { style: 'currency', currency: currency }).format(amount); }
			catch (e) { return amount + ' ' + currency; }
		}

		/** Payment methods for a time; a bank transfer needs a bank account for the currency of the time. */
		function paymentMethods(tm) {
			var bank = (cfg.bankCurrencies || {})[tm.provider_id] || [];
			var hasBank = bank.indexOf('*') !== -1 || bank.indexOf(String(tm.currency || '').toUpperCase()) !== -1;
			return (cfg.methods[tm.provider_id] || []).filter(function (m) { return m !== 'bank' || hasBank; });
		}

		var svcBox = el('div', 'vachr-appointment-step');
		var provBox = el('div', 'vachr-appointment-step');
		var calBox = el('div', 'vachr-appointment-step');
		var timeBox = el('div', 'vachr-appointment-step');
		var waitBox = el('div', 'vachr-appointment-step');
		var formBox = el('div', 'vachr-appointment-step');
		[svcBox, provBox, calBox, timeBox, waitBox, formBox].forEach(function (b) { app.appendChild(b); });

		function resetFrom(step) {
			if (step <= 1) { state.provider = null; provBox.innerHTML = ''; }
			if (step <= 2) { state.date = ''; calBox.innerHTML = ''; state.waitlist = { on: false, anytime: false, slots: [] }; waitBox.innerHTML = ''; }
			if (step <= 3) { state.time = null; state.times = null; timeBox.innerHTML = ''; }
			formBox.innerHTML = '';
		}

		function duration(o) { return o.duration + ' ' + T.minutes; }

		function personInitials(person) {
			var parts = String((person && person.name) || '').trim().split(/\s+/).filter(Boolean);
			return parts.slice(0, 2).map(function (part) { return part.charAt(0); }).join('').toUpperCase() || '?';
		}

		function appendAvatar(container, person, sizeClass) {
			var avatar = el('span', 'vachr-appointment-avatar ' + (sizeClass || ''));
			if (person && person.photo) {
				var image = el('img');
				image.src = person.photo;
				image.alt = '';
				image.loading = 'lazy';
				image.addEventListener('error', function () { avatar.classList.add('is-missing'); image.remove(); });
				avatar.appendChild(image);
			}
			avatar.appendChild(el('span', 'vachr-appointment-avatar__initials', personInitials(person)));
			container.appendChild(avatar);
			return avatar;
		}

		function buildProviderCard(person) {
			if (!person || !person.name) return null;
			var card = el('span', 'vachr-appointment-provider-card');
			if (person.photo) {
				var big = document.createElement('img');
				big.src = person.photo;
				big.alt = '';
				big.addEventListener('error', function () { big.remove(); });
				card.appendChild(big);
			}
			card.appendChild(el('strong', 'vachr-appointment-provider-card__name', person.name));
			if (person.link) {
				var anchor = el('a', 'vachr-appointment-provider-card__link', person.link.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, ''));
				anchor.href = person.link;
				anchor.target = '_blank';
				anchor.rel = 'noopener noreferrer';
				card.appendChild(anchor);
			}
			return card;
		}

		function timeProviders(tm) {
			if (Array.isArray(tm.providers) && tm.providers.length) return tm.providers;
			return [{ provider_id: tm.provider_id, end: tm.end, duration: tm.duration, currency: tm.currency, price: tm.price, base_price: tm.base_price, overtime_fee: tm.overtime_fee, overtime: tm.overtime, available: tm.available !== false }];
		}

		function appendOvertimePrice(button, slot) {
			button.classList.add('is-overtime');
			var overtimeTooltip = slot.overtime_fee > 0 ? T.overtimeApprovalPaid.replace('%s', money(slot.overtime_fee, slot.currency)) : T.overtimeApproval;
			button.dataset.infoTooltip = overtimeTooltip;
			button.setAttribute('aria-description', overtimeTooltip);
			var overtimeLabel = el('small', 'vachr-appointment-overtime-label');
			var clockIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			clockIcon.setAttribute('viewBox', '0 0 16 16');
			clockIcon.setAttribute('aria-hidden', 'true');
			clockIcon.classList.add('vachr-appointment-overtime-icon');
			var clockFace = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
			clockFace.setAttribute('cx', '8');
			clockFace.setAttribute('cy', '8');
			clockFace.setAttribute('r', '6');
			clockFace.setAttribute('fill', 'none');
			clockFace.setAttribute('stroke', 'currentColor');
			clockFace.setAttribute('stroke-width', '1.5');
			clockIcon.appendChild(clockFace);
			var clockHands = document.createElementNS('http://www.w3.org/2000/svg', 'path');
			clockHands.setAttribute('d', 'M8 4.5V8l2.5 1.5');
			clockHands.setAttribute('fill', 'none');
			clockHands.setAttribute('stroke', 'currentColor');
			clockHands.setAttribute('stroke-width', '1.5');
			clockHands.setAttribute('stroke-linecap', 'round');
			clockIcon.appendChild(clockHands);
			overtimeLabel.appendChild(clockIcon);
			overtimeLabel.appendChild(document.createTextNode(T.overtime));
			button.appendChild(overtimeLabel);
			if (slot.overtime_fee > 0) button.appendChild(el('small', 'vachr-appointment-overtime-price', T.overtimeSurcharge + ': +' + money(slot.overtime_fee, slot.currency)));
			if (slot.price > 0) button.appendChild(el('small', 'vachr-appointment-overtime-price', T.total + ': ' + money(slot.price, slot.currency)));
		}

		function renderServices() {
			svcBox.innerHTML = '';
			svcBox.appendChild(el('h4', '', T.pickService));
			var list = el('div', 'vachr-appointment-choices');
			cfg.services.forEach(function (s) {
				var first = s.offers[0];
				var lowest = Math.min.apply(null, s.offers.map(function (o) { return o.price; }));
				var b = el('button', 'vachr-appointment-choice' + (state.service === s ? ' is-selected' : ''));
				b.type = 'button';
				b.appendChild(el('strong', '', s.label));
				b.appendChild(el('small', '', duration(first) + (lowest > 0 ? ' · ' + money(lowest, first.currency) : '')));
				if (s.description) b.appendChild(el('small', '', s.description));
				b.addEventListener('click', function () { pickService(s); });
				list.appendChild(b);
			});
			svcBox.appendChild(list);
		}

		function pickService(s) {
			state.service = s;
			resetFrom(1);
			renderServices();
			var providers = {};
			s.offers.forEach(function (o) { providers[o.provider_id] = true; });
			var ids = Object.keys(providers).map(Number);
			if (!providerChoiceEnabled) { pickProvider(0); return; }
			if (ids.length === 1) { pickProvider(ids[0]); return; }
			renderProviders(ids);
		}

		function renderProviders(ids) {
			provBox.innerHTML = '';
			provBox.appendChild(el('h4', '', T.pickProvider));
			var list = el('div', 'vachr-appointment-choices');
			var any = el('button', 'vachr-appointment-choice' + (state.provider === 0 ? ' is-selected' : ''), T.anyProvider);
			any.type = 'button';
			any.addEventListener('click', function () { pickProvider(0); });
			list.appendChild(any);
			ids.forEach(function (id) {
				var person = cfg.providers[id];
				var o = state.service.offers.filter(function (x) { return x.provider_id === id; })[0];
				var option = el('div', 'vachr-appointment-provider-option');
				var b = el('button', 'vachr-appointment-choice' + (state.provider === id ? ' is-selected' : ''));
				b.type = 'button';
				var row = el('span', 'vachr-appointment-person');
				var avatar = appendAvatar(row, person, '');
				var card = buildProviderCard(person);
				if (card) {
					card.classList.add('is-option');
					avatar.addEventListener('mouseenter', function () { option.classList.add('is-open'); });
					option.addEventListener('mouseleave', function () { option.classList.remove('is-open'); });
				}
				row.appendChild(el('strong', '', person.name));
				b.appendChild(row);
				b.appendChild(el('small', '', duration(o) + (o.price > 0 ? ' · ' + money(o.price, o.currency) : '')));
				if (person.bio) b.appendChild(el('small', '', person.bio));
				b.addEventListener('click', function () { pickProvider(id); });
				option.appendChild(b);
				if (card) option.appendChild(card);
				list.appendChild(option);
			});
			provBox.appendChild(list);
		}

		function pickProvider(id) {
			state.provider = id;
			resetFrom(2);
			var ids = Object.keys(state.service.offers.reduce(function (m, o) { m[o.provider_id] = 1; return m; }, {})).map(Number);
			if (providerChoiceEnabled && ids.length > 1) renderProviders(ids);
			state.month = new Date(today.getFullYear(), today.getMonth(), 1);
			loadMonth();
			renderWait();
		}

		function renderCalendar() {
			calBox.innerHTML = '';
			calBox.appendChild(el('h4', '', T.pickDay));
			var head = el('div', 'vachr-appointment-cal-head');
			var prev = el('button', 'vachr-appointment-nav', '‹');
			prev.type = 'button';
			prev.setAttribute('aria-label', T.prev);
			prev.disabled = state.month <= new Date(today.getFullYear(), today.getMonth(), 1);
			var next = el('button', 'vachr-appointment-nav', '›');
			next.type = 'button';
			next.setAttribute('aria-label', T.next);
			head.appendChild(prev);
			head.appendChild(el('strong', '', new Intl.DateTimeFormat(cfg.locale, { month: 'long', year: 'numeric' }).format(state.month)));
			head.appendChild(next);
			calBox.appendChild(head);

			var grid = el('div', 'vachr-appointment-grid');
			var ws = A.weekStart % 7;
			for (var i = 0; i < 7; i++) {
				var wd = new Date(2024, 0, 7 + ((ws + i) % 7)); // 2024-01-07 is a Sunday
				grid.appendChild(el('div', 'vachr-appointment-dow', new Intl.DateTimeFormat(cfg.locale, { weekday: 'short' }).format(wd)));
			}
			var first = new Date(state.month.getFullYear(), state.month.getMonth(), 1);
			var offset = (first.getDay() - ws + 7) % 7;
			for (var b = 0; b < offset; b++) grid.appendChild(el('div'));
			var total = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
			for (var d = 1; d <= total; d++) {
				var key = ymd(new Date(first.getFullYear(), first.getMonth(), d));
				var day = state.days[key];
				var btn = el('button', 'vachr-appointment-day', String(d));
				btn.type = 'button';
				if (day && day.status === 'available') btn.classList.add('is-available');
				else if (day && day.status === 'full') { btn.classList.add('is-full'); btn.title = T.full; btn.setAttribute('aria-label', key + ', ' + T.full); }
				else btn.disabled = true;
				if (day && day.overtime) {
					btn.classList.add('has-overtime');
					btn.title = T.overtimeDay;
					btn.setAttribute('aria-label', key + ', ' + T.overtimeDay);
				}
				if (key === state.date) btn.classList.add('is-selected');
				btn.addEventListener('click', pickDay.bind(null, key));
				grid.appendChild(btn);
			}
			calBox.appendChild(grid);

			function go(delta) {
				state.month = new Date(state.month.getFullYear(), state.month.getMonth() + delta, 1);
				loadMonth();
			}
			prev.addEventListener('click', function () { go(-1); });
			next.addEventListener('click', function () { go(1); });
		}

		function query() {
			return 'service_id=' + state.service.id + '&provider_id=' + state.provider + '&provider_ids=' + encodeURIComponent((cfg.providerIds || []).join(',')) + '&currency=' + encodeURIComponent(cfg.currency);
		}

		function loadMonth() {
			var m = state.month.getFullYear() + '-' + String(state.month.getMonth() + 1).padStart(2, '0');
			state.days = {};
			state.daysLoaded = false;
			renderWait();
			renderCalendar();
			var requested = state.service.id + ':' + state.provider + ':' + m;
			api('appointments/days?' + query() + '&month=' + m).then(function (res) {
				// Ignore an answer for a service or month the visitor already left.
				if (!state.service || requested !== state.service.id + ':' + state.provider + ':' + state.month.getFullYear() + '-' + String(state.month.getMonth() + 1).padStart(2, '0')) return;
				state.days = (res.ok && res.body.days) || {};
				state.daysLoaded = res.ok;
				renderCalendar();
				renderWait();
			});
		}

		function pickDay(key) {
			state.date = key;
			state.time = null;
			state.times = null;
			formBox.innerHTML = '';
			renderCalendar();
			timeBox.innerHTML = '';
			timeBox.appendChild(el('h4', '', T.pickTime));
			timeBox.appendChild(el('p', '', T.loading));
			loadTimes(key);
		}

		function loadTimes(key) {
			var requested = query();
			return api('appointments/times?' + requested + '&date=' + key).then(function (res) {
				if (state.date !== key || !state.service || query() !== requested) return;
				state.times = (res.ok && res.body.times) || [];
				state.breaks = (res.ok && res.body.breaks) || [];
				renderTimes();
			});
		}

		function renderTimes() {
			timeBox.innerHTML = '';
			timeBox.appendChild(el('h4', '', T.pickTime));
			var times = state.times || [];
			if (!times.length) { timeBox.appendChild(el('p', '', T.noTimes)); return; }
			// A service with the waiting list enabled should expose occupied times
			// as direct wait-list actions, without requiring the separate opt-in first.
			var waitable = state.service.waitlist === true;
			var list = el('div', 'vachr-appointment-times');
			var breaks = state.breaks || [];
			var breakIndex = 0;
			times.forEach(function (tm) {
				var providers = timeProviders(tm);
				var available = providers.filter(function (p) { return p.available !== false; });
				var item = el('div', 'vachr-appointment-time-item');
				var b = el('button', 'vachr-appointment-time', tm.start);
				b.type = 'button';
				if (available.length) {
					b.appendChild(el('small', '', '–' + tm.end));
					var initialPreferred = state.provider;
					var initialChoice = available.filter(function (p) { return p.provider_id === initialPreferred; })[0] || available[0];
					if (initialChoice.overtime) appendOvertimePrice(b, initialChoice);
				}
				else if (waitable) {
					var waiting = waitIndex(state.date, tm.start) >= 0;
					b.classList.add('is-unavailable', 'is-waitable');
					b.dataset.infoTooltip = T.waitIntro;
					b.setAttribute('aria-label', tm.start + '. ' + T.waitSelect + '. ' + T.waitIntro);
					if (waiting) b.classList.add('is-waiting');
					b.setAttribute('aria-pressed', waiting ? 'true' : 'false');
					var waitStatus = el('small', 'vachr-appointment-time-status');
					var waitIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
					waitIcon.setAttribute('viewBox', '0 0 16 16');
					waitIcon.setAttribute('aria-hidden', 'true');
					waitIcon.classList.add('vachr-appointment-wait-icon');
					var eye = document.createElementNS('http://www.w3.org/2000/svg', 'path');
					eye.setAttribute('d', 'M1 8s2.5-4 7-4 7 4 7 4-2.5 4-7 4-7-4-7-4Z');
					eye.setAttribute('fill', 'none');
					eye.setAttribute('stroke', 'currentColor');
					eye.setAttribute('stroke-width', '1.5');
					waitIcon.appendChild(eye);
					var pupil = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
					pupil.setAttribute('cx', '8');
					pupil.setAttribute('cy', '8');
					pupil.setAttribute('r', '1.8');
					pupil.setAttribute('fill', 'currentColor');
					waitIcon.appendChild(pupil);
					waitStatus.appendChild(waitIcon);
					waitStatus.appendChild(document.createTextNode(waiting ? T.waitSelected : T.waitSelect));
					b.appendChild(waitStatus);
				}
				else {
					b.disabled = true;
					b.classList.add('is-unavailable');
					b.setAttribute('aria-label', tm.start + ', ' + T.occupiedTime);
					b.appendChild(el('small', 'vachr-appointment-time-status', T.occupiedTime));
				}
				b.addEventListener('click', function () {
					if (!available.length) { if (waitable) toggleWait(tm); return; }
					var preferred = state.time && state.time.start === tm.start ? state.time.provider_id : state.provider;
					var chosen = available.filter(function (p) { return p.provider_id === preferred; })[0] || available[0];
					selectTime(tm, chosen, item, list);
				});
				item.appendChild(b);
				if (cfg.showProvidersOnTimes && providerChoiceEnabled && providers.length > 1) {
					var people = el('div', 'vachr-appointment-time-providers');
					people.setAttribute('aria-label', T.chooseProviderAtTime);
					function appendProviderChip(providerSlot, extra) {
						var person = cfg.providers[providerSlot.provider_id];
						var isAvailable = providerSlot.available !== false;
						var wrap = el('span', 'vachr-appointment-time-provider-wrap' + (extra ? ' is-extra' : ''));
						var choose = el('button', 'vachr-appointment-time-provider' + (isAvailable ? '' : ' is-unavailable'));
						choose.type = 'button';
						choose.disabled = !isAvailable;
						choose.dataset.providerId = String(providerSlot.provider_id);
						choose.setAttribute('aria-label', (person ? person.name : '') + (providerSlot.overtime ? ': ' + T.overtime + '. ' + T.overtimeApproval : '') + (isAvailable ? '' : ': ' + T.providerUnavailable));
						appendAvatar(choose, person, 'is-mini');
						choose.addEventListener('click', function () { selectTime(tm, providerSlot, item, list); });
						wrap.appendChild(choose);
						var card = buildProviderCard(person);
						if (card) wrap.appendChild(card);
						people.appendChild(wrap);
					}
					providers.slice(0, 2).forEach(function (providerSlot) { appendProviderChip(providerSlot, false); });
					if (providers.length > 2) {
						var more = el('button', 'vachr-appointment-time-more', '+' + (providers.length - 2));
					more.type = 'button';
						more.setAttribute('aria-expanded', 'false');
						more.addEventListener('click', function () {
							var expanded = people.classList.toggle('is-expanded');
							more.setAttribute('aria-expanded', expanded ? 'true' : 'false');
							more.textContent = expanded ? '−' : '+' + (providers.length - 2);
						});
						people.appendChild(more);
							providers.slice(2).forEach(function (providerSlot) { appendProviderChip(providerSlot, true); });
					}
					item.appendChild(people);
				}
				while (breakIndex < breaks.length && breaks[breakIndex].start <= tm.start) {
					if (list.children.length) list.appendChild(el('div', 'vachr-appointment-break', T.breakTime + ' ' + breaks[breakIndex].start + '–' + breaks[breakIndex].end));
					breakIndex++;
				}
				list.appendChild(item);
			});
			timeBox.appendChild(list);
		}

		function waitIndex(date, start) {
			for (var i = 0; i < state.waitlist.slots.length; i++) {
				if (state.waitlist.slots[i].date === date && state.waitlist.slots[i].start === start) return i;
			}
			return -1;
		}

		function toggleWait(tm) {
			var w = state.waitlist;
			var i = waitIndex(state.date, tm.start);
			w.on = true;
			w.notice = '';
			state.time = null;
			if (i >= 0) w.slots.splice(i, 1);
			else if (w.slots.length >= A.waitlistMaxSlots) w.notice = T.waitLimit;
			else w.slots.push({ date: state.date, start: tm.start, end: tm.end });
			w.slots.sort(function (a, b) { return (a.date + a.start) < (b.date + b.start) ? -1 : 1; });
			formBox.innerHTML = '';
			renderTimes();
			renderWait();
		}

		function longDate(date) {
			return new Intl.DateTimeFormat(cfg.locale, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(date + 'T00:00:00'));
		}

		function waitSlotGroups(slots) {
			var groups = [];
			var sorted = slots.slice().sort(function (a, b) { return (a.date + a.start) < (b.date + b.start) ? -1 : 1; });
			var minutes = function (time) {
				var parts = String(time || '').split(':');
				return (Number(parts[0]) || 0) * 60 + (Number(parts[1]) || 0);
			};
			sorted.forEach(function (slot) {
				var start = minutes(slot.start);
				var end = minutes(slot.end);
				var group = groups.length ? groups[groups.length - 1] : null;
				if (!group || group.date !== slot.date || start >= group.end) {
					group = { date: slot.date, end: end, slots: [] };
					groups.push(group);
				} else {
					group.end = Math.max(group.end, end);
				}
				group.slots.push(slot);
			});
			return groups;
		}

		function renderWait() {
			waitBox.innerHTML = '';
			if (cfg.staff || !state.service || state.service.waitlist !== true || state.provider === null) return;
			var w = state.waitlist;
			// The waiting list stays hidden until the visitor picks a taken time
			// or the shown month has no free day at all.
			var none = state.daysLoaded && !Object.keys(state.days).some(function (k) { return state.days[k].status === 'available'; });
			if (!w.slots.length && !w.anytime && !none) return;
			waitBox.appendChild(el('h4', '', T.waitTitle));
			if (w.slots.length) waitBox.appendChild(el('p', '', T.waitInfo));
			if (none && !w.anytime) {
				waitBox.appendChild(el('p', '', T.waitNone));
				var anyBtn = el('button', 'vachr-appointment-submit', T.waitAnytime);
				anyBtn.type = 'button';
				anyBtn.addEventListener('click', function () { w.on = true; w.anytime = true; formBox.innerHTML = ''; renderWait(); });
				waitBox.appendChild(anyBtn);
			} else if (w.anytime) {
				var anyLine = el('p', '', T.waitAnyTimeSummary + ' ');
				var anyRm = el('button', 'vachr-appointment-wait-remove', T.waitRemove);
				anyRm.type = 'button';
				anyRm.addEventListener('click', function () { w.anytime = false; formBox.innerHTML = ''; renderWait(); });
				anyLine.appendChild(anyRm);
				waitBox.appendChild(anyLine);
			}
			if (w.notice) {
				var notice = el('p', 'vachr-appointment-msg', w.notice);
				notice.setAttribute('role', 'alert');
				waitBox.appendChild(notice);
			}
			if (w.slots.length) {
				waitBox.appendChild(el('strong', '', T.waitChosen + ' (' + w.slots.length + '/' + A.waitlistMaxSlots + ')'));
				var chosen = el('ul', 'vachr-appointment-wait-list');
				waitSlotGroups(w.slots).forEach(function (group) {
					var li = el('li', '', longDate(group.date) + ', ');
					group.slots.forEach(function (slot, index) {
						if (index) li.appendChild(document.createTextNode(', '));
						li.appendChild(document.createTextNode(slot.start + ' '));
						var rm = el('button', 'vachr-appointment-wait-remove', T.waitRemove);
						rm.type = 'button';
						rm.addEventListener('click', function () {
							w.slots.splice(w.slots.indexOf(slot), 1);
							w.notice = '';
							formBox.innerHTML = '';
							renderTimes();
							renderWait();
						});
						li.appendChild(rm);
					});
					chosen.appendChild(li);
				});
				waitBox.appendChild(chosen);
			}
			var go = el('button', 'vachr-appointment-submit', T.waitContinue);
			go.type = 'button';
			go.disabled = !w.slots.length && !w.anytime;
			go.addEventListener('click', function () { state.time = null; renderForm('waitlist'); });
			waitBox.appendChild(go);
		}

		function selectTime(tm, providerSlot, item, list) {
			state.time = Object.assign({}, tm, providerSlot, { providers: timeProviders(tm) });
			var timeButton = item.querySelector('.vachr-appointment-time');
			if (timeButton) {
				timeButton.innerHTML = '';
				timeButton.classList.toggle('is-overtime', !!providerSlot.overtime);
				timeButton.appendChild(document.createTextNode(tm.start));
				timeButton.appendChild(el('small', '', '–' + providerSlot.end));
				if (providerSlot.overtime) appendOvertimePrice(timeButton, providerSlot);
			}
			Array.prototype.forEach.call(list.children, function (child) { child.classList.remove('is-selected'); });
			item.classList.add('is-selected');
			Array.prototype.forEach.call(item.querySelectorAll('.vachr-appointment-time-provider'), function (button) { button.classList.remove('is-selected'); });
			Array.prototype.forEach.call(item.querySelectorAll('.vachr-appointment-time-provider'), function (button) {
				if (Number(button.dataset.providerId) === Number(providerSlot.provider_id)) button.classList.add('is-selected');
			});
			renderForm();
		}

		function renderForm(mode) {
			formBox.innerHTML = '';
			formBox.appendChild(el('h4', '', T.yourDetails));
			var wl = mode === 'waitlist';
			var tm = wl ? null : state.time;
			var form = el('form', 'vachr-appointment-form');
			var fields = {};
			var customFieldInputs = [];

			var summary = el('div', 'vachr-appointment-summary');
			var row = function (a, b, cls) { var r = el('div', cls || ''); r.appendChild(el('span', '', a)); r.appendChild(el('strong', '', b)); summary.appendChild(r); };
			if (wl) {
				row(state.service.label, T.waitTitle);
				if (state.waitlist.anytime) row(T.waitingFor, T.waitAnyTimeSummary);
				waitSlotGroups(state.waitlist.slots).forEach(function (group) {
					row(T.waitingFor, longDate(group.date) + ', ' + group.slots.map(function (slot) { return slot.start; }).join(', '));
				});
				var waitPerson = state.provider ? cfg.providers[state.provider] : null;
				if (waitPerson) row(T.providerLabel, waitPerson.name);
			} else {
				var when = new Intl.DateTimeFormat(cfg.locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(state.date + 'T00:00:00'));
				row(state.service.label, tm.duration + ' ' + T.minutes);
				row(when, tm.start + ' – ' + tm.end);
				if (tm.overtime) {
					row(T.overtime, T.overtimeApproval, 'is-overtime');
				}
				if (tm.overtime_fee > 0) row(T.overtimeSurcharge, money(tm.overtime_fee, tm.currency));
				var selectedProvider = cfg.providers[tm.provider_id];
				if (selectedProvider) {
					var who = el('div', 'vachr-appointment-provider-summary');
					appendAvatar(who, selectedProvider, 'is-summary');
					var whoText = el('div', 'vachr-appointment-provider-summary__text');
					whoText.appendChild(el('small', '', T.providerLabel));
					whoText.appendChild(el('strong', '', selectedProvider.name));
					if (selectedProvider.bio) whoText.appendChild(el('small', '', selectedProvider.bio));
					who.appendChild(whoText);
					summary.appendChild(who);
				}
				if (tm.price > 0) row(T.total, money(tm.price, tm.currency), 'is-total');
			}
			form.appendChild(summary);
			if (cfg.staff && !wl) {
				buildStaffForm(form, tm);
				formBox.appendChild(form);
				formBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
				return;
			}

			function input(name, label, type, extra) {
				var wrap = el('label', 'vachr-appointment-field');
				wrap.appendChild(el('span', '', label));
				var i = el(type === 'textarea' ? 'textarea' : 'input');
				if (type !== 'textarea') i.type = type;
				i.name = name;
				if (extra) Object.keys(extra).forEach(function (k) { i.setAttribute(k, extra[k]); });
				wrap.appendChild(i);
				form.appendChild(wrap);
				fields[name] = i;
				return i;
			}
			input('first_name', T.firstName, 'text', { required: 'required', autocomplete: 'given-name' });
			input('last_name', T.lastName, 'text', { required: 'required', autocomplete: 'family-name' });
			input('email', T.email, 'email', { required: 'required', autocomplete: 'email' });
			var contactFields = cfg.contactFields || {};
			var required = cfg.contactRequired || {};
			var allCountries = (window.VAPAppointments && VAPAppointments.countries) || {};
			var phoneCodes = (window.VAPAppointments && VAPAppointments.phoneCodes) || [];
			function enhanceSelect(select, placeholder) {
				if (typeof window.TomSelect !== 'function' || select.tomselect) return;
				new window.TomSelect(select, {
					allowEmptyOption: true, closeAfterSelect: true, create: false, maxItems: 1, maxOptions: null,
					plugins: ['dropdown_input'], searchField: ['text', 'value'], dropdownClass: 'ts-dropdown vachr-appointment-dropdown',
					onInitialize: function () { if (this.control_input) this.control_input.placeholder = placeholder; }
				});
			}
			function selectField(name, label, choices, emptyLabel) {
				var wrap = el('label', 'vachr-appointment-field');
				wrap.appendChild(el('span', '', label));
				var select = el('select'); select.name = name;
				if (emptyLabel !== null) { var empty = el('option', '', emptyLabel); empty.value = ''; select.appendChild(empty); }
				choices.forEach(function (choice) { var option = el('option', '', choice[1]); option.value = choice[0]; select.appendChild(option); });
				if (required[name]) select.required = true;
				wrap.appendChild(select);
				form.appendChild(wrap);
				fields[name] = select;
				return select;
			}

			// Phone: searchable calling code (or a custom one) + national number; the server stores it as +digits.
			var browserRegion = (String(navigator.language || '').match(/[-_]([A-Za-z]{2})$/) || [])[1];
			var preferredRegion = (browserRegion || cfg.defaultCountry || '').toUpperCase();
			var phoneWrap = el('div', 'vachr-appointment-field vachr-appointment-phone');
			phoneWrap.appendChild(el('span', '', T.phone));
			var phoneRow = el('div', 'vachr-appointment-phone__row');
			var prefixSelect = el('select', 'vachr-appointment-phone__prefix');
			prefixSelect.setAttribute('aria-label', T.phonePrefix);
			phoneCodes.forEach(function (item) {
				var option = el('option', '', item.prefix + ' (' + item.name + ')');
				option.value = item.country_code; option.setAttribute('data-prefix', item.prefix);
				prefixSelect.appendChild(option);
			});
			var customOption = el('option', '', T.phoneCustom); customOption.value = 'custom'; prefixSelect.appendChild(customOption);
			var hasRegion = phoneCodes.some(function (item) { return item.country_code === preferredRegion; });
			if (hasRegion) prefixSelect.value = preferredRegion;
			var customPrefix = el('input', 'vachr-appointment-phone__custom');
			customPrefix.type = 'text'; customPrefix.inputMode = 'tel'; customPrefix.placeholder = '+999'; customPrefix.hidden = true; customPrefix.maxLength = 8;
			customPrefix.setAttribute('aria-label', T.phoneCustom);
			var phoneInput = el('input', 'vachr-appointment-phone__number');
			phoneInput.type = 'tel'; phoneInput.name = 'phone'; phoneInput.autocomplete = 'tel-national';
			if (required.phone) phoneInput.required = true;
			phoneRow.append(prefixSelect, customPrefix, phoneInput);
			phoneWrap.appendChild(phoneRow);
			form.appendChild(phoneWrap);
			fields.phone = phoneInput;
			prefixSelect.addEventListener('change', function () {
				var isCustom = prefixSelect.value === 'custom';
				customPrefix.hidden = !isCustom; customPrefix.required = isCustom;
				if (!isCustom) customPrefix.value = '';
			});
			enhanceSelect(prefixSelect, T.search);
			function phonePrefix() {
				if (prefixSelect.value === 'custom') return customPrefix.value.trim();
				var chosen = prefixSelect.options[prefixSelect.selectedIndex];
				return chosen ? chosen.getAttribute('data-prefix') || '' : '';
			}

			if (contactFields.street) input('street', T.street, 'text', { autocomplete: 'street-address', maxlength: '190' });
			if (contactFields.country) {
				var countryChoices = Object.keys(allCountries).map(function (code) { return [code, allCountries[code]]; });
				enhanceSelect(selectField('country', T.country, countryChoices, '—'), T.search);
			}
			if (contactFields.language) {
				var languageChoices = (cfg.contactLanguages || []).map(function (item) { return [item.code, item.name]; });
				var languageSelect = selectField('customer_language', T.customerLanguage, languageChoices, '—');
				languageSelect.name = 'customer_language';
				if (required.language) languageSelect.required = true;
				if (languageChoices.some(function (choice) { return choice[0] === cfg.language; })) languageSelect.value = cfg.language;
			}
			if (required.street && fields.street) fields.street.required = true;
			function fieldValue(name) { return fields[name] ? fields[name].value : ''; }
			input('note', T.note, 'textarea');
			(cfg.customFields || []).filter(function (field) {
				var serviceFieldKeys = state.service.customFields;
				return !serviceFieldKeys || serviceFieldKeys.indexOf(field.key) !== -1;
			}).forEach(function (field, index) {
				var wrap = el('label', 'vachr-appointment-field vachr-appointment-custom-field');
				var control;
				if (field.type === 'select') {
					wrap.appendChild(el('span', '', field.label));
					control = el('select'); control.name = 'custom_field_' + index;
					var placeholder = el('option', '', '—'); placeholder.value = ''; control.appendChild(placeholder);
					(field.options || []).forEach(function (choice) {
						var option = el('option', '', choice.label); option.value = choice.key; control.appendChild(option);
					});
				} else if (field.type === 'checkbox') {
					control = el('input'); control.type = 'checkbox'; control.name = 'custom_field_' + index;
					var checkboxLabel = el('span', 'vachr-appointment-custom-field__checkbox');
					checkboxLabel.append(control, el('span', '', field.label)); wrap.appendChild(checkboxLabel);
				} else {
					wrap.appendChild(el('span', '', field.label));
					control = el(field.type === 'textarea' ? 'textarea' : 'input');
					if (field.type !== 'textarea') control.type = field.type === 'number' ? 'number' : (field.type === 'date' ? 'date' : 'text');
					control.name = 'custom_field_' + index; control.maxLength = 2000;
					if (field.type === 'number') control.step = 'any';
				}
				if (field.required) control.required = true;
				if (field.type !== 'checkbox') wrap.appendChild(control);
				if (field.description) wrap.appendChild(el('small', '', field.description));
				form.appendChild(wrap);
				customFieldInputs.push({ field: field, control: control });
			});

			var methodInputs = [];
			var methods = wl ? [] : paymentMethods(tm);
			if (!wl && tm.price > 0 && methods.length) {
				var pay = el('fieldset', 'vachr-appointment-pay');
				pay.appendChild(el('legend', '', T.payment));
				methods.forEach(function (m, i) {
					var l = el('label', 'vachr-appointment-pay-option');
					var r = el('input');
					r.type = 'radio'; r.name = 'payment_method'; r.value = m; r.checked = i === 0;
					l.appendChild(r);
					l.appendChild(el('span', '', ' ' + (T.methods[m] || m)));
					pay.appendChild(l);
					methodInputs.push(r);
				});
				form.appendChild(pay);
			}

			var consent = el('label', 'vachr-appointment-consent');
			var consentBox = el('input');
			consentBox.type = 'checkbox'; consentBox.required = true;
			consent.appendChild(consentBox);
			consent.appendChild(el('span', '', ' ' + T.consent));
			form.appendChild(consent);

			var hp = input('hp', 'hp', 'text', { tabindex: '-1', autocomplete: 'off' });
			hp.parentNode.style.cssText = 'position:absolute;left:-9999px;height:0;overflow:hidden';

			var captchaWrap = el('label', 'vachr-appointment-field');
			var captchaLabel = el('span', '', '…');
			var captchaInput = el('input');
			captchaInput.type = 'text'; captchaInput.required = true; captchaInput.inputMode = 'numeric'; captchaInput.autocomplete = 'off';
			captchaWrap.appendChild(captchaLabel);
			captchaWrap.appendChild(captchaInput);
			form.appendChild(captchaWrap);
			var captchaToken = '';
			function loadCaptcha() {
				api('appointments/captcha').then(function (res) {
					captchaLabel.textContent = res.body.question;
					captchaToken = res.body.token;
					captchaInput.value = '';
				});
			}
			loadCaptcha();

			var msg = el('p', 'vachr-appointment-msg');
			msg.setAttribute('role', 'alert');
			form.appendChild(msg);
			var submit = el('button', 'vachr-appointment-submit', wl ? T.waitSubmit : T.submit);
			submit.type = 'submit';
			form.appendChild(submit);

			form.addEventListener('submit', function (e) {
				e.preventDefault();
				msg.textContent = '';
				submit.disabled = true;
				if (wl) {
					api('appointments/waitlist', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({
							service_id: state.service.id, provider_id: state.provider, language: cfg.language,
							provider_ids: cfg.providerIds || [],
							anytime: state.waitlist.anytime,
							slots: state.waitlist.slots.map(function (slot) { return { date: slot.date, start: slot.start }; }),
							first_name: fields.first_name.value, last_name: fields.last_name.value, email: fields.email.value,
							phone: fields.phone.value, phone_prefix: phonePrefix(), street: fieldValue('street'), country: fieldValue('country'), customer_language: fieldValue('customer_language'), note: fields.note.value, consent: consentBox.checked ? 1 : 0,
							custom_fields: customFieldInputs.map(function (item) { return { key: item.field.key, value: item.field.type === 'checkbox' ? item.control.checked : item.control.value }; }),
							hp: fields.hp.value, captcha: captchaInput.value, captcha_token: captchaToken
						})
					}).then(function (res) {
						if (res.ok) { showWaitlistJoined(); return; }
						if (res.body.error === 'slot_free') {
							// That time can be booked now: drop it from the list and show the fresh calendar.
							var free = state.waitlist.slots.filter(function (slot) { return slot.date === res.body.date && slot.start === res.body.start; })[0];
							if (free) state.waitlist.slots.splice(state.waitlist.slots.indexOf(free), 1);
							state.waitlist.notice = T.errors.slot_free + ' (' + (free ? longDate(free.date) + ', ' + free.start : '') + ')';
							formBox.innerHTML = '';
							renderWait();
							if (state.date) loadTimes(state.date);
							return;
						}
						msg.textContent = T.errors[res.body.error] || T.errors.generic;
						submit.disabled = false;
						loadCaptcha();
					}).catch(function () {
						msg.textContent = T.errors.generic;
						submit.disabled = false;
					});
					return;
				}
				api('appointments/book', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({
						service_id: state.service.id, provider_id: tm.provider_id, language: cfg.language, currency: tm.currency,
						date: state.date, start: tm.start,
						first_name: fields.first_name.value, last_name: fields.last_name.value, email: fields.email.value,
						phone: fields.phone.value, phone_prefix: phonePrefix(), street: fieldValue('street'), country: fieldValue('country'), customer_language: fieldValue('customer_language'), note: fields.note.value, consent: consentBox.checked ? 1 : 0,
						custom_fields: customFieldInputs.map(function (item) { return { key: item.field.key, value: item.field.type === 'checkbox' ? item.control.checked : item.control.value }; }),
						payment_method: (methodInputs.filter(function (r) { return r.checked; })[0] || {}).value || '',
						hp: fields.hp.value, captcha: captchaInput.value, captcha_token: captchaToken
					})
				}).then(function (res) {
					if (res.ok && res.body.redirect_url) {
						msg.textContent = T.redirecting;
						window.location.href = res.body.redirect_url;
						return;
					}
					if (res.ok) { showSuccess(res.body); return; }
					msg.textContent = T.errors[res.body.error] || T.errors.generic;
					submit.disabled = false;
					if (res.body.error === 'slot_taken') pickDay(state.date);
					else loadCaptcha();
				}).catch(function () {
					msg.textContent = T.errors.generic;
					submit.disabled = false;
				});
			});

			formBox.appendChild(form);
			formBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
		}

		// Reservation made by staff for a caller: an existing customer found by search, or just a typed name.
		function buildStaffForm(form, tm) {
			var S = cfg.staff;
			var headers = { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce };

			var picker = el('label', 'vachr-appointment-field');
			picker.appendChild(el('span', '', S.customer));
			var select = el('select');
			picker.appendChild(select);
			form.appendChild(picker);

			var manual = el('fieldset', 'vachr-appointment-staff-manual');
			manual.appendChild(el('legend', '', S.orName));
			var fields = {};
			function field(name, label, type, extra) {
				var wrap = el('label', 'vachr-appointment-field');
				wrap.appendChild(el('span', '', label));
				var control = el(type === 'textarea' ? 'textarea' : 'input');
				if (type !== 'textarea') control.type = type;
				control.name = name;
				if (extra) Object.keys(extra).forEach(function (k) { control.setAttribute(k, extra[k]); });
				wrap.appendChild(control);
				fields[name] = control;
				return wrap;
			}
			manual.append(
				field('first_name', T.firstName, 'text', { maxlength: '190', autocomplete: 'off' }),
				field('last_name', T.lastName, 'text', { maxlength: '190', autocomplete: 'off' }),
				field('email', T.email, 'email', { maxlength: '190', autocomplete: 'off' }),
				field('phone', T.phone, 'tel', { maxlength: '64', autocomplete: 'off' })
			);
			form.appendChild(manual);

			function toggleManual(hasCustomer) {
				manual.disabled = hasCustomer;
				manual.classList.toggle('is-disabled', hasCustomer);
			}
			if (typeof window.TomSelect === 'function') {
				new window.TomSelect(select, {
					valueField: 'id', labelField: 'label', searchField: [], maxItems: 1, create: false, closeAfterSelect: true,
					plugins: ['dropdown_input', 'clear_button'], dropdownClass: 'ts-dropdown vachr-appointment-dropdown',
					score: function () { return function () { return 1; }; },
					shouldLoad: function (query) { return query.length >= 2; },
					load: function (query, callback) {
						var self = this;
						api('staff/customers?q=' + encodeURIComponent(query), { headers: headers }).then(function (res) {
							self.clearOptions(function (value) { return value === self.getValue(); });
							callback((res.ok && res.body.customers) || []);
						}).catch(function () { callback(); });
					},
					render: { no_results: function () { return '<div class="no-results"></div>'; } },
					onInitialize: function () { if (this.control_input) this.control_input.placeholder = S.search; },
					onChange: function (value) { toggleManual(!!value); }
				});
			} else {
				select.addEventListener('change', function () { toggleManual(!!select.value); });
			}

			form.appendChild(field('note', T.note, 'textarea', { maxlength: '2000', rows: '3' }));

			var methodInputs = [];
			var methods = paymentMethods(tm);
			if (tm.price > 0 && methods.length) {
				var pay = el('fieldset', 'vachr-appointment-pay');
				pay.appendChild(el('legend', '', T.payment));
				methods.forEach(function (m, i) {
					var l = el('label', 'vachr-appointment-pay-option');
					var r = el('input');
					r.type = 'radio'; r.name = 'payment_method'; r.value = m; r.checked = i === 0;
					l.appendChild(r);
					l.appendChild(el('span', '', ' ' + (T.methods[m] || m)));
					pay.appendChild(l);
					methodInputs.push(r);
				});
				form.appendChild(pay);
			}

			var notifyLabel = el('label', 'vachr-appointment-consent');
			var notifyBox = el('input');
			notifyBox.type = 'checkbox'; notifyBox.checked = true;
			notifyLabel.append(notifyBox, el('span', '', ' ' + S.notify));
			form.appendChild(notifyLabel);

			var msg = el('p', 'vachr-appointment-msg');
			msg.setAttribute('role', 'alert');
			form.appendChild(msg);
			var submit = el('button', 'vachr-appointment-submit', T.submit);
			submit.type = 'submit';
			form.appendChild(submit);

			form.addEventListener('submit', function (e) {
				e.preventDefault();
				msg.textContent = '';
				var customerId = Number(select.value) || 0;
				if (!customerId && !fields.first_name.value.trim()) { msg.textContent = S.nameRequired; fields.first_name.focus(); return; }
				submit.disabled = true;
				api('staff/book', {
					method: 'POST',
					headers: headers,
					body: JSON.stringify({
						service_id: state.service.id, provider_id: tm.provider_id, language: cfg.language, currency: tm.currency,
						date: state.date, start: tm.start, customer_id: customerId,
						first_name: fields.first_name.value, last_name: fields.last_name.value, email: fields.email.value, phone: fields.phone.value,
						note: fields.note.value, notify: notifyBox.checked ? 1 : 0,
						payment_method: (methodInputs.filter(function (r) { return r.checked; })[0] || {}).value || ''
					})
				}).then(function (res) {
					if (res.ok) { showStaffBooked(res.body); return; }
					msg.textContent = res.body.error === 'name_required' ? S.nameRequired : (T.errors[res.body.error] || T.errors.generic);
					submit.disabled = false;
					if (res.body.error === 'slot_taken') pickDay(state.date);
				}).catch(function () {
					msg.textContent = T.errors.generic;
					submit.disabled = false;
				});
			});
		}

		function showStaffBooked(body) {
			app.innerHTML = '';
			var ok = el('div', 'vachr-appointment-success');
			ok.setAttribute('role', 'status');
			ok.appendChild(el('p', '', cfg.staff.booked + ' #' + body.booking_id));
			var again = el('button', 'vachr-appointment-submit', cfg.staff.another);
			again.type = 'button';
			again.addEventListener('click', function () { app.innerHTML = ''; init(root); });
			ok.appendChild(again);
			app.appendChild(ok);
		}

		function showWaitlistJoined() {
			app.innerHTML = '';
			var ok = el('div', 'vachr-appointment-success');
			ok.setAttribute('role', 'status');
			ok.appendChild(el('p', '', T.waitJoined));
			app.appendChild(ok);
		}

		function showSuccess(body) {
			app.innerHTML = '';
			var ok = el('div', 'vachr-appointment-success');
			ok.setAttribute('role', 'status');
			ok.appendChild(el('p', '', body.awaiting_provider_approval ? T.awaitingApproval : T.success));
			if (body.bank) {
				ok.appendChild(el('p', '', T.bankIntro));
				var ins = el('div', 'vachr-appointment-bank');
				ins.innerHTML = body.bank.instructions; // sanitised server-side with wp_kses_post
				ok.appendChild(ins);
				ok.appendChild(el('p', '', T.bankReference + ': ' + body.bank.reference));
				if (body.bank.qr && window.VAPPaymentQR) {
					var qr = el('div', 'vachr-appointment-payment-qr');
					qr.setAttribute('data-vachr-appointment-payment-qr', body.bank.qr);
					qr.appendChild(el('strong', '', T.bankQr));
					qr.appendChild(el('div', 'vachr-appointment-payment-qr-code'));
					ok.appendChild(qr);
					app.appendChild(ok);
					window.VAPPaymentQR.render(ok);
					return;
				}
			}
			app.appendChild(ok);
		}

		var returned = new URLSearchParams(window.location.search).get('vachr_appointment_payment');
		if (returned === 'success') {
			app.innerHTML = '';
			var done = el('p', 'vachr-appointment-success', T.paymentSuccess);
			done.setAttribute('role', 'status');
			app.appendChild(done);
			return;
		}
		if (returned === 'cancel') {
			var warn = el('p', 'vachr-appointment-msg', T.paymentCancel);
			warn.setAttribute('role', 'alert');
			root.insertBefore(warn, app);
		}
		renderServices();
		if (cfg.services.length === 1) pickService(cfg.services[0]);
	}

	document.addEventListener('DOMContentLoaded', function () {
		Array.prototype.forEach.call(document.querySelectorAll('.vachr-appointment'), init);
	});
})();
