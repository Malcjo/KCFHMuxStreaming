<?php
namespace KCFH\Streaming;
use KCFH\Streaming\Admin\Constants; 

if (!defined('ABSPATH')) exit;



class Admin_Util {

  public static function handle_assign_vod() {
    // must be logged-in
    if ( ! is_user_logged_in() ) {
      wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=login') );
      exit;
    }

    // caps
    if ( ! current_user_can('manage_options') ) {
      wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=cap') );
      exit;
    }

    // required fields
    $asset_id  = isset($_POST['asset_id']) ? sanitize_text_field( wp_unslash($_POST['asset_id']) ) : '';
    $client_id = isset($_POST['client_id']) ? (int) $_POST['client_id'] : 0;
    if ( ! $asset_id ) {
      wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=badreq') );
      exit;
    }

    // nonce
    if ( ! isset($_POST['kcfh_nonce']) || ! wp_verify_nonce($_POST['kcfh_nonce'], 'kcfh_assign_vod_' . $asset_id) ) {
      wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=nonce') );
      exit;
    }

    $result = $client_id === 0
        ? VOD_Assignment::unassign(0, $asset_id)
        : VOD_Assignment::set_client_vod($client_id, $asset_id);
    if (is_wp_error($result)) {
        \KCFH\Streaming\Admin\Notices::redirect_vod('assignment_error', esc_html($result->get_error_message()));
    }

    nocache_headers();
    \KCFH\Streaming\Admin\Notices::redirect_vod(
        $client_id === 0 ? 'unassigned' : 'assigned',
        $client_id === 0 ? 'Recording unassigned.' : 'Recording assigned.'
    );
  }

  public static function DisplayIsLive( $is_live, $unset_url, $set_url){
    if($is_live){
      ?>
      <a href="<?php echo esc_url($unset_url); ?>">Unset Live</a>
      <?php
      }
      else{
        ?>
        <a href="<?php echo esc_url($set_url); ?>">Set Live</a>
        <?php
      }
    }
  

  public static function DownloadVOD(array $a): void {

      if (empty($a['id'])) {
          return; // nothing to render
      }

      $asset_id        = (string) $a['id'];
      $nonce_vod       = wp_create_nonce(Constants::NONCE_VOD_ACTIONS);
      $preparing_asset = get_option('kcfh_mp4_preparing_asset', '');

      // Build URLs
      $enable_highest_url = admin_url(
          'admin-post.php?action=kcfh_enable_mp4&asset_id='
          . rawurlencode($asset_id)
          . '&res=highest&_wpnonce=' . $nonce_vod
      );
      $enable_1080p_url = admin_url(
          'admin-post.php?action=kcfh_enable_mp4&asset_id='
          . rawurlencode($asset_id)
          . '&res=1080p&_wpnonce=' . $nonce_vod
      );
      $enable_720p_url = admin_url(
          'admin-post.php?action=kcfh_enable_mp4&asset_id='
          . rawurlencode($asset_id)
          . '&res=720p&_wpnonce=' . $nonce_vod
      );
      $download_url = admin_url(
          'admin-post.php?action=kcfh_download_mp4&asset_id='
          . rawurlencode($asset_id)
          . '&_wpnonce=' . $nonce_vod
      );

      // Is this asset currently marked as "preparing"?
      $is_preparing = ($preparing_asset && $preparing_asset === $asset_id);

      $btn_class = 'button button-small';
      $btn_label = 'Download MP4';
      $btn_extra = '';

      if ($is_preparing) {
          $btn_class .= ' kcfh-mp4-preparing';
          $btn_label  = 'Preparing…';
          $btn_extra  = ' aria-disabled="true"';
      }

      echo '<td>';
      echo '<label>Set Download quality</label> ';
      echo '<select onchange="if(this.value){window.location.href=this.value;}">';
      echo '<option value="' . esc_url($enable_highest_url) . '">Enable MP4 (Highest)</option>';
      echo '<option value="' . esc_url($enable_1080p_url)  . '">Enable MP4 (1080p)</option>';
      echo '<option value="' . esc_url($enable_720p_url)   . '">Enable MP4 (720p)</option>';
      echo '</select> ';

      echo '<a class="' . esc_attr($btn_class) . '" href="' . esc_url($download_url) . '"' . $btn_extra . '>'
        . esc_html($btn_label)
        . '</a>';

      echo '</td>';
  }


  public static function DownloadVODForClient($client): void
  {
      // Accept either WP_Post or ID
      $client_id = is_object($client) ? (int) $client->ID : (int) $client;
      if (!$client_id) {
          echo '<span class="kcfh-no-vod">No video</span>';
          return;
      }

      // Get the attached Mux asset id for this client
      $asset_id = (string) get_post_meta($client_id, '_kcfh_asset_id', true);

      if (!$asset_id) {
          echo '<span class="kcfh-no-vod">No video attached</span>';
          return;
      }

      $nonce_vod       = wp_create_nonce(Constants::NONCE_VOD_ACTIONS);
      $preparing_asset = get_option('kcfh_mp4_preparing_asset', '');

      $download_url = admin_url(
          'admin-post.php?action=kcfh_download_mp4&asset_id='
          . rawurlencode($asset_id)
          . '&_wpnonce=' . $nonce_vod
      );

      // Is this asset currently marked as "preparing"?
      $is_preparing = ($preparing_asset && $preparing_asset === $asset_id);

      $btn_class = 'button button-small';
      $btn_label = 'Download MP4';
      $btn_extra = '';

      if ($is_preparing) {
          $btn_class .= ' kcfh-mp4-preparing';
          $btn_label  = 'Preparing…';
          $btn_extra  = ' aria-disabled="true"';
      }

      echo '<a class="' . esc_attr($btn_class) . '" href="' . esc_url($download_url) . '"' . $btn_extra . '>'
        . esc_html($btn_label)
        . '</a>';
  }


}
?>
