<?php
namespace KCFH\Streaming\Admin;

use KCFH\STREAMING\Admin_Util;
use KCFH\Streaming\CPT_Client;
use KCFH\Streaming\Live_Scheduler;
use KCFH\Streaming\Streaming_Settings;


if (!defined('ABSPATH')) exit;

final class Dashboard {
    public static function render(): void {
        if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
        
        AdminToolbar::render('dashboard');
        $live_id = Live_Scheduler::displayed_live_client();
        $prepared_id = Live_Scheduler::prepared_client();
        $timeout_lockout = Live_Scheduler::timeout_requires_restart(Streaming_Settings::get_live_stream_id());
        $clients = get_posts([
            'post_type'      => CPT_Client::POST_TYPE,
            'posts_per_page' => 50,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);
        ?>
        <div class="wrap">
          <h1>KCFH Streaming — Dashboard</h1>
          <?php
          if (isset($_GET['kcfh_live_error'])) {
              $error_key = 'kcfh_live_error_' . get_current_user_id();
              $error = get_transient($error_key);
              delete_transient($error_key);
              if ($error) echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
          }
          ?>
          
          <p>Save the service schedule. The shared stream is set up automatically up to 30 minutes before the start. When the client says <strong>Ready for encoder</strong>, start Larix or OBS. The player opens at the scheduled start.</p>

          <table class="widefat striped">
            <thead>
            <tr>
              <th>ID</th>
              <th>Name</th>
              <th>Created</th>
              <th>DOB</th>
              <th>DOD</th>
              <th>Live</th>
              <th style="width:110px;">Start time</th>
              <th style="width:110px;">End time</th>
              <th>Actions</th>
              <th>Set/Unset Live</th>
              <!--<th>Download Video</th>-->
            </tr>
            </thead>
            <tbody>
            <?php foreach ($clients as $p): 
                $id = $p->ID;
                $title = get_the_title($p);
                $dateCreatedOn =get_the_date('', $p);
                $dob = get_post_meta($p->ID, '_kcfh_dob', true);
                $dod = get_post_meta($p->ID, '_kcfh_dod', true);
                $has_ended = Live_Scheduler::has_ended((int) $p->ID);
                $is_prepared = ($p->ID === $prepared_id);
                $is_live = ($p->ID === $live_id) && !$has_ended;
                $live_badge = $is_live ? '<span style="color:#0a0;font-weight:600;">Live Now</span>' : '—';
                if ($has_ended) {
                    $live_badge = $is_prepared ? 'Schedule ended — awaiting stream stop' : 'Schedule ended';
                } elseif ($is_prepared && !$is_live) {
                    $live_badge = $timeout_lockout ? 'Timed out — not public' : 'Ready for encoder — not public';
                }

                $startTimeStream= (int) get_post_meta($p->ID, \KCFH\Streaming\CPT_Client::META_START_AT, true);
                $endTimeStream = (int) get_post_meta($p->ID, \KCFH\Streaming\CPT_Client::META_END_AT, true);
                $edit_link = get_edit_post_link($p->ID, '');
                $nonce = wp_create_nonce('kcfh_set_live_' . $p->ID);
                $set_url = admin_url('admin-post.php?action=kcfh_set_live&client_id=' . $p->ID . '&_wpnonce=' . $nonce);
                $unset_url = add_query_arg('mode', 'unset', $set_url);
            ?>
              <tr>
                <td><?php echo esc_html($id); ?></td>
                <td><b><a href="<?php echo esc_url($edit_link); ?>"><?php echo esc_html($title) ?></a></b></td>
                <td><?php echo esc_html($dateCreatedOn); ?></td>
                <td><?php echo esc_html($dob); ?></td>
                <td><?php echo esc_html($dod); ?></td>
                <td><?php echo $live_badge; ?>
                  <?php if ((\KCFH\Streaming\Live_Flip_Service::session((int) $id)['state'] ?? '') === 'review'): ?>
                    <strong>Replay needs review</strong> — verify in VOD Manager.
                  <?php endif; ?>
                </td>
          
                <td><?php echo esc_html($startTimeStream ? wp_date
                (
                  get_option('date_format') . ' ' . get_option('time_format'), 
                  $startTimeStream, 
                  wp_timezone()
                )
                : '—'); ?></td>
                <td><?php echo esc_html($endTimeStream ? wp_date
                (
                  get_option('date_format') . ' ' . get_option('time_format'), 
                  $endTimeStream, 
                  wp_timezone()
                ): '—'); ?></td>
                <td><b><a href="<?php echo esc_url($edit_link); ?>">Edit</a></b></td>
                <td>
                  <?php if (!$has_ended && !$is_live && $is_prepared): ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('mode', 'cancel', $set_url)); ?>">Cancel Preparation</a>
                  <?php endif; ?>
                  <?php if (!$has_ended && ($is_live || !$startTimeStream || $startTimeStream <= time())): ?>
                    <?php Admin_Util::DisplayIsLive($is_live, $unset_url, $set_url); ?>
                  <?php endif; ?>
                </td>
                <!--<td><?php //Admin_Util::DownloadVODForClient($p); ?></td>-->
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php
    }
}
