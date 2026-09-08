/**
 * Vue "Gérer ma réservation".
 * Les données (bookingId, token, servicesPageUrl) sont passées via wp_localize_script
 * dans l'objet global tezdevManage. Les paramètres AJAX viennent de tezdevBooking.
 */
jQuery(document).ready(function ($) {
    var bookingId = parseInt(tezdevManage.bookingId, 10) || 0;
    var token = tezdevManage.token || '';
    var servicesPageUrl = tezdevManage.servicesPageUrl || '';

    $.ajax({
        url: tezdevBooking.ajaxUrl,
        type: 'POST',
        data: {
            action: 'tezdev_get_booking',
            nonce: tezdevBooking.nonce,
            booking_id: bookingId,
            token: token
        },
        success: function (response) {
            $('#tezdev-manage-loading').hide();
            var booking = response.booking || (response.data && response.data.booking);
            if (response.success && booking) {
                displayBooking(booking);
                $('#tezdev-manage-content').show();
            } else {
                $('#tezdev-manage-error').show();
            }
        },
        error: function () {
            $('#tezdev-manage-loading').hide();
            $('#tezdev-manage-error').show();
        }
    });

    function displayBooking(booking) {
        var statusLabels = { 'confirmed': 'Confirmé', 'cancelled': 'Annulé', 'completed': 'Terminé', 'no_show': 'Absent' };
        var status = booking.status || 'confirmed';
        var statusLabel = statusLabels[status] || 'Confirmé';
        var statusIcon = status === 'confirmed' ? '✓ ' : (status === 'cancelled' ? '✕ ' : '');

        $('#tezdev-manage-status').html($('<span>').addClass('tezdev-status-badge ' + status).text(statusIcon + statusLabel));

        var servicesHtml = '-';
        if (booking.services && booking.services.length > 0) {
            servicesHtml = booking.services.map(function (s) {
                return $('<div>').text(s.name + (s.quantity > 1 ? ' (x' + s.quantity + ')' : '')).html();
            }).join('<br>');
        }

        function detailRow(label, value) {
            return '<div class="tezdev-detail-item"><span class="tezdev-detail-label">' +
                $('<span>').text(label).html() +
                '</span><span class="tezdev-detail-value">' + value + '</span></div>';
        }

        var detailsHtml = '';
        detailsHtml += detailRow('Prestation', servicesHtml);
        detailsHtml += detailRow('Date', $('<span>').text(formatDate(booking.date)).html());
        detailsHtml += detailRow('Horaire', $('<span>').text((booking.time || '') + ' - ' + (booking.end_time || '')).html());

        if (booking.customer && booking.customer.full_name) {
            detailsHtml += detailRow('Client', $('<span>').text(booking.customer.full_name).html());
        }

        $('#tezdev-manage-details').html(detailsHtml);

        var actionsHtml = '';
        if (status === 'cancelled') {
            actionsHtml += '<div class="tezdev-error-box">Cette réservation a été annulée</div>';
        } else if (status !== 'completed') {
            var startDate = new Date(booking.date + 'T' + booking.time);
            var hoursUntil = (startDate - new Date()) / (1000 * 60 * 60);

            if (hoursUntil > 24) {
                actionsHtml += '<button class="tezdev-btn tezdev-btn-primary" id="tezdev-modify-btn">Modifier ma réservation</button>';
                actionsHtml += '<button class="tezdev-btn tezdev-btn-cancel" id="tezdev-cancel-btn">Annuler ma réservation</button>';
                actionsHtml += '<p style="text-align:center;color:#6b7280;font-size:0.8rem;margin:0.5rem 0;">Modification/annulation possible jusqu\'à 24h avant le rendez-vous</p>';
            } else if (hoursUntil > 0) {
                actionsHtml += '<div class="tezdev-warning-box">Annulation/modification en ligne impossible (moins de 24h avant).<br>Veuillez nous contacter directement.</div>';
            }
        }

        // Ne proposer "Prendre un autre rendez-vous" QUE si le RDV est terminé ou annulé.
        if (status === 'cancelled' || status === 'completed') {
            actionsHtml += '<a href="' + encodeURI(servicesPageUrl) + '" class="tezdev-btn tezdev-btn-secondary">Prendre un autre rendez-vous</a>';
        }
        $('#tezdev-manage-actions').html(actionsHtml);

        $('#tezdev-cancel-btn').on('click', function () {
            if (confirm('Êtes-vous sûr de vouloir annuler cette réservation ?')) {
                cancelBooking();
            }
        });

        $('#tezdev-modify-btn').on('click', function () {
            var modificationData = {
                bookingId: bookingId,
                token: token,
                services: booking.services,
                date: booking.date,
                time: booking.time,
                customer: booking.customer
            };
            sessionStorage.setItem('tezdev_booking_modification', JSON.stringify(modificationData));
            window.location.href = tezdevBooking.bookingPageUrl;
        });
    }

    function formatDate(dateStr) {
        if (!dateStr) return '-';
        var parts = dateStr.split('-');
        var date = new Date(parts[0], parts[1] - 1, parts[2]);
        var options = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' };
        var formatted = date.toLocaleDateString('fr-FR', options);
        return formatted.charAt(0).toUpperCase() + formatted.slice(1);
    }

    function cancelBooking() {
        $('#tezdev-cancel-btn').prop('disabled', true).text('Annulation en cours...');

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: {
                action: 'tezdev_cancel_booking',
                nonce: tezdevBooking.nonce,
                booking_id: bookingId,
                token: token
            },
            success: function (response) {
                if (response.success) {
                    $('#tezdev-manage-content').hide();
                    $('#tezdev-manage-cancelled').show();
                } else {
                    alert(response.message || 'Erreur lors de l\'annulation');
                    $('#tezdev-cancel-btn').prop('disabled', false).text('Annuler ma réservation');
                }
            },
            error: function () {
                alert('Erreur de connexion. Veuillez réessayer.');
                $('#tezdev-cancel-btn').prop('disabled', false).text('Annuler ma réservation');
            }
        });
    }
});
