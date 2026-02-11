/**
 * Two-Factor Authentication Admin JavaScript
 *
 * Handles AJAX user search and notification controls
 *
 * @package Vigilante
 */

(function($) {
    'use strict';

    // Module namespace
    var Vigilante2FA = {
        searchTimeout: null,
        minSearchLength: 2,

        /**
         * Initialize module
         */
        init: function() {
            this.bindEvents();
            this.toggleSettingsVisibility();
        },

        /**
         * Bind event handlers
         */
        bindEvents: function() {
            var self = this;

            // Toggle 2FA settings visibility based on enable checkbox
            $(document).on('change', '#vigilante_2fa_enabled', function() {
                self.toggleSettingsVisibility();
            });

            // User search input
            $(document).on('input', '#vigilante_2fa_user_search', function() {
                self.handleUserSearch($(this));
            });

            // User search focus/blur
            $(document).on('focus', '#vigilante_2fa_user_search', function() {
                var $results = $(this).siblings('.vigilante-2fa-search-results');
                if ($results.children().length > 0) {
                    $results.addClass('active');
                }
            });

            // Click on search result
            $(document).on('click', '.vigilante-2fa-search-results .search-result-item', function() {
                self.addExcludedUser($(this));
            });

            // Remove excluded user
            $(document).on('click', '.vigilante-2fa-excluded-user .remove-user', function() {
                self.removeExcludedUser($(this));
            });

            // Close search results when clicking outside
            $(document).on('click', function(e) {
                if (!$(e.target).closest('.vigilante-2fa-user-search').length) {
                    $('.vigilante-2fa-search-results').removeClass('active');
                }
            });

            // Send notification button
            $(document).on('click', '#vigilante_2fa_send_notification', function(e) {
                e.preventDefault();
                self.sendNotification($(this));
            });
        },

        /**
         * Toggle settings visibility based on enabled state
         */
        toggleSettingsVisibility: function() {
            var isEnabled = $('#vigilante_2fa_enabled').is(':checked');
            var $settings = $('.vigilante-2fa-settings-wrapper');

            if (isEnabled) {
                $settings.removeClass('vigilante-2fa-settings-disabled');
            } else {
                $settings.addClass('vigilante-2fa-settings-disabled');
            }
        },

        /**
         * Handle user search input
         *
         * @param {jQuery} $input Search input element
         */
        handleUserSearch: function($input) {
            var self = this;
            var query = $input.val().trim();
            var $results = $input.siblings('.vigilante-2fa-search-results');

            // Clear previous timeout
            if (this.searchTimeout) {
                clearTimeout(this.searchTimeout);
            }

            // Check minimum length
            if (query.length < this.minSearchLength) {
                $results.removeClass('active').empty();
                return;
            }

            // Show loading state
            $results.addClass('active').html(
                '<div class="searching">' + vigilanteAdmin.strings.searching + '</div>'
            );

            // Debounce search
            this.searchTimeout = setTimeout(function() {
                self.performUserSearch(query, $results);
            }, 300);
        },

        /**
         * Perform AJAX user search
         *
         * @param {string} query Search query
         * @param {jQuery} $results Results container
         */
        performUserSearch: function(query, $results) {
            var self = this;
            var excludedIds = this.getExcludedUserIds();

            $.ajax({
                url: vigilanteAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'vigilante_search_users_2fa',
                    nonce: vigilanteAdmin.nonce,
                    query: query,
                    exclude: excludedIds
                },
                success: function(response) {
                    if (response.success && response.data.length > 0) {
                        self.renderSearchResults(response.data, $results);
                    } else {
                        $results.html(
                            '<div class="no-results">' + vigilanteAdmin.strings.noUsersFound + '</div>'
                        );
                    }
                },
                error: function() {
                    $results.html(
                        '<div class="no-results">' + vigilanteAdmin.strings.searchError + '</div>'
                    );
                }
            });
        },

        /**
         * Render search results
         *
         * @param {Array} users Array of user objects
         * @param {jQuery} $results Results container
         */
        renderSearchResults: function(users, $results) {
            var self = this;
            var html = '';

            users.forEach(function(user) {
                html += '<div class="search-result-item" ' +
                        'data-user-id="' + user.ID + '" ' +
                        'data-user-email="' + self.escapeHtml(user.user_email) + '" ' +
                        'data-user-display="' + self.escapeHtml(user.display_name) + '">' +
                        '<img class="user-avatar" src="' + user.avatar + '" alt="">' +
                        '<div class="user-info">' +
                        '<div class="user-name">' + self.escapeHtml(user.display_name) + '</div>' +
                        '<div class="user-email">' + self.escapeHtml(user.user_email) + '</div>' +
                        '</div>' +
                        '</div>';
            });

            $results.html(html);
        },

        /**
         * Add user to excluded list
         *
         * @param {jQuery} $item Clicked search result item
         */
        addExcludedUser: function($item) {
            var userId = $item.data('user-id');
            var userEmail = $item.data('user-email');
            var userDisplay = $item.data('user-display');

            // Check if already excluded
            if ($('.vigilante-2fa-excluded-user[data-user-id="' + userId + '"]').length > 0) {
                return;
            }

            // Add tag
            var $tag = $(
                '<div class="vigilante-2fa-excluded-user" data-user-id="' + userId + '">' +
                '<span class="user-display">' + this.escapeHtml(userDisplay) + ' (' + this.escapeHtml(userEmail) + ')</span>' +
                '<button type="button" class="remove-user" aria-label="Remove">&times;</button>' +
                '<input type="hidden" name="login_security[two_factor][excluded_users][]" value="' + userId + '">' +
                '</div>'
            );

            $('.vigilante-2fa-excluded-users').append($tag);

            // Clear search
            $('#vigilante_2fa_user_search').val('');
            $('.vigilante-2fa-search-results').removeClass('active').empty();
        },

        /**
         * Remove user from excluded list
         *
         * @param {jQuery} $button Remove button element
         */
        removeExcludedUser: function($button) {
            $button.closest('.vigilante-2fa-excluded-user').remove();
        },

        /**
         * Get array of currently excluded user IDs
         *
         * @return {Array} Array of user IDs
         */
        getExcludedUserIds: function() {
            var ids = [];
            $('.vigilante-2fa-excluded-user').each(function() {
                ids.push($(this).data('user-id'));
            });
            return ids;
        },

        /**
         * Send 2FA activation notification
         *
         * @param {jQuery} $button Button element
         */
        sendNotification: function($button) {
            var self = this;
            var $status = $button.siblings('.vigilante-2fa-notification-status');
            var sendMode = $('input[name="vigilante_2fa_notify_mode"]:checked').val() || 'all';

            // Disable button
            $button.prop('disabled', true).text(vigilanteAdmin.strings.sending);
            $status.removeClass('success error').text('');

            $.ajax({
                url: vigilanteAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'vigilante_send_2fa_notification',
                    nonce: vigilanteAdmin.nonce,
                    mode: sendMode
                },
                success: function(response) {
                    $button.prop('disabled', false).text(vigilanteAdmin.strings.sendNotification);

                    if (response.success) {
                        var msg = response.data.sent + ' ' + vigilanteAdmin.strings.notificationsSent;
                        if (response.data.skipped > 0) {
                            msg += ', ' + response.data.skipped + ' ' + vigilanteAdmin.strings.skipped;
                        }
                        if (response.data.failed > 0) {
                            msg += ', ' + response.data.failed + ' ' + vigilanteAdmin.strings.failed;
                        }
                        $status.addClass('success').text(msg);
                    } else {
                        $status.addClass('error').text(response.data || vigilanteAdmin.strings.error);
                    }
                },
                error: function() {
                    $button.prop('disabled', false).text(vigilanteAdmin.strings.sendNotification);
                    $status.addClass('error').text(vigilanteAdmin.strings.error);
                }
            });
        },

        /**
         * Escape HTML special characters
         *
         * @param {string} text Text to escape
         * @return {string} Escaped text
         */
        escapeHtml: function(text) {
            var map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
        }
    };

    // Initialize on document ready
    $(document).ready(function() {
        Vigilante2FA.init();
    });

})(jQuery);
