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
		var allServices = cfg.services;
		function availableServices(signedIn) {
			return allServices.filter(function (service) { return signedIn || !service.registeredOnly; }).map(function (service) {
				return Object.assign({}, service, { offers: service.offers.filter(function (offer) { return signedIn || !offer.registeredOnly; }) });
			}).filter(function (service) { return service.offers.length > 0; });
		}
		cfg.services = availableServices(false);
		var app = root.querySelector('.vachr-appointment-app');
		var today = new Date();
		var state = { service: null, provider: null, month: new Date(today.getFullYear(), today.getMonth(), 1), date: '', time: null, days: {}, times: null, waitlist: { on: false, anytime: false, slots: [] } };
		var providerChoiceEnabled = cfg.allowProviderChoice !== false;
		var customer = null;
		var accountNav = el('div', 'vachr-appointment-account-nav');
		accountNav.hidden = true;
		var bookTab = el('button', 'vachr-appointment-account-nav__button', T.customerBook); bookTab.type = 'button';
		var accountTab = el('button', 'vachr-appointment-account-nav__button', T.customerSignIn); accountTab.type = 'button';
		accountNav.appendChild(bookTab); accountNav.appendChild(accountTab); app.appendChild(accountNav);
		var accountBox = el('div', 'vachr-appointment-step vachr-appointment-account');
		accountBox.hidden = true;
		app.appendChild(accountBox);
		var bookingBox = el('div', 'vachr-appointment-booking'); app.appendChild(bookingBox);
		function showAccount(show) {
			accountBox.hidden = !show;
			bookingBox.hidden = show;
			bookTab.setAttribute('aria-pressed', String(!show));
			accountTab.setAttribute('aria-pressed', String(show));
		}
		bookTab.addEventListener('click', function () { showAccount(false); });
		accountTab.addEventListener('click', function () { showAccount(true); });
		showAccount(false);
		function loadAccount() {
			api('customer/profile', { cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
				accountBox.innerHTML = '';
				if (r.body.enabled === false) { accountNav.hidden = true; customer = null; showAccount(false); return; }
				accountNav.hidden = false;
				customer = r.body.signed_in ? r.body.customer : null;
				refreshServices(!!customer);
				accountTab.textContent = customer ? T.customerReservations : T.customerSignIn;
				var existingForm = formBox.querySelector('form');
				if (customer && existingForm && existingForm.prefillCustomer) existingForm.prefillCustomer(customer);
				if (!customer) {
					var panel = el('section', 'vachr-appointment-account__panel');
					var header = el('div', 'vachr-appointment-account__header');
					var icon = el('span', 'vachr-appointment-account__icon'); icon.setAttribute('aria-hidden', 'true');
					icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20a7 7 0 0 1 14 0"></path></svg>';
					header.appendChild(icon);
					var heading = el('div', 'vachr-appointment-account__intro');
					heading.appendChild(el('h3', 'vachr-appointment-account__heading', T.customerSignIn));
					heading.appendChild(el('p', 'vachr-appointment-account__hint', T.customerCodeSent));
					header.appendChild(heading); panel.appendChild(header);
					var form = el('form', 'vachr-appointment-account__form');
					var row = el('div', 'vachr-appointment-account__row');
					var label = el('label', 'vachr-appointment-field'); label.appendChild(el('span', '', T.email));
					var email = el('input'); email.type = 'email'; email.required = true; email.autocomplete = 'email'; label.appendChild(email); row.appendChild(label);
					var button = el('button', 'vachr-appointment-submit vachr-appointment-account__button', T.customerSendLink); button.type = 'submit'; row.appendChild(button); form.appendChild(row);
					var status = el('p', 'vachr-appointment-account__status'); status.setAttribute('role', 'status'); status.hidden = true; form.appendChild(status);
					var pinRow = el('div', 'vachr-appointment-account__row vachr-appointment-account__pin'); pinRow.hidden = true;
					var pinLabel = el('label', 'vachr-appointment-field'); pinLabel.appendChild(el('span', '', T.customerPin));
					var pin = el('input'); pin.type = 'text'; pin.inputMode = 'numeric'; pin.autocomplete = 'one-time-code'; pin.pattern = '[0-9]{6}'; pin.maxLength = 6; pinLabel.appendChild(pin); pinRow.appendChild(pinLabel);
					var pinButton = el('button', 'vachr-appointment-submit vachr-appointment-account__button', T.customerSignIn); pinButton.type = 'button'; pinRow.appendChild(pinButton); form.appendChild(pinRow);
					var requestedEmail = '';
					email.addEventListener('input', function () { if (email.value.trim().toLowerCase() !== requestedEmail) pinRow.hidden = true; });
					pinButton.addEventListener('click', function () {
						if (!pin.value || !pin.checkValidity()) { status.textContent = T.customerPinInvalid; status.classList.add('is-error'); status.hidden = false; pin.focus(); return; }
						pinButton.disabled = true; status.hidden = true;
						api('customer/pin', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email: requestedEmail, pin: pin.value }) }).then(function (result) {
							if (result.ok && result.body.ok) { showAccount(false); loadAccount(); return; }
							status.textContent = T.customerPinInvalid; status.classList.add('is-error'); status.hidden = false;
						}).catch(function () { status.textContent = T.customerError; status.classList.add('is-error'); status.hidden = false; }).finally(function () { pinButton.disabled = false; });
					});
					form.addEventListener('submit', function (event) {
						event.preventDefault(); button.disabled = true;
						status.hidden = true;
						api('customer/request', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email: email.value, return_url: location.href }) }).then(function (result) {
							status.textContent = result.ok && result.body.ok ? T.customerCodeSent : (result.body.error === 'rate_limited' ? T.customerRateLimited : T.customerMailUnavailable);
							if (result.ok && result.body.ok) { requestedEmail = email.value.trim().toLowerCase(); pin.value = ''; pinRow.hidden = false; }
							status.classList.toggle('is-error', !result.ok || !result.body.ok);
						}).catch(function () { status.textContent = T.customerError; status.classList.add('is-error'); }).finally(function () { status.hidden = false; button.disabled = false; });
					});
					panel.appendChild(form); accountBox.appendChild(panel); return;
				}
				var accountPanel = el('section', 'vachr-appointment-account__panel vachr-appointment-account__overview');
				var accountHeader = el('div', 'vachr-appointment-account__overview-header');
				var accountIdentity = el('div', 'vachr-appointment-account__identity');
				accountIdentity.appendChild(el('h3', 'vachr-appointment-account__heading', T.customerReservations));
				accountIdentity.appendChild(el('p', 'vachr-appointment-account__signed-in', T.customerSignedIn + ' ' + customer.email));
				accountHeader.appendChild(accountIdentity);
				var logout = el('button', 'vachr-appointment-account__logout', T.customerLogout); logout.type = 'button';
				logout.addEventListener('click', function () { api('customer/logout', { method: 'POST', headers: { 'X-Vachr-Customer-Csrf': r.body.csrf } }).then(function (result) { if (result.ok) location.reload(); }).catch(function () {}); });
				accountHeader.appendChild(logout); accountPanel.appendChild(accountHeader);
				var list = el('ul', 'vachr-appointment-account__reservations');
				(r.body.reservations || []).forEach(function (item) {
					var dateText = item.appt_date;
					var dateParts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(item.appt_date);
					if (dateParts) {
						try { dateText = new Intl.DateTimeFormat(cfg.locale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(+dateParts[1], +dateParts[2] - 1, +dateParts[3]))); } catch (e) {}
					}
					var li = el('li', 'vachr-appointment-account__reservation');
					var link = el('a', 'vachr-appointment-account__reservation-link'); link.href = item.url;
					var content = el('span', 'vachr-appointment-account__reservation-content');
					content.appendChild(el('strong', 'vachr-appointment-account__reservation-name', item.service_name));
					content.appendChild(el('span', 'vachr-appointment-account__reservation-date', dateText + ' · ' + item.start_time.slice(0, 5)));
					link.appendChild(content);
					var arrow = el('span', 'vachr-appointment-account__reservation-arrow', '→'); arrow.setAttribute('aria-hidden', 'true'); link.appendChild(arrow);
					li.appendChild(link); list.appendChild(li);
				});
				if (!list.children.length) accountPanel.appendChild(el('p', 'vachr-appointment-account__empty', T.customerNoReservations)); else accountPanel.appendChild(list);
				accountBox.appendChild(accountPanel);
			}).catch(function () { accountNav.hidden = false; accountBox.textContent = T.customerError; });
		}
		loadAccount();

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
		[svcBox, provBox, calBox, timeBox, waitBox, formBox].forEach(function (b) { bookingBox.appendChild(b); });

		function resetFrom(step) {
			if (step <= 1) { state.provider = null; provBox.innerHTML = ''; }
			if (step <= 2) { state.date = ''; calBox.innerHTML = ''; state.waitlist = { on: false, anytime: false, slots: [] }; waitBox.innerHTML = ''; }
			if (step <= 3) { state.time = null; state.times = null; timeBox.innerHTML = ''; }
			formBox.innerHTML = '';
		}

		function refreshServices(signedIn) {
			var next = availableServices(signedIn);
			if (JSON.stringify(next) === JSON.stringify(cfg.services)) return;
			cfg.services = next;
			state.service = null;
			resetFrom(1);
			renderServices();
			if (cfg.services.length === 1) pickService(cfg.services[0]);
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
			if (!cfg.services.length) { svcBox.appendChild(el('p', '', T.customerNoServices)); return; }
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
			Object.keys(state.delays || {}).forEach(function (id) {
				var person = cfg.providers[id];
				var note = el('p', 'vachr-appointment-delay', T.delayNotice.replace('%1$s', person ? person.name : '').replace('%2$d', state.delays[id]));
				note.setAttribute('role', 'status');
				calBox.appendChild(note);
			});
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
			state.delays = {};
			state.daysLoaded = false;
			renderWait();
			renderCalendar();
			var requested = state.service.id + ':' + state.provider + ':' + m;
			api('appointments/days?' + query() + '&month=' + m).then(function (res) {
				// Ignore an answer for a service or month the visitor already left.
				if (!state.service || requested !== state.service.id + ':' + state.provider + ':' + state.month.getFullYear() + '-' + String(state.month.getMonth() + 1).padStart(2, '0')) return;
				state.days = (res.ok && res.body.days) || {};
				state.delays = (res.ok && res.body.delays) || {};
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
			if (!state.service || state.service.waitlist !== true || state.provider === null) return;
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
			form.prefillCustomer = function (profile) {
				['first_name', 'last_name', 'email', 'street'].forEach(function (key) { if (fields[key] && !fields[key].value && profile[key]) fields[key].value = profile[key]; });
				if (profile.phone && !phoneInput.value) {
					var matches = phoneCodes.filter(function (item) { return item.prefix && profile.phone.indexOf(item.prefix) === 0; }).sort(function (a, b) { return b.prefix.length - a.prefix.length; });
					if (matches.length) { prefixSelect.value = matches[0].country_code; if (prefixSelect.tomselect) prefixSelect.tomselect.setValue(matches[0].country_code); phoneInput.value = profile.phone.slice(matches[0].prefix.length); }
				}
				if (fields.country && !fields.country.value && profile.country) { if (fields.country.tomselect) fields.country.tomselect.setValue(profile.country); else fields.country.value = profile.country; }
				if (fields.customer_language && profile.language && fields.customer_language.value === cfg.language) fields.customer_language.value = profile.language;
			};
			if (customer) form.prefillCustomer(customer);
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
			var verifyBox = el('div', 'vachr-appointment-email-verification'); verifyBox.hidden = true;
			var verifyInfo = el('p', '', T.bookingVerifySent); verifyBox.appendChild(verifyInfo);
			var verifyLabel = el('label', 'vachr-appointment-field'); verifyLabel.appendChild(el('span', '', T.customerPin));
			var verifyPin = el('input'); verifyPin.type = 'text'; verifyPin.inputMode = 'numeric'; verifyPin.autocomplete = 'one-time-code'; verifyPin.maxLength = 6; verifyPin.pattern = '[0-9]{6}'; verifyLabel.appendChild(verifyPin); verifyBox.appendChild(verifyLabel);
			var verifyButton = el('button', 'vachr-appointment-submit', T.bookingVerifyButton); verifyButton.type = 'button'; verifyBox.appendChild(verifyButton);
			var resendButton = el('button', 'vachr-appointment-email-verification__retry', T.bookingVerifyRetry); resendButton.type = 'button'; verifyBox.appendChild(resendButton);
			form.appendChild(verifyBox);
			var verificationChallenge = '', verificationProof = '', verificationEmail = '';
			var submit = el('button', 'vachr-appointment-submit', wl ? T.waitSubmit : T.submit);
			submit.type = 'submit';
			form.appendChild(submit);
			function requestVerification() {
				var requestedEmail = fields.email.value.trim().toLowerCase();
				submit.disabled = true; resendButton.disabled = true; msg.textContent = '';
				api('appointments/email/request', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email: requestedEmail, language: cfg.language, hp: fields.hp.value, captcha: captchaInput.value, captcha_token: captchaToken }) }).then(function (res) {
					if (res.ok && res.body.ok && fields.email.value.trim().toLowerCase() === requestedEmail) {
						verificationChallenge = res.body.challenge; verificationProof = ''; verificationEmail = requestedEmail; verifyPin.value = ''; verifyBox.hidden = false; submit.hidden = true; verifyPin.focus();
					} else {
						msg.textContent = res.body.error === 'rate_limited' ? T.customerRateLimited : (res.body.error === 'captcha_invalid' ? T.errors.captcha_invalid : T.bookingVerifyError);
						if (res.body.error === 'captcha_invalid') loadCaptcha();
					}
				}).catch(function () { msg.textContent = T.bookingVerifyError; }).finally(function () { submit.disabled = false; resendButton.disabled = false; });
			}
			fields.email.addEventListener('input', function () { if (fields.email.value.trim().toLowerCase() !== verificationEmail) { verificationChallenge = ''; verificationProof = ''; verifyBox.hidden = true; submit.hidden = false; } });
			resendButton.addEventListener('click', requestVerification);
			verifyPin.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); verifyButton.click(); } });
			verifyButton.addEventListener('click', function () {
				if (!verificationChallenge || !/^\d{6}$/.test(verifyPin.value)) { msg.textContent = T.customerPinInvalid; return; }
				verifyButton.disabled = true; msg.textContent = '';
				api('appointments/email/verify', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ challenge: verificationChallenge, pin: verifyPin.value }) }).then(function (res) {
					if (!res.ok || !res.body.ok || fields.email.value.trim().toLowerCase() !== verificationEmail) { msg.textContent = T.customerPinInvalid; return; }
					verificationProof = res.body.proof; verifyBox.hidden = true; submit.hidden = false; form.requestSubmit();
				}).catch(function () { msg.textContent = T.customerError; }).finally(function () { verifyButton.disabled = false; });
			});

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
						email_verification_proof: verificationProof,
						hp: fields.hp.value, captcha: captchaInput.value, captcha_token: captchaToken
					})
				}).then(function (res) {
					if (res.ok && res.body.redirect_url) {
						msg.textContent = T.redirecting;
						window.location.href = res.body.redirect_url;
						return;
					}
					if (res.ok) { showSuccess(res.body); return; }
					if (res.body.error === 'email_verification_required') { verificationProof = ''; requestVerification(); return; }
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
			ok.appendChild(el('p', '', body.awaiting_provider_approval ? T.awaitingApproval : (body.deposit_required ? T.depositPending : T.success)));
			if (body.deposit_required) {
				ok.appendChild(el('p', '', T.depositAmount + ': ' + body.deposit + ' ' + body.currency));
				ok.appendChild(el('p', '', T.depositDeadline + ': ' + body.deposit_deadline));
				if (!body.deposit_email_sent) ok.appendChild(el('p', '', T.depositMailFailed));
				if (body.portal_url) {
					var portal = el('a', '', T.depositPortal);
					portal.href = body.portal_url;
					ok.appendChild(portal);
				}
			}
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
