<?php
/** Media package authoring, client-review binding and wire readiness. */
if (!defined('ABSPATH')) exit;
// The media companion binds its manifest to the EXISTING client approval action.
function hpmp_package($id) {
    $v = get_post_meta($id, '_hmpd_press_media_package', true);
    return is_array($v) ? $v : [];
}
function hpmp_core_ready($id) {
    return $id > 0 && function_exists('hmpd_review_snapshot')
        && function_exists('hmpd_review_version')
        && function_exists('hmpd_review_asset_integrity')
        && function_exists('hmpd_review_approval_valid')
        && function_exists('hmpd_review_event')
        && function_exists('hmpd_review_asset_dir');
}
/** Extend the read of the existing snapshot; never replace its producer. */
function hpmp_snapshot($id) {
    $snapshot=hmpd_review_snapshot($id);
    $raw=get_post_meta($id,'_hmpd_press_media_package',true);
    if ($raw !== '' && $raw !== false && $raw !== null) $snapshot['media_package']=$raw;
    return $snapshot;
}
function hpmp_effective_version($id) {
    if (!hpmp_core_ready($id)) return '';
    // The revision counter prevents a reverted media manifest from reviving an old approval.
    return hash('sha256', wp_json_encode([
        'core_version'=>hmpd_review_version(hmpd_review_snapshot($id)),
        'media_package'=>get_post_meta($id,'_hmpd_press_media_package',true),
        'media_revision'=>(int)get_post_meta($id,'_hpmp_media_revision',true),
    ], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}
function hpmp_media_changed($meta_id,$post_id,$key) {
    if ($key !== '_hmpd_press_media_package') return;
    $n=(int)get_post_meta($post_id,'_hpmp_media_revision',true);
    update_post_meta($post_id,'_hpmp_media_revision',$n+1);
}
add_action('added_post_meta','hpmp_media_changed',10,3);
add_action('updated_post_meta','hpmp_media_changed',10,3);
add_action('deleted_post_meta','hpmp_media_changed',10,3);
/**
 * Preserve the canonical approval action. On that exact action, bind media evidence
 * to the approved core version. A media package never grants approval by itself.
 */
function hpmp_stamp_canonical_approval($meta_id,$post_id,$key,$value) {
    if ($key !== '_hmpd_client_approval' || !hpmp_core_ready($post_id)) return;
    $package=get_post_meta($post_id,'_hmpd_press_media_package',true);
    if (!$package) return; // Old releases retain their old approval behavior.
    $snap=hpmp_snapshot($post_id);
    if (!is_array($package) || !hpmp_integrity($snap)
        || !hmpd_review_asset_integrity(hmpd_review_snapshot($post_id))) return;
    if (!is_array($value) || !isset($value['version_sha256'])
        || !hash_equals(hmpd_review_version(hmpd_review_snapshot($post_id)),(string)$value['version_sha256'])) return;
    update_post_meta($post_id,'_hpmp_approval_binding',[
        'core_version'=>$value['version_sha256'],
        'effective_version'=>hpmp_effective_version($post_id),
        'media_revision'=>(int)get_post_meta($post_id,'_hpmp_media_revision',true),
    ]);
}
add_action('added_post_meta','hpmp_stamp_canonical_approval',20,4);
add_action('updated_post_meta','hpmp_stamp_canonical_approval',20,4);
/** In a same-second repeated approval, update_post_meta can be a no-op.
 * The canonical review event still records the new explicit decision. */
function hpmp_stamp_review_decision($meta_id,$post_id,$key,$event) {
    if ($key !== '_hmpd_review_event' || !is_array($event)
        || !in_array(($event['type']??''),['approval','planning_approval'],true)
        || !hpmp_core_ready($post_id)) return;
    $GLOBALS['hpmp_internal_approval_read']=true;
    try {$approval=get_post_meta($post_id,'_hmpd_client_approval',true);}
    finally {$GLOBALS['hpmp_internal_approval_read']=false;}
    if (!is_array($approval)
        || (int)($approval['reviewer_id']??0)!==(int)($event['actor_id']??-1)
        || !hash_equals((string)($approval['version_sha256']??''),(string)($event['version_sha256']??''))) return;
    hpmp_stamp_canonical_approval($meta_id,$post_id,'_hmpd_client_approval',$approval);
}
add_action('added_post_meta','hpmp_stamp_review_decision',30,4);
/**
 * The existing hmpd_review_approval_valid() reads _hm_client_approval. Deny that
 * read when a media-bearing version does not match the binding from the SAME
 * approval action. Existing releases with no package and no binding are untouched.
 */
function hpmp_enforce_approval_binding($check,$post_id,$key,$single) {
    if ($key !== '_hmpd_client_approval' || !hpmp_core_ready($post_id)
        || !empty($GLOBALS['hpmp_internal_approval_read'])) return $check;
    $package=get_post_meta($post_id,'_hmpd_press_media_package',true);
    $binding=get_post_meta($post_id,'_hpmp_approval_binding',true);
    if (!$package && !$binding) return $check;
    if (!$package || !is_array($package) || !is_array($binding)) return false;
    if (!hpmp_integrity(hpmp_snapshot($post_id))
        || !hmpd_review_asset_integrity(hmpd_review_snapshot($post_id))) return false;
    $current=hpmp_effective_version($post_id);
    if (!$current || !hash_equals((string)($binding['effective_version']??''),$current)) return false;
    if ((int)($binding['media_revision']??-1)!==(int)get_post_meta($post_id,'_hpmp_media_revision',true)) return false;
    if (!hash_equals((string)($binding['core_version']??''),hmpd_review_version(hmpd_review_snapshot($post_id)))) return false;
    return $check;
}
add_filter('get_post_metadata','hpmp_enforce_approval_binding',20,4);
// Existing review routes keep their own nonce, identity and approval handling.
// This additional precheck prevents approving an invalid media package.
add_action('template_redirect',function(){
    if (hmpd_request_method()!=='POST'
        || sanitize_key(wp_unslash((string)($_POST['hm_review_action']??'')))!=='approve') return; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- can only refuse an approval; the approval handler verifies its own nonce
    $path=hmpd_request_path();
    if (!preg_match('~^(?:review|my-newsroom/article)/(\d+)$~',$path,$m)) return;
    $id=(int)$m[1];
    if (!hpmp_core_ready($id)) return;
    $package=get_post_meta($id,'_hmpd_press_media_package',true);
    if ($package && !hpmp_integrity(hpmp_snapshot($id)))
        wp_die('The media package is incomplete or invalid; client approval was not recorded.','Media approval',['response'=>409]);
},-21000);

function hpmp_is_image($mime) { return in_array($mime, ['image/png','image/jpeg','image/gif'], true); }
function hpmp_video_type($url) {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return '';
    $parts = wp_parse_url($url);
    if (strtolower($parts['scheme'] ?? '') !== 'https') return '';
    $host = strtolower($parts['host'] ?? '');
    if ($host === 'youtu.be' || $host === 'youtube.com' || $host === 'www.youtube.com') return 'youtube';
    if ($host === 'vimeo.com' || $host === 'www.vimeo.com' || $host === 'player.vimeo.com') return 'vimeo';
    if ($host === 'kickstarter.com' || $host === 'www.kickstarter.com') return 'kickstarter';
    return 'external';
}
function hpmp_integrity($snapshot) {
    if (!isset($snapshot['media_package'])) return true;
    $p = $snapshot['media_package'];
    if (!is_array($p) || ($p['schema'] ?? '') !== 'holpress.media-package.v1') return false;
    $assetIndex = [];
    foreach (($snapshot['assets'] ?? []) as $a) if (is_array($a) && !empty($a['sha256'])) $assetIndex[$a['sha256']] = $a;
    $selected=[];
    foreach (($p['selected_assets'] ?? []) as $item) {
        if (!is_array($item)) return false;
        $sha = (string)($item['sha256'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D',$sha) || !isset($assetIndex[$sha]) || isset($selected[$sha])) return false;
        $selected[$sha] = $assetIndex[$sha];
        foreach (['caption','credit','rights','role'] as $key) if (!is_string($item[$key] ?? null)) return false;
    }
    $primary = (string)($p['primary_image_sha256'] ?? '');
    if ($primary !== '' && (!isset($selected[$primary]) || !hpmp_is_image($selected[$primary]['mime'] ?? ''))) return false;
    $videoIds=[];
    foreach (($p['videos'] ?? []) as $video) {
        if (!is_array($video) || !preg_match('/^[a-zA-Z0-9-]{8,64}$/D', (string)($video['id'] ?? ''))) return false;
        if (isset($videoIds[$video['id']]) || !hpmp_video_type($video['url'] ?? '')) return false;
        $videoIds[$video['id']]=true;
        foreach (['title','caption','credit','rights'] as $key) if (!is_string($video[$key] ?? null)) return false;
    }
    $primaryVideo=(string)($p['primary_video_id'] ?? '');
    return $primaryVideo === '' || isset($videoIds[$primaryVideo]);
}

/** Editorial completeness and provider suitability are separate judgments. */
function hpmp_wire_check($snapshot, $profile='ein_presswire') {
    $errors=[]; $warnings=[];
    $p=$snapshot['media_package'] ?? [];
    if (!$p || !hpmp_integrity($snapshot)) return ['ready'=>false,'errors'=>['Media package missing or invalid.'],'warnings'=>[]];
    if ($profile !== 'ein_presswire') return ['ready'=>false,'errors'=>['Unsupported distribution profile.'],'warnings'=>[]];
    $index=[];
    foreach (($snapshot['assets']??[]) as $asset) if (is_array($asset) && isset($asset['sha256'])) $index[$asset['sha256']]=$asset;
    foreach (($p['selected_assets']??[]) as $item) {
        $a=$index[$item['sha256']]??[]; $name=$a['filename']??$item['sha256']; $mime=$a['mime']??'';
        if (($item['rights']??'')!=='confirmed') $errors[]="$name: rights not confirmed.";
        if (trim((string)($item['credit']??''))==='') $errors[]="$name: credit required by holPress policy.";
        if (trim((string)($item['caption']??''))==='') $errors[]="$name: caption required for distribution.";
        if (trim((string)($item['alt_text']??''))==='') $warnings[]="$name: optional image alt text not supplied.";
        if (hpmp_is_image($mime)) {
            if (!in_array($mime,['image/jpeg','image/png','image/gif'],true)) $errors[]="$name: unsupported image type.";
            if ((int)($a['bytes']??0)>5*1024*1024) $errors[]="$name: exceeds the 5 MB wire distribution limit.";
            if ((int)($a['width']??0)>4096 || (int)($a['height']??0)>4096) $errors[]="$name: dimensions exceed 4096px.";
            if ((function_exists('mb_strlen') ? mb_strlen((string)($item['caption']??'')) : strlen((string)($item['caption']??'')))>270) $errors[]="$name: caption over 270 characters.";
            if ((int)($a['width']??0)<1200 || (int)($a['height']??0)<628) $warnings[]="$name: below the recommended 1200 × 628 for wire distribution.";
        } else $warnings[]="$name: supporting document is excluded from wire image uploads.";
    }
    $videos=$p['videos']??[];
    if (count($videos)>1) $errors[]='Wire distribution permits one embedded video per release.';
    foreach ($videos as $video) {
        $type=hpmp_video_type($video['url']);
        if (!in_array($type,['youtube','vimeo','kickstarter'],true)) $errors[]='Video link must be from YouTube, Vimeo or Kickstarter.';
        if (preg_match('~youtube\.com/shorts/~i', $video['url'])) $errors[]='YouTube Shorts links are not accepted for wire distribution.';
        if (($video['rights']??'')!=='confirmed') $errors[]='Video usage rights not confirmed.';
    }
    if ($videos && !$p['primary_video_id']) $errors[]='Select the primary embedded video.';
    if (array_filter($p['selected_assets']??[],function($a)use($index){return hpmp_is_image($index[$a['sha256']]['mime']??'');}) && !$p['primary_image_sha256']) $errors[]='Select the primary image.';
    return ['ready'=>!$errors,'errors'=>$errors,'warnings'=>$warnings,'profile'=>'ein_presswire'];
}

/** Existing actor permissions and existing protected storage only. */
function hpmp_can_view($id) {
    return function_exists('hmcp_workspace_post_allowed') && hmcp_workspace_post_allowed($id);
}
function hpmp_can_edit($id) {
    return hpmp_core_ready($id) && function_exists('hmcp_workspace_can_edit') && hmcp_workspace_can_edit($id)
        && in_array(get_post_status($id),['draft','pending'],true) && !get_post_meta($id,'_hmpd_archival_immutable',true);
}
function hpmp_assets($id) {
    $items=get_post_meta($id,'_hmpd_private_assets',true);
    return is_array($items) ? $items : [];
}
function hpmp_asset_index($id) {
    $out=[];
    foreach (hpmp_assets($id) as $a) if (is_array($a) && preg_match('/^[a-f0-9]{64}$/D',(string)($a['sha256']??''))) $out[$a['sha256']]=$a;
    return $out;
}
/** Private inline preview through the SAME organization authorization and asset store. */
/** Secure same-site preview URL. The editor and review use the same authenticated endpoint. */
function hpmp_preview_url($id,$sha) {
    return home_url('/my-newsroom/media-preview/'.(int)$id.'/'.rawurlencode((string)$sha).'/');
}
function hpmp_preview_legacy_url($id,$asset) {
    $stored=(string)($asset['storage_file']??'');
    return preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D',$stored)
        ? home_url('/review-asset/'.(int)$id.'/'.$stored) : '';
}
/** A missing or corrupted original cannot be fixed by substituting a different photograph. */
function hpmp_asset_healthy($asset) {
    if (!is_array($asset) || !function_exists('hmpd_review_asset_dir')) return false;
    $sha=(string)($asset['sha256']??''); $stored=(string)($asset['storage_file']??'');
    if (!preg_match('/^[a-f0-9]{64}$/D',$sha) || !preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D',$stored)
        || strpos($stored,$sha.'.')!==0) return false;
    return hmpd_private_matches($stored,$sha);
}

/**
 * Release-scoped image preview. For authenticated review pages, embed a bounded,
 * content-verified thumbnail in HTML. This avoids brittle browser fetches of
 * protected WordPress routes; no file becomes public or enters Media Library.
 * Full originals remain at the protected preview route.
 */
function hpmp_safe_thumbnail_src($id,$asset) {
    static $cache=[], $inlineBytes=0;
    $sha=(string)($asset['sha256']??'');
    $key=(int)$id.':'.$sha;
    $url=hpmp_preview_url($id,$sha);
    // Authorization is evaluated before consulting the per-request cache.
    if(!hpmp_can_view($id))return $url;
    if(isset($cache[$key]))return $cache[$key];
    if (!hpmp_asset_healthy($asset)
        || !in_array(($asset['mime']??''),['image/jpeg','image/png'],true))return $cache[$key]=$url;
    $file=hmpd_private_temp((string)$asset['storage_file']);
    $bytes=null;$mime=(string)$asset['mime'];
    // WordPress' own configured image editor produces a small private thumbnail.
    if($file!=='' && function_exists('wp_get_image_editor')){
        $editor=wp_get_image_editor($file);
        if(!is_wp_error($editor)){
            $editor->set_quality(77);
            $resized=$editor->resize(880,660,false);
            $tmp=is_wp_error($resized)?'':hmpd_private_tempnam('.jpg');
            if($tmp!==''){
                $saved=$editor->save($tmp,'image/jpeg');
                if(!is_wp_error($saved)){
                    $thumbPath=(string)($saved['path']??$tmp);
                    if(is_file($thumbPath) && filesize($thumbPath)<=500000)$bytes=hmpd_read_local($thumbPath);
                    hmpd_private_temp_release($thumbPath);
                }
                hmpd_private_temp_release($tmp);
            }
        }
    }
    // Fallback for hosts without an image editor: original bytes, capped per page.
    if($bytes===null && $file!=='' && filesize($file)<=5000000)$bytes=hmpd_read_local($file);
    hmpd_private_temp_release($file);
    if($bytes===false || $bytes===null || $inlineBytes+strlen($bytes)>14000000)return $cache[$key]=$url;
    $inlineBytes+=strlen($bytes);
    return $cache[$key]='data:image/'.(($bytes!==null && substr($bytes,0,3)==="\xFF\xD8\xFF")?'jpeg':(str_contains($bytes,'PNG') && substr($bytes,1,3)==='PNG'?'png':($mime==='image/png'?'png':'jpeg'))).';base64,'.base64_encode($bytes); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- inline image data URI for a private thumbnail
}

/** WordPress esc_url() strips data:image URLs, leaving a broken image icon and
 * long alt text instead of a thumbnail. Data images here originate exclusively
 * from hpmp_safe_thumbnail_src() after SHA-256, MIME and access checks. */
function hpmp_safe_image_src_attr($source) {
    $source=(string)$source;
    if(strpos($source,'data:image/jpeg;base64,')===0 || strpos($source,'data:image/png;base64,')===0)
        return esc_attr($source);
    return esc_url($source);
}

/** Shared serving path for the private route (explicit arguments) and the existing admin-post URL (query string). */
function hpmp_asset_preview($id=0,$sha='') {
    $id=absint($id);$sha=(string)$sha;
    if(!$id){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only preview, authorized by hpmp_can_view() below
        $id=absint($_GET['release_id']??0);
        $sha=sanitize_text_field(wp_unslash($_GET['asset']??''));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }
    if (!$id || !preg_match('/^[a-f0-9]{64}$/D',$sha) || !is_user_logged_in() || !hpmp_can_view($id)) {
        status_header(403);exit;
    }
    $asset=hpmp_asset_index($id)[$sha]??null;
    if (!$asset || !hpmp_asset_healthy($asset)) {status_header(404);exit;}
    $mime=(string)($asset['mime']??'');
    if (!in_array($mime,['image/jpeg','image/png','application/pdf'],true)) {status_header(415);exit;}
    $plain=hmpd_private_bytes((string)$asset['storage_file']);
    if(!is_string($plain)){status_header(404);exit;}
    nocache_headers();header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store, max-age=0');header('Content-Type: '.$mime);
    if($mime==='application/pdf')header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: inline; filename="'.sanitize_file_name((string)($asset['filename']??'asset')).'"');
    header('Content-Length: '.strlen($plain));
    if(hmpd_request_method()!=='HEAD')echo $plain; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary asset body
    exit;
}
add_action('admin_post_hpmp_asset_preview','hpmp_asset_preview');
/** Bypass wp-admin/admin-post download restrictions without bypassing WordPress login or organization scope. */
add_action('template_redirect',function(){
    if (!in_array(hmpd_request_method(),['GET','HEAD'],true)) return;
    $path=hmpd_request_path();
    if(!preg_match('~^my-newsroom/media-preview/([1-9][0-9]*)/([a-f0-9]{64})$~D',$path,$m))return;
    hpmp_asset_preview((int)$m[1],$m[2]);
},-24000);

function hpmp_video_embed($url) {
    $parts=wp_parse_url($url);if (!$parts || strtolower($parts['scheme']??'')!=='https')return '';
    $host=strtolower($parts['host']??'');$path=$parts['path']??'';
    if (in_array($host,['youtu.be','www.youtube.com','youtube.com'],true)) {
        $id='';if ($host==='youtu.be')$id=trim($path,'/');
        elseif (preg_match('~^/(?:embed|live)/([A-Za-z0-9_-]{11})~',$path,$m))$id=$m[1];
        elseif ($path==='/watch') {parse_str($parts['query']??'',$q);$id=$q['v']??'';}
        return preg_match('/^[A-Za-z0-9_-]{11}$/D',$id)?'https://www.youtube-nocookie.com/embed/'.$id:'';
    }
    if (in_array($host,['vimeo.com','www.vimeo.com','player.vimeo.com'],true) && preg_match('~/(?:video/)?([0-9]+)~',$path,$m))return 'https://player.vimeo.com/video/'.$m[1];
    return '';
}
/** The media review is a native Press Desk section, never an embedded editor iframe. */
function hpmp_media_css_url() {
    return hmpd_asset_url('media/media-experience.css') . '?ver=' . HMPD_VERSION;
}
function hpmp_media_badge($state) {
    $state = (string)$state;
    $map = ['confirmed'=>'Rights cleared','restricted'=>'Restricted usage','pending'=>'Rights to verify'];
    return $map[$state] ?? 'Rights to verify';
}
function hpmp_print_media($id) {
    if (!hpmp_can_view($id) || !hpmp_core_ready($id)) return;
    $p = hpmp_package($id);
    $index = hpmp_asset_index($id);
    $selected = [];
    $all = [];
    foreach (($p['selected_assets'] ?? []) as $entry) {
        $sha = (string)($entry['sha256'] ?? '');
        if (!isset($index[$sha])) continue;
        $selected[$sha] = true;
        $all[] = ['asset'=>$index[$sha], 'meta'=>$entry, 'selected'=>true];
    }
    $available=[];
    foreach ($index as $sha=>$asset) {
        if (!isset($selected[$sha])) $available[$sha]=$asset;
    }
    $videos = is_array($p['videos'] ?? null) ? $p['videos'] : [];
    $imageCount = count(array_filter($all,static function($a){return hpmp_is_image($a['asset']['mime']??'');}));
    $approved = function_exists('hmpd_review_approval_valid') && hmpd_review_approval_valid($id,hmpd_review_snapshot($id));
    $canEdit = hpmp_can_edit($id);
    $editorUrl = home_url('/my-newsroom/media/'.(int)$id.'/');
    $route=hmpd_request_path();
    $returnRoute=preg_match('~^review/[0-9]+$~',$route)?'legacy_review':'release_review';
    $isPackage = !empty($p);
    ?>
    <?php hmpd_print_style('hpmp-media', 'media/media-experience.css'); ?>
    <section class="hpmp hpmp-review" id="hpmp-inline" aria-labelledby="hpmp-review-title"<?php echo empty($GLOBALS['hpmp_media_relocate']) ? '' : ' data-hpmp-relocate="article"'; ?>>
      <div class="hpmp-review-head">
        <div>
          <p class="hpmp-overline">Release media</p>
          <h2 id="hpmp-review-title">Images &amp; video</h2>
          <p class="hpmp-secondary">Only photos selected for this release appear below. Add several originals together, preview them and replace an outdated selection without keeping the old gallery.</p>
        </div>
        <div class="hpmp-review-actions">
          <span class="hpmp-status <?php echo $approved?'hpmp-status-approved':'hpmp-status-draft'; ?>">
            <span class="hpmp-status-dot" aria-hidden="true"></span><?php echo $approved?'Approved version':'Awaiting approval'; ?>
          </span>
          <?php if($canEdit): ?><a class="hpmp-button hpmp-button-quiet" href="<?php echo esc_url($editorUrl); ?>">Edit images, captions and video</a><?php endif; ?>
        </div>
      </div>
      <?php if(!empty($_GET['media_saved'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice ?><div class="hpmp-notice hpmp-notice-success" role="status"><strong>Media saved.</strong> New assets and links require a fresh client approval.</div><?php endif; ?>
      <?php
        // This release may have editorial images embedded in the post body or set
        // as a WordPress featured image. Do not silently suppress reviewed copy.
        $originalPost=function_exists('get_post')?get_post($id):null;
        $bodyContainsImages=$originalPost && preg_match('~<img\b|\[hpmp_image\b|<!-- wp:image~i',(string)$originalPost->post_content);
        $hasFeatured= function_exists('has_post_thumbnail') && has_post_thumbnail($id)
          && function_exists('hpmp_mlib_sha_for_attachment')
          && (string)hpmp_mlib_sha_for_attachment($id,(int)get_post_thumbnail_id($id))
             !==(string)($p['primary_image_sha256']??'');
      ?>
      <?php if(($bodyContainsImages||$hasFeatured) && $canEdit): ?>
        <div class="hpmp-copy-warning"><strong>Images outside the selected release gallery</strong><span>An image appears independently in the article body or the WordPress featured image does not match the selected lead. Check the article content and featured image before approval. <a href="<?php echo esc_url(home_url('/my-newsroom/edit/'.(int)$id.'/')); ?>">Edit release text and images</a>.</span></div>
      <?php endif; ?>
      <?php if($canEdit): ?>
      <section class="hpmp-inline-upload" id="hpmp-inline-add-media" aria-labelledby="hpmp-inline-add-heading">
        <div class="hpmp-inline-intro"><div><p class="hpmp-overline">Add media to this release</p><h3 id="hpmp-inline-add-heading">Upload images and add video</h3><p>Upload the correct originals. Photos already uploaded to this release can be selected in the media editor without uploading them again.</p></div><a class="hpmp-button hpmp-button-quiet" href="<?php echo esc_url($editorUrl); ?>">Organize all media</a></div>
        <form id="hpmp-media-form" class="hpmp-inline-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="hpmp_save"><input type="hidden" name="release_id" value="<?php echo (int)$id; ?>"><input type="hidden" name="return_to" value="<?php echo esc_attr($returnRoute); ?>">
          <?php wp_nonce_field('hpmp_save_'.$id,'hpmp_nonce'); ?>
          <input type="hidden" name="expected_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>">
          <?php // Preserve all currently selected items exactly; this is an add form, not a replacement of the package. ?>
          <?php foreach(($p['selected_assets']??[]) as $entry): if(!is_array($entry))continue; $sha=(string)($entry['sha256']??'');if(!isset($index[$sha]))continue; ?>
            <input type="hidden" name="include[]" value="<?php echo esc_attr($sha); ?>">
            <?php foreach(['caption','credit','alt_text','usage','role','rights','order'] as $field): ?><input type="hidden" name="assets[<?php echo esc_attr($sha); ?>][<?php echo esc_attr($field); ?>]" value="<?php echo esc_attr($entry[$field]??''); ?>"><?php endforeach; ?>
          <?php endforeach; ?>
          <input type="hidden" name="primary_image" value="<?php echo esc_attr($p['primary_image_sha256']??''); ?>">
          <input type="hidden" name="primary_video" value="<?php echo esc_attr($p['primary_video_id']??''); ?>">
          <?php foreach($videos as $i=>$video): if(!is_array($video))continue; foreach(['id','url','title','caption','credit','usage','order','rights'] as $field): ?>
            <input type="hidden" name="videos[<?php echo (int)$i; ?>][<?php echo esc_attr($field); ?>]" value="<?php echo esc_attr($video[$field]??''); ?>">
          <?php endforeach;endforeach; ?>
          <?php foreach(['contact','embargo_at','keywords','notes'] as $field): ?><input type="hidden" name="distribution[<?php echo esc_attr($field); ?>]" value="<?php echo esc_attr($p['distribution'][$field]??''); ?>"><?php endforeach; ?>
          <div class="hpmp-upload-area" id="hpmp-dropzone">
            <span class="hpmp-upload-symbol" aria-hidden="true">＋</span>
            <div><strong>Choose photos or drop files here</strong><p>Choose multiple JPG, PNG or PDF files. You can choose more files again without losing your selection. Preview and remove any before saving.</p></div>
            <input type="file" id="hpmp-upload-input" name="media_files[]" multiple accept="image/jpeg,image/png,application/pdf,.jpg,.jpeg,.png,.pdf">
          </div>
          <div class="hpmp-queue-status" id="hpmp-queue-status" role="status" aria-live="polite"></div>
          <div class="hpmp-upload-queue" id="hpmp-upload-queue" aria-label="Files selected for upload"></div>
          <label class="hpmp-replace-group"><input type="checkbox" name="replace_package_images" value="1" data-hpmp-replace-package><span><strong>Replace current package photos with the new uploads</strong><small>Keep originals in protected storage, but exclude older selected photos from this release gallery. Article-body images must be edited separately.</small></span></label>
          <div class="hpmp-inline-lower">
            <label class="hpmp-field hpmp-batch-credit"><span>Default photo credit <em>Optional</em></span><input name="batch_default_credit" placeholder="e.g., Example Corporation"></label>
            <details class="hpmp-quick-video" id="hpmp-quick-video"><summary>＋ Add a video link</summary>
              <div class="hpmp-quick-video-fields">
                <label class="hpmp-field hpmp-full"><span>Video URL</span><input type="url" name="videos[<?php echo count($videos); ?>][url]" placeholder="https://www.youtube.com/watch?v=..."></label>
                <label class="hpmp-field"><span>Video title</span><input name="videos[<?php echo count($videos); ?>][title]" placeholder="Video title"></label>
                <label class="hpmp-field"><span>Creator or copyright credit</span><input name="videos[<?php echo count($videos); ?>][credit]" placeholder="Organization or production partner"></label>
                <label class="hpmp-field hpmp-full"><span>Context and caption</span><textarea rows="2" name="videos[<?php echo count($videos); ?>][caption]"></textarea></label>
                <label class="hpmp-field"><span>Usage rights</span><select name="videos[<?php echo count($videos); ?>][rights]"><option value="pending">Pending confirmation</option><option value="confirmed">Confirmed</option><option value="restricted">Restricted</option></select></label>
              </div>
            </details>
          </div>
          <div class="hpmp-inline-actions"><span>Saving does not publish or distribute. Client approval must be renewed.</span><button type="submit" class="hpmp-button hpmp-button-primary hpmp-save-button">Save media changes</button></div>
        </form>
      </section>
      <?php endif; ?>
      <div class="hpmp-review-metrics" aria-label="Media package summary">
        <span><strong><?php echo (int)$imageCount; ?></strong> images</span>
        <span><strong><?php echo (int)count($videos); ?></strong> videos</span>
        <span><strong><?php echo (int)max(0,count($all)-$imageCount); ?></strong> supporting files</span>
        <?php if($available): ?><span class="hpmp-muted"><?php echo count($available); ?> stored file<?php echo count($available)===1?'':'s'; ?> not selected</span><?php endif; ?>
      </div>
      <?php if (!$all && !$videos): ?>
        <div class="hpmp-empty">
          <div class="hpmp-empty-icon" aria-hidden="true">▧</div>
          <h3>No media selected for distribution yet</h3>
          <p>Upload the right visuals above, or choose from existing protected files. Article illustrations and linked videos are not automatically included.</p>
          <?php if($canEdit): ?><a class="hpmp-button hpmp-button-quiet" href="<?php echo esc_url($editorUrl); ?>#assets">Select stored files</a><?php endif; ?>
        </div>
      <?php else: ?>
        <?php if ($all): ?>
          <div class="hpmp-review-grid">
            <?php foreach ($all as $row):
              $asset=$row['asset'];$meta=$row['meta'];$sha=(string)($meta['sha256']??'');
              $isImage=hpmp_is_image($asset['mime']??'');
              $primary=$isImage && $sha===($p['primary_image_sha256']??'') && $row['selected'];
              $url=hpmp_preview_url($id,(string)($asset['sha256']??''));
              $legacyUrl=hpmp_preview_legacy_url($id,$asset);
              $healthy=hpmp_asset_healthy($asset);
              $previewSrc=($isImage && $healthy)?hpmp_safe_thumbnail_src($id,$asset):$url;
              $caption=(string)($meta['caption']??$asset['caption']??'');
              $credit=(string)($meta['credit']??$asset['credit']??'');
              $rights=(string)($meta['rights']??'pending');
              $altText=(string)($meta['alt_text']??'');
              $editLink=$editorUrl.'#hpmp-edit-'.substr($sha,0,14);
            ?>
              <article class="hpmp-review-asset<?php echo $primary?' hpmp-review-primary':''; ?>">
                <div class="hpmp-review-visual">
                  <?php if($isImage && $healthy): ?><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener" aria-label="View <?php echo esc_attr($asset['filename']??'image'); ?>"><img loading="lazy" src="<?php echo esc_attr($previewSrc); ?>" data-hpmp-legacy-src="<?php echo esc_url($legacyUrl); ?>" alt="<?php echo esc_attr($altText?:$caption); ?>" data-hpmp-image><span class="hpmp-image-fallback" hidden>Could not display this protected image. Open the original or replace it.</span></a>
                  <?php elseif($isImage): ?><div class="hpmp-image-fallback hpmp-image-missing"><strong>Original file unavailable</strong><span>This asset has no verifiable original in protected storage. Replace or remove it.</span></div>
                  <?php else: ?><a class="hpmp-file-tile" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener"><span class="hpmp-file-mark" aria-hidden="true">PDF</span><span>View supporting file</span></a><?php endif; ?>
                  <?php if($primary): ?><span class="hpmp-on-image">Primary image</span><?php endif; ?>

                </div>
                <div class="hpmp-review-info">
                  <strong class="hpmp-file-name" title="<?php echo esc_attr($asset['filename']??''); ?>"><?php echo esc_html($asset['filename']??'Release asset'); ?></strong>
                  <p class="hpmp-caption"><span class="hpmp-meta-label">Caption</span><?php echo $caption?esc_html($caption):'<span class="hpmp-not-set">Add a caption</span>'; ?></p>
                  <?php if($isImage): ?><p class="hpmp-alt-display"><span class="hpmp-meta-label">Alt text</span><?php echo $altText?esc_html($altText):'<span class="hpmp-not-set">Not set</span>'; ?></p><?php endif; ?>
                  <div class="hpmp-asset-meta">
                    <span><?php echo esc_html(ucfirst((string)($meta['role']??'Supporting'))); ?></span>
                    <span class="hpmp-rights <?php echo $rights==='confirmed'?'hpmp-rights-confirmed':''; ?>"><?php echo esc_html(hpmp_media_badge($rights)); ?></span>
                  </div>
                  <p class="hpmp-credit">Photo credit: <?php echo $credit?esc_html($credit):'<span class="hpmp-not-set">Not supplied</span>'; ?></p>
                  <?php if($canEdit): ?><div class="hpmp-review-card-actions">
                    <a class="hpmp-card-edit-link" href="<?php echo esc_url($editLink); ?>">Edit photo details</a>
                    <?php if($isImage): ?><a class="hpmp-card-edit-link hpmp-replace-link" href="<?php echo esc_url($editLink); ?>">Replace this image</a><?php endif; ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="hpmp-inline-delete-form" data-asset-delete-form>
                      <input type="hidden" name="action" value="hpmp_remove_asset"><input type="hidden" name="release_id" value="<?php echo (int)$id; ?>"><input type="hidden" name="asset" value="<?php echo esc_attr($sha); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>"><input type="hidden" name="return_to" value="<?php echo esc_attr($returnRoute); ?>">
                      <?php wp_nonce_field('hpmp_remove_asset_'.$id.'_'.$sha,'hpmp_remove_nonce'); ?>
                      <button type="submit" class="hpmp-delete-inline" data-hpmp-confirm-delete="<?php echo esc_attr($asset['filename']??'photo'); ?>">Remove photo from release</button>
                    </form>
                  </div><?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($videos): ?>
          <div class="hpmp-videos-review" aria-label="Video references">
            <h3>Video references</h3>
            <?php foreach($videos as $v):
              $primary=(string)($p['primary_video_id']??'')===(string)($v['id']??'');
              $embed=hpmp_video_embed((string)($v['url']??''));
            ?>
            <article class="hpmp-video-review-card">
              <div class="hpmp-video-frame">
                <?php if($embed): ?><iframe loading="lazy" src="<?php echo esc_url($embed); ?>" title="<?php echo esc_attr($v['title']?:'Video preview'); ?>" referrerpolicy="strict-origin-when-cross-origin" allow="accelerometer; encrypted-media; picture-in-picture" allowfullscreen></iframe>
                <?php else: ?><div class="hpmp-video-placeholder"><span aria-hidden="true">▶</span><p>Preview available at source</p></div><?php endif; ?>
              </div>
              <div class="hpmp-video-details">
                <div class="hpmp-video-heading"><h4><?php echo esc_html($v['title']?:'Video reference'); ?></h4><?php if($primary): ?><span class="hpmp-tag">Primary video</span><?php endif; ?></div>
                <?php if(!empty($v['caption'])): ?><p><?php echo esc_html($v['caption']); ?></p><?php endif; ?>
                <p class="hpmp-credit"><?php echo esc_html($v['credit']??''); ?><?php if(!empty($v['rights'])) echo ' · '.esc_html(hpmp_media_badge($v['rights'])); ?></p>
                <a href="<?php echo esc_url($v['url']); ?>" target="_blank" rel="noopener noreferrer">Open source video ↗</a>
              </div>
            </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
      <?php if($available): ?><details class="hpmp-unselected" id="hpmp-unselected-files"><summary><strong><?php echo count($available); ?> other stored file<?php echo count($available)===1?'':'s'; ?>, not selected for the release</strong><span>Review or remove incorrect files</span></summary>
        <ul class="hpmp-unselected-list">
        <?php foreach($available as $unusedSha=>$unusedAsset): ?>
          <li><span class="hpmp-unselected-name"><?php echo esc_html((string)($unusedAsset['filename']??'File')); ?></span>
          <?php if($canEdit): ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="hpmp-inline-delete-form" data-asset-delete-form>
            <input type="hidden" name="action" value="hpmp_remove_asset"><input type="hidden" name="release_id" value="<?php echo (int)$id; ?>"><input type="hidden" name="asset" value="<?php echo esc_attr($unusedSha); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>"><input type="hidden" name="return_to" value="<?php echo esc_attr($returnRoute); ?>">
            <?php wp_nonce_field('hpmp_remove_asset_'.$id.'_'.$unusedSha,'hpmp_remove_nonce'); ?>
            <button type="submit" class="hpmp-delete-inline" data-hpmp-confirm-delete="<?php echo esc_attr($unusedAsset['filename']??'file'); ?>">Remove from release</button>
          </form><?php endif; ?></li>
        <?php endforeach; ?>
        </ul>
        <?php if($canEdit): ?><a href="<?php echo esc_url($editorUrl); ?>#assets">Manage the protected asset library</a><?php endif; ?>
      </details><?php endif; ?>
      <?php if(!$canEdit): ?><p class="hpmp-review-guidance">To request a media change, use the existing <strong>Review &amp; decisions</strong> feedback form. Your comments are recorded against this release version.</p><?php endif; ?>
    </section>
    <?php hmpd_print_script('hpmp-media', 'media/media-experience.js'); ?>
    <?php
}

/** Both existing review routes render and exit inside template_redirect.
 * Insert the SAME authenticated panel before review actions rather than relying
 * on a footer hook or JavaScript. No changes to their approval handlers. */
add_action('template_redirect', function () {
    if (!in_array(hmpd_request_method(),['GET','HEAD'],true)) return;
    $path=hmpd_request_path();
    if (!preg_match('~^(review|my-newsroom/article)/([0-9]+)$~',$path,$match)) return;
    $kind=$match[1];$id=(int)$match[2];
    if (!is_user_logged_in() || !hpmp_core_ready($id) || !hpmp_can_view($id)
        || !function_exists('hmpd_review_can_access') || !hmpd_review_can_access($id)) return;
    ob_start();
    hpmp_print_media($id);
    $panel=ob_get_clean();
    if ($panel==='') return;
    $flowPanel=function_exists('hpmp_workflow_render')?hpmp_workflow_render($id):'';
    // The modern review invokes wp_footer; prevent a duplicate footer panel.
    if ($kind==='my-newsroom/article') $GLOBALS['hpmp_inline_native']=true;
    $flowState=function_exists('hpmp_workflow_state')?hpmp_workflow_state($id):null;
    hmpd_start_response_filter(static function($html) use ($panel,$kind,$flowPanel,$flowState,$id) {
        if ($kind==='my-newsroom/article') {
            // The media experience is full-width, AFTER the article/decision grid.
            // Rendering inside .hmcp-article-content caused narrow cards and overflow.
            if (strpos($html,'hmcp-article-body')===false || strpos($html,'hmcp-article-grid')===false) return $html;
            // The same release-level status appears above the article and approval form.
            if ($flowPanel && strpos($html,'<div class="hmcp-article-grid">')!==false) {
                $html=str_replace('<div class="hmcp-article-grid">',$flowPanel.'<div class="hmcp-article-grid">',$html);
            }
            // Existing historical feedback may contain tabular prose. Rendering it in
            // the 275px sticky sidebar destroys its structure. Preserve its exact text
            // and audit records, but give it the full review width below the grid.
            $wideFeedback='';
            if(preg_match('~<section class="hmcp-review-feedback">.*?</section>~s',$html,$fb)) {
                $wideFeedback='<div class="hpmp-wide-feedback" id="hpmp-editorial-feedback">'.$fb[0].'</div>';
                $html=str_replace($fb[0],'',$html);
            }
            $gridEnd=strrpos($html,'</aside></div>');
            if ($gridEnd===false) return $html;
            $gridEnd+=strlen('</aside></div>');
            $html=substr($html,0,$gridEnd).$panel.$wideFeedback.substr($html,$gridEnd);
            // The core Press Center lists every protected attachment again, even if it is
            // excluded from the selected package. Hide only that duplicate display,
            // not any image embedded in the release copy or its WordPress featured image.
            $html=preg_replace('~<section class="hmcp-private-assets"><h3>Private review attachments</h3>.*?</section>~s','',$html,1);
            // Language correction on the existing review page. No changes to release content or site source files.
            // A same-page "Review release" link was an inert pseudo-action at the top.
            // Mark this as the active view and leave meaningful navigation to editor and approval actions.
            // Anchor the EXISTING canonical client approval form; never create a second approval handler.
            // This is inserted only when Press Center actually rendered a permitted approval form.
            $html=preg_replace('~<h3>Approve this exact version</h3><form class="hmcp-article-review-form"~',
                 '<h3 id="hpmp-client-approval">Approve this exact version</h3><form class="hmcp-article-review-form"', $html, 1);
            $html=str_replace(['Review article:', '>Review article<', 'Edit this article', 'Edit title, summary &amp; article body', 'Edit title, summary & article body'],
                  ['Review release:', '>Review release<', 'Edit this release', 'Edit headline, summary and article', 'Edit headline, summary and article'],$html);
            if($flowState && !empty($flowState['published'])) {
                $html=str_replace('This version needs client approval.', 'Published release. Approval history is retained.', $html);
            }
            $html=str_replace('<a href="#article-copy">Review release</a>',
                 '<span class="hmcp-review-current" aria-current="page">Release review</span>', $html);
            // Press Center's old publisher-check link always appears for admins,
            // even when no client approval exists. Replace that misleading action
            // with an explicit locked state, or the actual WordPress publish control.
            $publisherPattern='~<a href="[^"]*/my-newsroom/publish/'.preg_quote((string)$id,'~').'/">Publisher readiness checks[^<]*</a>~';
            $publisherAllowed=$flowState && !empty($flowState['publisher_can_proceed']);
            $publisherAction=$publisherAllowed
                ? '<a href="#hpmp-publisher-signoff">Go to final publisher sign-off</a>'
                : '<span class="hpmp-publisher-locked">Final publisher sign-off unlocks after this release and its media are approved.</span>';
            $html=preg_replace($publisherPattern,$publisherAction,$html,1);
            if (strpos($html,'class="hmcp-article-toolbar"')!==false) {
                $reviseLink = get_post_status($id)==='publish' && function_exists('hpmp_pubedit_authorized') && hpmp_pubedit_authorized($id)
                    ? '<a href="'.esc_url(home_url('/my-newsroom/revise/'.$id.'/')).'">Edit published release</a>' : '';
                $html=str_replace('<nav class="hmcp-article-toolbar" aria-label="Article actions">',
                    '<nav class="hmcp-article-toolbar" aria-label="Release actions">'.$reviseLink.'<a href="#hpmp-inline-add-media">Add photos and video</a>',$html);
            }
            return $html;
        }
        // Never insert into a login, error or unrelated legacy response.
        if (strpos($html,'hm-review-history')===false || strpos($html,'hm-release-copy')===false) return $html;
        $html=str_replace('Review article:', 'Review release:', $html);
        if ($flowPanel && strpos($html,'<article class="hm-release-copy">')!==false) {
            $html=str_replace('<article class="hm-release-copy">',$flowPanel.'<article class="hm-release-copy">',$html);
        }
        foreach (['<section class="hm-review-form">','<section class="hm-review-history">'] as $marker) {
            if (strpos($html,$marker)!==false) return str_replace($marker,$panel.$marker,$html);
        }
        return $html;
    });
}, -22000);
add_action('wp_footer', function () {
    if (!empty($GLOBALS['hpmp_inline_native'])) return;
    $path=hmpd_request_path();
    if (!preg_match('~^my-newsroom/article/(\d+)$~',$path,$m)) return;
    $id=(int)$m[1];if(!hpmp_can_view($id))return;
    $GLOBALS['hpmp_media_relocate']=true;
    hpmp_print_media($id);
}, 5);

function hpmp_editor_page() {
    $path = hmpd_request_path();
    if (!preg_match('~^my-newsroom/media/(\d+)$~',$path,$m)) return;
    if (!is_user_logged_in()) { auth_redirect(); exit; }
    $id=(int)$m[1];
    if(!hpmp_can_view($id)) wp_die('Not authorized.','Media package',['response'=>403]);
    nocache_headers(); header('X-Robots-Tag: noindex, nofollow, noarchive'); header('Cache-Control: private, no-store, max-age=0');
    $p=hpmp_package($id); $index=hpmp_asset_index($id); $selected=[];
    foreach(($p['selected_assets']??[]) as $a) if(isset($a['sha256']))$selected[$a['sha256']]=$a;
    $can=hpmp_can_edit($id);
    $snapshot=hpmp_snapshot($id);
    $report=hpmp_wire_check($snapshot);
    $videos=is_array($p['videos']??null)?$p['videos']:[];
    $releaseUrl=home_url('/my-newsroom/article/'.$id.'/');
    $logo=(string)hmpd_setting('logo_url');
    $approved= function_exists('hmpd_review_approval_valid') && hmpd_review_approval_valid($id,hmpd_review_snapshot($id));
    $primaryImage=(string)($p['primary_image_sha256']??'');
    $primaryVideo=(string)($p['primary_video_id']??'');
    $selectedCount= $p ? count($selected) : count($index);
    $newVideoId=wp_generate_uuid4();
    $errors=is_array($report['errors']??null)?$report['errors']:[];
    $warnings=is_array($report['warnings']??null)?$report['warnings']:[];
    ?>
<!doctype html>
<html <?php language_attributes(); ?>><head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>Media package · <?php echo esc_html(get_the_title($id).' · '.hmpd_brand()); ?></title>
<?php hmpd_print_style('hmpd-press-center', 'experience/press-center.css'); hmpd_print_style('hpmp-media', 'media/media-experience.css'); ?>
</head>
<body class="hmcp-private hpmp-app">
<header class="hmcp-private-header hpmp-site-header"><div class="hmcp-wrap hmcp-private-head">
  <a class="hmcp-brand hmcp-brand-original" href="<?php echo esc_url(home_url('/my-newsroom/')); ?>"><?php if($logo): ?><img alt="" src="<?php echo esc_url($logo); ?>" width="38" height="38"><?php endif; ?><?php echo esc_html(hmpd_brand()); ?> <span>PRIVATE PRESS DESK</span></a>
  <nav aria-label="Desk navigation"><a href="<?php echo esc_url(home_url('/my-newsroom/')); ?>">My desk</a><a href="<?php echo esc_url($releaseUrl); ?>">Release review</a><a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Sign out</a></nav>
</div></header>
<main class="hmcp-wrap hpmp-workspace" id="main-content">
  <nav class="hpmp-breadcrumb" aria-label="Breadcrumb"><a href="<?php echo esc_url(home_url('/my-newsroom/')); ?>">My desk</a><span aria-hidden="true">›</span><a href="<?php echo esc_url($releaseUrl); ?>">Release <?php echo (int)$id; ?></a><span aria-hidden="true">›</span><strong>Media package</strong></nav>
  <div class="hpmp-workspace-head">
    <div><p class="hpmp-overline">Editorial production · Media assets</p><h1>Images and video for this release</h1>
    <p class="hpmp-workspace-subtitle">Prepare images, video references and distribution details for <strong><?php echo esc_html(get_the_title($id)); ?></strong>.</p></div>
    <div class="hpmp-head-actions"><a class="hpmp-button hpmp-button-primary" href="#hpmp-upload-heading">＋ Upload images</a><a class="hpmp-button hpmp-button-quiet" href="#hpmp-video-heading">＋ Add video</a><a class="hpmp-button hpmp-button-quiet" href="<?php echo esc_url($releaseUrl); ?>">Release review</a></div>
  </div>
  <?php if(function_exists('hpmp_workflow_render')) echo wp_kses(hpmp_workflow_render($id), hmpd_kses_panel()); ?>
  <div class="hpmp-progress-row">
    <span class="hpmp-progress-item"><span class="hpmp-progress-icon">1</span> Assemble media</span>
    <span class="hpmp-progress-item"><span class="hpmp-progress-icon">2</span> Confirm usage rights</span>
    <span class="hpmp-progress-item"><span class="hpmp-progress-icon">3</span> Client approval</span>
    <span class="hpmp-progress-item"><span class="hpmp-progress-icon">4</span> Wire readiness</span>
  </div>
  <?php if(!empty($_GET['saved'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice ?><div class="hpmp-notice hpmp-notice-success" role="status" data-hpmp-saved="1"><strong>Media package saved.</strong> The updated release now requires a fresh client approval. <a href="<?php echo esc_url($releaseUrl); ?>">Return to review</a>.</div><?php endif; ?>
  <?php if(!$can): ?><div class="hpmp-notice"><strong>Read-only view.</strong> Only authorized editors can change a draft or pending release. Existing client-review permissions are unchanged.</div><?php endif; ?>
  <?php
      $hpmpWpFeatured=(int)get_post_thumbnail_id($id);
      $hpmpFeatureError=(string)get_post_meta($id,'_hpmp_thumbnail_sync_error',true);
      $hpmpLinked=$primaryImage!=='' && $hpmpWpFeatured && function_exists('hpmp_mlib_sha_for_attachment')
          && hash_equals($primaryImage,hpmp_mlib_sha_for_attachment($id,$hpmpWpFeatured));
      if($hpmpFeatureError): ?>
    <div class="hpmp-notice" role="alert"><strong>WordPress featured image needs attention.</strong> <?php echo esc_html($hpmpFeatureError); ?> Select or replace the lead image and save to resolve the mismatch. Export and approval remain blocked.</div>
  <?php elseif($hpmpLinked): ?>
    <div class="hpmp-notice hpmp-notice-success" role="status"><strong>Featured image synchronized.</strong> WordPress Media Library attachment #<?php echo (int)$hpmpWpFeatured; ?> matches this release's reviewed lead image. Featured image changes in either editor are kept aligned.</div>
  <?php elseif($hpmpWpFeatured && $primaryImage): ?>
    <div class="hpmp-notice" role="alert"><strong>Featured image mismatch.</strong> WordPress and the selected review lead do not currently refer to the same file. Reconcile the lead image before requesting approval.</div>
  <?php endif; ?>
  <div class="hpmp-shell">
    <?php if($can): ?><form id="hpmp-media-form" class="hpmp-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
      <input type="hidden" name="action" value="hpmp_save"><input type="hidden" name="release_id" value="<?php echo (int)$id; ?>">
      <?php wp_nonce_field('hpmp_save_'.$id,'hpmp_nonce'); ?>
      <input type="hidden" name="expected_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>">
    <?php endif; ?>
    <div class="hpmp-editor-main">
      <?php if($can): ?>
      <section class="hpmp-panel hpmp-upload-panel" aria-labelledby="hpmp-upload-heading">
        <div class="hpmp-section-head"><div><p class="hpmp-overline">Add to package</p><h2 id="hpmp-upload-heading">Upload photos and files</h2><p>Files stay protected until a release is approved and published.</p></div></div>
        <div class="hpmp-upload-area" id="hpmp-dropzone"><span class="hpmp-upload-symbol" aria-hidden="true">＋</span><div><strong>Add images and supporting files</strong><p>Drop files here or choose several, then add more · JPG, PNG, PDF · Up to 12 files, 20 MB each</p></div><input type="file" id="hpmp-upload-input" name="media_files[]" multiple accept=".jpg,.jpeg,.png,.pdf,application/pdf,image/jpeg,image/png" aria-describedby="hpmp-upload-help"></div>
        <p class="hpmp-upload-helper" id="hpmp-upload-help">Files stay private. Preview and edit each caption, credit, usage rights and lead-image selection before saving. The release remains unpublished.</p>
        <div class="hpmp-queue-status" id="hpmp-queue-status" role="status" aria-live="polite"></div>
        <div class="hpmp-upload-queue" id="hpmp-upload-queue" aria-label="Selected files to upload"></div>
        <label class="hpmp-replace-group"><input type="checkbox" name="replace_package_images" value="1" data-hpmp-replace-package><span><strong>Replace current package photos with this upload</strong><small>Old selected photos leave the distribution gallery but remain in private storage for audit. Images embedded in release copy are managed in the text editor.</small></span></label>
        <div class="hpmp-upload-fields hpmp-batch-options">
          <label class="hpmp-field"><span>Credit for all new files <em>Optional default</em></span><input name="batch_default_credit" id="hpmp-batch-credit" placeholder="e.g., Example Corporation"></label>
          <label class="hpmp-field" id="hpmp-replace-wrap"><span>Replace a selection <em>Single-file uploads only</em></span><select name="replace_sha" id="hpmp-replace-select"><option value="">Add as new assets</option><?php foreach($selected as $old): ?><option value="<?php echo esc_attr($old['sha256']); ?>"><?php echo esc_html($index[$old['sha256']]['filename']??'Selected asset'); ?></option><?php endforeach; ?></select></label>
        </div>
      </section>
      <?php endif; ?>
      <section class="hpmp-panel" id="assets" aria-labelledby="hpmp-assets-heading">
        <div class="hpmp-section-head"><div><p class="hpmp-overline">02 / Select and organize</p><h2 id="hpmp-assets-heading">Images &amp; documents</h2><p>Select what belongs in this release, choose the lead image and confirm each credit.</p></div><span class="hpmp-count"><?php echo count($index); ?> available</span></div>
        <?php if (!$index): ?><div class="hpmp-empty hpmp-empty-compact"><div class="hpmp-empty-icon" aria-hidden="true">▧</div><h3>No protected assets yet</h3><p>Add the first approved photo, visual or supporting PDF using the uploader above.</p></div><?php endif; ?>
        <div class="hpmp-edit-grid" id="hpmp-asset-list">
          <?php foreach($index as $sha=>$asset):
            $s=$selected[$sha]??null;$included=($s!==null);
            $name=(string)($asset['filename']??'Asset'); $isImage=hpmp_is_image($asset['mime']??'');
            $url=hpmp_preview_url($id,(string)($asset['sha256']??''));
            $legacyUrl=hpmp_preview_legacy_url($id,$asset);
            $healthy=hpmp_asset_healthy($asset);
            $previewSrc=($isImage && $healthy)?hpmp_safe_thumbnail_src($id,$asset):$url;
            $rights=$s['rights']??'pending';
          ?>
          <article id="hpmp-edit-<?php echo esc_attr(substr($sha,0,14)); ?>" class="hpmp-edit-card<?php echo $included?' is-included':''; ?>" data-asset-card="<?php echo esc_attr($sha); ?>">
            <div class="hpmp-edit-preview">
              <?php if($isImage && $healthy): ?><img src="<?php echo esc_attr($previewSrc); ?>" data-hpmp-legacy-src="<?php echo esc_url($legacyUrl); ?>" loading="lazy" alt="<?php echo esc_attr(($s['alt_text']??'')?:($s['caption']??$asset['caption']??'')); ?>" data-hpmp-image><span class="hpmp-image-fallback" hidden>Protected image failed to display. Replace this original.</span>
              <?php elseif($isImage): ?><div class="hpmp-image-fallback hpmp-image-missing"><strong>Original unavailable</strong><span>Replace or remove this file.</span></div>
              <?php else: ?><span class="hpmp-file-mark" aria-hidden="true">PDF</span><?php endif; ?>
              <span class="hpmp-kind"><?php echo $isImage?'Image':'Document'; ?></span>
            </div>
            <div class="hpmp-edit-body">
              <div class="hpmp-edit-fileline"><strong title="<?php echo esc_attr($name); ?>"><?php echo esc_html($name); ?></strong>
                <?php if($can): ?><label class="hpmp-include"><input type="checkbox" name="include[]" value="<?php echo esc_attr($sha); ?>" <?php checked($included); ?>><span>Include</span></label><?php endif; ?></div>

<?php if($can && $isImage): ?>
  <div class="hpmp-reupload-control" data-hpmp-reupload-control>
    <label class="hpmp-button hpmp-button-quiet hpmp-reupload-button" for="hpmp-reupload-<?php echo esc_attr(substr($sha,0,14)); ?>">Replace image</label>
    <input class="hpmp-reupload-input hpmp-visually-hidden" id="hpmp-reupload-<?php echo esc_attr(substr($sha,0,14)); ?>" type="file" name="asset_replacements[<?php echo esc_attr($sha); ?>]" accept="image/jpeg,image/png,.jpg,.jpeg,.png" data-hpmp-reupload>
    <span class="hpmp-reupload-status" role="status" aria-live="polite">Re-upload the original to repair it, or choose a different photo.</span>
    <button type="button" class="hpmp-reupload-cancel" hidden data-hpmp-reupload-cancel>Cancel</button>
  </div>
<?php endif; ?>
              <p class="hpmp-dimensions"><?php echo $isImage?esc_html((int)($asset['width']??0).' × '.(int)($asset['height']??0).' px'):'Supporting PDF'; ?><?php if(!empty($asset['bytes'])) echo ' · '.esc_html(size_format((int)$asset['bytes'])); ?></p>
              <?php if($can): ?>
                <details class="hpmp-metadata-details" open><summary>Caption, alt text, credit and rights <span aria-hidden="true">⌄</span></summary>
                <div class="hpmp-card-fields">
                  <label class="hpmp-field"><span>Image caption</span><textarea rows="2" name="assets[<?php echo esc_attr($sha); ?>][caption]" placeholder="What does this image show?"><?php echo esc_textarea($s['caption']??$asset['caption']??''); ?></textarea></label>
                  <label class="hpmp-field"><span>Photo credit</span><input name="assets[<?php echo esc_attr($sha); ?>][credit]" value="<?php echo esc_attr($s['credit']??$asset['credit']??''); ?>" placeholder="Photographer / organization"></label>
                  <label class="hpmp-field"><span>Alt text</span><input name="assets[<?php echo esc_attr($sha); ?>][alt_text]" value="<?php echo esc_attr($s['alt_text']??''); ?>" placeholder="Accessible image description"></label>
                  <div class="hpmp-two-col">
                    <label class="hpmp-field"><span>Role</span><select name="assets[<?php echo esc_attr($sha); ?>][role]">
                      <?php foreach(['hero'=>'Hero','gallery'=>'Gallery','supporting'=>'Supporting'] as $v=>$label): ?><option value="<?php echo esc_attr($v); ?>" <?php selected($s['role']??'supporting',$v); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                    </select></label>
                    <label class="hpmp-field"><span>Usage rights</span><select name="assets[<?php echo esc_attr($sha); ?>][rights]">
                      <?php foreach(['pending'=>'Pending verification','confirmed'=>'Confirmed','restricted'=>'Restricted'] as $v=>$label): ?><option value="<?php echo esc_attr($v); ?>" <?php selected($rights,$v); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                    </select></label>
                  </div>
                  <label class="hpmp-field"><span>Usage instructions</span><input name="assets[<?php echo esc_attr($sha); ?>][usage]" value="<?php echo esc_attr($s['usage']??''); ?>" placeholder="Restrictions, attribution instructions…"></label>

                </div>
                </details>
                  <div class="hpmp-card-footer">
                    <?php if($isImage): ?><label class="hpmp-primary-radio"><input type="radio" name="primary_image" value="<?php echo esc_attr($sha); ?>" <?php checked($primaryImage,$sha); ?>> Lead image</label><?php endif; ?>
                    <div class="hpmp-order"><button type="button" class="hpmp-icon-button" data-move="up" aria-label="Move <?php echo esc_attr($name); ?> earlier">↑</button><button type="button" class="hpmp-icon-button" data-move="down" aria-label="Move <?php echo esc_attr($name); ?> later">↓</button><label class="hpmp-visually-hidden" for="hpmp-order-<?php echo esc_attr(substr($sha,0,14)); ?>">Order</label><input id="hpmp-order-<?php echo esc_attr(substr($sha,0,14)); ?>" type="number" min="0" max="1000" name="assets[<?php echo esc_attr($sha); ?>][order]" value="<?php echo (int)($s['order']??0); ?>" aria-label="Order for <?php echo esc_attr($name); ?>"></div>
                  </div>
                  <label class="hpmp-delete-option"><input type="checkbox" name="delete_asset[]" value="<?php echo esc_attr($sha); ?>" data-hpmp-delete-checkbox><span>Delete this photo from the release</span></label>
                  <p class="hpmp-delete-explain">Removes its association with this release when saved, including the selected media package. Protected file bytes are retained for historical integrity.</p>
              <?php else: ?><p class="hpmp-secondary"><?php echo esc_html($s['caption']??$asset['caption']??''); ?></p><?php endif; ?>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </section>



      <section class="hpmp-panel" id="video" aria-labelledby="hpmp-video-heading">
        <div class="hpmp-section-head"><div><p class="hpmp-overline">03 / Video</p><h2 id="hpmp-video-heading">Video references</h2><p>Add hosted video links and select the video used in distribution. No raw video uploads are needed.</p></div><?php if($can): ?><button type="button" class="hpmp-button hpmp-button-quiet" id="hpmp-add-video">＋ Add video</button><?php endif; ?></div>
        <div id="hpmp-video-list" class="hpmp-video-editor-list">
          <?php if($can && !$videos) $videos[]= ['id'=>$newVideoId,'url'=>'','title'=>'','caption'=>'','credit'=>'','usage'=>'','rights'=>'pending']; ?>
          <?php foreach($videos as $i=>$v):
            $url=(string)($v['url']??'');$videoId=(string)($v['id']??'');$embed=$url?hpmp_video_embed($url):'';
          ?>
          <article class="hpmp-video-editor-card" data-video-card>
            <div class="hpmp-video-editor-top"><div class="hpmp-video-icon" aria-hidden="true">▶</div><div><h3><?php echo esc_html($v['title']?:'New video reference'); ?></h3><p><?php echo $url?'Hosted video · '.esc_html(hpmp_video_type($url)):'Paste a hosted video URL below'; ?></p></div>
              <?php if($can): ?><label class="hpmp-primary-radio"><input type="radio" name="primary_video" value="<?php echo esc_attr($videoId); ?>" <?php checked($primaryVideo,$videoId); ?>> Primary</label><?php endif; ?>
            </div>
            <?php if($embed): ?><div class="hpmp-video-edit-preview"><iframe loading="lazy" src="<?php echo esc_url($embed); ?>" title="<?php echo esc_attr($v['title']?:'Video preview'); ?>" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div><?php endif; ?>
            <?php if($can): ?><input type="hidden" name="videos[<?php echo (int)$i; ?>][id]" value="<?php echo esc_attr($videoId); ?>">
            <div class="hpmp-card-fields hpmp-video-fields">
              <label class="hpmp-field hpmp-full"><span>Video URL</span><input type="url" name="videos[<?php echo (int)$i; ?>][url]" value="<?php echo esc_attr($url); ?>" placeholder="https://www.youtube.com/watch?v=…"></label>
              <label class="hpmp-field"><span>Title</span><input name="videos[<?php echo (int)$i; ?>][title]" value="<?php echo esc_attr($v['title']??''); ?>" placeholder="Video title"></label>
              <label class="hpmp-field"><span>Credit</span><input name="videos[<?php echo (int)$i; ?>][credit]" value="<?php echo esc_attr($v['credit']??''); ?>" placeholder="Creator / Production"></label>
              <label class="hpmp-field hpmp-full"><span>Caption</span><textarea rows="2" name="videos[<?php echo (int)$i; ?>][caption]" placeholder="Context and editorial relevance"><?php echo esc_textarea($v['caption']??''); ?></textarea></label>
              <label class="hpmp-field"><span>Usage rights</span><select name="videos[<?php echo (int)$i; ?>][rights]"><?php foreach(['pending'=>'Pending verification','confirmed'=>'Confirmed','restricted'=>'Restricted'] as $val=>$label): ?><option value="<?php echo esc_attr($val); ?>" <?php selected($v['rights']??'pending',$val); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
              <label class="hpmp-field"><span>Usage instructions</span><input name="videos[<?php echo (int)$i; ?>][usage]" value="<?php echo esc_attr($v['usage']??''); ?>" placeholder="Restrictions or permissions"></label>
              <label class="hpmp-field hpmp-order-field"><span>Order</span><input type="number" min="0" max="1000" name="videos[<?php echo (int)$i; ?>][order]" value="<?php echo (int)($v['order']??$i); ?>"></label>
            </div>
            <div class="hpmp-video-editor-foot"><label class="hpmp-remove-video"><input type="checkbox" name="video_remove[<?php echo (int)$i; ?>]" value="1"> Remove this video from the package</label><a href="<?php echo esc_url($url?:'#hpmp-video-heading'); ?>" <?php if($url): ?>target="_blank" rel="noopener noreferrer"<?php endif; ?> ><?php echo $url?'Open source ↗':'Video source not yet added'; ?></a></div>
            <?php else: ?><p class="hpmp-secondary"><?php echo esc_html($v['caption']??''); ?></p><?php endif; ?>
          </article>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="hpmp-panel" id="distribution" aria-labelledby="hpmp-wire-heading">
        <div class="hpmp-section-head"><div><p class="hpmp-overline">04 / Delivery</p><h2 id="hpmp-wire-heading">Distribution details</h2><p>Provider rules govern export suitability. Editorial approval remains a separate decision.</p></div><span class="hpmp-tag">Wire distribution</span></div>
        <?php $d=is_array($p['distribution']??null)?$p['distribution']:[]; ?>
        <?php if($can): ?><div class="hpmp-distribution-fields">
          <label class="hpmp-field"><span>Media contact</span><input name="distribution[contact]" value="<?php echo esc_attr($d['contact']??''); ?>" placeholder="Approved contact information"></label>
          <label class="hpmp-field"><span>Embargo date <em>Optional</em></span><input name="distribution[embargo_at]" value="<?php echo esc_attr($d['embargo_at']??''); ?>" placeholder="YYYY-MM-DD HH:MM, timezone"></label>
          <label class="hpmp-field hpmp-full"><span>Keywords</span><input name="distribution[keywords]" value="<?php echo esc_attr($d['keywords']??''); ?>" placeholder="Searchable topics and brands"></label>
          <label class="hpmp-field hpmp-full"><span>Distribution notes</span><textarea name="distribution[notes]" rows="3" placeholder="Special handling, source instructions or provider notes"><?php echo esc_textarea($d['notes']??''); ?></textarea></label>
        </div><?php else: ?><p><?php echo esc_html($d['notes']??'No distribution notes recorded.'); ?></p><?php endif; ?>
        <div class="hpmp-wire-preview"><h3>Provider package preview</h3>
          <p>Includes the selected image files in their saved order, approved media metadata, a release HTML copy and the selected video references. Export does not submit to the wire.</p>
          <div class="hpmp-wire-preview-columns"><div><span class="hpmp-overline">Current selection</span><strong><?php echo (int)$selectedCount; ?> asset<?php echo $selectedCount===1?'':'s'; ?></strong></div><div><span class="hpmp-overline">Video links</span><strong><?php echo (int)count(array_filter($videos, static function($v){return !empty($v['url']);})); ?></strong></div><div><span class="hpmp-overline">Profile</span><strong>Wire distribution</strong></div></div>
        </div>
      </section>
    </div>
    <aside class="hpmp-right" aria-label="Media package status">
      <div class="hpmp-readiness">
        <p class="hpmp-overline">Package status</p>
        <h2><?php echo $approved?'Approved release':'Awaiting client review'; ?></h2>
        <div class="hpmp-readiness-state <?php echo ($report['ready']??false)?'hpmp-readiness-good':'hpmp-readiness-needs'; ?>"><span aria-hidden="true"><?php echo ($report['ready']??false)?'✓':'!'; ?></span><?php echo ($report['ready']??false)?'Wire checks passed':'Needs attention before wire export'; ?></div>
        <p class="hpmp-readiness-description">Readiness reflects the last saved version. Changes in this editor must be saved before checks update.</p>
        <div class="hpmp-readiness-list">
          <?php foreach($errors as $error): ?><p class="hpmp-readiness-error"><span aria-hidden="true">×</span><?php echo esc_html($error); ?></p><?php endforeach; ?>
          <?php foreach($warnings as $warning): ?><p class="hpmp-readiness-warning"><span aria-hidden="true">i</span><?php echo esc_html($warning); ?></p><?php endforeach; ?>
          <?php if(!$errors && !$warnings): ?><p class="hpmp-readiness-goodline">No outstanding provider checks on the saved package.</p><?php endif; ?>
        </div>
        <div class="hpmp-readiness-footer"><span>Client approval</span><strong><?php echo $approved?'Approved':'Pending'; ?></strong></div>
        <?php if(current_user_can(HMPD_CAP_OPERATE) && ($report['ready']??false) && $approved && !get_post_meta($id,'_hmpd_archival_immutable',true)): ?><a class="hpmp-button hpmp-button-primary hpmp-export-button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=hpmp_export&release_id='.$id),'hpmp_export_'.$id)); ?>">Export approved package</a><?php else: ?><p class="hpmp-publisher-note">Resolve the checklist above, then obtain explicit client approval of the saved release. Authorized publishers can export only when provider requirements also pass.</p><?php endif; ?>
      </div>
      <div class="hpmp-help-panel"><h3>Distribution standards</h3><p>Wire distribution image checks include size, dimensions, caption length and permitted video hosts. Rights and credit approval are managed in Press Desk.</p><p><strong>Accepted upload formats:</strong> JPG, PNG and PDF. GIF import is not supported by the current protected file store.</p></div>
    </aside>
    <?php if($can): ?></form><?php endif; ?>
  </div>
  <?php if($can): ?><div class="hpmp-savebar"><div><strong>Save media changes</strong><p>Saving never publishes or distributes this release.</p></div><button class="hpmp-button hpmp-button-primary hpmp-save-button" type="submit" form="hpmp-media-form">Save media changes</button></div><?php endif; ?>
</main>
<footer class="hmcp-private-footer"><div class="hmcp-wrap"><?php echo esc_html(hmpd_brand()); ?> · Private Press Desk · Protected editorial materials</div></footer>
<?php if($can): ?>
<template id="hpmp-video-template"><article class="hpmp-video-editor-card" data-video-card><div class="hpmp-video-editor-top"><div class="hpmp-video-icon" aria-hidden="true">▶</div><div><h3>New video reference</h3><p>Hosted video</p></div><label class="hpmp-primary-radio"><input type="radio" name="primary_video" value="__ID__"> Primary</label></div><input type="hidden" name="videos[__INDEX__][id]" value="__ID__"><div class="hpmp-card-fields hpmp-video-fields"><label class="hpmp-field hpmp-full"><span>Video URL</span><input type="url" name="videos[__INDEX__][url]" placeholder="https://www.youtube.com/watch?v=…"></label><label class="hpmp-field"><span>Title</span><input name="videos[__INDEX__][title]" placeholder="Video title"></label><label class="hpmp-field"><span>Credit</span><input name="videos[__INDEX__][credit]" placeholder="Creator / Production"></label><label class="hpmp-field hpmp-full"><span>Caption</span><textarea rows="2" name="videos[__INDEX__][caption]" placeholder="Context and editorial relevance"></textarea></label><label class="hpmp-field"><span>Usage rights</span><select name="videos[__INDEX__][rights]"><option value="pending">Pending verification</option><option value="confirmed">Confirmed</option><option value="restricted">Restricted</option></select></label><label class="hpmp-field"><span>Usage instructions</span><input name="videos[__INDEX__][usage]" placeholder="Restrictions or permissions"></label><label class="hpmp-field"><span>Order</span><input type="number" min="0" max="1000" name="videos[__INDEX__][order]" value="__INDEX__"></label></div><div class="hpmp-video-editor-foot"><label class="hpmp-remove-video"><input type="checkbox" name="video_remove[__INDEX__]" value="1"> Remove this video</label></div></article></template>
<?php hmpd_print_script('hpmp-media', 'media/media-experience.js'); ?>
<?php endif; ?>
</body></html>
<?php exit;
}

add_action('template_redirect','hpmp_editor_page',-140);

function hpmp_save() {
    $id=absint($_POST['release_id']??0);
    if(!$id||!hpmp_can_edit($id))wp_die('Media edits are not authorized or the core contract is unavailable.','Media package',['response'=>403]);
    check_admin_referer('hpmp_save_'.$id,'hpmp_nonce');
    $expected=sanitize_text_field(wp_unslash($_POST['expected_version']??''));
    if(!hash_equals(hpmp_effective_version($id),$expected))wp_die('This release was modified. Reload to avoid overwriting a newer review.','Version conflict',['response'=>409]);
    $assets=hpmp_assets($id);$index=hpmp_asset_index($id);
    $selected=[];
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitized and must match a known asset hash
    foreach((array)wp_unslash($_POST['include']??[]) as $sha){$sha=sanitize_text_field((string)$sha);if(!isset($index[$sha]))continue;
        $meta=isset($_POST['assets'][$sha]) && is_array($_POST['assets'][$sha])?wp_unslash($_POST['assets'][$sha]):[]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below
        $selected[]=['sha256'=>$sha,'caption'=>sanitize_text_field($meta['caption']??''),'credit'=>sanitize_text_field($meta['credit']??''),'alt_text'=>sanitize_text_field($meta['alt_text']??''),'usage'=>sanitize_text_field($meta['usage']??''),'role'=>in_array($meta['role']??'',['hero','gallery','supporting'],true)?$meta['role']:'supporting','rights'=>in_array($meta['rights']??'',['pending','confirmed','restricted'],true)?$meta['rights']:'pending','order'=>max(0,min(1000,(int)($meta['order']??0)))];
    }
    // Removal affects this release's protected-asset inventory and selected
    // package ONLY. Content-addressed file bytes are deliberately retained:
    // another release or historical audit may still reference the same hash.
    $deleteShas=[];
    foreach((array)wp_unslash($_POST['delete_asset']??[]) as $shaRaw) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value must match a 64-character SHA-256
        if (!is_string($shaRaw) || !preg_match('/^[a-f0-9]{64}$/D',$shaRaw) || !isset($index[$shaRaw]))
            wp_die('Invalid photo deletion request; nothing changed.','Media package',['response'=>400]);
        $deleteShas[$shaRaw]=true;
    }
    if($deleteShas) {
        $assets=array_values(array_filter($assets,static function($a)use($deleteShas){return !isset($deleteShas[(string)($a['sha256']??'')]);}));
        $selected=array_values(array_filter($selected,static function($a)use($deleteShas){return !isset($deleteShas[(string)($a['sha256']??'')]);}));
    }
    // Batch upload. Validate every file before changing the release record.
    $batch=[];
    $raw=$_FILES['media_files']??null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below with is_uploaded_file, size limits, finfo and SHA-256
    if (is_array($raw) && isset($raw['name']) && is_array($raw['name'])) {
        foreach ($raw['name'] as $i=>$name) {
            if ($name==='' && (int)($raw['error'][$i]??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) continue;
            $batch[]=['index'=>(int)$i,'name'=>$name,'tmp_name'=>$raw['tmp_name'][$i]??'',
                'size'=>$raw['size'][$i]??0,'error'=>$raw['error'][$i]??UPLOAD_ERR_NO_FILE];
        }
    } elseif (!empty($_FILES['media_file']['name'])) { // Legacy single-file clients.
        $batch[]=['index'=>0]+$_FILES['media_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated with the batch below
    }
    if (count($batch)>12) wp_die('Choose at most 12 files per upload.','Upload',['response'=>400]);
    $checked=[];$total=0;$metaBatch=is_array($_POST['batch_meta']??null)?wp_unslash($_POST['batch_meta']):[]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized per file
    $defaultCredit=sanitize_text_field(wp_unslash($_POST['batch_default_credit']??$_POST['new_credit']??''));
    $legacyCaption=sanitize_text_field(wp_unslash($_POST['new_caption']??''));
    $legacyRights=sanitize_key(wp_unslash($_POST['new_rights']??'pending'));
    foreach ($batch as $f) {
        if ((int)$f['error']!==UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || (int)$f['size']<=0 || (int)$f['size']>20*1024*1024)
            wp_die('Every file must be fully uploaded and under 20 MB.','Upload',['response'=>400]);
        $total+=(int)$f['size'];if($total>80*1024*1024)wp_die('Batch exceeds 80 MB. Upload in smaller groups.','Upload',['response'=>400]);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'][$mime]??'';
        if(!$ext)wp_die('Only JPG, PNG and PDF files may be uploaded.','Upload',['response'=>400]);
        $dims=$ext==='pdf'?[0,0]:@getimagesize($f['tmp_name']);
        if($ext!=='pdf' && (!$dims || !$dims[0] || !$dims[1] || $dims[0]*$dims[1]>40000000))wp_die('Image dimensions are invalid or too large.','Upload',['response'=>400]);
        $sha=hash_file('sha256',$f['tmp_name']);
        if(isset($deleteShas[$sha]))wp_die('The same photo cannot be uploaded and deleted in one save.','Media package',['response'=>400]);
        $meta=is_array($metaBatch[$f['index']]??null)?$metaBatch[$f['index']]:[];
        $caption=sanitize_text_field($meta['caption']??$legacyCaption);
        $altText=sanitize_text_field($meta['alt_text']??'');
        $credit=sanitize_text_field($meta['credit']??'');if($credit==='')$credit=$defaultCredit;
        $rights=(string)($meta['rights']??$legacyRights);if(!in_array($rights,['confirmed','pending','restricted'],true))$rights='pending';
        $checked[]=['file'=>$f,'sha'=>$sha,'ext'=>$ext,'mime'=>$mime,'dims'=>$dims,
            'caption'=>$caption,'credit'=>$credit,'alt_text'=>$altText,'rights'=>$rights];
    }

// Per-photo replacements. Each target is tied to the existing protected asset
// identity. Validate the entire batch before writing the release metadata.
$reuploads=[];$rawReplace=$_FILES['asset_replacements']??null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every target and file is validated below
if(is_array($rawReplace) && is_array($rawReplace['name']??null)){
    if(count($rawReplace['name'])>100)wp_die('Too many image fields.','Upload',['response'=>400]);
    foreach($rawReplace['name'] as $oldSha=>$filename){
        if(!is_string($oldSha) || !preg_match('/^[a-f0-9]{64}$/D',$oldSha)
            || !isset($index[$oldSha]) || !hpmp_is_image($index[$oldSha]['mime']??''))
            wp_die('Invalid target image. No changes saved.','Upload',['response'=>400]);
        $error=(int)($rawReplace['error'][$oldSha]??UPLOAD_ERR_NO_FILE);
        if($error===UPLOAD_ERR_NO_FILE && $filename==='')continue;
        $tmp=$rawReplace['tmp_name'][$oldSha]??'';
        $bytes=(int)($rawReplace['size'][$oldSha]??0);
        if($error!==UPLOAD_ERR_OK || !is_uploaded_file($tmp) || $bytes<1 || $bytes>20*1024*1024)
            wp_die('Replacement image upload failed or exceeds 20 MB. No changes saved.','Upload',['response'=>400]);
        $total+=$bytes;
        if($total>80*1024*1024)wp_die('Media uploads exceed 80 MB. Use smaller batches.','Upload',['response'=>400]);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $ext=['image/jpeg'=>'jpg','image/png'=>'png'][$mime]??'';
        $dims=$ext?@getimagesize($tmp):false;
        if(!$ext || !$dims || !(int)$dims[0] || !(int)$dims[1] || (int)$dims[0]*(int)$dims[1]>40000000)
            wp_die('Replacement must be a valid JPEG or PNG. No changes saved.','Upload',['response'=>400]);
        if(isset($deleteShas[$oldSha]))wp_die('Cannot replace and delete the same image together.','Upload',['response'=>409]);
        $sha=hash_file('sha256',$tmp);
        if($sha!==$oldSha && isset($index[$sha]))
            wp_die('Replacement is already another asset on this release. Select that image instead.','Upload',['response'=>409]);
        $reuploads[$oldSha]=['file'=>$tmp,'name'=>$filename,'sha'=>$sha,'bytes'=>$bytes,
            'ext'=>$ext,'mime'=>$mime,'dims'=>$dims];
    }
}
if(count($reuploads)+count($checked)>12)wp_die('Upload at most 12 files at a time.','Upload',['response'=>400]);
$replaceHashes=array_column($reuploads,'sha');
if(count($replaceHashes)!==count(array_unique($replaceHashes)))
    wp_die('Two image replacements cannot use identical new files.','Upload',['response'=>409]);
$replacementMap=[];
    // Explicit replacement operates only on selected package photos, never body copy or bytes.
    $replacePackage=!empty($_POST['replace_package_images']);
    if($replacePackage) {
        if(!array_filter($checked,static function($v){return in_array($v['mime'],['image/jpeg','image/png'],true);} ))
            wp_die('Select new JPG or PNG photos before replacing the current package selection. No release data changed.','Upload',['response'=>400]);
        $selected=array_values(array_filter($selected,static function($item)use($index){
            return !hpmp_is_image($index[$item['sha256']]['mime']??'');
        }));
    }
    if($checked) {
        if(!function_exists('hmpd_review_asset_dir'))wp_die('Protected storage is unavailable.','Upload',['response'=>503]);
        $replace=sanitize_text_field(wp_unslash($_POST['replace_sha']??''));
        if($replace && count($checked)!==1)wp_die('Replacement requires exactly one new file.','Upload',['response'=>400]);
        if(!is_dir(hmpd_review_asset_dir()) && !wp_mkdir_p(hmpd_review_asset_dir()))wp_die('Protected storage directory unavailable.','Upload',['response'=>503]);
        foreach($checked as $item) {
            $f=$item['file'];$sha=$item['sha'];$storage=$sha.'.'.$item['ext'];
            if (!hmpd_private_stored($storage) && !hmpd_private_store_upload($f['tmp_name'],$storage))wp_die('Protected upload failed. Release data was not saved.','Upload',['response'=>503]);
            if (!hmpd_private_matches($storage,$sha))wp_die('Protected asset checksum failed. Release data was not saved.','Upload',['response'=>503]);
            $plain=hmpd_private_bytes($storage);
            if (!isset($index[$sha])) {
                $assets[]=['filename'=>sanitize_file_name($f['name']),'storage_file'=>$storage,'sha256'=>$sha,
                    'mime'=>$item['mime'],'bytes'=>is_string($plain)?strlen($plain):0,'width'=>(int)$item['dims'][0],
                    'height'=>(int)$item['dims'][1],'caption'=>$item['caption'],'credit'=>$item['credit']];
                $index[$sha]=end($assets);
            }
            $selected[]=['sha256'=>$sha,'caption'=>$item['caption'],'credit'=>$item['credit'],
                'alt_text'=>$item['alt_text'],'usage'=>'','role'=>'gallery','rights'=>$item['rights'],'order'=>count($selected)];
        }
        if ($replace) $selected=array_values(array_filter($selected,static function($v)use($replace){return $v['sha256']!==$replace;}));
    }

if($reuploads){
    if(!is_dir(hmpd_review_asset_dir()) && !wp_mkdir_p(hmpd_review_asset_dir()))wp_die('Protected storage unavailable.','Upload',['response'=>503]);
    foreach($reuploads as $oldSha=>$r){
        $newSha=$r['sha'];$storage=$newSha.'.'.$r['ext'];
        if(hmpd_private_stored($storage) && !hmpd_private_matches($storage,$newSha)){
            $damaged=hmpd_private_disk_path($storage);
            $quarantine=hmpd_review_asset_dir().'/quarantine/'.basename($damaged).'.'.wp_generate_uuid4();
            if(!wp_mkdir_p(dirname($quarantine)) || !hmpd_fs()->move($damaged,$quarantine,false))wp_die('Cannot safely repair damaged original. No changes saved.','Upload',['response'=>503]);
        }
        if(!hmpd_private_stored($storage) && !hmpd_private_store_upload($r['file'],$storage))
            wp_die('Could not store the replacement original.','Upload',['response'=>503]);
        if(!hmpd_private_matches($storage,$newSha))
            wp_die('Replacement original failed checksum verification.','Upload',['response'=>503]);
        $plain=hmpd_private_bytes($storage);
        if($newSha===$oldSha)continue; // Exact original repaired. Approval identity remains unchanged.
        $oldAsset=$index[$oldSha];
        $nextAsset=['filename'=>sanitize_file_name($r['name']),'storage_file'=>$storage,
            'sha256'=>$newSha,'mime'=>$r['mime'],'bytes'=>is_string($plain)?strlen($plain):0,
            'width'=>(int)$r['dims'][0],'height'=>(int)$r['dims'][1],
            'caption'=>(string)($oldAsset['caption']??''),'credit'=>(string)($oldAsset['credit']??'')];
        foreach($assets as &$asset){
            if(($asset['sha256']??'')===$oldSha){$asset=$nextAsset;break;}
        }unset($asset);
        foreach($selected as &$item){if(($item['sha256']??'')===$oldSha)$item['sha256']=$newSha;}unset($item);
        unset($index[$oldSha]);$index[$newSha]=$nextAsset;
        $replacementMap[$oldSha]=$newSha;
    }
}
    usort($selected,function($a,$b){return $a['order']<=>$b['order'];});$seen=[];$selected=array_values(array_filter($selected,function($v)use(&$seen){if(isset($seen[$v['sha256']]))return false;$seen[$v['sha256']]=true;return true;}));
    $videos=[];foreach((array)wp_unslash($_POST['videos']??[]) as $i=>$v){if(isset($_POST['video_remove'][$i]))continue;if(!is_array($v))continue; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below
       $url=esc_url_raw($v['url']??'');if(!$url)continue;
        if(!hpmp_video_type($url))wp_die('Videos must be secure HTTPS links.','Video',['response'=>400]);
        $videos[]=['id'=>preg_match('/^[a-zA-Z0-9-]{8,64}$/D',(string)($v['id']??''))?$v['id']:wp_generate_uuid4(),'url'=>$url,'title'=>sanitize_text_field($v['title']??''),'caption'=>sanitize_text_field($v['caption']??''),'credit'=>sanitize_text_field($v['credit']??''),'usage'=>sanitize_text_field($v['usage']??''),'order'=>max(0,min(1000,(int)($v['order']??$i))),'rights'=>in_array($v['rights']??'',['confirmed','pending','restricted'],true)?$v['rights']:'pending'];
    }
    usort($videos,function($a,$b){return $a['order']<=>$b['order'];});
    $primary=sanitize_text_field(wp_unslash($_POST['primary_image']??''));
    if(isset($deleteShas[$primary]))$primary='';
    if(isset($replacementMap[$primary]))$primary=$replacementMap[$primary];
    $uploadPrimary=filter_var(sanitize_text_field(wp_unslash($_POST['upload_primary_index']??'')),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($uploadPrimary!==false && isset($checked[$uploadPrimary]) && hpmp_is_image($checked[$uploadPrimary]['mime'])) $primary=$checked[$uploadPrimary]['sha'];
    if($replacePackage && $uploadPrimary===false) {
        foreach($checked as $newItem) {
            if(hpmp_is_image($newItem['mime'])) { $primary=$newItem['sha'];break; }
        }
    }
    if(!in_array($primary,array_column($selected,'sha256'),true))$primary='';
    $pv=sanitize_text_field(wp_unslash($_POST['primary_video']??''));
    if(!in_array($pv,array_column($videos,'id'),true))$pv=count($videos)===1?$videos[0]['id']:'';
    $d=wp_unslash($_POST['distribution']??[]);if(!is_array($d))$d=[]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below
    $distribution=['contact'=>sanitize_text_field($d['contact']??''),'embargo_at'=>sanitize_text_field($d['embargo_at']??''),'keywords'=>sanitize_text_field($d['keywords']??''),'notes'=>sanitize_textarea_field($d['notes']??'')];
    $package=['schema'=>'holpress.media-package.v1','selected_assets'=>$selected,'primary_image_sha256'=>$primary,'videos'=>$videos,'primary_video_id'=>$pv,'profile'=>'ein_presswire','profile_version'=>'2026-11','distribution'=>$distribution];
    // Validate the complete candidate before altering any source metadata.
    $candidate=hmpd_review_snapshot($id);
    $candidate['assets']=$assets;
    $candidate['media_package']=$package;
    if(!hpmp_integrity($candidate))wp_die('Proposed package has invalid asset references. No release metadata was changed.','Validation',['response'=>409]);
    $previousAssets=hpmp_assets($id);$previousPackage=hpmp_package($id);
    if ($assets !== $previousAssets || $package !== $previousPackage) {
        // Revoke canonical approval before any asset or manifest change. The new
        // package is only approved through the existing client review action.
        delete_post_meta($id,'_hmpd_client_approval');
        if($assets!==$previousAssets) update_post_meta($id,'_hmpd_private_assets',$assets);
        update_post_meta($id,'_hmpd_press_media_package',$package);
    }
    $snap=hpmp_snapshot($id);
    if(!hpmp_integrity($snap) || !hmpd_review_asset_integrity(hmpd_review_snapshot($id))) {
        // Best-effort rollback; do not publish or export a broken package.
        update_post_meta($id,'_hmpd_private_assets',$previousAssets);
        if($previousPackage)update_post_meta($id,'_hmpd_press_media_package',$previousPackage);
        else delete_post_meta($id,'_hmpd_press_media_package');
        wp_die('Media integrity readback failed. Previous metadata restored; no approval or publication occurred.','Validation',['response'=>409]);
    }
    $version=hpmp_effective_version($id);
    if(function_exists('hmpd_review_event'))hmpd_review_event($id,['type'=>'media_revision','version_sha256'=>$version,'note'=>'Media package edited; requires fresh canonical client approval.']);
    update_post_meta($id,'_hmpd_review_last_version',$version);
    if (!hpmp_mlib_after_media_save($id))
        wp_die('Media saved under protected review, but the WordPress Media Library could not be synchronized. Approval and wire export remain blocked.','Media synchronization',['response'=>409]);
    $return=sanitize_key(wp_unslash((string)($_POST['return_to']??'')));
    if($return==='legacy_review') $location=home_url('/review/'.$id.'/?media_saved=1');
    elseif($return==='release_review') $location=home_url('/my-newsroom/article/'.$id.'/?media_saved=1');
    else $location=home_url('/my-newsroom/media/'.$id.'/?saved=1');
    wp_safe_redirect($location);exit;
}
add_action('admin_post_hpmp_save','hpmp_save');

/** Explicit single-photo removal from a draft release, with canonical approval invalidation. */
function hpmp_remove_asset() {
    $id=absint($_POST['release_id']??0);
    $sha=sanitize_text_field(wp_unslash($_POST['asset']??''));
    if (!$id || !hpmp_can_edit($id) || !preg_match('/^[a-f0-9]{64}$/D',$sha))
        wp_die('You cannot remove this release photo.','Media package',['response'=>403]);
    check_admin_referer('hpmp_remove_asset_'.$id.'_'.$sha,'hpmp_remove_nonce');
    $expected=sanitize_text_field(wp_unslash($_POST['expected_version']??''));
    if (!hash_equals(hpmp_effective_version($id),$expected))
        wp_die('This release changed. Reload before deleting a photo.','Version conflict',['response'=>409]);
    $assets=hpmp_assets($id);$index=hpmp_asset_index($id);
    if(!isset($index[$sha]))wp_die('Photo no longer belongs to this release.','Media package',['response'=>404]);
    $package=hpmp_package($id);
    // A dedicated delete cannot alter an approved or published release.
    $nextAssets=array_values(array_filter($assets,static function($a)use($sha){return (string)($a['sha256']??'')!==$sha;}));
    if($package) {
        $package['selected_assets']=array_values(array_filter((array)($package['selected_assets']??[]),static function($a)use($sha){return (string)($a['sha256']??'')!==$sha;}));
        if(($package['primary_image_sha256']??'')===$sha) $package['primary_image_sha256']='';
    }
    $candidate=hmpd_review_snapshot($id);$candidate['assets']=$nextAssets;
    if($package)$candidate['media_package']=$package;
    if($package && !hpmp_integrity($candidate))wp_die('Removal would invalidate the media package. No data was changed.','Media package',['response'=>409]);
    // Historical file bytes are NOT unlinked or repurposed.
    $previousAssets=$assets;$previousPackage=hpmp_package($id);
    delete_post_meta($id,'_hmpd_client_approval');
    update_post_meta($id,'_hmpd_private_assets',$nextAssets);
    if($package)update_post_meta($id,'_hmpd_press_media_package',$package);
    $snapshot=hpmp_snapshot($id);
    if(!hmpd_review_asset_integrity(hmpd_review_snapshot($id)) || ($package && !hpmp_integrity($snapshot))) {
        update_post_meta($id,'_hmpd_private_assets',$previousAssets);
        if($previousPackage) update_post_meta($id,'_hmpd_press_media_package',$previousPackage);
        else delete_post_meta($id,'_hmpd_press_media_package');
        wp_die('Removal integrity check failed. File selection restored; approval requires review.','Media package',['response'=>409]);
    }
    $version=hpmp_effective_version($id);
    if(function_exists('hmpd_review_event')) hmpd_review_event($id,['type'=>'media_removal','version_sha256'=>$version,'asset_sha256'=>$sha,'note'=>'Asset removed from release; protected bytes preserved. New client approval required.']);
    update_post_meta($id,'_hmpd_review_last_version',$version);
    if (!hpmp_mlib_after_media_save($id))
        wp_die('Photo was removed from the protected review package, but the WordPress featured image could not be synchronized. Approval remains blocked.','Media synchronization',['response'=>409]);
    $return=sanitize_key(wp_unslash((string)($_POST['return_to']??'')));
    wp_safe_redirect($return==='legacy_review'?home_url('/review/'.$id.'/?media_saved=1'):home_url('/my-newsroom/article/'.$id.'/?media_saved=1'));
    exit;
}
add_action('admin_post_hpmp_remove_asset','hpmp_remove_asset');

function hpmp_export() {
    $id=absint($_GET['release_id']??0);
    if(!$id||!current_user_can(HMPD_CAP_OPERATE)||!hpmp_can_view($id)||!hpmp_core_ready($id))wp_die('Publisher authorization required.','Export',['response'=>403]);
    check_admin_referer('hpmp_export_'.$id);
    $snap=hpmp_snapshot($id);$check=hpmp_wire_check($snap);
    if(!$check['ready']||!hmpd_review_approval_valid($id,hmpd_review_snapshot($id))||get_post_meta($id,'_hmpd_archival_immutable',true))wp_die('Approved package and wire readiness are required.','Export',['response'=>409]);
    if(!class_exists('ZipArchive'))wp_die('Secure ZIP export unavailable.','Export',['response'=>503]);
    $filename=hmpd_private_tempnam('.zip');$zip=new ZipArchive();if($filename===''||$zip->open($filename,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)wp_die('Could not prepare ZIP.','Export',['response'=>503]);
    $manifest=['schema'=>'holpress.wire-export.v1','release_id'=>$id,'version_sha256'=>hpmp_effective_version($id),'provider'=>'ein_presswire','media_package'=>$snap['media_package']];
    $zip->addFromString('manifest.json',wp_json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    $body=wp_kses_post($snap['content']);
    if(function_exists('hpmp_inline_wire_html'))$body=hpmp_inline_wire_html($id,$body);
    $zip->addFromString('release.html','<h1>'.esc_html($snap['title']).'</h1>'.$body);
    $index=hpmp_asset_index($id);foreach($snap['media_package']['selected_assets'] as $a){$file=$index[$a['sha256']]??null;if(!$file)continue;$plain=hmpd_private_bytes((string)$file['storage_file']);if(!is_string($plain)||!hash_equals($a['sha256'],hash('sha256',$plain))) { $zip->close();hmpd_private_temp_release($filename);wp_die('Asset integrity changed. Export blocked.','Export',['response'=>409]); }$zip->addFromString('assets/'.$file['storage_file'],$plain);}
    $zip->close();nocache_headers();header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="holpress-'.$id.'-'.substr($manifest['version_sha256'],0,12).'.zip"');header('Content-Length: '.filesize($filename));hmpd_send_file($filename);hmpd_private_temp_release($filename);exit;
}
add_action('admin_post_hpmp_export','hpmp_export');

// Inline image and video authoring inside the existing WordPress Visual/Code release editor.
require_once __DIR__.'/inline-authoring.php';

// Sync standard WordPress Media Library attachments and the reviewed lead image.
require_once __DIR__.'/media-library-sync.php';

// View Post routing and a shared release approval checklist (no new approval contract).
require_once __DIR__.'/review-workflow.php';

// Diagnose and safely recover an earlier signed publication, without new approval.
require_once __DIR__.'/publication-recovery.php';

// Distinguish exact-version approval from WordPress Pending status on the existing desk.
require_once __DIR__.'/dashboard-approval-state.php';

// Generic, owner-authorized revision editor for any published release.
require_once __DIR__.'/published-editor.php';
