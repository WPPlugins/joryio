/**
 * Joryio - the Elementor editor's form-action panel (plugin 1.6.37).
 *
 * The Joryio action's boxes stay plain text boxes: a field ID saved before
 * keeps working as it is, and an ID nobody listed can still be typed. This
 * script only adds a list under them (an HTML datalist):
 *   - the field boxes (Email / Phone / First name / Last name / Consent and
 *     each custom attribute's Form field) list THIS form's fields, read live
 *     from the form widget's own field rows, by label and type, storing the
 *     field's ID;
 *   - each custom attribute's "Joryio attribute" box lists the workspace's
 *     attributes (name and type), read from Joryio by the plugin.
 * "Suggest from this form" fills EMPTY boxes from the field types and labels
 * (the same patterns as Joryio_Forms_Payload::SUGGEST_LABEL_PATTERNS) through
 * Elementor's own settings command, so the page shows unsaved changes and
 * nothing is saved until the merchant clicks Update.
 *
 * If Elementor changes its editor internals, the lists disappear and the
 * boxes are plain text again - nothing else depends on this file.
 *
 * @package Joryio
 */
(function ($, data) {
    'use strict';

    if (!data || typeof window.elementor === 'undefined') {
        return;
    }

    var FIELD_LIST = 'joryio-form-fields';
    var CONSENT_LIST = 'joryio-form-consent-fields';
    var ATTRIBUTE_LIST = 'joryio-workspace-attributes';
    var TARGET_CONTROLS = {
        email: 'joryio_email_field',
        phone: 'joryio_phone_field',
        first_name: 'joryio_first_name_field',
        last_name: 'joryio_last_name_field'
    };
    var attributes = Array.isArray(data.attributes) ? data.attributes : [];
    var patterns = {};
    $.each(data.patterns || {}, function (target, source) {
        try {
            patterns[target] = new RegExp('(?:' + source + ')', 'i');
        } catch (e) { /* an unsupported pattern only loses its suggestion */ }
    });

    /** The form widget the panel is editing, or null. */
    function editedContainer() {
        try {
            var page = elementor.getPanelView().getCurrentPageView();
            var view = page && page.getOption && page.getOption('editedElementView');
            var container = view && view.getContainer ? view.getContainer() : null;
            if (container && container.settings && container.settings.get('form_fields')) {
                return container;
            }
        } catch (e) { /* not a form, or another editor build */ }
        return null;
    }

    /** The form's fields: [{id, label, type}] (rows without an ID are left out). */
    function formFields(container) {
        var out = [];
        var rows = container ? container.settings.get('form_fields') : null;
        if (!rows || typeof rows.each !== 'function') {
            return out;
        }
        rows.each(function (row) {
            var id = String(row.get('custom_id') || '');
            if (id === '') {
                return;
            }
            out.push({
                id: id,
                label: String(row.get('field_label') || row.get('placeholder') || ''),
                type: String(row.get('field_type') || 'text')
            });
        });
        return out;
    }

    function fillList(id, options) {
        var $list = $('#' + id);
        if (!$list.length) {
            $list = $('<datalist>').attr('id', id).appendTo(document.body);
        }
        $list.empty();
        $.each(options, function (i, o) {
            $('<option>').attr('value', o.value).attr('label', o.label).appendTo($list);
        });
    }

    function refreshLists() {
        var fields = formFields(editedContainer());
        fillList(FIELD_LIST, $.map(fields, function (f) {
            return { value: f.id, label: (f.label ? f.label + ' - ' : '') + f.type };
        }));
        fillList(CONSENT_LIST, $.map(fields, function (f) {
            return f.type === 'acceptance' ? { value: f.id, label: (f.label ? f.label + ' - ' : '') + f.type } : null;
        }));
        fillList(ATTRIBUTE_LIST, $.map(attributes, function (a) {
            return { value: a.name, label: a.name + ' (' + a.type + ')' };
        }));
    }

    /** Point the Joryio boxes at their lists (the panel re-renders them often). */
    function attachLists(root) {
        var $root = $(root || document);
        $.each(TARGET_CONTROLS, function (target, control) {
            $root.find('input[data-setting="' + control + '"]').attr({ list: FIELD_LIST, autocomplete: 'off' });
        });
        $root.find('input[data-setting="joryio_consent_field"]').attr({ list: CONSENT_LIST, autocomplete: 'off' });
        $root.find('input[data-setting="joryio_field"]').attr({ list: FIELD_LIST, autocomplete: 'off' });
        $root.find('input[data-setting="joryio_attribute"]').attr({ list: ATTRIBUTE_LIST, autocomplete: 'off' });
    }

    function suggestionFor(field) {
        if (field.type === 'email') {
            return 'email';
        }
        if (field.type === 'tel') {
            return 'phone';
        }
        if (field.type !== 'text' && field.type !== '') {
            return '';
        }
        var text = field.label + ' ' + field.id;
        var found = '';
        $.each(patterns, function (target, re) {
            if (!found && re.test(text)) {
                found = target;
            }
        });
        return found;
    }

    function notify(message) {
        if (window.elementor && elementor.notifications && elementor.notifications.showToast) {
            elementor.notifications.showToast({ message: message });
        }
    }

    function suggest() {
        var container = editedContainer();
        if (!container) {
            return;
        }
        var settings = {};
        var used = {};
        $.each(TARGET_CONTROLS, function (target, control) {
            var current = String(container.settings.get(control) || '');
            if (current !== '') {
                used[current] = true;
            }
        });
        $.each(formFields(container), function (i, field) {
            var target = suggestionFor(field);
            var control = TARGET_CONTROLS[target];
            if (!control || used[field.id] || settings[control] !== undefined) {
                return;
            }
            var current = String(container.settings.get(control) || '');
            // Fill only an empty box - and the Email box's default "email"
            // when the form has no field with that ID.
            var stale = control === 'joryio_email_field' && current === 'email'
                && !formFields(container).some(function (f) { return f.id === 'email'; });
            if (current === '' || stale) {
                settings[control] = field.id;
                used[field.id] = true;
            }
        });
        if ($.isEmptyObject(settings)) {
            notify(data.strings.nothingToSuggest);
            return;
        }
        // Elementor's own command: the page is marked changed, Update saves it.
        window.$e.run('document/elements/settings', {
            container: container,
            settings: settings,
            options: { external: true }
        });
        notify(data.strings.suggested);
    }

    function refreshAttributes() {
        $.post(data.ajaxUrl, { action: 'joryio_form_attributes', nonce: data.nonce }).done(function (res) {
            if (res && res.success && res.data && Array.isArray(res.data.attributes)) {
                attributes = res.data.attributes;
                refreshLists();
                notify(data.strings.refreshed);
            } else {
                notify(data.strings.refreshFailed);
            }
        }).fail(function () {
            notify(data.strings.refreshFailed);
        });
    }

    var started = false;
    function start() {
        if (started || !elementor.channels || !elementor.hooks) {
            return;
        }
        started = true;
        elementor.channels.editor.on('joryio:forms:suggest', suggest);
        elementor.channels.editor.on('joryio:forms:refresh', refreshAttributes);

        elementor.hooks.addAction('panel/open_editor/widget/form', function (panel) {
            refreshLists();
            var rows = editedContainer() ? editedContainer().settings.get('form_fields') : null;
            if (rows && typeof rows.on === 'function') {
                // The form's field rows change while the panel is open.
                rows.off('add remove change', refreshLists);
                rows.on('add remove change', refreshLists);
            }
            attachLists(panel.$el);
            if (window.MutationObserver && panel.$el && panel.$el[0] && !panel.$el[0].joryioObserved) {
                panel.$el[0].joryioObserved = true;
                new MutationObserver(function () {
                    attachLists(panel.$el);
                }).observe(panel.$el[0], { childList: true, subtree: true });
            }
        });
    }

    $(window).on('elementor:init', start);
    // Loaded after the editor started: start now.
    start();
})(jQuery, window.joryioElementorForms);
