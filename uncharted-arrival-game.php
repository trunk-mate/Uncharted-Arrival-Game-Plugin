<?php
/**
 * Plugin Name: Uncharted Arrival Game
 * Description: Backend for the Uncharted "Guess the Arrival" game (stores guesses, donor statuses, and milestones).
 * Version: 0.4.5
 * Author: Team Uncharted
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Uncharted_Arrival_Game {
  private static $instance = null;

  // Cap guesses per IP per day
  const IP_DAILY_CAP = 10;

  // Shortcode
  const SHORTCODE = 'uncharted_arrival_game';

  // Asset handles / paths
  const ASSET_VERSION = '0.4.4';
  const CSS_HANDLE = 'uag-arrival-game';
  const JS_HANDLE  = 'uag-arrival-game';

  // Options
  const OPTION_TOTAL_RAISED   = 'uag_total_raised';
  const OPTION_RACE_START     = 'uag_race_start';      // ISO datetime string
  const OPTION_STATUS_ICONS   = 'uag_status_icons';    // array status => url

  // Default race start (matches JS fallback & state endpoint)
  const DEFAULT_RACE_START_ISO = '2026-12-12T18:30:00Z';

  public static function instance() {
    if ( self::$instance === null ) {
      self::$instance = new self();
    }
    return self::$instance;
  }

  public function __construct() {
    register_activation_hook( __FILE__, array( $this, 'activate' ) );
    add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
    add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );

    // ✅ Shortcode + frontend assets (only on pages that contain shortcode)
    add_action( 'init', array( $this, 'register_shortcodes' ) );
    add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_frontend_assets' ) );

    // Admin POST handlers for bulk deletes
    add_action( 'admin_post_uag_delete_guesses', array( $this, 'handle_admin_delete_guesses' ) );
    add_action( 'admin_post_uag_delete_donors', array( $this, 'handle_admin_delete_donors' ) );
  }

  /**
   * Register shortcode(s).
   */
  public function register_shortcodes() {
    add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );
  }

  /**
   * Enqueue CSS/JS ONLY when the current singular page contains our shortcode.
   */
  public function maybe_enqueue_frontend_assets() {
    if ( is_admin() ) { return; }
    if ( ! is_singular() ) { return; }

    $post = get_post();
    if ( ! $post || empty( $post->post_content ) ) { return; }

    if ( ! has_shortcode( $post->post_content, self::SHORTCODE ) ) { return; }

    $base = plugin_dir_url( __FILE__ ) . 'assets/';

    wp_enqueue_style(
      self::CSS_HANDLE,
      $base . 'arrival-game.css',
      array(),
      self::ASSET_VERSION
    );

    wp_enqueue_script(
      self::JS_HANDLE,
      $base . 'arrival-game.js',
      array(), // add 'jquery' if your JS actually uses it
      self::ASSET_VERSION,
      true
    );

    // Optional: useful globals for your JS (harmless even if unused)
    wp_localize_script( self::JS_HANDLE, 'UAG', array(
      'restBase'   => esc_url_raw( rest_url( 'uncharted/v1' ) ),
      'raceStart'  => (string) get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO ),
      'ajaxUrl'    => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
    ) );
  }

  /**
   * Shortcode renderer: outputs the HTML shell your JS binds to.
   */
  public function render_shortcode() {
    ob_start();
    ?>
    <div class="ag-wrapper">
      <div class="ag-grid">
        <div class="ag-card">
          <div class="ag-calendar-shell">
            <div class="ag-calendar-header">
              <button type="button" id="ag-prev-month" class="ag-month-btn">&#8249;</button>
              <div id="ag-month-label" class="ag-month-label"></div>
              <button type="button" id="ag-next-month" class="ag-month-btn">&#8250;</button>
            </div>
            <div id="ag-calendar" class="ag-calendar"></div>
          </div>
        </div>

        <div class="ag-card">
          <div class="ag-right-card">
            <h3>Latest Guesses</h3>
            <div class="ag-latest-list-wrapper">
              <ul id="ag-latest-list"></ul>
            </div>

            <div class="ag-milestones-wrapper">
              <h3>Funding Milestones</h3>
              <div class="ag-milestone-row">
                As supporters donate, we light up each milestone. These funds fuel the row and our partner charities.
              </div>
              <div class="ag-milestones-list" id="ag-milestones"></div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div id="ag-modal-overlay" class="ag-modal-overlay" style="display:none;">
      <div id="ag-guess-modal" class="ag-modal" style="display:none;">
        <button type="button" id="ag-modal-close-guess" class="ag-modal-close">&times;</button>
        <h3 id="ag-modal-title" class="ag-modal-title">Lock in your guess</h3>

        <div id="ag-time-header" class="ag-time-header" style="display:none;"></div>
        <div id="ag-time-grid" class="ag-time-grid"></div>
        <div id="ag-summary" class="ag-summary" style="display:none;"></div>

        <form id="ag-form">
          <div class="ag-form-field">
            <label for="ag-name">Name</label>
            <input id="ag-name" type="text" required placeholder="Your name" />
          </div>
          <div class="ag-form-field">
            <label for="ag-email">Email</label>
            <input id="ag-email" type="email" required placeholder="you@example.com" />
          </div>
          <div class="ag-form-field ag-form-checkbox">
            <label>
              <input id="ag-reminders" type="checkbox" />
              <span>Send me email reminders?</span>
            </label>
          </div>
          <button type="submit" class="ag-button">Lock in today’s guess</button>
          <div id="ag-status" class="ag-status"></div>
        </form>
      </div>

      <div id="ag-donate-choice-modal" class="ag-modal" style="display:none;">
        <button type="button" id="ag-modal-close-donate-choice" class="ag-modal-close">&times;</button>

        <p id="ag-donate-message" class="ag-status ag-status--success" style="margin-bottom:12px;"></p>

        <p class="ag-donate-title">Fuel the row?</p>
        <p class="ag-donate-sub">Choose a support amount to help us keep rowing.</p>

        <div class="ag-donate-bubbles">
          <button class="ag-donate-bubble" data-amt="1"><span class="ag-donate-amt">$1</span></button>
          <button class="ag-donate-bubble" data-amt="3"><span class="ag-donate-amt">$3</span></button>
          <button class="ag-donate-bubble" data-amt="5"><span class="ag-donate-amt">$5</span></button>
          <button class="ag-donate-bubble" data-amt="10"><span class="ag-donate-amt">$10</span></button>
          <button class="ag-donate-bubble" data-amt="25"><span class="ag-donate-amt">$25</span></button>
          <button class="ag-donate-bubble" data-amt="50"><span class="ag-donate-amt">$50</span></button>
        </div>
      </div>

      <div id="ag-donorbox-modal" class="ag-modal" style="display:none;">
        <button type="button" id="ag-modal-close-donorbox" class="ag-modal-close">&times;</button>
        <iframe
          id="ag-donorbox-frame"
          src=""
          name="donorbox"
          allowpaymentrequest
          scrolling="no"
          seamless="seamless"
          height="900"
          width="100%"
          frameborder="0"
          style="max-width: 100%; min-height: 600px;"
        ></iframe>
      </div>
    </div>
    <?php
    return ob_get_clean();
  }

  /**
   * Activation: create / update tables and default options.
   */
  public function activate() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $table_guesses = $wpdb->prefix . 'uncharted_guesses';
    $table_donors  = $wpdb->prefix . 'uncharted_donors';

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Guesses table – with reminders_opt_in + UNIQUE on guessed_at
    $sql_guesses = "CREATE TABLE $table_guesses (
      id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
      name VARCHAR(190) NOT NULL,
      email VARCHAR(190) NOT NULL,
      guessed_at DATETIME NOT NULL,
      submitted_at DATETIME NOT NULL,
      submitted_date_pt DATE NOT NULL DEFAULT '1970-01-01',
      ip VARCHAR(45) NOT NULL,
      reminders_opt_in TINYINT(1) NOT NULL DEFAULT 0,
      PRIMARY KEY (id),
      UNIQUE KEY guessed_at_unique (guessed_at),
      KEY email (email),
      KEY submitted_at (submitted_at),
      KEY submitted_date_pt (submitted_date_pt),
      KEY ip (ip)
    ) $charset_collate;";

    // Donors table
    $sql_donors = "CREATE TABLE $table_donors (
      id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
      email VARCHAR(190) NOT NULL,
      status VARCHAR(50) NOT NULL,
      notes TEXT NULL,
      updated_at DATETIME NOT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY email_unique (email)
    ) $charset_collate;";

    dbDelta( $sql_guesses );
    dbDelta( $sql_donors );

    // Default options
    if ( get_option( self::OPTION_TOTAL_RAISED ) === false ) {
      add_option( self::OPTION_TOTAL_RAISED, 0 );
    }
    if ( get_option( self::OPTION_RACE_START ) === false ) {
      add_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );
    }

    // Default status icon mapping (you can edit in Admin)
    if ( get_option( self::OPTION_STATUS_ICONS ) === false ) {
      $defaults = array(
        // New tiers
        'ambassador' => 'https://uncharted-life.com/wp-content/uploads/2025/12/Ambassador-Logo.png',
        'hero'       => 'https://uncharted-life.com/wp-content/uploads/2025/12/Hero-Logo.png',
        'legend'     => 'https://uncharted-life.com/wp-content/uploads/2025/12/Legend-Logo.png',
        'crew'       => 'https://uncharted-life.com/wp-content/uploads/2025/12/Crew-Logo.png',

        // Legacy (optional – kept so nothing breaks if old statuses exist)
        'gold'       => '',
        'silver'     => '',
        'bronze'     => '',
        'lotto'      => '',
      );
      add_option( self::OPTION_STATUS_ICONS, $defaults );
    }
  }

  /**
   * REST routes.
   */
  public function register_rest_routes() {
    // POST /guess
    register_rest_route( 'uncharted/v1', '/guess', array(
      'methods'             => 'POST',
      'callback'            => array( $this, 'handle_guess_submit' ),
      'permission_callback' => '__return_true',
    ) );

    // GET /guesses
    register_rest_route( 'uncharted/v1', '/guesses', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'handle_get_guesses' ),
      'permission_callback' => '__return_true',
    ) );

    // GET /state
    register_rest_route( 'uncharted/v1', '/state', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'handle_get_state' ),
      'permission_callback' => '__return_true',
    ) );

    // GET /taken-slots
    register_rest_route( 'uncharted/v1', '/taken-slots', array(
      'methods'             => 'GET',
      'callback'            => array( $this, 'handle_get_taken_slots' ),
      'permission_callback' => '__return_true',
    ) );
  }

  /**
   * Handle POST /guess.
   * Expected JSON:
   * {
   *   "name": "...",
   *   "email": "...",
   *   "guessed_at": "ISO8601 datetime",
   *   "reminders_opt_in": true|false
   * }
   */
  public function handle_guess_submit( WP_REST_Request $request ) {
    global $wpdb;

    $params = $request->get_json_params();

    $name           = isset( $params['name'] ) ? sanitize_text_field( $params['name'] ) : '';
    $email          = isset( $params['email'] ) ? sanitize_email( $params['email'] ) : '';
    $guessed_at_raw = isset( $params['guessed_at'] ) ? $params['guessed_at'] : '';
    $reminders_optin = ! empty( $params['reminders_opt_in'] ) ? 1 : 0;

    if ( empty( $name ) || empty( $email ) || empty( $guessed_at_raw ) || ! is_email( $email ) ) {
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'invalid_input' ), 400 );
    }

    // Parse guessed_at as UTC datetime.
    try {
      $guessed_dt = new DateTime( $guessed_at_raw );
      $guessed_dt->setTimezone( new DateTimeZone( 'UTC' ) );
    } catch ( Exception $e ) {
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'invalid_date' ), 400 );
    }

    // Load race start for server-side validation.
    $race_start_iso = get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );
    try {
      $race_start_dt = new DateTime( $race_start_iso );
    } catch ( Exception $e ) {
      $race_start_dt = new DateTime( self::DEFAULT_RACE_START_ISO );
    }
    $race_start_dt->setTimezone( new DateTimeZone( 'UTC' ) );

    // 0–120 day game window from race start (in UTC).
    $window_start = clone $race_start_dt;
    $window_start->setTime( 0, 0, 0 );
    $window_end = clone $window_start;
    $window_end->modify( '+120 days' );
    $window_end->setTime( 23, 59, 59 );

    // Enforce guessed_at >= race start moment and inside 0–120 day window.
    if ( $guessed_dt < $race_start_dt || $guessed_dt > $window_end ) {
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'invalid_date' ), 400 );
    }

    // Store guessed_at in UTC
    $guessed_at = $guessed_dt->format( 'Y-m-d H:i:s' );

    // "Now" in UTC
    $now_utc = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
    $submitted_at = $now_utc->format( 'Y-m-d H:i:s' );

    // Convert "now" to Pacific Time (America/Los_Angeles) for streak & daily caps
    $now_pt = clone $now_utc;
    $now_pt->setTimezone( new DateTimeZone( 'America/Los_Angeles' ) );
    $today_pt_str = $now_pt->format( 'Y-m-d' );

    // IP (optional)
    $ip = '';
    if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
      $ip = sanitize_text_field( $_SERVER['REMOTE_ADDR'] );
    }

    $table_guesses = $wpdb->prefix . 'uncharted_guesses';

    // Enforce global uniqueness for this exact timestamp.
    $slot_exists = $wpdb->get_var( $wpdb->prepare(
      "SELECT id FROM $table_guesses WHERE guessed_at = %s LIMIT 1",
      $guessed_at
    ) );
    if ( $slot_exists ) {
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'slot_taken' ), 200 );
    }

    // Enforce one guess per email per PT day.
    $existing = $wpdb->get_var( $wpdb->prepare(
      "SELECT COUNT(*) FROM $table_guesses WHERE email = %s AND submitted_date_pt = %s",
      $email, $today_pt_str
    ) );
    if ( $existing > 0 ) {
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'already_guessed_today' ), 200 );
    }

    // Soft IP cap: limit total guesses per IP per PT day.
    if ( ! empty( $ip ) ) {
      $ip_count = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM $table_guesses WHERE ip = %s AND submitted_date_pt = %s",
        $ip, $today_pt_str
      ) );
      if ( $ip_count >= self::IP_DAILY_CAP ) {
        return new WP_REST_Response( array( 'ok' => false, 'reason' => 'ip_cap_reached' ), 200 );
      }
    }

    // Insert guess.
    $inserted = $wpdb->insert(
      $table_guesses,
      array(
        'name'             => $name,
        'email'            => $email,
        'guessed_at'       => $guessed_at,
        'submitted_at'     => $submitted_at,
        'submitted_date_pt'=> $today_pt_str,
        'ip'               => $ip,
        'reminders_opt_in' => $reminders_optin,
      ),
      array( '%s','%s','%s','%s','%s','%s','%d' )
    );

    if ( ! $inserted ) {
      if ( $wpdb->last_error && strpos( $wpdb->last_error, 'guessed_at_unique' ) !== false ) {
        return new WP_REST_Response( array( 'ok' => false, 'reason' => 'slot_taken' ), 200 );
      }
      return new WP_REST_Response( array( 'ok' => false, 'reason' => 'db_error' ), 500 );
    }

    // ---- XP hook for the XP plugin -------------------------
    $guess_id = (int) $wpdb->insert_id;

    $player_key = $this->make_player_key( $email );
    $email_hash = $this->make_email_hash( $email );

    // Optional donor title from donors table
    $title = '';
    $table_donors = $wpdb->prefix . 'uncharted_donors';
    $maybe_title = $wpdb->get_var( $wpdb->prepare(
      "SELECT status FROM $table_donors WHERE email = %s LIMIT 1",
      $email
    ) );
    if ( ! empty( $maybe_title ) ) {
      $title = $maybe_title;
    }

    // Seconds offset from race start (non-negative)
    $diff_seconds = max( 0, $guessed_dt->getTimestamp() - $race_start_dt->getTimestamp() );

    $xp_payload = array(
      'player_key'        => $player_key,
      'email_hash'        => $email_hash,
      'name'              => $name,
      'title'             => $title,
      'guessed_at'        => $guessed_at,
      'submitted_at'      => $submitted_at,
      'submitted_date_pt' => $today_pt_str,
      'guess_id'          => $guess_id,
      'diff_seconds'      => $diff_seconds,
    );

    global $ua_last_xp_event;
    $ua_last_xp_event = null;
    do_action( 'ua_guess_recorded', $xp_payload );

    $xp_result = null;
    if ( is_array( $ua_last_xp_event )
      && isset( $ua_last_xp_event['player_key'] )
      && $ua_last_xp_event['player_key'] === $player_key
    ) {
      $xp_result = array(
        'level'        => isset( $ua_last_xp_event['level_after'] ) ? (int) $ua_last_xp_event['level_after'] : null,
        'level_before' => isset( $ua_last_xp_event['level_before'] ) ? (int) $ua_last_xp_event['level_before'] : null,
        'xp_total'     => isset( $ua_last_xp_event['xp_after'] ) ? (int) $ua_last_xp_event['xp_after'] : null,
        'xp_before'    => isset( $ua_last_xp_event['xp_before'] ) ? (int) $ua_last_xp_event['xp_before'] : null,
        'xp_gained'    => isset( $ua_last_xp_event['delta_xp'] ) ? (int) $ua_last_xp_event['delta_xp'] : null,
        'streak_days'  => isset( $ua_last_xp_event['streak_days'] ) ? (int) $ua_last_xp_event['streak_days'] : null,
      );
    }
    // --------------------------------------------------------

    return new WP_REST_Response( array(
      'ok' => true,
      'xp' => $xp_result,
    ), 200 );
  }

  /**
   * GET /guesses – latest guesses with donor titles + diff text.
   */
  public function handle_get_guesses( WP_REST_Request $request ) {
    global $wpdb;

    $limit = intval( $request->get_param( 'limit' ) );
    if ( $limit < 1 || $limit > 200 ) { $limit = 20; }

    $table_guesses = $wpdb->prefix . 'uncharted_guesses';
    $table_donors  = $wpdb->prefix . 'uncharted_donors';

    $race_start_iso = get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );
    try { $race_start_dt = new DateTime( $race_start_iso ); }
    catch ( Exception $e ) { $race_start_dt = new DateTime( self::DEFAULT_RACE_START_ISO ); }
    $race_start_dt->setTimezone( new DateTimeZone( 'UTC' ) );

    $rows = $wpdb->get_results( $wpdb->prepare(
      "SELECT g.*, d.status AS donor_status
       FROM $table_guesses g
       LEFT JOIN $table_donors d ON g.email = d.email
       ORDER BY g.submitted_at DESC
       LIMIT %d",
      $limit
    ), ARRAY_A );

    $out = array();

    foreach ( $rows as $row ) {
      $guess_dt = new DateTime( $row['guessed_at'], new DateTimeZone( 'UTC' ) );
      $diff = $this->diff_from_race_start( $race_start_dt, $guess_dt );
      $diff_text = sprintf( '%d days, %d hours, %d minutes', $diff['days'], $diff['hours'], $diff['minutes'] );

      $title = '';
      if ( ! empty( $row['donor_status'] ) ) {
        // pass through what you typed (ambassador/hero/legend/crew/legacy)
        $title = $row['donor_status'];
      }

      $player_key = $this->make_player_key( $row['email'] );

      $out[] = array(
        'player_key'       => $player_key,
        'name'             => $row['name'],
        'title'            => $title,
        'guessed_at'       => $row['guessed_at'],
        'submitted_at'     => $row['submitted_at'],
        'diff_text'        => $diff_text,
        'reminders_opt_in' => ! empty( $row['reminders_opt_in'] ) ? 1 : 0,
      );
    }

    nocache_headers();
    return new WP_REST_Response( array( 'ok' => true, 'guesses' => $out ), 200 );
  }

  /**
   * GET /state – total raised + milestones + latest guesses + race_start + status_icons.
   * Default guesses limit: 50 (frontend sidebar).
   */
  public function handle_get_state( WP_REST_Request $request ) {
    $total_raised = floatval( get_option( self::OPTION_TOTAL_RAISED, 0 ) );
    $race_start_iso = get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );

    $limit = intval( $request->get_param( 'limit' ) );
    if ( $limit < 1 || $limit > 200 ) { $limit = 50; }

    // Milestones (keep yours; add more here if you want later)
    $milestones = array(
      array( 'amount' => 100,   'label' => '$100',  'reached' => $total_raised >= 100 ),
      array( 'amount' => 500,   'label' => '$500',  'reached' => $total_raised >= 500 ),
      array( 'amount' => 1000,  'label' => '$1k',   'reached' => $total_raised >= 1000 ),
      array( 'amount' => 5000,  'label' => '$5k',   'reached' => $total_raised >= 5000 ),
      array( 'amount' => 10000, 'label' => '$10k',  'reached' => $total_raised >= 10000 ),
    );

    $request2 = new WP_REST_Request( 'GET', '/uncharted/v1/guesses' );
    $request2->set_query_params( array( 'limit' => $limit ) );
    $guesses_response = $this->handle_get_guesses( $request2 );
    $guesses_data = $guesses_response->get_data();

    $icons = $this->get_status_icons();

    nocache_headers();
    return new WP_REST_Response( array(
      'ok'           => true,
      'total_raised' => $total_raised,
      'milestones'   => $milestones,
      'guesses'      => isset( $guesses_data['guesses'] ) ? $guesses_data['guesses'] : array(),
      'race_start'   => $race_start_iso,
      'status_icons' => $icons,
    ), 200 );
  }

  /**
   * GET /taken-slots – all guessed_at times in the game window.
   */
  public function handle_get_taken_slots( WP_REST_Request $request ) {
    global $wpdb;

    $table_guesses = $wpdb->prefix . 'uncharted_guesses';

    $race_start_iso = get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );
    try { $race_start_dt = new DateTime( $race_start_iso ); }
    catch ( Exception $e ) { $race_start_dt = new DateTime( self::DEFAULT_RACE_START_ISO ); }

    $window_start = clone $race_start_dt;
    $window_start->setTimezone( new DateTimeZone( 'UTC' ) );
    $window_start->setTime( 0, 0, 0 );

    $window_end = clone $window_start;
    $window_end->modify( '+120 days' );
    $window_end->setTime( 23, 59, 59 );

    $rows = $wpdb->get_col( $wpdb->prepare(
      "SELECT guessed_at FROM $table_guesses
       WHERE guessed_at >= %s AND guessed_at <= %s
       ORDER BY guessed_at ASC",
      $window_start->format( 'Y-m-d H:i:s' ),
      $window_end->format( 'Y-m-d H:i:s' )
    ) );

    $taken = array();

    foreach ( $rows as $ga ) {
      $dt = new DateTime( $ga, new DateTimeZone( 'UTC' ) );
      $day_key  = $dt->format( 'Y-m-d' );
      $time_key = $dt->format( 'H:i' );

      if ( ! isset( $taken[ $day_key ] ) ) { $taken[ $day_key ] = array(); }
      if ( ! in_array( $time_key, $taken[ $day_key ], true ) ) { $taken[ $day_key ][] = $time_key; }
    }

    nocache_headers();
    return new WP_REST_Response( array( 'ok' => true, 'taken' => $taken ), 200 );
  }

  /**
   * Create a stable, non-identifying key for a player from their email.
   */
  private function make_player_key( $email ) {
    $normalized = strtolower( trim( (string) $email ) );
    if ( $normalized === '' ) { return ''; }
    return substr( hash( 'sha256', $normalized ), 0, 12 );
  }

  /**
   * Stable SHA-256 hash of normalized email for cross-plugin linking.
   */
  private function make_email_hash( $email ) {
    $normalized = strtolower( trim( (string) $email ) );
    if ( $normalized === '' ) { return ''; }
    return hash( 'sha256', $normalized );
  }

  /**
   * Helper: difference from race start.
   */
  private function diff_from_race_start( DateTime $start, DateTime $target ) {
    $start_utc = clone $start;
    $start_utc->setTimezone( new DateTimeZone( 'UTC' ) );

    $target_utc = clone $target;
    $target_utc->setTimezone( new DateTimeZone( 'UTC' ) );

    $diff_sec = $target_utc->getTimestamp() - $start_utc->getTimestamp();
    if ( $diff_sec < 0 ) { $diff_sec = 0; }

    $total_minutes = floor( $diff_sec / 60 );
    $days = floor( $total_minutes / ( 60 * 24 ) );
    $hours = floor( ( $total_minutes - $days * 60 * 24 ) / 60 );
    $minutes = $total_minutes - $days * 60 * 24 - $hours * 60;

    return array( 'days' => $days, 'hours' => $hours, 'minutes' => $minutes );
  }

  /**
   * Get status icon map (sanitized).
   */
  private function get_status_icons() {
    $icons = get_option( self::OPTION_STATUS_ICONS, array() );
    if ( ! is_array( $icons ) ) { $icons = array(); }

    $out = array();
    foreach ( $icons as $k => $v ) {
      $key = strtolower( trim( (string) $k ) );
      $val = trim( (string) $v );
      if ( $key === '' ) { continue; }
      // allow empty string (meaning: no icon)
      if ( $val !== '' ) {
        $val = esc_url_raw( $val );
      }
      $out[ $key ] = $val;
    }
    return $out;
  }

  /**
   * Admin menu and pages.
   */
  public function register_admin_menu() {
    add_menu_page(
      'Arrival Game',
      'Arrival Game',
      'manage_options',
      'uag-arrival-game',
      array( $this, 'render_admin_guesses_page' ),
      'dashicons-location-alt',
      26
    );

    add_submenu_page(
      'uag-arrival-game',
      'Guesses',
      'Guesses',
      'manage_options',
      'uag-arrival-game',
      array( $this, 'render_admin_guesses_page' )
    );

    add_submenu_page(
      'uag-arrival-game',
      'Donor Statuses',
      'Donor Statuses',
      'manage_options',
      'uag-donor-statuses',
      array( $this, 'render_admin_donor_statuses_page' )
    );

    add_submenu_page(
      'uag-arrival-game',
      'Settings',
      'Settings',
      'manage_options',
      'uag-settings',
      array( $this, 'render_admin_settings_page' )
    );
  }

  /**
   * Admin: Guesses list + bulk delete + pagination (200 per page).
   */
  public function render_admin_guesses_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }

    global $wpdb;
    $table_guesses = $wpdb->prefix . 'uncharted_guesses';

    $per_page = 200;
    $paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
    $offset = ( $paged - 1 ) * $per_page;

    $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table_guesses" );
    $total_pages = max( 1, (int) ceil( $total / $per_page ) );

    $rows = $wpdb->get_results( $wpdb->prepare(
      "SELECT * FROM $table_guesses ORDER BY submitted_at DESC LIMIT %d OFFSET %d",
      $per_page,
      $offset
    ), ARRAY_A );

    echo '<div class="wrap"><h1>Arrival Game – Guesses</h1>';
    echo '<p>Showing <strong>' . esc_html( min( $total, $offset + $per_page ) ) . '</strong> of <strong>' . esc_html( $total ) . '</strong> total guesses (200 per page).</p>';

    // Pagination UI
    if ( $total_pages > 1 ) {
      $base_url = admin_url( 'admin.php?page=uag-arrival-game' );
      echo '<p style="margin:10px 0 14px;">';
      echo 'Page <strong>' . esc_html( $paged ) . '</strong> of <strong>' . esc_html( $total_pages ) . '</strong> &nbsp;';

      if ( $paged > 1 ) {
        $prev = add_query_arg( array( 'paged' => $paged - 1 ), $base_url );
        echo '<a class="button" href="' . esc_url( $prev ) . '">&larr; Prev</a> ';
      } else {
        echo '<span class="button disabled" style="opacity:.5; cursor:default;">&larr; Prev</span> ';
      }

      if ( $paged < $total_pages ) {
        $next = add_query_arg( array( 'paged' => $paged + 1 ), $base_url );
        echo '<a class="button" href="' . esc_url( $next ) . '">Next &rarr;</a>';
      } else {
        echo '<span class="button disabled" style="opacity:.5; cursor:default;">Next &rarr;</span>';
      }

      echo '</p>';
    }

    if ( empty( $rows ) ) {
      echo '<p>No guesses yet.</p></div>';
      return;
    }

    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'uag_delete_guesses', 'uag_delete_guesses_nonce' );
    echo '<input type="hidden" name="action" value="uag_delete_guesses" />';

    echo '<table class="widefat striped"><thead><tr>';
    echo '<td class="manage-column column-cb check-column"><input type="checkbox" onclick="jQuery(\'.uag-guess-checkbox\').prop(\'checked\', this.checked);" /></td>';
    echo '<th>ID</th><th>Name</th><th>Email</th><th>Guessed Arrival (UTC)</th><th>Submitted At (UTC)</th><th>IP</th><th>Keep in touch?</th>';
    echo '</tr></thead><tbody>';

    foreach ( $rows as $row ) {
      printf(
        '<tr>
          <th scope="row" class="check-column">
            <input type="checkbox" class="uag-guess-checkbox" name="guess_ids[]" value="%d" />
          </th>
          <td>%d</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
        </tr>',
        intval( $row['id'] ),
        intval( $row['id'] ),
        esc_html( $row['name'] ),
        esc_html( $row['email'] ),
        esc_html( $row['guessed_at'] ),
        esc_html( $row['submitted_at'] ),
        esc_html( $row['ip'] ),
        ! empty( $row['reminders_opt_in'] ) ? 'Yes' : 'No'
      );
    }

    echo '</tbody></table>';
    echo '<p><input type="submit" class="button button-secondary" value="Delete Selected" onclick="return confirm(\'Delete selected guesses? This cannot be undone.\');" /></p>';
    echo '</form></div>';
  }

  /**
   * Admin POST: bulk delete guesses.
   */
  public function handle_admin_delete_guesses() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Not allowed.' ); }
    if ( ! isset( $_POST['uag_delete_guesses_nonce'] ) || ! wp_verify_nonce( $_POST['uag_delete_guesses_nonce'], 'uag_delete_guesses' ) ) {
      wp_die( 'Nonce check failed.' );
    }

    $ids = isset( $_POST['guess_ids'] ) ? (array) $_POST['guess_ids'] : array();
    $ids = array_map( 'absint', $ids );
    $ids = array_filter( $ids );

    if ( $ids ) {
      global $wpdb;
      $table_guesses = $wpdb->prefix . 'uncharted_guesses';
      $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
      $wpdb->query( $wpdb->prepare( "DELETE FROM $table_guesses WHERE id IN ($placeholders)", $ids ) );
    }

    wp_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=uag-arrival-game' ) );
    exit;
  }

  /**
   * Admin: Donor statuses + Status Icons editor + bulk delete.
   */
  public function render_admin_donor_statuses_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }

    global $wpdb;
    $table_donors = $wpdb->prefix . 'uncharted_donors';

    // Handle donor add/update
    if ( isset( $_POST['uag_donor_nonce'] ) && wp_verify_nonce( $_POST['uag_donor_nonce'], 'uag_save_donor' ) ) {
      $email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
      $status = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '';
      $notes  = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';

      if ( ! empty( $email ) && is_email( $email ) && ! empty( $status ) ) {
        $existing_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table_donors WHERE email = %s", $email ) );
        $data = array(
          'email'      => $email,
          'status'     => $status,
          'notes'      => $notes,
          'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        );

        if ( $existing_id ) {
          $wpdb->update( $table_donors, $data, array( 'id' => $existing_id ), array( '%s','%s','%s','%s' ), array( '%d' ) );
        } else {
          $wpdb->insert( $table_donors, $data, array( '%s','%s','%s','%s' ) );
        }
        echo '<div class="updated"><p>Donor status saved.</p></div>';
      } else {
        echo '<div class="error"><p>Please enter a valid email and status.</p></div>';
      }
    }

    // Handle status icon save
    if ( isset( $_POST['uag_icons_nonce'] ) && wp_verify_nonce( $_POST['uag_icons_nonce'], 'uag_save_icons' ) ) {
      $incoming = isset( $_POST['icons'] ) ? (array) $_POST['icons'] : array();
      $current = $this->get_status_icons();

      // merge known keys + any provided keys
      $merged = is_array( $current ) ? $current : array();
      foreach ( $incoming as $k => $v ) {
        $key = strtolower( trim( (string) $k ) );
        $val = trim( (string) wp_unslash( $v ) );

        if ( $key === '' ) { continue; }
        if ( $val !== '' ) { $val = esc_url_raw( $val ); }

        $merged[ $key ] = $val;
      }

      update_option( self::OPTION_STATUS_ICONS, $merged );
      echo '<div class="updated"><p>Status icons saved.</p></div>';
    }

    $icons = $this->get_status_icons();

    // Fetch donors
    $rows = $wpdb->get_results( "SELECT * FROM $table_donors ORDER BY updated_at DESC LIMIT 200", ARRAY_A );

    echo '<div class="wrap"><h1>Arrival Game – Donor Statuses</h1>';
    echo '<p>Map donor emails to tiers. Status keywords (recommended): <strong>ambassador</strong>, <strong>hero</strong>, <strong>legend</strong>, <strong>crew</strong>.</p>';

    // Status Icons editor
    echo '<hr style="margin:18px 0;">';
    echo '<h2>Status Icons</h2>';
    echo '<p>These URLs control the icon shown next to names in the public “Latest Guesses” list.</p>';

    echo '<form method="post">';
    wp_nonce_field( 'uag_save_icons', 'uag_icons_nonce' );

    echo '<table class="form-table">';
    $fields = array(
      'ambassador' => 'Ambassador ($100–$499)',
      'hero'       => 'Hero ($500–$999)',
      'legend'     => 'Legend ($1000+)',
      'crew'       => 'Crew',
      // legacy keys
      'gold'       => 'Legacy: gold',
      'silver'     => 'Legacy: silver',
      'bronze'     => 'Legacy: bronze',
      'lotto'      => 'Legacy: lotto (not used now)',
    );

    foreach ( $fields as $key => $label ) {
      $val = isset( $icons[ $key ] ) ? $icons[ $key ] : '';
      echo '<tr>';
      echo '<th scope="row"><label for="uag_icon_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th>';
      echo '<td>';
      echo '<input name="icons[' . esc_attr( $key ) . ']" id="uag_icon_' . esc_attr( $key ) . '" type="url" class="regular-text" value="' . esc_attr( $val ) . '" placeholder="https://...">';
      if ( ! empty( $val ) ) {
        echo '<div style="margin-top:8px; display:flex; align-items:center; gap:10px;">';
        echo '<img src="' . esc_url( $val ) . '" alt="" style="width:22px; height:22px; object-fit:contain; border:1px solid #ddd; border-radius:6px; padding:2px; background:#fff;">';
        echo '<code style="opacity:.8;">' . esc_html( $key ) . '</code>';
        echo '</div>';
      }
      echo '</td>';
      echo '</tr>';
    }
    echo '</table>';
    submit_button( 'Save Status Icons' );
    echo '</form>';

    // Donor mapping form
    echo '<hr style="margin:18px 0;">';
    echo '<h2>Add / Update Donor</h2>';
    echo '<form method="post">';
    wp_nonce_field( 'uag_save_donor', 'uag_donor_nonce' );
    echo '<table class="form-table"><tr>';
    echo '<th scope="row"><label for="uag_email">Email</label></th>';
    echo '<td><input name="email" id="uag_email" type="email" class="regular-text" required></td>';
    echo '</tr><tr>';
    echo '<th scope="row"><label for="uag_status">Status / Title</label></th>';
    echo '<td><input name="status" id="uag_status" type="text" class="regular-text" placeholder="ambassador, hero, legend, crew" required></td>';
    echo '</tr><tr>';
    echo '<th scope="row"><label for="uag_notes">Notes</label></th>';
    echo '<td><textarea name="notes" id="uag_notes" class="large-text" rows="3"></textarea></td>';
    echo '</tr></table>';
    submit_button( 'Save Donor Status' );
    echo '</form>';

    echo '<h2>Existing Donors (latest 200)</h2>';

    if ( empty( $rows ) ) {
      echo '<p>No donors defined yet.</p></div>';
      return;
    }

    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'uag_delete_donors', 'uag_delete_donors_nonce' );
    echo '<input type="hidden" name="action" value="uag_delete_donors" />';

    echo '<table class="widefat striped"><thead><tr>';
    echo '<td class="manage-column column-cb check-column"><input type="checkbox" onclick="jQuery(\'.uag-donor-checkbox\').prop(\'checked\', this.checked);" /></td>';
    echo '<th>ID</th><th>Email</th><th>Status</th><th>Notes</th><th>Updated At (UTC)</th>';
    echo '</tr></thead><tbody>';

    foreach ( $rows as $row ) {
      printf(
        '<tr>
          <th scope="row" class="check-column">
            <input type="checkbox" class="uag-donor-checkbox" name="donor_ids[]" value="%d" />
          </th>
          <td>%d</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
          <td>%s</td>
        </tr>',
        intval( $row['id'] ),
        intval( $row['id'] ),
        esc_html( $row['email'] ),
        esc_html( $row['status'] ),
        nl2br( esc_html( $row['notes'] ) ),
        esc_html( $row['updated_at'] )
      );
    }

    echo '</tbody></table>';
    echo '<p><input type="submit" class="button button-secondary" value="Delete Selected" onclick="return confirm(\'Delete selected donor records? This cannot be undone.\');" /></p>';
    echo '</form></div>';
  }

  /**
   * Admin POST: bulk delete donors.
   */
  public function handle_admin_delete_donors() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Not allowed.' ); }
    if ( ! isset( $_POST['uag_delete_donors_nonce'] ) || ! wp_verify_nonce( $_POST['uag_delete_donors_nonce'], 'uag_delete_donors' ) ) {
      wp_die( 'Nonce check failed.' );
    }

    $ids = isset( $_POST['donor_ids'] ) ? (array) $_POST['donor_ids'] : array();
    $ids = array_map( 'absint', $ids );
    $ids = array_filter( $ids );

    if ( $ids ) {
      global $wpdb;
      $table_donors = $wpdb->prefix . 'uncharted_donors';
      $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
      $wpdb->query( $wpdb->prepare( "DELETE FROM $table_donors WHERE id IN ($placeholders)", $ids ) );
    }

    wp_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=uag-donor-statuses' ) );
    exit;
  }

  /**
   * Admin: Settings (race start + total raised).
   */
  public function render_admin_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }

    if ( isset( $_POST['uag_settings_nonce'] ) && wp_verify_nonce( $_POST['uag_settings_nonce'], 'uag_save_settings' ) ) {
      $total_raised = isset( $_POST['total_raised'] ) ? floatval( wp_unslash( $_POST['total_raised'] ) ) : 0;
      $race_start   = isset( $_POST['race_start'] ) ? sanitize_text_field( wp_unslash( $_POST['race_start'] ) ) : '';

      update_option( self::OPTION_TOTAL_RAISED, $total_raised );
      if ( ! empty( $race_start ) ) { update_option( self::OPTION_RACE_START, $race_start ); }

      echo '<div class="updated"><p>Settings saved.</p></div>';
    }

    $total_raised = get_option( self::OPTION_TOTAL_RAISED, 0 );
    $race_start   = get_option( self::OPTION_RACE_START, self::DEFAULT_RACE_START_ISO );

    echo '<div class="wrap"><h1>Arrival Game – Settings</h1>';
    echo '<form method="post">';
    wp_nonce_field( 'uag_save_settings', 'uag_settings_nonce' );
    echo '<table class="form-table">';
    echo '<tr><th scope="row"><label for="uag_total_raised">Total Raised for Guess Game (USD)</label></th>';
    echo '<td><input name="total_raised" id="uag_total_raised" type="number" step="0.01" class="regular-text" value="' . esc_attr( $total_raised ) . '">';
    echo '<p class="description">This value feeds the milestone timeline on the public page.</p></td></tr>';
    echo '<tr><th scope="row"><label for="uag_race_start">Race Start (ISO 8601)</label></th>';
    echo '<td><input name="race_start" id="uag_race_start" type="text" class="regular-text" value="' . esc_attr( $race_start ) . '">';
    echo '<p class="description">e.g. ' . esc_html( self::DEFAULT_RACE_START_ISO ) . '. Used for diff text and the 0–120 day window.</p></td></tr>';
    echo '</table>';
    submit_button( 'Save Settings' );
    echo '</form></div>';
  }
}

Uncharted_Arrival_Game::instance();
