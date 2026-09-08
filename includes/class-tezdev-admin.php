<?php
/**
 * Tezdev Booking - Admin Settings Page
 */

if (!defined('ABSPATH')) {
    exit;
}

class TezdevAdmin {

    public function __construct() {
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_ajax_tezdev_test_connection', [$this, 'ajax_test_connection']);

        // Admin notice if not configured
        add_action('admin_notices', [$this, 'show_config_notice']);
    }

    /**
     * Add settings page under Settings menu
     */
    public function add_settings_page() {
        add_options_page(
            'NUBO BOOK',
            'NUBO BOOK',
            'manage_options',
            'tezdev-booking',
            [$this, 'render_settings_page']
        );
    }

    /**
     * Enqueue admin assets
     */
    public function enqueue_admin_assets($hook) {
        if ($hook !== 'settings_page_tezdev-booking') {
            return;
        }

        wp_enqueue_style('tezdev-admin', plugin_dir_url(TEZDEV_BOOKING_FILE) . 'assets/css/admin.css', [], TEZDEV_BOOKING_VERSION);
        wp_enqueue_script('tezdev-admin', plugin_dir_url(TEZDEV_BOOKING_FILE) . 'assets/js/admin.js', ['jquery'], TEZDEV_BOOKING_VERSION, true);
        wp_localize_script('tezdev-admin', 'tezdevAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('tezdev_admin_nonce'),
        ]);
    }

    /**
     * Register all settings
     */
    public function register_settings() {
        // API Section
        add_settings_section('tezdev_api_section', 'Configuration API', function() {
            echo '<p>Configurez la connexion à votre compte NUBO BOOK.</p>';
            echo '<p style="padding:10px 14px;background:#f0f6ff;border-left:4px solid #6366f1;border-radius:4px;">';
            echo 'Pas encore de compte ? ';
            echo '<a href="https://nubocopilot.com/signup" target="_blank" rel="noopener"><strong>Créez un compte gratuit sur nubocopilot.com</strong></a> ';
            echo 'pour obtenir votre clé API et votre code site.';
            echo '</p>';
        }, 'tezdev-booking');

        $this->add_field('api_base_url', 'URL de l\'API', 'tezdev_api_section', 'text', 'https://booking.nubocrm.com');
        $this->add_field('api_key', 'Clé API', 'tezdev_api_section', 'password', '');
        $this->add_field('site_code', 'Code site (tenant)', 'tezdev_api_section', 'text', '', 'Identifiant unique de votre site (ex: mon-salon)');

        // Display Section
        add_settings_section('tezdev_display_section', 'Affichage', function() {
            echo '<p>Personnalisez l\'apparence du module de réservation.</p>';
        }, 'tezdev-booking');

        $this->add_field('primary_color', 'Couleur principale', 'tezdev_display_section', 'color', '#6366f1', 'Couleur des boutons, titres et accents (ex: #6366f1)');
        $this->add_field('phone_number', 'Numéro de téléphone', 'tezdev_display_section', 'text', '');
        $this->add_field('phone_placeholder', 'Exemple de numéro (formulaire)', 'tezdev_display_section', 'text', '06 12 34 56 78', 'Texte d\'exemple affiché dans le champ Téléphone du formulaire de réservation (ex: 079 123 45 67 pour la Suisse)');
        $this->add_field('phone_message', 'Message téléphone', 'tezdev_display_section', 'text', 'Réservation par téléphone uniquement', 'Message affiché pour les services non réservables en ligne');
        $this->add_field('practitioner_name', 'Nom du praticien', 'tezdev_display_section', 'text', '', 'Affiché sur les cartes de service (ex: "avec Marie")');
        $this->add_field('services_page_slug', 'Slug page services', 'tezdev_display_section', 'text', 'prendre-rendez-vous', 'Slug de la page contenant le shortcode [tezdev_services]');
        $this->add_field('booking_page_slug', 'Slug page réservation', 'tezdev_display_section', 'text', 'reservation', 'Slug de la page contenant le shortcode [tezdev_booking]');

        $this->add_field('services_layout', 'Mode d\'affichage des prestations', 'tezdev_display_section', 'select', 'list', 'Liste : ligne simple sans image. Liste + image : ligne avec photo à gauche. Cartes : grille de cartes verticales avec grande image.', [
            'list' => 'Liste compacte (sans image)',
            'list-image' => 'Liste avec image à gauche',
            'cards' => 'Cartes (grille avec image)',
        ]);
        $this->add_field('category_filter', 'Filtre catégories en haut', 'tezdev_display_section', 'checkbox', '0', 'Affiche une barre d\'onglets pour filtrer par catégorie (au lieu des accordéons).');

        // Confirmation Section
        add_settings_section('tezdev_confirmation_section', 'Informations de confirmation', function() {
            echo '<p>HTML affiché après une réservation réussie (informations pratiques, moyens de paiement, etc.).</p>';
        }, 'tezdev-booking');

        $this->add_field('confirmation_html', 'Informations pratiques', 'tezdev_confirmation_section', 'textarea', '');
    }

    /**
     * Helper: add a settings field
     */
    private function add_field($key, $label, $section, $type = 'text', $default = '', $description = '', $choices = []) {
        $option_name = 'tezdev_' . $key;

        register_setting('tezdev-booking', $option_name, [
            'type' => 'string',
            'sanitize_callback' => $type === 'textarea' ? 'wp_kses_post' : 'sanitize_text_field',
            'default' => $default,
        ]);

        add_settings_field($option_name, $label, function() use ($key, $option_name, $type, $default, $description, $choices) {
            $value = get_option($option_name, $default);
            $constant = 'TEZDEV_' . strtoupper($key);
            $is_constant = defined($constant) && constant($constant) !== '';

            if ($is_constant) {
                $value = constant($constant);
            }

            if ($type === 'textarea') {
                printf(
                    '<textarea name="%s" rows="6" class="large-text" %s>%s</textarea>',
                    esc_attr($option_name),
                    $is_constant ? 'disabled' : '',
                    esc_textarea($value)
                );
            } elseif ($type === 'color') {
                printf(
                    '<input type="color" name="%s" value="%s" %s /> <input type="text" value="%s" class="small-text" readonly style="vertical-align: middle;" />',
                    esc_attr($option_name),
                    esc_attr($value),
                    $is_constant ? 'disabled' : '',
                    esc_attr($value)
                );
            } elseif ($type === 'select') {
                printf('<select name="%s" %s>', esc_attr($option_name), $is_constant ? 'disabled' : '');
                foreach ($choices as $choice_value => $choice_label) {
                    printf(
                        '<option value="%s" %s>%s</option>',
                        esc_attr($choice_value),
                        selected($value, $choice_value, false),
                        esc_html($choice_label)
                    );
                }
                echo '</select>';
            } elseif ($type === 'checkbox') {
                printf(
                    '<label><input type="checkbox" name="%s" value="1" %s %s /> Activé</label>',
                    esc_attr($option_name),
                    checked($value, '1', false),
                    $is_constant ? 'disabled' : ''
                );
            } elseif ($type === 'password') {
                printf(
                    '<input type="password" name="%s" value="%s" class="regular-text" %s />',
                    esc_attr($option_name),
                    esc_attr($value),
                    $is_constant ? 'disabled' : ''
                );
            } else {
                printf(
                    '<input type="text" name="%s" value="%s" class="regular-text" %s />',
                    esc_attr($option_name),
                    esc_attr($value),
                    $is_constant ? 'disabled' : ''
                );
            }

            if ($is_constant) {
                echo '<p class="description" style="color: #d63638;">Défini dans wp-config.php (constante ' . esc_html($constant) . ')</p>';
            } elseif ($description) {
                echo '<p class="description">' . esc_html($description) . '</p>';
            }
        }, 'tezdev-booking', $section);
    }

    /**
     * Render the settings page
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>NUBO BOOK - Réglages</h1>

            <form action="options.php" method="post">
                <?php
                settings_fields('tezdev-booking');
                do_settings_sections('tezdev-booking');
                submit_button('Enregistrer les réglages');
                ?>
            </form>

            <hr>

            <h2>Test de connexion</h2>
            <p>Vérifiez que la configuration API est correcte.</p>
            <button type="button" class="button button-secondary" id="tezdev-test-connection">
                Tester la connexion
            </button>
            <div id="tezdev-test-result" style="margin-top: 10px;"></div>

            <hr>

            <h2>Shortcodes disponibles</h2>
            <table class="widefat" style="max-width: 600px;">
                <thead>
                    <tr>
                        <th>Shortcode</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><code>[tezdev_services]</code></td>
                        <td>Liste des services avec catégories et horaires</td>
                    </tr>
                    <tr>
                        <td><code>[tezdev_booking]</code></td>
                        <td>Page de réservation (calendrier + formulaire)</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * AJAX: Test API connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('tezdev_admin_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Accès non autorisé']);
        }

        $api = new TezdevApi();
        $result = $api->get('/api/public/services');

        if (isset($result['success']) && $result['success'] === false) {
            wp_send_json_error([
                'message' => 'Erreur de connexion : ' . ($result['error'] ?? $result['message'] ?? 'Erreur inconnue')
            ]);
        }

        $services = $result['data'] ?? [];
        $count = count($services);

        wp_send_json_success([
            'message' => "Connexion réussie ! {$count} service(s) trouvé(s)."
        ]);
    }

    /**
     * Show admin notice if plugin is not configured
     */
    public function show_config_notice() {
        $apiKey = tezdev_get_option('api_key', '');
        $siteCode = tezdev_get_option('site_code', '');

        if (empty($apiKey) || empty($siteCode)) {
            $settings_url = admin_url('options-general.php?page=tezdev-booking');
            echo '<div class="notice notice-warning"><p>';
            echo '<strong>NUBO BOOK :</strong> Le plugin n\'est pas encore configuré. ';
            echo '<a href="' . esc_url($settings_url) . '">Configurer maintenant</a>';
            echo ' &mdash; pas encore de compte ? ';
            echo '<a href="https://nubocopilot.com/signup" target="_blank" rel="noopener"><strong>Créez un compte gratuit sur nubocopilot.com</strong></a>.';
            echo '</p></div>';
        }
    }
}
