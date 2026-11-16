<?php
/**
 * Plugin Name: NUBO BOOK
 * Description: Système de réservation NUBO BOOK. Pas encore de compte ? Créez-en un gratuitement sur nubocopilot.com. Shortcodes : [tezdev_services] et [tezdev_booking]
 * Version: 2.10.0
 * Author: NUBO
 * Author URI: https://nubocopilot.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: nubo-book
 */

if (!defined('ABSPATH')) {
    exit;
}

define('TEZDEV_BOOKING_VERSION', '2.10.0');
define('TEZDEV_BOOKING_FILE', __FILE__);
define('TEZDEV_BOOKING_DIR', plugin_dir_path(__FILE__));

// Load helpers first (tezdev_get_option)
require_once TEZDEV_BOOKING_DIR . 'includes/helpers.php';
require_once TEZDEV_BOOKING_DIR . 'includes/class-tezdev-api.php';
require_once TEZDEV_BOOKING_DIR . 'includes/class-tezdev-admin.php';
require_once TEZDEV_BOOKING_DIR . 'includes/class-tezdev-shortcodes.php';
require_once TEZDEV_BOOKING_DIR . 'includes/class-tezdev-ajax.php';


class TezdevBooking {

    private static $instance = null;
    private $api;

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {
        $this->api = new TezdevApi();

        // Admin settings page
        if (is_admin()) {
            new TezdevAdmin();
        }

        // Shortcodes
        new TezdevShortcodes($this->api);

        // AJAX handlers
        new TezdevAjax($this->api);

        // Frontend assets
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Enqueue frontend CSS and JS
     */
    public function enqueue_assets() {
        wp_enqueue_style(
            'tezdev-booking',
            plugin_dir_url(__FILE__) . 'assets/css/style.css',
            [],
            TEZDEV_BOOKING_VERSION
        );

        wp_enqueue_script(
            'tezdev-booking',
            plugin_dir_url(__FILE__) . 'assets/js/script.js',
            ['jquery'],
            TEZDEV_BOOKING_VERSION,
            true
        );

        // Build URLs from options
        $bookingSlug = tezdev_get_option('booking_page_slug', 'reservation');
        $servicesSlug = tezdev_get_option('services_page_slug', 'prendre-rendez-vous');

        $bookingPage = get_page_by_path($bookingSlug);
        $bookingUrl = $bookingPage ? get_permalink($bookingPage) : home_url('/' . $bookingSlug . '/');

        $servicesPage = get_page_by_path($servicesSlug);
        $servicesUrl = $servicesPage ? get_permalink($servicesPage) : home_url('/' . $servicesSlug . '/');

        // Get closed days from opening hours
        $openingHours = $this->api->getOpeningHours();
        $closedDays = [];
        foreach ($openingHours as $hour) {
            $weekday = $hour['weekday'] ?? $hour['day_of_week'] ?? null;
            $isClosed = $hour['is_closed'] ?? true;
            if ($weekday !== null && $isClosed) {
                $closedDays[] = (int) $weekday;
            }
        }

        $practitionerName = tezdev_get_option('practitioner_name', '');

        // Couleur : réglage WP > API widget config > défaut CSS
        $primaryColor = tezdev_get_option('primary_color', '');
        $widgetConfig = $this->api->getWidgetConfig();

        if (empty($primaryColor) || $primaryColor === '#6366f1') {
            if (!empty($widgetConfig['primary_color'])) {
                $primaryColor = $widgetConfig['primary_color'];
            }
        }

        $bookingInstructions = $widgetConfig['booking_instructions'] ?? '';
        $currencySymbol = $widgetConfig['currency_symbol'] ?? '€';
        $stripeEnabled = !empty($widgetConfig['stripe_enabled']);
        $depositPercent = isset($widgetConfig['deposit_percent']) ? (float) $widgetConfig['deposit_percent'] : 100;

        // Injecter les couleurs dynamiques du site
        if (!empty($primaryColor) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $primaryColor)) {
            $customCss = ":root {
                --tezdev-primary: {$primaryColor};
                --tezdev-primary-hover: {$primaryColor};
            }";
            wp_add_inline_style('tezdev-booking', $customCss);
        }

        // Presélection d'une prestation via l'URL : /reservation/?service=ID
        // Permet à n'importe quelle page du site (ex : /evenements/) de pointer
        // directement sur le formulaire avec la prestation déjà choisie.
        $preselectedService = $this->getPreselectedService();

        wp_localize_script('tezdev-booking', 'tezdevBooking', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'preselectedService' => $preselectedService,
            'nonce' => wp_create_nonce('tezdev_booking_nonce'),
            'bookingPageUrl' => $bookingUrl,
            'servicesPageUrl' => $servicesUrl,
            'closedDays' => $closedDays, // Jours fermés (1=Lundi, 7=Dimanche)
            'practitionerName' => $practitionerName,
            'bookingInstructions' => $bookingInstructions,
            'currencySymbol' => $currencySymbol,
            'stripeEnabled' => $stripeEnabled,
            'depositPercent' => $depositPercent,
        ]);

        // Charger Stripe.js uniquement si le tenant a configure le paiement.
        // Le code script.js l'utilise pour confirmer le paiement cote navigateur.
        if ($stripeEnabled) {
            wp_enqueue_script(
                'stripe-js',
                'https://js.stripe.com/v3/',
                [],
                null,
                true
            );
        }
    }

    /**
     * Lire ?service=ID (ou ?service_id=ID) dans l'URL et retourner la prestation
     * correspondante, formatée comme les data-attributes du bouton "Choisir".
     * Retourne null si absent ou introuvable.
     */
    private function getPreselectedService() {
        $raw = $_GET['service'] ?? $_GET['service_id'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        $serviceId = intval($raw);
        if ($serviceId <= 0) {
            return null;
        }

        $services = $this->api->getServices();
        if (empty($services) || !is_array($services)) {
            return null;
        }

        foreach ($services as $service) {
            if (intval($service['id'] ?? 0) !== $serviceId) {
                continue;
            }

            $bookableOnline = $service['bookableOnline'] ?? $service['bookable_online'] ?? true;
            if (!$bookableOnline) {
                return null;
            }

            return [
                'id' => intval($service['id']),
                'name' => $service['name'] ?? '',
                'duration' => intval($service['durationMinutes'] ?? $service['duration_minutes'] ?? 0),
                'price' => $service['price'] ?? 0,
                'booking_type' => $service['booking_type'] ?? $service['bookingType'] ?? 'appointment',
                'quantity' => 1,
            ];
        }

        return null;
    }

    /**
     * Obtenir un token JWT (avec cache)
     */
    private function getJwtToken() {
        error_log('Tezdev Booking: [DEBUG] Getting JWT token...');

        // Vérifier si on a déjà un token en mémoire
        if ($this->jwt_token) {
            error_log('Tezdev Booking: [DEBUG] Using cached token from memory');
            return $this->jwt_token;
        }

        // Vérifier si on a un token en cache (transient WordPress)
        $cached_token = get_transient('tezdev_jwt_token');
        if ($cached_token) {
            error_log('Tezdev Booking: [DEBUG] Using cached token from transient');
            $this->jwt_token = $cached_token;
            return $this->jwt_token;
        }

        // Sinon, demander un nouveau token
        error_log('Tezdev Booking: [DEBUG] Requesting new JWT token from API');
        error_log('Tezdev Booking: [DEBUG] API URL: ' . TEZDEV_API_BASE_URL . '/api/auth/token');
        error_log('Tezdev Booking: [DEBUG] API Key (first 10 chars): ' . substr(TEZDEV_API_KEY, 0, 10) . '...');

        $headers = ['Content-Type' => 'application/json'];

        // Ajouter X-Tenant-Code pour le multi-tenant découplé
        if (defined('TEZDEV_SITE_CODE') && TEZDEV_SITE_CODE) {
            $headers['X-Tenant-Code'] = TEZDEV_SITE_CODE;
        }

        $response = wp_remote_post(TEZDEV_API_BASE_URL . '/api/auth/token', [
            'headers' => $headers,
            'body' => json_encode(['api_key' => TEZDEV_API_KEY]),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] Failed to get JWT token - ' . $response->get_error_message());
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        error_log('Tezdev Booking: [DEBUG] JWT token response status: ' . $status_code);
        error_log('Tezdev Booking: [DEBUG] JWT token response body: ' . $body);

        // Log si rate limit
        if ($status_code == 429) {
            error_log('Tezdev Booking: [ERROR] Rate limit reached (HTTP 429). Please wait a few minutes.');
            return false;
        }

        if ($status_code != 200) {
            error_log('Tezdev Booking: [ERROR] Failed to get JWT token - HTTP ' . $status_code);
            return false;
        }

        $data = json_decode($body, true);
        $this->jwt_token = $data['token'] ?? false;

        if (!$this->jwt_token) {
            error_log('Tezdev Booking: [ERROR] No token in response: ' . print_r($data, true));
            return false;
        }

        // Mettre en cache pour 50 minutes (le token expire après 1h)
        set_transient('tezdev_jwt_token', $this->jwt_token, 50 * MINUTE_IN_SECONDS);
        error_log('Tezdev Booking: [DEBUG] JWT token obtained and cached successfully');

        return $this->jwt_token;
    }

    /**
     * Appel API GET (public, avec X-API-Key et X-Tenant-Code pour multi-tenant)
     */
    private function apiGet($endpoint) {
        $headers = ['Content-Type' => 'application/json'];

        // Ajouter X-API-Key si configurée (requis pour multi-tenant)
        if (defined('TEZDEV_API_KEY') && TEZDEV_API_KEY) {
            $headers['X-API-Key'] = TEZDEV_API_KEY;
        }

        // Ajouter X-Tenant-Code pour le multi-tenant découplé
        if (defined('TEZDEV_SITE_CODE') && TEZDEV_SITE_CODE) {
            $headers['X-Tenant-Code'] = TEZDEV_SITE_CODE;
        }

        $response = wp_remote_get(TEZDEV_API_BASE_URL . $endpoint, [
            'headers' => $headers,
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message()];
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Appel API POST (protégé, avec X-API-Key pour multi-tenant)
     */
    private function apiPost($endpoint, $data) {
        error_log('Tezdev Booking: [DEBUG] Starting apiPost to ' . $endpoint);
        error_log('Tezdev Booking: [DEBUG] Data: ' . json_encode($data));

        // Utiliser X-API-Key pour l'authentification multi-tenant
        if (!defined('TEZDEV_API_KEY') || !TEZDEV_API_KEY) {
            error_log('Tezdev Booking: [ERROR] API Key not configured');
            return ['success' => false, 'message' => 'Erreur de configuration: clé API manquante'];
        }

        error_log('Tezdev Booking: [DEBUG] Using X-API-Key authentication');

        $headers = [
            'Content-Type' => 'application/json',
            'X-API-Key' => TEZDEV_API_KEY,
        ];

        // Ajouter X-Tenant-Code pour le multi-tenant découplé
        if (defined('TEZDEV_SITE_CODE') && TEZDEV_SITE_CODE) {
            $headers['X-Tenant-Code'] = TEZDEV_SITE_CODE;
        }

        $response = wp_remote_post(TEZDEV_API_BASE_URL . $endpoint, [
            'headers' => $headers,
            'body' => json_encode($data),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] API request failed - ' . $response->get_error_message());
            return ['success' => false, 'message' => 'Erreur de connexion à l\'API'];
        }

        $body = wp_remote_retrieve_body($response);
        $result = json_decode($body, true);
        $status_code = wp_remote_retrieve_response_code($response);

        error_log('Tezdev Booking: [DEBUG] Response status: ' . $status_code);
        error_log('Tezdev Booking: [DEBUG] Response body: ' . $body);

        // Log des erreurs API
        if ($status_code >= 400) {
            error_log(sprintf(
                'Tezdev Booking: API error %d on %s - Response: %s',
                $status_code,
                $endpoint,
                $body
            ));

            // En mode debug WordPress, ajouter les détails dans la réponse
            if (defined('WP_DEBUG') && WP_DEBUG) {
                if (!isset($result['debug'])) {
                    $result['debug'] = [
                        'status_code' => $status_code,
                        'endpoint' => $endpoint,
                        'raw_response' => $body
                    ];
                }
            }
        }

        // Si l'API ne retourne pas de structure success, on l'ajoute
        if (!isset($result['success'])) {
            $result['success'] = $status_code >= 200 && $status_code < 300;
        }

        // Normaliser le message d'erreur
        if (!$result['success'] && !isset($result['message'])) {
            if (isset($result['error'])) {
                $result['message'] = $result['error'];
            } elseif (isset($result['error_code'])) {
                $result['message'] = $this->getErrorMessage($result['error_code']);
            } else {
                // Log de la réponse complète pour debug
                error_log('Tezdev Booking: Unknown error format - Full response: ' . print_r($result, true));
                $result['message'] = 'Une erreur est survenue lors de la réservation (Code: ' . $status_code . ')';
            }
        }

        // Toujours ajouter les infos de debug en mode WP_DEBUG
        if (defined('WP_DEBUG') && WP_DEBUG && !$result['success']) {
            $result['_debug_info'] = [
                'status_code' => $status_code,
                'endpoint' => $endpoint,
                'has_token' => !empty($token),
                'api_base_url' => TEZDEV_API_BASE_URL,
                'full_url' => TEZDEV_API_BASE_URL . $endpoint,
                'result_keys' => array_keys($result),
            ];
        }

        return $result;
    }

    /**
     * Appel API PATCH pour modification de reservation
     */
    private function apiPatch($endpoint, $data) {
        error_log('Tezdev Booking: [DEBUG] Starting apiPatch to ' . $endpoint);
        error_log('Tezdev Booking: [DEBUG] Data: ' . json_encode($data));

        if (!defined('TEZDEV_API_KEY') || !TEZDEV_API_KEY) {
            error_log('Tezdev Booking: [ERROR] API Key not configured');
            return ['success' => false, 'message' => 'Erreur de configuration: cle API manquante'];
        }

        $headers = [
            'Content-Type' => 'application/json',
            'X-API-Key' => TEZDEV_API_KEY,
        ];

        if (defined('TEZDEV_SITE_CODE') && TEZDEV_SITE_CODE) {
            $headers['X-Tenant-Code'] = TEZDEV_SITE_CODE;
        }

        $response = wp_remote_request(TEZDEV_API_BASE_URL . $endpoint, [
            'method' => 'PATCH',
            'headers' => $headers,
            'body' => json_encode($data),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] API PATCH request failed - ' . $response->get_error_message());
            return ['success' => false, 'message' => 'Erreur de connexion a l\'API'];
        }

        $body = wp_remote_retrieve_body($response);
        $result = json_decode($body, true);
        $status_code = wp_remote_retrieve_response_code($response);

        error_log('Tezdev Booking: [DEBUG] PATCH response status: ' . $status_code);
        error_log('Tezdev Booking: [DEBUG] PATCH response body: ' . $body);

        if (!isset($result['success'])) {
            $result['success'] = $status_code >= 200 && $status_code < 300;
        }

        if (!$result['success'] && !isset($result['message'])) {
            if (isset($result['error'])) {
                $result['message'] = $result['error'];
            } elseif (isset($result['error_code'])) {
                $result['message'] = $this->getErrorMessage($result['error_code']);
            } else {
                $result['message'] = 'Erreur lors de la modification';
            }
        }

        return $result;
    }

    /**
     * Récupérer tous les services
     */
    public function getServices() {
        $result = $this->apiGet('/api/public/services');
        return $result['data'] ?? [];
    }

    /**
     * Récupérer toutes les catégories avec leurs services
     */
    public function getCategories() {
        $result = $this->apiGet('/api/public/categories');
        return $result['data'] ?? [];
    }

    /**
     * AJAX: Récupérer les créneaux disponibles
     */
    public function ajax_get_slots() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $serviceId = intval($_POST['service_id'] ?? 0);
        $startDate = sanitize_text_field($_POST['start_date'] ?? date('Y-m-d'));
        $totalDuration = intval($_POST['total_duration'] ?? 0);
        $days = intval($_POST['days'] ?? 14); // Par défaut 14 jours pour compenser les jours fermés

        if (!$serviceId) {
            wp_send_json_error(['message' => 'Service ID requis']);
        }

        $url = "/api/public/availability/{$serviceId}/week?start_date={$startDate}&days={$days}";

        // Si une durée totale est fournie (multi-services), l'ajouter à la requête
        if ($totalDuration > 0) {
            $url .= "&duration={$totalDuration}";
        }

        $result = $this->apiGet($url);

        // Vérifier si l'API a retourné une erreur
        if (!$result || (isset($result['success']) && $result['success'] === false)) {
            wp_send_json_error($result ?? ['message' => 'Erreur API']);
            return;
        }

        // Wrapper la réponse dans le format WordPress AJAX (success: true, data: {...})
        wp_send_json_success($result['data'] ?? $result);
    }

    /**
     * AJAX: Créer une réservation
     */
    public function ajax_create_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        // Gérer les services (nouveau format) ou service_id (ancien format)
        $services = [];
        if (!empty($_POST['services'])) {
            // Nouveau format : tableau de services
            $servicesData = json_decode(wp_unslash($_POST['services']), true);
            $services = tezdev_sanitize_services($servicesData);
        } elseif (!empty($_POST['service_id'])) {
            // Ancien format : service_id unique (rétrocompatibilité)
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
            'source' => TEZDEV_SITE_CODE,
        ];

        // Log de la tentative de réservation
        error_log(sprintf(
            'Tezdev Booking: Creating booking - Services: %s, Date: %s, Time: %s, Email: %s',
            json_encode($services),
            $data['date'],
            $data['time'],
            $data['customer']['email']
        ));

        $result = $this->apiPost('/api/public/bookings', $data);

        // Log du résultat complet
        error_log('Tezdev Booking: [RESULT] ' . json_encode($result));

        if ($result['success']) {
            error_log('Tezdev Booking: Booking created successfully - ID: ' . ($result['booking_id'] ?? 'unknown'));
        } else {
            error_log('Tezdev Booking: Booking failed - ' . ($result['message'] ?? 'Unknown error'));
            error_log('Tezdev Booking: Full error result: ' . print_r($result, true));
        }

        wp_send_json($result);
    }

    /**
     * Obtenir un message d'erreur lisible selon le code d'erreur
     */
    private function getErrorMessage($errorCode) {
        $messages = [
            'VALIDATION_ERROR' => 'Les informations fournies sont invalides',
            'SLOT_UNAVAILABLE' => 'Le créneau demandé n\'est plus disponible',
            'SERVICE_NOT_FOUND' => 'Le service sélectionné n\'existe pas',
            'INVALID_JSON' => 'Erreur dans les données envoyées',
            'AUTHENTICATION_FAILED' => 'Erreur d\'authentification',
        ];

        return $messages[$errorCode] ?? 'Une erreur est survenue';
    }

    /**
     * Formater la durée
     */
    private function formatDuration($minutes) {
        if ($minutes >= 60) {
            $hours = floor($minutes / 60);
            $mins = $minutes % 60;
            return $mins > 0 ? "{$hours}h{$mins}" : "{$hours}h";
        }
        return "{$minutes}min";
    }

    /**
     * Récupérer les horaires d'ouverture depuis l'API
     */
    public function getOpeningHours() {
        $result = $this->apiGet('/api/public/opening-hours');
        return $result['data'] ?? [];
    }

    /**
     * AJAX: Récupérer une réservation par ID et token
     */
    public function ajax_get_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Paramètres manquants']);
        }

        $result = $this->apiGet("/api/public/bookings/{$bookingId}?token={$token}");

        wp_send_json($result);
    }

    /**
     * AJAX: Annuler une réservation
     */
    public function ajax_cancel_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Paramètres manquants']);
        }

        // Token must be sent as query parameter, not in body
        $result = $this->apiPost("/api/public/bookings/{$bookingId}/cancel?token={$token}", []);

        wp_send_json($result);
    }

    /**
     * AJAX: Modifier une reservation existante via PATCH
     */
    public function ajax_update_booking() {
        check_ajax_referer('tezdev_booking_nonce', 'nonce');

        $bookingId = intval($_POST['booking_id'] ?? 0);
        $token = sanitize_text_field($_POST['token'] ?? '');

        if (!$bookingId || !$token) {
            wp_send_json(['success' => false, 'message' => 'Parametres manquants']);
        }

        // Parse services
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

        // Log the update attempt
        error_log(sprintf(
            'Tezdev Booking: Updating booking %d - Services: %s, Date: %s, Time: %s',
            $bookingId,
            json_encode($services),
            $data['date'],
            $data['time']
        ));

        // Call API PATCH endpoint
        $result = $this->apiPatch("/api/public/bookings/{$bookingId}?token={$token}", $data);

        wp_send_json($result);
    }
}

// Initialiser le plugin
TezdevBooking::getInstance();
