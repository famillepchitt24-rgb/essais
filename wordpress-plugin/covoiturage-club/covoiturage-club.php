<?php
/**
 * Plugin Name: Covoiturage du club
 * Description: Application privée de covoiturage pour les adhérents d’un club.
 * Version: 1.5.7
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Club
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) {
    exit;
}

define('COVOITURAGE_CLUB_VERSION', '1.5.7');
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
    update_option('covoiturage_club_db_version', '6');
}

function covoiturage_club_maybe_upgrade()
{
    if (get_option('covoiturage_club_db_version') !== '6') {
        covoiturage_club_db()->create_tables();
        update_option('covoiturage_club_db_version', '6');
    }
}
add_action('init', 'covoiturage_club_maybe_upgrade', 5);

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

function covoiturage_club_carpool_choices_validated($date, $member)
{
    if (!isset($member['travel_mode']) || $member['travel_mode'] !== 'carpool') {
        return false;
    }
    return isset($_SESSION['covoiturage_choices_confirmed'][$date])
        && $_SESSION['covoiturage_choices_confirmed'][$date] === 'carpool';
}

function covoiturage_club_require_carpool_choices($date, $member)
{
    if (!covoiturage_club_carpool_choices_validated($date, $member)) {
        covoiturage_club_fail('Validez le choix Covoiturage dans Enregistrer mes choix.', 409);
    }
}

function covoiturage_club_period_label($period)
{
    if ($period === 'morning') {
        return 'Matin';
    }
    if ($period === 'afternoon') {
        return 'Après-midi';
    }
    return 'Journée';
}

function covoiturage_club_token($action)
{
    $member_id = isset($_SESSION['covoiturage_member_id']) ? (int) $_SESSION['covoiturage_member_id'] : 0;
    return hash_hmac('sha256', $action . '|' . $member_id, wp_salt('auth'));
}

function covoiturage_club_current_url()
{
    if (empty($_SERVER['REQUEST_URI'])) {
        return covoiturage_club_content_url();
    }
    $home = wp_parse_url(home_url());
    if (empty($home['scheme']) || empty($home['host'])) {
        return covoiturage_club_content_url();
    }
    $url = $home['scheme'] . '://' . $home['host'];
    if (!empty($home['port'])) {
        $url .= ':' . $home['port'];
    }
    return $url . wp_unslash($_SERVER['REQUEST_URI']);
}

function covoiturage_club_form_hidden($action)
{
    echo '<input type="hidden" name="covoiturage_action" value="' . esc_attr($action) . '">';
    echo '<input type="hidden" name="covoiturage_token" value="' . esc_attr(covoiturage_club_token($action)) . '">';
    echo '<input type="hidden" name="return_url" value="' . esc_attr(covoiturage_club_current_url()) . '">';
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
        'TRIP_CANCELLED' => 409,
        'INVALID_PARTY_SIZE' => 400,
        'INVALID_PERIOD' => 400,
        'INVALID_SEAT' => 400,
        'SEAT_TAKEN' => 409,
        'INVALID_STATUS' => 409,
        'UNAVAILABLE_PERIOD' => 409,
        'ALREADY_WAITING' => 409,
        'NOT_WAITING' => 409,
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

function covoiturage_club_choices_open_key($date, $trip_id = 0)
{
    if ($trip_id) {
        return 'trip-' . (int) $trip_id;
    }
    return $date ? 'date-' . $date : '';
}

function covoiturage_club_choices_is_open($date, $trip_id = 0)
{
    $open = isset($_GET['cc_choices_open']) ? sanitize_text_field(wp_unslash($_GET['cc_choices_open'])) : '';
    if ($open === '') {
        return false;
    }
    $date_key = $date ? 'date-' . $date : '';
    return $open === covoiturage_club_choices_open_key($date, $trip_id) || ($date_key !== '' && $open === $date_key);
}

function covoiturage_club_redirect()
{
    $url = covoiturage_club_content_url();
    $action = isset($_POST['covoiturage_action']) ? sanitize_key(wp_unslash($_POST['covoiturage_action'])) : '';

    if ($action !== 'login' && $action !== 'logout') {
        $return_url = isset($_POST['return_url']) ? esc_url_raw(wp_unslash($_POST['return_url'])) : '';
        $referer = $return_url ? $return_url : wp_get_referer();
        if ($referer) {
            $url = wp_validate_redirect($referer, $url);
        }
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        if ($date && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = '';
        }
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $open_key = covoiturage_club_choices_open_key($date, $trip_id);
        if ($open_key !== '') {
            if (false !== strpos($url, '#')) {
                $url = substr($url, 0, strpos($url, '#'));
            }
            $url = remove_query_arg('cc_choices_open', $url);
            $url = add_query_arg('cc_choices_open', $open_key, $url);
            $url .= strpos($open_key, 'date-') === 0 ? '#cc-trips' : '#cc-' . $open_key;
        }
    }

    wp_safe_redirect($url);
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
        if (!preg_match('/^[\p{L}][\p{L}\p{M}\' -]{0,29}$/u', $first_name)) {
            covoiturage_club_fail('Indiquez un prénom valide.', 400);
        }
        if ($last_initial !== '' && !preg_match('/^\p{L}$/u', $last_initial)) {
            covoiturage_club_fail('L’initiale du nom doit être une lettre.', 400);
        }

        if ($last_initial !== '') {
            $last_initial = function_exists('mb_strtoupper') ? mb_strtoupper($last_initial, 'UTF-8') : strtoupper($last_initial);
        }
        $db = covoiturage_club_db();
        if ($last_initial === '') {
            $matches = $db->find_members_by_first_name($first_name);
            if (empty($matches)) {
                $member = $db->create_member($first_name, '');
                if (is_wp_error($member)) {
                    covoiturage_club_fail_wp_error($member);
                }
            } elseif (count($matches) === 1 && $matches[0]['last_initial'] === '') {
                $member = $matches[0];
            } else {
                covoiturage_club_fail('L’initiale du nom est requise car un prénom similaire participe déjà.', 400);
            }
        } else {
            $member = $db->find_member($first_name, $last_initial);
            if (!$member) {
                $member = $db->create_member($first_name, $last_initial);
                if (is_wp_error($member)) {
                    covoiturage_club_fail_wp_error($member);
                }
            }
        }
        unset($_SESSION['covoiturage_choices_confirmed']);
        $_SESSION['covoiturage_member_id'] = (int) $member['id'];
        covoiturage_club_redirect();
    }

    $member = covoiturage_club_require_member();

    if ($action === 'logout') {
        unset($_SESSION['covoiturage_member_id'], $_SESSION['covoiturage_choices_confirmed']);
        covoiturage_club_redirect();
    }

    if ($action === 'set_mode') {
        $mode = isset($_POST['travel_mode']) ? sanitize_key(wp_unslash($_POST['travel_mode'])) : '';
        $availability = isset($_POST['availability']) ? sanitize_key(wp_unslash($_POST['availability'])) : $member['availability'];
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        if (!in_array($mode, array('direct', 'carpool'), true)) {
            covoiturage_club_fail('Choix de déplacement invalide.', 400);
        }
        if (!in_array($availability, array('morning', 'afternoon', 'full_day'), true)) {
            covoiturage_club_fail('Disponibilité invalide.', 400);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            covoiturage_club_fail('Date de randonnée invalide.', 400);
        }
        covoiturage_club_db()->update_travel_mode($member['id'], $mode, $availability);
        unset($_SESSION['covoiturage_choices_confirmed']);
        if ($mode === 'direct') {
            covoiturage_club_db()->remove_waitlist_by_member((int) $member['id']);
        } else {
            $_SESSION['covoiturage_choices_confirmed'][$date] = 'carpool';
        }
        covoiturage_club_redirect();
    }

    if ($action === 'join_waitlist') {
        if ($member['travel_mode'] === 'direct') {
            covoiturage_club_fail('Vous avez choisi de vous rendre directement sur place.', 409);
        }
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        if (!covoiturage_club_has_randonnee_event($date)) {
            covoiturage_club_fail('La liste d’attente est limitée aux événements de catégorie Randonnée.', 400);
        }
        covoiturage_club_require_carpool_choices($date, $member);
        $period = isset($_POST['period']) ? sanitize_key(wp_unslash($_POST['period'])) : $member['availability'];
        if (!in_array($period, array('morning', 'afternoon', 'full_day'), true)) {
            covoiturage_club_fail('Créneau demandé invalide.', 400);
        }
        $party_size = isset($_POST['party_size']) ? (int) $_POST['party_size'] : 1;
        $result = covoiturage_club_db()->add_waitlist($date, (int) $member['id'], $party_size, $period);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'leave_waitlist') {
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        $result = covoiturage_club_db()->remove_waitlist($date, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'create_trip') {
        if ($member['travel_mode'] === 'direct') {
            covoiturage_club_fail('Vous avez choisi de vous rendre directement sur place.', 409);
        }
        $date = isset($_POST['trip_date']) ? sanitize_text_field(wp_unslash($_POST['trip_date'])) : '';
        covoiturage_club_require_carpool_choices($date, $member);
        $period = $member['availability'];
        $seats = isset($_POST['seats']) ? (int) $_POST['seats'] : 0;
        $date_obj = DateTime::createFromFormat('Y-m-d', $date);

        if (!$date_obj || $date_obj->format('Y-m-d') !== $date || $date < current_time('Y-m-d')) {
            covoiturage_club_fail('Choisissez une date valide, aujourd’hui ou plus tard.', 400);
        }
        if (!covoiturage_club_has_randonnee_event($date)) {
            covoiturage_club_fail('La création de trajets est limitée aux événements de catégorie Randonnée.', 400);
        }
        if (!in_array($period, array('morning', 'afternoon', 'full_day'), true) || $seats < 2 || $seats > 4) {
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
        $party_size = isset($_POST['party_size']) ? (int) $_POST['party_size'] : 1;
        $seat_key = isset($_POST['seat_key']) ? sanitize_key(wp_unslash($_POST['seat_key'])) : '';
        if (!in_array($party_size, array(1, 2), true)) {
            covoiturage_club_fail('Choisissez une réservation pour une ou deux personnes.', 400);
        }
        $trip = covoiturage_club_db()->get_trip($trip_id);
        if (!$trip) {
            covoiturage_club_fail('Ce trajet n’existe pas.', 404);
        }
        covoiturage_club_require_carpool_choices($trip['trip_date'], $member);
        $result = covoiturage_club_db()->join_trip($trip_id, (int) $member['id'], $party_size, $seat_key);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'leave_trip') {
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $trip = covoiturage_club_db()->get_trip($trip_id);
        if (!$trip) {
            covoiturage_club_fail('Ce trajet n’existe pas.', 404);
        }
        $result = covoiturage_club_db()->leave_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        unset($_SESSION['covoiturage_choices_confirmed'][$trip['trip_date']]);
        covoiturage_club_redirect();
    }

    if ($action === 'reactivate_trip') {
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $result = covoiturage_club_db()->reactivate_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        covoiturage_club_redirect();
    }

    if ($action === 'delete_trip') {
        $trip_id = isset($_POST['trip_id']) ? absint($_POST['trip_id']) : 0;
        $trip = covoiturage_club_db()->get_trip($trip_id);
        if (!$trip) {
            covoiturage_club_fail('Ce trajet n’existe pas.', 404);
        }
        $result = covoiturage_club_db()->delete_trip($trip_id, (int) $member['id']);
        if (is_wp_error($result)) {
            covoiturage_club_fail_wp_error($result);
        }
        unset($_SESSION['covoiturage_choices_confirmed'][$trip['trip_date']]);
        covoiturage_club_redirect();
    }

    covoiturage_club_fail('Action inconnue.', 400);
}
add_action('init', 'covoiturage_club_handle_post', 20);

function covoiturage_club_vehicle_seat_layout($trip, $passengers)
{
    $labels = array(
        'front' => 'Siège passager avant',
        'rear_left' => 'Siège arrière gauche',
        'rear_right' => 'Siège arrière droit',
        'rear_middle' => 'Siège arrière milieu',
    );
    $layout = covoiturage_club_db()->get_seat_layout($trip, $passengers);
    foreach ($layout as &$seat) {
        $seat['label'] = $labels[$seat['key']];
    }
    unset($seat);
    return $layout;
}

function covoiturage_club_render_vehicle($trip, $driver, $passengers, $member = null)
{
    $db = covoiturage_club_db();
    $period = in_array($trip['period'], array('morning', 'afternoon', 'full_day'), true) ? $trip['period'] : 'full_day';
    $period_label = covoiturage_club_period_label($period);
    $driver_name = $driver ? covoiturage_club_member_name($driver) : 'Conducteur inconnu';
    $layout = covoiturage_club_vehicle_seat_layout($trip, $passengers);
    $positions = array(
        'front' => array(165, 155),
        'rear_left' => array(65, 245),
        'rear_right' => array(175, 245),
        'rear_middle' => array(120, 245),
    );
    $occupied = 0;
    $available = 0;
    foreach ($layout as $seat) {
        if ($seat['status'] === 'occupied') {
            $occupied++;
        } elseif ($seat['status'] === 'available') {
            $available++;
        }
    }
    $can_choose_seat = false;
    if ($member) {
        $is_driver = (int) $trip['driver_id'] === (int) $member['id'];
        $is_passenger = false;
        foreach ($passengers as $passenger) {
            if ((int) $passenger['id'] === (int) $member['id']) {
                $is_passenger = true;
                break;
            }
        }
        $can_choose_seat = $available > 0
            && $member['travel_mode'] === 'carpool'
            && covoiturage_club_carpool_choices_validated($trip['trip_date'], $member)
            && !$is_driver
            && !$is_passenger
            && $trip['status'] !== 'cancelled'
            && $trip['trip_date'] >= current_time('Y-m-d')
            && $db->period_allowed($member['availability'], $trip['period'])
            && !$db->trip_has_conflict((int) $member['id'], $trip['trip_date'], (int) $trip['id'], $trip['period']);
    }
    $aria_label = 'Véhicule ' . $period_label . ' de ' . $driver_name . ' : ' . (int) $trip['seats'] . ' places passager proposées, ' . $occupied . ' occupées, ' . $available . ' libres.';

    ob_start();
    ?>
    <div class="cc-vehicle cc-vehicle-<?php echo esc_attr($period); ?>">
        <svg class="cc-vehicle-svg" viewBox="0 0 240 360" role="img" aria-label="<?php echo esc_attr($aria_label); ?>">
            <rect class="cc-vehicle-body" x="30" y="10" width="180" height="340" rx="60"></rect>
            <path class="cc-vehicle-window" d="M55 65 Q120 30 185 65 L175 110 H65 Z"></path>
            <path class="cc-vehicle-window" d="M65 285 H175 L185 320 Q120 345 55 320 Z"></path>
            <g class="cc-vehicle-seat cc-vehicle-seat-driver" transform="translate(75 155)">
                <title><?php echo esc_html('Conducteur : ' . $driver_name); ?></title>
                <rect class="cc-vehicle-seat-shape" x="-23" y="-28" width="46" height="56" rx="13"></rect>
                <g class="cc-steering-wheel">
                    <circle cx="0" cy="0" r="17"></circle>
                    <path d="M-17 0H17M0-17V17M-12-12L12 12M-12 12L12-12"></path>
                    <circle class="cc-steering-hub" cx="0" cy="0" r="4"></circle>
                </g>
            </g>
            <?php foreach ($layout as $seat) : ?>
                <?php
                $position = $positions[$seat['key']];
                $is_clickable = $can_choose_seat && $seat['status'] === 'available';
                if ($seat['status'] === 'occupied') {
                    $seat_label = $seat['label'] . ' : ' . $seat['passenger_name'];
                } elseif ($seat['status'] === 'blocked') {
                    $seat_label = $seat['label'] . ' : non proposé';
                } else {
                    $seat_label = $seat['label'] . ($is_clickable ? ' : libre, cliquer pour la choisir' : ' : libre');
                }
                ?>
                <g class="cc-vehicle-seat cc-vehicle-seat-<?php echo esc_attr($seat['status']); ?><?php echo $is_clickable ? ' cc-seat-clickable' : ''; ?>" transform="translate(<?php echo (int) $position[0]; ?> <?php echo (int) $position[1]; ?>)" <?php if ($is_clickable) : ?>data-cc-join-trip="<?php echo (int) $trip['id']; ?>" data-cc-seat="<?php echo esc_attr($seat['key']); ?>" role="button" tabindex="0"<?php endif; ?>>
                    <title><?php echo esc_html($seat_label); ?></title>
                    <rect class="cc-vehicle-seat-shape" x="-23" y="-28" width="46" height="56" rx="13"></rect>
                    <?php if ($seat['status'] === 'blocked') : ?>
                        <path class="cc-vehicle-seat-cross" d="M-14 -18 L14 18 M14 -18 L-14 18"></path>
                    <?php else : ?>
                        <circle class="cc-vehicle-seat-indicator" cx="0" cy="0" r="6"></circle>
                    <?php endif; ?>
                </g>
            <?php endforeach; ?>
        </svg>
        <p class="cc-vehicle-caption">
            <strong>Conducteur : <?php echo esc_html($driver_name); ?></strong><br>
            Véhicule — <?php echo esc_html($period_label); ?> · <?php echo (int) $trip['seats']; ?> places passagers<?php echo $trip['status'] === 'cancelled' ? ' · Annulé' : ''; ?>
        </p>
        <?php if ($passengers) : ?>
            <div class="cc-vehicle-passengers">
                <strong>Passagers :</strong>
                <ul>
                    <?php foreach ($passengers as $passenger) : ?>
                        <?php
                        $passenger_name = covoiturage_club_member_name($passenger);
                        $party_size = (int) $passenger['party_size'];
                        if ($party_size > 1) {
                            $passenger_name .= ' (+' . ($party_size - 1) . ')';
                        }
                        ?>
                        <li><?php echo esc_html($passenger_name); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <div class="cc-vehicle-legend">
            <span class="cc-vehicle-legend-item"><span class="cc-legend-swatch cc-legend-driver"></span>Conducteur</span>
            <span class="cc-vehicle-legend-item"><span class="cc-legend-swatch cc-legend-occupied"></span>Occupé</span>
            <span class="cc-vehicle-legend-item"><span class="cc-legend-swatch cc-legend-available"></span>Libre</span>
            <span class="cc-vehicle-legend-item"><span class="cc-legend-swatch cc-legend-blocked"></span>Non proposé</span>
        </div>
        <?php if ($can_choose_seat) : ?>
            <form method="post" id="cc-seat-join-<?php echo (int) $trip['id']; ?>" class="cc-seat-join-form" hidden>
                <?php covoiturage_club_form_hidden('join_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <input type="hidden" name="party_size" value="1">
                <input type="hidden" name="seat_key" value="">
            </form>
            <p class="cc-seat-instruction">Cliquez sur une place libre pour la choisir.</p>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function covoiturage_club_event_destination($post_id)
{
    $venue_id = get_post_meta($post_id, '_EventVenueID', true);
    if ($venue_id) {
        $venue_title = get_the_title($venue_id);
        if ($venue_title) {
            return $venue_title;
        }
    }

    foreach (array('Venue', 'venue', 'lieu', 'destination') as $key) {
        $value = get_post_meta($post_id, $key, true);
        if ($value) {
            return $value;
        }
    }

    return get_the_title($post_id);
}

function covoiturage_club_member_name($member)
{
    return $member['first_name'] . ($member['last_initial'] !== '' ? ' ' . $member['last_initial'] . '.' : '');
}

function covoiturage_club_is_randonnee_event($post_id)
{
    if (get_post_type($post_id) !== 'tribe_events') {
        return false;
    }
    $terms = wp_get_post_terms($post_id, 'tribe_events_cat', array('fields' => 'names'));
    if (is_wp_error($terms)) {
        return false;
    }
    foreach ($terms as $term) {
        if (in_array(sanitize_title($term), array('randonnee', 'randonnees'), true)) {
            return true;
        }
    }
    return false;
}

function covoiturage_club_has_randonnee_event($date)
{
    $events = get_posts(
        array(
            'post_type' => 'tribe_events',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'meta_query' => array(
                array(
                    'key' => '_EventStartDate',
                    'value' => $date,
                    'compare' => 'LIKE',
                ),
            ),
        )
    );
    foreach ($events as $event) {
        if (covoiturage_club_is_randonnee_event($event->ID)) {
            return true;
        }
    }
    return false;
}

function covoiturage_club_agenda_destination($date)
{
    $events = get_posts(
        array(
            'post_type' => 'tribe_events',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'meta_query' => array(
                array(
                    'key' => '_EventStartDate',
                    'value' => $date,
                    'compare' => 'LIKE',
                ),
            ),
        )
    );
    foreach ($events as $event) {
        if (covoiturage_club_is_randonnee_event($event->ID)) {
            return covoiturage_club_event_destination($event->ID);
        }
    }

    $date_keys = array('date_randonnee', 'randonnee_date');
    $destination_keys = array('destination', 'randonnee_destination', 'lieu');

    foreach ($date_keys as $date_key) {
        $posts = get_posts(
            array(
                'post_type' => 'any',
                'post_status' => 'publish',
                'posts_per_page' => 1,
                'meta_query' => array(
                    array(
                        'key' => $date_key,
                        'value' => $date,
                        'compare' => '=',
                    ),
                ),
            )
        );
        if (empty($posts)) {
            continue;
        }
        foreach ($destination_keys as $destination_key) {
            $destination = get_post_meta($posts[0]->ID, $destination_key, true);
            if ($destination) {
                return $destination;
            }
        }
        return $posts[0]->post_title;
    }

    return '';
}

function covoiturage_club_agenda_dates()
{
    $posts = get_posts(
        array(
            'post_type' => 'any',
            'post_status' => 'publish',
            'posts_per_page' => -1,
        )
    );
    $dates = array();
    $events = get_posts(
        array(
            'post_type' => 'tribe_events',
            'post_status' => 'publish',
            'posts_per_page' => -1,
        )
    );
    foreach ($events as $event) {
        if (!covoiturage_club_is_randonnee_event($event->ID)) {
            continue;
        }
        $start = get_post_meta($event->ID, '_EventStartDate', true);
        if ($start) {
            $date = substr($start, 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $dates[$date] = $date;
            }
        }
    }
    foreach ($posts as $post) {
        foreach (array('date_randonnee', 'randonnee_date') as $key) {
            $date = get_post_meta($post->ID, $key, true);
            if ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $dates[$date] = $date;
            }
        }
    }
    $dates = array_values($dates);
    sort($dates);
    return $dates;
}

function covoiturage_club_render_trip_choices($member, $date, $trip_id = 0)
{
    $db = covoiturage_club_db();
    $can_join = false;

    if ($trip_id) {
        $trip = $db->get_trip($trip_id);
        if ($trip) {
            $passengers = $db->get_passengers($trip_id);
            $occupied = 0;
            $is_passenger = false;
            foreach ($passengers as $passenger) {
                $occupied += (int) $passenger['party_size'];
                if ((int) $passenger['id'] === (int) $member['id']) {
                    $is_passenger = true;
                }
            }
            $available = max(0, (int) $trip['seats'] - $occupied);
            $can_join = (int) $trip['driver_id'] !== (int) $member['id']
                && !$is_passenger
                && $available > 0
                && $member['travel_mode'] !== 'direct'
                && $db->period_allowed($member['availability'], $trip['period'])
                && $trip['status'] !== 'cancelled'
                && $trip['trip_date'] >= current_time('Y-m-d')
                && !$db->trip_has_conflict((int) $member['id'], $trip['trip_date'], $trip_id, $trip['period']);
        }
    }

    ob_start();
    ?>
    <details class="cc-trip-choices" <?php echo covoiturage_club_choices_is_open($date, $trip_id) ? 'open' : ''; ?>>
        <summary>Mes choix</summary>
        <form method="post" class="cc-choice-form">
            <?php covoiturage_club_form_hidden('set_mode'); ?>
            <input type="hidden" name="trip_date" value="<?php echo esc_attr($date); ?>">
            <input type="hidden" name="trip_id" value="<?php echo (int) $trip_id; ?>">
            <label for="cc-travel-mode-<?php echo (int) $member['id'] . '-' . esc_attr($date); ?>">Je vais...</label>
            <select id="cc-travel-mode-<?php echo (int) $member['id'] . '-' . esc_attr($date); ?>" name="travel_mode">
                <option value="direct" <?php selected($member['travel_mode'], 'direct'); ?>>Direct sur place</option>
                <option value="carpool" <?php selected($member['travel_mode'], 'carpool'); ?>>Covoiturage</option>
            </select>
            <label for="cc-availability-<?php echo (int) $member['id'] . '-' . esc_attr($date); ?>">Disponibilité</label>
            <select id="cc-availability-<?php echo (int) $member['id'] . '-' . esc_attr($date); ?>" name="availability">
                <option value="morning" <?php selected($member['availability'], 'morning'); ?>>Matin seulement</option>
                <option value="afternoon" <?php selected($member['availability'], 'afternoon'); ?>>Après-midi seulement</option>
                <option value="full_day" <?php selected($member['availability'], 'full_day'); ?>>Journée complète</option>
            </select>
            <button class="cc-button cc-button-quiet" type="submit">Enregistrer mes choix</button>
        </form>
        <?php if (covoiturage_club_carpool_choices_validated($date, $member)) : ?>
            <form method="post" class="cc-choice-form">
                <?php covoiturage_club_form_hidden('create_trip'); ?>
                <input type="hidden" name="trip_date" value="<?php echo esc_attr($date); ?>">
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip_id; ?>">
                <label for="cc-offer-seats-<?php echo esc_attr($date); ?>">Places passagers</label>
                <select id="cc-offer-seats-<?php echo esc_attr($date); ?>" name="seats">
                    <option value="2">2 places</option>
                    <option value="3">3 places</option>
                    <option value="4">4 places</option>
                </select>
                <button class="cc-button cc-button-primary" type="submit">Proposer mon véhicule</button>
            </form>
            <?php if ($can_join) : ?>
                <form method="post" class="cc-choice-form">
                    <?php covoiturage_club_form_hidden('join_trip'); ?>
                    <input type="hidden" name="trip_id" value="<?php echo (int) $trip_id; ?>">
                    <label for="cc-party-size-<?php echo (int) $trip_id; ?>">Nombre de places</label>
                    <select id="cc-party-size-<?php echo (int) $trip_id; ?>" name="party_size">
                        <option value="1">Je suis seul(e)</option>
                        <option value="2">Nous sommes 2</option>
                    </select>
                    <button class="cc-button cc-button-primary" type="submit">Je rejoins un voyage</button>
                </form>
            <?php else : ?>
                <?php echo covoiturage_club_render_waitlist_form($date, $member, $trip_id); ?>
            <?php endif; ?>
        <?php elseif ($member['travel_mode'] === 'direct') : ?>
            <p>Vous avez choisi de vous rendre directement sur place. Vous ne pouvez ni proposer un véhicule ni rejoindre un voyage.</p>
        <?php else : ?>
            <p>Choisissez Covoiturage puis cliquez sur Enregistrer mes choix pour afficher les options de trajet.</p>
        <?php endif; ?>
    </details>
    <?php
    return ob_get_clean();
}

function covoiturage_club_render_participants_header($date)
{
    $db = covoiturage_club_db();
    $people = array();
    $add_person = function ($person, $label, $party_size = 1) use (&$people) {
        $member_id = isset($person['member_id']) ? (int) $person['member_id'] : (int) $person['id'];
        if (!isset($people[$member_id])) {
            $people[$member_id] = array(
                'member' => $person,
                'labels' => array(),
                'party_size' => 1,
            );
        }
        if (!in_array($label, $people[$member_id]['labels'], true)) {
            $people[$member_id]['labels'][] = $label;
        }
        $people[$member_id]['party_size'] = max($people[$member_id]['party_size'], (int) $party_size);
    };

    foreach ($db->list_members() as $member) {
        if ($member['travel_mode'] === 'direct') {
            $add_person($member, 'Direct sur place');
        }
    }
    foreach ($db->get_waitlist($date) as $waiting_member) {
        $period = isset($waiting_member['period']) ? $waiting_member['period'] : 'full_day';
        $add_person($waiting_member, 'En attente (' . covoiturage_club_period_label($period) . ')', $waiting_member['party_size']);
    }
    foreach ($db->list_trips() as $trip) {
        if ($trip['trip_date'] !== $date || $trip['status'] !== 'active') {
            continue;
        }
        $period_label = covoiturage_club_period_label($trip['period']);
        $driver = $db->get_driver($trip);
        if ($driver) {
            $add_person($driver, 'Conducteur (' . $period_label . ')');
        }
    }

    if (empty($people)) {
        return '';
    }
    $people = array_values($people);
    usort($people, function ($a, $b) {
        return strcasecmp($a['member']['first_name'], $b['member']['first_name']);
    });

    ob_start();
    ?>
    <span class="cc-waitlist-header">
        <span class="cc-waitlist-header-label">Participants :</span>
        <?php foreach ($people as $person) : ?>
            <?php
            $party_size = max(1, (int) $person['party_size']);
            $person_name = covoiturage_club_member_name($person['member']);
            if ($party_size > 1) {
                $person_name .= ' (+' . ($party_size - 1) . ')';
            }
            $person_labels = implode(' · ', $person['labels']);
            ?>
            <span class="cc-waitlist-header-item"><?php echo esc_html($person_name . ' — ' . $person_labels); ?></span>
        <?php endforeach; ?>
    </span>
    <?php
    return ob_get_clean();
}

function covoiturage_club_render_empty_trip_card($date, $destination, $member)
{
    ob_start();
    ?>
    <article class="cc-trip-card cc-empty-trip-card" id="cc-date-<?php echo esc_attr($date); ?>" data-date="<?php echo esc_attr($date); ?>">
        <div class="cc-trip-header">
            <h3><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($date))); ?></h3>
            <?php echo covoiturage_club_render_participants_header($date); ?>
            <span class="cc-trip-destination"><?php echo esc_html($destination ? $destination : 'Destination non renseignée'); ?></span>
        </div>
        <p class="cc-empty-state">Aucun trajet pour le moment.</p>
        <?php echo covoiturage_club_render_trip_choices($member, $date); ?>
    </article>
    <?php
    return ob_get_clean();
}

function covoiturage_club_date_has_available_trip($trips)
{
    $db = covoiturage_club_db();
    foreach ($trips as $trip) {
        if ($trip['status'] === 'cancelled') {
            continue;
        }
        $occupied = 0;
        foreach ($db->get_passengers((int) $trip['id']) as $passenger) {
            $occupied += (int) $passenger['party_size'];
        }
        if ($occupied < (int) $trip['seats']) {
            return true;
        }
    }
    return false;
}

function covoiturage_club_render_waitlist_form($date, $member, $trip_id = 0)
{
    $db = covoiturage_club_db();
    $waiting_members = $db->get_waitlist($date);
    $waiting = 0;
    foreach ($waiting_members as $waiting_member) {
        $waiting += (int) $waiting_member['party_size'];
    }
    $existing = $db->get_waitlist_member($date, (int) $member['id']);
    $requested_period = $existing && isset($existing['period']) ? $existing['period'] : $member['availability'];
    if (!in_array($requested_period, array('morning', 'afternoon', 'full_day'), true)) {
        $requested_period = 'full_day';
    }

    ob_start();
    ?>
    <div class="cc-waitlist">
        <p><strong><?php echo (int) $waiting; ?></strong> passager<?php echo $waiting > 1 ? 's' : ''; ?> en attente de voiture</p>
        <?php if ($waiting_members) : ?>
            <ul class="cc-waitlist-list">
                <?php foreach ($waiting_members as $waiting_member) : ?>
                    <?php
                    $party_size = (int) $waiting_member['party_size'];
                    $waiting_name = covoiturage_club_member_name($waiting_member);
                    if ($party_size > 1) {
                        $waiting_name .= ' (+' . ($party_size - 1) . ')';
                    }
                    $waiting_period = isset($waiting_member['period']) ? $waiting_member['period'] : 'full_day';
                    ?>
                    <li><?php echo esc_html($waiting_name); ?> — <strong><?php echo esc_html(covoiturage_club_period_label($waiting_period)); ?></strong></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($member['travel_mode'] === 'direct') : ?>
            <p>Vous avez choisi de vous rendre directement sur place.</p>
        <?php elseif ($existing) : ?>
            <p>Vous êtes en attente pour le créneau <strong><?php echo esc_html(covoiturage_club_period_label($requested_period)); ?></strong>.</p>
            <form method="post">
                <?php covoiturage_club_form_hidden('leave_waitlist'); ?>
                <input type="hidden" name="trip_date" value="<?php echo esc_attr($date); ?>">
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip_id; ?>">
                <button class="cc-button cc-button-quiet" type="submit">Je me désiste de la liste d’attente</button>
            </form>
        <?php elseif (!covoiturage_club_carpool_choices_validated($date, $member)) : ?>
            <p>Validez le choix Covoiturage dans Enregistrer mes choix pour rejoindre la liste d’attente.</p>
        <?php else : ?>
            <p>Créneau demandé : <strong><?php echo esc_html(covoiturage_club_period_label($requested_period)); ?></strong>.</p>
            <form method="post" class="cc-choice-form">
                <?php covoiturage_club_form_hidden('join_waitlist'); ?>
                <input type="hidden" name="trip_date" value="<?php echo esc_attr($date); ?>">
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip_id; ?>">
                <input type="hidden" name="period" value="<?php echo esc_attr($requested_period); ?>">
                <label for="cc-waitlist-party-<?php echo esc_attr($date); ?>">Nombre de places</label>
                <select id="cc-waitlist-party-<?php echo esc_attr($date); ?>" name="party_size">
                    <option value="1">Je suis seul(e)</option>
                    <option value="2">Nous sommes 2</option>
                </select>
                <button class="cc-button cc-button-primary" type="submit">Je rejoins la liste d’attente</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function covoiturage_club_render_trip_details($trip, $member)
{
    $db = covoiturage_club_db();
    $passengers = $db->get_passengers((int) $trip['id']);
    $occupied = 0;
    foreach ($passengers as $passenger) {
        $occupied += (int) $passenger['party_size'];
    }
    $available = max(0, (int) $trip['seats'] - $occupied);
    $is_driver = (int) $trip['driver_id'] === (int) $member['id'];
    $is_passenger = false;
    $current_passenger = null;
    foreach ($passengers as $passenger) {
        if ((int) $passenger['id'] === (int) $member['id']) {
            $is_passenger = true;
            $current_passenger = $passenger;
            break;
        }
    }
    $is_cancelled = $trip['status'] === 'cancelled';
    $direct_seat_choice = $is_passenger && $current_passenger && !empty($current_passenger['seat_key']);
    $can_join = !$is_cancelled && !$is_driver && !$is_passenger && $available > 0
        && $member['travel_mode'] !== 'direct'
        && $db->period_allowed($member['availability'], $trip['period'])
        && $trip['trip_date'] >= current_time('Y-m-d')
        && !$db->trip_has_conflict((int) $member['id'], $trip['trip_date'], (int) $trip['id'], $trip['period']);

    ob_start();
    ?>
    <?php if (!$is_cancelled) : ?>
        <p class="cc-seat-count">
            <?php echo $available === 0 ? 'Toutes les places sont occupées' : $available . ' place' . ($available > 1 ? 's' : '') . ' disponible' . ($available > 1 ? 's' : ''); ?>
        </p>
    <?php endif; ?>
    <?php if ($is_cancelled) : ?>
        <p class="cc-cancelled-indicator">Trajet annulé — <?php echo (int) $occupied; ?> passager<?php echo $occupied > 1 ? 's' : ''; ?> en attente de places</p>
        <?php if ($is_driver) : ?>
            <form method="post">
                <?php covoiturage_club_form_hidden('reactivate_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <button class="cc-button cc-button-primary" type="submit">Reproposer le trajet</button>
            </form>
        <?php elseif ($is_passenger) : ?>
            <form method="post">
                <?php covoiturage_club_form_hidden('leave_trip'); ?>
                <input type="hidden" name="trip_id" value="<?php echo (int) $trip['id']; ?>">
                <button class="cc-button cc-button-quiet" type="submit">Je me désiste</button>
            </form>
        <?php else : ?>
            <button class="cc-button cc-button-quiet" type="button" disabled>Trajet annulé</button>
        <?php endif; ?>
    <?php elseif ($is_driver) : ?>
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
    <?php elseif ($member['travel_mode'] === 'direct') : ?>
        <p class="cc-direct-message">Vous avez choisi de vous rendre directement sur place. Vous ne pouvez pas rejoindre un voyage.</p>
    <?php elseif (!$can_join) : ?>
        <button class="cc-button cc-button-quiet" type="button" disabled>
            <?php echo $available === 0 ? 'Trajet complet' : ($trip['trip_date'] < current_time('Y-m-d') ? 'Trajet passé' : 'Déjà engagé ce jour'); ?>
        </button>
    <?php endif; ?>
    <?php if (!$direct_seat_choice) : ?>
        <?php echo covoiturage_club_render_trip_choices($member, $trip['trip_date'], (int) $trip['id']); ?>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}

function covoiturage_club_render_date_card($date, $trips, $member)
{
    $db = covoiturage_club_db();
    $destination = covoiturage_club_agenda_destination($date);
    $day_stats = $db->get_date_stats($date);

    ob_start();
    ?>
    <article class="cc-trip-card cc-date-trip-card" id="cc-date-<?php echo esc_attr($date); ?>" data-date="<?php echo esc_attr($date); ?>">
        <div class="cc-trip-header">
            <h3><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($date))); ?></h3>
            <?php echo covoiturage_club_render_participants_header($date); ?>
            <?php if ($destination) : ?>
                <span class="cc-trip-destination"><?php echo esc_html($destination); ?></span>
            <?php else : ?>
                <span class="cc-trip-destination cc-destination-empty">Destination à renseigner</span>
            <?php endif; ?>
        </div>
        <div class="cc-day-recap">
            <span>Participants totaux : <strong><?php echo (int) $day_stats['total_participants']; ?></strong></span>
            <span>En covoiturage : <strong><?php echo (int) $day_stats['carpool']; ?></strong></span>
            <span>Véhicules : <strong><?php echo (int) $day_stats['vehicles']; ?></strong></span>
        </div>
        <div class="cc-vehicles">
            <?php foreach ($trips as $trip) : ?>
                <?php
                $driver = $db->get_driver($trip);
                $passengers = $db->get_passengers((int) $trip['id']);
                ?>
                <div class="cc-vehicle-unit" id="cc-trip-<?php echo (int) $trip['id']; ?>">
                    <?php echo covoiturage_club_render_vehicle($trip, $driver, $passengers, $member); ?>
                    <?php echo covoiturage_club_render_trip_details($trip, $member); ?>
                </div>
            <?php endforeach; ?>
        </div>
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

function covoiturage_club_recap_rows()
{
    $db = covoiturage_club_db();
    $groups = array();

    foreach (covoiturage_club_agenda_dates() as $date) {
        $destination = covoiturage_club_agenda_destination($date);
        $key = $date . '|' . $destination;
        $groups[$key] = array(
            'date' => $date,
            'destination' => $destination,
            'active' => 0,
            'cancelled' => 0,
            'drivers' => array(),
            'passengers' => 0,
            'available' => 0,
        );
    }

    foreach ($db->list_trips() as $trip) {
        $date = $trip['trip_date'];
        $destination = covoiturage_club_agenda_destination($date);
        $key = $date . '|' . $destination;
        if (!isset($groups[$key])) {
            $groups[$key] = array(
                'date' => $date,
                'destination' => $destination,
                'active' => 0,
                'cancelled' => 0,
                'drivers' => array(),
                'passengers' => 0,
                'available' => 0,
            );
        }

        if ($trip['status'] === 'cancelled') {
            $groups[$key]['cancelled']++;
        } else {
            $groups[$key]['active']++;
        }
        $groups[$key]['drivers'][(int) $trip['driver_id']] = true;

        $occupied = 0;
        foreach ($db->get_passengers((int) $trip['id']) as $passenger) {
            $occupied += (int) $passenger['party_size'];
        }
        $groups[$key]['passengers'] += $occupied;
        if ($trip['status'] !== 'cancelled') {
            $groups[$key]['available'] += max(0, (int) $trip['seats'] - $occupied);
        }
    }

    $rows = array_values($groups);
    foreach ($rows as &$row) {
        $row['drivers'] = count($row['drivers']);
        $date_stats = $db->get_date_stats($row['date']);
        $row['total_participants'] = $date_stats['total_participants'];
    }
    unset($row);

    usort($rows, function ($a, $b) {
        $date_compare = strcmp($a['date'], $b['date']);
        return $date_compare !== 0 ? $date_compare : strcmp($a['destination'], $b['destination']);
    });

    return $rows;
}

function covoiturage_club_render_recap($rows)
{
    ob_start();
    ?>
    <section class="cc-card cc-recap-card">
        <p class="cc-eyebrow">Récapitulatif</p>
        <h2>Détail par randonnée</h2>
        <p><a class="cc-button cc-button-quiet" href="<?php echo esc_url(add_query_arg('covoiturage_export', 'csv')); ?>">Exporter en CSV</a></p>
        <?php if (empty($rows)) : ?>
            <p>Aucune donnée pour le moment.</p>
        <?php else : ?>
            <div class="cc-recap-table-wrap">
                <table class="cc-recap-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Lieu</th>
                            <th>Participants totaux</th>
                            <th>Trajets actifs</th>
                            <th>Annulés</th>
                            <th>Conducteurs</th>
                            <th>Passagers</th>
                            <th>Places libres</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($row['date']))); ?></td>
                                <td><?php echo esc_html($row['destination'] ? $row['destination'] : 'Non renseigné'); ?></td>
                                <td><?php echo (int) $row['total_participants']; ?></td>
                                <td><?php echo (int) $row['active']; ?></td>
                                <td><?php echo (int) $row['cancelled']; ?></td>
                                <td><?php echo (int) $row['drivers']; ?></td>
                                <td><?php echo (int) $row['passengers']; ?></td>
                                <td><?php echo (int) $row['available']; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php
    return ob_get_clean();
}

function covoiturage_club_handle_export()
{
    if (!isset($_GET['covoiturage_export']) || $_GET['covoiturage_export'] !== 'csv') {
        return;
    }
    if (!covoiturage_club_current_member() && !current_user_can('manage_options')) {
        covoiturage_club_fail('Connectez-vous pour exporter les données.', 403);
    }

    $rows = covoiturage_club_recap_rows();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="covoiturage-recap.csv"');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, array('Date', 'Lieu', 'Participants totaux', 'Trajets actifs', 'Trajets annulés', 'Conducteurs', 'Passagers', 'Places disponibles'));
    foreach ($rows as $row) {
        fputcsv($output, array($row['date'], $row['destination'], $row['total_participants'], $row['active'], $row['cancelled'], $row['drivers'], $row['passengers'], $row['available']));
    }
    fclose($output);
    exit;
}
add_action('init', 'covoiturage_club_handle_export', 15);

function covoiturage_club_shortcode()
{
    $member = covoiturage_club_current_member();
    $db = covoiturage_club_db();

    if (!$member) {
        if (!get_option('covoiturage_club_access_code')) {
            return '<p>Le code d’accès doit être configuré dans les réglages WordPress.</p>';
        }
        $existing_names = array();
        foreach ($db->list_members() as $existing_member) {
            $existing_names[] = function_exists('mb_strtolower') ? mb_strtolower($existing_member['first_name'], 'UTF-8') : strtolower($existing_member['first_name']);
        }
        $existing_names = array_values(array_unique($existing_names));
        ob_start();
        ?>
        <section class="cc-card cc-login-card">
            <p class="cc-eyebrow">Application privée</p>
            <h2>Accès adhérents</h2>
            <p>Réservé aux adhérents du club. Indiquez le code d’accès et votre prénom. L’initiale du nom sera demandée si un prénom similaire existe.</p>
            <form method="post" class="cc-form">
                <?php covoiturage_club_form_hidden('login'); ?>
                <div class="cc-field">
                    <label for="cc-access-code">Code d’accès du club</label>
                    <input id="cc-access-code" name="access_code" type="password" required>
                </div>
                <div class="cc-field-row">
                    <div class="cc-field">
                        <label for="cc-first-name">Prénom</label>
                        <input id="cc-first-name" name="first_name" type="text" maxlength="30" required data-existing-names="<?php echo esc_attr(wp_json_encode($existing_names)); ?>">
                    </div>
                    <div class="cc-field cc-initial-field" id="cc-last-initial-field" hidden>
                        <label for="cc-last-initial">Initiale du nom</label>
                        <input id="cc-last-initial" name="last_initial" type="text" maxlength="1">
                    </div>
                </div>
                <button class="cc-button cc-button-primary" type="submit">Entrer</button>
            </form>
        </section>
        <?php
        return ob_get_clean();
    }

    $trips = $db->list_trips();
    $agenda_dates = covoiturage_club_agenda_dates();
    $agenda_date = isset($_GET['agenda_date']) ? sanitize_text_field(wp_unslash($_GET['agenda_date'])) : '';
    $recap_rows = covoiturage_club_recap_rows();

    ob_start();
    ?>
    <div class="cc-member-bar">
        <span><?php echo esc_html(covoiturage_club_member_name($member)); ?></span>
        <form method="post">
            <?php covoiturage_club_form_hidden('logout'); ?>
            <button class="cc-button cc-button-quiet" type="submit">Se déconnecter</button>
        </form>
    </div>
    <section class="cc-card" id="cc-trips">
        <div class="cc-trips-header">
            <div>
                <p class="cc-eyebrow">Trajets du club</p>
                <h2>Places à pourvoir</h2>
            </div>
        </div>
        <div class="cc-trips-list">
            <?php
            $card_dates = $agenda_date ? array($agenda_date) : $agenda_dates;
            foreach ($trips as $trip) {
                if (!in_array($trip['trip_date'], $card_dates, true)) {
                    $card_dates[] = $trip['trip_date'];
                }
            }
            $card_dates = array_values(array_unique($card_dates));
            sort($card_dates);
            $trips_by_date = array();
            foreach ($trips as $trip) {
                $trips_by_date[$trip['trip_date']][] = $trip;
            }
            if (empty($card_dates)) :
            ?>
                <p class="cc-empty-state">Aucun trajet pour le moment.</p>
            <?php else : ?>
                <?php foreach ($card_dates as $date) : ?>
                    <?php if (empty($trips_by_date[$date])) : ?>
                        <?php echo covoiturage_club_render_empty_trip_card($date, covoiturage_club_agenda_destination($date), $member); ?>
                    <?php else : ?>
                        <?php echo covoiturage_club_render_date_card($date, $trips_by_date[$date], $member); ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php echo covoiturage_club_render_recap($recap_rows); ?>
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

function covoiturage_club_render_agenda_stats($date, $stats)
{
    ob_start();
    ?>
    <section class="cc-card cc-stats-card cc-agenda-stats">
        <p class="cc-eyebrow">Bilan de la randonnée</p>
        <h2><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($date))); ?></h2>
        <div class="cc-stats-grid">
            <div class="cc-stat">
                <span class="cc-stat-value"><?php echo (int) $stats['total_participants']; ?></span>
                <span class="cc-stat-label">Participants totaux</span>
            </div>
            <div class="cc-stat">
                <span class="cc-stat-value"><?php echo (int) $stats['carpool']; ?></span>
                <span class="cc-stat-label">En covoiturage</span>
            </div>
        </div>
    </section>
    <?php
    return ob_get_clean();
}

function covoiturage_club_agenda_content($content)
{
    if (!is_singular() || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    $post_id = get_the_ID();
    if (get_post_type($post_id) === 'tribe_events') {
        if (!covoiturage_club_is_randonnee_event($post_id)) {
            return $content;
        }
        $start = get_post_meta($post_id, '_EventStartDate', true);
        $date = $start ? substr($start, 0, 10) : '';
    } else {
        $date = get_post_meta($post_id, 'date_randonnee', true);
        if (!$date) {
            $date = get_post_meta($post_id, 'randonnee_date', true);
        }
    }
    if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $content;
    }

    $stats = covoiturage_club_db()->get_date_stats($date);
    $link = add_query_arg('agenda_date', $date, covoiturage_club_content_url()) . '#cc-trips';
    $card = '<div class="cc-agenda-event-card">' . $content . covoiturage_club_render_agenda_stats($date, $stats);
    $card .= '<p class="cc-agenda-link"><a class="cc-button cc-button-primary" href="' . esc_url($link) . '">Voir les trajets du jour</a></p></div>';
    return $card;
}
add_filter('the_content', 'covoiturage_club_agenda_content');

function covoiturage_club_assets()
{
    wp_enqueue_style(
        'covoiturage-club',
        COVOITURAGE_CLUB_PLUGIN_URL . 'assets/plugin.css',
        array(),
        COVOITURAGE_CLUB_VERSION
    );
    wp_enqueue_script(
        'covoiturage-club',
        COVOITURAGE_CLUB_PLUGIN_URL . 'assets/plugin.js',
        array(),
        COVOITURAGE_CLUB_VERSION,
        true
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
    add_submenu_page(
        'covoiturage-club',
        'Réglages',
        'Réglages',
        'manage_options',
        'covoiturage-club',
        'covoiturage_club_settings_page'
    );
    add_submenu_page(
        'covoiturage-club',
        'Participants',
        'Participants',
        'manage_options',
        'covoiturage-club-participants',
        'covoiturage_club_participants_page'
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

function covoiturage_club_handle_admin_post()
{
    if (empty($_POST['covoiturage_update_member'])) {
        return;
    }
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('Accès refusé.'));
    }
    check_admin_referer('covoiturage_club_update_member');

    $member_id = isset($_POST['member_id']) ? absint($_POST['member_id']) : 0;
    $first_name = isset($_POST['first_name']) ? trim(sanitize_text_field(wp_unslash($_POST['first_name']))) : '';
    $last_initial = isset($_POST['last_initial']) ? trim(sanitize_text_field(wp_unslash($_POST['last_initial']))) : '';
    $travel_mode = isset($_POST['travel_mode']) ? sanitize_key(wp_unslash($_POST['travel_mode'])) : '';
    $availability = isset($_POST['availability']) ? sanitize_key(wp_unslash($_POST['availability'])) : 'full_day';

    if (!preg_match('/^[\p{L}][\p{L}\p{M}\' -]{0,29}$/u', $first_name) || !preg_match('/^\p{L}$/u', $last_initial)) {
        wp_die(esc_html('Indiquez un prénom valide et l’initiale du nom.'));
    }
    if (!in_array($travel_mode, array('direct', 'carpool'), true)) {
        wp_die(esc_html('Choix de déplacement invalide.'));
    }
    if (!in_array($availability, array('morning', 'afternoon', 'full_day'), true)) {
        wp_die(esc_html('Disponibilité invalide.'));
    }

    $last_initial = function_exists('mb_strtoupper') ? mb_strtoupper($last_initial, 'UTF-8') : strtoupper($last_initial);
    $result = covoiturage_club_db()->update_member($member_id, $first_name, $last_initial, $travel_mode, $availability);
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }

    wp_safe_redirect(admin_url('admin.php?page=covoiturage-club-participants&updated=1'));
    exit;
}
add_action('admin_init', 'covoiturage_club_handle_admin_post');

function covoiturage_club_handle_admin_delete()
{
    if (empty($_POST['covoiturage_delete_members'])) {
        return;
    }
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('Accès refusé.'));
    }
    check_admin_referer('covoiturage_club_delete_members');

    $member_ids = isset($_POST['member_ids']) ? array_map('absint', (array) $_POST['member_ids']) : array();
    $member_ids = array_filter($member_ids);
    if (empty($member_ids)) {
        wp_die(esc_html('Sélectionnez au moins un participant.'));
    }

    foreach ($member_ids as $member_id) {
        covoiturage_club_db()->delete_member($member_id);
    }

    wp_safe_redirect(admin_url('admin.php?page=covoiturage-club-participants&deleted=' . count($member_ids)));
    exit;
}
add_action('admin_init', 'covoiturage_club_handle_admin_delete');

function covoiturage_club_participants_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $db = covoiturage_club_db();
    $editing = null;
    if (isset($_GET['action']) && $_GET['action'] === 'edit') {
        $editing = $db->get_member(isset($_GET['id']) ? absint($_GET['id']) : 0);
        if (!$editing) {
            echo '<div class="wrap"><p>Participant introuvable.</p></div>';
            return;
        }
    }
    ?>
    <div class="wrap">
        <h1>Participants</h1>
        <?php if (isset($_GET['updated'])) : ?>
            <div class="notice notice-success"><p>Participant mis à jour.</p></div>
        <?php endif; ?>
        <?php if (isset($_GET['deleted'])) : ?>
            <div class="notice notice-success"><p><?php echo (int) $_GET['deleted']; ?> participant(s) supprimé(s).</p></div>
        <?php endif; ?>
        <?php if ($editing) : ?>
            <h2>Modifier <?php echo esc_html(covoiturage_club_member_name($editing)); ?></h2>
            <form method="post">
                <?php wp_nonce_field('covoiturage_club_update_member'); ?>
                <input type="hidden" name="covoiturage_update_member" value="1">
                <input type="hidden" name="member_id" value="<?php echo (int) $editing['id']; ?>">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="cc-member-first-name">Prénom</label></th>
                        <td><input id="cc-member-first-name" name="first_name" type="text" maxlength="30" required value="<?php echo esc_attr($editing['first_name']); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="cc-member-last-initial">Initiale du nom</label></th>
                        <td><input id="cc-member-last-initial" name="last_initial" type="text" maxlength="1" required value="<?php echo esc_attr($editing['last_initial']); ?>" class="small-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="cc-member-travel-mode">Choix de déplacement</label></th>
                        <td>
                            <select id="cc-member-travel-mode" name="travel_mode">
                                <option value="direct" <?php selected($editing['travel_mode'], 'direct'); ?>>Direct sur place</option>
                                <option value="carpool" <?php selected($editing['travel_mode'], 'carpool'); ?>>Covoiturage</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="cc-member-availability">Disponibilité</label></th>
                        <td>
                            <select id="cc-member-availability" name="availability">
                                <option value="morning" <?php selected($editing['availability'], 'morning'); ?>>Matin seulement</option>
                                <option value="afternoon" <?php selected($editing['availability'], 'afternoon'); ?>>Après-midi seulement</option>
                                <option value="full_day" <?php selected($editing['availability'], 'full_day'); ?>>Journée complète</option>
                            </select>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Enregistrer les modifications'); ?>
            </form>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=covoiturage-club-participants')); ?>">Retour à la liste</a></p>
        <?php else : ?>
            <form method="post">
                <?php wp_nonce_field('covoiturage_club_delete_members'); ?>
                <input type="hidden" name="covoiturage_delete_members" value="1">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th></th>
                            <th>Prénom</th>
                            <th>Initiale</th>
                            <th>Choix</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($db->list_members() as $member) : ?>
                            <tr>
                                <td><input type="checkbox" name="member_ids[]" value="<?php echo (int) $member['id']; ?>" aria-label="Sélectionner <?php echo esc_attr($member['first_name']); ?>"></td>
                                <td><?php echo esc_html($member['first_name']); ?></td>
                                <td><?php echo esc_html($member['last_initial']); ?></td>
                                <td><?php echo $member['travel_mode'] === 'direct' ? 'Direct sur place' : 'Covoiturage'; ?></td>
                                <td><a href="<?php echo esc_url(admin_url('admin.php?page=covoiturage-club-participants&action=edit&id=' . (int) $member['id'])); ?>">Modifier</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description">La suppression efface aussi les trajets et réservations liés aux participants sélectionnés.</p>
                <button class="button button-delete" type="submit" onclick="return confirm('Supprimer les participants sélectionnés et leurs données ?');">Supprimer la sélection</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
}
