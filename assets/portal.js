(function () {
    'use strict';

    var STORE_KEY = 'eltnhs-form-memory';
    var MAX_AGE = 120000;
    var SKIP_TYPES = ['hidden', 'password', 'file', 'submit', 'button', 'reset', 'image'];

    function signature(form) {
        var action = new URL(form.getAttribute('action') || window.location.pathname, window.location.href).pathname;
        var hidden = Array.prototype.filter.call(form.elements, function (el) {
            return el.type === 'hidden' && el.name && el.name !== 'csrf_token';
        }).map(function (el) {
            return el.name + '=' + el.value;
        }).sort();
        return action + '|' + hidden.join('&');
    }

    function rememberForm(form) {
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') {
            return;
        }
        var values = {};
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.disabled || SKIP_TYPES.indexOf(el.type) !== -1) {
                return;
            }
            values[el.name] = values[el.name] || [];
            if (el.type === 'checkbox' || el.type === 'radio') {
                if (el.checked) {
                    values[el.name].push(el.value);
                }
            } else if (el.multiple) {
                Array.prototype.forEach.call(el.selectedOptions, function (option) {
                    values[el.name].push(option.value);
                });
            } else {
                values[el.name].push(el.value);
            }
        });
        try {
            sessionStorage.setItem(STORE_KEY, JSON.stringify({
                page: window.location.pathname,
                signature: signature(form),
                values: values,
                at: Date.now()
            }));
        } catch (error) {}
    }

    function pageHasError() {
        return !!document.querySelector('.main-content .alert-danger, body > .container .alert-danger, .alert-danger');
    }

    function fireChange(el) {
        if (!el.hasAttribute('onchange')) {
            el.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function restoreForm(saved) {
        var forms = Array.prototype.filter.call(document.forms, function (form) {
            return signature(form) === saved.signature;
        });
        if (!forms.length) {
            return;
        }
        var form = forms[0];
        var pending = [];
        var seen = {};

        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || SKIP_TYPES.indexOf(el.type) !== -1 || !(el.name in saved.values)) {
                return;
            }
            var values = saved.values[el.name];
            if (el.type === 'checkbox' || el.type === 'radio') {
                var checked = values.indexOf(el.value) !== -1;
                if (el.checked !== checked) {
                    el.checked = checked;
                    fireChange(el);
                }
            } else if (el.multiple) {
                Array.prototype.forEach.call(el.options, function (option) {
                    option.selected = values.indexOf(option.value) !== -1;
                });
            } else {
                var index = seen[el.name] || 0;
                seen[el.name] = index + 1;
                var value = values[index] !== undefined ? values[index] : '';
                if (el.tagName === 'SELECT') {
                    pending.push({ el: el, value: value });
                } else {
                    el.value = value;
                }
            }
        });

        var attempts = 0;
        (function applySelects() {
            pending = pending.filter(function (item) {
                var exists = Array.prototype.some.call(item.el.options, function (option) {
                    return option.value === item.value;
                });
                if (!exists) {
                    return true;
                }
                if (item.el.value !== item.value) {
                    item.el.value = item.value;
                    fireChange(item.el);
                }
                return false;
            });
            if (pending.length && attempts++ < 40) {
                setTimeout(applySelects, 150);
            }
        })();

        var parent = form.parentElement;
        while (parent) {
            if (parent.tagName === 'DETAILS') {
                parent.open = true;
            }
            parent = parent.parentElement;
        }

        setTimeout(function () {
            validateForm(form, false);
        }, 700);
    }

    function colorTextMarks(root) {
        Array.prototype.forEach.call(root.querySelectorAll('label, .form-label'), function (label) {
            if (label.querySelector('.required-mark')) {
                return;
            }
            var walker = document.createTreeWalker(label, NodeFilter.SHOW_TEXT);
            var last = null;
            while (walker.nextNode()) {
                if (walker.currentNode.nodeValue.trim() !== '') {
                    last = walker.currentNode;
                }
            }
            if (!last || !/\*\s*$/.test(last.nodeValue)) {
                return;
            }
            last.nodeValue = last.nodeValue.replace(/\s*\*\s*$/, '');
            var mark = document.createElement('span');
            mark.className = 'required-mark';
            mark.setAttribute('aria-hidden', 'true');
            mark.textContent = ' *';
            last.parentNode.insertBefore(mark, last.nextSibling);
        });
    }

    function markRequired(root) {
        Array.prototype.forEach.call(root.querySelectorAll('input[required], select[required], textarea[required]'), function (field) {
            if (field.type === 'hidden') {
                return;
            }
            var label = null;
            if (field.id) {
                label = document.querySelector('label[for="' + CSS.escape(field.id) + '"]');
            }
            if (!label) {
                label = field.closest('label');
            }
            if (!label && field.parentElement) {
                label = field.parentElement.querySelector('.form-label, label');
                if (label && label.compareDocumentPosition(field) & Node.DOCUMENT_POSITION_PRECEDING) {
                    label = null;
                }
            }
            if (!label || label.querySelector('.required-mark') || /\*\s*$/.test(label.textContent)) {
                return;
            }
            var mark = document.createElement('span');
            mark.className = 'required-mark';
            mark.setAttribute('aria-hidden', 'true');
            mark.textContent = ' *';
            label.appendChild(mark);
        });
    }

    var FIELD_RULES = [
        {
            names: ['contact_number', 'student_contact_number', 'father_contact_number', 'mother_contact_number', 'guardian_contact_number', 'parent_contact', 'parent_guardian_contact', 'emergency_contact_number'],
            attrs: { type: 'tel', inputmode: 'numeric', maxlength: '11', pattern: '09[0-9]{9}', placeholder: '09XXXXXXXXX', title: '11 digits starting with 09, for example 09171234567' },
            digitsOnly: true,
            length: 11,
            unit: 'digits',
            prefix: '09'
        },
        {
            names: ['email', 'student_email', 'parent_email', 'parent_guardian_email'],
            attrs: { type: 'email', maxlength: '120', pattern: '[^@\\s]+@[^@\\s]+\\.[A-Za-z]{2,}', placeholder: 'name@example.com', title: 'A valid email address, for example name@example.com' }
        },
        {
            names: ['student_lrn'],
            attrs: { inputmode: 'numeric', maxlength: '12', pattern: '[0-9]{12}', placeholder: '12 digits', title: 'The LRN is exactly 12 digits' },
            digitsOnly: true,
            length: 12,
            unit: 'digits',
            postOnly: true
        },
        {
            names: ['employee_number'],
            attrs: { inputmode: 'numeric', maxlength: '7', pattern: '[0-9]{7}', placeholder: '7 digits', title: 'The employee number is exactly 7 digits' },
            digitsOnly: true,
            length: 7,
            unit: 'digits',
            postOnly: true
        },
        {
            names: ['psa_birth_certificate_no'],
            attrs: { maxlength: '14', pattern: '[A-Za-z0-9]{14}', placeholder: '14 characters', title: 'The PSA Birth Reference Number (BReN) is exactly 14 letters or digits' },
            upper: true,
            length: 14,
            unit: 'characters'
        }
    ];

    function applyFieldRules(root) {
        FIELD_RULES.forEach(function (rule) {
            rule.names.forEach(function (name) {
                Array.prototype.forEach.call(root.querySelectorAll('input[name="' + name + '"]'), function (field) {
                    if (field.hasAttribute('data-free-format') || field.type === 'hidden') {
                        return;
                    }
                    if (rule.postOnly && (!field.form || (field.form.getAttribute('method') || 'get').toLowerCase() !== 'post')) {
                        return;
                    }
                    if (rule.length) {
                        field.setAttribute('data-exact-length', String(rule.length));
                    }
                    if (rule.unit) {
                        field.setAttribute('data-unit', rule.unit);
                    }
                    if (rule.prefix) {
                        field.setAttribute('data-prefix', rule.prefix);
                    }
                    Object.keys(rule.attrs).forEach(function (attr) {
                        if (attr === 'placeholder' && field.getAttribute('placeholder')) {
                            return;
                        }
                        if (attr === 'type') {
                            field.type = rule.attrs.type;
                        } else {
                            field.setAttribute(attr, rule.attrs[attr]);
                        }
                    });
                    if (rule.digitsOnly) {
                        field.addEventListener('input', function () {
                            var clean = field.value.replace(/\D/g, '');
                            if (clean !== field.value) {
                                field.value = clean;
                            }
                        });
                    }
                    if (rule.upper) {
                        field.addEventListener('input', function () {
                            var clean = field.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
                            if (clean !== field.value) {
                                field.value = clean;
                            }
                        });
                    }
                });
            });
        });
    }

    function fieldLabelText(field) {
        var label = null;
        if (field.type === 'radio' || field.type === 'checkbox') {
            var group = field.closest('fieldset');
            var legend = group ? group.querySelector('legend') : null;
            if (field.type === 'radio') {
                if (legend) {
                    label = legend;
                } else {
                    var holder = field.closest('.form-check');
                    holder = holder ? holder.parentElement : null;
                    label = holder ? holder.querySelector('.form-label') : null;
                }
            }
        }
        if (!label && field.id) {
            label = document.querySelector('label[for="' + CSS.escape(field.id) + '"]');
        }
        if (!label) {
            label = field.closest('label');
        }
        if (!label && field.parentElement) {
            var candidate = field.closest('.input-group') ? field.closest('.input-group').parentElement : field.parentElement;
            label = candidate ? candidate.querySelector('.form-label, label') : null;
        }
        var text = label ? label.textContent : (field.getAttribute('aria-label') || field.getAttribute('placeholder') || field.name || 'This field');
        text = text.replace(/\*/g, '').replace(/\s+/g, ' ').trim();
        if (text.length > 70) {
            text = text.slice(0, 67) + '...';
        }
        return text || 'This field';
    }

    function emailProblem(value) {
        if (value.indexOf('@') === -1) {
            return 'The email address is missing the @ sign. Use a format like name@example.com.';
        }
        var parts = value.split('@');
        if (parts.length > 2) {
            return 'The email address can only have one @ sign.';
        }
        if (parts[0] === '') {
            return 'Add the name before the @ sign, for example name@example.com.';
        }
        if (!/\.[A-Za-z]{2,}$/.test(parts[1])) {
            return 'The email address needs a complete domain after the @ sign, such as gmail.com or deped.gov.ph.';
        }
        if (/\s/.test(value)) {
            return 'Remove the spaces from the email address.';
        }
        return 'Enter a valid email address, for example name@example.com.';
    }

    function describeProblem(field) {
        var v = field.validity;
        var value = field.value || '';
        var hint = field.getAttribute('title') || '';
        if (v.valueMissing) {
            if (field.type === 'checkbox') {
                return 'Tick this box to continue.';
            }
            if (field.type === 'radio') {
                return 'Choose one of the options.';
            }
            if (field.type === 'file') {
                return 'Attach this file before submitting.';
            }
            if (field.tagName === 'SELECT') {
                return 'Choose an option from the list.';
            }
            return 'This field is required. Please fill it in.';
        }
        if (v.badInput) {
            if (field.type === 'number') {
                return 'Enter numbers only.';
            }
            if (field.type === 'date' || field.type === 'datetime-local' || field.type === 'time') {
                return 'Enter a complete, valid date or time.';
            }
            return 'The value entered is not valid.';
        }
        if (field.type === 'email' && (v.typeMismatch || v.patternMismatch)) {
            return emailProblem(value.trim());
        }
        if (v.typeMismatch) {
            if (field.type === 'url') {
                return 'Enter a full web address starting with http:// or https://.';
            }
            return 'The value is not in the right format.' + (hint ? ' ' + hint + '.' : '');
        }
        if (v.patternMismatch || v.tooShort) {
            var exact = parseInt(field.getAttribute('data-exact-length') || '0', 10);
            var unit = field.getAttribute('data-unit') || 'characters';
            var prefix = field.getAttribute('data-prefix') || '';
            var tail = hint ? ' ' + hint.replace(/\.$/, '') + '.' : '';
            if (exact && value.length < exact) {
                return 'Incomplete: you entered ' + value.length + ' of ' + exact + ' ' + unit + '.' + tail;
            }
            if (exact && value.length > exact) {
                return 'Too long: you entered ' + value.length + ' ' + unit + ', but exactly ' + exact + ' are needed.';
            }
            if (prefix && value.indexOf(prefix) !== 0) {
                return 'The number must start with ' + prefix + '.' + tail;
            }
            if (v.tooShort) {
                return 'Too short: use at least ' + field.minLength + ' characters (you entered ' + value.length + ').';
            }
            if (unit === 'characters' && exact) {
                return 'Use letters and digits only.' + tail;
            }
            return hint ? hint.replace(/\.$/, '') + '.' : 'The value does not match the required format.';
        }
        if (v.tooLong) {
            return 'Too long: use at most ' + field.maxLength + ' characters (you entered ' + value.length + ').';
        }
        var isDate = field.type === 'date' || field.type === 'datetime-local' || field.type === 'time' || field.type === 'month';
        if (v.rangeUnderflow) {
            return isDate ? 'Choose a date on or after ' + field.min + '.' : 'Enter a value of at least ' + field.min + '.';
        }
        if (v.rangeOverflow) {
            return isDate ? 'Choose a date on or before ' + field.max + '.' : 'Enter a value no higher than ' + field.max + '.';
        }
        if (v.stepMismatch) {
            return field.type === 'number' && (field.step === '1' || field.step === '') ? 'Enter a whole number.' : 'Enter a value in steps of ' + field.step + '.';
        }
        return field.validationMessage || 'Please check this field.';
    }

    function validatable(field) {
        return field && field.willValidate && !field.disabled && field.type !== 'hidden' && field.type !== 'submit' && field.type !== 'button' && field.type !== 'reset' && field.type !== 'image';
    }

    function radioGroup(field) {
        if (field.type !== 'radio' || !field.name) {
            return [field];
        }
        var scope = field.form || document;
        return Array.prototype.filter.call(scope.querySelectorAll('input[type="radio"]'), function (radio) {
            return radio.name === field.name;
        });
    }

    function feedbackAnchor(field) {
        if (field.type === 'radio') {
            var group = radioGroup(field);
            var last = group[group.length - 1];
            return last.closest('.form-check') || last;
        }
        if (field.type === 'checkbox') {
            return field.closest('.form-check') || field;
        }
        return field.closest('.input-group') || field;
    }

    function feedbackId(field) {
        var key = field.id || (field.name || 'field').replace(/[^A-Za-z0-9_-]/g, '_');
        return 'feedback-' + key;
    }

    function showProblem(field, message) {
        var group = radioGroup(field);
        group.forEach(function (member) {
            member.classList.add('is-invalid');
            member.setAttribute('aria-invalid', 'true');
        });
        var anchor = feedbackAnchor(field);
        var box = anchor.nextElementSibling;
        if (!box || !box.classList.contains('field-feedback')) {
            box = document.createElement('div');
            box.className = 'invalid-feedback d-block field-feedback';
            box.id = feedbackId(field);
            box.setAttribute('role', 'alert');
            anchor.parentNode.insertBefore(box, anchor.nextSibling);
        }
        box.textContent = message;
        group.forEach(function (member) {
            member.setAttribute('aria-describedby', box.id);
        });
    }

    function clearProblem(field) {
        var group = radioGroup(field);
        group.forEach(function (member) {
            member.classList.remove('is-invalid');
            member.removeAttribute('aria-invalid');
            if (member.getAttribute('aria-describedby') === feedbackId(field)) {
                member.removeAttribute('aria-describedby');
            }
        });
        var anchor = feedbackAnchor(field);
        var box = anchor.nextElementSibling;
        if (box && box.classList.contains('field-feedback')) {
            box.remove();
        }
    }

    function checkField(field) {
        if (!validatable(field)) {
            return true;
        }
        if (field.validity.valid) {
            clearProblem(field);
            return true;
        }
        showProblem(field, describeProblem(field));
        return false;
    }

    function invalidFields(form) {
        var seen = {};
        return Array.prototype.filter.call(form.elements, function (field) {
            if (!validatable(field) || field.validity.valid) {
                return false;
            }
            if (field.type === 'radio') {
                if (seen[field.name]) {
                    return false;
                }
                seen[field.name] = true;
            }
            return true;
        });
    }

    function revealField(field) {
        var parent = field.parentElement;
        while (parent) {
            if (parent.tagName === 'DETAILS') {
                parent.open = true;
            }
            parent = parent.parentElement;
        }
    }

    function updateSummary(form, fields) {
        var summary = form.querySelector(':scope > .form-error-summary');
        if (!fields.length) {
            if (summary) {
                summary.remove();
            }
            return;
        }
        if (!summary) {
            summary = document.createElement('div');
            summary.className = 'alert alert-danger form-error-summary';
            summary.setAttribute('role', 'alert');
            form.insertBefore(summary, form.firstElementChild);
        }
        summary.textContent = '';
        var title = document.createElement('div');
        title.className = 'fw-semibold';
        title.textContent = fields.length === 1 ? 'One field needs to be corrected before you can submit:' : fields.length + ' fields need to be corrected before you can submit:';
        summary.appendChild(title);
        var list = document.createElement('ul');
        list.className = 'mb-0 mt-1 form-error-list';
        fields.slice(0, 12).forEach(function (field) {
            var item = document.createElement('li');
            var link = document.createElement('a');
            link.href = '#';
            link.className = 'alert-link';
            link.textContent = fieldLabelText(field);
            link.addEventListener('click', function (event) {
                event.preventDefault();
                revealField(field);
                field.scrollIntoView({ behavior: 'smooth', block: 'center' });
                field.focus({ preventScroll: true });
            });
            item.appendChild(link);
            list.appendChild(item);
        });
        if (fields.length > 12) {
            var more = document.createElement('li');
            more.textContent = 'and ' + (fields.length - 12) + ' more highlighted below.';
            list.appendChild(more);
        }
        summary.appendChild(list);
    }

    function validateForm(form, focusFirst) {
        var fields = invalidFields(form);
        Array.prototype.forEach.call(form.elements, function (field) {
            if (validatable(field) && field.classList.contains('is-invalid') && field.validity.valid) {
                clearProblem(field);
            }
        });
        fields.forEach(function (field) {
            showProblem(field, describeProblem(field));
        });
        updateSummary(form, fields);
        if (focusFirst && fields.length) {
            var first = fields[0];
            revealField(first);
            first.scrollIntoView({ behavior: 'smooth', block: 'center' });
            first.focus({ preventScroll: true });
        }
        return fields.length === 0;
    }

    var pendingForms = [];

    document.addEventListener('invalid', function (event) {
        var field = event.target;
        var form = field.form;
        event.preventDefault();
        if (!form) {
            showProblem(field, describeProblem(field));
            return;
        }
        if (pendingForms.indexOf(form) === -1) {
            pendingForms.push(form);
            setTimeout(function () {
                pendingForms.splice(pendingForms.indexOf(form), 1);
                validateForm(form, true);
            }, 0);
        }
    }, true);

    function liveCheck(event) {
        var field = event.target;
        if (!validatable(field) || !field.form) {
            return;
        }
        var flagged = field.classList.contains('is-invalid');
        if (!flagged && event.type !== 'focusout') {
            return;
        }
        if (!flagged && (field.value === '' || field.validity.valueMissing)) {
            return;
        }
        if (!flagged && !(field.hasAttribute('pattern') || field.type === 'email' || field.type === 'url' || field.hasAttribute('minlength') || field.hasAttribute('min') || field.hasAttribute('max'))) {
            return;
        }
        checkField(field);
        var summary = field.form.querySelector(':scope > .form-error-summary');
        if (summary) {
            updateSummary(field.form, invalidFields(field.form).filter(function (item) {
                return item.classList.contains('is-invalid');
            }));
        }
    }

    var pointerDown = false;
    var queuedChecks = [];

    document.addEventListener('mousedown', function () {
        pointerDown = true;
    }, true);

    document.addEventListener('mouseup', function () {
        pointerDown = false;
        var queued = queuedChecks.splice(0);
        setTimeout(function () {
            queued.forEach(liveCheck);
        }, 0);
    }, true);

    document.addEventListener('input', liveCheck);
    document.addEventListener('change', liveCheck);
    document.addEventListener('focusout', function (event) {
        if (pointerDown) {
            queuedChecks.push({ target: event.target, type: 'focusout' });
            return;
        }
        liveCheck(event);
    });

    document.addEventListener('submit', function (event) {
        if (event.target.tagName === 'FORM') {
            rememberForm(event.target);
        }
    }, true);

    var saved = null;
    try {
        saved = JSON.parse(sessionStorage.getItem(STORE_KEY) || 'null');
        sessionStorage.removeItem(STORE_KEY);
    } catch (error) {}

    applyFieldRules(document);
    colorTextMarks(document);
    markRequired(document);

    if (saved && saved.page === window.location.pathname && Date.now() - saved.at < MAX_AGE && pageHasError()) {
        restoreForm(saved);
    }
})();

(function () {
    'use strict';

    var modal = document.querySelector('[data-print-modal]');
    var frame = document.querySelector('[data-print-frame]');

    function closePrintModal() {
        if (!modal) {
            return;
        }
        modal.hidden = true;
        frame.removeAttribute('src');
        document.body.classList.remove('modal-open-lock');
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest('[data-print-preview]');
        if (!link || !modal) {
            return;
        }
        event.preventDefault();
        var url = new URL(link.getAttribute('href'), window.location.href);
        url.searchParams.set('print_frame', '1');
        frame.src = url.toString();
        modal.hidden = false;
        document.body.classList.add('modal-open-lock');
    });

    if (modal) {
        modal.querySelector('[data-print-now]').addEventListener('click', function () {
            if (frame.contentWindow) {
                frame.contentWindow.focus();
                frame.contentWindow.print();
            }
        });
        modal.querySelector('[data-print-close]').addEventListener('click', closePrintModal);
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closePrintModal();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) {
                closePrintModal();
            }
        });
    }

    var notify = document.querySelector('[data-notify]');
    if (!notify) {
        return;
    }

    var endpoint = notify.getAttribute('data-url');
    var csrf = notify.getAttribute('data-csrf');
    var toggle = notify.querySelector('.notify-toggle');
    var panel = notify.querySelector('[data-notify-panel]');
    var list = notify.querySelector('[data-notify-list]');
    var countBadge = notify.querySelector('[data-notify-count]');
    var markAll = notify.querySelector('[data-notify-mark-all]');

    function setCount(count) {
        countBadge.textContent = count;
        countBadge.classList.toggle('text-bg-danger', count > 0);
        countBadge.classList.toggle('text-bg-light', count === 0);
        markAll.hidden = count === 0;
    }

    function fetchJson(url, options) {
        return fetch(url, options || { credentials: 'same-origin' }).then(function (response) {
            var type = response.headers.get('Content-Type') || '';
            if (!response.ok || type.indexOf('application/json') === -1) {
                throw new Error('Unavailable');
            }
            return response.json();
        });
    }

    function post(fields) {
        var body = new URLSearchParams(fields);
        body.set('csrf_token', csrf);
        body.set('format', 'json');
        return fetchJson(endpoint, { method: 'POST', credentials: 'same-origin', body: body });
    }

    function renderItems(items) {
        list.textContent = '';
        if (!items.length) {
            var empty = document.createElement('div');
            empty.className = 'notify-empty';
            empty.textContent = 'No notifications yet.';
            list.appendChild(empty);
            return;
        }
        items.forEach(function (item) {
            var row = document.createElement('a');
            row.className = 'notify-item' + (item.unread ? ' is-unread' : '');
            row.href = item.url || endpoint;

            var title = document.createElement('strong');
            title.textContent = item.title;
            var message = document.createElement('span');
            message.textContent = item.message;
            var time = document.createElement('small');
            time.textContent = item.time;

            row.appendChild(title);
            row.appendChild(message);
            row.appendChild(time);

            row.addEventListener('click', function (event) {
                if (!item.unread) {
                    return;
                }
                event.preventDefault();
                var target = row.href;
                post({ read_id: item.id }).then(function (data) {
                    setCount(data.count);
                }).catch(function () {}).then(function () {
                    window.location.href = target;
                });
            });

            list.appendChild(row);
        });
    }

    function loadItems() {
        fetchJson(endpoint + '?format=json&items=1').then(function (data) {
            setCount(data.count);
            renderItems(data.items);
        }).catch(function () {
            list.textContent = '';
            var failed = document.createElement('div');
            failed.className = 'notify-empty';
            failed.textContent = 'Could not load notifications.';
            list.appendChild(failed);
        });
    }

    function refreshCount() {
        fetchJson(endpoint + '?format=json').then(function (data) {
            setCount(data.count);
            if (!panel.hidden) {
                loadItems();
            }
        }).catch(function () {});
    }

    function closePanel() {
        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function (event) {
        event.preventDefault();
        if (panel.hidden) {
            panel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            loadItems();
        } else {
            closePanel();
        }
    });

    markAll.addEventListener('click', function () {
        post({ mark_all: '1' }).then(function (data) {
            setCount(data.count);
            loadItems();
        }).catch(function () {});
    });

    document.addEventListener('click', function (event) {
        if (!panel.hidden && !notify.contains(event.target)) {
            closePanel();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !panel.hidden) {
            closePanel();
        }
    });

    setCount(parseInt(countBadge.textContent, 10) || 0);
    setInterval(function () {
        if (!document.hidden) {
            refreshCount();
        }
    }, 30000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshCount();
        }
    });
})();