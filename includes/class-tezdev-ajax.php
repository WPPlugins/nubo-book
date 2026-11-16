<?php
/**
 * Tezdev Booking - AJAX Handlers
 */

if (!defined('ABSPATH')) {
    exit;
}

class TezdevAjax {

    private $api;

    public function __construct(TezdevApi $api) {
        $this->api = $api;

        $actions = ['tezdev_get_slots', 'tezdev_get_sessions', 'tezdev_create_booking', 'tezdev_get_booking', 'tezdev_cancel_booking', 'tezdev_update_booking', 'tezdev_init_payment', 'tezdev_confirm_payment', 'tezdev_join_waitlist'];

        foreach ($actions as $action) {
            $method = str_replace('tezdev_', 'ajax_', $action);
            add_action('wp_ajax_' . $action, [$this, $method]);
            add_action('wp_ajax_nopriv_' . $action, [$this, $method]);
        }
    }

    /**
     * AJAX: Get available slots
     */
    public function ajax_get_slots() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $serviceId = intval($_POST['service_id'] ?? 0);
        $startDate = sanitize_text_field($_POST['start_date'] ?? date('Y-m-d'));
        $totalDuration = intval($_POST['total_duration'] ?? 0);
        $days = intval($_POST['days'] ?? 14);

        if (!$serviceId) {
            wp_send_json_error(['message' => 'Service ID requis']);
        }

        $url = "/api/public/availability/{$serviceId}/week?start_date={$startDate}&days={$days}";
        if ($totalDuration > 0) {
            $url .= "&duration={$totalDuration}";
        }

        $result = $this->api->get($url);

        if (!$result || (isset($result['success']) && $result['success'] === false)) {
            wp_send_json_error($result ?? ['message' => 'Erreur API']);
            return;
        }

        wp_send_json_success($result['data'] ?? $result);
    }

    /**
     * AJAX: Get upcoming sessions of an event service
     */
    public function ajax_get_sessions() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $serviceId = intval($_POST['service_id'] ?? 0);

        if (!$serviceId) {
            wp_send_json_error(['message' => 'Service ID requis']);
        }

        $result = $this->api->get('/api/public/services/' . $serviceId . '/sessions');

        if (!$result || (isset($result['success']) && $result['success'] === false)) {
            wp_send_json_error($result ?? ['message' => 'Erreur API']);
            return;
        }

        wp_send_json_success($result['data'] ?? []);
    }

    /**
     * AJAX: Create a booking
     */
    public function ajax_create_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $sessionId = intval($_POST['session_id'] ?? 0);

        $services = [];
        if (!empty($_POST['services'])) {
            $servicesData = json_decode(wp_unslash($_POST['services']), true);
            $services = tezdev_sanitize_services($servicesData);
        } elseif (!empty($_POST['service_id'])) {
            $services = [['service_id' => intval($_POST['service_id']), 'quantity' => 1]];
        }

        $data = [
            'services' => $services,
            'date' => sanitize_text_field($_POST['date'] ?? ''),
            'time' => sanitize_text_field($_POST['time'] ?? ''),
            'customer' => [
                'first_name' => sanitize_text_field($_POST['first_name'] ?? ''),
                'last_name' => sanitize_text_field($_POST['last_name'] ?? ''),
                'email' => sanitize_email($_POST['email'] ?? ''),
                'phone' => sanitize_text_field($_POST['phone'] ?? ''),
            ],
            'source' => tezdev_get_option('site_code', 'website'),
        ];

        // Réservation d'un événement : on transmet service_id + session_id.
        // L'API bascule alors sur le flux "session" (date/heure ignorées).
        if ($sessionId) {
            $data['session_id'] = $sessionId;
            if (!empty($_POST['service_id'])) {
                $data['service_id'] = intval($_POST['service_id']);
            }
            $this->add_event_seats($data);
        }

        error_log(sprintf(
            'Tezdev Booking: Creating booking - Services: %s, Date: %s, Time: %s, Email: %s',
            json_encode($services), $data['date'], $data['time'], $data['customer']['email']
        ));

        $result = $this->api->post('/api/public/bookings', $data);

        if ($result['success']) {
            error_log('Tezdev Booking: Booking created - ID: ' . ($result['booking_id'] ?? 'unknown'));
        } else {
            error_log('Tezdev Booking: Booking failed - ' . ($result['message'] ?? 'Unknown error'));
        }

        wp_send_json($result);
    }

    /**
     * AJAX: Get booking details
     */
    public function ajax_get_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Paramètres manquants']);
        }

        $result = $this->api->get("/api/public/bookings/{$bookingId}?token={$token}");
        wp_send_json($result);
    }

    /**
     * AJAX: Cancel booking
     */
    public function ajax_cancel_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Paramètres manquants']);
        }

        $result = $this->api->post("/api/public/bookings/{$bookingId}/cancel?token={$token}", []);
        wp_send_json($result);
    }

    /**
     * AJAX: Update booking
     */
    public function ajax_update_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Paramètres manquants']);
        }

        $services = [];
        if (!empty($_POST['services'])) {
            $servicesData = json_decode(wp_unslash($_POST['services']), true);
            $services = tezdev_sanitize_services($servicesData);
        }

        $data = [
            'services' => $services,
            'date' => sanitize_text_field($_POST['date'] ?? ''),
            'time' => sanitize_text_field($_POST['time'] ?? ''),
        ];

        error_log(sprintf(
            'Tezdev Booking: Updating booking %d - Services: %s, Date: %s, Time: %s',
            $bookingId, json_encode($services), $data['date'], $data['time']
        ));

        $result = $this->api->patch("/api/public/bookings/{$bookingId}?token={$token}", $data);
        wp_send_json($result);
    }

    /**
     * AJAX: Initier un paiement Stripe Connect (cree un PaymentIntent cote Booking API).
     * Renvoie client_secret + publishable_key + stripe_account pour Stripe.js.
     */
    public function ajax_init_payment() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $services = [];
        if (!empty($_POST['services'])) {
            $servicesData = json_decode(wp_unslash($_POST['services']), true);
            $services = tezdev_sanitize_services($servicesData);
        }

        $data = [
            'services' => $services,
            'date' => sanitize_text_field($_POST['date'] ?? ''),
            'time' => sanitize_text_field($_POST['time'] ?? ''),
            'customer' => [
                'first_name' => sanitize_text_field($_POST['first_name'] ?? ''),
                'last_name' => sanitize_text_field($_POST['last_name'] ?? ''),
                'email' => sanitize_email($_POST['email'] ?? ''),
                'phone' => sanitize_text_field($_POST['phone'] ?? ''),
            ],
            'deposit_percent' => floatval($_POST['deposit_percent'] ?? 100),
            'source' => tezdev_get_option('site_code', 'website'),
        ];

        // Réservation d'un événement payant : on transmet session_id (+ service_id).
        // L'API price alors le PaymentIntent sur la session et crée, à la confirmation,
        // une réservation de session.
        $sessionId = intval($_POST['session_id'] ?? 0);
        if ($sessionId) {
            $data['session_id'] = $sessionId;
            if (!empty($_POST['service_id'])) {
                $data['service_id'] = intval($_POST['service_id']);
            }
            $this->add_event_seats($data);
        }

        $result = $this->api->post('/api/public/bookings/init', $data);
        wp_send_json($result);
    }

    /**
     * AJAX: Inscription sur la liste d'attente d'un événement
     * (session complète, ou prochaines dates si aucune session n'est ouverte).
     */
    public function ajax_join_waitlist() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $serviceId = intval($_POST['service_id'] ?? 0);
        if (!$serviceId) {
            wp_send_json(['success' => false, 'message' => 'Service ID requis']);
        }

        $data = [
            'first_name' => sanitize_text_field($_POST['first_name'] ?? ''),
            'last_name' => sanitize_text_field($_POST['last_name'] ?? ''),
            'email' => sanitize_email($_POST['email'] ?? ''),
            'phone' => sanitize_text_field($_POST['phone'] ?? ''),
            // Consentement explicite aux annonces des prochaines dates (case non pré-cochée).
            'notify_future_events' => !empty($_POST['notify_future_events']) && $_POST['notify_future_events'] !== '0',
            'source' => tezdev_get_option('site_code', 'website'),
        ];

        $sessionId = intval($_POST['session_id'] ?? 0);
        if ($sessionId) {
            $data['session_id'] = $sessionId;
        }

        $result = $this->api->post('/api/public/services/' . $serviceId . '/waitlist', $data);
        wp_send_json($result ?: ['success' => false, 'message' => 'Erreur de connexion à l\'API']);
    }

    /**
     * AJAX: Confirme le paiement et finalise la reservation cote Booking API.
     */
    public function ajax_confirm_payment() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $paymentIntentId = sanitize_text_field($_POST['payment_intent_id'] ?? '');
        if (!$paymentIntentId) {
            wp_send_json(['success' => false, 'message' => 'payment_intent_id manquant']);
        }

        $result = $this->api->post('/api/public/bookings/confirm', [
            'payment_intent_id' => $paymentIntentId,
        ]);
        wp_send_json($result);
    }

    /**
     * Événement multi-places : ajoute le nombre de places et les autres
     * participants (hors réservant) au payload envoyé à l'API.
     */
    private function add_event_seats(array &$data) {
        $data['seats'] = max(1, intval($_POST['seats'] ?? 1));

        if (!empty($_POST['participants'])) {
            $participants = json_decode(wp_unslash($_POST['participants']), true);
            $data['participants'] = tezdev_sanitize_participants($participants);
        }
    }
}
