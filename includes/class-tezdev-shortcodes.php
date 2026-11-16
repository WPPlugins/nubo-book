<?php
/**
 * Tezdev Booking - Shortcode Renderers
 */

if (!defined('ABSPATH')) {
    exit;
}

class TezdevShortcodes {

    private $api;

    public function __construct(TezdevApi $api) {
        $this->api = $api;

        add_shortcode('tezdev_services', [$this, 'render_services']);
        add_shortcode('tezdev_booking', [$this, 'render_booking_page']);
    }

    /**
     * Get the services page URL
     */
    private function getServicesPageUrl() {
        $slug = tezdev_get_option('services_page_slug', 'prendre-rendez-vous');
        $page = get_page_by_path($slug);
        return $page ? get_permalink($page) : home_url('/' . $slug . '/');
    }

    /**
     * Get the booking page URL
     */
    private function getBookingPageUrl() {
        $slug = tezdev_get_option('booking_page_slug', 'reservation');
        $page = get_page_by_path($slug);
        return $page ? get_permalink($page) : home_url('/' . $slug . '/');
    }

    /**
     * Format duration in minutes to human-readable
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
     * Prix promo : sans décimales si rond (25), sinon 2 décimales (25,50)
     */
    private function formatPromoPrice($price) {
        return floor($price) == $price ? number_format($price, 0) : number_format($price, 2, ',', ' ');
    }

    /**
     * Badge d'une promotion : "Offre d'automne · Nouvelle cliente · jusqu'au 15/10"
     */
    private function formatPromoBadge(array $promotion) {
        $parts = [!empty($promotion['label']) ? $promotion['label'] : 'Promo'];

        if (!empty($promotion['new_customers_only'])) {
            $parts[] = 'Nouvelle cliente';
        }

        $today = current_time('Y-m-d');
        if (!empty($promotion['start_date']) && $promotion['start_date'] > $today) {
            $parts[] = 'dès le ' . date_i18n('d/m', strtotime($promotion['start_date']));
        }
        if (!empty($promotion['end_date'])) {
            $parts[] = "jusqu'au " . date_i18n('d/m', strtotime($promotion['end_date']));
        }

        return implode(' · ', $parts);
    }

    /**
     * Render opening hours sidebar HTML
     */
    private function renderOpeningHours() {
        $hours = $this->api->getOpeningHours();

        $dayNames = [
            1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi',
            5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'
        ];

        $hoursByDay = [];
        foreach ($hours as $hour) {
            $weekday = $hour['weekday'] ?? $hour['day_of_week'] ?? null;
            if ($weekday !== null) {
                $hoursByDay[$weekday] = $hour;
            }
        }

        ob_start();
        ?>
        <div class="tezdev-hours-list">
            <?php for ($day = 1; $day <= 7; $day++): ?>
                <?php
                $dayData = $hoursByDay[$day] ?? null;
                $isClosed = !$dayData || ($dayData['is_closed'] ?? true);
                ?>
                <div class="tezdev-hours-row <?php echo $isClosed ? 'is-closed' : ''; ?>">
                    <span class="tezdev-hours-day"><?php echo esc_html($dayNames[$day]); ?></span>
                    <span class="tezdev-hours-time">
                        <?php if ($isClosed): ?>
                            Fermé
                        <?php else: ?>
                            <?php
                            $slots = [];
                            if (!empty($dayData['morning_start']) && !empty($dayData['morning_end'])
                                && substr($dayData['morning_start'], 0, 5) !== '00:00' && substr($dayData['morning_end'], 0, 5) !== '00:00') {
                                $slots[] = substr($dayData['morning_start'], 0, 5) . ' - ' . substr($dayData['morning_end'], 0, 5);
                            }
                            if (!empty($dayData['afternoon_start']) && !empty($dayData['afternoon_end'])
                                && substr($dayData['afternoon_start'], 0, 5) !== '00:00' && substr($dayData['afternoon_end'], 0, 5) !== '00:00') {
                                $slots[] = substr($dayData['afternoon_start'], 0, 5) . ' - ' . substr($dayData['afternoon_end'], 0, 5);
                            }
                            echo $slots ? implode('<br>', array_map('esc_html', $slots)) : 'Fermé';
                            ?>
                            <?php if (($dayData['booking_mode'] ?? '') === 'visio'): ?>
                                <span class="tezdev-hours-visio">Visio</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </span>
                </div>
            <?php endfor; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Rendu d'un item service (3 variantes : list, list-image, cards)
     */
    private function renderServiceItem($service, $layout, $currencySymbol, $phoneMessage, $categorySlug, $isHidden = false) {
        $duration = $service['durationMinutes'] ?? $service['duration_minutes'] ?? 0;
        $description = $service['description'] ?? '';
        $bookableOnline = $service['bookableOnline'] ?? $service['bookable_online'] ?? true;
        $imageUrl = $service['image_url'] ?? $service['imageUrl'] ?? '';

        $showImage = $layout !== 'list' && (!empty($imageUrl) || $layout === 'cards' || $layout === 'list-image');
        $initial = mb_strtoupper(mb_substr($service['name'] ?? '?', 0, 1));
        $bookingType = $service['booking_type'] ?? $service['bookingType'] ?? 'appointment';
        $isEvent = ($bookingType === 'event');
        // Promotion ponctuelle (renvoyée par l'API seulement si en cours ou à venir)
        $promotion = (!$isEvent && !empty($service['promotion']) && is_array($service['promotion'])
            && isset($service['promotion']['promo_price'])
            && (float) $service['promotion']['promo_price'] < (float) $service['price'])
            ? $service['promotion'] : null;

        ob_start();
        ?>
        <div class="tezdev-service-item tezdev-service-item--<?php echo esc_attr($layout); ?> <?php echo $isHidden ? 'tezdev-hidden ' : ''; ?><?php echo !empty($imageUrl) ? 'has-image' : 'no-image'; ?>"
             data-service-id="<?php echo esc_attr($service['id']); ?>"
             data-category="<?php echo esc_attr($categorySlug); ?>">
            <?php if ($showImage): ?>
                <div class="tezdev-service-photo">
                    <?php if (!empty($imageUrl)): ?>
                        <img src="<?php echo esc_url($imageUrl); ?>" alt="<?php echo esc_attr($service['name']); ?>" loading="lazy">
                    <?php else: ?>
                        <div class="tezdev-service-photo-placeholder"><?php echo esc_html($initial); ?></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="tezdev-service-info">
                <span class="tezdev-service-name"><?php echo esc_html($service['name']); ?></span>
                <?php if (!empty($description)): ?>
                    <span class="tezdev-service-description"><?php echo esc_html($description); ?></span>
                <?php endif; ?>
                <?php if (!$isEvent): ?>
                <div class="tezdev-service-details">
                    <?php if ($promotion): ?>
                    <span class="tezdev-service-price tezdev-service-price--old"><?php echo esc_html(number_format((float)$service['price'], 0) . ' ' . $currencySymbol); ?></span>
                    <span class="tezdev-service-price tezdev-service-price--promo"><?php echo (float)$promotion['promo_price'] <= 0 ? 'Gratuit' : esc_html($this->formatPromoPrice((float)$promotion['promo_price']) . ' ' . $currencySymbol); ?></span>
                    <?php else: ?>
                    <span class="tezdev-service-price"><?php echo (float)$service['price'] <= 0 ? 'Gratuit' : number_format((float)$service['price'], 0) . ' ' . esc_html($currencySymbol); ?></span>
                    <?php endif; ?>
                    <span class="tezdev-service-separator">•</span>
                    <span class="tezdev-service-duration"><?php echo esc_html($this->formatDuration($duration)); ?></span>
                </div>
                <?php if ($promotion): ?>
                <span class="tezdev-service-promo-badge"><?php echo esc_html($this->formatPromoBadge($promotion)); ?></span>
                <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($bookableOnline): ?>
                <button class="tezdev-btn tezdev-btn-choose"
                        data-service-id="<?php echo esc_attr($service['id']); ?>"
                        data-service-name="<?php echo esc_attr($service['name']); ?>"
                        data-service-duration="<?php echo esc_attr($duration); ?>"
                        data-service-price="<?php echo esc_attr($service['price']); ?>"
                        <?php if ($promotion): ?>data-service-promotion="<?php echo esc_attr(wp_json_encode($promotion)); ?>"<?php endif; ?>
                        data-service-booking-type="<?php echo esc_attr($bookingType); ?>">
                    <?php echo esc_html($isEvent ? 'Réserver' : 'Choisir'); ?>
                </button>
            <?php else:
                    $servicePhoneMsg = $service['phoneMessage'] ?? $service['phone_message'] ?? $phoneMessage;
                ?>
                <div class="tezdev-phone-only">
                    <span class="tezdev-phone-icon">📞</span>
                    <span class="tezdev-phone-text"><?php echo esc_html($servicePhoneMsg); ?></span>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Shortcode: Display services grouped by category
     * Also detects booking_id + token for manage booking view
     */
    public function render_services($atts) {
        $bookingId = isset($_GET['booking_id']) ? intval($_GET['booking_id']) : 0;
        $token = isset($_GET['token']) ? sanitize_text_field($_GET['token']) : '';

        // Compatibilite anciens emails : si seul le token est fourni, le resoudre en booking_id.
        if (!$bookingId && $token) {
            $resolved = $this->api->get('/api/public/bookings/resolve-token?token=' . urlencode($token));
            if (is_array($resolved) && !empty($resolved['booking_id'])) {
                $bookingId = intval($resolved['booking_id']);
            }
        }

        if ($bookingId && $token) {
            return $this->render_manage_booking($bookingId, $token);
        }

        $atts = shortcode_atts([
            'limit_per_category' => 5,
            'layout' => tezdev_get_option('services_layout', 'list'),
        ], $atts);

        $layout = in_array($atts['layout'], ['list', 'list-image', 'cards'], true) ? $atts['layout'] : 'list';
        $useCategoryFilter = tezdev_get_option('category_filter', '0') === '1' || $layout === 'cards';

        $services = $this->api->getServices();

        if (empty($services)) {
            return '<p>Aucun service disponible pour le moment.</p>';
        }

        $phoneMessage = tezdev_get_option('phone_message', 'Réservation par téléphone uniquement');

        $widgetConfig = $this->api->getWidgetConfig();
        $currencySymbol = $widgetConfig['currency_symbol'] ?? '€';

        // Group by category
        $categories = [];
        foreach ($services as $service) {
            if (isset($service['category']) && is_array($service['category'])) {
                $catName = $service['category']['name'] ?? 'Autres';
                $catDescription = $service['category']['description'] ?? '';
                $catSalesInfo = $service['category']['salesInfo'] ?? $service['category']['sales_info'] ?? '';
            } else {
                $catName = $service['category'] ?? 'Autres';
                $catDescription = '';
                $catSalesInfo = '';
            }

            if (!isset($categories[$catName])) {
                $categories[$catName] = [
                    'description' => $catDescription,
                    'salesInfo' => $catSalesInfo,
                    'services' => [],
                ];
            }
            $categories[$catName]['services'][] = $service;
        }

        // Slugs catégorie pour le filtre JS
        $categorySlugs = [];
        foreach (array_keys($categories) as $catName) {
            $categorySlugs[$catName] = sanitize_title($catName);
        }

        ob_start();
        $categoryIndex = 0;
        ?>
        <div class="tezdev-services-page tezdev-layout-<?php echo esc_attr($layout); ?> <?php echo $useCategoryFilter ? 'tezdev-has-tabs' : 'tezdev-has-accordion'; ?>">
            <div class="tezdev-services-column">
                <div class="tezdev-services">
                    <h2 class="tezdev-title">Choix de la prestation</h2>

                    <?php if ($useCategoryFilter && count($categories) > 1): ?>
                        <p class="tezdev-category-hint">Filtrez par type de prestation&nbsp;:</p>
                        <div class="tezdev-category-tabs" role="tablist">
                            <button class="tezdev-category-tab is-active" data-category="all" type="button">Toutes</button>
                            <?php foreach ($categories as $categoryName => $categoryData): ?>
                                <button class="tezdev-category-tab" data-category="<?php echo esc_attr($categorySlugs[$categoryName]); ?>" type="button">
                                    <?php echo esc_html($categoryName); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($useCategoryFilter): /* Mode tabs : liste/grille plate avec filtre JS */ ?>
                        <div class="tezdev-services-list tezdev-services-list--flat is-open">
                            <?php foreach ($categories as $categoryName => $categoryData): ?>
                                <?php foreach ($categoryData['services'] as $service): ?>
                                    <?php echo $this->renderServiceItem($service, $layout, $currencySymbol, $phoneMessage, $categorySlugs[$categoryName], false); ?>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php else: /* Mode accordéon historique */ ?>
                        <?php foreach ($categories as $categoryName => $categoryData): ?>
                            <div class="tezdev-category <?php echo $categoryIndex === 0 ? 'is-open' : ''; ?>">
                                <div class="tezdev-category-header">
                                    <h3 class="tezdev-category-title"><?php echo esc_html($categoryName); ?></h3>
                                    <span class="tezdev-category-chevron">▼</span>
                                </div>
                                <?php if (!empty($categoryData['description'])): ?>
                                    <p class="tezdev-category-description"><?php echo esc_html($categoryData['description']); ?></p>
                                <?php endif; ?>

                                <div class="tezdev-services-list">
                                    <?php
                                    $categoryServices = $categoryData['services'];
                                    foreach ($categoryServices as $index => $service):
                                        $isHidden = $index >= $atts['limit_per_category'];
                                        echo $this->renderServiceItem($service, $layout, $currencySymbol, $phoneMessage, $categorySlugs[$categoryName], $isHidden);
                                    endforeach;
                                    ?>

                                    <?php if (count($categoryServices) > $atts['limit_per_category']): ?>
                                        <a href="#" class="tezdev-show-more" data-category="<?php echo esc_attr($categoryName); ?>">
                                            Voir les <?php echo count($categoryServices) - $atts['limit_per_category']; ?> autres prestations
                                        </a>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($categoryData['salesInfo'])): ?>
                                    <div class="tezdev-sales-info">
                                        <?php echo nl2br(esc_html($categoryData['salesInfo'])); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php $categoryIndex++; endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="tezdev-sidebar-column">
                <div class="tezdev-opening-hours">
                    <h3 class="tezdev-opening-hours-title">Horaires d'ouverture</h3>
                    <?php echo $this->renderOpeningHours(); ?>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Shortcode: Booking page with calendar
     */
    public function render_booking_page($atts) {
        $bookingId = isset($_GET['booking_id']) ? intval($_GET['booking_id']) : 0;
        $token = isset($_GET['token']) ? sanitize_text_field($_GET['token']) : '';

        // Compatibilite anciens emails : si seul le token est fourni, le resoudre en booking_id.
        if (!$bookingId && $token) {
            $resolved = $this->api->get('/api/public/bookings/resolve-token?token=' . urlencode($token));
            if (is_array($resolved) && !empty($resolved['booking_id'])) {
                $bookingId = intval($resolved['booking_id']);
            }
        }

        if ($bookingId && $token) {
            return $this->render_manage_booking($bookingId, $token);
        }

        $servicesPageUrl = $this->getServicesPageUrl();
        $confirmationHtml = tezdev_get_option('confirmation_html', '');

        ob_start();
        ?>
        <div class="tezdev-booking-page">
            <!-- Step 1: Selected services -->
            <div class="tezdev-step" id="tezdev-step-1">
                <h3 class="tezdev-step-title">1. Prestations sélectionnées</h3>
                <div class="tezdev-selected-services" id="tezdev-selected-services">
                    <p class="tezdev-no-service">Aucune prestation sélectionnée. <a href="<?php echo esc_url($servicesPageUrl); ?>">Choisir une prestation</a></p>
                </div>
                <br />
                <button type="button" class="tezdev-add-service-btn" id="tezdev-add-service-btn" style="display: none;">
                    + Ajouter une prestation à la suite
                </button>
            </div>

            <!-- Step 2: Date & time -->
            <div class="tezdev-step" id="tezdev-step-2" style="display: none;">
                <h3 class="tezdev-step-title">2. Choix de la date & heure</h3>

                <div class="tezdev-calendar-container">
                    <div class="tezdev-calendar-header">
                        <button class="tezdev-nav-btn tezdev-prev-week" disabled>&lt;</button>
                        <div class="tezdev-calendar-title" id="tezdev-calendar-title"></div>
                        <button class="tezdev-nav-btn tezdev-next-week">&gt;</button>
                    </div>

                    <div class="tezdev-calendar-nav">
                        <div class="tezdev-calendar-grid" id="tezdev-calendar-grid">
                            <p class="tezdev-loading">Chargement des créneaux...</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Step 3: Client info -->
            <div class="tezdev-step" id="tezdev-step-3" style="display: none;">
                <h3 class="tezdev-step-title">3. Vos informations</h3>

                <!-- Recapitulatif en haut, carte elegante -->
                <div class="tezdev-form-summary" id="tezdev-summary"></div>

                <form id="tezdev-booking-form" class="tezdev-form">
                    <input type="hidden" id="tezdev-service-id" name="service_id">
                    <input type="hidden" id="tezdev-selected-date" name="date">
                    <input type="hidden" id="tezdev-selected-time" name="time">

                    <div class="tezdev-form-row">
                        <div class="tezdev-form-group">
                            <label for="tezdev-firstname">Prénom *</label>
                            <input type="text" id="tezdev-firstname" name="first_name" placeholder="Jean" required>
                        </div>
                        <div class="tezdev-form-group">
                            <label for="tezdev-lastname">Nom *</label>
                            <input type="text" id="tezdev-lastname" name="last_name" placeholder="Dupont" required>
                        </div>
                    </div>

                    <div class="tezdev-form-row">
                        <div class="tezdev-form-group">
                            <label for="tezdev-email">Email *</label>
                            <input type="email" id="tezdev-email" name="email" placeholder="jean.dupont@email.com" required>
                        </div>
                        <div class="tezdev-form-group">
                            <label for="tezdev-phone">Téléphone *</label>
                            <input type="tel" id="tezdev-phone" name="phone" placeholder="<?php echo esc_attr(tezdev_get_option('phone_placeholder', '06 12 34 56 78')); ?>" required>
                        </div>
                    </div>

                    <!-- Événement : réservation de plusieurs places en un seul paiement -->
                    <div class="tezdev-seats" id="tezdev-seats-block" hidden>
                        <div class="tezdev-form-group tezdev-seats-count">
                            <label for="tezdev-seats">Nombre de places</label>
                            <select id="tezdev-seats" name="seats"></select>
                        </div>
                        <div class="tezdev-participants" id="tezdev-participants"></div>
                    </div>

                    <button type="submit" class="tezdev-btn tezdev-btn-submit">
                        Confirmer la réservation
                    </button>
                </form>
            </div>

            <!-- Confirmation -->
            <div class="tezdev-step" id="tezdev-step-confirmation" style="display: none;">
                <div class="tezdev-confirmation">
                    <div class="tezdev-confirmation-icon">✓</div>
                    <h3>Réservation confirmée !</h3>
                    <p>Votre rendez-vous a bien été enregistré.</p>
                    <p style="margin-top: 1em; color: #6b7280;">Un email de confirmation vous a été envoyé avec tous les détails de votre réservation.</p>
                    <div id="tezdev-confirmation-details"></div>

                    <?php if (!empty($confirmationHtml)): ?>
                    <div style="margin-top: 2em; padding: 1.5em; background: #f9fafb; border-radius: 8px; text-align: left;">
                        <?php echo wp_kses_post($confirmationHtml); ?>
                    </div>
                    <?php endif; ?>

                    <a href="<?php echo esc_url(home_url()); ?>" class="tezdev-btn" style="margin-top: 1.5em;">Retour à l'accueil</a>
                </div>
            </div>

            <!-- Error messages -->
            <div class="tezdev-error-message" id="tezdev-error" style="display: none;"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render manage booking view
     */
    private function render_manage_booking($bookingId, $token) {
        $servicesPageUrl = $this->getServicesPageUrl();

        // CSS et JS de cette vue : enqueue (le CSS est dans assets/css/style.css ;
        // le JS dédié reçoit ses données via wp_localize_script).
        wp_enqueue_script(
            'tezdev-manage-booking',
            plugin_dir_url(TEZDEV_BOOKING_FILE) . 'assets/js/manage-booking.js',
            ['jquery', 'tezdev-booking'],
            TEZDEV_BOOKING_VERSION,
            true
        );
        wp_localize_script('tezdev-manage-booking', 'tezdevManage', [
            'bookingId' => (int) $bookingId,
            'token' => (string) $token,
            'servicesPageUrl' => $servicesPageUrl,
        ]);

        ob_start();
        ?>
        <div class="tezdev-services-page">
            <div class="tezdev-services-column">
                <div class="tezdev-services">
                    <h2 class="tezdev-title">Votre réservation</h2>

                    <!-- Loading -->
                    <div id="tezdev-manage-loading" style="text-align: center; padding: 2rem;">
                        <p>Chargement de votre réservation...</p>
                    </div>

                    <!-- Content -->
                    <div id="tezdev-manage-content" style="display: none;">
                        <div class="tezdev-manage-status" id="tezdev-manage-status"></div>

                        <div class="tezdev-category is-open">
                            <div class="tezdev-category-header">
                                <h3 class="tezdev-category-title">Détails du rendez-vous</h3>
                            </div>
                            <div class="tezdev-services-list" id="tezdev-manage-details"></div>
                        </div>

                        <div class="tezdev-manage-actions" id="tezdev-manage-actions" style="margin-top: 1.5rem;"></div>
                    </div>

                    <!-- Error -->
                    <div id="tezdev-manage-error" style="display: none; text-align: center; padding: 2rem;">
                        <div style="font-size: 3rem; margin-bottom: 1rem;">!</div>
                        <h3>Réservation introuvable</h3>
                        <p style="color: #6b7280; margin: 1rem 0;">Cette réservation n'existe pas ou le lien n'est plus valide.</p>
                        <a href="<?php echo esc_url($servicesPageUrl); ?>" class="tezdev-btn">Prendre un rendez-vous</a>
                    </div>

                    <!-- Cancelled success -->
                    <div id="tezdev-manage-cancelled" style="display: none;">
                        <div class="tezdev-category is-open">
                            <div style="background: white; border-radius: 8px; padding: 2rem; text-align: center;">
                                <div class="tezdev-confirmation-icon">✓</div>
                                <h3 style="margin: 1rem 0 0.5rem 0;">Réservation annulée</h3>
                                <p style="color: #6b7280; margin: 1rem 0;">Votre réservation a bien été annulée.<br>Un email de confirmation vous a été envoyé.</p>
                                <a href="<?php echo esc_url($servicesPageUrl); ?>" class="tezdev-btn" style="margin-top: 1rem;">Prendre un nouveau rendez-vous</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tezdev-sidebar-column">
                <div class="tezdev-opening-hours">
                    <h3 class="tezdev-opening-hours-title">Horaires d'ouverture</h3>
                    <?php echo $this->renderOpeningHours(); ?>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}
