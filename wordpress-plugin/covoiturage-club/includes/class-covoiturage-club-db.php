<?php
if (!defined('ABSPATH')) {
    exit;
}

final class Covoiturage_Club_DB
{
    private $wpdb;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
    }

    private function table($name)
    {
        return $this->wpdb->prefix . 'covoiturage_' . $name;
    }

    public function create_tables()
    {
        $charset_collate = $this->wpdb->get_charset_collate();
        $members = $this->table('members');
        $trips = $this->table('trips');
        $passengers = $this->table('passengers');
        $waitlist = $this->table('waitlist');

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE $members (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            first_name varchar(30) NOT NULL,
            last_initial varchar(1) NOT NULL,
            travel_mode varchar(10) NOT NULL DEFAULT 'carpool',
            availability varchar(10) NOT NULL DEFAULT 'full_day',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY name_initial (first_name,last_initial)
        ) $charset_collate;");

        dbDelta("CREATE TABLE $trips (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            driver_id bigint(20) unsigned NOT NULL,
            trip_date date NOT NULL,
            period varchar(10) NOT NULL,
            seats tinyint(2) unsigned NOT NULL,
            status varchar(10) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY driver_date (driver_id,trip_date),
            KEY trip_date (trip_date)
        ) $charset_collate;");

        dbDelta("CREATE TABLE $passengers (
            trip_id bigint(20) unsigned NOT NULL,
            member_id bigint(20) unsigned NOT NULL,
            party_size tinyint(2) unsigned NOT NULL DEFAULT 1,
            seat_key varchar(20) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (trip_id,member_id),
            KEY member_id (member_id)
        ) $charset_collate;");

        dbDelta("CREATE TABLE $waitlist (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            trip_date date NOT NULL,
            period varchar(10) NOT NULL DEFAULT 'full_day',
            member_id bigint(20) unsigned NOT NULL,
            party_size tinyint(2) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY date_member (trip_date,member_id)
        ) $charset_collate;");

        if (get_option('covoiturage_club_db_version') !== '6') {
            $this->wpdb->query(
                "UPDATE $waitlist w INNER JOIN $members m ON m.id = w.member_id SET w.period = m.availability"
            );
        }
    }

    public function find_members_by_first_name($first_name)
    {
        $table = $this->table('members');
        return $this->wpdb->get_results(
            $this->wpdb->prepare("SELECT * FROM $table WHERE first_name = %s ORDER BY last_initial ASC", $first_name),
            ARRAY_A
        );
    }

    public function find_member($first_name, $last_initial)
    {
        $table = $this->table('members');
        return $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SELECT * FROM $table WHERE first_name = %s AND last_initial = %s LIMIT 1",
                $first_name,
                $last_initial
            ),
            ARRAY_A
        );
    }

    public function get_member($member_id)
    {
        $table = $this->table('members');
        return $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM $table WHERE id = %d LIMIT 1", $member_id),
            ARRAY_A
        );
    }

    public function create_member($first_name, $last_initial)
    {
        $table = $this->table('members');
        $this->wpdb->insert(
            $table,
            array(
                'first_name' => $first_name,
                'last_initial' => $last_initial,
                'travel_mode' => 'carpool',
                'availability' => 'full_day',
                'created_at' => current_time('mysql'),
            )
        );

        if (!$this->wpdb->insert_id) {
            return new WP_Error('DB_ERROR', 'Impossible de créer le participant.');
        }

        return $this->get_member($this->wpdb->insert_id);
    }

    public function update_travel_mode($member_id, $travel_mode, $availability = null)
    {
        $table = $this->table('members');
        $data = array('travel_mode' => $travel_mode);
        $formats = array('%s');
        if ($availability !== null) {
            $data['availability'] = $availability;
            $formats[] = '%s';
        }
        $this->wpdb->update(
            $table,
            $data,
            array('id' => $member_id),
            $formats,
            array('%d')
        );
        return $this->get_member($member_id);
    }

    public function update_member($member_id, $first_name, $last_initial, $travel_mode, $availability)
    {
        $table = $this->table('members');
        $this->wpdb->update(
            $table,
            array(
                'first_name' => $first_name,
                'last_initial' => $last_initial,
                'travel_mode' => $travel_mode,
                'availability' => $availability,
            ),
            array('id' => $member_id),
            array('%s', '%s', '%s', '%s'),
            array('%d')
        );
        if ($this->wpdb->last_error) {
            return new WP_Error('DB_ERROR', 'Impossible de modifier ce participant.');
        }
        return $this->get_member($member_id);
    }

    public function list_members()
    {
        $table = $this->table('members');
        return $this->wpdb->get_results("SELECT * FROM $table ORDER BY created_at ASC", ARRAY_A);
    }

    public function get_trip($trip_id)
    {
        $table = $this->table('trips');
        return $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM $table WHERE id = %d LIMIT 1", $trip_id),
            ARRAY_A
        );
    }

    public function list_trips()
    {
        $table = $this->table('trips');
        return $this->wpdb->get_results("SELECT * FROM $table ORDER BY trip_date ASC, created_at ASC", ARRAY_A);
    }

    public function get_driver($trip)
    {
        return $this->get_member((int) $trip['driver_id']);
    }

    public function get_passengers($trip_id)
    {
        $passengers = $this->table('passengers');
        $members = $this->table('members');
        return $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT m.*, p.member_id, p.party_size, p.seat_key, p.created_at AS passenger_created_at FROM $passengers p INNER JOIN $members m ON m.id = p.member_id WHERE p.trip_id = %d ORDER BY p.created_at ASC",
                $trip_id
            ),
            ARRAY_A
        );
    }

    public function period_allowed($availability, $period)
    {
        if ($availability === 'full_day') {
            return true;
        }
        return $availability === $period;
    }

    public function seat_offered($seats, $seat_key)
    {
        if ($seat_key === 'front') {
            return true;
        }
        if ($seat_key === 'rear_left') {
            return (int) $seats >= 2;
        }
        if ($seat_key === 'rear_right') {
            return (int) $seats >= 3;
        }
        if ($seat_key === 'rear_middle') {
            return (int) $seats >= 4;
        }
        return false;
    }

    public function get_seat_layout($trip, $passengers = null)
    {
        $proposed_seats = (int) $trip['seats'];
        if ($passengers === null) {
            $passengers = $this->get_passengers((int) $trip['id']);
        }
        $layout = array(
            array('key' => 'front', 'offered' => true),
            array('key' => 'rear_left', 'offered' => $proposed_seats >= 2),
            array('key' => 'rear_right', 'offered' => $proposed_seats >= 3),
            array('key' => 'rear_middle', 'offered' => $proposed_seats >= 4),
        );
        $occupied = array();
        $explicit = array();
        foreach ($passengers as $passenger) {
            $seat_key = isset($passenger['seat_key']) ? (string) $passenger['seat_key'] : '';
            $member_id = isset($passenger['member_id']) ? (int) $passenger['member_id'] : (int) $passenger['id'];
            if ($seat_key !== '' && $this->seat_offered($proposed_seats, $seat_key) && !isset($occupied[$seat_key])) {
                $occupied[$seat_key] = $passenger;
                $explicit[$member_id] = $seat_key;
            }
        }

        $offered_keys = array();
        foreach ($layout as $seat) {
            if ($seat['offered']) {
                $offered_keys[] = $seat['key'];
            }
        }
        $assign_seats = function ($passenger, $count) use (&$occupied, $offered_keys) {
            for ($index = 0; $index < $count; $index++) {
                $assigned_key = '';
                foreach ($offered_keys as $seat_key) {
                    if (!isset($occupied[$seat_key])) {
                        $assigned_key = $seat_key;
                        break;
                    }
                }
                if ($assigned_key === '') {
                    break;
                }
                $occupied[$assigned_key] = $passenger;
            }
        };

        foreach ($passengers as $passenger) {
            $member_id = isset($passenger['member_id']) ? (int) $passenger['member_id'] : (int) $passenger['id'];
            if (isset($explicit[$member_id])) {
                $assign_seats($passenger, max(0, (int) $passenger['party_size'] - 1));
            }
        }
        foreach ($passengers as $passenger) {
            $member_id = isset($passenger['member_id']) ? (int) $passenger['member_id'] : (int) $passenger['id'];
            if (!isset($explicit[$member_id])) {
                $assign_seats($passenger, (int) $passenger['party_size']);
            }
        }

        foreach ($layout as $index => $seat) {
            if (!$seat['offered']) {
                $layout[$index]['status'] = 'blocked';
                continue;
            }
            $seat_key = $seat['key'];
            if (isset($occupied[$seat_key])) {
                $passenger = $occupied[$seat_key];
                $last_initial = isset($passenger['last_initial']) ? $passenger['last_initial'] : '';
                $layout[$index]['status'] = 'occupied';
                $layout[$index]['passenger_name'] = $passenger['first_name'] . ($last_initial !== '' ? ' ' . $last_initial . '.' : '');
            } else {
                $layout[$index]['status'] = 'available';
            }
        }
        return $layout;
    }

    private function periods_conflict($existing_period, $new_period)
    {
        if ($existing_period === $new_period) {
            return true;
        }
        return $existing_period === 'full_day' || $new_period === 'full_day';
    }

    public function trip_has_conflict($member_id, $date, $exclude_trip_id = 0, $period = 'full_day')
    {
        $trips = $this->table('trips');
        $passengers = $this->table('passengers');
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT DISTINCT t.id, t.period FROM $trips t LEFT JOIN $passengers p ON p.trip_id = t.id WHERE t.trip_date = %s AND t.id != %d AND t.status = 'active' AND (t.driver_id = %d OR p.member_id = %d)",
                $date,
                $exclude_trip_id,
                $member_id,
                $member_id
            ),
            ARRAY_A
        );

        foreach ($rows as $row) {
            if ($this->periods_conflict($row['period'], $period)) {
                return true;
            }
        }
        return false;
    }

    private function remove_cancelled_participations($member_id, $date)
    {
        $passengers = $this->table('passengers');
        $trips = $this->table('trips');
        $this->wpdb->query(
            $this->wpdb->prepare(
                "DELETE FROM $passengers WHERE member_id = %d AND trip_id IN (SELECT id FROM $trips WHERE trip_date = %s AND status = 'cancelled')",
                $member_id,
                $date
            )
        );
    }

    public function create_trip($driver_id, $date, $period, $seats)
    {
        $driver = $this->get_member($driver_id);
        if (!$driver || !$this->period_allowed($driver['availability'], $period)) {
            return new WP_Error('UNAVAILABLE_PERIOD', 'Vous n’êtes pas disponible sur cette période.');
        }
        $this->remove_cancelled_participations($driver_id, $date);
        if ($this->trip_has_conflict($driver_id, $date, 0, $period)) {
            return new WP_Error('ALREADY_BOOKED', 'Vous avez déjà un trajet ou une place réservée sur cette période.');
        }

        $table = $this->table('trips');
        $this->wpdb->insert(
            $table,
            array(
                'driver_id' => $driver_id,
                'trip_date' => $date,
                'period' => $period,
                'seats' => $seats,
                'created_at' => current_time('mysql'),
            )
        );

        if (!$this->wpdb->insert_id) {
            return new WP_Error('DB_ERROR', 'Impossible de créer le trajet.');
        }
        $trip_id = (int) $this->wpdb->insert_id;

        $waitlist = $this->table('waitlist');
        $this->wpdb->delete(
            $waitlist,
            array('trip_date' => $date, 'member_id' => $driver_id),
            array('%s', '%d')
        );
        $this->assign_waitlist_to_trip($trip_id);

        return $this->get_trip($trip_id);
    }

    public function assign_waitlist_to_trip($trip_id, $exclude_member_id = 0)
    {
        $trip = $this->get_trip($trip_id);
        if (!$trip || $trip['status'] !== 'active') {
            return true;
        }

        foreach ($this->get_waitlist($trip['trip_date']) as $entry) {
            if ((int) $entry['member_id'] === (int) $trip['driver_id'] || (int) $entry['member_id'] === (int) $exclude_member_id) {
                continue;
            }
            $requested_period = isset($entry['period']) ? $entry['period'] : 'full_day';
            if (!$this->period_allowed($requested_period, $trip['period'])) {
                continue;
            }
            $member = $this->get_member((int) $entry['member_id']);
            if (!$member || $member['travel_mode'] === 'direct') {
                continue;
            }
            $result = $this->join_trip($trip_id, (int) $entry['member_id'], (int) $entry['party_size']);
            if (is_wp_error($result)) {
                continue;
            }
        }
        return true;
    }

    public function join_trip($trip_id, $member_id, $party_size = 1, $seat_key = '')
    {
        $party_size = (int) $party_size;
        $seat_key = is_string($seat_key) ? strtolower(trim($seat_key)) : '';
        if (!in_array($party_size, array(1, 2), true)) {
            return new WP_Error('INVALID_PARTY_SIZE', 'Choisissez une réservation pour une ou deux personnes.');
        }

        $trip = $this->get_trip($trip_id);
        if (!$trip) {
            return new WP_Error('TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
        }
        if ($trip['status'] === 'cancelled') {
            return new WP_Error('TRIP_CANCELLED', 'Ce trajet est annulé.');
        }
        if ((int) $trip['driver_id'] === (int) $member_id) {
            return new WP_Error('OWN_TRIP', 'Vous êtes le conducteur de ce trajet.');
        }
        if ($trip['trip_date'] < current_time('Y-m-d')) {
            return new WP_Error('TRIP_PAST', 'Ce trajet est déjà passé.');
        }
        $member = $this->get_member($member_id);
        if (!$member || !$this->period_allowed($member['availability'], $trip['period'])) {
            return new WP_Error('UNAVAILABLE_PERIOD', 'Vous n’êtes pas disponible sur cette période.');
        }
        $this->remove_cancelled_participations($member_id, $trip['trip_date']);

        $passengers = $this->table('passengers');
        $existing = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT 1 FROM $passengers WHERE trip_id = %d AND member_id = %d LIMIT 1",
                $trip_id,
                $member_id
            )
        );
        if ($existing) {
            return new WP_Error('ALREADY_JOINED', 'Vous avez déjà réservé cette place.');
        }
        if ($seat_key !== '') {
            if (!$this->seat_offered((int) $trip['seats'], $seat_key)) {
                return new WP_Error('INVALID_SEAT', 'Cette place n’est pas proposée sur ce véhicule.');
            }
            $seat_available = false;
            foreach ($this->get_seat_layout($trip) as $seat) {
                if ($seat['key'] === $seat_key && $seat['status'] === 'available') {
                    $seat_available = true;
                    break;
                }
            }
            if (!$seat_available) {
                return new WP_Error('SEAT_TAKEN', 'Cette place vient d’être choisie. Choisissez une autre place libre.');
            }
        }

        $occupied = (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COALESCE(SUM(party_size), 0) FROM $passengers WHERE trip_id = %d", $trip_id)
        );
        if ($occupied + $party_size > (int) $trip['seats']) {
            return new WP_Error('TRIP_FULL', 'Ce trajet n’a pas assez de places disponibles.');
        }
        if ($this->trip_has_conflict($member_id, $trip['trip_date'], $trip_id, $trip['period'])) {
            return new WP_Error('ALREADY_BOOKED', 'Vous avez déjà un trajet ou une place réservée sur cette période.');
        }

        $this->wpdb->insert(
            $passengers,
            array(
                'trip_id' => $trip_id,
                'member_id' => $member_id,
                'party_size' => $party_size,
                'seat_key' => $seat_key,
                'created_at' => current_time('mysql'),
            )
        );

        if (!$this->wpdb->rows_affected) {
            return new WP_Error('DB_ERROR', 'Impossible de réserver la place.');
        }

        $waitlist = $this->table('waitlist');
        $this->wpdb->delete(
            $waitlist,
            array('trip_date' => $trip['trip_date'], 'member_id' => $member_id),
            array('%s', '%d')
        );
        return true;
    }

    public function leave_trip($trip_id, $member_id)
    {
        $trip = $this->get_trip($trip_id);
        if (!$trip) {
            return new WP_Error('TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
        }
        $passengers = $this->table('passengers');
        $this->wpdb->delete(
            $passengers,
            array('trip_id' => $trip_id, 'member_id' => $member_id),
            array('%d', '%d')
        );
        if (!$this->wpdb->rows_affected) {
            return new WP_Error('NOT_JOINED', 'Vous n’avez pas réservé cette place.');
        }
        $waitlist = $this->table('waitlist');
        $this->wpdb->delete(
            $waitlist,
            array('trip_date' => $trip['trip_date'], 'member_id' => $member_id),
            array('%s', '%d')
        );
        $this->assign_waitlist_to_trip($trip_id, $member_id);
        return true;
    }

    public function delete_trip($trip_id, $member_id)
    {
        $trip = $this->get_trip($trip_id);
        if (!$trip) {
            return new WP_Error('TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
        }
        if ((int) $trip['driver_id'] !== (int) $member_id) {
            return new WP_Error('FORBIDDEN', 'Seul le conducteur peut annuler ce trajet.');
        }

        $trips = $this->table('trips');
        $this->wpdb->update(
            $trips,
            array('status' => 'cancelled'),
            array('id' => $trip_id),
            array('%s'),
            array('%d')
        );
        return true;
    }

    public function reactivate_trip($trip_id, $member_id)
    {
        $trip = $this->get_trip($trip_id);
        if (!$trip) {
            return new WP_Error('TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
        }
        if ((int) $trip['driver_id'] !== (int) $member_id) {
            return new WP_Error('FORBIDDEN', 'Seul le conducteur peut reproposer ce trajet.');
        }
        if ($trip['status'] !== 'cancelled') {
            return new WP_Error('INVALID_STATUS', 'Ce trajet n’est pas annulé.');
        }
        if ($trip['trip_date'] < current_time('Y-m-d')) {
            return new WP_Error('TRIP_PAST', 'Ce trajet est déjà passé.');
        }
        $driver = $this->get_member($member_id);
        if (!$driver || !$this->period_allowed($driver['availability'], $trip['period'])) {
            return new WP_Error('UNAVAILABLE_PERIOD', 'Vous n’êtes pas disponible sur cette période.');
        }
        if ($this->trip_has_conflict($member_id, $trip['trip_date'], $trip_id, $trip['period'])) {
            return new WP_Error('ALREADY_BOOKED', 'Vous avez déjà un autre trajet ou une place réservée sur cette période.');
        }

        $trips = $this->table('trips');
        $this->wpdb->update(
            $trips,
            array('status' => 'active'),
            array('id' => $trip_id),
            array('%s'),
            array('%d')
        );
        $this->assign_waitlist_to_trip($trip_id);
        return true;
    }

    public function delete_member($member_id)
    {
        $members = $this->table('members');
        $trips = $this->table('trips');
        $passengers = $this->table('passengers');
        $driver_trip_ids = $this->wpdb->get_col(
            $this->wpdb->prepare("SELECT id FROM $trips WHERE driver_id = %d", $member_id)
        );

        foreach ($driver_trip_ids as $trip_id) {
            $this->wpdb->delete($passengers, array('trip_id' => $trip_id), array('%d'));
        }
        $this->wpdb->delete($trips, array('driver_id' => $member_id), array('%d'));
        $this->wpdb->delete($passengers, array('member_id' => $member_id), array('%d'));
        $this->wpdb->delete($members, array('id' => $member_id), array('%d'));
        return true;
    }

    public function add_waitlist($date, $member_id, $party_size = 1, $period = 'full_day')
    {
        $party_size = (int) $party_size;
        if (!in_array($party_size, array(1, 2), true)) {
            return new WP_Error('INVALID_PARTY_SIZE', 'Choisissez une réservation pour une ou deux personnes.');
        }
        if (!in_array($period, array('morning', 'afternoon', 'full_day'), true)) {
            return new WP_Error('INVALID_PERIOD', 'Créneau demandé invalide.');
        }
        $member = $this->get_member($member_id);
        if (!$member || !$this->period_allowed($member['availability'], $period)) {
            return new WP_Error('UNAVAILABLE_PERIOD', 'Vous n’êtes pas disponible sur ce créneau.');
        }

        $table = $this->table('waitlist');
        $existing = $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT 1 FROM $table WHERE trip_date = %s AND member_id = %d LIMIT 1", $date, $member_id)
        );
        if ($existing) {
            return new WP_Error('ALREADY_WAITING', 'Vous êtes déjà en attente de voiture.');
        }

        $this->wpdb->insert(
            $table,
            array(
                'trip_date' => $date,
                'period' => $period,
                'member_id' => $member_id,
                'party_size' => $party_size,
                'created_at' => current_time('mysql'),
            )
        );
        if (!$this->wpdb->rows_affected) {
            return new WP_Error('DB_ERROR', 'Impossible d’ajouter la liste d’attente.');
        }
        return true;
    }

    public function remove_waitlist($date, $member_id)
    {
        $table = $this->table('waitlist');
        $this->wpdb->delete(
            $table,
            array('trip_date' => $date, 'member_id' => $member_id),
            array('%s', '%d')
        );
        if (!$this->wpdb->rows_affected) {
            return new WP_Error('NOT_WAITING', 'Vous n’êtes pas dans la liste d’attente.');
        }
        return true;
    }

    public function remove_waitlist_by_member($member_id)
    {
        $table = $this->table('waitlist');
        $this->wpdb->delete($table, array('member_id' => $member_id), array('%d'));
        return true;
    }

    public function get_waitlist($date)
    {
        $waitlist = $this->table('waitlist');
        $members = $this->table('members');
        return $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT w.id, w.trip_date, w.period, w.member_id, w.party_size, m.first_name, m.last_initial FROM $waitlist w INNER JOIN $members m ON m.id = w.member_id WHERE w.trip_date = %s ORDER BY w.created_at ASC",
                $date
            ),
            ARRAY_A
        );
    }

    public function count_waitlist($date)
    {
        $table = $this->table('waitlist');
        return (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COALESCE(SUM(party_size), 0) FROM $table WHERE trip_date = %s", $date)
        );
    }

    public function get_waitlist_member($date, $member_id)
    {
        $table = $this->table('waitlist');
        return $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM $table WHERE trip_date = %s AND member_id = %d LIMIT 1", $date, $member_id),
            ARRAY_A
        );
    }

    public function get_date_stats($date)
    {
        $members = $this->table('members');
        $trips = $this->table('trips');
        $passengers = $this->table('passengers');
        $participants = (int) $this->wpdb->get_var("SELECT COUNT(*) FROM $members");
        $direct = (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(*) FROM $members WHERE travel_mode = %s", 'direct')
        );
        $drivers = (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(DISTINCT driver_id) FROM $trips WHERE trip_date = %s AND status = 'active'", $date)
        );
        $passengers_count = (int) $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COALESCE(SUM(p.party_size), 0) FROM $passengers p INNER JOIN $trips t ON t.id = p.trip_id WHERE t.trip_date = %s AND t.status = 'active'",
                $date
            )
        );

        return array(
            'participants' => $participants,
            'direct' => $direct,
            'carpool' => $drivers + $passengers_count,
            'vehicles' => $drivers,
            'total_participants' => $drivers + $passengers_count + $direct,
        );
    }

    public function get_stats()
    {
        $members = $this->table('members');
        $trips = $this->table('trips');
        $passengers = $this->table('passengers');
        $total = (int) $this->wpdb->get_var("SELECT COUNT(*) FROM $members");
        $direct = (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(*) FROM $members WHERE travel_mode = %s", 'direct')
        );

        return array(
            'participants' => $total,
            'direct' => $direct,
            'carpool' => $total - $direct,
            'drivers' => (int) $this->wpdb->get_var("SELECT COUNT(DISTINCT driver_id) FROM $trips WHERE status = 'active'"),
            'passengers' => (int) $this->wpdb->get_var("SELECT COALESCE(SUM(p.party_size), 0) FROM $passengers p INNER JOIN $trips t ON t.id = p.trip_id WHERE t.status = 'active'"),
        );
    }
}
