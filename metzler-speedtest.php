<?php
/**
 * Plugin Name: Metzler Server Bandwidth Tester
 * Plugin URI: https://metzler-webseiten.de/
 * Description: Misst die tatsächliche Upload- & Download-Bandbreite des Servers (in Mbit/s) über das Cloudflare-Netzwerk und loggt die Ergebnisse.
 * Version: 1.0.1
 * Author: Tiziano Santo Metzler
 * Text Domain: metzler-bandwidth
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Metzler_Bandwidth_Tester {

    private $table_name;
    private $option_name = 'metzler_bandwidth_interval';
    private $cron_hook   = 'metzler_run_bandwidth_cron';

    private $dl_sources = [
        'http://sbg.proof.ovh.net/files/100Mb.dat',
    ];

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'metzler_bandwidth_logs';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

        add_filter( 'cron_schedules',                       array( $this, 'add_custom_cron_intervals' ) );
        add_action( $this->cron_hook,                       array( $this, 'run_speedtest' ) );
        add_action( 'admin_menu',                           array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init',                           array( $this, 'register_settings' ) );
        add_action( 'wp_ajax_metzler_manual_speedtest',     array( $this, 'ajax_run_manual_test' ) );
        add_action( 'update_option_' . $this->option_name, array( $this, 'reschedule_cron' ), 10, 2 );
    }

    // -------------------------------------------------------------------------
    // Aktivierung / Deaktivierung
    // -------------------------------------------------------------------------

    public function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $this->table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            tested_at datetime NOT NULL,
            dl_mbps float NOT NULL,
            ul_mbps float NOT NULL,
            PRIMARY KEY  (id)
        ) $charset_collate;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        if ( ! get_option( $this->option_name ) ) {
            update_option( $this->option_name, 'twicedaily' );
        }
        $this->schedule_cron();
    }

    public function deactivate() {
        wp_clear_scheduled_hook( $this->cron_hook );
    }

    // -------------------------------------------------------------------------
    // Cron
    // -------------------------------------------------------------------------

    public function add_custom_cron_intervals( $schedules ) {
        $schedules['six_hours'] = array(
            'interval' => 6 * HOUR_IN_SECONDS,
            'display'  => esc_html__( 'Alle 6 Stunden', 'metzler-bandwidth' ),
        );
        return $schedules;
    }

    private function schedule_cron() {
        wp_clear_scheduled_hook( $this->cron_hook );
        $interval = get_option( $this->option_name, 'twicedaily' );
        wp_schedule_event( time(), $interval, $this->cron_hook );
    }

    public function reschedule_cron( $old_value, $new_value ) {
        if ( $old_value !== $new_value ) {
            $this->schedule_cron();
        }
    }

    // -------------------------------------------------------------------------
    // AJAX
    // -------------------------------------------------------------------------

    public function ajax_run_manual_test() {
        check_ajax_referer( 'metzler_speedtest_nonce', 'nonce' );
        
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Keine Berechtigung für diesen Vorgang.' ) );
        }

        @set_time_limit( 150 );
        $result = $this->run_speedtest();
        if ( $result['success'] ) {
            wp_send_json_success( array(
                'dl'   => $result['dl_mbps'],
                'ul'   => $result['ul_mbps'],
                'diag' => $result['diag'],
            ));
        } else {
            wp_send_json_error( array(
                'message' => $result['error'],
                'diag'    => $result['diag'],
            ));
        }
    }

    // -------------------------------------------------------------------------
    // Download-Hilfsfunktion
    // -------------------------------------------------------------------------

private function measure_download(): array {
        foreach ( $this->dl_sources as $url ) {
            $ch = curl_init( $url );

            $fp = @fopen('/dev/null', 'w');
            if ( ! $fp ) {
                // Fallback, falls /dev/null (z.B. unter Windows) nicht existiert
                $fp = @fopen('php://temp', 'w'); 
            }

            curl_setopt_array( $ch, [
                CURLOPT_FILE           => $fp,
                CURLOPT_TIMEOUT        => 120,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_ENCODING       => 'identity',
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; SpeedTest/1.5)',
            ]);

            $start   = microtime( true );
            $ok      = curl_exec( $ch );
            $elapsed = microtime( true ) - $start;

            $errno  = curl_errno( $ch );
            $errmsg = curl_error( $ch );
            $http   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
            
            // Kompatibilität: Holt die korrekte Download-Größe für die Berechnung
            $sizeDl = defined('CURLINFO_SIZE_DOWNLOAD_T') 
                        ? curl_getinfo( $ch, CURLINFO_SIZE_DOWNLOAD_T ) 
                        : curl_getinfo( $ch, CURLINFO_SIZE_DOWNLOAD );
            
            curl_close( $ch );
            
            if ( is_resource( $fp ) ) {
                fclose( $fp );
            }

            $bytes = (int) $sizeDl;

            $diag = sprintf(
                'URL: %s | HTTP: %d | Bytes: %s | Zeit: %.3fs | cURL-Err: %s',
                $url, $http, number_format( $bytes, 0, ',', '.' ), $elapsed,
                $errno ? "#$errno $errmsg" : 'keine'
            );

            if ( $ok !== false && ! $errno && $http === 200 && $bytes > 0 && $elapsed > 0 ) {
                $mbps = ( $bytes * 8 ) / $elapsed / 1_000_000;
                return [ 'mbps' => $mbps, 'diag' => $diag, 'source' => $url ];
            }
        }

        return [ 'mbps' => 0, 'diag' => 'Alle Download-Quellen fehlgeschlagen: ' . ($diag ?? ''), 'source' => '' ];
    }

    // -------------------------------------------------------------------------
    // Speedtest
    // -------------------------------------------------------------------------

    public function run_speedtest() {
        global $wpdb;

        // ── Download ─────────────────────────────────────────────────────────
        $dl      = $this->measure_download();
        $dl_mbps = $dl['mbps'];
        $diag    = [ 'dl' => $dl['diag'] ];

        $ul_mbps    = 0.0;
        $ul_payload = str_repeat( '0', 2097152 );
        $ch_ul      = curl_init( 'https://speed.cloudflare.com/__up' );
        curl_setopt_array( $ch_ul, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $ul_payload,
            CURLOPT_HTTPHEADER     => [ 
                'Content-Type: multipart/form-data'
            ],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        ]);

        $start_ul   = microtime( true );
        curl_exec( $ch_ul );
        $elapsed_ul = microtime( true ) - $start_ul;

        $errno_ul  = curl_errno( $ch_ul );
        $errmsg_ul = curl_error( $ch_ul );
        $http_ul   = curl_getinfo( $ch_ul, CURLINFO_HTTP_CODE );
        curl_close( $ch_ul );

        if ( ! $errno_ul && $http_ul === 200 && $elapsed_ul > 0 ) {
            // 2MB Upload in Mbit/s umrechnen: (2 * 8) / Zeit in Sekunden / 1.000.000
            $ul_mbps = ( strlen( $ul_payload ) * 8 ) / $elapsed_ul / 1_000_000;
        }

        $diag['ul'] = sprintf(
            'HTTP: %d | Zeit: %.3fs | cURL-Err: %s',
            $http_ul, $elapsed_ul,
            $errno_ul ? "#$errno_ul $errmsg_ul" : 'keine'
        );

        // ── Speichern ─────────────────────────────────────────────────────────
        if ( $dl_mbps > 0 || $ul_mbps > 0 ) {
            $wpdb->insert( $this->table_name, [
                'tested_at' => current_time( 'mysql' ),
                'dl_mbps'   => round( $dl_mbps, 2 ),
                'ul_mbps'   => round( $ul_mbps, 2 ),
            ]);
            return [
                'success' => true,
                'dl_mbps' => round( $dl_mbps, 2 ),
                'ul_mbps' => round( $ul_mbps, 2 ),
                'diag'    => $diag,
            ];
        }

        return [
            'success' => false,
            'error'   => 'DL und UL beide 0.',
            'diag'    => $diag,
        ];
    }

    // -------------------------------------------------------------------------
    // Admin-UI
    // -------------------------------------------------------------------------

    public function add_admin_menu() {
        add_menu_page(
            'Server Bandbreite',
            'Bandbreite',
            'manage_options',
            'metzler-bandwidth',
            array( $this, 'render_admin_page' ),
            'dashicons-performance',
            80
        );
    }

    public function register_settings() {
        register_setting( 'metzler_bandwidth_settings', $this->option_name );
    }

    public function render_admin_page() {
        global $wpdb;

        $avg_dl      = $wpdb->get_var( "SELECT AVG(dl_mbps) FROM $this->table_name WHERE dl_mbps > 0" );
        $avg_ul      = $wpdb->get_var( "SELECT AVG(ul_mbps) FROM $this->table_name WHERE ul_mbps > 0" );
        $total_tests = $wpdb->get_var( "SELECT COUNT(id) FROM $this->table_name" );
        $logs        = $wpdb->get_results( "SELECT * FROM $this->table_name ORDER BY tested_at DESC LIMIT 50" );
        ?>

        <style>
            .metzler-container { display: flex; flex-wrap: wrap; gap: 20px; margin-top: 20px; align-items: flex-start; }
            .metzler-column-sidebar { flex: 0 0 300px; }
            .metzler-column-main { flex: 1; min-width: 400px; }

            .metzler-card { background: #fff; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); margin-bottom: 20px; }
            .metzler-card-header { padding: 12px 15px; border-bottom: 1px solid #ccd0d4; margin: 0; display: flex; align-items: center; gap: 10px; font-weight: 600; font-size: 14px; background: #f6f7f7; }
            .metzler-card-content { padding: 15px; }

            .metzler-stat { margin-bottom: 15px; }
            .metzler-stat-val { font-size: 22px; font-weight: bold; display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
            .dl-color { color: #2271b1; }
            .ul-color { color: #00a32a; }

            #test-feedback { display: none; margin-top: 15px; padding: 10px; border-radius: 4px; font-size: 13px; word-break: break-word; }
            .metzler-notice-info    { background: #f0f6fb; border-left: 4px solid #2271b1; color: #1d2327; }
            .metzler-notice-success { background: #f0fcf5; border-left: 4px solid #00a32a; color: #1d2327; }
            .metzler-notice-error   { background: #fcf0f1; border-left: 4px solid #d63638; color: #1d2327; }

            .metzler-diag { margin-top: 10px; padding: 8px; background: #f6f7f7; border: 1px solid #ddd; border-radius: 3px; font-family: monospace; font-size: 11px; color: #555; display: none; word-break: break-all; }

            @media (max-width: 782px) {
                .metzler-column-sidebar, .metzler-column-main { flex: 1 1 100%; }
            }
        </style>

        <div class="wrap">
            <h1>Metzler-Webseiten.de | Bandbreiten Tester</h1>

            <div class="metzler-container">
                <div class="metzler-column-sidebar">

                    <div class="metzler-card">
                        <div class="metzler-card-header">
                            <span class="dashicons dashicons-controls-play"></span> Händischer Test
                        </div>
                        <div class="metzler-card-content" style="text-align:center;">
                            <p class="description">100&thinsp;MB Download &amp; 2&thinsp;MB Upload</p>
                            <button id="run-manual-test" class="button button-primary button-hero">Jetzt testen</button>
                            <div id="test-spinner-wrap" style="height:30px; margin-top:10px;">
                                <span id="test-spinner" class="spinner" style="float:none;"></span>
                            </div>
                            <div id="test-feedback"></div>
                            <div id="test-diag" class="metzler-diag"></div>
                        </div>
                    </div>

                    <div class="metzler-card">
                        <div class="metzler-card-header">
                            <span class="dashicons dashicons-clock"></span> Auto-Intervall
                        </div>
                        <div class="metzler-card-content">
                            <form method="post" action="options.php">
                                <?php settings_fields( 'metzler_bandwidth_settings' ); ?>
                                <select name="<?php echo esc_attr( $this->option_name ); ?>" style="width:100%; margin-bottom:10px;">
                                    <option value="hourly"     <?php selected( get_option( $this->option_name ), 'hourly'     ); ?>>Stündlich</option>
                                    <option value="six_hours"  <?php selected( get_option( $this->option_name ), 'six_hours'  ); ?>>Alle 6 Stunden</option>
                                    <option value="twicedaily" <?php selected( get_option( $this->option_name ), 'twicedaily' ); ?>>Zweimal täglich</option>
                                    <option value="daily"      <?php selected( get_option( $this->option_name ), 'daily'      ); ?>>Täglich</option>
                                </select>
                                <?php submit_button( 'Speichern', 'secondary', 'submit', false ); ?>
                            </form>
                        </div>
                    </div>

                    <div class="metzler-card">
                        <div class="metzler-card-header">
                            <span class="dashicons dashicons-chart-area"></span> Durchschnitt
                        </div>
                        <div class="metzler-card-content">
                            <div class="metzler-stat">
                                <div class="metzler-stat-val dl-color">
                                    <span class="dashicons dashicons-download"></span>
                                    <?php echo number_format( (float) $avg_dl, 2, ',', '.' ); ?>
                                    <small style="font-size:12px;">Mbit/s</small>
                                </div>
                                <div class="description">Ø Download</div>
                            </div>
                            <div class="metzler-stat">
                                <div class="metzler-stat-val ul-color">
                                    <span class="dashicons dashicons-upload"></span>
                                    <?php echo number_format( (float) $avg_ul, 2, ',', '.' ); ?>
                                    <small style="font-size:12px;">Mbit/s</small>
                                </div>
                                <div class="description">Ø Upload</div>
                            </div>
                            <hr style="border:0; border-top:1px solid #eee; margin:15px 0;">
                            <div class="description">Tests gesamt: <?php echo (int) $total_tests; ?></div>
                        </div>
                    </div>

                </div>

                <div class="metzler-column-main">
                    <div class="metzler-card">
                        <div class="metzler-card-header">
                            <span class="dashicons dashicons-list-view"></span> Die letzten 50 Messungen
                        </div>
                        <div class="metzler-card-content" style="padding:0;">
                            <table class="wp-list-table widefat fixed striped" style="border:none;">
                                <thead>
                                    <tr>
                                        <th>Datum &amp; Uhrzeit</th>
                                        <th>Download</th>
                                        <th>Upload</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ( $logs ) : foreach ( $logs as $log ) : ?>
                                        <tr>
                                            <td><?php echo esc_html( date_i18n(
                                                get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
                                                strtotime( $log->tested_at )
                                            ) ); ?></td>
                                            <td class="dl-color"><strong>⬇ <?php echo number_format( $log->dl_mbps, 2, ',', '.' ); ?> Mbit/s</strong></td>
                                            <td class="ul-color"><strong>⬆ <?php echo number_format( $log->ul_mbps, 2, ',', '.' ); ?> Mbit/s</strong></td>
                                        </tr>
                                    <?php endforeach; else : ?>
                                        <tr><td colspan="3">Noch keine Messungen vorhanden.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#run-manual-test').on('click', function() {
                var $btn     = $(this),
                    $spinner = $('#test-spinner'),
                    $fb      = $('#test-feedback'),
                    $diag    = $('#test-diag');

                $btn.prop('disabled', true);
                $spinner.addClass('is-active');
                $diag.hide().text('');
                $fb.removeClass('metzler-notice-success metzler-notice-error')
                   .addClass('metzler-notice-info')
                   .text('Test läuft – 100 MB Download & 2 MB Upload werden gemessen, bitte warten...')
                   .fadeIn();

                $.ajax({
                    url:     ajaxurl,
                    method:  'POST',
                    timeout: 160000,
                    data: {
                        action: 'metzler_manual_speedtest',
                        nonce:  '<?php echo wp_create_nonce( 'metzler_speedtest_nonce' ); ?>'
                    },
                    success: function(raw) {
                        $btn.prop('disabled', false);
                        $spinner.removeClass('is-active');

                        var r;
                        try {
                            r = (typeof raw === 'object' && raw !== null) ? raw : JSON.parse(raw);
                        } catch(e) {
                            var txt = String(raw).trim();
                            var errMsg = (txt === '-1' || txt === '0')
                                ? 'Sicherheitsfehler – bitte Seite neu laden und erneut versuchen.'
                                : 'Ungültige Server-Antwort. Bitte Seite neu laden. (' + txt.substring(0, 120) + ')';
                            $fb.removeClass('metzler-notice-info')
                               .addClass('metzler-notice-error')
                               .text(errMsg);
                            return;
                        }

                        var d = r.data || {};

                        if (d.diag) {
                            var diagText = '';
                            if (d.diag.dl) diagText += '⬇ ' + d.diag.dl + '\n';
                            if (d.diag.ul) diagText += '⬆ ' + d.diag.ul;
                            $diag.text(diagText).show();
                        }

                        if (r.success) {
                            var msg = '⬇ ' + parseFloat(d.dl).toLocaleString('de-DE', {minimumFractionDigits:2}) + ' Mbit/s';
                                msg += '  ⬆ ' + parseFloat(d.ul).toLocaleString('de-DE', {minimumFractionDigits:2}) + ' Mbit/s';
                            $fb.removeClass('metzler-notice-info')
                               .addClass('metzler-notice-success')
                               .text(msg + ' – Seite lädt neu...');
                            setTimeout(function() { location.reload(); }, 2500);
                        } else {
                            $fb.removeClass('metzler-notice-info')
                               .addClass('metzler-notice-error')
                               .text('Fehler: ' + (d.message || 'Unbekannt'));
                        }
                    },
                    error: function(xhr, status) {
                        var msg = (status === 'timeout')
                            ? 'Zeitüberschreitung – Test läuft noch im Hintergrund, bitte Seite neu laden.'
                            : 'Verbindungsfehler (HTTP ' + xhr.status + ').';
                        $fb.removeClass('metzler-notice-info')
                           .addClass('metzler-notice-error').text(msg);
                        $btn.prop('disabled', false);
                        $spinner.removeClass('is-active');
                    }
                });
            });
        });
        </script>
        <?php
    }
}

new Metzler_Bandwidth_Tester();