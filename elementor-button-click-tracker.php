<?php
/*
Plugin Name: Elementor Button Click Tracker
Description: نمایش لینک دکمه‌های نوشته و شمارش تعداد کلیک روی دکمه‌ها در صفحه ویرایش هر نوشته.
Version: 1.0.0
Author: Mohammadhossein.k
*/

if (!defined('ABSPATH')) {
    exit;
}

class EBCT_Elementor_Button_Click_Tracker {

    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'ebct_button_clicks';

        register_activation_hook(__FILE__, array($this, 'activate'));

        add_action('wp_enqueue_scripts', array($this, 'enqueue_tracking_script'));
        add_action('wp_ajax_ebct_track_click', array($this, 'track_click'));
        add_action('wp_ajax_nopriv_ebct_track_click', array($this, 'track_click'));

        add_action('add_meta_boxes', array($this, 'add_meta_box'));
    }

    public function activate() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT(20) UNSIGNED NOT NULL,
            button_url TEXT NOT NULL,
            button_text TEXT NULL,
            click_count BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            last_clicked DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY post_id (post_id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public function enqueue_tracking_script() {
        if (!is_singular('post')) {
            return;
        }

        global $post;

        if (!$post || empty($post->ID)) {
            return;
        }

        wp_register_script(
            'ebct-tracker',
            '',
            array(),
            '1.0.0',
            true
        );

        wp_enqueue_script('ebct-tracker');

        $data = array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('ebct_track_click_nonce'),
            'postId'  => $post->ID,
        );

        wp_add_inline_script(
            'ebct-tracker',
            'window.EBCT_DATA = ' . wp_json_encode($data) . ';',
            'before'
        );

        $js = <<<JS
(function() {
    document.addEventListener('click', function(event) {
        var target = event.target;

        if (!target) {
            return;
        }

        var link = target.closest('a');

        if (!link) {
            return;
        }

        /*
         * شناسایی دکمه‌ها:
         * 1. دکمه‌های المنتور با کلاس elementor-button
         * 2. لینک‌هایی که داخل ویجت button المنتور هستند
         * 3. لینک‌هایی که کلاس‌هایی مثل button / btn دارند
         */
        var isElementorButton = link.classList.contains('elementor-button');
        var isInsideElementorButtonWidget = !!link.closest('.elementor-widget-button');
        var isCommonButton = link.classList.contains('button') || link.classList.contains('btn');

        if (!isElementorButton && !isInsideElementorButtonWidget && !isCommonButton) {
            return;
        }

        var href = link.getAttribute('href');

        if (!href || href === '#') {
            return;
        }

        var buttonText = link.innerText || link.textContent || '';
        buttonText = buttonText.trim();

        var formData = new FormData();
        formData.append('action', 'ebct_track_click');
        formData.append('nonce', window.EBCT_DATA.nonce);
        formData.append('post_id', window.EBCT_DATA.postId);
        formData.append('button_url', href);
        formData.append('button_text', buttonText);

        if (navigator.sendBeacon) {
            var beaconData = new URLSearchParams();
            beaconData.append('action', 'ebct_track_click');
            beaconData.append('nonce', window.EBCT_DATA.nonce);
            beaconData.append('post_id', window.EBCT_DATA.postId);
            beaconData.append('button_url', href);
            beaconData.append('button_text', buttonText);

            navigator.sendBeacon(window.EBCT_DATA.ajaxUrl, beaconData);
        } else {
            fetch(window.EBCT_DATA.ajaxUrl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                keepalive: true
            }).catch(function() {});
        }
    }, true);
})();
JS;

        wp_add_inline_script('ebct-tracker', $js, 'after');
    }

    public function track_click() {
        check_ajax_referer('ebct_track_click_nonce', 'nonce');

        global $wpdb;

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $button_url = isset($_POST['button_url']) ? esc_url_raw(wp_unslash($_POST['button_url'])) : '';
        $button_text = isset($_POST['button_text']) ? sanitize_text_field(wp_unslash($_POST['button_text'])) : '';

        if (!$post_id || empty($button_url)) {
            wp_send_json_error(array(
                'message' => 'Invalid data'
            ));
        }

        $post = get_post($post_id);

        if (!$post || $post->post_type !== 'post') {
            wp_send_json_error(array(
                'message' => 'Invalid post'
            ));
        }

        $existing_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE post_id = %d AND button_url = %s LIMIT 1",
                $post_id,
                $button_url
            )
        );

        if ($existing_id) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$this->table_name}
                     SET click_count = click_count + 1,
                         button_text = %s,
                         last_clicked = %s
                     WHERE id = %d",
                    $button_text,
                    current_time('mysql'),
                    $existing_id
                )
            );
        } else {
            $wpdb->insert(
                $this->table_name,
                array(
                    'post_id'      => $post_id,
                    'button_url'   => $button_url,
                    'button_text'  => $button_text,
                    'click_count'  => 1,
                    'last_clicked' => current_time('mysql'),
                    'created_at'   => current_time('mysql'),
                ),
                array(
                    '%d',
                    '%s',
                    '%s',
                    '%d',
                    '%s',
                    '%s',
                )
            );
        }

        wp_send_json_success(array(
            'message' => 'Click tracked'
        ));
    }

    public function add_meta_box() {
        add_meta_box(
            'ebct_button_clicks_meta_box',
            'آمار کلیک دکمه‌های این نوشته',
            array($this, 'render_meta_box'),
            'post',
            'normal',
            'high'
        );
    }

    public function render_meta_box($post) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table_name}
                 WHERE post_id = %d
                 ORDER BY click_count DESC, id DESC",
                $post->ID
            )
        );

        echo '<div style="direction:rtl;text-align:right;">';

        if (empty($rows)) {
            echo '<p>هنوز کلیکی برای دکمه‌های این نوشته ثبت نشده است.</p>';
            echo '<p style="color:#666;">بعد از اینکه کاربران روی دکمه‌های داخل این نوشته کلیک کنند، اطلاعات اینجا نمایش داده می‌شود.</p>';
            echo '</div>';
            return;
        }

        echo '<table class="widefat striped">';
        echo '<thead>';
        echo '<tr>';
        echo '<th>متن دکمه</th>';
        echo '<th>لینک دکمه</th>';
        echo '<th>تعداد کلیک</th>';
        echo '<th>آخرین کلیک</th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody>';

        foreach ($rows as $row) {
            echo '<tr>';

            echo '<td>';
            echo !empty($row->button_text) ? esc_html($row->button_text) : '<span style="color:#999;">بدون متن</span>';
            echo '</td>';

            echo '<td>';
            echo '<a href="' . esc_url($row->button_url) . '" target="_blank" rel="noopener noreferrer">';
            echo esc_html($row->button_url);
            echo '</a>';
            echo '</td>';

            echo '<td>';
            echo '<strong>' . esc_html(number_format_i18n($row->click_count)) . '</strong>';
            echo '</td>';

            echo '<td>';
            echo !empty($row->last_clicked) ? esc_html($row->last_clicked) : '-';
            echo '</td>';

            echo '</tr>';
        }

        echo '</tbody>';
        echo '</table>';
        echo '</div>';
    }
}

new EBCT_Elementor_Button_Click_Tracker();
