<?php
namespace KCFH\Streaming;
if (!defined('ABSPATH')) exit;


class CPT_Client {

  const POST_TYPE = 'kcfh_client';
  const META_START_AT = '_kcfh_live_start_at'; // UTC timestamp
  const META_END_AT   = '_kcfh_live_end_at';   // UTC timestamp
  const KCFH_ASSET_ID = '_kcfh_asset_id';
  const META_IMAGE_POSITION_X = '_kcfh_image_position_x';
  const META_IMAGE_POSITION_Y = '_kcfh_image_position_y';
  const META_IMAGE_ZOOM = '_kcfh_image_zoom';
  private static $newly_published = [];

  public static function init() {
    add_action('init', [__CLASS__, 'register']);
    add_action('add_meta_boxes', [__CLASS__, 'meta_boxes']);
    add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_stream_window'], 5);
    add_action('transition_post_status', [__CLASS__, 'note_publication'], 10, 3);
    add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_meta']);
    add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
    add_action('admin_notices', [__CLASS__, 'show_replay_save_notice']);

  }

  public static function note_publication($new_status, $old_status, $post): void {
    if ($post->post_type === self::POST_TYPE && $new_status === 'publish' && $old_status !== 'publish') {
      self::$newly_published[(int) $post->ID] = true;
    }
  }

  public static function show_replay_save_notice(): void {
    $screen = get_current_screen();
    if (isset($_GET['kcfh_replay_failed']) && $screen && $screen->post_type === self::POST_TYPE) {
      echo '<div class="notice notice-error"><p>Could not save the replay assignment. Check the recording in VOD Manager before sharing.</p></div>';
    }
    if (isset($_GET['kcfh_schedule_invalid']) && $screen && $screen->post_type === self::POST_TYPE) {
      echo '<div class="notice notice-error"><p>Stream schedule not changed. Enter a date (DD/MM/YYYY) and a time with AM or PM, such as 2:37 PM. To clear a start or end, leave its date and time blank. The end must be after the start.</p></div>';
    }
    if (isset($_GET['kcfh_schedule_booking']) && $screen && $screen->post_type === self::POST_TYPE) {
      $key = 'kcfh_schedule_booking_' . get_current_user_id();
      $notice = get_transient($key);
      delete_transient($key);
      if (is_array($notice)) {
        echo '<div class="notice ' . ($notice['blocking'] ? 'notice-error' : 'notice-warning') . '"><p>' . esc_html($notice['message']) . '</p></div>';
      }
    }
  }

  private static function booking_notice(string $message, bool $blocking): void {
    set_transient('kcfh_schedule_booking_' . get_current_user_id(), ['message' => $message, 'blocking' => $blocking], 120);
    add_filter('redirect_post_location', static function ($url) {
      return add_query_arg('kcfh_schedule_booking', '1', $url);
    });
  }

  private static function describe_booking(int $start, int $end): string {
    $format = get_option('date_format') . ' ' . get_option('time_format');
    return wp_date($format, $start) . ' – ' . ($end ? wp_date($format, $end) : 'no end time');
  }

  public static function enqueue_admin_assets($hook_suffix) {
    if (!in_array($hook_suffix, ['post.php', 'post-new.php'], true)) {
      return;
    }

    $screen = get_current_screen();
    if (!$screen || $screen->post_type !== self::POST_TYPE) {
      return;
    }

    $script_path = KCFH_STREAMING_DIR . 'assets/admin-image-tools.js';
    $version = file_exists($script_path) ? (string) filemtime($script_path) : KCFH_STREAMING_VERSION;

    wp_enqueue_script(
      'kcfh-admin-image-tools',
      KCFH_STREAMING_URL . 'assets/admin-image-tools.js',
      [],
      $version,
      true
    );

    wp_enqueue_style(
      'kcfh-schedule-editor',
      KCFH_STREAMING_URL . 'assets/admin-schedule.css',
      [],
      KCFH_STREAMING_VERSION
    );
    wp_enqueue_script('jquery-ui-datepicker');
    wp_add_inline_script('jquery-ui-datepicker', <<<'JS'
jQuery(function ($) {
  $('.kcfh-schedule-date').each(function () {
    var dateField = $(this);
    dateField.datepicker({
      dateFormat: 'dd/mm/yy',
      changeMonth: true,
      changeYear: true,
      yearRange: 'c-10:c+10',
      firstDay: 1,
      showOn: 'button',
      buttonText: dateField.attr('data-calendar-label'),
      beforeShow: function (input, picker) {
        picker.dpDiv.addClass('kcfh-schedule-calendar');
      },
      onClose: function (value, picker) {
        picker.dpDiv.removeClass('kcfh-schedule-calendar');
      }
    });
    dateField.next('.ui-datepicker-trigger').addClass('button');
  });

  document.querySelectorAll('.kcfh-schedule-time-picker').forEach(function (picker) {
    var input = picker.querySelector('input');
    var list = picker.querySelector('[role="listbox"]');
    var options = [];
    var active = -1;

    for (var minute = 0; minute < 1440; minute += 15) {
      var hour = Math.floor(minute / 60);
      var option = document.createElement('div');
      option.id = list.id + '-' + options.length;
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', 'false');
      option.dataset.index = options.length;
      option.textContent = (hour % 12 || 12) + ':' +
        String(minute % 60).padStart(2, '0') + (hour < 12 ? ' AM' : ' PM');
      list.appendChild(option);
      options.push(option);
    }

    function nearestTime() {
      var match = input.value.trim().match(/^(0?[1-9]|1[0-2]):([0-5][0-9])\s*([ap])m$/i);
      if (!match) return 0;
      var hour = Number(match[1]) % 12 + (match[3].toLowerCase() === 'p' ? 12 : 0);
      return Math.floor((hour * 60 + Number(match[2])) / 15);
    }

    function clearHighlight() {
      if (active >= 0) options[active].setAttribute('aria-selected', 'false');
      active = -1;
      input.removeAttribute('aria-activedescendant');
    }

    function show() {
      if (!list.hidden) return;
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      var option = options[nearestTime()];
      list.scrollTop = option.offsetTop - option.offsetHeight * 2;
    }

    function close() {
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      clearHighlight();
    }

    function select(index) {
      input.value = options[index].textContent;
      close();
      input.dispatchEvent(new Event('change', {bubbles: true}));
    }

    input.addEventListener('focus', show);
    input.addEventListener('click', show);
    input.addEventListener('blur', close);
    input.addEventListener('input', clearHighlight);
    input.addEventListener('keydown', function (event) {
      if (event.isComposing || event.ctrlKey || event.metaKey) return;
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        show();
        var next = active < 0 ? nearestTime() :
          Math.max(0, Math.min(options.length - 1, active + (event.key === 'ArrowDown' ? 1 : -1)));
        clearHighlight();
        active = next;
        var option = options[active];
        option.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', option.id);
        if (option.offsetTop < list.scrollTop) list.scrollTop = option.offsetTop;
        else if (option.offsetTop + option.offsetHeight > list.scrollTop + list.clientHeight) {
          list.scrollTop = option.offsetTop + option.offsetHeight - list.clientHeight;
        }
      } else if (event.key === 'Escape' && !list.hidden) {
        event.preventDefault();
        event.stopPropagation();
        close();
      } else if (event.key === 'Enter' && !list.hidden) {
        event.preventDefault();
        if (active >= 0) select(active);
        else close();
      }
    });
    list.addEventListener('mousedown', function (event) {
      if (event.target.closest('[role="option"]')) event.preventDefault();
    });
    list.addEventListener('click', function (event) {
      var option = event.target.closest('[role="option"]');
      if (option) select(Number(option.dataset.index));
    });
  });
});
JS
    );
  }

  // There are many different types of content in WordPress.
  // These content types are normally described as Post Types

  // Post types can support any number of built-in core features such as
  // meta boxes,
  // custom fields,
  // post thumbnails,
  // post statuses,
  // comments,
  // and more.
  public static function register() {
    register_post_type(self::POST_TYPE, [
      'label' => 'Clients',//general label name for admin
      'labels' => [
        'name' => 'Clients', //name for post type
        'singular_name' => 'Client',//name for one object
        'add_new_item' => 'Add New Client', //label for adding new singular item
        'edit_item' => 'Edit Client', // labe lfor editing a singular item
      ],
      'public' => false, //post type not publically querable
      'show_ui' => true, //want admin to be able to interact
      'show_in_menu' => false, // hide from left side, Admin_UI class will manage UI
      'supports' => ['title', 'thumbnail'], //tells Wordpress that editor support - 'post title' and 'featured image'
      'capability_type' => 'post', // allow built in post capabilities ie edit and delete
      'map_meta_cap' => true, // high-level  capabilities for different roles, can customise for different roles
    ]);
  }


#region Set up MetaBoxes
  public static function meta_boxes() {
    //Main details box
    add_meta_box(
      'kcfh_client_details',
      'Client Details',
      [__CLASS__, 'render_meta'],
      self::POST_TYPE,
      'normal',
      'high');

      add_meta_box(
      'kcfh_schedule_debug',
      'Schedule Debug',
      [__CLASS__, 'SetUpScheduleDebuger'],
      self::POST_TYPE,
      'side',
      'low'
    );

    add_meta_box(
      'kcfh_client_image_framing',
      'Gallery Image Framing',
      [__CLASS__, 'render_image_framing_metabox'],
      self::POST_TYPE,
      'side',
      'high'
    );

  }

  public static function render_image_framing_metabox($post) {
    $image_url = get_the_post_thumbnail_url($post->ID, 'large');
    $position_x = self::normalise_image_position(
      get_post_meta($post->ID, self::META_IMAGE_POSITION_X, true)
    );
    $position_y = self::normalise_image_position(
      get_post_meta($post->ID, self::META_IMAGE_POSITION_Y, true)
    );
    $image_zoom = self::normalise_image_zoom(
      get_post_meta($post->ID, self::META_IMAGE_ZOOM, true)
    );
    ?>
    <style>
      .kcfh-client-crop-preview {
        width: 100%;
        max-width: 240px;
        aspect-ratio: 3 / 4;
        margin: 0 auto 14px;
        overflow: hidden;
        border: 1px solid #c3c4c7;
        border-radius: 10px;
        background: #f0f0f1;
      }
      .kcfh-client-crop-preview[hidden] { display: none; }
      .kcfh-client-crop-preview img {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;
        transform: scale(<?php echo esc_attr($image_zoom / 100); ?>);
        transform-origin: <?php echo esc_attr($position_x); ?>% <?php echo esc_attr($position_y); ?>%;
      }
      .kcfh-image-position-control { margin: 12px 0; }
      .kcfh-image-position-control label {
        display: flex;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 4px;
        font-weight: 600;
      }
      .kcfh-image-position-control input[type="range"] { width: 100%; }
      .kcfh-client-crop-empty {
        padding: 14px;
        margin-bottom: 12px;
        border: 1px dashed #c3c4c7;
        border-radius: 8px;
        text-align: center;
        color: #646970;
      }
    </style>

    <p>Choose the client's photo in the <strong>Featured image</strong> box, then position it inside the gallery frame.</p>

    <div
      id="kcfhClientCropPreviewFrame"
      class="kcfh-client-crop-preview"
      <?php echo $image_url ? '' : 'hidden'; ?>
    >
      <img
        id="kcfhClientCropPreview"
        src="<?php echo esc_url($image_url ?: ''); ?>"
        alt="Gallery crop preview"
        style="object-position: <?php echo esc_attr($position_x); ?>% <?php echo esc_attr($position_y); ?>%;"
      >
    </div>

    <div
      id="kcfhClientCropEmpty"
      class="kcfh-client-crop-empty"
      <?php echo $image_url ? 'hidden' : ''; ?>
    >
      Select a featured image to preview its gallery framing.
    </div>

    <div class="kcfh-image-position-control">
      <label for="kcfh_image_position_x">
        Horizontal position
        <span id="kcfhImagePositionXValue"><?php echo esc_html($position_x); ?>%</span>
      </label>
      <input
        type="range"
        id="kcfh_image_position_x"
        name="kcfh_image_position_x"
        min="0"
        max="100"
        step="1"
        value="<?php echo esc_attr($position_x); ?>"
      >
    </div>

    <div class="kcfh-image-position-control">
      <label for="kcfh_image_position_y">
        Vertical position
        <span id="kcfhImagePositionYValue"><?php echo esc_html($position_y); ?>%</span>
      </label>
      <input
        type="range"
        id="kcfh_image_position_y"
        name="kcfh_image_position_y"
        min="0"
        max="100"
        step="1"
        value="<?php echo esc_attr($position_y); ?>"
      >
    </div>

    <div class="kcfh-image-position-control">
      <label for="kcfh_image_zoom">
        Zoom
        <span id="kcfhImageZoomValue"><?php echo esc_html($image_zoom); ?>%</span>
      </label>
      <input
        type="range"
        id="kcfh_image_zoom"
        name="kcfh_image_zoom"
        min="100"
        max="200"
        step="1"
        value="<?php echo esc_attr($image_zoom); ?>"
      >
    </div>

    <button type="button" class="button" id="kcfhResetImagePosition">Centre image</button>

    <p class="description">This changes the visible gallery crop without altering the original uploaded image.</p>
    <?php
  }

  public static function SetUpScheduleDebuger($post){
    $startUtc = (int) get_post_meta($post->ID, \KCFH\Streaming\CPT_Client::META_START_AT, true);
    $endUtc   = (int) get_post_meta($post->ID, \KCFH\Streaming\CPT_Client::META_END_AT, true);

    $nextStart = wp_next_scheduled(\KCFH\Streaming\Live_Scheduler::HOOK_START, [$post->ID]);
    $nextEnd   = wp_next_scheduled(\KCFH\Streaming\Live_Scheduler::HOOK_END,   [$post->ID]);

    echo '<p><strong>Stored UTC</strong><br>';
    echo 'Start: '.($startUtc ? date_i18n('Y-m-d H:i:s', $startUtc) : '—').' UTC<br>';
    echo 'End: '.($endUtc ? date_i18n('Y-m-d H:i:s', $endUtc) : '—').' UTC</p>';

    echo '<p><strong>Next scheduled</strong><br>';
    echo 'Start: '.($nextStart ? date_i18n('Y-m-d H:i:s', $nextStart) : '—').' (site time)<br>';
    echo 'End: '.($nextEnd ? date_i18n('Y-m-d H:i:s', $nextEnd) : '—').' (site time)</p>';

    $live = (int) get_option(\KCFH\Streaming\Admin_UI::OPT_LIVE_CLIENT, 0);
    echo '<p><strong>Current Live Client:</strong> '.($live ?: 'none').' </p>';
  }

  public static function render_meta($post) {
    //creates the nonce
    //kcfh_client_save - the action
    //kcfh_client_nonce - the field name
    wp_nonce_field('kcfh_client_save', 'kcfh_client_nonce');
    //$asset_id = get_post_meta($post->ID, '_kcfh_asset_id', true);


    ?>
    <style>
      .kcfh-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;max-width:800px}
    </style>

    <div class="kcfh-grid">

      <?php
        self::render_client_details($post);
        self::render_stream_timeframe_metabox($post);
        self::render_asset_metabox($post);
      ?>

    </div>
      <?php
  }
#endregion










#region render client info functions
public static function render_asset_metabox($post){
        // Current selection
        // if meta exists will get the asset ID
        // ID comes from 'Save Meta'function
        $current_asset_id = get_post_meta(
          $post->ID, //Current post's ID, get ID from the Post object
          self::KCFH_ASSET_ID, //The Meta key we use to store the chosen Mux Asset ID for the client
          true // return a single value instead of an array
        );

        // Pull recent ready assets from Mux (for labels)
        $result = \KCFH\Streaming\Asset_Service::fetch_assets([
          'limit'     => 100,
          'order'     => 'created_at',
          'direction' => 'desc',
          'status'    => 'ready',
        ], 60);

        $assets = (!is_wp_error($result) && !empty($result['assets'])) ? $result['assets'] : [];

        // Map of asset_id => client_id for already-assigned assets
        $assigned_ids = self::GetPostsWithAssetIDS();

        $playback   = get_post_meta($post->ID, '_kcfh_playback_id', true);
        $vod_title  = get_post_meta($post->ID, '_kcfh_vod_title', true);
        $ext_id     = get_post_meta($post->ID, '_kcfh_external_id', true);
      ?>

      <hr>

      <!-- Load the Mux player webcomponent as an ES module from jsDelivr -->
      <!-- An ES Module (ECMAScript Module) is a standardized way to organize and share JavaScript code -->
      <!-- ECMA stands for European Computer Manufacturers Association.  -->


        <!-- will deal with profile pictures later -->
    <!--<p><small>Use the Featured Image box for the profile photo.</small></p> -->


    <?php


}

  public static function render_stream_timeframe_metabox($post) {
    wp_nonce_field('kcfh_stream_window', 'kcfh_stream_window_nonce');

    $schedule_points = [
      'start' => [__('Scheduled start', 'kcfh'), __('Start calendar', 'kcfh'), self::META_START_AT],
      'end'   => [__('Scheduled end', 'kcfh'), __('End calendar', 'kcfh'), self::META_END_AT],
    ];
    ?>
    <div class="kcfh-schedule-editor">
      <?php foreach ($schedule_points as $point => [$title, $calendar_label, $meta_key]) :
        $timestamp = (int) get_post_meta($post->ID, $meta_key, true);
        $date_field = 'kcfh_live_' . $point . '_date';
        $time_field = 'kcfh_live_' . $point . '_time';
        $time_options = $time_field . '_options';
        ?>
        <fieldset class="kcfh-schedule-point">
          <legend><?php echo esc_html($title); ?></legend>
          <div class="kcfh-schedule-fields">
            <div>
              <label for="<?php echo esc_attr($date_field); ?>"><?php esc_html_e('Date (DD/MM/YYYY)', 'kcfh'); ?></label>
              <input type="text" class="kcfh-schedule-date" id="<?php echo esc_attr($date_field); ?>"
                name="<?php echo esc_attr($date_field); ?>" value="<?php echo esc_attr($timestamp ? wp_date('d/m/Y', $timestamp) : ''); ?>"
                data-calendar-label="<?php echo esc_attr($calendar_label); ?>" placeholder="DD/MM/YYYY" maxlength="10" autocomplete="off">
            </div>
            <div class="kcfh-schedule-time-picker">
              <label for="<?php echo esc_attr($time_field); ?>"><?php esc_html_e('Time', 'kcfh'); ?></label>
              <input type="text" class="kcfh-schedule-time" id="<?php echo esc_attr($time_field); ?>"
                name="<?php echo esc_attr($time_field); ?>" value="<?php echo esc_attr($timestamp ? wp_date('g:i A', $timestamp) : ''); ?>"
                placeholder="2:30 PM" maxlength="12" autocomplete="off" spellcheck="false" role="combobox"
                aria-expanded="false" aria-autocomplete="none" aria-controls="<?php echo esc_attr($time_options); ?>"
                aria-describedby="kcfh-schedule-help">
              <div class="kcfh-schedule-time-options" id="<?php echo esc_attr($time_options); ?>" role="listbox"
                aria-label="<?php echo esc_attr(__('Quarter-hour times', 'kcfh')); ?>" hidden></div>
            </div>
          </div>
        </fieldset>
      <?php endforeach; ?>
    </div>
    <p class="description" id="kcfh-schedule-help">
      <?php
      printf(esc_html__('Time zone: %s. Click the time to choose a 15-minute slot, or type an exact time such as 2:37 PM. To clear a start or end, leave its date and time blank.', 'kcfh'), esc_html(wp_timezone()->getName()));
      ?>
    </p>
    <?php
  }


  public static function render_client_details($post){
    $dob  = get_post_meta($post->ID, '_kcfh_dob', true);
    $dod  = get_post_meta($post->ID, '_kcfh_dod', true);
    $show_gallery = get_post_meta($post->ID, '_kcfh_show_in_gallery', true);


    // For existing posts with no meta yet, treat as "true" in the UI
    $show_checked = ($show_gallery === '' || $show_gallery === '1');
    ?>

      <label>
        <input type="checkbox"
               name="kcfh_show_in_gallery"
               value="1"
               <?php checked($show_checked, true); ?>>
          Show this client in public gallery
      </label>

      <br><!-- New Line -->

      <p>
        <label for="kcfh_dob">Date of Birth</label><br>
        <input type="date" id="kcfh_dob" name="kcfh_dob" value="<?= esc_attr($dob); ?>">
      </p>

      <p>
        <label for="kcfh_dod">Date of Death</label><br>
        <input type="date" id="kcfh_dod" name="kcfh_dod" value="<?= esc_attr($dod); ?>">
      </p>

    <?php
  }

#endregion









#region Save Meta Function
  public static function save_meta($post_id) {
    if (!isset($_POST['kcfh_client_nonce']) || !wp_verify_nonce($_POST['kcfh_client_nonce'], 'kcfh_client_save')) return;
    if (!current_user_can('edit_post', $post_id)) return;
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;

    $dob = isset($_POST['kcfh_dob']) ? sanitize_text_field($_POST['kcfh_dob']) : '';
    $dod = isset($_POST['kcfh_dod']) ? sanitize_text_field($_POST['kcfh_dod']) : '';
    update_post_meta($post_id, '_kcfh_dob', $dob);
    update_post_meta($post_id, '_kcfh_dod', $dod);

    $image_position_x = isset($_POST['kcfh_image_position_x'])
      ? self::normalise_image_position(wp_unslash($_POST['kcfh_image_position_x']))
      : 50;
    $image_position_y = isset($_POST['kcfh_image_position_y'])
      ? self::normalise_image_position(wp_unslash($_POST['kcfh_image_position_y']))
      : 50;
    $image_zoom = isset($_POST['kcfh_image_zoom'])
      ? self::normalise_image_zoom(wp_unslash($_POST['kcfh_image_zoom']))
      : 100;

    update_post_meta($post_id, self::META_IMAGE_POSITION_X, $image_position_x);
    update_post_meta($post_id, self::META_IMAGE_POSITION_Y, $image_position_y);
    update_post_meta($post_id, self::META_IMAGE_ZOOM, $image_zoom);

    //update show in gellery checkbox
    $show_gallery = isset($_POST['kcfh_show_in_gallery']) ? '1' : '0';
    update_post_meta($post_id, '_kcfh_show_in_gallery', $show_gallery);

    // Route editor assignments through the same validation as VOD Manager.
    if (isset($_POST['kcfh_asset_id']) && is_string($_POST['kcfh_asset_id'])) {
        $new_asset_id = sanitize_text_field(wp_unslash($_POST['kcfh_asset_id']));
        if ($new_asset_id !== (string) get_post_meta($post_id, self::KCFH_ASSET_ID, true)) {
            $assignment = VOD_Assignment::set_client_vod((int) $post_id, $new_asset_id);
            if (is_wp_error($assignment)) {
                add_filter('redirect_post_location', static function ($url) {
                    return add_query_arg('kcfh_replay_failed', '1', $url);
                });
            }
        }
    }

  }
  #endregion

  public static function save_stream_window($post_id): void {
    $nonce = $_POST['kcfh_stream_window_nonce'] ?? '';
    if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'kcfh_stream_window') ||
        !current_user_can('edit_post', $post_id) || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    if (isset($_POST['kcfh_live_start_time']) || isset($_POST['kcfh_live_end_time'])) {
      $start_input = self::schedule_time_to_local_input($_POST['kcfh_live_start_date'] ?? null, $_POST['kcfh_live_start_time'] ?? null);
      $end_input = self::schedule_time_to_local_input($_POST['kcfh_live_end_date'] ?? null, $_POST['kcfh_live_end_time'] ?? null);
    } elseif (isset($_POST['kcfh_live_start_date']) || isset($_POST['kcfh_live_end_date'])) {
      // Accept split hour/minute fields from an editor already open before the update.
      $start_input = self::schedule_fields_to_local_input($_POST['kcfh_live_start_date'] ?? null, $_POST['kcfh_live_start_hour'] ?? null, $_POST['kcfh_live_start_minute'] ?? null, $_POST['kcfh_live_start_period'] ?? null);
      $end_input = self::schedule_fields_to_local_input($_POST['kcfh_live_end_date'] ?? null, $_POST['kcfh_live_end_hour'] ?? null, $_POST['kcfh_live_end_minute'] ?? null, $_POST['kcfh_live_end_period'] ?? null);
    } elseif (isset($_POST['kcfh_live_start_local'], $_POST['kcfh_live_end_local'])) {
      // Accept the old form if an editor was already open during the update.
      $start_input = $_POST['kcfh_live_start_local'];
      $end_input = $_POST['kcfh_live_end_local'];
      $start_input = is_string($start_input) ? trim(wp_unslash($start_input)) : null;
      $end_input = is_string($end_input) ? trim(wp_unslash($end_input)) : null;
    } else {
      return;
    }
    $start_utc = self::local_input_to_utc_ts($start_input);
    $end_utc = self::local_input_to_utc_ts($end_input);
    if (($start_input !== '' && !$start_utc) || ($end_input !== '' && !$end_utc) ||
        ($start_utc && $end_utc && $end_utc <= $start_utc)) {
      add_filter('redirect_post_location', static function ($url) {
        return add_query_arg('kcfh_schedule_invalid', '1', $url);
      });
      return;
    }
    if (!VOD_Assignment::acquire_lock()) {
      self::booking_notice('Stream schedule not changed. Another stream update is running; please save again shortly.', true);
      return;
    }
    try {
      $publishing = !empty(self::$newly_published[$post_id]);
      unset(self::$newly_published[$post_id]);
      $changed = $start_utc !== (int) get_post_meta($post_id, self::META_START_AT, true) ||
        $end_utc !== (int) get_post_meta($post_id, self::META_END_AT, true);
      $conflict = ($changed || $publishing) ? Live_Scheduler::booking_conflict((int) $post_id, $start_utc, $end_utc) : [];
      if ($conflict) {
        $other = $conflict['client'];
        $other_title = current_user_can('edit_post', $other) ? get_the_title($other) : '';
        $other_start = (int) get_post_meta($other, self::META_START_AT, true);
        $other_end = (int) get_post_meta($other, self::META_END_AT, true);
        $details = 'Requested: ' . self::describe_booking($start_utc, $end_utc) . '. ' .
          ($other_title ?: 'Other service') . ': ' . self::describe_booking($other_start, $other_end) . '.';
        if ($conflict['blocking']) {
          // A previously saved draft window must not become active on publication.
          if ($publishing) {
            update_post_meta($post_id, self::META_START_AT, 0);
            update_post_meta($post_id, self::META_END_AT, 0);
          }
          self::booking_notice('Cannot schedule this stream: the shared channel is already booked. ' . $details .
            ($publishing ? ' The client was published without a stream schedule.' : ' The previous schedule was kept.'), true);
          return;
        }
        self::booking_notice('Stream schedule saved, but an earlier service has no end time. Confirm the shared channel is free before starting. ' . $details, false);
      }
      update_post_meta($post_id, self::META_START_AT, $start_utc);
      update_post_meta($post_id, self::META_END_AT, $end_utc);
    } finally {
      VOD_Assignment::release_lock();
    }
    if (get_post_status($post_id) === 'publish') Live_Scheduler::reschedule_for_client($post_id, $start_utc, $end_utc);
  }

  private static function normalise_image_position($value): int {
    if ($value === '' || !is_numeric($value)) {
      return 50;
    }

    return max(0, min(100, (int) round((float) $value)));
  }

  private static function normalise_image_zoom($value): int {
    if ($value === '' || !is_numeric($value)) {
      return 100;
    }

    return max(100, min(200, (int) round((float) $value)));
  }


  private static function schedule_time_to_local_input($date, $time): ?string {
    if (!is_string($time)) return null;
    $time = trim(wp_unslash($time));
    if ($time === '') return self::schedule_fields_to_local_input($date, '', '', '');
    if (!preg_match('~\A(0?[1-9]|1[0-2]):([0-5][0-9])[ \t]*([ap]m)\z~i', $time, $parts)) return null;
    return self::schedule_fields_to_local_input($date, $parts[1], $parts[2], strtolower($parts[3]));
  }

  private static function schedule_fields_to_local_input($date, $hour, $minute, $period): ?string {
    if (!is_string($date) || !is_string($hour) || !is_string($minute)) return null;
    $date = trim(wp_unslash($date));
    $hour = trim(wp_unslash($hour));
    $minute = trim(wp_unslash($minute));
    if ($date === '' && $hour === '' && $minute === '') return '';
    if (!in_array($period, ['am', 'pm'], true) ||
        !preg_match('~\A([0-9]{1,2})/([0-9]{1,2})/([0-9]{4})\z~', $date, $date_parts) ||
        !preg_match('~\A(0?[1-9]|1[0-2])\z~', $hour) ||
        !preg_match('~\A[0-5]?[0-9]\z~', $minute) ||
        !checkdate((int) $date_parts[2], (int) $date_parts[1], (int) $date_parts[3])) {
      return null;
    }
    $hour_24 = (int) $hour % 12 + ($period === 'pm' ? 12 : 0);
    return sprintf('%04d-%02d-%02dT%02d:%02d', $date_parts[3], $date_parts[2], $date_parts[1], $hour_24, (int) $minute);
  }


  private static function local_input_to_utc_ts($input) {
    if (!$input) return 0;
    try {
        $tz    = wp_timezone(); // uses Settings → General timezone (e.g., Pacific/Auckland)
        $local = \DateTime::createFromFormat('!Y-m-d\TH:i', $input, $tz);
        if (!$local || $local->format('Y-m-d\TH:i') !== $input) return 0;

        // Move to UTC and return Unix timestamp
        $local->setTimezone(new \DateTimeZone('UTC'));
        return (int) $local->format('U');
    } catch (\Throwable $e) {
        error_log('[KCFH] local_input_to_utc_ts error: ' . $e->getMessage());
        return 0;
    }
}

        private static function GetPostsWithAssetIDS(): array{
          $assigned_ids = [];
          $assigned_posts = get_posts([
            'post_type'      => self::POST_TYPE, // post tyle slug
            'posts_per_page' => -1, // number of posts to query -1 for all
            'fields'         => 'ids', // post fields to query - Id returns an array of post ID's int[]
            'no_found_rows'  => true, // whether to skip counting the total rows found, enabling can improve performance
            'meta_query'     => [
              // an associative array of meta query arguments
              //only return posts that have the _kcfh_asset_id meta key
              [ 'key' => self::KCFH_ASSET_ID, //key - custom field key //------------------ !!!!!!!!!!!!!!!!!! hard coded check, can't scale easily!!!!!!!!!!!!!!!!
              'compare' => 'EXISTS' ]],  // compare - Operattor to test
          ]);


          foreach ($assigned_posts as $cid) { // loops through each client
            $aid = get_post_meta($cid, self::KCFH_ASSET_ID, true);
            //if there is an asset id add it to the array
            if ($aid) $assigned_ids[$aid] = (int)$cid;
          }
          return $assigned_posts;
        }

}


 /* new assingment
  if ($new_asset_id !== $old_asset_id) {
    $res = \KCFH\Streaming\Core::assign_vod_to_client($post_id, $new_asset_id);
    if (is_wp_error($res)) {
      error_log('[KCFH] VOD assign via client save failed: ' . $res->get_error_message());
    }
  }
*/

/* old assignment



*/

