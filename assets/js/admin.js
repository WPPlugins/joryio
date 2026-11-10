/**
 * Joryio Admin JavaScript
 *
 * @package Joryio
 */

(function($) {
    'use strict';

    var JoryioAdmin = {
        /**
         * Initialize
         */
        init: function() {
            this.bindEvents();
        },

        /**
         * Bind events
         */
        bindEvents: function() {
            $('#joryio-connect-form').on('submit', this.handleConnect);
            $('#joryio-disconnect').on('click', this.handleDisconnect);
            $('#joryio-test-connection').on('click', this.handleTestConnection);
            $(document).on('click', '.joryio-suggest-mapping', this.handleSuggestMapping);
            $(document).on('change', '.joryio-list-select', this.handleListChange);
            $(document).on('change input', '.joryio-form-block .joryio-fixed-consent-text, .joryio-form-block .joryio-signup-subscribe, .joryio-form-block input[type=radio]', this.handleTextConsentChange);
        },

        /**
         * Forms tab (1.6.41): a signup form shows its subscribe switch; on,
         * its channels and its consent text (required), with a warning while
         * the text is empty (the form then subscribes nobody). The page
         * renders the same state on load.
         */
        handleTextConsentChange: function() {
            var $block = $(this).closest('.joryio-form-block');
            var signup = $block.find('input[type=radio][value=signup]').is(':checked');
            var on = $block.find('.joryio-signup-subscribe').is(':checked');
            var empty = $.trim($block.find('.joryio-fixed-consent-text').val() || '') === '';
            $block.find('.joryio-signup-switch').prop('hidden', !signup);
            $block.find('.joryio-subscribe-block').prop('hidden', signup && !on);
            $block.find('.joryio-text-consent').prop('hidden', !signup);
            $block.find('.joryio-signup-text-missing').prop('hidden', !(signup && on && empty));
        },

        /**
         * Forms tab (1.6.38): a list covers its own channels - show its
         * "This list covers" line; no list - show the channel choices.
         */
        handleListChange: function() {
            var $block = $(this).closest('.joryio-form-block');
            var id = $(this).val();
            $block.find('.joryio-list-covers').each(function() {
                $(this).prop('hidden', $(this).data('list') !== id);
            });
            $block.find('.joryio-channel-choice').prop('hidden', id !== '');
        },

        /**
         * Forms tab (1.6.37): fill the "Send as" of fields still set to "Do
         * not send" with the suggestion the page computed from the field's
         * type and name (data-suggest) - one field per target, never over a
         * target already chosen. Nothing is saved until "Save form settings".
         */
        handleSuggestMapping: function(e) {
            e.preventDefault();
            var $block = $(this).closest('.joryio-form-block');
            var $selects = $block.find('select.joryio-map-target');
            var taken = {};
            $selects.each(function() {
                taken[$(this).val()] = true;
            });
            var filled = 0;
            $selects.each(function() {
                var $s = $(this);
                var suggest = $s.data('suggest');
                if (suggest && $s.val() === 'ignore' && !taken[suggest]) {
                    $s.val(suggest).trigger('change');
                    taken[suggest] = true;
                    filled++;
                }
            });
            var strings = joryioAdmin.strings;
            $block.find('.joryio-suggest-result').text(filled ? strings.suggested : strings.nothingToSuggest);
        },

        /**
         * Handle the Test connection button (connected state only): asks
         * Joryio whether it accepts this site's key and has it connected.
         *
         * @param {Event} e Click event
         */
        handleTestConnection: function(e) {
            e.preventDefault();

            var $button = $(this);
            $button.prop('disabled', true).text(joryioAdmin.strings.testing);

            $.ajax({
                url: joryioAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'joryio_test_connection',
                    nonce: joryioAdmin.nonce
                },
                success: function(response) {
                    JoryioAdmin.showNotice(response.success ? 'success' : 'error', response.data.message);
                },
                error: function() {
                    JoryioAdmin.showNotice('error', joryioAdmin.strings.error);
                },
                complete: function() {
                    $button.prop('disabled', false).text(joryioAdmin.strings.testConnection);
                }
            });
        },

        /**
         * Handle connect form submission
         *
         * @param {Event} e Form submit event
         */
        handleConnect: function(e) {
            e.preventDefault();

            var $form = $(this);
            var $button = $form.find('button[type="submit"]');
            var $apiKeyInput = $('#joryio_api_key');
            var apiKey = $apiKeyInput.val().trim();
            var apiEndpoint = $('#joryio_api_endpoint').val().trim();

            if (!apiKey) {
                JoryioAdmin.showNotice('error', 'Please enter your API key.');
                return;
            }

            // Validate API key format
            if (!apiKey.startsWith('jry_wc_')) {
                JoryioAdmin.showNotice('error', 'Invalid API key format. It should start with jry_wc_');
                return;
            }

            $button.prop('disabled', true).text(joryioAdmin.strings.connecting);

            $.ajax({
                url: joryioAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'joryio_connect',
                    nonce: joryioAdmin.nonce,
                    api_key: apiKey,
                    api_endpoint: apiEndpoint
                },
                success: function(response) {
                    if (response.success) {
                        JoryioAdmin.showNotice('success', response.data.message);
                        // Reload page to show connected state
                        setTimeout(function() {
                            window.location.reload();
                        }, 1000);
                    } else {
                        JoryioAdmin.showNotice('error', response.data.message);
                        $button.prop('disabled', false).text(joryioAdmin.strings.connect);
                    }
                },
                error: function() {
                    JoryioAdmin.showNotice('error', joryioAdmin.strings.error);
                    $button.prop('disabled', false).text(joryioAdmin.strings.connect);
                }
            });
        },

        /**
         * Handle disconnect button click
         *
         * @param {Event} e Click event
         */
        handleDisconnect: function(e) {
            e.preventDefault();

            if (!confirm(joryioAdmin.strings.confirmDisconnect)) {
                return;
            }

            var $button = $(this);
            $button.prop('disabled', true).text(joryioAdmin.strings.disconnecting);

            $.ajax({
                url: joryioAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'joryio_disconnect',
                    nonce: joryioAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        // Disconnected here. When Joryio could not be told
                        // (notified: false) the reloaded page shows the
                        // warning again, so it is not lost to the reload.
                        JoryioAdmin.showNotice(response.data.notified === false ? 'warning' : 'success', response.data.message);
                        setTimeout(function() {
                            window.location.reload();
                        }, response.data.notified === false ? 2500 : 1000);
                    } else {
                        JoryioAdmin.showNotice('error', response.data.message);
                        $button.prop('disabled', false).text(joryioAdmin.strings.disconnect);
                    }
                },
                error: function() {
                    JoryioAdmin.showNotice('error', joryioAdmin.strings.error);
                    $button.prop('disabled', false).text(joryioAdmin.strings.disconnect);
                }
            });
        },

        /**
         * Show admin notice
         *
         * @param {string} type Notice type (success, error, warning, info)
         * @param {string} message Notice message
         */
        showNotice: function(type, message) {
            // Remove existing notices
            $('.joryio-notice').remove();

            var noticeClass = 'notice notice-' + type + ' joryio-notice is-dismissible';
            var $notice = $('<div class="' + noticeClass + '"><p></p></div>');
            $notice.find('p').text(message);

            // Insert after the h1
            $('.joryio-settings h1').after($notice);

            // Auto-dismiss after 5 seconds
            setTimeout(function() {
                $notice.fadeOut(function() {
                    $(this).remove();
                });
            }, 5000);
        }
    };

    // Initialize when document is ready
    $(document).ready(function() {
        JoryioAdmin.init();
    });

})(jQuery);
