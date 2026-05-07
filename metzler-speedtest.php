<?php
/**
 * Plugin Name: Metzler Server Bandwidth Tester
 * Plugin URI: https://metzler-webseiten.de/
 * Description: Misst die tatsächliche Upload- & Download-Bandbreite des Servers (in Mbit/s) über das Cloudflare-Netzwerk und loggt die Ergebnisse.
 * Version: 1.0.0
 * Author: Tiziano Santo Metzler
 * Text Domain: metzler-bandwidth
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Metzler_Bandwidth_Tester {

    private $table_name;
    private $option_name = 'metzler_bandwidth_interval';
    private $cron_hook = 'metzler_run_bandwidth_cron';

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'metzler_bandwidth_logs';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

        add_filter( 'cron_schedules', array( $this, 'add_custom_cron_intervals' ) );
        add_action( $this->cron_hook, array( $this, 'run_speedtest' ) );
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'wp_ajax_metzler_manual_speedtest', array( $this, 'ajax_run_manual_test' ) );
        add_action( 'update_option_' . $this->option_name, array( $this, 'reschedule_cron' ), 10, 2 );
    }

    public function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $this->table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            tested_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            dl_mbps float NOT NULL,
            ul_mbps float NOT NULL,
            PRIMARY KEY  (id)
        ) $charset_collate;";
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
        if ( ! get_option( $this->option_name ) ) {
            update_option( $this->option_name, 'twicedaily' );
        }
        $this->schedule_cron();
    }

    public function deactivate() {
        wp_clear_scheduled_hook( $this->cron_hook );
    }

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

    public function ajax_run_manual_test() {
        check_ajax_referer( 'metzler_speedtest_nonce', 'nonce' );
        @set_time_limit( 120 );
        $result = $this->run_speedtest();
        if ( $result['success'] ) {
            wp_send_json_success();
        } else {
            wp_send_json_error( array( 'message' => $result['error'] ) );
        }
    }

public function run_speedtest() {
        global $wpdb;
        $dl_mbps = 0; $ul_mbps = 0;

        $ch_dl = curl_init('https://speed.cloudflare.com/__down?bytes=10485760'); // 10 MB
        curl_setopt($ch_dl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_dl, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch_dl, CURLOPT_SSL_VERIFYPEER, false);
        curl_exec($ch_dl);
        
        if (!curl_errno($ch_dl)) {
            $dl_speed_bytes = curl_getinfo($ch_dl, CURLINFO_SPEED_DOWNLOAD);
            if ($dl_speed_bytes > 0) {
                $dl_mbps = ($dl_speed_bytes * 8) / 1000000;
            }
        }
        curl_close($ch_dl);

        $ul_payload = str_repeat('0', 5242880); // 5 MB
        $ch_ul = curl_init('https://speed.cloudflare.com/__up');
        curl_setopt($ch_ul, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_ul, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch_ul, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch_ul, CURLOPT_POST, true);
        curl_setopt($ch_ul, CURLOPT_POSTFIELDS, $ul_payload);
        curl_exec($ch_ul);

        if (!curl_errno($ch_ul)) {
            $ul_speed_bytes = curl_getinfo($ch_ul, CURLINFO_SPEED_UPLOAD);
            if ($ul_speed_bytes > 0) {
                $ul_mbps = ($ul_speed_bytes * 8) / 1000000;
            }
        }
        curl_close($ch_ul);

        if ( $dl_mbps > 0 || $ul_mbps > 0 ) {
            $wpdb->insert( $this->table_name, array( 
                'tested_at' => current_time( 'mysql' ), 
                'dl_mbps' => round( $dl_mbps, 2 ), 
                'ul_mbps' => round( $ul_mbps, 2 ) 
            ));
            return array( 'success' => true );
        }
        return array( 'success' => false, 'error' => 'Messung fehlgeschlagen. Bitte cURL-Fehler prüfen.' );
    }

    public function add_admin_menu() {
        add_menu_page( 'Server Bandbreite', 'Bandbreite', 'manage_options', 'metzler-bandwidth', array( $this, 'render_admin_page' ), 'dashicons-performance', 80 );
    }

    public function register_settings() {
        register_setting( 'metzler_bandwidth_settings', $this->option_name );
    }

    public function render_admin_page() {
        global $wpdb;
        $avg_dl = $wpdb->get_var( "SELECT AVG(dl_mbps) FROM $this->table_name WHERE dl_mbps > 0" );
        $avg_ul = $wpdb->get_var( "SELECT AVG(ul_mbps) FROM $this->table_name WHERE ul_mbps > 0" );
        $total_tests = $wpdb->get_var( "SELECT COUNT(id) FROM $this->table_name" );
        $logs = $wpdb->get_results( "SELECT * FROM $this->table_name ORDER BY tested_at DESC LIMIT 50" );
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
            
            #test-feedback { display: none; margin-top: 15px; padding: 10px; border-radius: 4px; font-size: 13px; }
            .metzler-notice-info { background: #f0f6fb; border-left: 4px solid #2271b1; color: #1d2327; }
            .metzler-notice-success { background: #f0fcf5; border-left: 4px solid #00a32a; color: #1d2327; }

            @media (max-width: 782px) {
                .metzler-column-sidebar, .metzler-column-main { flex: 1 1 100%; }
            }
        </style>

        <div class="wrap">
            <h1>Metzler-Webseiten.de | Bandbreiten Tester</h1>
            
            <div class="metzler-container">
                <div class="metzler-column-sidebar">
                    
                    <div class="metzler-card">
                        <div class="metzler-card-header"><span class="dashicons dashicons-controls-play"></span> Händischer Test</div>
                        <div class="metzler-card-content" style="text-align:center;">
                            <p class="description">Test startet 10MB Download & 5MB Upload.</p>
                            <button id="run-manual-test" class="button button-primary button-hero">Jetzt testen</button>
                            <div id="test-spinner-wrap" style="height: 30px; margin-top:10px;">
                                <span id="test-spinner" class="spinner" style="float:none;"></span>
                            </div>
                            <div id="test-feedback"></div>
                        </div>
                    </div>

                    <div class="metzler-card">
                        <div class="metzler-card-header"><span class="dashicons dashicons-clock"></span> Auto-Intervall</div>
                        <div class="metzler-card-content">
                            <form method="post" action="options.php">
                                <?php settings_fields( 'metzler_bandwidth_settings' ); ?>
                                <select name="<?php echo esc_attr( $this->option_name ); ?>" style="width:100%; margin-bottom:10px;">
                                    <option value="hourly" <?php selected( get_option( $this->option_name ), 'hourly' ); ?>>Stündlich</option>
                                    <option value="six_hours" <?php selected( get_option( $this->option_name ), 'six_hours' ); ?>>Alle 6 Stunden</option>
                                    <option value="twicedaily" <?php selected( get_option( $this->option_name ), 'twicedaily' ); ?>>Zweimal täglich</option>
                                    <option value="daily" <?php selected( get_option( $this->option_name ), 'daily' ); ?>>Täglich</option>
                                </select>
                                <?php submit_button('Speichern', 'secondary', 'submit', false); ?>
                            </form>
                        </div>
                    </div>

                    <div class="metzler-card">
                        <div class="metzler-card-header"><span class="dashicons dashicons-chart-area"></span> Durchschnitt</div>
                        <div class="metzler-card-content">
                            <div class="metzler-stat">
                                <div class="metzler-stat-val dl-color"><span class="dashicons dashicons-download"></span> <?php echo number_format($avg_dl, 2, ',', '.'); ?> <small style="font-size:12px;">Mbit/s</small></div>
                                <div class="description">Ø Download</div>
                            </div>
                            <div class="metzler-stat">
                                <div class="metzler-stat-val ul-color"><span class="dashicons dashicons-upload"></span> <?php echo number_format($avg_ul, 2, ',', '.'); ?> <small style="font-size:12px;">Mbit/s</small></div>
                                <div class="description">Ø Upload</div>
                            </div>
                            <hr style="border:0; border-top:1px solid #eee; margin:15px 0;">
                            <div class="description">Tests gesamt: <?php echo $total_tests; ?></div>
                        </div>
                    </div>

                </div>

                <div class="metzler-column-main">
                    <div class="metzler-card">
                        <div class="metzler-card-header"><span class="dashicons dashicons-list-view"></span> Die letzten 50 Messungen</div>
                        <div class="metzler-card-content" style="padding:0;">
                            <table class="wp-list-table widefat fixed striped" style="border:none;">
                                <thead>
                                    <tr>
                                        <th>Datum & Uhrzeit</th>
                                        <th>Download</th>
                                        <th>Upload</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($logs) : foreach ($logs as $log) : ?>
                                        <tr>
                                            <td><?php echo date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($log->tested_at)); ?></td>
                                            <td class="dl-color"><strong>⬇ <?php echo number_format($log->dl_mbps, 2, ',', '.'); ?></strong></td>
                                            <td class="ul-color"><strong>⬆ <?php echo number_format($log->ul_mbps, 2, ',', '.'); ?></strong></td>
                                        </tr>
                                    <?php endforeach; else : ?>
                                        <tr><td colspan="3">Keine Daten.</td></tr>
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
                    var $btn = $(this), $spinner = $('#test-spinner'), $fb = $('#test-feedback');
                    $btn.prop('disabled', true); $spinner.addClass('is-active');
                    $fb.removeClass('metzler-notice-success').addClass('metzler-notice-info').text('Test läuft...').fadeIn();

                    $.post(ajaxurl, {
                        action: 'metzler_manual_speedtest',
                        nonce: '<?php echo wp_create_nonce("metzler_speedtest_nonce"); ?>'
                    }, function(r) {
                        if(r.success) {
                            $fb.removeClass('metzler-notice-info').addClass('metzler-notice-success').text('Erfolg! Seite lädt neu...');
                            setTimeout(function(){ location.reload(); }, 1000);
                        } else {
                            alert('Fehler: ' + (r.data ? r.data.message : 'Unbekannt'));
                            $btn.prop('disabled', false); $spinner.removeClass('is-active');
                        }
                    });
                });
            });
        </script>
        <?php
    }
}
new Metzler_Bandwidth_Tester();