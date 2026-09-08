<?php
/**
 * Tezdev Booking - API Client
 */

if (!defined('ABSPATH')) {
    exit;
}

class TezdevApi {

    private $jwt_token = null;

    /**
     * Get API base URL
     */
    private function getBaseUrl() {
        return rtrim(tezdev_get_option('api_base_url', 'https://booking.nubocrm.com'), '/');
    }

    /**
     * Get API Key
     */
    private function getApiKey() {
        return tezdev_get_option('api_key', '');
    }

    /**
     * Get Site Code (tenant)
     */
    private function getSiteCode() {
        return tezdev_get_option('site_code', '');
    }

    /**
     * Build common headers for API requests
     */
    private function buildHeaders() {
        $headers = ['Content-Type' => 'application/json'];

        $apiKey = $this->getApiKey();
        if ($apiKey) {
            $headers['X-API-Key'] = $apiKey;
        }

        $siteCode = $this->getSiteCode();
        if ($siteCode) {
            $headers['X-Tenant-Code'] = $siteCode;
        }

        return $headers;
    }

    /**
     * Get JWT token (with cache)
     */
    public function getJwtToken() {
        if ($this->jwt_token) {
            return $this->jwt_token;
        }

        $cached_token = get_transient('tezdev_jwt_token');
        if ($cached_token) {
            $this->jwt_token = $cached_token;
            return $this->jwt_token;
        }

        $headers = ['Content-Type' => 'application/json'];
        $siteCode = $this->getSiteCode();
        if ($siteCode) {
            $headers['X-Tenant-Code'] = $siteCode;
        }

        $response = wp_remote_post($this->getBaseUrl() . '/api/auth/token', [
            'headers' => $headers,
            'body' => json_encode(['api_key' => $this->getApiKey()]),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] Failed to get JWT token - ' . $response->get_error_message());
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code == 429) {
            error_log('Tezdev Booking: [ERROR] Rate limit reached (HTTP 429)');
            return false;
        }

        if ($status_code != 200) {
            error_log('Tezdev Booking: [ERROR] Failed to get JWT token - HTTP ' . $status_code);
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $this->jwt_token = $data['token'] ?? false;

        if ($this->jwt_token) {
            set_transient('tezdev_jwt_token', $this->jwt_token, 50 * MINUTE_IN_SECONDS);
        }

        return $this->jwt_token;
    }

    /**
     * API GET request
     */
    public function get($endpoint) {
        $response = wp_remote_get($this->getBaseUrl() . $endpoint, [
            'headers' => $this->buildHeaders(),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message()];
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * API POST request
     */
    public function post($endpoint, $data) {
        $apiKey = $this->getApiKey();
        if (!$apiKey) {
            return ['success' => false, 'message' => 'Erreur de configuration: clé API manquante'];
        }

        $response = wp_remote_post($this->getBaseUrl() . $endpoint, [
            'headers' => $this->buildHeaders(),
            'body' => json_encode($data),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] API POST failed - ' . $response->get_error_message());
            return ['success' => false, 'message' => 'Erreur de connexion à l\'API'];
        }

        return $this->parseResponse($response, $endpoint);
    }

    /**
     * API PATCH request
     */
    public function patch($endpoint, $data) {
        $apiKey = $this->getApiKey();
        if (!$apiKey) {
            return ['success' => false, 'message' => 'Erreur de configuration: clé API manquante'];
        }

        $response = wp_remote_request($this->getBaseUrl() . $endpoint, [
            'method' => 'PATCH',
            'headers' => $this->buildHeaders(),
            'body' => json_encode($data),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('Tezdev Booking: [ERROR] API PATCH failed - ' . $response->get_error_message());
            return ['success' => false, 'message' => 'Erreur de connexion à l\'API'];
        }

        return $this->parseResponse($response, $endpoint);
    }

    /**
     * Parse API response
     */
    private function parseResponse($response, $endpoint) {
        $body = wp_remote_retrieve_body($response);
        $result = json_decode($body, true);
        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code >= 400) {
            error_log(sprintf('Tezdev Booking: API error %d on %s - Response: %s', $status_code, $endpoint, $body));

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

        if (!isset($result['success'])) {
            $result['success'] = $status_code >= 200 && $status_code < 300;
        }

        if (!$result['success'] && !isset($result['message'])) {
            if (isset($result['error'])) {
                $result['message'] = $result['error'];
            } elseif (isset($result['error_code'])) {
                $result['message'] = $this->getErrorMessage($result['error_code']);
            } else {
                $result['message'] = 'Une erreur est survenue (Code: ' . $status_code . ')';
            }
        }

        if (defined('WP_DEBUG') && WP_DEBUG && !$result['success']) {
            $result['_debug_info'] = [
                'status_code' => $status_code,
                'endpoint' => $endpoint,
                'api_base_url' => $this->getBaseUrl(),
                'full_url' => $this->getBaseUrl() . $endpoint,
                'result_keys' => array_keys($result),
            ];
        }

        return $result;
    }

    /**
     * Get human-readable error message from error code
     */
    public function getErrorMessage($errorCode) {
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
     * Get all services
     */
    public function getServices() {
        $result = $this->get('/api/public/services');
        return $result['data'] ?? [];
    }

    /**
     * Get upcoming sessions of an event service.
     *
     * @param int $serviceId
     * @return array Liste des sessions à venir (date, start_time, end_time, places_remaining...)
     */
    public function getServiceSessions($serviceId) {
        $result = $this->get('/api/public/services/' . intval($serviceId) . '/sessions');
        return $result['data'] ?? [];
    }

    /**
     * Get all categories
     */
    public function getCategories() {
        $result = $this->get('/api/public/categories');
        return $result['data'] ?? [];
    }

    /**
     * Get opening hours
     */
    public function getOpeningHours() {
        $result = $this->get('/api/public/opening-hours');
        return $result['data'] ?? [];
    }

    /**
     * Get widget config (colors, site name, etc.)
     */
    public function getWidgetConfig() {
        $cached = get_transient('tezdev_widget_config');
        if ($cached) {
            return $cached;
        }

        $result = $this->get('/api/public/widget/config');
        $config = $result['data'] ?? [];

        if (!empty($config)) {
            set_transient('tezdev_widget_config', $config, 10 * MINUTE_IN_SECONDS);
        }

        return $config;
    }
}
