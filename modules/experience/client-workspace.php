<?php
/** Private multi-organization newsroom. Individual WP contacts, no shared corporate passwords. */
if (!defined('ABSPATH')) exit;

function hmcp_workspace_term_ids($uid = 0) {
    $uid = $uid ?: get_current_user_id();
    $ids = user_can($uid, HMPD_CAP_OPERATE)
      ? get_terms(['taxonomy'=>'hmpd_client','hide_empty'=>false,'fields'=>'ids'])
      : (array) get_user_meta($uid,'_hmpd_review_clients',true);
    if (is_wp_error($ids)) return [];
    return array_values(array_unique(array_filter(array_map('intval',(array)$ids))));
}
function hmcp_workspace_account_status($term_id) {
    $value = get_term_meta((int)$term_id,'_hmcp_account_status',true);
    if (!$value) $value = (string) apply_filters('hmpd_default_account_status', 'pending', (int)$term_id);
    return in_array($value,['active','grace','pending','paused'],true)?$value:'pending';
}
function hmcp_workspace_account_allowed($term_id, $uid = 0) {
    $uid=$uid ?: get_current_user_id();
    if (!$uid || !$term_id || !term_exists((int)$term_id,'hmpd_client')) return false;
    if (user_can($uid,HMPD_CAP_OPERATE)) return true;
    return hmpd_user_can_review($uid) && in_array((int)$term_id,hmcp_workspace_term_ids($uid),true)
      && in_array(hmcp_workspace_account_status($term_id),['active','grace'],true);
}
function hmcp_workspace_post_allowed($id,$uid=0) {
    $uid=$uid ?: get_current_user_id();
    if (!$uid || get_post_type($id)!=='hmpd_release' || !function_exists('hmpd_review_can_access') || !hmpd_review_can_access($id,$uid)) return false;
    $terms=wp_get_object_terms($id,'hmpd_client',['fields'=>'ids']);
    if (is_wp_error($terms) || !$terms) return false;
    foreach ($terms as $term_id) if (!hmcp_workspace_account_allowed((int)$term_id,$uid)) return false;
    return true;
}
function hmcp_workspace_can_edit($id,$uid=0) {
    $uid=$uid ?: get_current_user_id();
    if (!hmcp_workspace_post_allowed($id,$uid)) return false;
    if (!in_array(get_post_status($id),['draft','pending'],true)) return false;
    if (get_post_meta($id,'_hmpd_archival_immutable',true)) return false;
    return user_can($uid,HMPD_CAP_OPERATE) || user_can($uid,'hmcp_edit_client');
}
function hmcp_workspace_page_top($title,$active='') {
    $user=wp_get_current_user();
    if (function_exists('wp_enqueue_editor') && preg_match('#^my-newsroom/edit/#',hmpd_request_path())) wp_enqueue_editor();
    $logo=(string)hmpd_setting('logo_url');
    status_header(200); ?>
<!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive">
<title><?php echo esc_html($title.' · '.hmpd_brand()); ?></title>
<?php hmpd_print_style('hmpd-press-center', 'experience/press-center.css'); ?>
<?php wp_enqueue_script('hmpd-client-workspace', hmpd_asset_url('experience/client-workspace.js'), [], HMPD_VERSION, ['in_footer' => true]); ?>
<?php wp_head(); ?></head><body class="hmcp-private"><header class="hmcp-private-header"><div class="hmcp-wrap hmcp-private-head">
<a class="hmcp-brand hmcp-brand-original" href="<?php echo esc_url(home_url('/my-newsroom/')); ?>"><?php if($logo): ?><img alt="" src="<?php echo esc_url($logo); ?>" width="38" height="38"><?php endif; ?><?php echo esc_html(hmpd_brand()); ?> <span>PRIVATE PRESS DESK</span></a>
<nav aria-label="Private desk"><a href="<?php echo esc_url(home_url('/my-newsroom/')); ?>">My desk</a>
<a href="<?php echo esc_url(hmpd_newsroom_home_url()); ?>">Public press center</a>
<?php if(current_user_can(HMPD_CAP_OPERATE)): ?><a href="<?php echo esc_url(admin_url('tools.php?page=hmcp-organizations')); ?>">Manage access</a><?php endif; ?>
<a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Sign out</a></nav></div></header>
<main class="hmcp-wrap hmcp-dashboard"><p class="hmcp-eyebrow">RESTRICTED · <?php echo esc_html($user->display_name); ?></p><h1><?php echo esc_html($title); ?></h1>
<?php }
function hmcp_workspace_page_bottom() { ?>
<p class="hmcp-small">All edits, reviews and approvals are version-controlled. Questions? <a href="mailto:<?php echo esc_attr(hmpd_contact_email()); ?>"><?php echo esc_html(hmpd_contact_email()); ?></a>.</p>
</main><footer class="hmcp-private-footer"><div class="hmcp-wrap"><?php echo esc_html(hmpd_brand()); ?> · Private press desk · No public distribution of drafts</div></footer><?php wp_footer(); ?></body></html>
<?php }
function hmcp_workspace_selected_account() {
    $ids=hmcp_workspace_term_ids();
    $allowed=array_values(array_filter($ids,'hmcp_workspace_account_allowed'));
    if (!$allowed) return 0;
    $requested=isset($_GET['account'])?absint($_GET['account']):0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
    return $requested && in_array($requested,$allowed,true)?$requested:($allowed[0] ?? 0);
}
function hmcp_client_dashboard() {
    if (!hmcp_ready()) return;
    $path=hmpd_request_path();
    if ($path!=='my-newsroom') return;
    if (!in_array(hmpd_request_method(),['GET','HEAD'],true)) {status_header(405);exit;}
    nocache_headers();header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex,nofollow,noarchive');
    if (!is_user_logged_in()) {auth_redirect();exit;}
    if (!hmpd_user_can_review(get_current_user_id()) && !current_user_can(HMPD_CAP_OPERATE)) {status_header(403);wp_die('No client membership is assigned.','Private desk',['response'=>403]);}
    $ids=hmcp_workspace_term_ids();
    $available=array_values(array_filter($ids,'hmcp_workspace_account_allowed'));
    hmcp_workspace_page_top('Your organization desk');
    if (!$available) {echo '<p>Account access has not yet been activated. Please contact the '.esc_html(hmpd_brand()).' team.</p>';hmcp_workspace_page_bottom();exit;}
    $account=hmcp_workspace_selected_account();$term=get_term($account,'hmpd_client');
    if ($term && !is_wp_error($term)) echo '<h2>'.esc_html($term->name).' <small>· '.esc_html(ucfirst(hmcp_workspace_account_status($account))).'</small></h2>';
    if (count($available)>1) {
        echo '<nav class="hmcp-account-switch" aria-label="Choose organization">';
        foreach ($available as $id) { $t=get_term($id,'hmpd_client');if(!$t||is_wp_error($t))continue;
          echo '<a '.($id===$account?'aria-current="page" ':'').'href="'.esc_url(add_query_arg('account',$id,home_url('/my-newsroom/'))).'">'.esc_html($t->name).'</a>';
        } echo '</nav>';
    }
    echo '<p class="hmcp-lead">Your organization’s releases and confidential editorial workflow. <strong>Review</strong> and <strong>Edit</strong> are the primary actions. Published releases remain separate from drafts.</p>';
    $posts=get_posts(['post_type'=>'hmpd_release','post_status'=>['publish','draft','pending','future'], 'numberposts'=>-1,'orderby'=>'modified','order'=>'DESC',
      // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a client desk lists only its own room
      'tax_query'=>[['taxonomy'=>'hmpd_client','field'=>'term_id','terms'=>[$account],'include_children'=>false]]]);
    $published=[];$drafts=[];
    foreach($posts as $p) {
        if (!hmcp_workspace_post_allowed($p->ID)) continue;
        if ($p->post_status==='publish') {if(hmpd_newsroom_public_release($p->ID))$published[]=$p;}else $drafts[]=$p;
    }
    echo '<div class="hmcp-dash-summary"><span><strong>'.count($drafts).'</strong> In review</span><span><strong>'.count($published).'</strong> Published</span></div>';
    echo '<section><h2>Review &amp; edit</h2><div class="hmcp-dash-list">';
    if (!$drafts) echo '<p>No current drafts for this organization.</p>';
    foreach($drafts as $p) {
        $id=(int)$p->ID;$url=home_url('/my-newsroom/article/'.$id.'/');
        $editor=home_url('/my-newsroom/edit/'.$id.'/');
        $planning=function_exists('hmpd_review_purpose') && hmpd_review_purpose($id)==='pitch_options';
        $status=$planning?'Planning only':($p->post_status==='pending'?'Pending review':'Draft');
        echo '<article class="hmcp-dash-row"><div><span class="hmcp-status hmcp-status-pending">'.esc_html($status).'</span><h3>'.esc_html($p->post_title).'</h3><p>'.esc_html(wp_trim_words(wp_strip_all_tags($p->post_excerpt),22,'…')).'</p></div><div class="hmcp-dash-actions">';
        echo '<a class="hmcp-view-link" href="'.esc_url($url).'">Open article · review / approve</a>';
        if (current_user_can(HMPD_CAP_OPERATE)) echo '<a class="hmcp-view-link" href="'.esc_url(home_url('/my-newsroom/publish/'.$id.'/')).'">Publish checks</a>';
        if(hmcp_workspace_can_edit($id)) echo '<a class="hmcp-view-link" href="'.esc_url($editor).'">Edit post</a>';
        echo '<button type="button" class="hmcp-copy-link" data-share="'.esc_attr($url).'">Copy private article link</button>';
        echo '</div></article>';
    }
    echo '</div></section><section><h2>Published releases</h2><div class="hmcp-dash-list">';
    if (!$published) echo '<p>No published releases for this organization yet.</p>';
    foreach($published as $p) {
        echo '<article class="hmcp-dash-row"><div><span class="hmcp-status hmcp-status-live">Published</span><h3>'.esc_html($p->post_title).'</h3><p>'.esc_html(hmcp_release_date($p->ID)).'</p></div><div class="hmcp-dash-actions"><a class="hmcp-view-link" href="'.esc_url(get_permalink($p->ID)).'">Read release ↗</a><button class="hmcp-copy-link" type="button" data-share="'.esc_attr(get_permalink($p->ID)).'">Copy public share link</button></div></article>';
    }
    echo '</div></section><p><a href="'.esc_url(home_url('/client-access/')).'">Invite another authorized colleague</a> · Links require an approved organization login. Copying a link never exposes a draft to the public.</p>';
    hmcp_workspace_page_bottom();exit;
}

function hmcp_workspace_edit_route() {
    if (!hmcp_ready()) return;
    $path=hmpd_request_path();
    if (!preg_match('#^my-newsroom/edit/([0-9]+)$#',$path,$m)) return;
    nocache_headers();header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex,nofollow,noarchive');
    if(!is_user_logged_in()){auth_redirect();exit;}
    $id=absint($m[1]);
    if(!hmcp_workspace_can_edit($id)){status_header(403);wp_die('This post is not available for editing by this organization.','Private editor',['response'=>403]);}
    $p=get_post($id);$version=hash('sha256',$p->post_title."\n".$p->post_content."\n".$p->post_excerpt);
    $notice='';
    if(hmpd_request_method()==='POST') {
      check_admin_referer('hmcp_edit_'.$id,'hmcp_edit_nonce');
      $submitted=sanitize_text_field(wp_unslash($_POST['hmcp_version'] ?? ''));
      if(!hash_equals($version,$submitted)){status_header(409);wp_die('This post changed. Reload before saving your edits.','Version changed',['response'=>409]);}
      $title=sanitize_text_field(wp_unslash($_POST['hmcp_title'] ?? ''));
      $body=wp_kses_post(wp_unslash($_POST['hmcp_body'] ?? ''));
      $excerpt=sanitize_textarea_field(wp_unslash($_POST['hmcp_excerpt'] ?? ''));
      if(!$title || !trim(wp_strip_all_tags($body))){status_header(400);wp_die('A title and substantive article body are required.','Invalid draft',['response'=>400]);}
      $next=wp_update_post(['ID'=>$id,'post_title'=>wp_slash($title),'post_content'=>wp_slash($body),'post_excerpt'=>wp_slash($excerpt),'post_status'=>get_post_status($id)],true);
      if(is_wp_error($next)){status_header(409);wp_die(esc_html($next->get_error_message()),'Save rejected',['response'=>409]);}
      if(function_exists('hmpd_review_event'))hmpd_review_event($id,['type'=>'client_edit','version_sha256'=>hash('sha256',$body),'note'=>'Scoped front-end editor: previously accepted version requires re-review.']);
      wp_safe_redirect(home_url('/my-newsroom/edit/'.$id.'/?saved=1'));exit;
    }
    hmcp_workspace_page_top('Edit: '.$p->post_title);
    if(!empty($_GET['saved']))echo '<div class="hmcp-dash-notice">Saved. The current version must be reviewed again before publication.</div>';
    echo '<p class="hmcp-lead">Restricted article editor · '.esc_html(ucfirst($p->post_status)).'. Editing published or immutable releases is not allowed. Your changes keep the current draft private.</p>';
    echo '<form method="post" class="hmcp-editor">';wp_nonce_field('hmcp_edit_'.$id,'hmcp_edit_nonce');
    echo '<input type="hidden" name="hmcp_version" value="'.esc_attr($version).'">';
    echo '<label>Headline<input name="hmcp_title" required maxlength="220" value="'.esc_attr($p->post_title).'"></label>';
    echo '<label>Summary<textarea name="hmcp_excerpt" rows="3">'.esc_textarea($p->post_excerpt).'</textarea></label>';
    echo '<label>Article body · Restricted WordPress editor</label>';
    wp_editor($p->post_content,'hmcp_body_editor',['textarea_name'=>'hmcp_body','media_buttons'=>false,'textarea_rows'=>20,'quicktags'=>true,'tinymce'=>['menubar'=>false,'toolbar1'=>'bold italic bullist numlist link unlink undo redo','toolbar2'=>'','plugins'=>'lists link paste']]);
    echo '<div class="hmcp-editor-actions"><button type="submit" class="hmcp-button">Save draft</button><a class="hmcp-button-alt" href="'.esc_url(home_url('/my-newsroom/article/'.$id.'/')).'">Review / approve this version</a><a href="'.esc_url(home_url('/my-newsroom/')).'">Back to desk</a></div></form>';
    hmcp_workspace_page_bottom();exit;
}
add_action('template_redirect','hmcp_workspace_edit_route',-120);


function hmcp_workspace_publish_route() {
    if(!hmcp_ready())return;
    $path=hmpd_request_path();
    if(!preg_match('#^my-newsroom/publish/([0-9]+)$#',$path,$m))return;
    nocache_headers();header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex,nofollow,noarchive');
    if(!is_user_logged_in()){auth_redirect();exit;}
    if(!current_user_can(HMPD_CAP_OPERATE)){status_header(403);wp_die('Only a desk operator may publish.','Restricted',['response'=>403]);}
    $id=absint($m[1]);
    if(!hmcp_workspace_post_allowed($id)){status_header(404);wp_die('Release not found.','Not found',['response'=>404]);}
    $p=get_post($id);$status=$p->post_status;
    $snapshot=function_exists('hmpd_review_snapshot')?hmpd_review_snapshot($id):[];
    $client_approved=function_exists('hmpd_review_approval_valid') && hmpd_review_approval_valid($id,$snapshot);
    $hold=function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($id);
    $planning=function_exists('hmpd_review_purpose') && hmpd_review_purpose($id)==='pitch_options';
    $can_publish=$status==='pending' && !$hold && !$planning && $client_approved;
    if(hmpd_request_method()==='POST'){
      check_admin_referer('hmcp_publish_'.$id,'hmcp_publish_nonce');
      if(sanitize_key(wp_unslash($_POST['ack']??''))!=='on'){status_header(400);wp_die('Explicit publisher confirmation required.','Confirmation required',['response'=>400]);}
      if(!$can_publish){status_header(409);wp_die('Client approval, source verification or publication clearance is incomplete. The release stays private.','Not cleared',['response'=>409]);}
      hmpd_editorial_signoff($id,true);
      try { $result=wp_update_post(['ID'=>$id,'post_status'=>'publish'],true); }
      finally { hmpd_editorial_signoff($id,false); }
      if(is_wp_error($result)||get_post_status($id)!=='publish'||!hmpd_newsroom_public_release($id)){
         status_header(409);wp_die('Existing publication gate did not accept this release. Check the canonical review panel; do not bypass its restrictions.','Publication blocked',['response'=>409]);
      }
      wp_safe_redirect(get_permalink($id));exit;
    }
    hmcp_workspace_page_top('Publish checks: '.$p->post_title);
    echo '<p class="hmcp-lead">Publication can occur only after exact-version client approval, completed release metadata, source verification and a publisher editorial sign-off. No publication can bypass these gates.</p>';
    $release_date=(string)get_post_meta($id,'_hmpd_release_date',true);
    $category=(string)get_post_meta($id,'_hmpd_product_category',true);
    $release_terms=wp_get_object_terms($id,'hmpd_client',['fields'=>'ids']);
    $source=(string)get_post_meta($id,'_hmpd_source_url',true);
    $asset_ok=function_exists('hmpd_review_asset_integrity') && hmpd_review_asset_integrity($snapshot);
    $snapshot_ready=function_exists('hmpd_review_snapshot_complete') && hmpd_review_snapshot_complete($snapshot);
    $image=has_post_thumbnail($id) || (bool)get_post_meta($id,'_hmpd_assets',true);
    $checks=[
      ['Saved for editorial review',$status==='pending','Submit the article as Pending Review'],
      ['One issuing organization',!is_wp_error($release_terms)&&count($release_terms)===1,'Assign exactly one organization'],
      ['Article title and substantive copy',trim($p->post_title)!==''&&str_word_count(wp_strip_all_tags($p->post_content))>=35,'Complete the release article'],
      ['Release date',preg_match('/^\d{4}-\d{2}-\d{2}$/',$release_date)===1,'Set the release date in WordPress editorial settings'],
      ['Editorial category',trim($category)!=='','Fill in the product or press category'],
      ['Not a planning-only pitch',!$planning,'Pitch plans cannot be distributed as releases'],
      ['Client approved this exact saved version',$client_approved,'Client reviewer must approve the latest version'],
      ['Asset integrity verified',$asset_ok,'Repair missing or altered private media'],
      ['Complete release snapshot',$snapshot_ready,'Complete required metadata and content'],
      ['No source-verification or publication hold',!$hold,'Editorial owner must resolve and record each hold'],
    ];
    echo '<table class="hmcp-check-table"><thead><tr><th>Release requirement</th><th>Status</th><th>Resolution</th></tr></thead><tbody>';
    foreach($checks as $row) echo '<tr><td>'.esc_html($row[0]).'</td><td><span class="'.($row[1]?'hmcp-pass':'hmcp-blocked').'">'.($row[1]?'Ready':'Blocked').'</span></td><td>'.esc_html($row[2]).'</td></tr>';
    echo '<tr><td>Publisher evidence link</td><td>'.($source?'Provided':'Review').'</td><td>'.($source?'Verify the original date and accuracy':'For historical/third-party claims, provide the original source').'</td></tr>';
    echo '<tr><td>Featured visual</td><td>'.($image?'Available':'Missing').'</td><td>'.($image?'Preview image and usage rights':'Add a licensed featured image before promotion; this is an editorial warning, not a publication bypass').'</td></tr>';
    echo '</tbody></table>';
    if(!$can_publish)echo '<p class="hmcp-dash-notice hmcp-warning">No shortcut is available. Resolve upstream source/publication holds through the authorized editorial process, then obtain fresh client sign-off.</p>';
    if($can_publish){echo '<form method="post">';wp_nonce_field('hmcp_publish_'.$id,'hmcp_publish_nonce');
      echo '<p><label><input type="checkbox" name="ack" required> I confirm the approved copy, source attribution, dates and assets should now become public.</label></p>';
      echo '<button class="hmcp-button" type="submit">Publish approved release</button></form>';
    }else echo '<p><strong>Publication is blocked.</strong> Finish the listed review or source-verification requirements in the existing editorial system.</p>';
    echo '<p><a href="'.esc_url(home_url('/review/'.$id.'/')).'">Review this version →</a> · <a href="'.esc_url(admin_url('post.php?post='.$id.'&action=edit')).'">Editorial settings →</a></p>';
    hmcp_workspace_page_bottom();exit;
}
add_action('template_redirect','hmcp_workspace_publish_route',-121);

// A paused or unapproved paid workspace cannot use the older /review/{id} route as a bypass.
add_action('template_redirect',function(){
    if(!hmcp_ready() || !is_user_logged_in() || current_user_can(HMPD_CAP_OPERATE))return;
    $path=hmpd_request_path();
    if(!preg_match('#^review(?:/([0-9]+))?$#',$path,$m) && !preg_match('#^review-asset/([0-9]+)/#',$path,$m))return;
    if(!empty($m[1])){
      if(!hmcp_workspace_post_allowed((int)$m[1])){status_header(403);wp_die('Access to this client newsroom is unavailable.','Private review',['response'=>403]);}
    }else{
      $permitted=array_filter(hmcp_workspace_term_ids(),'hmcp_workspace_account_allowed');
      if(!$permitted){status_header(403);wp_die('No active organization workspace assigned.','Private review',['response'=>403]);}
    }
},-20500);


/** Private article view: canonical review action is POSTed to the existing /review/{id}/ endpoint.
 *  No second approval implementation, no generic public preview tokens, no capability bypass. */
function hmcp_workspace_article_route() {
    if (!hmcp_ready()) return;
    $path=hmpd_request_path();
    if (!preg_match('#^my-newsroom/article/([0-9]+)$#',$path,$match)) return;
    nocache_headers(); header('Cache-Control: private, no-store, max-age=0'); header('X-Robots-Tag: noindex,nofollow,noarchive');
    if (!is_user_logged_in()) { auth_redirect(); exit; }
    if (!in_array(hmpd_request_method(),['GET','HEAD'],true)) {status_header(405);exit;}
    $id=absint($match[1]);
    if (!hmcp_workspace_post_allowed($id)) {status_header(403);wp_die('This article is not assigned to an active organization you may review.','Restricted article',['response'=>403]);}
    $p=get_post($id);
    $snapshot=hmpd_review_snapshot($id);$version=hmpd_review_version($snapshot);
    $approved=hmpd_review_approval_valid($id,$snapshot);
    $planning=hmpd_review_purpose($id)==='pitch_options';
    $held=function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id);
    $is_archive=(bool)get_post_meta($id,'_hmpd_archival_immutable',true);
    $share=home_url('/my-newsroom/article/'.$id.'/');
    $review=home_url('/review/'.$id.'/');
    $can_edit=hmcp_workspace_can_edit($id);
    $can_approve=hmpd_is_genuine_client_reviewer(get_current_user_id(),$id)
       && $p->post_status==='pending' && !$held && !$is_archive
       && hmpd_review_snapshot_complete($snapshot) && hmpd_review_asset_integrity($snapshot);
    hmcp_workspace_page_top('Review article: '.$p->post_title);
    echo '<nav class="hmcp-article-toolbar" aria-label="Article actions">';
    echo '<a href="'.esc_url(home_url('/my-newsroom/')).'">← My organization desk</a>';
    echo '<a href="#article-copy">Review article</a>';
    if($can_edit) echo '<a href="#inline-edit">Edit post</a>';
    echo '<a href="#review-actions">Feedback &amp; approval</a>';
    if(current_user_can(HMPD_CAP_OPERATE))echo '<a href="'.esc_url(home_url('/my-newsroom/publish/'.$id.'/')).'">Publish checks</a>';
    echo '<button type="button" class="hmcp-copy-link" data-share="'.esc_attr($share).'">Copy private link</button>';
    echo '</nav><div class="hmcp-article-grid"><article class="hmcp-article-content" id="article-copy">';
    echo '<p class="hmcp-eyebrow">'.esc_html(strtoupper($p->post_status)).($planning?' · PITCH PLAN':' · PRESS ARTICLE').'</p>';
    echo '<h2>'.esc_html($p->post_title).'</h2>';
    echo '<p class="hmcp-article-byline">Proposed release date: '.esc_html($snapshot['release_date'] ?: 'Not set').' · Version '.esc_html(substr($version,0,14)).'</p>';
    if($p->post_excerpt)echo '<p class="hmcp-article-intro">'.esc_html($p->post_excerpt).'</p>';
    echo '<div class="hmcp-article-body">'.wp_kses_post($p->post_content).'</div>';
// Show the attachment section only when usable files exist.
$raw_assets = get_post_meta($id, '_hmpd_private_assets', true);
$assets = [];

if (is_array($raw_assets)) {
    foreach ($raw_assets as $item) {
        if (!is_array($item)) continue;

        $stored = $item['storage_file'] ?? null;

        if (
            !is_string($stored) ||
            !preg_match('/^[a-f0-9]{64}\.(?:png|jpg|pdf)$/D', $stored)
        ) {
            continue;
        }

        if (
            !function_exists('hmpd_private_exists') ||
            !hmpd_private_exists($stored)
        ) {
            continue;
        }

        $assets[] = $item;
    }
}    if($assets){echo '<section class="hmcp-private-assets"><h3>Private review attachments</h3><div class="hmcp-attachment-grid">';
    foreach ($assets as $asset) {
    // Ignore malformed attachment records rather than crash the review.
    if (
        !is_array($asset) ||
        empty($asset['storage_file']) ||
        !is_string($asset['storage_file'])
    ) {
        continue;
    }

    $asset['mime'] = is_string($asset['mime'] ?? null)
        ? $asset['mime']
        : '';

    $asset['caption'] = is_string($asset['caption'] ?? null)
        ? $asset['caption']
        : '';

    $asset['credit'] = is_string($asset['credit'] ?? null)
        ? $asset['credit']
        : '';

    $url = home_url('/review-asset/'.$id.'/'.$asset['storage_file']);
    echo '<figure>';        if(strpos($asset['mime'],'image/')===0) echo '<img loading="lazy" src="'.esc_url($url).'" alt="'.esc_attr($asset['caption']).'">';
        echo '<figcaption>'.(hmpd_is_publishable_sha($id,(string)($asset['sha256']??''))?'':'<strong>Not selected for publication. Stays private.</strong> ').esc_html($asset['caption']).'<small>'.esc_html($asset['credit']).'</small><a href="'.esc_url($url).'">Open protected asset ↗</a></figcaption></figure>';
      }echo '</div></section>';}
    echo '</article><aside class="hmcp-article-side" id="review-actions">';
    echo '<h2>Review &amp; decisions</h2><p class="hmcp-small">'.($approved?'Exact version client-approved.':'This version needs client approval.').'</p>';
    if($held) echo '<p class="hmcp-hold">Source verification hold: feedback is open, but approval and publication remain blocked.</p>';
    if($planning) echo '<p class="hmcp-hold">Planning-only item. Acceptance is not authorization to publish.</p>';
    if($is_archive) echo '<p>Immutable published archive; start a new announcement to propose changes.</p>';
    else {
      echo '<div class="hmcp-form-result" role="status" aria-live="polite"></div>';
      echo '<h3>Request changes</h3><form class="hmcp-article-review-form" method="post" action="'.esc_url($review).'">';
      wp_nonce_field('hmpd_client_review_'.$id,'hm_review_nonce');
      echo '<input type="hidden" name="hm_version" value="'.esc_attr($version).'"><label>Passage or asset<input type="text" name="hm_location" required maxlength="250" placeholder="Paragraph, image, headline…"></label>';
      echo '<label>Revision request<textarea name="hm_feedback" required rows="5" maxlength="10000"></textarea></label>';
      echo '<button class="hmcp-button" type="submit" name="hm_review_action" value="feedback">Record feedback</button></form>';
      if($can_approve) {
        echo '<h3>Approve this exact version</h3><form class="hmcp-article-review-form" method="post" action="'.esc_url($review).'">';
        wp_nonce_field('hmpd_client_review_'.$id,'hm_review_nonce');
        echo '<input type="hidden" name="hm_version" value="'.esc_attr($version).'"><label class="hmcp-check-label"><input type="checkbox" name="hm_explicit_approval" value="1" required>'.($planning?'Accept for planning only.':'Approve the displayed article, attachments and source references for editorial publication.').'</label>';
        echo '<button type="submit" name="hm_review_action" value="approve" class="hmcp-button">'.($planning?'Accept planning version':'Approve article').'</button></form>';
      } elseif(!$approved) echo '<p class="hmcp-small">Approval opens after the article is complete, source holds are cleared, and the item is pending review. Only an authorized client reviewer may approve.</p>';
    }

    // Show clean client-facing feedback without modifying stored records.
    $history = array_reverse(
        (array) get_post_meta($id, '_hmpd_review_event', false)
    );

    $visible_feedback = [];
    $seen_feedback = [];

    foreach ($history as $event) {
        if (!is_array($event) || ($event['type'] ?? '') !== 'feedback') {
            continue;
        }

        if (!is_string($event['feedback'] ?? null) ||
            trim($event['feedback']) === '') {
            continue;
        }

        $text = trim($event['feedback']);
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
        $normalized = strtolower(
            $normalized === null ? $text : $normalized
        );

        $location = strtolower(
            trim((string) ($event['location'] ?? ''))
        );

        $date = strtotime((string) ($event['at'] ?? ''));
        $day = $date ? gmdate('Y-m-d', $date) : '';

        $group = (int) ($event['actor_id'] ?? 0) . '|' .
            (string) ($event['version_sha256'] ?? '') . '|' .
            $location . '|' . $day;

        $is_duplicate = false;

        foreach ($seen_feedback[$group] ?? [] as $previous) {
            if ($previous === $normalized) {
                $is_duplicate = true;
                break;
            }

            // Treat near-identical long comments as accidental retries.
            if (
                strlen($normalized) > 200 &&
                abs(strlen($normalized) - strlen($previous)) <= 2 &&
                levenshtein(
                    substr($normalized, 0, 900),
                    substr($previous, 0, 900)
                ) <= 2
            ) {
                $is_duplicate = true;
                break;
            }
        }

        if ($is_duplicate) {
            continue;
        }

        $seen_feedback[$group][] = $normalized;
        $visible_feedback[] = $event;
    }

    if ($visible_feedback) {
        echo '<section class="hmcp-review-feedback">';
        echo '<h3>Editorial feedback</h3>';

        foreach (array_slice($visible_feedback, 0, 15) as $event) {
            $author = get_userdata(
                (int) ($event['actor_id'] ?? 0)
            );

            $name = $author ? $author->display_name : 'Reviewer';

            $location = is_string($event['location'] ?? null)
                ? $event['location']
                : 'General';

            $date = strtotime((string) ($event['at'] ?? ''));

            echo '<article style="margin:16px 0;padding:16px;border:1px solid #dce0e6;border-radius:8px">';

            echo '<p class="hmcp-small"><strong>' .
                esc_html($name) .
                '</strong>' .
                ($date
                    ? ' · ' . esc_html(wp_date('M j, Y', $date))
                    : '') .
                '</p>';

            echo '<p><strong>' .
                esc_html($location) .
                '</strong></p>';

            echo '<p style="white-space:pre-wrap;overflow-wrap:anywhere">' .
                esc_html($event['feedback']) .
                '</p>';

            echo '</article>';
        }

        echo '</section>';
    }

    // Full audit history remains accessible to desk operators.
    if (current_user_can(HMPD_CAP_OPERATE)) {
        echo '<p><a href="' .
            esc_url(add_query_arg('hm_audit', 'all', $review)) .
            '">Full internal decision audit →</a></p>';
    }
    if(current_user_can(HMPD_CAP_OPERATE)) echo '<p><a href="'.esc_url(home_url('/my-newsroom/publish/'.$id.'/')).'">Publisher readiness checks →</a></p>';
    echo '</aside></div>';
    if($can_edit){ echo '<section class="hmcp-inline-editor" id="inline-edit"><h2>Edit this article</h2><p>The restricted editor is embedded below. Saving changes requires another review and invalidates the previous accepted version.</p><details><summary>Edit title, summary &amp; article body</summary><iframe loading="lazy" title="Restricted WordPress article editor" src="'.esc_url(home_url('/my-newsroom/edit/'.$id.'/')).'"></iframe></details><p><a href="'.esc_url($share).'">Reload article after saving edits ↻</a></p></section>';}
    hmcp_workspace_page_bottom(); exit;
}
add_action('template_redirect','hmcp_workspace_article_route',-122);
