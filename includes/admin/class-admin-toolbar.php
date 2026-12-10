<?php
namespace KCFH\Streaming\Admin;

use KCFH\Streaming\CPT_Client;
use KCFH\Streaming\Live_Scheduler;
use KCFH\Streaming\Live_Service;
use KCFH\Streaming\Streaming_Settings;
use KCFH\Streaming\Admin\All_Clients_Page;

if (!defined('ABSPATH')) exit;

final class AdminToolbar {
    public static function render_client_editor(\WP_Post $post): void {
        if ($post->post_type !== CPT_Client::POST_TYPE) return;

        global $pagenow;
        self::render($pagenow === 'post-new.php' ? 'add_client' : '');
    }

    /**
     * @param string $active One of: dashboard|vod|clients|add_client|connection|live, or blank on an existing client's editor.
     */
    public static function render(string $active = 'dashboard') {

        // Build URLs once
        $urls = [
            'dashboard'  => menu_page_url('kcfh_streaming', false),
            'vod'        => menu_page_url('kcfh_vod_manager', false),
            'clients'        => menu_page_url(All_Clients_Page::SLUG, false),
            'add_client'    => admin_url('post-new.php?post_type=' . CPT_Client::POST_TYPE),
            'connection' => menu_page_url(Connection_Settings_Page::PAGE_SLUG, false),
            'live'       => menu_page_url('kcfh_live_settings', false),
        ];

        // Label order (controls display order and content)
        $items = [
            'dashboard'  => 'Dashboard',
            'vod'        => 'VOD Manager',
            'clients'    => 'Clients',
            'add_client' => "+ Add Client",
            'connection' => 'Connection Settings',
            'live'       => 'Live Settings',
        ];
        ?>
        <style>
          .kcfh-admin-toolbar { margin: 12px 0 18px; }
          .kcfh-admin-toolbar .kcfh-toolbar-inner{
            display:flex; flex-wrap:wrap; gap:.6rem; align-items:center;
            padding:.75rem; background:#fff; border:1px solid #e6e6e6;
            border-radius:14px; box-shadow:0 2px 8px rgba(0,0,0,.05);
          }
          .kcfh-btn{
            display:inline-flex; align-items:center; justify-content:center;
            height:38px; padding:0 .9rem; border-radius:10px;
            border:1px solid #d0d7de; background:linear-gradient(#fff,#f7f7f7);
            font-size:14px; font-weight:600; color:#1f2328; text-decoration:none;
            cursor:pointer; transition:transform .02s, box-shadow .15s, background .15s, border-color .15s;
          }
          .kcfh-btn:hover{ background:#fff; border-color:#c0c7cf; box-shadow:0 1px 6px rgba(0,0,0,.08); }
          .kcfh-btn:active{ transform:translateY(1px); }
          .kcfh-btn:focus{ outline:none; box-shadow:0 0 0 3px rgba(0,120,212,.25); border-color:#0078d4; }
          .kcfh-btn.primary{ background:#0a66ff; border-color:#0a66ff; color:#fff; }
          .kcfh-btn.primary:hover{ background:#095be6; border-color:#095be6; }
          .kcfh-spacer{ flex:1 1 auto; }
          @media (max-width:782px){
            .kcfh-admin-toolbar .kcfh-toolbar-inner{ padding:.6rem; gap:.5rem; }
            .kcfh-btn{ height:36px; font-size:13px; }
          }
        </style>

        <div class="kcfh-admin-toolbar">
          <div class="kcfh-toolbar-inner">
            <?php
            foreach ($items as $key => $label)
              {
              $is_active = ($key === $active);
              $class     = 'kcfh-btn' . ($is_active ? ' primary' : '');
              $url       = $urls[$key] ?? '#';
              ?>
              <a class="<?php echo esc_attr($class); ?>"
                 href="<?php echo esc_url($url); ?>"
                 <?php echo $is_active ? 'aria-current="page"' : ''; ?>>
                 <?php echo esc_html($label); ?>
              </a>
            <?php } ?>
          </div>
          <?php if ($active === 'dashboard' && current_user_can('manage_options') && current_user_can('kcfh_streaming_access')) self::render_mux_controls(); ?>
        </div>
        <?php
    }

    private static function render_mux_controls(): void {
        $stream_id = Streaming_Settings::get_live_stream_id();
        if ($stream_id === '') return;
        $stream = Live_Service::get_live_stream($stream_id);
        $status = is_array($stream) ? ($stream['status'] ?? '') : '';
        $labels = ['idle' => 'Enabled — waiting for an encoder', 'active' => 'Enabled — broadcasting', 'disabled' => 'Disabled'];
        $paused = Live_Scheduler::manually_disabled($stream_id);
        $timed_out = Live_Scheduler::timeout_requires_restart($stream_id);
        $enable = $status === 'disabled' || ($status === 'idle' && $paused);
        $notice_key = 'kcfh_mux_control_' . get_current_user_id();
        $notice = get_transient($notice_key);
        if (is_array($notice)) delete_transient($notice_key);
        $is_disabled = $status === 'disabled';
        $panel_style = $is_disabled
            ? 'background:#ffd6d6;border:1px solid #b32d2e;border-left-width:6px'
            : 'background:#fff;border:1px solid #dcdcde';
        ?>
        <section aria-label="Mux live stream controls" style="margin-top:.65rem;padding:.75rem;border-radius:10px;<?php echo esc_attr($panel_style); ?>">
          <?php if ($is_disabled): ?>
            <p style="margin:0;color:#7a1414;font-size:22px;line-height:1.25"><strong>Mux live stream: Disabled</strong></p>
          <?php else: ?>
            <p style="margin:0"><strong>Mux live stream:</strong> <?php echo esc_html($labels[$status] ?? 'Status unavailable'); ?></p>
          <?php endif; ?>
          <?php if (is_array($notice)): ?>
            <p role="status" style="font-weight:600;color:<?php echo !empty($notice['error']) ? '#b32d2e' : '#116329'; ?>"><?php echo esc_html($notice['message']); ?></p>
          <?php endif; ?>
          <?php if ($timed_out): ?>
            <p role="status" style="color:#b32d2e"><strong><?php echo esc_html($status === 'disabled'
                ? 'The broadcast reached its timeout and was automatically disabled to prevent it from continuing unattended.'
                : 'The broadcast reached its timeout. Mux has not confirmed that it is disabled.'); ?></strong></p>
          <?php endif; ?>
          <?php if ($paused): ?>
            <p>Automatic starts are manually paused until you enable the stream here.</p>
          <?php endif; ?>
          <?php if (isset($labels[$status])): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:.5rem">
              <input type="hidden" name="action" value="kcfh_set_mux_ingest">
              <input type="hidden" name="stream_id" value="<?php echo esc_attr($stream_id); ?>">
              <?php wp_nonce_field('kcfh_set_mux_ingest'); ?>
              <label style="display:inline-block;margin:.35rem .75rem .35rem 0">
                <input type="checkbox" name="confirm_change" value="1" required>
                <?php echo esc_html($enable ? 'I’ve stopped my encoder so it won’t reconnect immediately.' : 'I understand this will end any active broadcast.'); ?>
              </label>
              <button class="button<?php echo $enable ? ' button-primary' : ''; ?>" type="submit" name="mux_state" value="<?php echo $enable ? 'enable' : 'disable'; ?>">
                <?php echo $enable ? 'Enable Live' : 'Disable Live'; ?>
              </button>
            </form>
          <?php endif; ?>
        </section>
        <?php
    }
}
