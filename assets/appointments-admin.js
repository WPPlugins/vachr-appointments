(function () {
    'use strict';

    function init() {
        var form = document.querySelector('[data-vachr-appointment-wizard]');
        if (!form) return;

        var sections = Array.prototype.slice.call(form.querySelectorAll('[data-vstrb-wizard-section]'));
        var stepButtons = Array.prototype.slice.call(form.querySelectorAll('[data-vstrb-wizard-go]'));
        var stepKeys = stepButtons.map(function (button) { return button.dataset.vstrbWizardGo; });
        var previous = form.querySelector('[data-vstrb-wizard-previous]');
        var next = form.querySelector('[data-vstrb-wizard-next]');
        var save = document.querySelector('[data-vstrb-wizard-save]');
        var summary = form.querySelector('[data-vstrb-validation-summary]');
        var existing = form.dataset.existing === '1';
        var current = 0;

        var patterns = form.querySelector('[data-vap-patterns]');
        if (patterns) {
            var patternList = patterns.querySelector('[data-vap-pattern-list]');
            var patternIndex = patternList.querySelectorAll('[data-vap-pattern]').length;
            patterns.addEventListener('click', function (event) {
                var button = event.target.closest('button');
                if (!button) return;
                var row = button.closest('[data-vap-pattern]');
                if (button.hasAttribute('data-vap-pattern-add')) {
                    if (patternList.querySelectorAll('[data-vap-pattern]').length >= 20) return;
                    var patternHtml = patterns.querySelector('[data-vap-pattern-template]').innerHTML.replace(/__INDEX__/g, String(patternIndex++));
                    patternList.insertAdjacentHTML('beforeend', patternHtml);
                } else if (row && button.hasAttribute('data-vap-pattern-remove')) {
                    row.remove();
                } else if (row && button.hasAttribute('data-vap-pattern-add-step')) {
                    var steps = row.querySelector('[data-vap-pattern-steps]');
                    if (steps.querySelectorAll('[data-vap-pattern-step]').length >= 20) return;
                    var stepHtml = patterns.querySelector('[data-vap-pattern-step-template]').innerHTML.replace(/__INDEX__/g, row.dataset.index);
                    steps.insertAdjacentHTML('beforeend', stepHtml);
                } else if (row && button.hasAttribute('data-vap-pattern-remove-step')) {
                    if (row.querySelectorAll('[data-vap-pattern-step]').length === 1) row.remove();
                    else button.closest('[data-vap-pattern-step]').remove();
                }
            });
        }

        var photoSelect = form.querySelector('[data-vachr-provider-photo-select]');
        if (photoSelect && window.wp && wp.media) {
            var photoFrame;
            var photoUrl = form.querySelector('[data-vachr-provider-photo-url]');
            var photoPreview = form.querySelector('[data-vachr-provider-photo-preview]');
            var photoRemove = form.querySelector('[data-vachr-provider-photo-remove]');
            photoSelect.addEventListener('click', function () {
                if (!photoFrame) {
                    photoFrame = wp.media({
                        title: photoSelect.textContent,
                        button: { text: photoSelect.textContent },
                        library: { type: 'image' },
                        multiple: false
                    });
                    photoFrame.on('select', function () {
                        var attachment = photoFrame.state().get('selection').first().toJSON();
                        photoUrl.value = attachment.url || '';
                        photoPreview.src = attachment.url || '';
                        photoPreview.hidden = !attachment.url;
                        photoRemove.hidden = !attachment.url;
                    });
                }
                photoFrame.open();
            });
            photoRemove.addEventListener('click', function () {
                if (photoRemove.dataset.confirm && !window.confirm(photoRemove.dataset.confirm)) return;
                photoUrl.value = '';
                photoPreview.removeAttribute('src');
                photoPreview.hidden = true;
                photoRemove.hidden = true;
            });
        }

        function field(name) { return form.elements[name]; }
        function mode() { return field('mode').value; }

        function showStep(index, shouldScroll) {
            current = Math.max(0, Math.min(stepKeys.length - 1, index));
            sections.forEach(function (section) { section.hidden = section.dataset.vstrbWizardSection !== stepKeys[current]; });
            stepButtons.forEach(function (button, i) {
                button.classList.toggle('is-active', i === current);
                button.classList.toggle('is-complete', i < current);
                button.setAttribute('aria-current', i === current ? 'step' : 'false');
            });
            var button = stepButtons[current];
            form.querySelector('[data-vstrb-wizard-title]').textContent = button.dataset.title || '';
            form.querySelector('[data-vstrb-wizard-description]').textContent = button.dataset.description || '';
            form.querySelector('[data-vstrb-wizard-help]').textContent = button.dataset.description || '';
            previous.disabled = current === 0;
            var last = current === stepKeys.length - 1;
            next.hidden = last;
            // Existing providers can be saved from any step; new ones only after the last step.
            if (save) save.hidden = !(last || existing);
            if (shouldScroll) form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        // The calendar mode decides which parts of the schedule apply.
        function syncMode() {
            var free = mode() === 'free';
            form.querySelectorAll('[data-vachr-appointment-free]').forEach(function (node) { node.hidden = !free; });
            form.querySelectorAll('[data-vachr-appointment-fixed]').forEach(function (node) { node.hidden = free; });
        }

        function toMinutes(value) {
            var match = /^(\d{2}):(\d{2})$/.exec(value || '');
            return match ? Number(match[1]) * 60 + Number(match[2]) : null;
        }

        function timeLabel(minutes) {
            var value = Math.max(0, Math.min(1440, minutes));
            return String(Math.floor(value / 60) % 24).padStart(2, '0') + ':' + String(value % 60).padStart(2, '0');
        }

        function syncOvertimePreviews() {
            var list = form.querySelector('.vachr-overtime-date-list');
            if (!list) return;
            var noHours = list.dataset.noHoursLabel || '';
            var free = mode() === 'free';
            var step = Math.max(1, parseInt(field('step_minutes').value, 10) || 15);
            list.querySelectorAll('[data-vachr-overtime-day]').forEach(function (dayRow) {
                var inputs = dayRow.querySelectorAll('.vachr-overtime-hours input');
                var before = Math.round(Math.max(0, Math.min(12, parseFloat(inputs[0].value) || 0)) * 60);
                var after = Math.round(Math.max(0, Math.min(12, parseFloat(inputs[1].value) || 0)) * 60);
                var preview = dayRow.querySelector('[data-vachr-overtime-preview]');
                dayRow.classList.toggle('has-overtime', before > 0 || after > 0);
                var date = dayRow.dataset.vachrOvertimeDay;
                var parsedDate = new Date(date + 'T00:00:00');
                var weekday = parsedDate.getDay() || 7;
                var starts = [];
                var ends = [];
                var rows = form.querySelectorAll('[data-vachr-appointment-row="' + (free ? 'ranges' : 'starts') + '"]');
                rows.forEach(function (scheduleRow) {
                    var dayBox = scheduleRow.querySelector('input[type="checkbox"][value="' + weekday + '"]');
                    if (!dayBox || !dayBox.checked) return;
                    var start = toMinutes(scheduleRow.querySelector('[data-vachr-appointment-start]').value);
                    if (start === null) return;
                    if (free) {
                        var end = toMinutes(scheduleRow.querySelector('[data-vachr-appointment-end]').value);
                        if (end === null || end <= start) return;
                        ends.push(end);
                    }
                    starts.push(start);
                });
                var intervals = [];
                if (starts.length) {
                    var first = Math.min.apply(null, starts);
                    var last = free ? Math.max.apply(null, ends) : Math.max.apply(null, starts);
                    if (before > 0 && first > 0) intervals.push([Math.max(0, first - before), first]);
                    var afterFrom = free ? last : last + step;
                    if (after > 0 && afterFrom < 1440) intervals.push([afterFrom, Math.min(1440, afterFrom + after)]);
                }
                if (!before && !after) {
                    preview.hidden = true;
                    preview.textContent = '';
                } else {
                    var ranges = intervals.filter(function (range) { return range[1] > range[0]; }).map(function (range) { return timeLabel(range[0]) + '–' + timeLabel(range[1]); });
                    preview.textContent = dayRow.querySelector('.vachr-overtime-date-label').textContent.trim() + ' · ' + (ranges.length ? ranges.join(' · ') : noHours);
                    preview.hidden = false;
                }
            });
        }

        function validate() {
            var d = summary.dataset;
            var errors = [];
            var add = function (step, message) { errors.push({ step: step, message: message }); };
            var free = mode() === 'free';
            if (!field('name').value.trim()) add('basics', d.errorName);
            if (free && (!field('step_minutes').value || parseInt(field('step_minutes').value, 10) < 1)) add('calendar', d.errorStep);

            var kind = free ? 'ranges' : 'starts';
            var rows = form.querySelectorAll('[data-vachr-appointment-row="' + kind + '"]');
            if (!rows.length) add('hours', d.errorNohours);
            rows.forEach(function (row) {
                var start = row.querySelector('[data-vachr-appointment-start]').value;
                var endInput = row.querySelector('[data-vachr-appointment-end]');
                var end = endInput ? endInput.value : '';
                var days = row.querySelectorAll('input[type="checkbox"]:checked').length;
                if (!start || !days || (free && (!end || end <= start))) add('hours', d.errorHours);
            });

            var box = form.querySelector('[data-vachr-appointment-newservice]');
            if (box && box.querySelector('[data-vstrb-item-name]').value.trim()) add('services', d.errorPending);
            return errors;
        }

        function showErrors(errors) {
            var list = summary.querySelector('ul');
            list.innerHTML = '';
            stepButtons.forEach(function (button) { button.classList.remove('has-error'); });
            var seen = {};
            errors.forEach(function (error) {
                if (seen[error.message]) return;
                seen[error.message] = true;
                var item = document.createElement('li');
                item.textContent = error.message;
                list.appendChild(item);
                var button = form.querySelector('[data-vstrb-wizard-go="' + error.step + '"]');
                if (button) button.classList.add('has-error');
            });
            summary.querySelector('strong').textContent = summary.dataset.errorHeading;
            summary.classList.toggle('is-visible', errors.length > 0);
        }

        stepButtons.forEach(function (button, i) {
            button.addEventListener('click', function () { showStep(i, false); });
        });
        syncOvertimePreviews();
        var clearOvertime = form.querySelector('[data-vachr-overtime-clear]');
        if (clearOvertime) clearOvertime.addEventListener('click', function () {
            if (!window.confirm(clearOvertime.dataset.confirm || '')) return;
            form.querySelectorAll('.vachr-overtime-hours input').forEach(function (input) { input.value = ''; });
            syncOvertimePreviews();
        });
        var bulkDialog = form.querySelector('[data-vachr-overtime-bulk-dialog]');
        var bulkOpen = form.querySelector('[data-vachr-overtime-bulk-open]');
        if (bulkDialog && bulkOpen) {
            var bulkFrom = bulkDialog.querySelector('[data-vachr-overtime-bulk-from]');
            var bulkTo = bulkDialog.querySelector('[data-vachr-overtime-bulk-to]');
            var bulkBefore = bulkDialog.querySelector('[data-vachr-overtime-bulk-before]');
            var bulkAfter = bulkDialog.querySelector('[data-vachr-overtime-bulk-after]');
            var bulkError = bulkDialog.querySelector('[data-vachr-overtime-bulk-error]');
            bulkOpen.addEventListener('click', function () {
                bulkError.hidden = true;
                bulkDialog.showModal();
                bulkFrom.focus();
            });
            bulkDialog.querySelector('[data-vachr-overtime-bulk-cancel]').addEventListener('click', function () { bulkDialog.close(); });
            bulkDialog.querySelector('[data-vachr-overtime-bulk-apply]').addEventListener('click', function () {
                if (bulkFrom.value === '' || bulkTo.value === '' || bulkFrom.value > bulkTo.value) {
                    bulkError.hidden = false;
                    (bulkFrom.value === '' ? bulkFrom : bulkTo).focus();
                    return;
                }
                if (!bulkBefore.checkValidity()) { bulkBefore.reportValidity(); return; }
                if (!bulkAfter.checkValidity()) { bulkAfter.reportValidity(); return; }
                var before = bulkBefore.value === '' || Number(bulkBefore.value) === 0 ? '' : String(Math.min(12, Number(bulkBefore.value)));
                var after = bulkAfter.value === '' || Number(bulkAfter.value) === 0 ? '' : String(Math.min(12, Number(bulkAfter.value)));
                var list = form.querySelector('.vachr-overtime-date-list');
                list.querySelectorAll('[data-vachr-overtime-day]').forEach(function (dayRow) {
                    var date = dayRow.dataset.vachrOvertimeDay;
                    if (date < bulkFrom.value || date > bulkTo.value) return;
                    var inputs = dayRow.querySelectorAll('.vachr-overtime-hours input');
                    inputs[0].value = before;
                    inputs[1].value = after;
                });
                syncOvertimePreviews();
                bulkDialog.close();
            });
        }
        previous.addEventListener('click', function () { showStep(current - 1, true); });
        next.addEventListener('click', function () { showStep(current + 1, true); });

        form.addEventListener('submit', function (event) {
            var errors = validate();
            showErrors(errors);
            if (!errors.length) {
                form.querySelectorAll('.vachr-overtime-hours input').forEach(function (input) {
                    if (input.value === '') input.disabled = true;
                });
                return;
            }
            event.preventDefault();
            showStep(stepKeys.indexOf(errors[0].step), true);
        });

        // Add and remove working time / start time rows.
        form.querySelectorAll('[data-vachr-appointment-add]').forEach(function (button) {
            button.addEventListener('click', function () {
				var kind = button.dataset.vachrAppointmentAdd;
                var container = form.querySelector('[data-vachr-appointment-rows="' + kind + '"]');
                var template = form.querySelector('[data-vachr-appointment-template="' + kind + '"]');
                var index = parseInt(container.dataset.nextIndex, 10) || 0;
                container.dataset.nextIndex = String(index + 1);
                var holder = document.createElement('div');
                holder.innerHTML = template.innerHTML.replace(/__IDX__/g, String(index));
                var row = holder.firstElementChild;
                container.appendChild(row);
                syncOvertimePreviews();
                row.querySelector('[data-vachr-appointment-start]').focus();
            });
        });
        form.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-vachr-appointment-remove]');
            if (remove) {
                remove.closest('[data-vachr-appointment-row]').remove();
                syncOvertimePreviews();
            }
        });
        form.addEventListener('change', function (event) {
            if (event.target.matches('[data-vachr-appointment-mode]')) syncMode();
            syncOvertimePreviews();
        });
        form.addEventListener('input', function () {
            syncOvertimePreviews();
        });

        // Inline creation of a service: stored as hidden inputs and saved with the provider.
        function hidden(name, value) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            return input;
        }

        var box = form.querySelector('[data-vachr-appointment-newservice]');
        if (box) {
            var nameInput = box.querySelector('[data-vstrb-item-name]');
            var list = box.querySelector('[data-vstrb-new-items]');
            var error = box.querySelector('[data-vstrb-item-error]');
            var index = 0;
            box.querySelector('[data-vachr-appointment-newservice-add]').addEventListener('click', function () {
                var name = nameInput.value.trim();
                error.hidden = !!name;
                if (!name) { nameInput.focus(); return; }
                var prefix = 'new_svc[' + index++ + ']';
                var chip = document.createElement('span');
                chip.className = 'vstrb-wizard-new-item';
                chip.appendChild(hidden(prefix + '[name]', name));
                chip.appendChild(hidden(prefix + '[complexity]', box.querySelector('[data-vstrb-item-complexity]').value));
                chip.appendChild(hidden(prefix + '[duration]', box.querySelector('[data-vstrb-item-duration]').value));
                chip.appendChild(hidden(prefix + '[buffer]', box.querySelector('[data-vstrb-item-buffer]').value));
                var summaryParts = [box.querySelector('[data-vstrb-item-duration]').value + ' min'];
                box.querySelectorAll('[data-vstrb-item-price]').forEach(function (input) {
                    var value = input.value.trim();
                    if (value === '') return;
                    chip.appendChild(hidden(prefix + '[prices][' + input.dataset.vstrbItemPrice + ']', value));
                    summaryParts.push(value + ' ' + input.dataset.vstrbItemPrice);
                    input.value = '';
                });
                chip.appendChild(document.createTextNode(name + ' (' + summaryParts.join(', ') + ')'));
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'button-link';
                remove.textContent = '×';
                remove.addEventListener('click', function () { chip.remove(); });
                chip.appendChild(remove);
                list.appendChild(chip);
                nameInput.value = '';
                nameInput.focus();
            });
        }

        // Enter must not save a half-finished wizard; inside the new-service box it adds the service.
        form.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || event.target.tagName === 'TEXTAREA' || event.target.tagName === 'BUTTON') return;
            event.preventDefault();
            var inBox = event.target.closest('[data-vachr-appointment-newservice]');
            if (inBox) inBox.querySelector('[data-vachr-appointment-newservice-add]').click();
        });

        var first = form.querySelector('#vachr-appointment-name');
        syncMode();
        showStep(0, false);
        if (first && !first.value) first.focus();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
