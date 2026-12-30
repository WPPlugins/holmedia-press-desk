<?php
/**
 * holPress Media Library bridge. Keep canonical release review/private-file contracts.
 * WordPress attachments are the index and Featured Image UI. Private originals stay
 * outside web root until the existing publisher approval gate releases copies.
 */
if (!defined('ABSPATH')) exit;

function hpmp_mlib_valid_release($id) {
    return $id > 0 && get_post_type($id)==='hmpd_release'
        && in_array(get_post_status($id), ['draft','pending'], true)
        && !get_post_meta($id, '_hmpd_archival_immutable', true)
        && function_exists('hpmp_core_ready') && hpmp_core_ready($id);
}
function hpmp_mlib_file_sha($file) {
    if (!is_string($file) || !is_file($file) || !is_readable($file) || filesize($file)>20*1024*1024) return '';
    $private = realpath(hmpd_private_dir());
    $real = realpath($file);
    if ($private && $real && strncmp($real, $private.DIRECTORY_SEPARATOR, strlen($private)+1)===0) return hmpd_private_sha256_at($real);
    return (string)hash_file('sha256', $file);
}
function hpmp_mlib_authorized_path($id, $file) {
    if (!is_string($file) || !is_file($file)) return false;
    $real = realpath($file);
    $private = function_exists('hmpd_review_asset_dir') ? realpath(hmpd_review_asset_dir()) : false;
    $uploads = wp_upload_dir();
    $public = !empty($uploads['basedir']) ? realpath($uploads['basedir']) : false;
    if (!$real) return false;
    foreach ([$private, $public] as $base) {
        if ($base && strncmp($real, $base.DIRECTORY_SEPARATOR, strlen($base)+1)===0) return true;
    }
    return false;
}
/** A featured attachment must point to the actual same bytes as a reviewed asset. */
function hpmp_mlib_sha_for_attachment($id, $attachmentId) {
    if (!$attachmentId || get_post_type($attachmentId)!=='attachment') return '';
    $parent = (int)wp_get_post_parent_id($attachmentId);
    // Never silently take another organization's existing attachment.
    if ($parent && $parent !== (int)$id) return '';
    $file = get_attached_file($attachmentId);
    $migrated = is_string($file) && get_post_meta($attachmentId, '_hpmp_private_attachment', true)
        && preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D', basename($file)) && !hpmp_mlib_authorized_path($id, $file);
    if ($migrated) {
        // Attachment recorded before storage moved: match the same stored file in canonical storage.
        $sha = hmpd_private_sha256(basename($file));
    } elseif (!hpmp_mlib_authorized_path($id, $file)) {
        return '';
    } else {
        $sha = hpmp_mlib_file_sha($file);
    }
    if ($sha === '') return '';
    $tag = (string)get_post_meta($attachmentId, '_hpmp_sha256', true);
    if ($tag && $tag!==$sha) return '';
    return $sha;
}
function hpmp_mlib_find($id, $sha) {
    // The featured image is the first match and is never duplicated.
    $featured = (int)get_post_thumbnail_id($id);
    if ($featured && hash_equals($sha, hpmp_mlib_sha_for_attachment($id, $featured))) return $featured;
    $posts = get_posts(['post_type'=>'attachment','post_status'=>['inherit','private'],'post_parent'=>$id,
        'posts_per_page'=>-1,'fields'=>'ids','orderby'=>'ID','order'=>'DESC']);
    foreach ($posts as $attachmentId) {
        if (hash_equals($sha, hpmp_mlib_sha_for_attachment($id, (int)$attachmentId))) return (int)$attachmentId;
    }
    return 0;
}
function hpmp_mlib_meta($id, $asset, $selected) {
    $cap = sanitize_text_field((string)($selected['caption'] ?? $asset['caption'] ?? ''));
    $credit = sanitize_text_field((string)($selected['credit'] ?? $asset['credit'] ?? ''));
    $alt = sanitize_text_field((string)($selected['alt_text'] ?? ''));
    return ['caption'=>$cap,'credit'=>$credit,'alt'=>$alt];
}
/** Register an attachment without exposing protected drafts in public uploads. */
function hpmp_mlib_ensure($id, $asset, $selected=null) {
    $sha = (string)($asset['sha256']??'');
    $name = (string)($asset['filename']??'');
    $stored = (string)($asset['storage_file']??'');
    if (!preg_match('/^[a-f0-9]{64}$/D', $sha) || !preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D', $stored)
        || strpos($stored, $sha.'.')!==0) return 0;
    if (!hmpd_private_matches($stored, $sha)) return 0;
    $path = hmpd_private_disk_path($stored);
    $existing = hpmp_mlib_find($id, $sha);
    $meta = hpmp_mlib_meta($id, $asset, is_array($selected)?$selected:[]);
    if (!$existing) {
        $args = ['post_mime_type'=>(string)($asset['mime']??'application/octet-stream'),
            'post_title'=>sanitize_file_name(pathinfo($name, PATHINFO_FILENAME)),
            'post_excerpt'=>$meta['caption'],
            'post_content'=>'Photo credit: '.$meta['credit'],
            'post_status'=>'private','post_parent'=>$id,
            // A private URL stays private even if the companion is deactivated.
            'guid'=>hpmp_preview_url($id,$sha)];
        $newId = wp_insert_attachment($args, $path, $id, true);
        if (is_wp_error($newId) || !$newId) return 0;
        $existing = (int)$newId;
        // Metadata remains private, but image_downsize below provides a real authenticated preview.
        // Never publish derivatives while the release is pending.
        $md=['file'=>$stored,'width'=>(int)($asset['width']??0),
            'height'=>(int)($asset['height']??0),'sizes'=>[],'image_meta'=>[]];
        wp_update_attachment_metadata($existing,$md);
        update_post_meta($existing,'_hpmp_private_attachment',1);
    } else {
        $post=get_post($existing);
        if ($post && is_array($selected) && $selected && ($post->post_excerpt??'') !== $meta['caption']) {
            wp_update_post(['ID'=>$existing,'post_excerpt'=>$meta['caption']]);
        }
    }
    if (get_post_meta($existing, '_hpmp_private_attachment', true)) {
        hmpd_keep_attachment_private((int)$existing);
        // wp_insert_attachment() must retain the actual absolute protected path.
        // A relative uploads path leaves the WordPress editor with an empty image.
        if (get_attached_file($existing) !== $path) update_attached_file($existing, $path);
        hpmp_mlib_prepare_private_thumbnail($id, $asset, $existing);
    }
    update_post_meta($existing,'_hpmp_sha256',$sha);
    update_post_meta($existing,'_hpmp_release_id',(int)$id);
    if (is_array($selected) && $selected) {
        update_post_meta($existing,'_hpmp_credit',$meta['credit']);
        update_post_meta($existing,'_wp_attachment_image_alt',$meta['alt']);
    }
    return $existing;
}
/** Attachment index and selected-photo metadata mirror the same reviewed package. */
function hpmp_mlib_index($id) {
    if (!hpmp_mlib_valid_release($id)) return [];
    $index = hpmp_asset_index($id);
    $selected=[];
    $p=hpmp_package($id);
    foreach ((array)($p['selected_assets']??[]) as $item) {
        if (is_array($item) && isset($item['sha256'])) $selected[$item['sha256']]=$item;
    }
    $map=[];
    foreach ($index as $sha=>$asset) {
        $attachment=hpmp_mlib_ensure($id,$asset,$selected[$sha]??null);
        if (!$attachment) return []; // Fail closed; do not report a partial sync.
        $map[$sha]=$attachment;
    }
    return $map;
}
function hpmp_mlib_invalidate_page_cache($id) {
    clean_post_cache($id);
    // LiteSpeed removes both article and featured-thumbnail HTML on editor changes.
    if (has_action('litespeed_purge_post')) do_action('litespeed_purge_post', $id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public purge hook
    if (has_action('litespeed_purge_url')) {
        do_action('litespeed_purge_url', home_url('/my-newsroom/article/'.(int)$id.'/')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public purge hook
        do_action('litespeed_purge_url', home_url('/review/'.(int)$id.'/')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public purge hook
    }
}
function hpmp_mlib_set_featured($id, $sha, $map=[]) {
    if (!$sha) {
        if (get_post_thumbnail_id($id)) {
            $GLOBALS['hpmp_mlib_internal_thumbnail'] = true;
            try {delete_post_thumbnail($id);} finally {$GLOBALS['hpmp_mlib_internal_thumbnail']=false;}
        }
        hpmp_mlib_invalidate_page_cache($id);
        return true;
    }
    if (!$map) $map=hpmp_mlib_index($id);
    $attachment=(int)($map[$sha]??0);
    if (!$attachment || !hash_equals($sha,hpmp_mlib_sha_for_attachment($id,$attachment))) return false;
    if ((int)get_post_thumbnail_id($id)!==$attachment) {
        $GLOBALS['hpmp_mlib_internal_thumbnail']=true;
        try {$ok=set_post_thumbnail($id,$attachment);} finally {$GLOBALS['hpmp_mlib_internal_thumbnail']=false;}
        if (!$ok && (int)get_post_thumbnail_id($id)!==$attachment) return false;
    }
    hpmp_mlib_invalidate_page_cache($id);
    return true;
}
/** Called after the normal Media Package save, not a new save/approval workflow. */
function hpmp_mlib_after_media_save($id) {
    if (!hpmp_mlib_valid_release($id)) return false;
    $assets=hpmp_assets($id);
    $map=hpmp_mlib_index($id);
    if (count($map)!==count($assets)) return false;
    $primary=(string)(hpmp_package($id)['primary_image_sha256']??'');
    $okay=hpmp_mlib_set_featured($id,$primary,$map);
    if ($okay) {
        // Read back the actual WP featured attachment. Never report success on mere intent.
        if ($primary && (!get_post_thumbnail_id($id) ||
            !hash_equals($primary, hpmp_mlib_sha_for_attachment($id, get_post_thumbnail_id($id))))) {
            update_post_meta($id,'_hpmp_thumbnail_sync_error','Featured image readback did not match the reviewed lead.');
            return false;
        }
        update_post_meta($id,'_hpmp_mlib_synced',1);
        delete_post_meta($id,'_hpmp_thumbnail_sync_error');
    } else update_post_meta($id,'_hpmp_thumbnail_sync_error','Lead image could not be synchronized.');
    return $okay;
}
/** WordPress featured-image changes become exact-version media proposals. */
function hpmp_mlib_featured_changed($meta_id,$post_id,$key,$value=null) {
    if ($key!=='_thumbnail_id' || !empty($GLOBALS['hpmp_mlib_internal_thumbnail'])) return;
    $id=(int)$post_id;
    if (!hpmp_mlib_valid_release($id) || !current_user_can('edit_post',$id) || !hpmp_can_edit($id)) return;
    $package=hpmp_package($id);
    if (!$package) return; // Legacy releases are unaffected until Media Package is enabled.
    $attachment=(int)get_post_thumbnail_id($id);
    $sha=$attachment?hpmp_mlib_sha_for_attachment($id,$attachment):'';
    $assets=hpmp_assets($id);$index=hpmp_asset_index($id);
    if ($attachment && !$sha) {
        update_post_meta($id,'_hpmp_thumbnail_sync_error','The selected featured image is not a usable image for this release.');
        delete_post_meta($id,'_hmpd_client_approval');
        hpmp_mlib_invalidate_page_cache($id);
        return;
    }
    if ($attachment && !isset($index[$sha])) {
        $file=get_attached_file($attachment);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);
        if (!in_array($mime,['image/jpeg','image/png'],true) || filesize($file)>20*1024*1024) {
            update_post_meta($id,'_hpmp_thumbnail_sync_error','Invalid featured image file.');
            delete_post_meta($id,'_hmpd_client_approval');return;
        }
        $dims=@getimagesize($file);
        if (!$dims || (int)$dims[0]*(int)$dims[1]>40000000) return;
        $ext=$mime==='image/jpeg'?'jpg':'png';
        if (!hmpd_private_storage_ready()) {
            update_post_meta($id,'_hpmp_thumbnail_sync_error',hmpd_private_storage_error()->get_error_message());return;
        }
        $store=$sha.'.'.$ext;
        if (!hmpd_private_stored($store) && !hmpd_private_write_bytes($store,hmpd_read_local($file))) return;
        if (!hmpd_private_matches($store,$sha)) return;
        $post=get_post($attachment);
        $assets[]=['filename'=>sanitize_file_name(basename($file)),'storage_file'=>$store,
            'sha256'=>$sha,'mime'=>$mime,'bytes'=>(int)filesize($file),'width'=>(int)$dims[0],'height'=>(int)$dims[1],
            'caption'=>sanitize_text_field((string)($post->post_excerpt??'')),
            'credit'=>sanitize_text_field((string)get_post_meta($attachment,'_hpmp_credit',true))];
        update_post_meta($id,'_hmpd_private_assets',$assets);
        $index[$sha]=end($assets);
    }
    $before=(string)($package['primary_image_sha256']??'');
    if ($sha===$before) {
        // Same bytes are not a new approval version, but the new WP attachment
        // still needs the canonical caption, alt text and cache identity.
        $map=hpmp_mlib_index($id);
        if (count($map)!==count(hpmp_assets($id))) {
            update_post_meta($id,'_hpmp_thumbnail_sync_error','Media Library could not verify every release asset.');return;
        }
        delete_post_meta($id,'_hpmp_thumbnail_sync_error');update_post_meta($id,'_hpmp_mlib_synced',1);
        hpmp_mlib_invalidate_page_cache($id);return;
    }
    $selected=is_array($package['selected_assets']??null)?$package['selected_assets']:[];
    $found=false;
    foreach($selected as &$item) {if(($item['sha256']??'')===$sha){$found=true; $item['role']='hero';}}unset($item);
    if($sha && !$found) {
        $a=$index[$sha];
        $selected[]=['sha256'=>$sha,'caption'=>(string)($a['caption']??''),'credit'=>(string)($a['credit']??''),
            'alt_text'=>(string)get_post_meta($attachment,'_wp_attachment_image_alt',true),
            'usage'=>'','role'=>'hero','rights'=>'pending','order'=>count($selected)];
    }
    $package['selected_assets']=$selected;
    $package['primary_image_sha256']=$sha;
    $snap=hmpd_review_snapshot($id);$snap['assets']=$assets;$snap['media_package']=$package;
    if (!hpmp_integrity($snap) || !hmpd_review_asset_integrity(hmpd_review_snapshot($id))) {
        update_post_meta($id,'_hpmp_thumbnail_sync_error','Featured image does not pass release media integrity.');
        delete_post_meta($id,'_hmpd_client_approval');return;
    }
    // Same canonical invalidation and event family as media-editor changes.
    delete_post_meta($id,'_hmpd_client_approval');
    update_post_meta($id,'_hmpd_press_media_package',$package);
    if ($attachment && !wp_get_post_parent_id($attachment))
        wp_update_post(['ID'=>$attachment,'post_parent'=>$id]);
    $map=hpmp_mlib_index($id);
    if (count($map)!==count(hpmp_assets($id))) {
        update_post_meta($id,'_hpmp_thumbnail_sync_error','WordPress Media Library could not link every release asset.');
        return;
    }
    delete_post_meta($id,'_hpmp_thumbnail_sync_error');
    update_post_meta($id,'_hpmp_mlib_synced',1);
    $version=hpmp_effective_version($id);
    hmpd_review_event($id,['type'=>'media_revision','version_sha256'=>$version,
        'note'=>'WordPress featured image changed; Press Desk lead selection synchronized; requires new client approval.']);
    update_post_meta($id,'_hmpd_review_last_version',$version);
    hpmp_mlib_invalidate_page_cache($id);
}
add_action('added_post_meta','hpmp_mlib_featured_changed',40,4);
add_action('updated_post_meta','hpmp_mlib_featured_changed',40,4);
add_action('deleted_post_meta','hpmp_mlib_featured_changed',40,4);
/** Safety: do not accept an approval with mismatched WordPress and Press Desk lead. */
function hpmp_mlib_approval_guard($check,$post_id,$key,$single) {
    if ($key!=='_hmpd_client_approval' || !hpmp_core_ready((int)$post_id)
        || !empty($GLOBALS['hpmp_internal_approval_read'])) return $check;
    $id=(int)$post_id;$package=hpmp_package($id);
    if (!$package) return $check;
    if (get_post_meta($id,'_hpmp_thumbnail_sync_error',true)) return false;
    // Older accepted releases are not changed by a plugin upgrade alone.
    if (!get_post_meta($id,'_hpmp_mlib_synced',true)) return $check;
    $primary=(string)($package['primary_image_sha256']??'');
    $featured=(int)get_post_thumbnail_id($id);
    if (($primary && !$featured) || (!$primary && $featured)) return false;
    if ($primary && !hash_equals($primary,hpmp_mlib_sha_for_attachment($id,$featured))) return false;
    return $check;
}
add_filter('get_post_metadata','hpmp_mlib_approval_guard',25,4);
/** Existing public WordPress uploads remain public. New private attachments are safe in library. */
function hpmp_mlib_private_url($url,$attachmentId) {
    $private=(bool)get_post_meta($attachmentId,'_hpmp_private_attachment',true);
    $id=(int)get_post_meta($attachmentId,'_hpmp_release_id',true);
    $sha=(string)get_post_meta($attachmentId,'_hpmp_sha256',true);
    if (!$id || !preg_match('/^[a-f0-9]{64}$/D',$sha)) return $url;
    if (!$private) return add_query_arg('hpmpv',substr($sha,0,16),$url);
    if (get_post_status($id)==='publish') {
        foreach((array)get_post_meta($id,'_hmpd_assets',true) as $asset) {
            if(is_array($asset) && ($asset['sha256']??'')===$sha && !empty($asset['url'])) return esc_url_raw($asset['url']);
        }
    }
    return hpmp_preview_url($id,$sha);
}
add_filter('wp_get_attachment_url','hpmp_mlib_private_url',20,2);
/** Do not emit guessed sub-sizes that were deliberately never made public. */
function hpmp_mlib_private_srcset($sources,$sizeArray,$imageSrc,$imageMeta,$attachmentId) {
    if (get_post_meta($attachmentId,'_hpmp_private_attachment',true)) return [];
    $sha=(string)get_post_meta($attachmentId,'_hpmp_sha256',true);
    if (preg_match('/^[a-f0-9]{64}$/D',$sha) && is_array($sources)) {
        foreach($sources as &$src) if(isset($src['url']))$src['url']=add_query_arg('hpmpv',substr($sha,0,16),$src['url']);
        unset($src);
    }
    return $sources;
}
add_filter('wp_calculate_image_srcset','hpmp_mlib_private_srcset',20,5);
/** Prevent Media Library deletion of protected or currently reviewed originals. */
function hpmp_mlib_deletion_protected($attachmentId) {
    $id=(int)get_post_meta($attachmentId,'_hpmp_release_id',true);
    if (!$id) return false;
    // A private attachment's file belongs to the immutable editorial evidence.
    if (get_post_meta($attachmentId,'_hpmp_private_attachment',true)) return true;
    $sha=(string)get_post_meta($attachmentId,'_hpmp_sha256',true);
    if (!$sha) return false;
    foreach ((array)(hpmp_package($id)['selected_assets']??[]) as $item)
        if (is_array($item) && (string)($item['sha256']??'')===$sha) return true;
    return false;
}
function hpmp_mlib_guard_delete($delete, $attachment, $forceDelete) {
    return hpmp_mlib_deletion_protected($attachment->ID) ? false : $delete;
}
add_filter('pre_delete_attachment','hpmp_mlib_guard_delete',10,3);
function hpmp_mlib_guard_trash($trash, $post, $previousStatus) {
    if (($post->post_type??'')!=='attachment') return $trash;
    return hpmp_mlib_deletion_protected($post->ID) ? false : $trash;
}
add_filter('pre_trash_post','hpmp_mlib_guard_trash',10,3);
/** The wp_get_attachment_image_src result is versioned as well as the srcset. */
function hpmp_mlib_version_img_src($image,$attachmentId,$size,$icon) {
    if (!is_array($image)) return $image;
    $sha=(string)get_post_meta($attachmentId,'_hpmp_sha256',true);
    if (!get_post_meta($attachmentId,'_hpmp_private_attachment',true) &&
        preg_match('/^[a-f0-9]{64}$/D',$sha))
        $image[0]=add_query_arg('hpmpv',substr($sha,0,16),$image[0]);
    return $image;
}
add_filter('wp_get_attachment_image_src','hpmp_mlib_version_img_src',20,4);
/** One-time, read-authorized legacy reconciliation on first Media Package edit. */
function hpmp_mlib_reconcile_legacy($id) {
    if (!hpmp_mlib_valid_release($id) || get_post_meta($id,'_hpmp_mlib_synced',true) ||
        !current_user_can('edit_post',$id) || !hpmp_can_edit($id) || !hpmp_package($id)) return;
    $map=hpmp_mlib_index($id);
    if (count($map)!==count(hpmp_assets($id))) {
        update_post_meta($id,'_hpmp_thumbnail_sync_error','Some release assets could not be linked to the WordPress Media Library.');
        return;
    }
    $current=(int)get_post_thumbnail_id($id);
    $primary=(string)(hpmp_package($id)['primary_image_sha256']??'');
    $currentSha=$current?hpmp_mlib_sha_for_attachment($id,$current):'';
    if ($current && $primary && $currentSha!==$primary) {
        // The user explicitly chose a different image in WordPress. Honor it.
        hpmp_mlib_featured_changed(null,$id,'_thumbnail_id',$current);
        return;
    }
    hpmp_mlib_set_featured($id,$primary,$map);
    update_post_meta($id,'_hpmp_mlib_synced',1);
    delete_post_meta($id,'_hpmp_thumbnail_sync_error');
}
add_action('template_redirect',function(){
    if (hmpd_request_method()!=='GET' || !is_user_logged_in())return;
    $path=hmpd_request_path();
    if(preg_match('~^my-newsroom/media/([1-9][0-9]*)$~D',$path,$m))
        hpmp_mlib_reconcile_legacy((int)$m[1]);
},-150);


/**
 * Native Media Library presentation for PRE-PUBLICATION, ACCESS-CONTROLLED assets.
 * Image attachment posts alone are insufficient: core WP media modals expect
 * real downsized URLs and sizes. We serve a bounded original-derived thumbnail
 * behind the SAME reviewer permission as the existing original image endpoint.
 */
function hpmp_mlib_private_thumb_path($sha) {
    if (!preg_match('/^[a-f0-9]{64}$/D', (string)$sha) || !function_exists('hmpd_review_asset_dir')) return '';
    return hmpd_review_asset_dir().'/thumb-'.(string)$sha.'.jpg';
}
function hpmp_mlib_prepare_private_thumbnail($id, $asset, $attachmentId) {
    if (!is_array($asset) || !in_array((string)($asset['mime']??''), ['image/jpeg','image/png'], true)) return false;
    if (!function_exists('hpmp_asset_healthy') || !hpmp_asset_healthy($asset)) return false;
    $sha=(string)$asset['sha256'];
    $target=hpmp_mlib_private_thumb_path($sha);
    if (!$target) return false;
    $name=basename($target);
    if (!hmpd_private_stored($name)) {
        if (!function_exists('wp_get_image_editor') || !hmpd_private_storage_ready()) return false;
        $source=hmpd_private_temp((string)$asset['storage_file']);
        if ($source==='') return false;
        $editor=wp_get_image_editor($source);
        $result=is_wp_error($editor)?$editor:$editor->resize(640,480,false);
        $tmp=is_wp_error($result)?'':hmpd_private_tempnam('.jpg');
        $ok=false;
        if ($tmp!=='') {
            $editor->set_quality(80);
            $saved=$editor->save($tmp,'image/jpeg');
            $path=is_array($saved)?(string)($saved['path']??$tmp):$tmp;
            $ok=!is_wp_error($saved) && is_file($path) && hmpd_private_write_bytes($name,hmpd_read_local($path));
            hmpd_private_temp_release($path);
            hmpd_private_temp_release($tmp);
        }
        hmpd_private_temp_release($source);
        if (!$ok) return false;
    }
    $dim=@getimagesizefromstring((string)hmpd_private_bytes($name));
    if (!$dim || !($dim[0]??0) || !($dim[1]??0)) return false;
    update_post_meta($attachmentId,'_hpmp_private_thumb', ['width'=>(int)$dim[0], 'height'=>(int)$dim[1]]);
    return true;
}
function hpmp_mlib_private_media($attachmentId) {
    if (!get_post_meta($attachmentId, '_hpmp_private_attachment', true)) return null;
    $id=(int)get_post_meta($attachmentId,'_hpmp_release_id',true);
    $sha=(string)get_post_meta($attachmentId,'_hpmp_sha256',true);
    if (!$id || !preg_match('/^[a-f0-9]{64}$/D',$sha) || !function_exists('hpmp_can_view') || !hpmp_can_view($id)) return null;
    $asset=function_exists('hpmp_asset_index') ? (hpmp_asset_index($id)[$sha]??null) : null;
    if (!$asset || !function_exists('hpmp_asset_healthy') || !hpmp_asset_healthy($asset)) return null;
    return ['release_id'=>$id, 'sha'=>$sha,'asset'=>$asset];
}
function hpmp_mlib_private_downsize($out,$attachmentId,$size) {
    $entry=hpmp_mlib_private_media((int)$attachmentId);
    if (!$entry || !in_array((string)($entry['asset']['mime']??''),['image/jpeg','image/png'],true)) return $out;
    $width=(int)($entry['asset']['width']??0);
    $height=(int)($entry['asset']['height']??0);
    if (!$width || !$height) return $out;
    $url=hpmp_preview_url($entry['release_id'],$entry['sha']);
    if ($size==='full') return [$url,$width,$height,false];
    $path=hpmp_mlib_private_thumb_path($entry['sha']);
    $dims=get_post_meta($attachmentId,'_hpmp_private_thumb',true);
    if (is_file($path) && is_array($dims) && (int)($dims['width']??0)>0 && (int)($dims['height']??0)>0) {
        return [add_query_arg('hpmp_thumb','1',$url),(int)$dims['width'],(int)$dims['height'],true];
    }
    return [$url,$width,$height,false];
}
add_filter('image_downsize','hpmp_mlib_private_downsize',20,3);

/** WordPress's JS Media Library consumes these response sizes and thumbnails. */
function hpmp_mlib_prepare_attachment_js($response,$attachment,$meta) {
    if (!is_array($response) || !is_object($attachment)) return $response;
    $entry=hpmp_mlib_private_media((int)$attachment->ID);
    if (!$entry || !in_array((string)($entry['asset']['mime']??''),['image/jpeg','image/png'],true)) return $response;
    $full=hpmp_mlib_private_downsize(false,$attachment->ID,'full');
    $small=hpmp_mlib_private_downsize(false,$attachment->ID,'thumbnail');
    if (!$full || !$small) return $response;
    $response['url']=$full[0];
    $response['width']=$full[1];
    $response['height']=$full[2];
    $response['sizes']=[
        'thumbnail'=>['url'=>$small[0],'width'=>$small[1],'height'=>$small[2],'orientation'=>$small[1]>=$small[2]?'landscape':'portrait'],
        'medium'=>['url'=>$small[0],'width'=>$small[1],'height'=>$small[2],'orientation'=>$small[1]>=$small[2]?'landscape':'portrait'],
        'full'=>['url'=>$full[0],'width'=>$full[1],'height'=>$full[2],'orientation'=>$full[1]>=$full[2]?'landscape':'portrait']
    ];
    $response['icon']=$small[0];
    return $response;
}
add_filter('wp_prepare_attachment_for_js','hpmp_mlib_prepare_attachment_js',20,3);

/** Authenticated thumb endpoint; delegates all authorization to existing review scope. */
add_action('template_redirect',function(){
    if (sanitize_key(wp_unslash($_GET['hpmp_thumb']??''))!=='1')return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
    if (!in_array(hmpd_request_method(),['GET','HEAD'],true))return;
    $route=hmpd_request_path();
    if (!preg_match('~^my-newsroom/media-preview/([1-9][0-9]*)/([a-f0-9]{64})$~D',$route,$m))return;
    $id=(int)$m[1];$sha=$m[2];
    if (!is_user_logged_in() || !hpmp_can_view($id)) {status_header(403);exit;}
    $item=hpmp_asset_index($id)[$sha]??null;
    if (!$item || !hpmp_asset_healthy($item)) {status_header(404);exit;}
    $thumb=hpmp_mlib_private_thumb_path($sha);
    $plain=$thumb?hmpd_private_bytes(basename($thumb)):null;
    if (!is_string($plain)) {status_header(404);exit;}
    nocache_headers();header('Content-Type: image/jpeg');header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex,nofollow,noarchive');header('Cache-Control: private,no-store,max-age=0');
    header('Content-Disposition: inline; filename="review-thumbnail.jpg"');
    header('Content-Length: '.strlen($plain));
    if (hmpd_request_method()!=='HEAD')echo $plain; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary image body
    exit;
},-24001);

/**
 * On ACTUAL publication, WordPress must receive a normal publicly usable media
 * attachment, not a private file pointer. Core Press Room has already verified
 * and copied approved bytes under wp-content/uploads/pressroom by priority 20.
 * This bridge only changes attachment metadata/featured link, never release copy,
 * review status, approval hashes, publication state or source media.
 */
function hpmp_mlib_publish_sync($id) {
    $id=(int)$id;
    if (!$id || get_post_type($id)!=='hmpd_release' || get_post_status($id)!=='publish')return false;
    $package=hpmp_package($id);
    if (!is_array($package) || !$package || !function_exists('hmpd_review_asset_dir')) return false;
    $selected=[];
    foreach ((array)($package['selected_assets']??[]) as $item) {
        if (is_array($item) && preg_match('/^[a-f0-9]{64}$/D',(string)($item['sha256']??'')))$selected[$item['sha256']]=$item;
    }
    $published=[];
    foreach ((array)get_post_meta($id,'_hmpd_assets',true) as $item) {
        if (is_array($item) && !empty($item['sha256']) && !empty($item['url']))$published[$item['sha256']]=$item;
    }
    $uploads=wp_upload_dir();
    if (empty($uploads['basedir']) || empty($uploads['baseurl']))return false;
    $publicRoot=rtrim($uploads['basedir'],'/').'/pressroom/';
    $map=[];
    $publishable=[];
    foreach (hmpd_publishable_assets($id) as $asset) $publishable[(string)($asset['sha256']??'')]=true;
    // Media the client did not select stays a private, non-public attachment.
    foreach (hpmp_assets($id) as $asset) {
        $sha=is_array($asset)?(string)($asset['sha256']??''):'';
        if ($sha==='' || isset($publishable[$sha])) continue;
        $aid=hpmp_mlib_find($id,$sha);
        if ($aid) {update_post_meta($aid,'_hpmp_private_attachment',1);hmpd_keep_attachment_private($aid);}
    }
    foreach (hmpd_publishable_assets($id) as $asset) {
        $sha=(string)($asset['sha256']??'');
        $stored=(string)($asset['storage_file']??'');
        if (!preg_match('/^[a-f0-9]{64}$/D',$sha) ||
            !preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D',$stored)) return false;
        $publicUrl=$uploads['baseurl'].'/pressroom/'.$stored;
        if (($asset['mime']??'')==='application/pdf') {
            if ((string)get_post_meta($id,'_hmpd_pdf_url',true)!==$publicUrl) return false;
        } elseif (!isset($published[$sha]) || ($published[$sha]['url']??'')!==$publicUrl) return false;
        $path=$publicRoot.$stored;
        if (!is_file($path) || !hash_equals($sha,hpmp_mlib_file_sha($path))) return false;
        $aid=hpmp_mlib_find($id,$sha);
        $selectedMeta=$selected[$sha]??[];
        $attrs=hpmp_mlib_meta($id,$asset,$selectedMeta);
        if (!$aid) {
            $new=wp_insert_attachment(['post_mime_type'=>$asset['mime'],
                'post_title'=>sanitize_file_name(pathinfo($asset['filename']??$stored, PATHINFO_FILENAME)),
                'post_excerpt'=>$attrs['caption'],'post_parent'=>$id,
                'post_status'=>'inherit'], $path,$id,true);
            if (is_wp_error($new) || !$new)return false;
            $aid=(int)$new;
        }
        if (get_attached_file($aid)!==$path)update_attached_file($aid,$path);
        if (get_post_meta($aid,'_hpmp_private_attachment',true))delete_post_meta($aid,'_hpmp_private_attachment');
        if (get_post_field('post_status',$aid)!=='inherit') wp_update_post(['ID'=>$aid,'post_status'=>'inherit']);
        update_post_meta($aid,'_hpmp_sha256',$sha);
        update_post_meta($aid,'_hpmp_release_id',$id);
        update_post_meta($aid,'_hpmp_credit',$attrs['credit']);
        update_post_meta($aid,'_wp_attachment_image_alt',$attrs['alt']);
        $post=get_post($aid);
        if ($post && $post->post_excerpt!==$attrs['caption'])wp_update_post(['ID'=>$aid,'post_excerpt'=>$attrs['caption']]);
        if (!function_exists('wp_generate_attachment_metadata')) require_once ABSPATH.'wp-admin/includes/image.php';
        $md=wp_generate_attachment_metadata($aid,$path);
        if (($asset['mime']??'')==='application/pdf' && (!is_array($md)||!$md)) {
            $md=['file'=>'pressroom/'.$stored]; // PDF cover generation is optional.
        }
        if (!is_array($md) || !$md) return false;
        wp_update_attachment_metadata($aid,$md);
        $map[$sha]=$aid;
    }
    $primary=(string)($package['primary_image_sha256']??'');
    if ($primary) {
        $lead=(int)($map[$primary]??0);
        if (!$lead || !hash_equals($primary,hpmp_mlib_sha_for_attachment($id,$lead)))return false;
        if ((int)get_post_thumbnail_id($id)!==$lead) {
            $GLOBALS['hpmp_mlib_internal_thumbnail']=true;
            try {set_post_thumbnail($id,$lead);}finally {$GLOBALS['hpmp_mlib_internal_thumbnail']=false;}
        }
        if ((int)get_post_thumbnail_id($id)!==$lead)return false;
    }
    delete_post_meta($id,'_hpmp_thumbnail_sync_error');
    update_post_meta($id,'_hpmp_mlib_synced',1);
    hpmp_mlib_invalidate_page_cache($id);
    return true;
}
function hpmp_mlib_on_publish($new,$old,$post) {
    if (($post->post_type??'')!=='hmpd_release' || $new!=='publish' || $old==='publish')return;
    if (get_post_status($post->ID)!=='publish' || !hpmp_package($post->ID))return;
    if (!hpmp_mlib_publish_sync($post->ID))
        update_post_meta($post->ID,'_hpmp_thumbnail_sync_error','Public Media Library synchronization needs operator repair.');
}
add_action('transition_post_status','hpmp_mlib_on_publish',90,3);

/** Explicit, no-reapproval repair for already-published source-image mapping. */
function hpmp_mlib_reconcile_published_action() {
    $id=absint($_POST['release_id']??0);
    if (!$id || get_post_status($id)!=='publish' || !current_user_can(HMPD_CAP_OPERATE) || !current_user_can('edit_post',$id))
        wp_die('Publisher access required.','Media reconciliation',['response'=>403]);
    check_admin_referer('hpmp_reconcile_published_'.$id,'hpmp_reconcile_nonce');
    $ok=hpmp_mlib_publish_sync($id);
    if (!$ok)wp_die('WordPress Media Library reconciliation failed. Existing release and approvals were preserved.','Media reconciliation',['response'=>409]);
    wp_safe_redirect(home_url('/my-newsroom/article/'.$id.'/?media_library_synced=1'));exit;
}
add_action('admin_post_hpmp_reconcile_published','hpmp_mlib_reconcile_published_action');
add_action('wp_footer',function(){
    if (!is_user_logged_in() || !current_user_can(HMPD_CAP_OPERATE))return;
    $route=hmpd_request_path();
    if (!preg_match('~^my-newsroom/article/([1-9][0-9]*)$~D',$route,$m))return;
    $id=(int)$m[1];if (get_post_status($id)!=='publish' || !hpmp_package($id))return;
    echo '<form id="hpmp-library-reconcile" method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="max-width:680px;margin:22px auto;padding:18px;background:#fff;border:1px solid #dce2e6">';
    echo '<input type="hidden" name="action" value="hpmp_reconcile_published"><input type="hidden" name="release_id" value="'.(int)$id.'">';
    wp_nonce_field('hpmp_reconcile_published_'.$id,'hpmp_reconcile_nonce');
    echo '<strong>WordPress Media Library</strong><p>Repair image previews, original-file mapping, captions and the featured photo without changing release approval or publication.</p>';
    echo '<button type="submit" style="padding:10px 18px;border:0;background:#13283d;color:white;font:inherit;cursor:pointer">Synchronize Media Library</button></form>';
},50);
