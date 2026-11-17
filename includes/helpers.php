<?php
/**
 * Tezdev Booking - Helper functions
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Get a plugin option with wp-config.php constant override support
 *
 * @param string $key     Option key (without prefix)
 * @param string $default Default value
 * @return string
 */
function tezdev_get_option($key, $default = '') {
    $constant = 'TEZDEV_' . strtoupper($key);
    if (defined($constant) && constant($constant) !== '') {
        return constant($constant);
    }
    return get_option('tezdev_' . $key, $default);
}

/**
 * Nettoie la liste des participants d'une réservation d'événement multi-places.
 *
 * Seules les clés first_name et email sont conservées ; les entrées sans
 * prénom sont ignorées. La validation métier (nombre max, format) est faite
 * par l'API.
 *
 * @param mixed $raw Tableau décodé depuis le JSON client
 * @return array Liste de participants nettoyée
 */
function tezdev_sanitize_participants($raw) {
    if (!is_array($raw)) {
        return [];
    }

    $clean = [];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            continue;
        }

        $firstName = sanitize_text_field($item['first_name'] ?? '');
        if ($firstName === '') {
            continue;
        }

        // La validation (champs obligatoires, formats) est faite par l'API.
        $clean[] = [
            'first_name' => $firstName,
            'last_name' => sanitize_text_field($item['last_name'] ?? ''),
            'email' => sanitize_email($item['email'] ?? ''),
            'phone' => sanitize_text_field($item['phone'] ?? ''),
        ];
    }

    return $clean;
}

/**
 * Sanitize le panier de services reçu via $_POST (JSON décodé).
 *
 * Chaque élément est filtré sur une liste blanche de clés, chacune castée
 * avec la fonction de sanitization adaptée. Toute clé inconnue est ignorée.
 *
 * @param mixed $raw Tableau décodé depuis le JSON client
 * @return array Tableau de services nettoyé
 */
function tezdev_sanitize_services($raw) {
    if (!is_array($raw)) {
        return [];
    }

    $clean = [];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            continue;
        }

        $service = [];
        if (isset($item['id'])) {
            $service['id'] = absint($item['id']);
        }
        if (isset($item['service_id'])) {
            $service['service_id'] = absint($item['service_id']);
        }
        if (isset($item['quantity'])) {
            $service['quantity'] = max(1, absint($item['quantity']));
        }
        if (isset($item['duration'])) {
            $service['duration'] = absint($item['duration']);
        }
        if (isset($item['price'])) {
            $service['price'] = (float) $item['price'];
        }
        if (isset($item['name'])) {
            $service['name'] = sanitize_text_field($item['name']);
        }
        if (isset($item['booking_type'])) {
            $service['booking_type'] = sanitize_key($item['booking_type']);
        }

        if (!empty($service)) {
            $clean[] = $service;
        }
    }

    return $clean;
}
