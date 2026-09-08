(function($) {
    'use strict';

    $(document).ready(function() {
        // Test connection button
        $('#tezdev-test-connection').on('click', function() {
            var $btn = $(this);
            var $result = $('#tezdev-test-result');

            $btn.prop('disabled', true).text('Test en cours...');
            $result.html('');

            $.ajax({
                url: tezdevAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'tezdev_test_connection',
                    nonce: tezdevAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        $result.html('<div style="color: #059669; padding: 10px; background: #d1fae5; border-radius: 4px;">' + response.data.message + '</div>');
                    } else {
                        $result.html('<div style="color: #dc2626; padding: 10px; background: #fee2e2; border-radius: 4px;">' + (response.data ? response.data.message : 'Erreur inconnue') + '</div>');
                    }
                },
                error: function() {
                    $result.html('<div style="color: #dc2626; padding: 10px; background: #fee2e2; border-radius: 4px;">Erreur de connexion au serveur WordPress.</div>');
                },
                complete: function() {
                    $btn.prop('disabled', false).text('Tester la connexion');
                }
            });
        });
    });
})(jQuery);
