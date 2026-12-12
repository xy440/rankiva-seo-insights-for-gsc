jQuery(function ($) {
    'use strict';

    // Branded modal instead of browser alert/confirm.
    function scsoModal(message, isConfirm) {
        return new Promise(function (resolve) {
            var $overlay = $('<div class="scso-modal-overlay"><div class="scso-modal" role="dialog" aria-modal="true">' +
                '<div class="scso-modal-icon">!</div><p class="scso-modal-text"></p>' +
                '<div class="scso-modal-actions">' +
                (isConfirm ? '<button type="button" class="scso-modal-cancel">Cancel</button>' : '') +
                '<button type="button" class="scso-modal-ok">OK</button></div></div></div>');
            $overlay.find('.scso-modal-text').text(message);
            $('body').append($overlay);
            $overlay.find('.scso-modal-ok').focus().on('click', function () { $overlay.remove(); resolve(true); });
            $overlay.find('.scso-modal-cancel').on('click', function () { $overlay.remove(); resolve(false); });
            $overlay.on('click', function (e) { if (e.target === this) { $overlay.remove(); resolve(!isConfirm); } });
        });
    }

    function startSync($btn) {
        $btn.prop('disabled', true).text(scsoData.i18n.starting_sync);

        $.post(scsoData.ajax_url, {
            action: 'scso_sync_start',
            nonce:  scsoData.nonce
        })
        .done(function(res) {
            if (res.success) {
                // Add delay before polling to allow sync to start
                setTimeout(pollStatus, 1000);
            } else {
                stopWithError(res.data || 'Sync failed to start');
            }
        })
        .fail(function(xhr) {
            stopWithError('Sync request failed. Status: ' + xhr.status);
        });
    }

    $(document).on('click', '.scso-sync-trigger', function (e) {
        e.preventDefault();
        startSync($(this));
    });

    $(document).on('click', '#scso-disconnect-btn', function () {
        scsoModal(scsoData.i18n.disconnect, true).then(function (ok) {
        if (!ok) { return; }

        $.post(scsoData.ajax_url, {
            action: 'scso_disconnect',
            nonce: scsoData.nonce
        }).done(function (res) {
            if (res.success) {
                location.reload();
            } else {
                scsoModal('Failed to disconnect');
            }
        });
        });
    });

    function pollStatus() {
        $.post(scsoData.ajax_url, {
            action: 'scso_sync_status',
            nonce: scsoData.nonce
        })
        .done(function(res) {
            if (!res.success) {
                stopWithError('Sync error');
                return;
            }

            var data = res.data;
            var processed = data.processed || 0;

            if (data.done) {
                if (data.error) {
                    stopWithError(data.error);
                } else {
                    $('.scso-sync-trigger')
                        .prop('disabled', true)
                        .text('✓ Redirecting...');
                    setTimeout(function() { location.reload(); }, 1500);
                }
            } else {
                setTimeout(pollStatus, 2000);
            }
        })
        .fail(function(xhr) {
            stopWithError('Status check failed. Status: ' + xhr.status);
        });
    }

    function stopWithError(message) {
        scsoModal(message).then(function () { location.reload(); });
    }

    $(document).on('click', '.scso-snooze', function () {
        var btn = $(this).prop('disabled', true).text('Snoozing…');

        $.post(scsoData.ajax_url, {
            action: 'scso_snooze',
            nonce: scsoData.nonce,
            post_id: btn.data('id')
        }).always(function() { location.reload(); });
    });

    $(document).on('click', '.scso-mark-updated', function () {
        var btn = $(this).prop('disabled', true).text('Updating…');

        $.post(scsoData.ajax_url, {
            action: 'scso_mark_updated',
            nonce: scsoData.nonce,
            post_id: btn.data('id')
        }).always(function() { location.reload(); });
    });

    $(document).on('click', '.scso-unsnooze', function () {
        var btn = $(this).prop('disabled', true).text('Unsnoozing…');

        $.post(scsoData.ajax_url, {
            action: 'scso_unsnooze',
            nonce: scsoData.nonce,
            post_id: btn.data('id')
        }).always(function() { location.reload(); });
    });

    // Posts per page dropdown
    $(document).on('change', '[data-scso-per-page]', function () {
        const url = $(this).val();

        if (url && typeof url === 'string') {
            window.location.href = url;
        }
    });

    // =========================================================
    // OAuth Settings Toggle - FIXED VERSION
    // =========================================================
    
    // Toggle between proxy and custom OAuth options
    var $proxyRadio = $('input[name="scso_auth_method"][value="proxy"]');
    var $customRadio = $('input[name="scso_auth_method"][value="custom"]');
    var $proxyOption = $('#proxy-option');
    var $customOption = $('#custom-option');
    var $customSection = $('#custom-credentials');
    var $saveBtn = $('#scso_save_oauth_settings');
    
    function updateOAuthSelection() {
        if ($proxyRadio.is(':checked')) {
            $proxyOption.addClass('active');
            $customOption.removeClass('active');
            $customSection.removeClass('visible');
            // Enable save button
            if ($saveBtn.length) {
                $saveBtn.prop('disabled', false);
            }
        } else if ($customRadio.is(':checked')) {
            $proxyOption.removeClass('active');
            $customOption.addClass('active');
            $customSection.addClass('visible');
            // Enable save button
            if ($saveBtn.length) {
                $saveBtn.prop('disabled', false);
            }
        }
    }
    
    // Listen for radio button changes
    $proxyRadio.on('change', updateOAuthSelection);
    $customRadio.on('change', updateOAuthSelection);
    
    // Click on label/container to select radio
    $proxyOption.on('click', function(e) {
        if (e.target.tagName !== 'INPUT') {
            $proxyRadio.prop('checked', true).trigger('change');
        }
    });
    
    $customOption.on('click', function(e) {
        if (e.target.tagName !== 'INPUT') {
            $customRadio.prop('checked', true).trigger('change');
        }
    });
    
    // Validate custom credentials before allowing save
    if ($saveBtn.length) {
        $saveBtn.on('click', function(e) {
            if ($customRadio.is(':checked')) {
                var clientId = $('#scso_oauth_client_id').val().trim();
                var clientSecret = $('#scso_oauth_client_secret').val().trim();
            }
        });
    }
    
    // Initialize on page load
    if ($proxyRadio.length || $customRadio.length) {
        updateOAuthSelection();
    }



    // =========================================================
    // KEYWORDS TOGGLE FUNCTIONALITY
    // =========================================================
    
    $(document).on('click', '.scso-keywords-toggle', function(e) {
        e.preventDefault();
        
        const $toggle = $(this);
        const $list = $toggle.next('.scso-keywords-list');
        const isExpanded = $toggle.attr('aria-expanded') === 'true';
        
        if (isExpanded) {
            // Collapse
            $list.slideUp(250, 'swing');
            $toggle.attr('aria-expanded', 'false');
        } else {
            // Expand
            $list.slideDown(250, 'swing');
            $toggle.attr('aria-expanded', 'true');
            
            // Track expansion (optional analytics)
        }
    });

    // =========================================================
    // KEYBOARD SHORTCUTS
    // =========================================================
    
    // Alt + K: Toggle all keywords sections
    $(document).on('keydown', function(e) {
        if (e.altKey && e.keyCode === 75) {
            e.preventDefault();
            
            const $toggles = $('.scso-keywords-toggle');
            const anyExpanded = $toggles.filter('[aria-expanded="true"]').length > 0;
            
            $toggles.each(function() {
                const $toggle = $(this);
                const $list = $toggle.next('.scso-keywords-list');
                
                if (anyExpanded) {
                    // Collapse all
                    $list.slideUp(200);
                    $toggle.attr('aria-expanded', 'false');
                } else {
                    // Expand all
                    $list.slideDown(200);
                    $toggle.attr('aria-expanded', 'true');
                }
            });
        }
    });

    // =========================================================
    // ENHANCED TOOLTIPS FOR METRICS
    // =========================================================
    
    // Add tooltips to keyword metrics on hover
    $('.scso-keywords-table tbody tr').each(function() {
        const $row = $(this);
        
        // Add click-to-copy functionality for keywords
        $row.find('.scso-keyword-text').on('click', function(e) {
            if (e.target.tagName !== 'SPAN') { // Don't trigger on badge click
                const keyword = $(this).text().trim();
                const cleanKeyword = keyword.replace(/^(BEST|GREAT|GOOD|LOW)\s+/, '');
                
                copyToClipboard(cleanKeyword);
                showCopyNotification($(this));
            }
        });
    });

    // =========================================================
    // COPY TO CLIPBOARD HELPER
    // =========================================================
    
    function copyToClipboard(text) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(function() {
            }).catch(function(err) {
                console.error('Copy failed:', err);
            });
        } else {
            // Fallback for older browsers
            const textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-999999px';
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            
            try {
                document.execCommand('copy');
            } catch (err) {
                console.error('Copy failed:', err);
            }
            
            document.body.removeChild(textArea);
        }
    }

    // =========================================================
    // COPY NOTIFICATION
    // =========================================================
    
    function showCopyNotification($element) {
        const $notification = $('<span class="scso-copy-notification">✓ Copied</span>');
        
        $element.css('position', 'relative');
        $element.append($notification);
        
        setTimeout(function() {
            $notification.fadeOut(300, function() {
                $(this).remove();
            });
        }, 1500);
    }

    // =========================================================
    // HIGHLIGHT PRIORITY KEYWORD
    // =========================================================
    
    // Add subtle pulse animation to priority keyword
    $('.scso-priority-keyword').each(function() {
        const $priority = $(this);
        
        // Add hover effect
        $priority.on('mouseenter', function() {
            $(this).css('transform', 'translateX(5px)');
        }).on('mouseleave', function() {
            $(this).css('transform', 'translateX(0)');
        });
    });

    // =========================================================
    // TABLE ROW INTERACTIONS
    // =========================================================
    
    // Highlight row on hover with smooth transition
    $('.scso-keywords-table tbody tr').hover(
        function() {
            $(this).find('td').css('background', 'rgba(255, 255, 255, 0.08)');
        },
        function() {
            $(this).find('td').css('background', '');
        }
    );

    // =========================================================
    // SORT FUNCTIONALITY (OPTIONAL)
    // =========================================================
    
    // Add click-to-sort on table headers
    $('.scso-keywords-table th').on('click', function() {
        const $th = $(this);
        const $table = $th.closest('table');
        const columnIndex = $th.index();
        const $tbody = $table.find('tbody');
        const $rows = $tbody.find('tr').toArray();
        
        const isAscending = $th.hasClass('sort-asc');
        
        // Remove sort classes from all headers
        $table.find('th').removeClass('sort-asc sort-desc');
        
        // Sort rows
        $rows.sort(function(a, b) {
            const aValue = $(a).find('td').eq(columnIndex).text().trim();
            const bValue = $(b).find('td').eq(columnIndex).text().trim();
            
            // Try to parse as numbers
            const aNum = parseFloat(aValue.replace(/[^0-9.-]/g, ''));
            const bNum = parseFloat(bValue.replace(/[^0-9.-]/g, ''));
            
            if (!isNaN(aNum) && !isNaN(bNum)) {
                return isAscending ? bNum - aNum : aNum - bNum;
            }
            
            // String comparison
            return isAscending 
                ? bValue.localeCompare(aValue)
                : aValue.localeCompare(bValue);
        });
        
        // Apply new sort order
        $tbody.html($rows);
        
        // Toggle sort direction
        $th.addClass(isAscending ? 'sort-desc' : 'sort-asc');
    });

    // =========================================================
    // ACCESSIBILITY ENHANCEMENTS
    // =========================================================
    
    // Add aria labels for better screen reader support
    $('.scso-keywords-table').attr('role', 'table');
    $('.scso-keywords-table thead').attr('role', 'rowgroup');
    $('.scso-keywords-table tbody').attr('role', 'rowgroup');
    $('.scso-keywords-table tr').attr('role', 'row');
    $('.scso-keywords-table th').attr('role', 'columnheader');
    $('.scso-keywords-table td').attr('role', 'cell');

});
/* ===== Instant Site Audit + review notice (1.3.0) ===== */
jQuery(function ($) {
    $('#scso-audit-rerun').on('click', function () {
        var $btn = $(this);
        $('#scso-audit-panel').addClass('is-scanning');
        $btn.prop('disabled', true).text('Running…');
        $.post(scsoData.ajax_url, { action: 'scso_rerun_audit', nonce: scsoData.nonce })
            .done(function () { window.location.reload(); })
            .fail(function () { $('#scso-audit-panel').removeClass('is-scanning'); $btn.prop('disabled', false).text('Re-run audit'); });
    });
    // Audit filter tabs: All / Needs Action / Passed
    $(document).on('click', '[data-scso-filter]', function () {
        var filter = $(this).data('scso-filter');
        $('[data-scso-filter]').removeClass('is-active');
        $(this).addClass('is-active');
        $('.scso-audit-card').each(function () {
            var show = filter === 'all' || $(this).data('scso-state') === filter;
            $(this).toggleClass('is-filtered-out', !show);
        });
    });
    // Audit "+ N more" expand
    $(document).on('click', '[data-scso-more]', function () {
        var $card = $(this).closest('.scso-audit-card');
        var $hidden = $card.find('.scso-item-hidden');
        if ($hidden.length) {
            $hidden.removeClass('scso-item-hidden').addClass('scso-item-shown');
            $(this).text('Show less');
        } else {
            $card.find('.scso-item-shown').removeClass('scso-item-shown').addClass('scso-item-hidden');
            $(this).text($(this).data('scso-more-label') || '+ more');
        }
    });
    $('[data-scso-more]').each(function () { $(this).data('scso-more-label', $(this).text().trim()); });
    // First connect: auto-start sync once
    if ($('[data-scso-auto-sync]').length) {
        setTimeout(function () { $('.scso-sync-trigger').first().trigger('click'); }, 700);
    }
    // Weekly digest switch: auto-save, no Save button
    $(document).on('change', '#scso-digest-toggle', function () {
        var $toggle = $(this);
        var enabled = $toggle.is(':checked');
        if ($toggle.data('scso-saving')) { return; }
        $toggle.data('scso-saving', true);
        $.post(scsoData.ajax_url, { action: 'scso_toggle_digest', nonce: scsoData.nonce, enabled: enabled ? 1 : 0 })
            .done(function (res) {
                if (res && res.success) {
                    $('.scso-digest-badge').text(enabled ? 'On' : 'Off');
                } else {
                    $toggle.prop('checked', !enabled);
                }
            })
            .fail(function () { $toggle.prop('checked', !enabled); })
            .always(function () { $toggle.data('scso-saving', false); });
    });
    $(document).on('click', '#scso-review-notice .notice-dismiss', function () {
        $.post(scsoData.ajax_url, { action: 'scso_dismiss_review', nonce: scsoData.nonce });
    });
});
