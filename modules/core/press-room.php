<?php
/** Release post type, client newsrooms and the native editorial publication gate. */
if (!defined('ABSPATH')) { exit; }

function hmpd_pressroom_register() {
  register_post_type('hmpd_release', [
    'labels'=>['name'=>'Press Releases','singular_name'=>'Press Release'],
    'public'=>true,'has_archive'=>'press-releases','rewrite'=>['slug'=>'press-releases'],
    'supports'=>['title','editor','excerpt','thumbnail','revisions'],
    'show_in_rest'=>true,'menu_icon'=>'dashicons-media-document'
  ]);
  register_taxonomy('hmpd_client','hmpd_release', [
    'labels'=>['name'=>'Clients','singular_name'=>'Client'],
    'hierarchical'=>true,'public'=>true,'show_in_rest'=>true,
    'rewrite'=>['slug'=>'client']
  ]);
}
add_action('init','hmpd_pressroom_register');

function hmpd_pressroom_card($id) {
 $source = esc_url(get_post_meta($id,'_hmpd_source_url',true));
 $date = get_post_meta($id,'_hmpd_release_date',true);
 $link = get_permalink($id);
 $excerpt=get_the_excerpt($id);
 $html='<article class="hm-card"><p class="hm-date">'.esc_html($date).'</p><h3><a href="'.esc_url($link).'">'.esc_html(get_the_title($id)).'</a></h3><p>'.esc_html($excerpt).'</p>';
 if($source) $html.='<a class="hm-source" href="'.$source.'" target="_blank" rel="noopener noreferrer">View original distribution ↗</a>';
 return $html.'</article>';
}
function hmpd_pressroom_shortcode($atts) {
 $atts=shortcode_atts(['client'=>''],$atts,'hmpd_pressroom');
 $slug=sanitize_title($atts['client']);
 $term=$slug!=='' ? get_term_by('slug',$slug,'hmpd_client') : false;
 if(!$term) return '<p>Media collection is being prepared.</p>';
 wp_enqueue_style('hmpd-pressroom',hmpd_asset_url('core/pressroom.css'),[],HMPD_VERSION);
 $q=new WP_Query(hmpd_newsroom_query_args(30,(int)$term->term_id));
 $email=(string)hmpd_setting('contact_email');
 $logo=(string)hmpd_setting('logo_url');
 $org=(string)hmpd_setting('organization_name');
 $out='<section class="hm-pressroom"><div class="hm-kicker">'.($logo?'<img class="hm-brand-mark" src="'.esc_url($logo).'" alt="'.esc_attr($org).'" /> ':'').'OFFICIAL MEDIA MATERIALS</div><div class="hm-hero"><h1>'.esc_html($term->name).'</h1><p>Approved press releases and media resources.'.($email?' For editorial inquiries or original-resolution images, contact <a href="mailto:'.esc_attr($email).'">'.esc_html($email).'</a>.':'').'</p></div><div class="hm-card-list">';
 while($q->have_posts()){$q->the_post();$out.=hmpd_pressroom_card(get_the_ID());}
 wp_reset_postdata();return $out.'</div></section>';
}
add_shortcode('hmpd_pressroom','hmpd_pressroom_shortcode');
// Pages created before 1.0.1 use the original shortcode name; only those installations keep it.
add_action('init',function(){if(get_option('hmpd_legacy_shortcode'))add_shortcode('hm_pressroom','hmpd_pressroom_shortcode');},31);

// Local editorial review uses existing WordPress users and capabilities.
/**
 * Publisher sign-off granted by a Press Desk publish screen after its own nonce and
 * confirmation checks, for one release within the current request only.
 */
function hmpd_editorial_signoff(int $release_id, ?bool $grant = null): bool {
 static $granted = [];
 if ($grant === true) $granted[$release_id] = true;
 elseif ($grant === false) unset($granted[$release_id]);
 return isset($granted[$release_id]);
}
function hmpd_explicit_editorial_approval(int $release_id = 0): bool {
 if (!current_user_can('publish_posts')) return false;
 if ($release_id && hmpd_editorial_signoff($release_id)) return true;
 $nonce = isset($_POST['hm_review_nonce']) ? sanitize_text_field(wp_unslash($_POST['hm_review_nonce'])) : '';
 return $nonce !== '' && isset($_POST['hm_approve_release']) &&
  (wp_verify_nonce($nonce, 'hmpd_release_review') || wp_verify_nonce($nonce, 'hm_release_review')) &&
  sanitize_key(wp_unslash($_POST['hm_approve_release']))==='1';
}
add_action('add_meta_boxes_hmpd_release', function() {
 add_meta_box('hm-editorial-review','Editorial approval',function($post) {
  echo '<p>Save as <strong>Draft</strong> while preparing copy and assets. Submit as <strong>Pending Review</strong> when ready.</p><p>An authorized publisher must review the exact copy, sources, dates and downloads, explicitly approve below, then Publish. Drafts and pending releases remain private.</p>';
  wp_nonce_field('hmpd_release_review','hm_review_nonce');
  if($post->post_status!=='publish') echo '<p><label><input type="checkbox" name="hm_approve_release" value="1"> I explicitly approve this release for public publication.</label></p><p>Publication requires a previously saved Pending Review state.</p>';
  else echo '<p>This release is already public. Changes to its copy require explicit approval below; otherwise the release returns to Pending Review.</p><p><label><input type="checkbox" name="hm_approve_release" value="1"> I explicitly approve this correction for publication.</label></p>';
 },'hmpd_release','side','high');
});
add_filter('wp_insert_post_data', function($data,$postarr) {
 if (($data['post_type'] ?? '')!=='hmpd_release' || !in_array($data['post_status'],['publish','future'],true)) return $data;
 $old=!empty($postarr['ID']) ? get_post_status((int)$postarr['ID']) : false;
 $changed=$old==='publish' && isset($data['post_content']) && wp_unslash($data['post_content'])!==get_post((int)$postarr['ID'])->post_content;
 $approval=!empty($postarr['ID']) ? get_post_meta((int)$postarr['ID'],'_hmpd_editorial_approval',true) : [];
 $scheduled_approved=$old==='future' && $data['post_status']==='publish' && is_array($approval) &&
  !empty($approval['user_id']) && user_can((int)$approval['user_id'],'publish_posts') &&
  isset($approval['content_sha256']) && hash_equals($approval['content_sha256'],hash('sha256',wp_unslash($data['post_content'])));
 $existing_public=$old==='publish' && $data['post_status']==='publish' && !$changed;
 $explicit_approved=in_array($old,['pending','publish'],true) && hmpd_explicit_editorial_approval((int)($postarr['ID'] ?? 0));
 if(!$existing_public && !$explicit_approved && !$scheduled_approved) $data['post_status']='pending';
 return $data;
},10,2);
add_action('save_post_hmpd_release',function($id,$post,$update) {
 if(in_array($post->post_status,['publish','future'],true) && hmpd_explicit_editorial_approval((int)$id)) {
  update_post_meta($id,'_hmpd_editorial_approval',['user_id'=>get_current_user_id(),'approved_at'=>gmdate('c'),'content_sha256'=>hash('sha256',$post->post_content)]);
 }
},10,3);

// Classic editing keeps the explicit approval and publication in one native request.
add_filter('use_block_editor_for_post_type',function($use,$type){return $type==='hmpd_release' ? false : $use;},10,2);

/**
 * Classic Editor assets for Press Releases, with readable editor text. Applies only to the
 * hmpd_release editor in wp-admin; never changes content, approvals or public styles.
 */
add_action('admin_enqueue_scripts', function ($hook) {

    if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
        return;
    }

    $screen = get_current_screen();

    if (!$screen || $screen->post_type !== 'hmpd_release') {
        return;
    }

    wp_enqueue_editor();
    wp_enqueue_script('editor');
    wp_enqueue_script('quicktags');
    wp_enqueue_style('hmpd-editor-contrast', hmpd_asset_url('core/editor-contrast.css'), [], HMPD_VERSION);

}, 20);