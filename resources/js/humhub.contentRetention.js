/**
 * Content Retention: the settings form of the administration page, the
 * filter of the log and the selection in the list of a space.
 *
 * @license AGPL-3.0-or-later
 */
humhub.module('contentRetention', function (module, require, $) {
    var modal = require('ui.modal');

    /**
     * The settings form carries its data in attributes:
     * - data-templates: the sentences of the summary, with placeholders
     * - data-defaults: the default value of every field
     * - data-saved-mode, data-delete-mode, data-simulate-mode, data-created
     * - data-confirm: the question asked when switching to deletion
     */
    var initSettings = function (form) {
        var templates = form.data('templates') || {};
        var defaults = form.data('defaults') || {};
        var confirmed = false;

        var value = function (name) {
            return form.find('[name="ConfigureForm[' + name + ']"]').not('[type=hidden]').val();
        };
        var days = function (name) {
            return String(Math.max(0, parseInt(value(name), 10) || 0));
        };
        var summary = function () {
            var mode = value('mode');
            var rule = mode === form.data('simulate-mode') ? templates[mode]
                : templates[mode + '-' + (value('ageBasis') === form.data('created') ? 'created' : 'activity')];
            var limits = days('maxRetentionDays') !== '0' ? templates.limits : templates['limits-open'];
            var text = (rule || '') + ' ' + (limits || '');
            $.each({days: 'retentionDays', noticeDays: 'noticeDays', min: 'minRetentionDays', max: 'maxRetentionDays', minNotice: 'minNoticeDays'}, function (key, name) {
                text = text.split('{' + key + '}').join(days(name));
            });
            $('#content-retention-summary').text(text);
        };
        var update = function () {
            $('#content-retention-deletion-warning').toggle(value('mode') === form.data('delete-mode'));
            summary();
        };

        // HumHub's own confirmation dialog; the form is sent again once confirmed.
        form.on('beforeSubmit', function () {
            if (confirmed || value('mode') !== form.data('delete-mode') || form.data('saved-mode') === form.data('delete-mode')) {
                return true;
            }
            modal.confirm({body: form.data('confirm')}).then(function (yes) {
                if (yes) {
                    confirmed = true;
                    form.trigger('submit');
                }
            });
            return false;
        });
        form.on('change input', 'select, input', function () {
            update();
            $('#content-retention-defaults-note').hide();
        });
        // Default values: put in the form only, applied when saved.
        $('#content-retention-defaults').on('click', function () {
            $.each(defaults, function (name, def) {
                var many = form.find('[name="ConfigureForm[' + name + '][]"]');
                if (many.is(':checkbox')) {
                    many.each(function () {
                        this.checked = def.indexOf(this.value) !== -1;
                    });
                    return;
                }
                var field = form.find('[name="ConfigureForm[' + name + ']"]').not('[type=hidden]');
                if (field.is(':checkbox')) {
                    field.prop('checked', !!def);
                } else {
                    field.val(def === false ? '' : def).trigger('change');
                }
            });
            update();
            $('#content-retention-defaults-note').show();
        });
        update();
    };

    /** The list of a space: "Keep selected", with the number of content chosen. */
    var initSelection = function (form) {
        var boxes = $('input.cr-one');
        var all = $('input.cr-all');
        var button = form.find('[type=submit]');
        var confirmed = false;

        var update = function () {
            var count = boxes.filter(':checked').length;
            button.prop('disabled', count === 0).find('.cr-count').text(count > 0 ? '(' + count + ')' : '');
            all.prop('checked', count > 0 && count === boxes.length)
                .prop('indeterminate', count > 0 && count < boxes.length);
        };
        all.on('change', function () {
            boxes.prop('checked', this.checked);
            update();
        });
        boxes.on('change', update);
        form.on('submit', function (event) {
            if (confirmed) {
                return;
            }
            event.preventDefault();
            modal.confirm({body: form.data('confirm-text')}).then(function (yes) {
                if (yes) {
                    confirmed = true;
                    form[0].submit();
                }
            });
        });
        update();
    };

    var init = function () {
        $('#content-retention-keep').each(function () {
            initSelection($(this));
        });
        $('#content-retention-settings').each(function () {
            initSettings($(this));
        });
        // The log filter applies as soon as a choice changes.
        $('#content-retention-log-filter').on('change', 'select', function () {
            this.form.submit();
        });
    };

    module.export({
        init: init,
        initOnPjaxLoad: true,
    });
});
