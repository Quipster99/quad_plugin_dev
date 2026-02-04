/**
 * General admin interactions for the Quadica Purchasing Management scaffold.
 */
(function(window, $) {
    'use strict';

    if (!window.qpm) {
        window.qpm = {};
    }

    var qpm = window.qpm;

    qpm.scaffold = {
        init: function() {
            this.highlightCurrentMenu();
            this.bindRefreshButtons();
        },

        highlightCurrentMenu: function() {
            var params = new URLSearchParams(window.location.search);
            var page = params.get('page');

            if (!page) {
                return;
            }

            $('#adminmenu a').each(function() {
                var $link = $(this);
                var hrefParams = new URLSearchParams($link.prop('search'));
                var hrefPage = hrefParams.get('page');

                if (hrefPage === page) {
                    $link.addClass('qpm-menu-active');
                }
            });
        },

        bindRefreshButtons: function() {
            $('[data-qpm-action="refresh-status"]').on('click', function(event) {
                event.preventDefault();

                var $button = $(this);
                $button.prop('disabled', true);

                if (!qpm.ajax || !$button.data('qpmAction')) {
                    window.location.reload();
                    return;
                }

                qpm.ajax
                    .post($button.data('qpmAction'))
                    .finally(function() {
                        window.location.reload();
                    });
            });
        },
    };

    $(function() {
        qpm.scaffold.init();
    });
})(window, window.jQuery);
