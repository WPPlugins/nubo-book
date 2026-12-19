(function($) {
    'use strict';

    // Symbole de devise fourni par l'API (repli sur €)
    const currencySymbol = (typeof tezdevBooking !== 'undefined' && tezdevBooking.currencySymbol) ? tezdevBooking.currencySymbol : '€';

    /**
     * Formate un montant pour l'affichage : « Gratuit » quand le prix est nul,
     * sinon le montant suivi du symbole de la devise.
     */
    function formatPrice(amount) {
        const value = parseFloat(amount);
        if (!isFinite(value) || value <= 0) {
            return 'Gratuit';
        }
        return value.toFixed(2) + ' ' + currencySymbol;
    }

    // State
    let selectedServices = [];
    let selectedDate = null;
    let selectedTime = null;
    let selectedSessionId = null; // réservation d'événement : id de la session choisie
    let selectedSessionLocation = ''; // adresse / lieu de la session choisie (facultatif)
    let selectedSessionRemaining = 1; // places restantes sur la session choisie
    let currentWeekStart = new Date();
    let availabilityData = {};

    // Vrai si la réservation porte sur un service de type "événement"
    // (un événement ne se combine pas avec d'autres prestations : 1 seul service).
    function isEventBooking() {
        return selectedServices.length === 1
            && (selectedServices[0].booking_type === 'event');
    }

    // La promotion du service s'applique-t-elle à la date de RDV choisie ?
    // Les promos "nouvelle cliente" ne sont pas appliquées ici (le client n'est
    // connu qu'à la validation) : l'API les applique à la création du RDV.
    function isPromotionApplicable(s) {
        const p = s.promotion;
        if (!p || !selectedDate || p.new_customers_only) {
            return false;
        }
        const day = String(selectedDate);
        return (!p.start_date || day >= p.start_date) && (!p.end_date || day <= p.end_date);
    }

    // Promo "nouvelle cliente" couvrant la date choisie (affichée à titre indicatif).
    function isNewCustomerPromotionOnDate(s) {
        const p = s.promotion;
        if (!p || !selectedDate || !p.new_customers_only) {
            return false;
        }
        const day = String(selectedDate);
        return (!p.start_date || day >= p.start_date) && (!p.end_date || day <= p.end_date);
    }

    // Prix unitaire effectif (promo comprise si applicable à la date choisie).
    function getUnitPrice(s) {
        const base = parseFloat(s.price) || 0;
        if (isPromotionApplicable(s)) {
            return Math.min(base, parseFloat(s.promotion.promo_price) || 0);
        }
        return base;
    }

    // Montant total de la sélection courante (quantités incluses).
    function getSelectedTotalPrice() {
        return selectedServices.reduce(
            (total, s) => total + getUnitPrice(s) * (s.quantity || 1),
            0
        );
    }

    // Prestation réalisée par un collaborateur qui n'encaisse pas en ligne :
    // l'API refuse le paiement (ONLINE_PAYMENT_NOT_AVAILABLE) et la réservation
    // est alors créée sans paiement, réglée sur place.
    let onlinePaymentUnavailable = false;

    function isOnlinePaymentDue() {
        return tezdevBooking.stripeEnabled && !onlinePaymentUnavailable;
    }

    // Libellé du bouton de validation : on ne parle de paiement que si un
    // montant est réellement dû (Stripe actif ET total > 0).
    function getSubmitButtonLabel() {
        if (isEditingMode) {
            return 'Confirmer les modifications';
        }
        return (isOnlinePaymentDue() && getSelectedTotalPrice() > 0)
            ? 'Procéder au paiement'
            : 'Confirmer la réservation';
    }

    // Edit mode (modifying an existing booking)
    let isEditingMode = false;
    let editBookingId = null;
    let editToken = null;

    // Initialization
    $(document).ready(function() {
        initServicesList();
        initBookingPage();
    });

    // ========== SERVICES LIST ==========

    function initServicesList() {
        // Accordion toggle
        $(document).on('click', '.tezdev-category-header', function(e) {
            e.preventDefault();
            $(this).closest('.tezdev-category').toggleClass('is-open');
        });

        // "Choisir" button
        $(document).on('click', '.tezdev-btn-choose', function(e) {
            e.preventDefault();

            const $btn = $(this);
            const bookingType = $btn.data('service-booking-type') || 'appointment';
            const service = {
                id: $btn.data('service-id'),
                name: $btn.data('service-name'),
                duration: $btn.data('service-duration'),
                price: $btn.data('service-price'),
                // jQuery .data() parse automatiquement l'attribut JSON
                promotion: $btn.data('service-promotion') || null,
                booking_type: bookingType,
                quantity: 1
            };

            const storedServices = sessionStorage.getItem('tezdev_selected_services');
            let services = storedServices ? JSON.parse(storedServices) : [];
            const isAddingService = sessionStorage.getItem('tezdev_adding_service') === 'true';

            // Un événement se réserve seul : on ne l'ajoute jamais à un panier existant
            // et on n'ajoute jamais de prestation à un événement déjà sélectionné.
            const cartHasEvent = services.some(s => s.booking_type === 'event');
            if (bookingType === 'event' || cartHasEvent) {
                sessionStorage.setItem('tezdev_selected_services', JSON.stringify([service]));
                sessionStorage.removeItem('tezdev_adding_service');
                window.location.href = tezdevBooking.bookingPageUrl || '/reservation';
                return;
            }

            if (isAddingService && services.length > 0) {
                services.push(service);
                sessionStorage.setItem('tezdev_selected_services', JSON.stringify(services));
                sessionStorage.removeItem('tezdev_adding_service');
                window.location.href = tezdevBooking.bookingPageUrl || '/reservation';
            } else {
                sessionStorage.setItem('tezdev_selected_services', JSON.stringify([service]));
                window.location.href = tezdevBooking.bookingPageUrl || '/reservation';
            }
        });

        // Show more services
        $(document).on('click', '.tezdev-show-more', function(e) {
            e.preventDefault();
            const $category = $(this).closest('.tezdev-category');
            $category.find('.tezdev-service-item.tezdev-hidden').removeClass('tezdev-hidden');
            $(this).hide();
        });

        // Filtre par onglet de catégorie (mode tabs)
        $(document).on('click', '.tezdev-category-tab', function(e) {
            e.preventDefault();
            const $tab = $(this);
            const category = $tab.data('category');
            const $page = $tab.closest('.tezdev-services-page');

            $page.find('.tezdev-category-tab').removeClass('is-active');
            $tab.addClass('is-active');

            const $items = $page.find('.tezdev-service-item');
            if (category === 'all') {
                $items.removeClass('is-filtered-out');
            } else {
                $items.each(function() {
                    const $item = $(this);
                    if ($item.data('category') == category) {
                        $item.removeClass('is-filtered-out');
                    } else {
                        $item.addClass('is-filtered-out');
                    }
                });
            }
        });
    }

    // ========== BOOKING PAGE ==========

    function initBookingPage() {
        if (!$('.tezdev-booking-page').length) return;

        // Retour d'un paiement redirige (TWINT) : on finalise la reservation au
        // lieu de reafficher le tunnel. Les listeners restent branches pour
        // permettre un nouvel essai si la confirmation echoue.
        const resumingPayment = resumeRedirectedPayment();

        // Check edit mode (modification of existing booking)
        const modificationData = sessionStorage.getItem('tezdev_booking_modification');
        const editModeData = sessionStorage.getItem('tezdev_edit_mode');

        if (modificationData) {
            try {
                const mod = JSON.parse(modificationData);
                isEditingMode = true;
                editBookingId = mod.bookingId;
                editToken = mod.token;

                sessionStorage.setItem('tezdev_edit_mode', JSON.stringify({
                    bookingId: mod.bookingId,
                    token: mod.token,
                    customer: mod.customer
                }));

                selectedServices = mod.services.map(s => ({
                    id: s.service_id,
                    name: s.name,
                    duration: s.duration || 60,
                    price: s.price || 0,
                    quantity: s.quantity || 1
                }));

                sessionStorage.setItem('tezdev_selected_services', JSON.stringify(selectedServices));
                sessionStorage.removeItem('tezdev_booking_modification');

                if (mod.customer) {
                    const names = (mod.customer.full_name || '').split(' ');
                    $('#tezdev-firstname').val(names[0] || '');
                    $('#tezdev-lastname').val(names.slice(1).join(' ') || '');
                    $('#tezdev-email').val(mod.customer.email || '');
                    $('#tezdev-phone').val(mod.customer.phone || '');
                }

                $('.tezdev-btn-submit').text('Confirmer les modifications');
            } catch (e) {
                sessionStorage.removeItem('tezdev_booking_modification');
            }
        } else if (editModeData) {
            try {
                const editInfo = JSON.parse(editModeData);
                isEditingMode = true;
                editBookingId = editInfo.bookingId;
                editToken = editInfo.token;

                if (editInfo.customer) {
                    const names = (editInfo.customer.full_name || '').split(' ');
                    $('#tezdev-firstname').val(names[0] || '');
                    $('#tezdev-lastname').val(names.slice(1).join(' ') || '');
                    $('#tezdev-email').val(editInfo.customer.email || '');
                    $('#tezdev-phone').val(editInfo.customer.phone || '');
                }

                $('.tezdev-btn-submit').text('Confirmer les modifications');
            } catch (e) {
                sessionStorage.removeItem('tezdev_edit_mode');
            }
        }

        // Presélection via l'URL (/reservation/?service=ID) : prioritaire sur la
        // session, pour que le lien "Réserver ma place" d'une page externe
        // (ex : /evenements/) remplace un éventuel panier existant.
        const preselected = tezdevBooking.preselectedService;
        if (preselected && preselected.id) {
            sessionStorage.setItem('tezdev_selected_services', JSON.stringify([preselected]));
            sessionStorage.removeItem('tezdev_adding_service');
        }

        // Load services from session
        const storedServices = sessionStorage.getItem('tezdev_selected_services');
        if (storedServices) {
            try {
                selectedServices = JSON.parse(storedServices);
                // selectedServices sert aussi au recapitulatif de confirmation :
                // on le recharge toujours, mais sans rouvrir le tunnel quand un
                // paiement redirige est en cours de verification.
                if (selectedServices && selectedServices.length > 0 && !resumingPayment) {
                    showSelectedServices();
                    showStep2();
                    if (isEventBooking()) {
                        loadSessions();
                    } else {
                        initCalendar();
                        loadAvailability();
                    }
                }
            } catch (e) {
                console.error('Error parsing services:', e);
            }
        }

        // Add service button
        $(document).on('click', '#tezdev-add-service-btn', function(e) {
            e.preventDefault();
            sessionStorage.setItem('tezdev_selected_services', JSON.stringify(selectedServices));
            sessionStorage.setItem('tezdev_adding_service', 'true');
            window.location.href = tezdevBooking.servicesPageUrl || '/';
        });

        // Remove service
        $(document).on('click', '.tezdev-remove-service', function(e) {
            e.preventDefault();
            const index = $(this).data('index');
            selectedServices.splice(index, 1);

            if (selectedServices.length === 0) {
                sessionStorage.removeItem('tezdev_selected_services');
                hideSteps();
                var servicesUrl = tezdevBooking.servicesPageUrl || '/';
                $('#tezdev-selected-services').html('<p class="tezdev-no-service">Aucune prestation sélectionnée. <a href="' + servicesUrl + '">Choisir une prestation</a></p>');
                $('#tezdev-add-service-btn').hide();
            } else {
                sessionStorage.setItem('tezdev_selected_services', JSON.stringify(selectedServices));
                showSelectedServices();
                loadAvailability();
            }
        });

        // Navigation : 7 jours sur ordinateur, 3 jours ouverts sur mobile
        $(document).on('click', '.tezdev-prev-week', function() {
            if ($(this).prop('disabled')) return;
            if (isMobileCalendar()) {
                currentWeekStart = shiftOpenDays(currentWeekStart, -MOBILE_CALENDAR_DAYS);
            } else {
                currentWeekStart.setDate(currentWeekStart.getDate() - 7);
            }
            loadAvailability();
        });

        $(document).on('click', '.tezdev-next-week', function() {
            if (isMobileCalendar() && lastRenderedDay) {
                // Reprend au lendemain du dernier jour affiché : aucun jour sauté
                currentWeekStart = new Date(lastRenderedDay);
                currentWeekStart.setDate(currentWeekStart.getDate() + 1);
            } else {
                currentWeekStart.setDate(currentWeekStart.getDate() + 7);
            }
            loadAvailability();
        });

        // Passage ordinateur <-> mobile (rotation, redimensionnement) : on réaffiche
        if (window.matchMedia) {
            const mq = window.matchMedia(MOBILE_CALENDAR_QUERY);
            const onChange = function() {
                if (Object.keys(availabilityData || {}).length) renderCalendarColumns();
            };
            mq.addEventListener ? mq.addEventListener('change', onChange) : mq.addListener(onChange);
        }

        // Slot selection
        $(document).on('click', '.tezdev-slot', function() {
            $('.tezdev-slot').removeClass('selected');
            $(this).addClass('selected');

            selectedDate = $(this).data('date');
            selectedTime = $(this).data('time');

            $('#tezdev-selected-date').val(selectedDate);
            $('#tezdev-selected-time').val(selectedTime);

            showStep3();
        });

        // Liste d'attente : session complète (bouton sur la session) ou prochaines dates
        $(document).on('click', '.tezdev-waitlist-open', function(e) {
            e.stopPropagation();
            const $session = $(this).closest('.tezdev-session');
            const label = $session.find('.tezdev-session-date').text() + ' · ' + $session.find('.tezdev-session-time').text();
            openWaitlistForm($session.data('session-id'), label);
        });

        $(document).on('click', '.tezdev-waitlist-future', function() {
            openWaitlistForm(null, null);
        });

        $(document).on('click', '.tezdev-waitlist-submit', function() {
            submitWaitlist($(this));
        });

        // Session selection (réservation d'événement)
        $(document).on('click', '.tezdev-session:not(.is-full)', function() {
            $('.tezdev-session').removeClass('selected');
            $(this).addClass('selected');

            selectedSessionId = $(this).data('session-id');
            selectedSessionLocation = String($(this).data('location') || '');
            selectedSessionRemaining = parseInt($(this).data('remaining'), 10) || 1;
            selectedDate = String($(this).data('date'));
            selectedTime = String($(this).data('start'));

            // La durée et le prix d'un événement dépendent de la session choisie :
            // on aligne le service sélectionné sur les valeurs de la session pour que
            // le récapitulatif (et le paiement) affichent les bons montants.
            if (selectedServices.length === 1) {
                const sessionPrice = $(this).data('price');
                const sessionDuration = $(this).data('duration');
                if (sessionPrice !== undefined && sessionPrice !== '') {
                    selectedServices[0].price = sessionPrice;
                }
                if (sessionDuration !== undefined && sessionDuration !== '') {
                    selectedServices[0].duration = parseInt(sessionDuration, 10) || selectedServices[0].duration;
                }
                sessionStorage.setItem('tezdev_selected_services', JSON.stringify(selectedServices));
            }

            $('#tezdev-selected-date').val(selectedDate);
            $('#tezdev-selected-time').val(selectedTime);

            showStep3();
        });

        // Événement : changement du nombre de places
        $(document).on('change', '#tezdev-seats', function() {
            setEventSeats(parseInt($(this).val(), 10) || 1);
        });

        // Form submission
        $('#tezdev-booking-form').on('submit', function(e) {
            e.preventDefault();
            submitBooking();
        });
    }

    function showSelectedServices() {
        if (!selectedServices || selectedServices.length === 0) return;

        let html = '';
        const practitionerName = tezdevBooking.practitionerName || '';

        selectedServices.forEach((service, index) => {
            const isEvent = service.booking_type === 'event';
            // Pour un événement, la durée/le prix dépendent de la session choisie :
            // on n'affiche pas les valeurs « de base » du service.
            let detailsHtml = '';
            if (!isEvent) {
                const practitionerSuffix = practitionerName ? ' - avec ' + escapeHtml(practitionerName) : '';
                detailsHtml = `
                        <div class="tezdev-selected-service-details">
                            ${formatDuration(service.duration)} - ${formatPrice(service.price)}${practitionerSuffix}
                        </div>`;
            }
            html += `
                <div class="tezdev-selected-service-card">
                    <div class="tezdev-service-card-content">
                        <div class="tezdev-selected-service-name">${escapeHtml(service.name)}</div>${detailsHtml}
                    </div>
                    <a href="#" class="tezdev-remove-service" data-index="${index}">Supprimer</a>
                </div>
            `;
        });

        $('#tezdev-selected-services').html(html);
        // Un événement se réserve seul : pas d'ajout d'autres prestations.
        if (isEventBooking()) {
            $('#tezdev-add-service-btn').hide();
        } else {
            $('#tezdev-add-service-btn').show();
        }
    }

    function showStep2() {
        $('#tezdev-step-2').show();
    }

    function showStep3() {
        $('#tezdev-step-3').show();
        initSeatsBlock();
        // Libellé du bouton : paiement uniquement si un montant est dû
        if (!isEditingMode) {
            $('#tezdev-step-3 .tezdev-btn-submit').text(getSubmitButtonLabel());
        }
        updateSummary();
        $('html, body').animate({ scrollTop: $('#tezdev-step-3').offset().top - 50 }, 300);
    }

    // ========== PLACES MULTIPLES (ÉVÉNEMENTS) ==========

    // Affiche le sélecteur de places pour un événement (1 place par défaut),
    // le masque pour un RDV classique ou en mode modification.
    function initSeatsBlock() {
        const $block = $('#tezdev-seats-block');
        if (!isEventBooking() || isEditingMode) {
            $block.prop('hidden', true);
            $('#tezdev-participants').empty();
            return;
        }

        // Limite = places restantes de la session choisie.
        const max = Math.max(1, selectedSessionRemaining);
        let options = '';
        for (let i = 1; i <= max; i++) {
            options += '<option value="' + i + '">' + i + ' place' + (i > 1 ? 's' : '') + '</option>';
        }
        $('#tezdev-seats').html(options).val('1');
        $block.prop('hidden', false);
        setEventSeats(1);
    }

    // Applique le nombre de places : quantité du service (prix = prix x places),
    // champs des autres participants, récapitulatif et libellé du bouton.
    function setEventSeats(seats) {
        if (!isEventBooking()) return;

        selectedServices[0].quantity = seats;
        renderParticipantFields(seats - 1);
        updateSummary();
        $('#tezdev-step-3 .tezdev-btn-submit').text(getSubmitButtonLabel());
    }

    // Une fiche (prénom, nom, email, téléphone, tous obligatoires) par
    // participant en plus du réservant. Les valeurs déjà saisies sont
    // conservées quand on change le nombre de places.
    const PARTICIPANT_FIELDS = [
        { key: 'first_name', label: 'Prénom', type: 'text', autocomplete: 'given-name' },
        { key: 'last_name', label: 'Nom', type: 'text', autocomplete: 'family-name' },
        { key: 'email', label: 'Email', type: 'email', autocomplete: 'email' },
        { key: 'phone', label: 'Téléphone', type: 'tel', autocomplete: 'tel' }
    ];

    // Liste compacte : une carte repliable par participant, une seule ouverte
    // à la fois. Une carte complète affiche le nom saisi et une coche.
    function renderParticipantFields(count) {
        const $container = $('#tezdev-participants');
        const previous = collectParticipants();

        if (count <= 0) {
            $container.empty();
            return;
        }

        let html = '<p class="tezdev-participants-title">Autres participants</p>'
            + '<p class="tezdev-participants-hint">Vous êtes le participant 1. Tous les champs sont obligatoires.</p>';

        for (let i = 0; i < count; i++) {
            const p = previous[i] || {};
            const n = i + 2;
            const fields = PARTICIPANT_FIELDS.map(f => `
                        <div class="tezdev-participant-field tezdev-participant-field--${f.key}">
                            <label class="tezdev-sr-only" for="tezdev-participant-${n}-${f.key}">${f.label} participant ${n}</label>
                            <input type="${f.type}" id="tezdev-participant-${n}-${f.key}" data-field="${f.key}" value="${escapeHtml(p[f.key] || '')}" placeholder="${f.label} *" autocomplete="off" required>
                        </div>`).join('');
            html += `
                <div class="tezdev-participant" data-index="${i}">
                    <button type="button" class="tezdev-participant-toggle" aria-expanded="false" aria-controls="tezdev-participant-${n}-body">
                        <span class="tezdev-participant-label">Participant ${n}</span>
                        <span class="tezdev-participant-name"></span>
                        <span class="tezdev-participant-status"></span>
                    </button>
                    <div class="tezdev-participant-body" id="tezdev-participant-${n}-body">
                        <div class="tezdev-participant-grid">${fields}
                        </div>
                    </div>
                </div>
            `;
        }

        $container.html(html);
        $container.find('.tezdev-participant').each(function() {
            refreshParticipantHeader($(this));
        });
        openParticipant(firstIncompleteParticipant());
    }

    // Problème éventuel sur un participant ('' si la fiche est complète et valide).
    function participantProblem(p, label) {
        if (!p.first_name || !p.last_name || !p.email || !p.phone) {
            return 'Veuillez renseigner le prénom, le nom, l\'email et le téléphone du ' + label + '.';
        }
        if (!validateEmail(p.email)) return 'L\'email du ' + label + ' n\'est pas valide.';
        if (!validatePhone(p.phone)) return 'Le téléphone du ' + label + ' n\'est pas valide.';
        return '';
    }

    function readParticipant($card) {
        const p = {};
        $card.find('[data-field]').each(function() {
            p[$(this).data('field')] = $(this).val().trim();
        });
        return p;
    }

    function refreshParticipantHeader($card) {
        const p = readParticipant($card);
        const complete = participantProblem(p, '') === '';
        const name = [p.first_name, p.last_name].filter(Boolean).join(' ');
        $card.toggleClass('is-complete', complete);
        $card.find('.tezdev-participant-name').text(name);
        $card.find('.tezdev-participant-status').text(complete ? '✓' : 'À compléter');
    }

    // Ouvre une seule carte (index), referme les autres.
    function openParticipant(index) {
        $('#tezdev-participants .tezdev-participant').each(function() {
            const isTarget = parseInt($(this).data('index'), 10) === index;
            $(this).toggleClass('is-open', isTarget);
            $(this).find('.tezdev-participant-toggle').attr('aria-expanded', isTarget ? 'true' : 'false');
        });
    }

    function firstIncompleteParticipant() {
        const $incomplete = $('#tezdev-participants .tezdev-participant').not('.is-complete').first();
        return $incomplete.length ? parseInt($incomplete.data('index'), 10) : -1;
    }

    $(document).on('click', '.tezdev-participant-toggle', function() {
        const $card = $(this).closest('.tezdev-participant');
        openParticipant($card.hasClass('is-open') ? -1 : parseInt($card.data('index'), 10));
    });

    $(document).on('input', '.tezdev-participant [data-field]', function() {
        refreshParticipantHeader($(this).closest('.tezdev-participant'));
    });

    // Fiche complète et on quitte son dernier champ : on passe à la suivante.
    $(document).on('change', '.tezdev-participant [data-field]', function() {
        const $card = $(this).closest('.tezdev-participant');
        refreshParticipantHeader($card);
        if ($card.hasClass('is-complete') && $(this).is($card.find('[data-field]').last())) {
            const next = firstIncompleteParticipant();
            openParticipant(next);
            if (next >= 0) {
                $('#tezdev-participants .tezdev-participant').eq(next).find('[data-field]').first().trigger('focus');
            }
        }
    });

    // Lit les champs des autres participants (hors réservant).
    function collectParticipants() {
        return $('#tezdev-participants .tezdev-participant').map(function() {
            const p = {};
            $(this).find('[data-field]').each(function() {
                p[$(this).data('field')] = $(this).val().trim();
            });
            return p;
        }).get();
    }

    // Même règle que l'API : 0X XX XX XX XX ou +indicatif (7 à 15 chiffres).
    function validatePhone(phone) {
        const digits = phone.replace(/\D+/g, '');
        const normalized = phone.trim().startsWith('+') ? '+' + digits : digits;
        return /^0[1-9]\d{8}$/.test(normalized) || /^\+[1-9]\d{6,14}$/.test(normalized);
    }

    function getSelectedSeats() {
        return isEventBooking() ? (parseInt($('#tezdev-seats').val(), 10) || 1) : 1;
    }

    function hideSteps() {
        $('#tezdev-step-2, #tezdev-step-3').hide();
    }

    // ========== SESSIONS (ÉVÉNEMENTS) ==========

    function loadSessions() {
        const serviceId = selectedServices[0].id;

        // On masque les flèches de navigation par semaine (non pertinentes pour un événement).
        // NB : la grille des sessions vit dans .tezdev-calendar-nav — il ne faut donc PAS masquer
        // ce conteneur (sinon les sessions s'affichent mais restent invisibles).
        $('.tezdev-prev-week, .tezdev-next-week').hide();
        $('.tezdev-calendar-nav').show();
        $('#tezdev-calendar-title').text('Choisissez une date');
        $('#tezdev-calendar-grid').html('<p class="tezdev-loading">Chargement des sessions...</p>');

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: {
                action: 'tezdev_get_sessions',
                nonce: tezdevBooking.nonce,
                service_id: serviceId
            },
            success: function(response) {
                if (response.success && Array.isArray(response.data)) {
                    renderSessions(response.data);
                } else {
                    $('#tezdev-calendar-grid').html('<p class="tezdev-no-slots">Aucune session disponible pour le moment.</p>');
                }
            },
            error: function() {
                $('#tezdev-calendar-grid').html('<p class="tezdev-no-slots">Erreur de connexion.</p>');
            }
        });
    }

    // Durée d'une session en minutes à partir de "HH:MM" début/fin.
    function sessionDurationMinutes(start, end) {
        const toMin = function(t) {
            const parts = String(t || '').split(':');
            return (parseInt(parts[0], 10) || 0) * 60 + (parseInt(parts[1], 10) || 0);
        };
        let diff = toMin(end) - toMin(start);
        if (diff < 0) { diff += 24 * 60; } // garde-fou si fin après minuit
        return diff;
    }

    function renderSessions(sessions) {
        const $grid = $('#tezdev-calendar-grid');

        if (!sessions.length) {
            // Aucune date ouverte : proposer d'être prévenu(e) des prochaines sessions.
            $grid.html(
                '<p class="tezdev-no-slots">Aucune session disponible pour le moment.</p>' +
                '<div class="tezdev-waitlist-cta"><button type="button" class="tezdev-btn tezdev-waitlist-future">Me prévenir des prochaines dates</button></div>' +
                '<div id="tezdev-waitlist" class="tezdev-waitlist" hidden></div>'
            );
            return;
        }

        const html = sessions.map(function(s) {
            const remaining = parseInt(s.places_remaining, 10);
            const isFull = remaining <= 0;
            const dateObj = new Date(s.date + 'T00:00:00');
            const options = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
            const formattedDate = dateObj.toLocaleDateString('fr-FR', options);
            const start = (s.start_time || '').slice(0, 5);
            const end = (s.end_time || '').slice(0, 5);
            // Durée réelle de la session (heure de fin - heure de début), en minutes.
            const durationMin = sessionDurationMinutes(start, end);
            const sessionPrice = (s.price != null && s.price !== '') ? s.price : '';
            const sessionLocation = s.location || '';

            const placesLabel = isFull
                ? '<span class="tezdev-session-full">Complet</span>'
                : '<span class="tezdev-session-places">' + remaining + ' place' + (remaining > 1 ? 's' : '') + ' restante' + (remaining > 1 ? 's' : '') + '</span>';

            return `
                <div class="tezdev-session${isFull ? ' is-full' : ''}"
                     data-session-id="${escapeHtml(String(s.id))}"
                     data-date="${escapeHtml(s.date)}"
                     data-start="${escapeHtml(start)}"
                     data-price="${escapeHtml(String(sessionPrice))}"
                     data-duration="${escapeHtml(String(durationMin))}"
                     data-location="${escapeHtml(sessionLocation)}"
                     data-remaining="${isFull ? 0 : remaining}">
                    <div class="tezdev-session-info">
                        <span class="tezdev-session-date">${escapeHtml(formattedDate)}</span>
                        <span class="tezdev-session-time">${escapeHtml(start)} - ${escapeHtml(end)}</span>
                        ${sessionLocation ? '<span class="tezdev-session-location">' + escapeHtml(sessionLocation) + '</span>' : ''}
                    </div>
                    <div class="tezdev-session-meta">
                        ${placesLabel}
                        ${isFull ? '<button type="button" class="tezdev-btn tezdev-waitlist-open">Liste d\'attente</button>' : '<button type="button" class="tezdev-btn tezdev-session-choose">Réserver</button>'}
                    </div>
                </div>
            `;
        }).join('');

        // Toutes les sessions sont complètes : message explicite + liste d'attente.
        const allFull = sessions.every(function(s) { return parseInt(s.places_remaining, 10) <= 0; });
        const fullBanner = allFull
            ? '<div class="tezdev-event-full"><strong>Cet événement est complet.</strong> Inscrivez-vous sur la liste d\'attente : nous vous préviendrons dès qu\'une place se libère.</div>'
            : '';

        $grid.html(fullBanner + '<div class="tezdev-sessions-list">' + html + '</div><div id="tezdev-waitlist" class="tezdev-waitlist" hidden></div>');

        // Une seule session et elle est complète : ouvrir directement le formulaire.
        if (allFull && sessions.length === 1) {
            $grid.find('.tezdev-waitlist-open').first().trigger('click');
        }

        // Événement avec une seule date disponible : inutile de faire « choisir »
        // à l'internaute. On présélectionne la session et on l'envoie directement
        // à l'étape « Vos informations » / paiement.
        const $available = $grid.find('.tezdev-session:not(.is-full)');
        if ($available.length === 1) {
            $('#tezdev-calendar-title').text('Date de l\'événement');
            $available.trigger('click');
        }
    }

    // ========== LISTE D'ATTENTE (ÉVÉNEMENTS) ==========

    const SESSION_FULL_MESSAGE = 'Cette session vient d\'être complète. Revenez au choix de la date pour vous inscrire sur la liste d\'attente.';
    let waitlistSessionId = null;

    function openWaitlistForm(sessionId, sessionLabel) {
        waitlistSessionId = sessionId || null;
        const isFutureOnly = !waitlistSessionId;

        const title = isFutureOnly
            ? 'Être prévenu(e) des prochaines dates'
            : 'Liste d\'attente — ' + escapeHtml(sessionLabel || '');
        const intro = isFutureOnly
            ? 'Laissez vos coordonnées : nous vous écrirons dès qu\'une nouvelle date sera publiée.'
            : 'Laissez vos coordonnées : nous vous écrirons dès qu\'une place se libère sur cette session.';
        const consentLabel = isFutureOnly
            ? 'J\'accepte d\'être informé(e) par email des prochaines dates de cet événement.'
            : 'Me prévenir aussi des prochaines dates de cet événement.';

        const $box = $('#tezdev-waitlist');
        $box.html(`
            <h4 class="tezdev-waitlist-title">${title}</h4>
            <p class="tezdev-waitlist-intro">${intro}</p>
            <div class="tezdev-waitlist-fields">
                <input type="text" name="wl_first_name" placeholder="Prénom *" autocomplete="given-name">
                <input type="text" name="wl_last_name" placeholder="Nom" autocomplete="family-name">
                <input type="email" name="wl_email" placeholder="Email *" autocomplete="email">
                <input type="tel" name="wl_phone" placeholder="Téléphone" autocomplete="tel">
            </div>
            <label class="tezdev-waitlist-consent">
                <input type="checkbox" name="wl_notify_future"> ${consentLabel}
            </label>
            <p class="tezdev-waitlist-message" hidden></p>
            <button type="button" class="tezdev-btn tezdev-waitlist-submit">M'inscrire</button>
            <p class="tezdev-waitlist-legal">Vos coordonnées servent uniquement à vous prévenir pour cet événement. Chaque email contient un lien de désinscription.</p>
        `).removeAttr('hidden');

        $box.find('[name="wl_first_name"]').trigger('focus');
        if ($box[0] && $box[0].scrollIntoView) {
            $box[0].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    function submitWaitlist($btn) {
        const $box = $('#tezdev-waitlist');
        const $msg = $box.find('.tezdev-waitlist-message');
        const firstName = $box.find('[name="wl_first_name"]').val().trim();
        const email = $box.find('[name="wl_email"]').val().trim();
        const notifyFuture = $box.find('[name="wl_notify_future"]').is(':checked');

        const fail = function(message) {
            $msg.text(message).removeAttr('hidden');
        };

        if (!firstName || !validateEmail(email)) {
            fail('Merci d\'indiquer votre prénom et une adresse email valide.');
            return;
        }
        if (!waitlistSessionId && !notifyFuture) {
            fail('Cochez la case pour être prévenu(e) des prochaines dates.');
            return;
        }

        const defaultText = $btn.text();
        $btn.prop('disabled', true).text('Envoi...');
        $msg.attr('hidden', true);

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: {
                action: 'tezdev_join_waitlist',
                nonce: tezdevBooking.nonce,
                service_id: selectedServices[0].id,
                session_id: waitlistSessionId || '',
                first_name: firstName,
                last_name: $box.find('[name="wl_last_name"]').val().trim(),
                email: email,
                phone: $box.find('[name="wl_phone"]').val().trim(),
                notify_future_events: notifyFuture ? 1 : 0
            },
            success: function(response) {
                if (response && response.success) {
                    $box.html('<p class="tezdev-waitlist-success">' + escapeHtml(response.message || 'Inscription enregistrée.') + '</p>');
                    return;
                }
                // Une place s'est libérée entre-temps : recharger les sessions pour réserver.
                if (response && response.error_code === 'SESSION_AVAILABLE') {
                    loadSessions();
                }
                fail((response && response.message) || 'Une erreur est survenue.');
                $btn.prop('disabled', false).text(defaultText);
            },
            error: function() {
                fail('Erreur de connexion. Veuillez réessayer.');
                $btn.prop('disabled', false).text(defaultText);
            }
        });
    }

    // ========== CALENDAR ==========

    function initCalendar() {
        currentWeekStart = new Date();
        currentWeekStart.setHours(0, 0, 0, 0);
        updateCalendarTitle();
    }

    function loadAvailability() {
        if (!selectedServices || selectedServices.length === 0) return;

        const startDate = formatDate(currentWeekStart);
        const firstServiceId = selectedServices[0].id;

        let totalDuration = 0;
        selectedServices.forEach(function(service) {
            totalDuration += service.duration * (service.quantity || 1);
        });

        $('#tezdev-calendar-grid').html('<p class="tezdev-loading">Chargement des créneaux...</p>');

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: {
                action: 'tezdev_get_slots',
                nonce: tezdevBooking.nonce,
                service_id: firstServiceId,
                start_date: startDate,
                total_duration: totalDuration,
                days: 14
            },
            success: function(response) {
                if (response.success && response.data && response.data.availability) {
                    availabilityData = response.data.availability;
                    renderCalendarColumns();
                } else {
                    $('#tezdev-calendar-grid').html('<p class="tezdev-no-slots">Impossible de charger les créneaux.</p>');
                }
            },
            error: function() {
                $('#tezdev-calendar-grid').html('<p class="tezdev-no-slots">Erreur de connexion.</p>');
            }
        });

        const today = new Date();
        today.setHours(0, 0, 0, 0);
        $('.tezdev-prev-week').prop('disabled', currentWeekStart <= today);
        updateCalendarTitle();
    }

    // ========== CALENDRIER MOBILE ==========
    const MOBILE_CALENDAR_QUERY = '(max-width: 600px)';
    const MOBILE_CALENDAR_DAYS = 3;
    let lastRenderedDay = null;

    function isMobileCalendar() {
        return !!(window.matchMedia && window.matchMedia(MOBILE_CALENDAR_QUERY).matches);
    }

    function isClosedWeekday(date) {
        const closedDaysJS = (tezdevBooking.closedDays || []).map(d => d === 7 ? 0 : d);
        return closedDaysJS.includes(date.getDay());
    }

    // Décale une date de N jours OUVERTS (jours fermés de la semaine ignorés),
    // sans jamais revenir avant aujourd'hui.
    function shiftOpenDays(from, count) {
        const date = new Date(from);
        const step = count < 0 ? -1 : 1;
        let remaining = Math.abs(count);
        let guard = 0;
        while (remaining > 0 && guard < 60) {
            date.setDate(date.getDate() + step);
            if (!isClosedWeekday(date)) remaining--;
            guard++;
        }
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        return date < today ? today : date;
    }

    function updateCalendarTitle() {
        const months = ['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
        // Fin de la période affichée (connue après le rendu des colonnes)
        let endWeek = new Date(currentWeekStart);
        if (lastRenderedDay && lastRenderedDay >= currentWeekStart) {
            endWeek = new Date(lastRenderedDay);
        } else {
            endWeek.setDate(endWeek.getDate() + (isMobileCalendar() ? MOBILE_CALENDAR_DAYS - 1 : 6));
        }

        const startMonth = months[currentWeekStart.getMonth()];
        const endMonth = months[endWeek.getMonth()];
        const year = currentWeekStart.getFullYear();

        const title = startMonth === endMonth ? `${startMonth} ${year}` : `${startMonth} - ${endMonth} ${year}`;
        $('#tezdev-calendar-title').text(title);
    }

    function renderCalendarColumns() {
        const $grid = $('#tezdev-calendar-grid');
        $grid.empty();

        const days = ['DIM.', 'LUN.', 'MAR.', 'MER.', 'JEU.', 'VEN.', 'SAM.'];
        const maxSlotsToShow = 5;

        const closedDays = tezdevBooking.closedDays || [];
        const closedDaysJS = closedDays.map(d => d === 7 ? 0 : d);

        const maxDays = isMobileCalendar() ? MOBILE_CALENDAR_DAYS : 7;
        const openDays = [];
        for (let i = 0; i < 14 && openDays.length < maxDays; i++) {
            const date = new Date(currentWeekStart);
            date.setDate(date.getDate() + i);
            const dateStr = formatDate(date);
            const hasSlots = availabilityData[dateStr] && availabilityData[dateStr].slots && availabilityData[dateStr].slots.length > 0;
            // Afficher si le jour a des créneaux (inclut jours exceptionnels) ou s'il n'est pas fermé
            if (hasSlots || !closedDaysJS.includes(date.getDay())) {
                openDays.push(date);
            }
        }

        lastRenderedDay = openDays.length ? openDays[openDays.length - 1] : null;
        updateCalendarTitle();

        openDays.forEach(function(date) {
            const dateStr = formatDate(date);
            const dayName = days[date.getDay()];
            const dayNumber = date.getDate();
            const dayData = availabilityData[dateStr];

            let slotsHtml = '';
            let viewMoreBtn = '';

            if (dayData && dayData.available && dayData.slots && dayData.slots.length > 0) {
                const totalSlots = dayData.slots.length;
                dayData.slots.forEach(function(slot, slotIndex) {
                    const isHidden = slotIndex >= maxSlotsToShow;
                    const extraClass = isHidden ? ' tezdev-slot-extra tezdev-slot-hidden' : '';
                    slotsHtml += `<div class="tezdev-slot${extraClass}" data-date="${dateStr}" data-time="${slot.start}">${slot.start}</div>`;
                });

                if (totalSlots > maxSlotsToShow) {
                    viewMoreBtn = `<button class="tezdev-view-more-slots" data-date="${dateStr}">Voir plus</button>`;
                }
            } else {
                slotsHtml = '<div class="tezdev-no-slots-day"></div>';
            }

            $grid.append(`
                <div class="tezdev-calendar-column" data-date="${dateStr}">
                    <div class="tezdev-column-header">
                        <div class="tezdev-day-number">${dayNumber}</div>
                        <div class="tezdev-day-name">${dayName}</div>
                    </div>
                    <div class="tezdev-column-slots">
                        ${slotsHtml}
                        ${viewMoreBtn}
                    </div>
                </div>
            `);
        });

        // View more / View less
        $('.tezdev-view-more-slots').on('click', function(e) {
            e.preventDefault();
            const $btn = $(this);
            const $column = $btn.closest('.tezdev-calendar-column');
            const $extraSlots = $column.find('.tezdev-slot-extra');
            const isExpanded = $btn.data('expanded') === true;

            if (isExpanded) {
                $extraSlots.addClass('tezdev-slot-hidden');
                $btn.text('Voir plus');
                $btn.data('expanded', false);
            } else {
                $extraSlots.removeClass('tezdev-slot-hidden');
                $btn.text('Voir moins');
                $btn.data('expanded', true);
            }
        });
    }

    // ========== FORM ==========

    function updateSummary() {
        if (!selectedServices || selectedServices.length === 0 || !selectedDate || !selectedTime) return;

        // 'YYYY-MM-DD' seul est interprété en UTC par Date() -> décalage possible
        // d'un jour selon le fuseau. On force minuit local comme ailleurs.
        const dateObj = new Date(selectedDate + 'T00:00:00');
        const options = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
        const formattedDate = dateObj.toLocaleDateString('fr-FR', options);

        const dayData = availabilityData[selectedDate] || {};
        const modeLabel = dayData.booking_mode === 'visio' ? ' (visio)'
            : dayData.booking_mode === 'on_site' ? ' (cabinet)'
            : '';

        // Événement : la quantité = nombre de places, la durée ne se multiplie pas.
        const totalDuration = isEventBooking()
            ? (selectedServices[0].duration || 0)
            : selectedServices.reduce((total, s) => total + (s.duration * s.quantity), 0);
        const totalPrice = getSelectedTotalPrice();

        // Liste services : premier en titre principal, suivants en sous-ligne
        const servicesHtml = selectedServices.map(s => {
            const qty = s.quantity > 1
                ? (s.booking_type === 'event' ? ' (' + s.quantity + ' places)' : ' (x' + s.quantity + ')')
                : '';
            const basePrice = (parseFloat(s.price) || 0) * s.quantity;
            const unitPrice = getUnitPrice(s) * s.quantity;
            const promoLabel = s.promotion && s.promotion.label ? s.promotion.label : 'Promo';
            let priceHtml = formatPrice(basePrice);
            let promoNote = '';
            if (unitPrice < basePrice) {
                priceHtml = `<s class="tezdev-summary-price-old">${formatPrice(basePrice)}</s> ${formatPrice(unitPrice)}`;
                promoNote = `<span class="tezdev-summary-promo-note">${escapeHtml(promoLabel)}</span>`;
            } else if (isNewCustomerPromotionOnDate(s)) {
                const newPrice = Math.min(basePrice, (parseFloat(s.promotion.promo_price) || 0) * s.quantity);
                promoNote = `<span class="tezdev-summary-promo-note">${escapeHtml(promoLabel)} : ${formatPrice(newPrice)} pour une première visite (appliqué automatiquement)</span>`;
            }
            return `
                <div class="tezdev-summary-service">
                    <span class="tezdev-summary-service-name">${escapeHtml(s.name)}${qty}</span>
                    <span class="tezdev-summary-service-price">${priceHtml}</span>
                    ${promoNote}
                </div>
            `;
        }).join('');

        // Adresse spécifique à la session d'événement choisie (facultative).
        const locationHtml = selectedSessionLocation ? `
            <div class="tezdev-summary-meta tezdev-summary-location">
                <span class="tezdev-summary-meta-item">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                    <span>${escapeHtml(selectedSessionLocation)}</span>
                </span>
            </div>
        ` : '';

        const html = `
            <div class="tezdev-summary-header">Récapitulatif</div>
            <div class="tezdev-summary-services">
                ${servicesHtml}
            </div>
            <div class="tezdev-summary-meta">
                <span class="tezdev-summary-meta-item">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                    <span>${formattedDate}${modeLabel}</span>
                </span>
                <span class="tezdev-summary-meta-item">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>${selectedTime}</span>
                </span>
                <span class="tezdev-summary-meta-duration">(${formatDuration(totalDuration)})</span>
            </div>
            ${locationHtml}
            <div class="tezdev-summary-total">
                <span>Total</span>
                <span class="tezdev-summary-total-price">${formatPrice(totalPrice)}</span>
            </div>
        `;

        $('#tezdev-summary').html(html);
        $('#tezdev-selected-time').val(selectedTime);
    }

    function submitBooking() {
        const $form = $('#tezdev-booking-form');
        const $submitBtn = $form.find('.tezdev-btn-submit');

        const firstName = $('#tezdev-firstname').val().trim();
        const lastName = $('#tezdev-lastname').val().trim();
        const email = $('#tezdev-email').val().trim();

        if (!firstName || !lastName || !email) {
            showError('Veuillez remplir tous les champs obligatoires.');
            return;
        }

        if (!validateEmail(email)) {
            showError('Veuillez entrer une adresse email valide.');
            return;
        }

        const buttonTextLoading = isEditingMode ? 'Modification en cours...' : 'Réservation en cours...';
        const buttonTextDefault = getSubmitButtonLabel();
        $submitBtn.prop('disabled', true).text(buttonTextLoading);
        hideError();

        const services = selectedServices.map(service => ({
            service_id: service.id,
            quantity: service.quantity || 1
        }));

        // Réservation d'un événement (session).
        if (isEventBooking() && !isEditingMode) {
            if (!selectedSessionId) {
                showError('Veuillez choisir une session.');
                $submitBtn.prop('disabled', false).text(buttonTextDefault);
                return;
            }

            const seats = getSelectedSeats();
            const participants = collectParticipants();
            let participantError = '';
            participants.some(function(p, i) {
                participantError = participantProblem(p, 'participant ' + (i + 2));
                if (participantError) {
                    // Ouvre la fiche en défaut pour que l'erreur soit visible
                    openParticipant(i);
                    $('#tezdev-participants .tezdev-participant').eq(i).find('[data-field]').filter(function() {
                        return !$(this).val().trim();
                    }).first().trigger('focus');
                }
                return !!participantError;
            });
            if (participantError) {
                showError(participantError);
                $submitBtn.prop('disabled', false).text(buttonTextDefault);
                return;
            }

            // Événement PAYANT avec Stripe actif : passer par le flux de paiement
            // (init -> confirm) en transmettant session_id. La réservation de la
            // session est créée côté API à la confirmation du paiement.
            const eventPrice = parseFloat(selectedServices[0].price) || 0;
            if (isOnlinePaymentDue() && eventPrice > 0) {
                startPaymentFlow({
                    services: services,
                    session_id: selectedSessionId,
                    service_id: selectedServices[0].id,
                    seats: seats,
                    participants: participants,
                    date: selectedDate,
                    time: selectedTime,
                    first_name: firstName,
                    last_name: lastName,
                    email: email,
                    phone: $('#tezdev-phone').val().trim(),
                    $submitBtn: $submitBtn,
                    buttonTextDefault: buttonTextDefault
                });
                return;
            }

            // Événement gratuit (ou Stripe désactivé) : création directe avec session_id.
            $.ajax({
                url: tezdevBooking.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'tezdev_create_booking',
                    nonce: tezdevBooking.nonce,
                    service_id: selectedServices[0].id,
                    session_id: selectedSessionId,
                    seats: seats,
                    participants: JSON.stringify(participants),
                    first_name: firstName,
                    last_name: lastName,
                    email: email,
                    phone: $('#tezdev-phone').val().trim()
                },
                success: function(response) {
                    if (response.success) {
                        showConfirmation(response, false);
                        sessionStorage.removeItem('tezdev_selected_services');
                    } else {
                        let errorMessage = response.error_code === 'SESSION_FULL' ? SESSION_FULL_MESSAGE : (response.message || 'Une erreur est survenue.');
                        if (response.details && typeof response.details === 'object') {
                            const detailsText = Object.values(response.details).join(', ');
                            if (detailsText) errorMessage += ' (' + detailsText + ')';
                        }
                        showError(errorMessage);
                        $submitBtn.prop('disabled', false).text(buttonTextDefault);
                    }
                },
                error: function() {
                    showError('Erreur de connexion. Veuillez réessayer.');
                    $submitBtn.prop('disabled', false).text(buttonTextDefault);
                }
            });
            return;
        }

        // Mode edition, Stripe desactive ou total nul : flow direct sans paiement
        if (isEditingMode || !isOnlinePaymentDue() || getSelectedTotalPrice() <= 0) {
            let bookingData;
            if (isEditingMode) {
                bookingData = {
                    action: 'tezdev_update_booking',
                    nonce: tezdevBooking.nonce,
                    booking_id: editBookingId,
                    token: editToken,
                    services: JSON.stringify(services),
                    date: selectedDate,
                    time: selectedTime
                };
            } else {
                bookingData = {
                    action: 'tezdev_create_booking',
                    nonce: tezdevBooking.nonce,
                    services: JSON.stringify(services),
                    date: selectedDate,
                    time: selectedTime,
                    first_name: firstName,
                    last_name: lastName,
                    email: email,
                    phone: $('#tezdev-phone').val().trim()
                };
            }

            $.ajax({
                url: tezdevBooking.ajaxUrl,
                type: 'POST',
                data: bookingData,
                success: function(response) {
                    if (response.success) {
                        showConfirmation(response, isEditingMode);
                        sessionStorage.removeItem('tezdev_selected_services');
                        sessionStorage.removeItem('tezdev_edit_mode');
                        isEditingMode = false;
                        editBookingId = null;
                        editToken = null;
                    } else {
                        let errorMessage = response.error_code === 'SESSION_FULL' ? SESSION_FULL_MESSAGE : (response.message || 'Une erreur est survenue.');
                        if (response.details && typeof response.details === 'object') {
                            const detailsText = Object.values(response.details).join(', ');
                            if (detailsText) errorMessage += ' (' + detailsText + ')';
                        }
                        showError(errorMessage);
                        $submitBtn.prop('disabled', false).text(buttonTextDefault);
                    }
                },
                error: function() {
                    showError('Erreur de connexion. Veuillez réessayer.');
                    $submitBtn.prop('disabled', false).text(buttonTextDefault);
                }
            });
            return;
        }

        // Stripe active : flow paiement en 2 etapes (init -> confirm)
        startPaymentFlow({
            services: services,
            date: selectedDate,
            time: selectedTime,
            first_name: firstName,
            last_name: lastName,
            email: email,
            phone: $('#tezdev-phone').val().trim(),
            $submitBtn: $submitBtn,
            buttonTextDefault: buttonTextDefault
        });
    }

    // ========== PAIEMENT STRIPE ==========

    let stripeInstance = null;
    let stripeElements = null;

    // PaymentIntent en cours, conserve le temps d'un aller-retour vers TWINT.
    const PAYMENT_PENDING_KEY = 'tezdev_pending_payment_intent';

    // Parametres ajoutes par Stripe sur le return_url : ils ne doivent pas
    // rester dans l'URL apres traitement (un rechargement rejouerait la reprise).
    const STRIPE_RETURN_PARAMS = ['payment_intent', 'payment_intent_client_secret', 'redirect_status', 'source_redirect_slug'];

    /**
     * URL de retour apres un paiement redirige : la page de reservation
     * courante, debarrassee d'un eventuel retour precedent.
     */
    function buildPaymentReturnUrl() {
        const url = new URL(window.location.href);
        STRIPE_RETURN_PARAMS.forEach(function(param) {
            url.searchParams.delete(param);
        });
        return url.toString();
    }

    /**
     * Reprise du flux apres le retour de TWINT : Stripe ajoute payment_intent
     * et redirect_status a l'URL. Le payload de la reservation est stocke
     * cote Booking API (BookingPayment), la confirmation suffit donc a creer
     * le rendez-vous. Le webhook payment_intent.succeeded reste le filet de
     * securite si le client ne revient jamais sur la page.
     */
    function resumeRedirectedPayment() {
        const params = new URLSearchParams(window.location.search);
        const paymentIntentId = params.get('payment_intent') || sessionStorage.getItem(PAYMENT_PENDING_KEY);
        const redirectStatus = params.get('redirect_status');

        if (!paymentIntentId || !params.get('payment_intent')) {
            return false;
        }

        // Nettoyer l'URL : la reprise ne doit pas etre rejouee au rechargement.
        window.history.replaceState({}, document.title, buildPaymentReturnUrl());

        if (redirectStatus === 'failed') {
            sessionStorage.removeItem(PAYMENT_PENDING_KEY);
            showError('Le paiement a été refusé ou annulé. Vous pouvez réessayer.');
            return false;
        }

        hideSteps();
        $('#tezdev-payment-status').remove();
        $('.tezdev-booking-page').prepend(
            '<div id="tezdev-payment-status" class="tezdev-step"><p>Vérification du paiement en cours…</p></div>'
        );

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: {
                action: 'tezdev_confirm_payment',
                nonce: tezdevBooking.nonce,
                payment_intent_id: paymentIntentId
            },
            success: function(response) {
                $('#tezdev-payment-status').remove();
                sessionStorage.removeItem(PAYMENT_PENDING_KEY);

                if (response.success) {
                    showConfirmation(response, false);
                    sessionStorage.removeItem('tezdev_selected_services');
                } else {
                    showError(response.message || 'La réservation n\'a pas pu être finalisée. Contactez-nous.');
                }
            },
            error: function() {
                $('#tezdev-payment-status').remove();
                showError('Erreur de connexion lors de la vérification du paiement. Veuillez nous contacter.');
            }
        });

        return true;
    }

    function startPaymentFlow(ctx) {
        const initData = {
            action: 'tezdev_init_payment',
            nonce: tezdevBooking.nonce,
            services: JSON.stringify(ctx.services),
            date: ctx.date,
            time: ctx.time,
            first_name: ctx.first_name,
            last_name: ctx.last_name,
            email: ctx.email,
            phone: ctx.phone,
            deposit_percent: tezdevBooking.depositPercent || 100
        };

        // Réservation d'événement payant : transmettre la session au flux de paiement.
        if (ctx.session_id) {
            initData.session_id = ctx.session_id;
            if (ctx.service_id) {
                initData.service_id = ctx.service_id;
            }
            initData.seats = ctx.seats || 1;
            initData.participants = JSON.stringify(ctx.participants || []);
        }

        $.ajax({
            url: tezdevBooking.ajaxUrl,
            type: 'POST',
            data: initData,
            success: function(response) {
                if (!response.success && response.error_code === 'ONLINE_PAYMENT_NOT_AVAILABLE') {
                    // Réglé sur place : on relance la soumission sans paiement.
                    onlinePaymentUnavailable = true;
                    ctx.$submitBtn.prop('disabled', false).text(getSubmitButtonLabel());
                    submitBooking();
                    return;
                }
                if (!response.success) {
                    showError(response.error_code === 'SESSION_FULL' ? SESSION_FULL_MESSAGE : (response.message || 'Erreur lors de l\'initialisation du paiement.'));
                    ctx.$submitBtn.prop('disabled', false).text(ctx.buttonTextDefault);
                    return;
                }
                showPaymentStep(response, ctx);
            },
            error: function() {
                showError('Erreur de connexion. Veuillez réessayer.');
                ctx.$submitBtn.prop('disabled', false).text(ctx.buttonTextDefault);
            }
        });
    }

    function showPaymentStep(initResponse, ctx) {
        if (typeof Stripe === 'undefined') {
            showError('Stripe.js n\'a pas pu se charger. Vérifiez votre connexion.');
            ctx.$submitBtn.prop('disabled', false).text(ctx.buttonTextDefault);
            return;
        }

        stripeInstance = Stripe(initResponse.publishable_key, {
            stripeAccount: initResponse.stripe_account
        });
        stripeElements = stripeInstance.elements({
            clientSecret: initResponse.client_secret,
            appearance: {
                theme: 'stripe',
                variables: {
                    colorPrimary: getComputedStyle(document.documentElement).getPropertyValue('--tezdev-primary').trim() || '#6366f1',
                    fontFamily: 'system-ui, -apple-system, sans-serif'
                }
            }
        });

        // Affichage UI : remplacer l'etape formulaire par l'etape paiement
        $('#tezdev-step-3').hide();
        if ($('#tezdev-step-payment').length === 0) {
            $('#tezdev-step-3').after(buildPaymentStepHtml(initResponse));
        }
        $('#tezdev-step-payment').show();

        const paymentElement = stripeElements.create('payment');
        paymentElement.mount('#tezdev-payment-element');

        ctx.$submitBtn.prop('disabled', false).text(ctx.buttonTextDefault);

        $('#tezdev-pay-button').off('click').on('click', function(e) {
            e.preventDefault();
            confirmStripePayment(initResponse, ctx, $(this));
        });

        $('#tezdev-pay-back').off('click').on('click', function(e) {
            e.preventDefault();
            $('#tezdev-step-payment').hide();
            $('#tezdev-step-3').show();
        });
    }

    function buildPaymentStepHtml(initResponse) {
        const amount = (initResponse.amount / 100).toFixed(2).replace('.', ',');
        return `
            <div id="tezdev-step-payment" class="tezdev-step" style="display:none;">
                <h3 class="tezdev-step-title">Paiement de l'acompte</h3>
                <p class="tezdev-step-subtitle">Acompte à régler : <strong>${amount} ${currencySymbol}</strong></p>
                <div id="tezdev-payment-element" class="tezdev-payment-element"></div>
                <div id="tezdev-payment-error" class="tezdev-error" style="display:none;"></div>
                <div class="tezdev-payment-actions">
                    <button type="button" id="tezdev-pay-back" class="tezdev-btn tezdev-btn-secondary">Retour</button>
                    <button type="button" id="tezdev-pay-button" class="tezdev-btn tezdev-btn-submit">Payer ${amount} ${currencySymbol}</button>
                </div>
            </div>
        `;
    }

    function confirmStripePayment(initResponse, ctx, $payBtn) {
        const originalText = $payBtn.text();
        $payBtn.prop('disabled', true).text('Paiement en cours...');
        $('#tezdev-payment-error').hide();

        // TWINT impose une sortie de page (redirection vers l'app mobile ou QR
        // code sur desktop) : Stripe exige donc un return_url. La carte reste
        // traitee sur place grace a redirect: 'if_required'.
        sessionStorage.setItem(PAYMENT_PENDING_KEY, initResponse.payment_intent_id);

        stripeInstance.confirmPayment({
            elements: stripeElements,
            confirmParams: {
                return_url: buildPaymentReturnUrl()
            },
            redirect: 'if_required'
        }).then(function(result) {
            if (result.error) {
                $('#tezdev-payment-error').text(result.error.message || 'Le paiement a échoué.').show();
                $payBtn.prop('disabled', false).text(originalText);
                return;
            }

            // PI succeeded : finaliser cote serveur
            $.ajax({
                url: tezdevBooking.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'tezdev_confirm_payment',
                    nonce: tezdevBooking.nonce,
                    payment_intent_id: initResponse.payment_intent_id
                },
                success: function(response) {
                    if (response.success) {
                        $('#tezdev-step-payment').hide();
                        showConfirmation(response, false);
                        sessionStorage.removeItem(PAYMENT_PENDING_KEY);
                        sessionStorage.removeItem('tezdev_selected_services');
                    } else {
                        $('#tezdev-payment-error').text(response.message || 'Réservation impossible.').show();
                        $payBtn.prop('disabled', false).text(originalText);
                    }
                },
                error: function() {
                    $('#tezdev-payment-error').text('Erreur de connexion. Veuillez réessayer.').show();
                    $payBtn.prop('disabled', false).text(originalText);
                }
            });
        });
    }

    function showConfirmation(response, isEditing) {
        $('#tezdev-step-1, #tezdev-step-2, #tezdev-step-3').hide();

        const booking = response.booking || {};

        let servicesHtml = '<p><strong>Prestations :</strong></p><ul>';
        if (selectedServices && selectedServices.length > 0) {
            selectedServices.forEach(service => {
                servicesHtml += `<li>${escapeHtml(service.name)}</li>`;
            });
        }
        servicesHtml += '</ul>';

        const bookingDate = booking.date || selectedDate;
        const dayData = availabilityData[bookingDate] || {};
        const modeLabel = dayData.booking_mode === 'visio' ? ' (visio)'
            : dayData.booking_mode === 'on_site' ? ' (cabinet)'
            : '';

        const instructionsHtml = tezdevBooking.bookingInstructions ? `
            <div class="tezdev-summary-instructions">
                <strong>Informations pratiques</strong>
                <div>${escapeHtml(tezdevBooking.bookingInstructions).replace(/\n/g, '<br>')}</div>
            </div>
        ` : '';

        const html = `
            ${servicesHtml}
            <p><strong>Date :</strong> ${bookingDate}${modeLabel}</p>
            <p><strong>Heure :</strong> ${booking.time || selectedTime}</p>
            ${instructionsHtml}
        `;

        $('#tezdev-confirmation-details').html(html);

        const $confirmation = $('#tezdev-step-confirmation');
        if (isEditing) {
            $confirmation.find('h3').first().text('Modifications confirmées !');
            $confirmation.find('.tezdev-confirmation p').first().text('Votre rendez-vous a bien été mis à jour.');
            $confirmation.find('p').filter(function() {
                return $(this).text().includes('email de confirmation');
            }).text('Un email de confirmation vous a été envoyé avec les nouvelles informations.');
        }

        $confirmation.show();
        $('html, body').animate({ scrollTop: 0 }, 300);
    }

    // ========== HELPERS ==========

    function formatDate(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function formatDuration(minutes) {
        if (minutes >= 60) {
            const hours = Math.floor(minutes / 60);
            const mins = minutes % 60;
            return mins > 0 ? `${hours}h${mins}` : `${hours}h`;
        }
        return `${minutes}min`;
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function validateEmail(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    }

    function showError(message) {
        $('#tezdev-error').text(message).show();
    }

    function hideError() {
        $('#tezdev-error').hide();
    }

})(jQuery);
