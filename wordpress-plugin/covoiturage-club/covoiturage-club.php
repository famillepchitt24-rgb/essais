<?php
/**
 * Plugin Name: Covoiturage du club
 * Description: Application privée de covoiturage pour les adhérents d’un club.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Club
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) {
    exit;
}

define('COVOITURAGE_CLUB_VERSION', '1.0.0');
define('COVOITURAGE_CLUB_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('COVOITURAGE_CLUB_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once COVOITURAGE_CLUB_PLUGIN_DIR . 'includes/class-covoiturage-club-db.php';

function covoiturage_club_db()
{
    global $wpdb;
    static $db = null;
    if ($db === null) {
        $db = new Covoiturage_Club_DB($wpdb);
    }
    return $db;
}

register_activation_hook(__FILE__, 'covoiturage_club_activate');

function covoiturage_club_activate()
{
    covoiturage_club_db()->create_tables();
}

function covoiturage_club_session_start()
{
    if (is_admin() || (function_exists('wp_doing_ajax') && wp_doing_ajax())) {
        return;
    }
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_set_cookie_params(
            array(
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => is_ssl(),
                'path' => '/',
            )
        );
        session_start();
    }
}
add_action('init', 'covoiturage_club_session_start');

function covoiturage_club_current_member()
{
    if (empty($_SESSION['covoiturage_member_id'])) {
        return null;
    }
    return covoiturage_club_db()->get_member((int) $_SESSION['covoiturage_member_id']);
}

function covoiturage_club_token($action)
{
    $member_id = isset($_SESSION['covoiturage_member_id']) ? (int) $_SESSION['covoiturage_member_id'] : 0;
    return hash_hmac('sha256', $action . '|' . $member_id, wp_salt('auth'));
}

function covoiturage_club_form_hidden($action)
{
    echo '<input type="hidden" name="covoiturage_action" value="' . esc_attr($action) . '">';
    echo '<input type="hidden" name="covoiturage_token" value="' . esc_attr(covoiturage_club_token($action)) . '">';
}

function covoiturage_club_verify_token($action)
{
    $token = isset($_POST['covoiturage_token']) ? sanitize_text_field(wp_unslash($_POST['covoiturage_token'])) : '';
    return $token !== '' && hash_equals(covoiturage_club_token($action), $token);
}

function covoiturage_club_fail($message, $response = 400)
{
    wp_die(esc_html($message), '', array('response' => $response));
}

function covoiturage_club_fail_wp_error($error)
{
    $responses = array(
        'TRIP_NOT_FOUND' => 404,
        'FORBIDDEN' => 403,
        'OWN_TRIP' => 409,
        'ALREADY_JOINED' => 409,
        'TRIP_FULL' => 409,
        'TRIP_PAST' => 409,
        'ALREADY_BOOKED' => 409,
        'NOT_JOINED' => 409,
    );
    $code = $error->get_error_code();
    covoiturage_club_fail($error->get_error_message(), isset($responses[$code]) ? $responses[$code] : 500);
}

function covoiturage_club_require_member()
{
    $member = covoiturage_club_current_member();
    if (!$member) {
        covoiturage_club_fail('Connectez-vous pour continuer.', 403);
    }
    return $member;
}

function covoiturage_club_content_url()
{
    $pages = get_pages(array('post_status' => 'publish'));
    foreach ($pages as $page) {
        if (false !== strpos($page->post_content, '[covoiturage_club]') || false !== strpos($page->post_content, '[covoiturage_railway_stats]')) {
            return get_permalink($page);
        }
    }
    return home_url('/');
}

function covoiturage_club_redirect()
{
    wp_safe_redirect(covoiturage_club_content_url());
    exit;
}

function covoiturage_club_handle_post()
{
    if (empty($_POST['covoiturage_action'])) {
        return;
    }

    $action = sanitize_key(wp_unslash($_POST['covoiturage_action']));
    if (!covoiturage_club_verify_token($action)) {
        covoiturage_club_fail('Requête invalide.', 403);
    }

    if ($action === 'login') {
        $access_code = isset($_POST['access_code']) ? (string) wp_unslash($_POST['access_code']) : '';
        $first_name = isset($_POST['first_name']) ? trim(sanitize_text_field(wp_unslash($_POST['first_name']))) : '';
        $last_initial = isset($_POST['last_initial']) ? trim(sanitize_text_field(wp_unslash($_POST['last_initial']))) : '';
        $hash = get_option('covoiturage_club_access_code');

        if (!$hash || !password_verify($access_code, $hash)) {
            covoiturage_club_fail('Code d’accès incorrect.', 403);
        }
        if (!preg_match('/^[\p{L}][\p{L}\p{M}\' -]{0,29}$/u', $first_name) || !preg_match('/^\p{L}$/u', $last_initial)) {
            covoiturage_club_fail('Indiquez un prénom valide et l’initiale de votre nom.', 400);
        }

        $last_initial = function_exists('mb_strtoupper') ? mb_strtoupper($last_initial, 'UTF-8') : strtoupper($last_initial);
        $member = covoiturage_club_db()->find_member($first_name, $last_initial);
        if (!$member) {
            $member = covoiturage_club_db()->create_member($first_name, $last_initial);
            if (is_wp_error($member)) {
                covoiturage_club_fail_wp_error($member);
            }
        }
        $_SESSION['covoiturage_member_id'] = (int) $member['id'];
        covoiturage_club_redirect();
    }

    $member = covoiturage_club_require_member();

    if ($action === 'logout') {
        unset($_SESSION['covoiturage_member_id']);
        covoiturage_club_redirect();
    }

    if ($action === 'set_mode') {
        $mode = isset($_POST['travel_mode']) ? sanitize_key(wp_unslash($_POST['travel_mode'])) : '';
        if (!in_array($mode, array('direct', 'carpool'), true)) {
            covoiturage_club_fail('Choix de déplacement invalide.', 400);
        }
        covoiturage_club_db()->update_travel_mode($member['id'], $mode);
        covoiturage_club_redirect();
    }

    if ($action === 'create_trip') {
        if ($member['travel_mode'] === 'direct') {
            covoiturage_club_fail('Vous avez choisi de vous rendre directement sur place.', 409);
        }
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        $period = isset($_POST['period']) ? sanitize_key(wp_unslash($_POST['period'])) : '';
        $seats = isset($_POST['seats']) ? (int) $_POST['seats'] : 0;
        $date_obj = DateTime::createFromFormat('Y-m-d', $date);

        if (!$date_obj || $date_obj->format('Y-m-d') !== $date || $date < current_time('Y-m-d')) {
            covoiturage_club_fail('Choisissez une date valide, aujourd’hui ou plus tard.', 400);
        }
        if (!in_array($period, array('morning', 'full_day'), true) || $seats < 2 || $seats > 4) {
            covoiturage_club_fail('Choisissez une période et entre 2 et 4 places.', 400);
        }

        $result = covoiturage_club_db()->create_trip((int) $member['id'], $date, $period, $seats);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'join_trip') {
        if ($member['travel_mode'] === 'direct') {
            covoiturage_club_fail('Vous avez choisi de vous rendre directement sur place.', 409);
        }
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $result = covoiturage_club_db()->join_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'leave_trip') {
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $result = covoiturage_club_db()->leave_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'delete_trip') {
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $result = covoiturage_club_db()->delete_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    covoiturage_club_fail('Action inconnue.', 400);
}
add_action('init', 'covoiturage_club_handle_post', 20);

function covoiturage_club_car_icon($kind, $label, $visible_label)
{
    return '<span class="cc-seat cc-' . esc_attr($kind) . '" title="' . esc_attr($label) . '">'
        . '<svg class="cc-car cc-' . esc_attr($kind) . '" role="img" aria-label="' . esc_attr($label) . '"><use href="#cc-icon-car"></use></svg>'
        . '<span class="cc-seat-label">' . esc_html($visible_label) . '</span></span>';
}

function covoiturage_club_render_trip($trip, $member)
{
    $db = covoiturage_club_db();
    $driver = $db->get_driver($trip);
    $passengers = $db->get_passengers((int) $trip['id']);
    $available = max(0, (int) $trip['seats'] - count($passengers));
    $is_driver = (int) $trip['driver_id'] === (int) $member['id'];
    $is_passenger = false;
    foreach ($passengers as $passenger) {
        if ((int) $passenger['id'] === (int) $member['id']) {
            $is_passenger = true;
            break;
        }
    }
    $can_join = !$is_driver && !$is_passenger && $available > 0
        && $trip['trip_date'] >= current_time('Y-m-d')
        && !$db->trip_has_conflict((int) $member['id'], $trip['trip_date'], (int) $trip['id']);
    $driver_name = $driver ? $driver['first_name'] . ' ' . $driver['last_initial'] . '.' : 'Conducteur inconnu';
    $period_label = $trip['period'] === 'full_day' ? 'Journée' : 'Matin';

    ob_start();
    ?>
    <article class="cc-trip-card">
        <div class="cc-trip-header">
            <h3><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($trip['trip_date']))); ?></h3>
            <span class="cc-badge"><?php echo esc_html($period_label); ?></span>
        </div>
        <p class="cc-driver-line">Conducteur : <?php echo esc_html($driver_name); ?></p>
        <div class="cc-seats">
            <?php echo covoiturage_club_car_icon('driver', 'Conducteur : ' . $driver_name, 'Conducteur'); ?>
            <?php for ($index = 0; $index < (int) $trip['seats']; $index++) : ?>
                <?php if (isset($passengers[$index])) : ?>
                    <?php
                    $passenger_name = $passengers[$index]['first_name'] . ' ' . $passengers[$index]['last_initial'] . '.';
                    echo covoiturage_club_car_icon('occupied', 'Place occupée : ' . $passenger_name, $passengers[$index]['first_name']);
                    ?>
                <?php else : ?>
                    <?php echo covoiturage_club_car_icon('available', 'Place disponible', 'Libre'); ?>
                <?php endif; ?>
            <?php endfor; ?>
        </div>
        <p class="cc-seat-count">
            <?php echo $available === 0 ? 'Toutes les places sont occupées' : $available . ' place' . ($available > 1 ? 's' : '') . ' disponible' . ($available > 1 ? 's' : ''); ?>
        </p>
        <?php if ($passengers) : ?>
            <p class="cc-passenger-line">Voyageurs :
                <?php
                $names = array();
                foreach ($passengers as $passenger) {
                    $names[] = $passenger['first_name'] . ' ' . $passenger['last_initial'] . '.';
                }
                echo esc_html(implode(', ', $names));
                ?>
            </p>
        <?php endif; ?>
        <?php if ($is_driver) : ?>
            <form method="post">
                <?php covoiturage_club_form_hidden('delete_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <button class="cc-button cc-button-danger" type="submit">Annuler le trajet</button>
            </form>
        <?php elseif ($is_passenger) : ?>
            <form method="post">
                <?php covoiturage_club_form_hidden('leave_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <button class="cc-button cc-button-quiet" type="submit">Je me désiste</button>
            </form>
        <?php elseif ($can_join) : ?>
            <form method="post">
                <?php covoiturage_club_form_hidden('join_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <button class="cc-button cc-button-primary" type="submit">Rejoindre le trajet</button>
            </form>
        <?php else : ?>
            <button class="cc-button cc-button-quiet" type="button" disabled>
                <?php echo $available === 0 ? 'Trajet complet' : ($trip['trip_date'] < current_time('Y-m-d') ? 'Trajet passé' : 'Déjà engagé ce jour'); ?>
            </button>
        <?php endif; ?>
    </article>
    <?php
    return ob_get_clean();
}

function covoiturage_club_render_stats($stats)
{
    ob_start();
    ?>
    <section class="cc-card cc-stats-card">
        <p class="cc-eyebrow">Récapitulatif</p>
        <h2>Participants</h2>
        <div class="cc-stats-grid">
            <div class="cc-stat">
                <span class="cc-stat-value"><?php echo (int) $stats['direct']; ?></span>
                <span class="cc-stat-label">Vont directement sur place</span>
            </div>
            <div class="cc-stat">
                <span class="cc-stat-value"><?php echo (int) $stats['carpool']; ?></span>
                <span class="cc-stat-label">Font du covoiturage</span>
            </div>
        </div>
        <p class="cc-stats-total">Participants au total : <strong><?php echo (int) $stats['participants']; ?></strong></p>
        <p class="cc-stats-roles">Conducteurs : <?php echo (int) $stats['drivers']; ?> · Passagers : <?php echo (int) $stats['passengers']; ?></p>
    </section>
    <?php
    return ob_get_clean();
}

function covoiturage_club_shortcode()
{
    $member = covoiturage_club_current_member();
    $db = covoiturage_club_db();

    if (!$member) {
        if (!get_option('covoiturage_club_access_code')) {
            return '<p>Le code d’accès doit être configuré dans les réglages WordPress.</p>';
        }
        ob_start();
        ?>
        <section class="cc-card cc-login-card">
            <p class="cc-eyebrow">Application privée</p>
            <h2>Accès adhérents</h2>
            <p>Réservé aux adhérents du club. Indiquez le code d’accès, votre prénom et l’initiale de votre nom.</p>
            <form method="post" class="cc-form">
                <?php covoiturage_club_form_hidden('login'); ?>
                <div class="cc-field">
                    <label for="cc-access-code">Code d’accès du club</label>
                    <input id="cc-access-code" name="access_code" type="password" required>
                </div>
                <div class="cc-field-row">
                    <div class="cc-field">
                        <label for="cc-first-name">Prénom</label>
                        <input id="cc-first-name" name="first_name" type="text" maxlength="30" required>
                    </div>
                    <div class="cc-field cc-initial-field">
                        <label for="cc-last-initial">Initiale du nom</label>
                        <input id="cc-last-initial" name="last_initial" type="text" maxlength="1" required>
                    </div>
                </div>
                <button class="cc-button cc-button-primary" type="submit">Entrer</button>
            </form>
        </section>
        <?php
        return ob_get_clean();
    }

    $mode = $member['travel_mode'] === 'direct' ? 'direct' : 'carpool';
    $stats = $db->get_stats();
    $trips = $db->list_trips();

    ob_start();
    ?>
    <svg class="cc-svg-defs" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
        <symbol id="cc-icon-car" viewBox="0 0 64 40">
            <path d="M7 23 11 13c1.5-3.5 4-5 8-5h26c4 0 6.5 1.5 8.5 5l5 10v9h-7v-4H14v4H7v-9Z" fill="currentColor"/>
            <path d="M17 13h30l4 8H13l4-8Z" fill="#fff" opacity=".85"/>
            <circle cx="18" cy="25" r="4" fill="currentColor"/>
            <circle cx="46" cy="25" r="4" fill="currentColor"/>
            <circle cx="18" cy="25" r="1.5" fill="#fff"/>
            <circle cx="46" cy="25" r="1.5" fill="#fff"/>
        </symbol>
    </svg>
    <div class="cc-member-bar">
        <span><?php echo esc_html($member['first_name'] . ' ' . $member['last_initial'] . '.'); ?></span>
        <form method="post">
            <?php covoiturage_club_form_hidden('logout'); ?>
            <button class="cc-button cc-button-quiet" type="submit">Se déconnecter</button>
        </form>
    </div>
    <section class="cc-card">
        <p class="cc-eyebrow">Votre déplacement</p>
        <h2>Comment allez-vous sur place ?</h2>
        <form method="post">
            <?php covoiturage_club_form_hidden('set_mode'); ?>
            <div class="cc-mode-options" role="radiogroup" aria-label="Choix de déplacement">
                <label class="cc-mode-option">
                    <input type="radio" name="travel_mode" value="direct" <?php checked($mode, 'direct'); ?>>
                    <span><strong>Je vais directement sur place</strong><small>Je n’ai pas besoin de covoiturage.</small></span>
                </label>
                <label class="cc-mode-option">
                    <input type="radio" name="travel_mode" value="carpool" <?php checked($mode, 'carpool'); ?>>
                    <span><strong>Je fais du covoiturage</strong><small>Je propose ou je réserve une place.</small></span>
                </label>
            </div>
            <button class="cc-button cc-button-primary" type="submit">Enregistrer mon choix</button>
        </form>
    </section>
    <?php if ($mode === 'carpool') : ?>
        <section class="cc-card">
            <p class="cc-eyebrow">Offrir une place</p>
            <h2>Proposer un trajet</h2>
            <form method="post" class="cc-trip-form">
                <?php covoiturage_club_form_hidden('create_trip'); ?>
                <div class="cc-field">
                    <label for="cc-trip-date">Date</label>
                    <input id="cc-trip-date" name="trip_date" type="date" min="<?php echo esc_attr(current_time('Y-m-d')); ?>" required>
                </div>
                <div class="cc-field">
                    <label for="cc-period">Période</label>
                    <select id="cc-period" name="period">
                        <option value="morning">Matin</option>
                        <option value="full_day">Journée</option>
                    </select>
                </div>
                <div class="cc-field">
                    <label for="cc-seats">Places voyageur</label>
                    <select id="cc-seats" name="seats">
                        <option value="2">2 places</option>
                        <option value="3">3 places</option>
                        <option value="4">4 places</option>
                    </select>
                    <small>Le conducteur est indiqué séparément.</small>
                </div>
                <button class="cc-button cc-button-primary" type="submit">Publier le trajet</button>
            </form>
        </section>
        <section class="cc-card">
            <p class="cc-eyebrow">Trajets du club</p>
            <h2>Places à pourvoir</h2>
            <div class="cc-trips-list">
                <?php if (!$trips) : ?>
                    <p class="cc-empty-state">Aucun trajet pour le moment. Proposez le premier trajet !</p>
                <?php else : ?>
                    <?php foreach ($trips as $trip) : ?>
                        <?php echo covoiturage_club_render_trip($trip, $member); ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php else : ?>
        <p class="cc-card cc-direct-message">Vous vous rendez directement sur place. Les trajets de covoiturage sont masqués.</p>
    <?php endif; ?>
    <?php echo covoiturage_club_render_stats($stats); ?>
    <?php
    return ob_get_clean();
}
add_shortcode('covoiturage_club', 'covoiturage_club_shortcode');

function covoiturage_club_railway_stats_shortcode()
{
    $url = get_option('covoiturage_railway_url');
    $token = get_option('covoiturage_railway_stats_token');
    if (!$url || !$token) {
        return '<p>Configurez l’URL Railway et le jeton de statistiques dans les réglages du plugin.</p>';
    }

    $endpoint = untrailingslashit($url) . '/api/stats';
    $cache_key = 'covoiturage_railway_stats_' . md5($endpoint);
    $stats = get_transient($cache_key);

    if (false === $stats) {
        $response = wp_remote_get(
            $endpoint,
            array(
                'headers' => array('Authorization' => 'Bearer ' . $token),
                'timeout' => 10,
            )
        );
        if (is_wp_error($response)) {
            return '<p>Impossible de contacter Railway.</p>';
        }
        if (200 !== wp_remote_retrieve_response_code($response)) {
            return '<p>Railway a répondu avec une erreur.</p>';
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data['stats']) || !is_array($data['stats'])) {
            return '<p>La réponse de Railway est invalide.</p>';
        }

        $stats = $data['stats'];
        foreach (array('participants', 'direct', 'carpool', 'drivers', 'passengers') as $key) {
            if (!isset($stats[$key]) || !is_numeric($stats[$key])) {
                return '<p>La réponse de Railway est incomplète.</p>';
            }
        }
        set_transient($cache_key, $stats, 5 * MINUTE_IN_SECONDS);
    }

    return covoiturage_club_render_stats($stats);
}
add_shortcode('covoiturage_railway_stats', 'covoiturage_club_railway_stats_shortcode');

function covoiturage_club_assets()
{
    wp_enqueue_style(
        'covoiturage-club',
        COVOITURAGE_CLUB_PLUGIN_URL . 'assets/plugin.css',
        array(),
        COVOITURAGE_CLUB_VERSION
    );
}
add_action('wp_enqueue_scripts', 'covoiturage_club_assets');

function covoiturage_club_admin_menu()
{
    add_menu_page(
        'Covoiturage du club',
        'Covoiturage',
        'manage_options',
        'covoiturage-club',
        'covoiturage_club_settings_page',
        'dashicons-groups',
        56
    );
}
add_action('admin_menu', 'covoiturage_club_admin_menu');

function covoiturage_club_sanitize_access_code($value)
{
    $value = (string) $value;
    if ($value === '') {
        return get_option('covoiturage_club_access_code', '');
    }
    return password_hash($value, PASSWORD_DEFAULT);
}

function covoiturage_club_sanitize_stats_token($value)
{
    $value = sanitize_text_field((string) $value);
    if ($value === '') {
        return get_option('covoiturage_railway_stats_token', '');
    }
    return $value;
}

function covoiturage_club_register_settings()
{
    register_setting(
        'covoiturage_club_settings',
        'covoiturage_club_access_code',
        array(
            'type' => 'string',
            'sanitize_callback' => 'covoiturage_club_sanitize_access_code',
            'default' => '',
        )
    );
    register_setting(
        'covoiturage_club_settings',
        'covoiturage_railway_url',
        array(
            'type' => 'string',
            'sanitize_callback' => 'esc_url_raw',
            'default' => '',
        )
    );
    register_setting(
        'covoiturage_club_settings',
        'covoiturage_railway_stats_token',
        array(
            'type' => 'string',
            'sanitize_callback' => 'covoiturage_club_sanitize_stats_token',
            'default' => '',
        )
    );
}
add_action('admin_init', 'covoiturage_club_register_settings');

function covoiturage_club_settings_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Covoiturage du club</h1>
        <p>Définissez le code d’accès communiqué aux adhérents, puis ajoutez le shortcode <code>[covoiturage_club]</code> dans une page. Pour afficher les chiffres Railway, configurez ci-dessous l’URL et le jeton, puis utilisez <code>[covoiturage_railway_stats]</code>.</p>
        <form method="post" action="options.php">
            <?php settings_fields('covoiturage_club_settings'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="covoiturage_club_access_code">Code d’accès du club</label></th>
                    <td>
                        <input id="covoiturage_club_access_code" name="covoiturage_club_access_code" type="password" value="" autocomplete="new-password" class="regular-text">
                        <p class="description">Laissez ce champ vide pour conserver le code actuel.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="covoiturage_railway_url">URL de l’application Railway</label></th>
                    <td>
                        <input id="covoiturage_railway_url" name="covoiturage_railway_url" type="url" value="<?php echo esc_attr(get_option('covoiturage_railway_url')); ?>" class="regular-text" placeholder="https://votre-application.up.railway.app">
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="covoiturage_railway_stats_token">Jeton des statistiques Railway</label></th>
                    <td>
                        <input id="covoiturage_railway_stats_token" name="covoiturage_railway_stats_token" type="password" value="" autocomplete="new-password" class="regular-text">
                        <p class="description">Laissez ce champ vide pour conserver le jeton actuel.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Enregistrer les réglages'); ?>
        </form>
    </div>
    <?php
}
