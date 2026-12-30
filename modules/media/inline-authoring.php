<?php
/**
 * Release-body media authoring. Extends the existing Media Package and Classic Editor.
 * Does not alter canonical Press Room approvals or the Press Center editor/save routes.
 */
if (!defined('ABSPATH')) exit;

function hpmp_inline_edit_id() {
    if (hmpd_request_method() !== 'GET') return 0;
    $path = hmpd_request_path();
    if (!preg_match('~^my-newsroom/edit/([1-9][0-9]*)$~D', $path, $m)) return 0;
    return (int)$m[1];
}
function hpmp_inline_default_package($id) {
    $current = hpmp_package($id);
    return $current ?: [
        'schema'=>'holpress.media-package.v1', 'selected_assets'=>[],
        'primary_image_sha256'=>'', 'videos'=>[], 'primary_video_id'=>'',
        'profile'=>'ein_presswire','profile_version'=>'2026-11', 'distribution'=>[]
    ];
}
/** One release inventory, shared by Media Package and the body editor.
 * Selected images appear first. Other uploaded release images remain selectable
 * without uploading the same photograph again. */
function hpmp_inline_assets_for_editor($id) {
    if (!hpmp_can_view($id)) return [];
    $index=hpmp_asset_index($id);
    $p=hpmp_package($id);
    $selected=[];
    $result=[];
    foreach ((array)($p['selected_assets'] ?? []) as $selection) {
        if (!is_array($selection)) continue;
        $sha=(string)($selection['sha256']??'');
        if (isset($index[$sha])) $selected[$sha]=$selection;
    }
    $sorted=array_unique(array_merge(array_keys($selected),array_keys($index)));
    foreach ($sorted as $sha) {
        if (!isset($index[$sha]) || !hpmp_is_image($index[$sha]['mime']??''))continue;
        $asset=$index[$sha];$selection=$selected[$sha]??null;
        $healthy=hpmp_asset_healthy($asset);
        $preview=$healthy ? hpmp_safe_thumbnail_src($id,$asset) : '';
        $attachment=0;
        if($healthy && function_exists('hpmp_mlib_find')){
            $attachment=(int)hpmp_mlib_find($id,$sha);
            if($attachment && !get_post_meta($attachment,'_hpmp_private_attachment',true)){
                $url=wp_get_attachment_image_url($attachment,'medium_large');
                if($url && wp_http_validate_url($url))
                    $preview=add_query_arg('hpmp_v',substr($sha,0,12),$url);
            }
        }
        $result[]=[
            'sha'=>$sha,'filename'=>(string)($asset['filename']??'Photo'),
            'caption'=>(string)($selection['caption']??$asset['caption']??''),
            'credit'=>(string)($selection['credit']??$asset['credit']??''),
            'alt'=>(string)($selection['alt_text']??''),
            'rights'=>(string)($selection['rights']??'pending'),
            'selected'=>(bool)$selection,'attachmentId'=>$attachment,
            'preview'=>$preview,'previewFallback'=>hpmp_preview_url($id,$sha),
            'available'=>$healthy,
            'width'=>(int)($asset['width']??0),'height'=>(int)($asset['height']??0)
        ];
    }
    return $result;
}
function hpmp_inline_videos_for_editor($id) {
    $p=hpmp_package($id);
    $result=[];
    foreach((array)($p['videos']??[]) as $video) {
        if (!is_array($video)) continue;
        $result[]=[
            'id'=>(string)($video['id']??''),'url'=>(string)($video['url']??''),
            'title'=>(string)($video['title']??''),'caption'=>(string)($video['caption']??''),
            'credit'=>(string)($video['credit']??''),'rights'=>(string)($video['rights']??'pending'),
            'embedUrl'=>hpmp_video_embed((string)($video['url']??''))
        ];
    }
    return $result;
}
/** The existing release inventory and WordPress Media Library are one source for insertion. */
function hpmp_inline_editor_config($id) {
    return [
        'releaseId'=>$id,
        'assets'=>hpmp_inline_assets_for_editor($id),
        'videos'=>hpmp_inline_videos_for_editor($id),
        'version'=>hpmp_effective_version($id),
        'endpoint'=>admin_url('admin-post.php'),
        'nonce'=>wp_create_nonce('hpmp_inline_author_'.$id),
        'mediaPage'=>home_url('/my-newsroom/media/'.$id.'/'),
    ];
}

function hpmp_inline_print_editor_frame($id) {
    $config = hpmp_inline_editor_config($id); ?>
    <div id="hpmp-body-tools" class="hpmp-body-tools" role="group" aria-label="Insert media into release copy">
        <div class="hpmp-body-tools-label"><strong>Insert into release</strong><span>Add media at the cursor position</span></div>
        <div class="hpmp-body-tools-actions">
            <button type="button" class="hpmp-body-tool-button" data-hpmp-open="image"><span aria-hidden="true">▧</span> Insert image</button>
            <button type="button" class="hpmp-body-tool-button" data-hpmp-open="video"><span aria-hidden="true">▷</span> Insert video</button>
        </div>
    </div>
    <section id="hpmp-body-shelf" class="hpmp-body-shelf" aria-labelledby="hpmp-body-shelf-label">
      <div class="hpmp-body-shelf-head"><strong id="hpmp-body-shelf-label">Media already uploaded for this release</strong><span>No need to upload a file again to place it in the article.</span></div>
      <div id="hpmp-body-shelf-items" class="hpmp-body-shelf-items" aria-live="polite"></div>
    </section>
    <dialog id="hpmp-body-dialog" class="hpmp-body-dialog" aria-labelledby="hpmp-body-dialog-title">
      <div class="hpmp-dialog-header"><div><span class="hpmp-dialog-eyebrow">RELEASE EDITOR</span><h2 id="hpmp-body-dialog-title">Insert media</h2><p>Select a photo or hosted video. Media stays in the existing release package.</p></div><button type="button" id="hpmp-dialog-close" class="hpmp-dialog-close" aria-label="Close media picker">×</button></div>
      <div class="hpmp-dialog-tabs" role="tablist" aria-label="Media type"><button type="button" role="tab" id="hpmp-tab-image" aria-controls="hpmp-panel-image" aria-selected="true" data-hpmp-tab="image">Images</button><button type="button" role="tab" id="hpmp-tab-video" aria-controls="hpmp-panel-video" aria-selected="false" data-hpmp-tab="video">Videos</button></div>
      <section id="hpmp-panel-image" role="tabpanel" aria-labelledby="hpmp-tab-image">
        <div class="hpmp-dialog-section-head"><strong>Photos already uploaded for this release</strong><span id="hpmp-image-count"></span></div>
        <div id="hpmp-inline-asset-list" class="hpmp-inline-asset-list" aria-label="Photos available to insert"></div>
        <div class="hpmp-inline-upload-box">
          <div><h3>Upload new photos</h3><p>Use an image already shown above, or upload new JPG/PNG photos here. Each photo is saved to the same release media inventory.</p></div>
          <input type="file" id="hpmp-body-files" accept="image/jpeg,image/png,.jpg,.jpeg,.png" multiple aria-label="Select photographs">
          <div id="hpmp-body-file-queue" class="hpmp-body-file-queue"></div>
          <button type="button" id="hpmp-inline-upload-button" class="hpmp-dialog-primary" disabled>Upload to release</button>
        </div>
      </section>
      <section id="hpmp-panel-video" role="tabpanel" aria-labelledby="hpmp-tab-video" hidden>
        <div class="hpmp-dialog-section-head"><strong>Video references in this release</strong></div>
        <div id="hpmp-inline-video-list" class="hpmp-inline-video-list"></div>
        <form id="hpmp-body-video-form" class="hpmp-body-video-form">
          <h3>Add a video reference</h3>
          <label>Video URL <input required type="url" name="url" placeholder="https://www.youtube.com/watch?v=..."></label>
          <label>Title <input required name="title" maxlength="240"></label>
          <label>Caption <textarea required name="caption" rows="2"></textarea></label>
          <div class="hpmp-body-field-cols"><label>Video credit <input required name="credit" maxlength="240"></label><label>Usage rights <select name="rights"><option value="pending">Pending verification</option><option value="confirmed">Confirmed</option><option value="restricted">Restricted</option></select></label></div>
          <button type="submit" class="hpmp-dialog-primary">Add video and insert</button>
        </form>
      </section>
      <div id="hpmp-body-message" role="status" aria-live="polite"></div>
      <div class="hpmp-dialog-footer"><span>Inline media is also part of the release's protected media package.</span><a href="<?php echo esc_url($config['mediaPage']); ?>" target="_blank" rel="noopener">Manage media package</a></div>
    </dialog>
<?php
}
/** The Press Center editor is a standalone page that prints wp_footer(); add the media tools there. */
add_action('template_redirect', function() {
    $id=hpmp_inline_edit_id();
    if(!$id || !is_user_logged_in() || !hpmp_can_edit($id)) return;
    $config=wp_json_encode(hpmp_inline_editor_config($id));
    if(!is_string($config)) return;
    wp_enqueue_style('hpmp-inline-authoring', hmpd_asset_url('media/inline-authoring.css'), [], HMPD_VERSION);
    wp_enqueue_script('hpmp-inline-authoring', hmpd_asset_url('media/inline-authoring.js'), [], HMPD_VERSION, ['in_footer' => true]);
    wp_add_inline_script('hpmp-inline-authoring', 'window.hpmpBodyConfig='.$config.';', 'before');
    add_action('wp_footer', static function() use($id) { hpmp_inline_print_editor_frame($id); }, 5);
}, -23100);

/** Inline body shortcodes are bound to one original release asset and current access. */
function hpmp_inline_public_asset_url($id,$sha) {
    foreach((array)get_post_meta($id,'_hmpd_assets',true) as $asset) {
        if(!is_array($asset) || !hash_equals($sha,(string)($asset['sha256']??'')))continue;
        $url=(string)($asset['url']??'');
        if($url && wp_http_validate_url($url)) return $url;
    }
    return '';
}
function hpmp_inline_selected_asset($id,$sha) {
    $p=hpmp_package($id);
    foreach((array)($p['selected_assets']??[]) as $item) {
        if(is_array($item) && hash_equals($sha,(string)($item['sha256']??''))) return $item;
    }
    return null;
}
function hpmp_inline_render_image($attrs) {
    $a=shortcode_atts(['release'=>'','sha'=>''], $attrs,'hpmp_image');
    $id=absint($a['release']);$sha=(string)$a['sha'];
    if(!$id || get_post_type($id)!=='hmpd_release' || !preg_match('/^[a-f0-9]{64}$/D',$sha))return '';
    $selection=hpmp_inline_selected_asset($id,$sha);
    $asset=hpmp_asset_index($id)[$sha]??null;
    if(!$selection || !$asset || !hpmp_is_image($asset['mime']??''))return '';
    $public=get_post_status($id)==='publish';
    if($public) {
        if(($selection['rights']??'')!=='confirmed' || (function_exists('hmpd_newsroom_public_release') && !hmpd_newsroom_public_release($id)))return '';
        $src=hpmp_inline_public_asset_url($id,$sha);
    } else {
        if(!is_user_logged_in() || !hpmp_can_view($id))return '';
        $src=hpmp_asset_healthy($asset) ? hpmp_safe_thumbnail_src($id,$asset) : '';
    }
    if(!$src)return '';
    $alt=(string)($selection['alt_text']??$selection['caption']??'');
    $caption=(string)($selection['caption']??'');$credit=(string)($selection['credit']??'');
    return '<figure class="hpmp-inline-content hpmp-inline-photo"><img loading="lazy" decoding="async" src="'.hpmp_safe_image_src_attr($src).'" alt="'.esc_attr($alt).'" />'
        .($caption||$credit?'<figcaption>'.esc_html($caption).($credit?'<small>Photo: '.esc_html($credit).'</small>':'').'</figcaption>':'').'</figure>';
}
add_shortcode('hpmp_image','hpmp_inline_render_image');
function hpmp_inline_render_video($attrs) {
    $a=shortcode_atts(['release'=>'','id'=>''], $attrs, 'hpmp_video');
    $release=absint($a['release']);$videoId=(string)$a['id'];
    if(!$release || get_post_type($release)!=='hmpd_release' || !preg_match('/^[a-zA-Z0-9-]{8,64}$/D',$videoId))return '';
    $public=get_post_status($release)==='publish';
    if(!$public && (!is_user_logged_in()||!hpmp_can_view($release)))return '';
    foreach((array)(hpmp_package($release)['videos']??[]) as $v) {
        if(!is_array($v)||!hash_equals($videoId,(string)($v['id']??'')))continue;
        if($public && ($v['rights']??'')!=='confirmed')return '';
        $url=(string)($v['url']??'');$embed=hpmp_video_embed($url);
        $title=(string)($v['title']??'Release video');$caption=(string)($v['caption']??'');
        $body=$embed?'<iframe src="'.esc_url($embed).'" title="'.esc_attr($title).'" loading="lazy" allow="accelerometer; autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>'
            :'<p><a href="'.esc_url($url).'" target="_blank" rel="noopener noreferrer">'.esc_html($title).'</a></p>';
        return '<figure class="hpmp-inline-content hpmp-inline-video"><div class="hpmp-inline-video-frame">'.$body.'</div>'
            .($caption?'<figcaption>'.esc_html($caption).'</figcaption>':'').'</figure>';
    }
    return '';
}
add_shortcode('hpmp_video','hpmp_inline_render_video');

/**
 * Render media placed in release copy for both restricted review and the public
 * Press Room. The canonical templates call wp_kses_post(get_the_content())
 * directly, so WordPress does NOT run shortcodes there. Keep the content saved
 * in the database untouched: expand only the rendered article body.
 */
function hpmp_inline_expand_review_content($html) {
    if(!is_string($html) || strpos($html,'[hpmp_')===false) return $html;
    // Only operate inside the article body. Never touch headers, form inputs,
    // workflow evidence, historical source copy, or unrelated posts.
    $scopes=[
        ['~<div\\b[^>]*\\bclass=["\\\'][^"\\\']*\\bhmcp-article-body\\b[^"\\\']*["\\\'][^>]*>~i','</div>'],
        ['~<div\\b[^>]*\\bclass=["\\\'][^"\\\']*\\bhm-release-copy\\b[^"\\\']*["\\\'][^>]*>~i','</div>'],
        ['~<article\\b[^>]*\\bclass=["\\\'][^"\\\']*\\bhm-release-copy\\b[^"\\\']*["\\\'][^>]*>~i','</article>'],
    ];
    foreach($scopes as $scope) {
        if(!preg_match($scope[0],$html,$m,PREG_OFFSET_CAPTURE))continue;
        $openEnd=$m[0][1]+strlen($m[0][0]);
        $tagName=$scope[1]==='</article>'?'article':'div';
        // Find the matching closing element rather than stopping at the first
        // nested </div>. Releases may contain editorial blocks and galleries.
        $depth=1;$end=false;
        $tail=substr($html,$openEnd);
        if(preg_match_all('~</?'.$tagName.'\b[^>]*>~i',$tail,$tags,PREG_OFFSET_CAPTURE)){
            foreach($tags[0] as $found){
                $closing=str_starts_with($found[0],'</');
                $depth+=$closing?-1:1;
                if($depth===0){$end=$openEnd+$found[1];break;}
            }
        }
        if($end===false)continue;
        $part=substr($html,$openEnd,$end-$openEnd);
        $tag='~\\[hpmp_(?:image|video)\\b[^\\]]{0,900}\\]~i';
        // Existing approved releases can contain image tokens inserted inside
        // <figcaption>. Move the image before that caption instead of making
        // invalid nested figure markup. The authored caption is retained.
        $part=preg_replace_callback(
            '~(<figure\\b[^>]*>\\s*<figcaption\\b[^>]*>)((?:(?!</figcaption>).)*?)(\\[hpmp_image\\b[^\\]]{0,900}\\])((?:(?!</figcaption>).)*?)(</figcaption>\\s*</figure>)~is',
            static function($match){
                $render=do_shortcode($match[3]);
                if(!preg_match('~<img\\b[^>]*>~i',$render,$image))
                    return $match[1].$match[2].$match[4].$match[5];
                // One valid figure with the approved image and the original
                // human-written caption. Do not duplicate the generated caption.
                $opening=preg_replace('~<figcaption\\b[^>]*>\\s*$~i','',$match[1]);
                // Legacy figure had no media class, letting a 4K photo overflow.
                $opening=preg_replace_callback('~^<figure\b([^>]*)>~i',static function($tag){
                    $attrs=$tag[1];
                    if(preg_match('~\bclass\s*=\s*([\"\'])(.*?)\1~is',$attrs,$class)) {
                        $names=trim($class[2].' hpmp-inline-content hpmp-inline-photo');
                        $attrs=str_replace($class[0],'class='.$class[1].esc_attr($names).$class[1],$attrs);
                    } else $attrs.=' class="hpmp-inline-content hpmp-inline-photo"';
                    return '<figure'.$attrs.'>';
                },$opening,1);
                return $opening.$image[0].'<figcaption>'.$match[2].$match[4].$match[5];
            },$part);
        // Authors also had a standalone image token followed by a legacy
        // caption-only figure. Merge those into one real media figure.
        $part=preg_replace_callback(
            '~(\\[hpmp_image\\b[^\\]]{0,900}\\])\\s*<figure\\b[^>]*>\\s*<figcaption\\b[^>]*>(.*?)</figcaption>\\s*</figure>~is',
            static function($match){
                $render=do_shortcode($match[1]);
                if(!preg_match('~<img\\b[^>]*>~i',$render,$image))return '<figure><figcaption>'.$match[2].'</figcaption></figure>';
                return '<figure class="hpmp-inline-content hpmp-inline-photo">'.$image[0].'<figcaption>'.$match[2].'</figcaption></figure>';
            },$part);
        // Image and video figures must never be nested inside paragraphs.
        // Split mixed-text paragraphs around each placed media object.
        $mixed='~<p(\\b[^>]*)>((?:(?!</p>).)*?)(\\[hpmp_(?:image|video)\\b[^\\]]{0,900}\\])((?:(?!</p>).)*?)</p>~is';
        for($i=0;$i<12 && preg_match($mixed,$part);$i++) {
            $part=preg_replace_callback($mixed,static function($match){
                $before=trim($match[2]);$after=trim($match[4]);
                return ($before?'<p'.$match[1].'>'.$before.'</p>':'')
                    .do_shortcode($match[3])
                    .($after?'<p'.$match[1].'>'.$after.'</p>':'');
            },$part);
        }
        $part=preg_replace_callback($tag,static function($match){return do_shortcode($match[0]);},$part);
        return substr($html,0,$openEnd).$part.substr($html,$end);
    }
    return $html;
}
add_action('template_redirect', function(){
    if(!in_array(hmpd_request_method(),['GET','HEAD'],true))return;
    // Public article views must render real approved media. The Press Room
    // public template bypasses apply_filters('the_content', ...).
    if(function_exists('is_singular') && is_singular('hmpd_release')){
        $id=(int)get_queried_object_id();
        if($id && get_post_status($id)==='publish')hmpd_start_response_filter('hpmp_inline_expand_review_content');
        return;
    }
    $path=hmpd_request_path();
    if(!preg_match('~^(review|my-newsroom/article)/([1-9][0-9]*)$~D',$path,$m))return;
    $id=(int)$m[2];
    if(!is_user_logged_in() || !hpmp_can_view($id))return;
    hmpd_start_response_filter('hpmp_inline_expand_review_content');
},-23200);

function hpmp_inline_require_author($id) {
    if(!$id || !is_user_logged_in() || !hpmp_can_edit($id))wp_send_json_error(['message'=>'Not authorized to change release media.'],403);
    if(!check_ajax_referer('hpmp_inline_author_'.$id,'nonce',false))wp_send_json_error(['message'=>'Security token expired. Reload the editor.'],403);
    $expected=sanitize_text_field(wp_unslash((string)($_POST['expected_version']??'')));
    if(!$expected || !hash_equals(hpmp_effective_version($id),$expected))wp_send_json_error(['message'=>'Release media changed. Reload to avoid overwriting newer edits.'],409);
}
function hpmp_inline_commit_media($id,$assets,$package,$event) {
    $currentAssets=hpmp_assets($id);$currentPackage=hpmp_package($id);
    $candidate=hmpd_review_snapshot($id);$candidate['assets']=$assets;$candidate['media_package']=$package;
    if(!hpmp_integrity($candidate))wp_send_json_error(['message'=>'Media metadata did not pass the integrity check.'],409);
    // Revocation precedes changing media selection. No publication occurs.
    delete_post_meta($id,'_hmpd_client_approval');
    if($assets!==$currentAssets)update_post_meta($id,'_hmpd_private_assets',$assets);
    update_post_meta($id,'_hmpd_press_media_package',$package);
    $snapshot=hpmp_snapshot($id);
    if(!hmpd_review_asset_integrity(hmpd_review_snapshot($id)) || !hpmp_integrity($snapshot)) {
        update_post_meta($id,'_hmpd_private_assets',$currentAssets);
        if($currentPackage)update_post_meta($id,'_hmpd_press_media_package',$currentPackage);
        else delete_post_meta($id,'_hmpd_press_media_package');
        wp_send_json_error(['message'=>'Integrity verification failed; media selection restored.'],409);
    }
    $version=hpmp_effective_version($id);
    hmpd_review_event($id,['type'=>$event,'version_sha256'=>$version,'note'=>'Inline editor media changed; fresh client approval is required.']);
    update_post_meta($id,'_hmpd_review_last_version',$version);
    return $version;
}
/** One file per call; the client queues multiple images serially to protect version concurrency. */
// phpcs:disable WordPress.Security.NonceVerification.Missing -- each handler reads release_id, then hpmp_inline_require_author() verifies the per-release nonce before any other field is used
function hpmp_inline_upload() {
    $id=absint($_POST['release_id']??0);hpmp_inline_require_author($id);
    $file=$_FILES['inline_image']??null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by is_uploaded_file, size, finfo type and SHA-256 below
    if(!is_array($file)||($file['error']??99)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??''))wp_send_json_error(['message'=>'Select a valid image.'],400);
    if(($file['size']??0)<1 || ($file['size']??0)>20*1024*1024)wp_send_json_error(['message'=>'Each image must be under 20 MB.'],400);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext=['image/jpeg'=>'jpg','image/png'=>'png'][$mime]??'';
    if(!$ext)wp_send_json_error(['message'=>'Only JPEG and PNG can be inserted into the release body.'],415);
    $dims=@getimagesize($file['tmp_name']);
    if(!$dims||empty($dims[0])||empty($dims[1]))wp_send_json_error(['message'=>'Image dimensions could not be read.'],400);
    $caption=sanitize_text_field(wp_unslash((string)($_POST['caption']??'')));
    $alt=sanitize_text_field(wp_unslash((string)($_POST['alt']??'')));
    $credit=sanitize_text_field(wp_unslash((string)($_POST['credit']??'')));
    $rights=sanitize_key(wp_unslash((string)($_POST['rights']??'pending')));
    if(!$caption||!$alt||!$credit || !in_array($rights,['pending','confirmed','restricted'],true))wp_send_json_error(['message'=>'Caption, alt text, credit and usage rights are required.'],400);
    $sha=hash_file('sha256',$file['tmp_name']);$store=$sha.'.'.$ext;
    if(!hmpd_private_storage_ready())wp_send_json_error(['message'=>'Protected upload storage unavailable.'],503);
    if(hmpd_private_stored($store)) {
        if(!hmpd_private_matches($store,$sha))wp_send_json_error(['message'=>'Stored file checksum mismatch.'],409);
    } elseif(!hmpd_private_store_upload($file['tmp_name'],$store)) wp_send_json_error(['message'=>'Protected upload failed.'],503);
    $plain=hmpd_private_bytes($store);
    $assets=hpmp_assets($id);$index=hpmp_asset_index($id);
    if(!isset($index[$sha]))$assets[]=[
        'filename'=>sanitize_file_name($file['name']),'storage_file'=>$store,'sha256'=>$sha,'mime'=>$mime,
        'bytes'=>is_string($plain)?strlen($plain):0,'width'=>(int)$dims[0],'height'=>(int)$dims[1],
        'caption'=>$caption,'credit'=>$credit
    ];
    $p=hpmp_inline_default_package($id);
    $selected=false;
    foreach((array)$p['selected_assets'] as $selection)if(is_array($selection)&&($selection['sha256']??'')===$sha)$selected=true;
    if(!$selected)$p['selected_assets'][]=[
        'sha256'=>$sha,'caption'=>$caption,'credit'=>$credit,'alt_text'=>$alt,'rights'=>$rights,
        'role'=>'gallery','usage'=>'','order'=>count($p['selected_assets'])
    ];
    if(!$p['primary_image_sha256'])$p['primary_image_sha256']=$sha;
    $version=$selected ? hpmp_effective_version($id) : hpmp_inline_commit_media($id,$assets,$p,'inline_image_upload');
    if(function_exists('hpmp_mlib_after_media_save') && !hpmp_mlib_after_media_save($id))
        wp_send_json_error(['message'=>'Photo was saved, but Media Library synchronization requires repair. Reload the release before another change.'],503);
    $items=hpmp_inline_assets_for_editor($id);
    $picked=null;foreach($items as $item)if($item['sha']===$sha)$picked=$item;
    wp_send_json_success(['asset'=>$picked,'version'=>$version,'approvalRequired'=>true]);
}
add_action('admin_post_hpmp_inline_upload','hpmp_inline_upload');
/** Reuse an existing release upload from the body editor with no second file upload. */
function hpmp_inline_select_existing() {
    $id=absint($_POST['release_id']??0);hpmp_inline_require_author($id);
    $sha=sanitize_text_field(wp_unslash((string)($_POST['sha']??'')));
    $index=hpmp_asset_index($id);
    if(!preg_match('/^[a-f0-9]{64}$/D',$sha) || !isset($index[$sha])
       || !hpmp_is_image($index[$sha]['mime']??'') || !hpmp_asset_healthy($index[$sha]))
        wp_send_json_error(['message'=>'Image unavailable in this release.'],409);
    $package=hpmp_inline_default_package($id);
    foreach((array)$package['selected_assets'] as $item){
        if(is_array($item) && ($item['sha256']??'')===$sha)
            wp_send_json_success(['asset'=>hpmp_inline_assets_for_editor($id),'version'=>hpmp_effective_version($id)]);
    }
    $asset=$index[$sha];
    $package['selected_assets'][]=['sha256'=>$sha,'caption'=>(string)($asset['caption']??''),
        'credit'=>(string)($asset['credit']??''),'alt_text'=>(string)($asset['caption']??''),
        'rights'=>'pending','role'=>'gallery','usage'=>'','order'=>count($package['selected_assets'])];
    if(empty($package['primary_image_sha256']))$package['primary_image_sha256']=$sha;
    $version=hpmp_inline_commit_media($id,hpmp_assets($id),$package,'inline_asset_selected');
    if(function_exists('hpmp_mlib_after_media_save') && !hpmp_mlib_after_media_save($id))
        wp_send_json_error(['message'=>'Image was added, but Media Library synchronization requires repair.'],503);
    wp_send_json_success(['asset'=>hpmp_inline_assets_for_editor($id),'version'=>$version,'approvalRequired'=>true]);
}
add_action('admin_post_hpmp_inline_select_existing','hpmp_inline_select_existing');
function hpmp_inline_video_add() {
    $id=absint($_POST['release_id']??0);hpmp_inline_require_author($id);
    $url=esc_url_raw(wp_unslash((string)($_POST['url']??'')));
    if(!hpmp_video_type($url))wp_send_json_error(['message'=>'Use an HTTPS hosted video URL.'],400);
    $title=sanitize_text_field(wp_unslash((string)($_POST['title']??'')));
    $caption=sanitize_text_field(wp_unslash((string)($_POST['caption']??'')));
    $credit=sanitize_text_field(wp_unslash((string)($_POST['credit']??'')));
    $rights=sanitize_key(wp_unslash((string)($_POST['rights']??'pending')));
    if(!$title||!$caption||!$credit||!in_array($rights,['pending','confirmed','restricted'],true))wp_send_json_error(['message'=>'Title, caption, credit and usage rights are required.'],400);
    $p=hpmp_inline_default_package($id);
    $video=['id'=>wp_generate_uuid4(),'url'=>$url,'title'=>$title,'caption'=>$caption,'credit'=>$credit,
        'rights'=>$rights,'usage'=>'','order'=>count($p['videos'])];
    $p['videos'][]=$video;
    if(!$p['primary_video_id'])$p['primary_video_id']=$video['id'];
    $version=hpmp_inline_commit_media($id,hpmp_assets($id),$p,'inline_video_added');
    wp_send_json_success(['video'=>$video,'version'=>$version,'approvalRequired'=>true]);
}
add_action('admin_post_hpmp_inline_video_add','hpmp_inline_video_add');

/** Integrate with the real WordPress Visual toolbar when TinyMCE supports custom buttons. */
// phpcs:enable WordPress.Security.NonceVerification.Missing
function hpmp_inline_editor_scope() {
    $id=hpmp_inline_edit_id();
    return $id && is_user_logged_in() && hpmp_can_edit($id);
}
add_filter('mce_external_plugins', static function($plugins){
    if(hpmp_inline_editor_scope())$plugins['hpmp_inline']=hmpd_asset_url('media/tinymce-inline-buttons.js').'?ver='.HMPD_VERSION;
    return $plugins;
});
add_filter('mce_buttons', static function($buttons){
    if(hpmp_inline_editor_scope()){$buttons[]='hpmp_media_image';$buttons[]='hpmp_media_video';}
    return $buttons;
},50);
add_filter('mce_css', static function($css){
    if(hpmp_inline_editor_scope())$css.=($css?',':'').hmpd_asset_url('media/inline-authoring.css').'?ver='.HMPD_VERSION;
    return $css;
});
add_action('wp_enqueue_scripts',static function(){
    if(function_exists('is_singular') && is_singular('hmpd_release'))
        wp_enqueue_style('hpmp-inline-content',hmpd_asset_url('media/inline-authoring.css'),[],HMPD_VERSION);
});

/** Wire HTML references packaged image files rather than private preview URLs or raw shortcodes. */
function hpmp_inline_wire_html($id,$html) {
    if(strpos($html,'[hpmp_')===false)return $html;
    $index=hpmp_asset_index($id);
    $html=preg_replace('~<p>\s*(\[hpmp_(?:image|video)\s+[^\]\r\n]{1,500}\])\s*</p>~i','$1',$html);
    return preg_replace_callback('~\[hpmp_(image|video)\s+([^\]\r\n]{1,500})\]~',static function($match)use($id,$index){
        $attrs=shortcode_parse_atts($match[2]);
        if(!is_array($attrs)||(int)($attrs['release']??0)!==$id)return '';
        if($match[1]==='image') {
            $sha=(string)($attrs['sha']??'');
            if(!preg_match('/^[a-f0-9]{64}$/D',$sha) || !isset($index[$sha]))return '';
            $selection=hpmp_inline_selected_asset($id,$sha);
            if(!$selection || ($selection['rights']??'')!=='confirmed')return '';
            $file=(string)($index[$sha]['storage_file']??'');
            if(!preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D',$file))return '';
            $alt=(string)($selection['alt_text']??$selection['caption']??'');
            $caption=(string)($selection['caption']??'');
            $credit=(string)($selection['credit']??'');
            return '<figure><img src="assets/'.esc_attr($file).'" alt="'.esc_attr($alt).'">'
                .'<figcaption>'.esc_html($caption).($credit?' · Photo: '.esc_html($credit):'').'</figcaption></figure>';
        }
        $videoId=(string)($attrs['id']??'');
        foreach((array)(hpmp_package($id)['videos']??[]) as $video) {
            if(!is_array($video) || ($video['id']??'')!==$videoId || ($video['rights']??'')!=='confirmed')continue;
            $url=(string)($video['url']??'');if(!hpmp_video_type($url))return '';
            return '<p>Video: <a href="'.esc_url($url).'">'.esc_html((string)($video['title']??'Video')).'</a></p>';
        }
        return '';
    },$html);
}
