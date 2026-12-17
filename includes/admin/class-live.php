<?php
namespace KCFH\Streaming\Admin;

use KCFH\Streaming\Live_Service;
use KCFH\Streaming\Live_Scheduler;
use KCFH\Streaming\Streaming_Settings;

if (!defined('ABSPATH')) exit;

final class Live {

    public static function enqueue_assets($hook_suffix): void {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== 'kcfh_live_settings') {
            return;
        }

        wp_enqueue_media();

        $script_path = KCFH_STREAMING_DIR . 'assets/admin-image-tools.js';
        $version = file_exists($script_path) ? (string) filemtime($script_path) : KCFH_STREAMING_VERSION;

        wp_enqueue_script(
            'kcfh-admin-image-tools',
            KCFH_STREAMING_URL . 'assets/admin-image-tools.js',
            [],
            $version,
            true
        );
    }

    public static function render_settings(): void {
        if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');

        AdminToolbar::render('live');

        $live_playback = get_option(Constants::OPT_LIVE_PLAYBACK, '');
        $live_client   = \KCFH\Streaming\Live_Scheduler::displayed_live_client();
        $default_image_id = (int) get_option(Constants::OPT_DEFAULT_GALLERY_IMAGE, 0);
        $default_image_url = $default_image_id
            ? wp_get_attachment_image_url($default_image_id, 'medium')
            : '';

        $rtmp_url   = Streaming_Settings::get_rtmp_url();
        $stream_key = Streaming_Settings::get_rtmp_stream_key();
        $stream_id  = Streaming_Settings::get_live_stream_id();

        echo '<div class="wrap"><h1>Live Settings</h1>';

        if (!$rtmp_url || !$stream_key) {
            echo '<div class="notice notice-warning"><p><strong>Broadcaster setup is incomplete.</strong> Add the RTMP URL and Stream Key under <a href="'.esc_url(menu_page_url(Connection_Settings_Page::PAGE_SLUG, false)).'">Connection Settings</a>.</p></div>';
        }

        if (!$stream_id) {
            echo '<div class="notice notice-warning"><p><strong>Missing Mux Live Stream ID.</strong> Add it under <a href="'.esc_url(menu_page_url(Connection_Settings_Page::PAGE_SLUG, false)).'">Connection Settings</a>.</p></div>';
        }

        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('kcfh_save_live_settings');
        echo '<input type="hidden" name="action" value="kcfh_save_live_settings">';

        echo '<table class="form-table"><tbody>';

        echo '<tr><th scope="row">Live Playback ID</th><td>';
        echo '<input type="text" name="kcfh_live_playback_id" value="'.esc_attr($live_playback).'" class="regular-text">';
        echo '<p class="description">Playback ID from the Live Stream in Mux (not a VOD asset).</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">Currently Live Client</th><td>';
        echo $live_client ? esc_html(get_the_title($live_client)).' (#'.$live_client.')' : 'None';
        echo '<p class="description">Save the service schedule, then start Larix or OBS when the Dashboard says “Ready for encoder”. The scheduled start makes the player public.</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="kcfh_live_timeout_minutes">Automatic broadcast timeout</label></th><td>';
        echo '<input type="number" id="kcfh_live_timeout_minutes" name="kcfh_live_timeout_minutes" min="1" max="'.esc_attr(Live_Scheduler::MAX_TIMEOUT_MINUTES).'" step="1" value="'.esc_attr(Live_Scheduler::timeout_minutes()).'" class="small-text" required> minutes';
        echo '<p class="description">Used only when the prepared client has no scheduled end. Defaults to 180 minutes (3 hours), measured from the start of the Mux recording. WordPress checks every five minutes when scheduled tasks run.</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">Default gallery image</th><td>';
        echo '<input type="hidden" id="kcfhDefaultGalleryImageId" name="kcfh_default_gallery_image_id" value="'.esc_attr($default_image_id).'">';
        echo '<div id="kcfhDefaultGalleryImagePreview" style="margin-bottom:10px;'.($default_image_url ? '' : 'display:none;').'">';
        echo '<img src="'.esc_url($default_image_url ?: '').'" alt="Default gallery image preview" style="display:block;width:150px;aspect-ratio:3/4;object-fit:cover;border:1px solid #c3c4c7;border-radius:8px;background:#f0f0f1;">';
        echo '</div>';
        echo '<button type="button" class="button" id="kcfhSelectDefaultGalleryImage">Choose default image</button> ';
        echo '<button type="button" class="button" id="kcfhRemoveDefaultGalleryImage"'.($default_image_url ? '' : ' style="display:none;"').'>Remove</button>';
        echo '<p class="description">Used in the public gallery whenever a client does not have a featured image.</p>';
        echo '</td></tr>';

        echo '</tbody></table>';
        submit_button('Save Settings');
        echo '</form>';

        echo '<h2>Encoder reconnection</h2>';
        $reconnect_notice = get_transient('kcfh_reconnect_notice_' . get_current_user_id());
        if (is_array($reconnect_notice)) {
            delete_transient('kcfh_reconnect_notice_' . get_current_user_id());
            echo '<div class="notice notice-'.(!empty($reconnect_notice['error']) ? 'warning' : 'success').'"><p>'.esc_html($reconnect_notice['message']).'</p></div>';
        }
        $desired_window = Streaming_Settings::reconnect_window();
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('kcfh_set_reconnect_window');
        echo '<input type="hidden" name="action" value="kcfh_set_reconnect_window">';
        echo '<input type="hidden" name="stream_id" value="'.esc_attr($stream_id).'">';
        echo '<table class="form-table"><tbody><tr><th scope="row"><label for="kcfh-reconnect-window">Desired Mux reconnect window</label></th><td>';
        echo '<input type="number" id="kcfh-reconnect-window" name="window" min="0" max="1800" step="1" required value="'.esc_attr($desired_window).'" class="small-text"> seconds';
        echo '<p class="description">Default: 1800 seconds (30 minutes). Mux may keep the recording open for this long after the encoder disconnects. WordPress protects the service independently. Changes are deferred while a service is reserved.</p>';
        echo '</td></tr></tbody></table>';
        submit_button('Save & synchronise reconnect window');
        echo '</form>';

        echo '<h2>Larix Broadcaster Setup</h2>';
        echo '<table class="form-table"><tbody>';

        echo '<tr><th scope="row">RTMP URL</th><td>';
        echo $rtmp_url ? '<code>'.esc_html($rtmp_url).'</code>' : '<em>Not set</em>';
        echo '<p class="description">Larix → Settings → Connections → New → URL.</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">Stream Key</th><td>';
        if ($stream_key) {
            $masked = str_repeat('•', max(0, strlen($stream_key) - 6)) . substr($stream_key, -6);
            echo '<input type="text" readonly value="'.esc_attr($masked).'" class="regular-text" style="max-width:360px;">';
            echo '<p class="description">Stored as '.esc_html(Streaming_Settings::get_value_source('KCFH_LIVE_STREAM_KEY', 'rtmp_stream_key')).'. Do not share.</p>';
        } else {
            echo '<em>Not set</em>';
        }
        echo '</td></tr>';

        echo '<tr><th scope="row">Live Stream ID</th><td>';
        echo $stream_id ? '<code>'.esc_html($stream_id).'</code>' : '<em>Not set</em>';
        echo '<p class="description">Used for the automatic broadcast timeout and to prepare new live services.</p>';
        echo '</td></tr>';

        echo '</tbody></table>';

        // Live stream details
        $ls = null;
        if ($stream_id && class_exists(Live_Service::class)) {
            $ls = Live_Service::get_live_stream($stream_id);
            if (is_wp_error($ls)) {
                echo '<div class="notice notice-error"><p>Could not fetch Mux live stream: '.esc_html($ls->get_error_message()).'</p></div>';
            } else {
                $latency = !empty($ls['latency_mode']) ? $ls['latency_mode'] : 'standard';
                $reconn  = isset($ls['reconnect_window']) ? (int)$ls['reconnect_window'] : 0;
                $status  = !empty($ls['status']) ? sanitize_key($ls['status']) : 'unknown';
                echo '<h2>Mux Live Stream</h2><table class="form-table"><tbody>';
                echo '<tr><th>Live Stream ID</th><td><code>'.esc_html($stream_id).'</code></td></tr>';
                echo '<tr><th>Status</th><td><code>'.esc_html($status).'</code></td></tr>';
                echo '<tr><th>Latency Mode</th><td><code>'.esc_html($latency).'</code></td></tr>';
                echo '<tr><th>Reconnect Window (actual Mux)</th><td><code>'.esc_html(isset($ls['reconnect_window']) ? (string)$reconn : 'Unknown').'</code> seconds';
                if (!isset($ls['reconnect_window']) || $reconn !== $desired_window) {
                    echo '<p class="description">Not verified as synchronised with the desired setting. Save and synchronise when no service is reserved, or wait for the next preparation.</p>';
                } else {
                    echo '<p class="description">Matches the desired setting.</p>';
                }
                if ($latency === 'standard' && $desired_window > 60 && empty($ls['use_slate_for_standard_latency'])) {
                    echo '<p class="description">Mux recommends enabling interruption slate for standard latency windows above 60 seconds. Slate settings have not been changed by this plugin.</p>';
                }
                echo '</td></tr>';
                echo '</tbody></table>';
            }
        }

        $playback_verified_public = null;
        if (is_array($ls) && isset($ls['playback_ids']) && is_array($ls['playback_ids'])) {
            $playback_verified_public = false;
            foreach ($ls['playback_ids'] as $id) {
                if (($id['id'] ?? '') === $live_playback && ($id['policy'] ?? '') === 'public') {
                    $playback_verified_public = true;
                    break;
                }
            }
        }
        self::render_embed_tools((string) $live_playback, $playback_verified_public);
        echo '</div>';
    }

    public static function mux_player_url(string $playback_id): string {
        $playback_id = trim($playback_id);
        return preg_match('/^[A-Za-z0-9_-]+$/D', $playback_id)
            ? 'https://player.mux.com/' . rawurlencode($playback_id) : '';
    }

    private static function render_embed_tools(string $playback_id, ?bool $verified_public): void {
        $player_url = $verified_public === false ? '' : self::mux_player_url($playback_id);
        ?>
        <section id="kcfh-embed-tools" aria-labelledby="kcfh-embed-heading" style="max-width:820px">
          <h2 id="kcfh-embed-heading">Shortcodes &amp; embeds</h2>
          <p>Paste a shortcode into a WordPress Shortcode block.</p>
          <?php
          self::render_copy_field('gallery-search', 'Gallery with search', '[KCFHGallery searchbar="true"]');
          self::render_copy_field('gallery-only', 'Gallery without search', '[KCFHGallery searchbar="false"]');
          self::render_copy_field('live-only', 'Live player only (no gallery or replays)', '[KCFHLive]');
          ?>
          <h3>Direct Mux player</h3>
          <p>This works independently of the WordPress schedule, client visibility and replay settings. Only share it when you intend viewers to access the live feed directly.</p>
          <?php if ($player_url): ?>
            <?php if ($verified_public === null): ?><p>Check that the saved playback ID is public and belongs to the live stream before sharing it.</p><?php endif; ?>
            <p>Paste the iframe into a Custom HTML block or an HTML embed field.</p>
            <?php
            $iframe = '<iframe src="' . $player_url . '" title="Live stream" style="width:100%;aspect-ratio:16/9;border:0"'
                . ' allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe>';
            self::render_copy_field('mux-iframe', 'Mux iframe embed', $iframe);
            self::render_copy_field('mux-link', 'Direct live player link', $player_url);
            ?>
            <p><a class="button" href="<?php echo esc_url($player_url); ?>" target="_blank" rel="noopener noreferrer">Open live player on Mux (new tab)</a></p>
          <?php else: ?>
            <p><?php echo $verified_public === false
                ? 'The saved playback ID does not match a public playback ID on the configured Mux live stream.'
                : 'Save a public Live Playback ID above to generate the iframe and link.'; ?></p>
          <?php endif; ?>
          <p data-kcfh-copy-status role="status"></p>
        </section>
        <script>
        (() => {
            const section = document.getElementById('kcfh-embed-tools');
            const status = section.querySelector('[data-kcfh-copy-status]');
            section.addEventListener('click', async (event) => {
                const button = event.target.closest('[data-kcfh-copy]');
                if (!button) return;
                const field = document.getElementById(button.dataset.kcfhCopy);
                if (!field) return;
                try {
                    await navigator.clipboard.writeText(field.value);
                    status.textContent = 'Copied to clipboard.';
                } catch {
                    field.focus();
                    field.select();
                    status.textContent = 'Code selected. Press Ctrl+C or Command+C to copy.';
                }
            });
        })();
        </script>
        <?php
    }

    private static function render_copy_field(string $key, string $label, string $value): void {
        $field_id = 'kcfh-embed-' . $key;
        ?>
        <p><label for="<?php echo esc_attr($field_id); ?>"><strong><?php echo esc_html($label); ?></strong></label></p>
        <textarea id="<?php echo esc_attr($field_id); ?>" rows="<?php echo $key === 'mux-iframe' ? '3' : '1'; ?>" readonly
                  class="large-text code" spellcheck="false"><?php echo esc_textarea($value); ?></textarea>
        <p><button type="button" class="button" data-kcfh-copy="<?php echo esc_attr($field_id); ?>"
                   aria-label="<?php echo esc_attr('Copy ' . $label); ?>">Copy</button></p>
        <?php
    }

    public static function handle_set_live(): void {
        if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
        $client_id = isset($_GET['client_id']) ? (int) $_GET['client_id'] : 0;
        check_admin_referer('kcfh_set_live_'.$client_id);

        $mode = isset($_GET['mode']) && is_string($_GET['mode']) ? sanitize_key($_GET['mode']) : '';
        if ($mode === 'cancel' && $client_id > 0) {
            $result = Live_Scheduler::cancel_preparation($client_id);
        } elseif ($mode === 'unset' && $client_id > 0) {
            $result = Live_Scheduler::unset_live_client($client_id);
        } else {
            $result = Live_Scheduler::select_live_client($client_id);
        }
        $url = admin_url('admin.php?page=kcfh_streaming');
        if (is_wp_error($result)) {
            set_transient('kcfh_live_error_' . get_current_user_id(), $result->get_error_message(), 60);
            $url = add_query_arg('kcfh_live_error', '1', $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    public static function handle_mux_ingest(): void {
        if (!current_user_can('manage_options') || !current_user_can('kcfh_streaming_access')) wp_die('Nope');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Use the Dashboard controls.');
        check_admin_referer('kcfh_set_mux_ingest');
        $action = isset($_POST['mux_state']) && is_string($_POST['mux_state']) ? sanitize_key(wp_unslash($_POST['mux_state'])) : '';
        $stream_id = isset($_POST['stream_id']) && is_string($_POST['stream_id']) ? sanitize_text_field(wp_unslash($_POST['stream_id'])) : '';
        if (!in_array($action, ['enable', 'disable'], true) || ($_POST['confirm_change'] ?? '') !== '1') {
            wp_die('Confirm the requested change on the Dashboard.');
        }
        $result = Live_Scheduler::set_mux_ingest($stream_id, $action === 'enable', $action === 'disable');
        $message = is_wp_error($result) ? $result->get_error_message() :
            ($action === 'enable' ? 'Mux is enabled. No client was put live.' : 'Mux is disabled. Automatic starts are paused until you enable it.');
        set_transient('kcfh_mux_control_' . get_current_user_id(), ['error' => is_wp_error($result), 'message' => $message], 60);
        wp_safe_redirect(admin_url('admin.php?page=kcfh_streaming'));
        exit;
    }

    public static function handle_save_live_settings(): void {
        if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
        check_admin_referer('kcfh_save_live_settings');
        $playback = isset($_POST['kcfh_live_playback_id']) ? sanitize_text_field($_POST['kcfh_live_playback_id']) : '';
        update_option(Constants::OPT_LIVE_PLAYBACK, $playback);

        $timeout_minutes = isset($_POST['kcfh_live_timeout_minutes']) && is_string($_POST['kcfh_live_timeout_minutes'])
            ? filter_var(wp_unslash($_POST['kcfh_live_timeout_minutes']), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => Live_Scheduler::MAX_TIMEOUT_MINUTES],
            ])
            : false;
        if ($timeout_minutes !== false) {
            update_option(Live_Scheduler::OPT_TIMEOUT_MINUTES, $timeout_minutes, false);
        }

        $default_image_id = isset($_POST['kcfh_default_gallery_image_id'])
            ? absint($_POST['kcfh_default_gallery_image_id'])
            : 0;

        if ($default_image_id && wp_attachment_is_image($default_image_id)) {
            update_option(Constants::OPT_DEFAULT_GALLERY_IMAGE, $default_image_id);
        } else {
            delete_option(Constants::OPT_DEFAULT_GALLERY_IMAGE);
        }

        wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings'));
        exit;
    }

    public static function handle_set_reconnect_window(): void {
        if (!current_user_can('manage_options') || !current_user_can('kcfh_streaming_access')) wp_die('Permission denied');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Use the Live Settings form.');
        check_admin_referer('kcfh_set_reconnect_window');
        $window = isset($_POST['window']) && is_string($_POST['window'])
            ? filter_var(wp_unslash($_POST['window']), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => Streaming_Settings::MAX_RECONNECT_WINDOW]]) : false;
        $stream_id = isset($_POST['stream_id']) && is_string($_POST['stream_id']) ? sanitize_text_field(wp_unslash($_POST['stream_id'])) : '';
        $result = $window === false
            ? new \WP_Error('kcfh_reconnect_invalid', 'Enter a whole number between 0 and 1800 seconds.')
            : Live_Scheduler::configure_reconnect_window($stream_id, $window);
        set_transient('kcfh_reconnect_notice_' . get_current_user_id(), [
            'error' => is_wp_error($result),
            'message' => is_wp_error($result) ? $result->get_error_message() : 'Mux confirmed the requested reconnect window.',
        ], 120);
        wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings'));
        exit;
    }
}
