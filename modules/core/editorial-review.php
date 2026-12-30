<?php
if(!defined('ABSPATH'))exit;
function hmpd_review_purpose($id){return get_post_meta($id,'_hmpd_review_purpose',true)==='pitch_options'?'pitch_options':'release';}
function hmpd_review_operator(){return current_user_can(HMPD_CAP_OPERATE);}
function hmpd_review_client_ids($uid){return array_map('intval',(array)get_user_meta($uid,'_hmpd_review_clients',true));}
function hmpd_review_can_access($id,$uid=0){
 $uid=$uid ?: get_current_user_id();$post=get_post($id);
 if(!$uid || !$post || $post->post_type!=='hmpd_release')return false;
 if(user_can($uid,HMPD_CAP_OPERATE))return true;
 if(!hmpd_user_can_review($uid))return false;
 $terms=wp_get_object_terms($id,'hmpd_client',['fields'=>'ids']);if(is_wp_error($terms)||!$terms)return false;
 return count(array_diff(array_map('intval',$terms),hmpd_review_client_ids($uid)))===0;
}
function hmpd_review_snapshot($id,$data=[]){
 $p=get_post($id);$terms=wp_get_object_terms($id,'hmpd_client',['fields'=>'ids']);$terms=is_wp_error($terms)?[]:array_map('intval',$terms);sort($terms);
 $private=get_post_meta($id,'_hmpd_private_assets',true) ?: [];
 if(isset($data['tax_input']['hmpd_client'])){$terms=array_values(array_unique(array_filter(array_map('intval',(array)$data['tax_input']['hmpd_client']))));sort($terms);}
 return ['editorial_readiness'=>function_exists('hmpd_newsroom_readiness')?hmpd_newsroom_readiness($id):[],'event_date'=>get_post_meta($id,'_hmpd_event_date',true),'purpose'=>hmpd_review_purpose($id),'title'=>isset($data['post_title'])?wp_unslash($data['post_title']):$p->post_title,'content'=>isset($data['post_content'])?wp_unslash($data['post_content']):$p->post_content,'excerpt'=>isset($data['post_excerpt'])?wp_unslash($data['post_excerpt']):$p->post_excerpt,'clients'=>$terms,'release_date'=>get_post_meta($id,'_hmpd_release_date',true),'category'=>get_post_meta($id,'_hmpd_product_category',true),'related_links'=>get_post_meta($id,'_hmpd_resource_links',true) ?: [],'assets'=>$private ?: (get_post_meta($id,'_hmpd_assets',true) ?: []),'pdf'=>$private ? '' : get_post_meta($id,'_hmpd_pdf_url',true)];
}
function hmpd_review_version($snapshot){return hash('sha256',wp_json_encode($snapshot,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));}
function hmpd_review_asset_integrity($snapshot){
 // Malformed attachment metadata must never count as a valid approval.
 if(!is_array($snapshot) || !is_array($snapshot['assets'] ?? null))return false;
 foreach($snapshot['assets'] as $asset){
  if(!is_array($asset))return false;
  if(!isset($asset['storage_file']))continue; // Already-public media metadata.
  if(!is_string($asset['storage_file']) || !preg_match('/^[a-f0-9]{64}\.(?:png|jpg|pdf)$/D',$asset['storage_file']))return false;
  if(!is_string($asset['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$asset['sha256']))return false;
  if(!hmpd_private_matches($asset['storage_file'],$asset['sha256']))return false;
 }
 return true;
}
function hmpd_review_snapshot_complete($snapshot){
 if(!$snapshot['clients'] || !trim($snapshot['title']) || !trim(wp_strip_all_tags($snapshot['content'])) || !trim($snapshot['category']))return false;
 if(($snapshot['purpose'] ?? 'release')==='pitch_options')return true;
 if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$snapshot['release_date'],$m))return false;
 return checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
}
/** Public-facing release properties outside the versioned snapshot that a client approval also binds. */
function hmpd_review_approval_scope($id){
 $thumb=(int)get_post_thumbnail_id($id);$sha=$thumb?(string)get_post_meta($thumb,'_hpmp_sha256',true):'';
 return ['thumbnail'=>$sha!==''?$sha:($thumb?'attachment:'.$thumb:''),'source_url'=>(string)get_post_meta($id,'_hmpd_source_url',true),'original_pdf_url'=>(string)get_post_meta($id,'_hmpd_original_pdf_url',true)];
}
function hmpd_review_approval_valid($id,$snapshot){
 $a=get_post_meta($id,'_hmpd_client_approval',true);
 if((function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id)) || !hmpd_review_snapshot_complete($snapshot) || !is_array($a) || empty($a['reviewer_id']) || !isset($a['version_sha256']) || !hash_equals((string)$a['version_sha256'],hmpd_review_version($snapshot)) || !hmpd_review_asset_integrity($snapshot))return false;
 if(isset($a['scope']) && $a['scope']!==hmpd_review_approval_scope($id))return false;
 if(hmpd_is_genuine_client_reviewer((int)$a['reviewer_id'],(int)$id))return true;
 // Recorded pre-1.0.1 publication of this exact version: stays public until re-approved or contained.
 return get_post_status($id)==='publish' && hmpd_legacy_publication((int)$id)!==null;
}
function hmpd_review_asset_dir(){return hmpd_private_dir();}
/** One private-asset store for the desk upload form and the GPT attach_media tool. */
function hmpd_review_store_private_asset($id,$path,$filename,$caption,$credit,$uploaded){
 if(!is_file($path) || filesize($path)>20*1024*1024 || !$caption || !$credit)return new WP_Error('hm_asset_invalid','Private upload requires a valid file under 20 MB, an accurate caption, and a credit/use instruction.');
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);$ext=['image/png'=>'png','image/jpeg'=>'jpg','application/pdf'=>'pdf'][$mime] ?? null;if(!$ext)return new WP_Error('hm_asset_type','Only PNG, JPEG and PDF files are allowed.');
 $assets=get_post_meta($id,'_hmpd_private_assets',true);
 if($assets===false || $assets==='' || $assets===[])$assets=[];
 if(!is_array($assets))return new WP_Error('hm_asset_metadata','Private attachment metadata requires repair before another upload.');
 if(!hmpd_private_storage_ready())return hmpd_private_storage_error();
 $sha=hash_file('sha256',$path);$name=$sha.'.'.$ext;
 if(!hmpd_private_stored($name) && !($uploaded?hmpd_private_store_upload($path,$name):hmpd_private_write_bytes($name,hmpd_read_local($path))))return new WP_Error('hm_asset_store','Private file could not be stored.');
 if(!hmpd_private_matches($name,$sha))return new WP_Error('hm_asset_store','Private file failed integrity verification.');
 $plain=hmpd_private_bytes($name);
 $size=$ext==='pdf'?[0,0]:@getimagesizefromstring((string)$plain);
 $asset=['filename'=>sanitize_file_name($filename),'storage_file'=>$name,'sha256'=>$sha,'mime'=>$mime,'bytes'=>is_string($plain)?strlen($plain):0,'width'=>(int)($size[0]??0),'height'=>(int)($size[1]??0),'caption'=>$caption,'credit'=>$credit];
 $assets[]=$asset;update_post_meta($id,'_hmpd_private_assets',$assets);
 return $asset;
}
function hmpd_review_event($id,$event){
 $event['event_id']=wp_generate_uuid4();
 $event['at']=gmdate('c');
 $event['actor_id']=get_current_user_id();
 if(!add_post_meta($id,'_hmpd_review_event',$event,false))throw new RuntimeException('Editorial event could not be saved.');
 return $event;
}
function hmpd_review_action_result($id,$type){
 // Respond directly: following a redirect into another plugin's view previously
 // turned a successfully recorded comment into a misleading HTTP 500.
 nocache_headers();
 status_header(200);
 header('Content-Type: text/html; charset=UTF-8');
 header('X-Robots-Tag: noindex, nofollow, noarchive');
 header('Cache-Control: private, no-store, max-age=0');
 $message=$type==='feedback'?'Your feedback was recorded.':($type==='planning'?'The planning version was accepted.':'The approved version was recorded.');
 $url=home_url('/my-newsroom/article/'.(int)$id.'/');
 echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Review recorded · '.esc_html(hmpd_brand()).'</title></head>';
 echo '<body style="margin:0;background:#f4f6f9;color:#17243a;font:16px/1.6 system-ui,sans-serif"><main style="max-width:560px;margin:10vh auto;padding:28px;background:#fff;border-radius:12px">';
 echo '<p style="font-weight:700">'.esc_html(hmpd_brand()).' · Private Press Desk</p><h1 style="font-size:26px">'.esc_html($message).'</h1><p>Your review has been saved against the current version.</p>';
 echo '<p><a href="'.esc_url($url).'">Return to the private article →</a></p></main></body></html>';
 exit;
}

add_filter('wp_revisions_to_keep',function($n,$p){return $p->post_type==='hmpd_release'?max(50,$n):$n;},10,2);
add_filter('wp_insert_post_data',function($data,$arr){
 if(($data['post_type'] ?? '')!=='hmpd_release')return $data;
 $id=(int)($arr['ID'] ?? 0);$old=$id?get_post($id):null;
 if($old && get_post_meta($id,'_hmpd_archival_immutable',true)){
  foreach(['post_title','post_content','post_excerpt','post_name','post_date','post_date_gmt'] as $field)$data[$field]=wp_slash($old->$field);
  $data['post_status']=$old->post_status;return $data;
 }
 if(!in_array($data['post_status'],['publish','future'],true))return $data;
 if($id && hmpd_review_purpose($id)==='pitch_options'){$data['post_status']='pending';return $data;}
 // Metabox fields are only saved with a valid metabox nonce (save_post_hmpd_release), so only then can they change the release.
 $metabox_nonce=$id && isset($_POST['hm_private_assets_nonce']) ? sanitize_text_field(wp_unslash($_POST['hm_private_assets_nonce'])) : '';
 $metabox=$id && hmpd_review_operator() && $metabox_nonce !== '' && (wp_verify_nonce($metabox_nonce,'hmpd_private_assets') || wp_verify_nonce($metabox_nonce,'hm_private_assets'));
 $changed_meta=false;
 if($metabox){
  $changed_meta=!empty($_FILES['hm_private_asset']['name']) || !empty($_POST['hm_remove_assets']);
  foreach(['release_date'=>'_hmpd_release_date','category'=>'_hmpd_product_category','related_links'=>'_hmpd_resource_links'] as $input=>$meta){
   if(!isset($_POST['hm_'.$input]))continue;
   $submitted=map_deep(wp_unslash($_POST['hm_'.$input]),'sanitize_text_field');
   $changed_meta=$changed_meta || $submitted!==get_post_meta($id,$meta,true);
  }
 }
 $candidate=$data;if(isset($arr['tax_input']))$candidate['tax_input']=$arr['tax_input'];
 if(!$id || $changed_meta || !hmpd_review_approval_valid($id,hmpd_review_snapshot($id,$candidate)))$data['post_status']='pending';
 return $data;
},30,2);
add_action('add_meta_boxes_hmpd_release',function(){
 add_meta_box('hm-client-review','Private client review',function($p){
  $url=home_url('/review/'.$p->ID.'/');$a=get_post_meta($p->ID,'_hmpd_client_approval',true);$valid=hmpd_review_approval_valid($p->ID,hmpd_review_snapshot($p->ID));
  echo '<p><a href="'.esc_url($url).'" target="_blank" rel="noopener">Open restricted review page ↗</a></p><p>This link requires a signed-in, authorized client reviewer. It is not a public preview link.</p>';
  if(get_post_meta($p->ID,'_hmpd_archival_immutable',true)){echo '<p><strong>Published archive: source copy is immutable.</strong> Prepare the next announcement as a new Draft.</p>';return;}
  if(hmpd_review_purpose($p->ID)==='pitch_options'){echo '<p><strong>Planning review only.</strong> Client approval accepts pitch direction; publication and distribution export are disabled. No publication date is set.</p>'; }
  echo '<p><strong>'.($valid?'Client-approved version locked':'Client approval required').'</strong></p><p>Save a Draft, assign its client under Clients, then save Pending Review. The assigned client reviewer records feedback and explicitly approves the exact version. Any change invalidates the accepted version. '.(hmpd_review_purpose($p->ID)==='pitch_options'?'This item remains private after planning acceptance.':'A desk operator then uses the Editorial approval checkbox and Publish.').'</p>';
  if($valid && hmpd_review_purpose($p->ID)==='release')echo '<p>Approved '.esc_html($a['approved_at']).' · version '.esc_html(substr($a['version_sha256'],0,16)).'</p><p><a href="'.esc_url(home_url('/review/'.$p->ID.'/?export=accepted')).'">Download accepted HTML for distribution</a></p>';
  wp_nonce_field('hmpd_private_assets','hm_private_assets_nonce');
  echo '<p><label>Release date <input type="date" name="hm_release_date" value="'.esc_attr(get_post_meta($p->ID,'_hmpd_release_date',true)).'"></label></p><p><label>Product category <input type="text" name="hm_category" value="'.esc_attr(get_post_meta($p->ID,'_hmpd_product_category',true)).'"></label></p><p><label>Private image or PDF<br><input type="file" name="hm_private_asset" accept="image/png,image/jpeg,application/pdf"></label></p><p><label>Asset caption <input type="text" name="hm_asset_caption"></label></p><p><label>Credit / use instruction <input type="text" name="hm_asset_credit"></label></p><p>Upload unpublished files here, outside the public media library. Private files require the same reviewer authorization. Accepted files become public only when the approved release is published.</p>';
  $private_assets = get_post_meta($p->ID, '_hmpd_private_assets', true);
  if (is_array($private_assets)) {
   foreach ($private_assets as $asset) {
    if (!is_array($asset) ||
        !is_string($asset['sha256'] ?? null) ||
        !is_string($asset['filename'] ?? null) ||
        $asset['filename']==='')continue;
    echo '<p><label><input type="checkbox" name="hm_remove_assets[]" value="'.
     esc_attr($asset['sha256']).'"> Remove from proposed version: '.
     esc_html($asset['filename']).'</label></p>';
   }
  }
 },'hmpd_release','normal','high');
});
add_action('save_post_hmpd_release',function($id,$post){
 if(wp_is_post_revision($id)||wp_is_post_autosave($id)||!hmpd_review_operator()||get_post_meta($id,'_hmpd_archival_immutable',true))return;
 $save_nonce=isset($_POST['hm_private_assets_nonce']) ? sanitize_text_field(wp_unslash($_POST['hm_private_assets_nonce'])) : '';
 if($save_nonce==='' || (!wp_verify_nonce($save_nonce,'hmpd_private_assets') && !wp_verify_nonce($save_nonce,'hm_private_assets')))return;
 if(in_array($post->post_status,['publish','future'],true))return; // metadata cannot change after the publication gate.
 $prior=get_post_meta($id,'_hmpd_review_last_version',true);
 if(!empty($_POST['hm_remove_assets'])){
  $remove=array_map('sanitize_text_field',(array)wp_unslash($_POST['hm_remove_assets']));
  $existing=get_post_meta($id,'_hmpd_private_assets',true);
  if(!is_array($existing))wp_die('Private attachment metadata requires repair before editing.');
  $assets=array_values(array_filter($existing,function($a)use($remove){
   return !is_array($a) || !is_string($a['sha256'] ?? null) || !in_array($a['sha256'],$remove,true);
  }));
  update_post_meta($id,'_hmpd_private_assets',$assets);
 }
 $release_date=isset($_POST['hm_release_date'])?sanitize_text_field(wp_unslash($_POST['hm_release_date'])):'';
 if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$release_date))update_post_meta($id,'_hmpd_release_date',$release_date);
 if(isset($_POST['hm_category']))update_post_meta($id,'_hmpd_product_category',sanitize_text_field(wp_unslash($_POST['hm_category'])));
 if(!empty($_FILES['hm_private_asset']['name'])){
  $f=$_FILES['hm_private_asset']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by upload error, size, finfo type and SHA-256 below
  $caption=sanitize_text_field(wp_unslash($_POST['hm_asset_caption'] ?? ''));$credit=sanitize_text_field(wp_unslash($_POST['hm_asset_credit'] ?? ''));
  if($f['error']!==UPLOAD_ERR_OK)wp_die('Private upload requires a valid file under 20 MB, an accurate caption, and a credit/use instruction.');
  $stored=hmpd_review_store_private_asset($id,$f['tmp_name'],(string)$f['name'],$caption,$credit,true);
  if(is_wp_error($stored))wp_die(esc_html($stored->get_error_message()));
 }
 $snapshot=hmpd_review_snapshot($id);$version=hmpd_review_version($snapshot);
 if($prior!==$version){hmpd_review_event($id,['type'=>'revision','version_sha256'=>$version,'snapshot'=>$snapshot]);update_post_meta($id,'_hmpd_review_last_version',$version);}
},20,2);
add_action('transition_post_status',function($new,$old,$post){
 if($new!=='publish'||$old==='publish'||$post->post_type!=='hmpd_release'||get_post_meta($post->ID,'_hmpd_archival_immutable',true))return;
 if(hmpd_review_purpose($post->ID)==='pitch_options'){wp_update_post(['ID'=>$post->ID,'post_status'=>'pending']);return;}
 if(get_post_status($post->ID)!=='publish' || !hmpd_review_approval_valid($post->ID,hmpd_review_snapshot($post->ID)))return;
 $private=get_post_meta($post->ID,'_hmpd_private_assets',true);
 if($private===''||$private===false)$private=[]; // No private attachments; not malformed.
 if(!is_array($private)){wp_update_post(['ID'=>$post->ID,'post_status'=>'pending']);wp_die('Private attachment metadata is invalid; publication stopped.');}
 $hasPrivate=(bool)$private;
 // Only the client's selected media becomes public; excluded files never leave private storage.
 $private=hmpd_publishable_assets((int)$post->ID);
 $uploads=wp_upload_dir();$dir=$uploads['basedir'].'/pressroom';
 foreach($private as $asset){
  if(!is_array($asset) || !is_string($asset['storage_file'] ?? null) ||
     !preg_match('/^[a-f0-9]{64}\.(?:png|jpg|pdf)$/D',$asset['storage_file']) ||
     !is_string($asset['sha256'] ?? null) || !is_string($asset['mime'] ?? null) ||
     !is_string($asset['filename'] ?? null) ||
     !hmpd_private_matches($asset['storage_file'],$asset['sha256'])){
   wp_update_post(['ID'=>$post->ID,'post_status'=>'pending']);
   wp_die('Accepted asset integrity failed; release remains Pending Review.');
  }
 }
 if(!wp_mkdir_p($dir)){wp_update_post(['ID'=>$post->ID,'post_status'=>'pending']);wp_die('Accepted media publication failed; release remains Pending Review.');}
 $created=[];$assets=[];$pdf='';
 foreach($private as $asset){
  $target=$dir.'/'.$asset['storage_file'];
  $existed=file_exists($target);
  if(($existed && hash_file('sha256',$target)!==$asset['sha256']) || (!$existed && !hmpd_private_export($asset['storage_file'],$target)) || !is_file($target) || hash_file('sha256',$target)!==$asset['sha256']){
   foreach($created as $fresh) if(is_file($fresh)) wp_delete_file($fresh);
   wp_update_post(['ID'=>$post->ID,'post_status'=>'pending']);
   wp_die('Accepted media publication failed; release remains Pending Review.');
  }
  if(!$existed)$created[]=$target;
  hmpd_chmod($target,0644);
  $asset['url']=$uploads['baseurl'].'/pressroom/'.$asset['storage_file'];$asset['file']=$asset['filename'];unset($asset['storage_file']);
  if($asset['mime']==='application/pdf')$pdf=$asset['url'];else $assets[]=$asset;
 }
 if($hasPrivate){
  if($assets)update_post_meta($post->ID,'_hmpd_assets',$assets);else delete_post_meta($post->ID,'_hmpd_assets');
  if($pdf!=='')update_post_meta($post->ID,'_hmpd_pdf_url',$pdf);else delete_post_meta($post->ID,'_hmpd_pdf_url');
 }
 hmpd_review_event($post->ID,['type'=>'publication','version_sha256'=>hmpd_review_version(hmpd_review_snapshot($post->ID))]);
},20,3);
add_filter('show_admin_bar',function($show){return hmpd_user_can_review(get_current_user_id())&&!hmpd_review_operator()?false:$show;});
add_filter('login_redirect',function($url,$requested,$user){return $user instanceof WP_User && hmpd_user_can_review($user)&&!user_can($user,HMPD_CAP_OPERATE) ? home_url('/review/') : $url;},10,3);
add_action('admin_init',function(){if(hmpd_user_can_review(get_current_user_id())&&!hmpd_review_operator()&&!wp_doing_ajax()&&($GLOBALS['pagenow'] ?? '')!=='profile.php'){wp_safe_redirect(home_url('/review/'));exit;}});
add_action('template_redirect',function(){
 if(!hmpd_enabled())return;
 $path=trim(wp_parse_url(hmpd_request_uri(),PHP_URL_PATH) ?: '','/');
 $method=hmpd_request_method();
 $legacy=preg_match('#^review(?:/(\d+))?$#',$path,$match);
 $private_asset=preg_match('#^review-asset/(\d+)/([a-f0-9]{64}\.(?:png|jpg|pdf))$#',$path,$assetmatch);
 // The branded companion submits its forms to this URL, while the older
 // Press Center submits to /review/{id}/. Process both using ONE canonical gate.
 $branded_post=$method==='POST' && preg_match('#^my-newsroom/article/(\d+)$#',$path,$brandedmatch);
 if(!$legacy && !$private_asset && !$branded_post)return;
 nocache_headers();header('X-Robots-Tag: noindex, nofollow, noarchive');header('Referrer-Policy: same-origin');
 if(!is_user_logged_in()){auth_redirect();exit;}
 $id=(int)($branded_post ? $brandedmatch[1] : ($match[1] ?? $assetmatch[1] ?? 0));
 if($id && !hmpd_review_can_access($id)){status_header(403);wp_die('You are not authorized to review this client material.','Restricted review',['response'=>403]);}
 if($id && !hmpd_review_operator() && function_exists('hmcp_workspace_post_allowed') && !hmcp_workspace_post_allowed($id)){status_header(403);wp_die('Access to this client newsroom is unavailable.','Private review',['response'=>403]);}
 if(!$id && !hmpd_review_operator()&&!hmpd_user_can_review(get_current_user_id()))wp_die('Reviewer access required.','Restricted review',['response'=>403]);
 if(!$id && !hmpd_review_operator() && function_exists('hmcp_workspace_term_ids') && function_exists('hmcp_workspace_account_allowed')){
  $permitted=array_filter(hmcp_workspace_term_ids(),'hmcp_workspace_account_allowed');
  if(!$permitted){status_header(403);wp_die('No active organization workspace assigned.','Private review',['response'=>403]);}
 }
 if(!empty($assetmatch)){
  foreach((array)get_post_meta($id,'_hmpd_private_assets',true) as $asset){
   if(!is_array($asset) || !is_string($asset['storage_file'] ?? null) ||
      $asset['storage_file']!==$assetmatch[2] ||
      !is_string($asset['sha256'] ?? null) || !is_string($asset['mime'] ?? null) ||
      !is_string($asset['filename'] ?? null))continue;
   if(!hmpd_private_matches($asset['storage_file'],$asset['sha256']))
    wp_die('Private file unavailable.','Review asset',['response'=>404]);
   $mime=['image/png','image/jpeg','application/pdf'];
   if(!in_array($asset['mime'],$mime,true))wp_die('Unsupported private asset.','Review asset',['response'=>404]);
   status_header(200);header('Content-Type: '.$asset['mime']);header('Content-Disposition: inline; filename="'.sanitize_file_name($asset['filename']).'"');hmpd_private_send($asset['storage_file']);exit;
  }
  wp_die('Private file unavailable.','Review asset',['response'=>404]);
 }
 if($id && $method==='POST'){
  $review_nonce=isset($_POST['hm_review_nonce']) ? sanitize_text_field(wp_unslash($_POST['hm_review_nonce'])) : '';
  if(!isset($_POST['hm_review_action']) || $review_nonce==='' || (!wp_verify_nonce($review_nonce,'hmpd_client_review_'.$id) && !wp_verify_nonce($review_nonce,'hm_client_review_'.$id)))wp_die('Invalid review request.','Review',['response'=>403]);
  $action=sanitize_key(wp_unslash((string)$_POST['hm_review_action']));
  if(!in_array($action,['feedback','approve'],true))wp_die('Unknown review action.','Review',['response'=>400]);
  if(get_post_type($id)!=='hmpd_release' || !in_array(get_post_status($id),['draft','pending'],true) || get_post_meta($id,'_hmpd_archival_immutable',true))wp_die('This draft is not available for review.','Review',['response'=>409]);
  try {
   $snapshot=hmpd_review_snapshot($id);
   $version=hmpd_review_version($snapshot);
  } catch (Throwable $e) {
   hmpd_log('Review snapshot failed for '.$id.': '.get_class($e).' '.$e->getMessage());
   wp_die('The draft review metadata could not be read. No review was recorded.','Review',['response'=>409]);
  }
  $submitted=sanitize_text_field(wp_unslash((string)($_POST['hm_version'] ?? '')));
  if(!preg_match('/^[a-f0-9]{64}$/D',$submitted)||!hash_equals($version,$submitted))wp_die('The draft changed. Reload and review the current version.','Review',['response'=>409]);
  if($action==='feedback'){
   $feedback=sanitize_textarea_field(wp_unslash((string)($_POST['hm_feedback'] ?? '')));
   $location=sanitize_text_field(wp_unslash((string)($_POST['hm_location'] ?? '')));
   if(!$feedback||!$location)wp_die('Identify the passage or asset and the requested revision.','Review',['response'=>400]);
   // If a redirect previously failed after saving, don't create repeat copies
   // of the same comment when a reviewer retries immediately.
   $duplicate=false;
   foreach(array_slice(array_reverse((array)get_post_meta($id,'_hmpd_review_event',false)),0,20) as $prior){
    if(!is_array($prior)||($prior['type']??'')!=='feedback')continue;
    $when=strtotime((string)($prior['at']??''));
    if(($prior['actor_id']??null)==get_current_user_id() && ($prior['version_sha256']??'')===$version && ($prior['location']??'')===$location && ($prior['feedback']??'')===$feedback && $when!==false && time()-$when<600 && time()-$when>=0){$duplicate=true;break;}
   }
   if(!$duplicate){
    try {hmpd_review_event($id,['type'=>'feedback','version_sha256'=>$version,'location'=>$location,'feedback'=>$feedback]);}
    catch(Throwable $e){hmpd_log('Feedback write failed for '.$id.': '.get_class($e).' '.$e->getMessage());wp_die('Feedback could not be saved. No approval was changed.','Review',['response'=>503]);}
   }
   hmpd_review_action_result($id,'feedback');
  }
  // Client approval is always a separate, explicit, version-specific action.
  if(!hmpd_is_genuine_client_reviewer(get_current_user_id(),$id)||get_post_status($id)!=='pending'||sanitize_key(wp_unslash($_POST['hm_explicit_approval'] ?? ''))!=='1')wp_die('An assigned client reviewer must explicitly approve a Pending Review version.','Review',['response'=>403]);
  if(function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id))wp_die('Source verification remains on hold. Feedback is welcome; acceptance is disabled.','Verification hold',['response'=>409]);
  if(!hmpd_review_snapshot_complete($snapshot) || !hmpd_review_asset_integrity($snapshot))wp_die('Complete the copy, client assignment, release date, category and files before approval.','Review',['response'=>409]);
  $a=['purpose'=>hmpd_review_purpose($id),'reviewer_id'=>get_current_user_id(),'approved_at'=>gmdate('c'),'version_sha256'=>$version,'revision_ids'=>array_map('intval',array_keys(wp_get_post_revisions($id))),'snapshot'=>$snapshot,'scope'=>hmpd_review_approval_scope($id)];
  try {
   update_post_meta($id,'_hmpd_client_approval',$a);
   hmpd_review_event($id,['type'=>hmpd_review_purpose($id)==='pitch_options'?'planning_approval':'approval','version_sha256'=>$version,'evidence'=>$a]);
  } catch(Throwable $e){hmpd_log('Approval write failed for '.$id.': '.get_class($e).' '.$e->getMessage());wp_die('Approval could not be recorded; the release remains private.','Review',['response'=>503]);}
  hmpd_review_action_result($id,hmpd_review_purpose($id)==='pitch_options'?'planning':'approval');
 }
 // Read-only export: no state change, so a nonce is not required. Authorization is the operator capability and a valid client approval of the current version.
 if($id && sanitize_key(wp_unslash($_GET['export'] ?? ''))==='accepted'){ // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- justified read-only export; see comment above
  if(hmpd_review_purpose($id)==='pitch_options')wp_die('Pitch options are planning material. Publication and distribution export are disabled.','Planning only',['response'=>403]);
  if(!hmpd_review_operator()||!hmpd_review_approval_valid($id,hmpd_review_snapshot($id)))wp_die('Accepted-version export is restricted to desk operators after client approval.','Review',['response'=>403]);
  $a=get_post_meta($id,'_hmpd_client_approval',true);header('Content-Type: text/html; charset=UTF-8');header('Content-Disposition: attachment; filename="'.hmpd_export_prefix($id).'accepted-'.$id.'-'.substr($a['version_sha256'],0,12).'.html"');echo '<!doctype html><meta charset="utf-8"><title>'.esc_html($a['snapshot']['title']).'</title><h1>'.esc_html($a['snapshot']['title']).'</h1>'.wp_kses_post($a['snapshot']['content']);exit;
 }
 status_header(200);hmpd_review_render($id);exit;
},-20000);

/**
 * Present the newest copy of accidentally repeated feedback while preserving
 * every original _hm_review_event postmeta entry for the audit trail.
 * Never collapse distinct reviewers, versions, locations or event types.
 */
function hmpd_review_visible_events($events, $show_all = false) {
    $entries = array_reverse((array) $events);
    if ($show_all) return $entries;

    $visible = [];
    $seen = [];

    foreach ($entries as $event) {
        if (!is_array($event)) continue;
        if (($event['type'] ?? '') !== 'feedback') {
            $visible[] = $event;
            continue;
        }

        $feedback = (string) ($event['feedback'] ?? '');
        $normalized = preg_replace('/[^\\p{L}\\p{N}]+/u', '', $feedback);
        if ($normalized === null) $normalized = $feedback;
        $normalized = strtolower($normalized);

        // Distinguish authors, exact article version, and feedback location.
        $group = (int) ($event['actor_id'] ?? 0) . '|' .
            (string) ($event['version_sha256'] ?? '') . '|' .
            strtolower(trim((string) ($event['location'] ?? '')));
        $timestamp = strtotime((string) ($event['at'] ?? '')) ?: 0;
        $duplicate = false;

        foreach ($seen[$group] ?? [] as $previous) {
            $priorText = $previous['text'];
            $priorTime = $previous['time'];
            // Separate intentional follow-up comments on a different day.
            if (!$timestamp || !$priorTime || abs($timestamp - $priorTime) > DAY_IN_SECONDS) continue;
            if ($normalized === $priorText) {
                $duplicate = true;
                break;
            }
            // Catch a one-character typo from retries without hiding new advice.
            if (strlen($normalized) > 200 && abs(strlen($normalized) - strlen($priorText)) <= 2 &&
                levenshtein(substr($normalized, 0, 900), substr($priorText, 0, 900)) <= 2) {
                $duplicate = true;
                break;
            }
        }

        if ($duplicate) continue;
        $seen[$group][] = ['text' => $normalized, 'time' => $timestamp];
        $visible[] = $event;
    }

    return $visible;
}

function hmpd_review_render($id){
 $user=wp_get_current_user();
 echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>Private editorial review · '.esc_html(hmpd_brand()).'</title>';hmpd_print_style('hmpd-pressroom','core/pressroom.css');echo '</head><body class="hm-public"><header class="hm-site-header"><a class="hm-wordmark" href="'.esc_url(home_url('/review/')).'">'.esc_html(hmpd_brand()).' · Private review</a><nav aria-label="Review navigation"><a href="'.esc_url(admin_url('profile.php')).'">Your profile</a><a href="'.esc_url(wp_logout_url(home_url('/'))).'">Sign out</a></nav></header><main class="hm-shell hm-review-shell"><p class="hm-kicker">RESTRICTED CLIENT MATERIALS</p><p>Signed in as '.esc_html($user->display_name).'. Feedback is a revision request; only the explicit approval action accepts a version.</p>';
 if(!$id){
  if(hmpd_review_operator() && function_exists('hm_newsroom_operator_panel'))hm_newsroom_operator_panel();
  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- reviewers see only their assigned client rooms
  echo '<h1>Drafts for review</h1>';$args=['post_type'=>'hmpd_release','post_status'=>['draft','pending','future','publish'],'posts_per_page'=>50];if(!hmpd_review_operator())$args['tax_query']=[['taxonomy'=>'hmpd_client','field'=>'term_id','terms'=>hmpd_review_client_ids(get_current_user_id())]];
  $q=new WP_Query($args);$shown=0;foreach($q->posts as $p)if(hmpd_review_can_access($p->ID) && ($p->post_status!=='publish' || (function_exists('hpmp_pubedit_pending_correction') && hpmp_pubedit_pending_correction($p->ID)))){$shown++;echo '<article class="hm-release-card"><div>'.esc_html($p->post_status).(hmpd_review_purpose($p->ID)==='pitch_options'?' · Planning only':'').'</div><h2><a href="'.esc_url(home_url('/review/'.$p->ID.'/')).'">'.esc_html($p->post_title).'</a></h2></article>';}if(!$shown)echo '<p>No authorized drafts are awaiting review.</p>';
 }else{
  $p=get_post($id);$snap=hmpd_review_snapshot($id);$version=hmpd_review_version($snap);$archive=get_post_meta($id,'_hmpd_archival_immutable',true);$approved=hmpd_review_approval_valid($id,$snap);$planning=$snap['purpose']==='pitch_options';
  if(function_exists('hmpd_newsroom_review_note'))hmpd_newsroom_review_note($id);
  if($planning)echo '<p class="hm-callout"><strong>Planning review only:</strong> this is a pitch-options test, not a press release. Approval accepts planning direction only. Public publication and wire export are disabled.</p>';
  echo '<h1>'.esc_html($p->post_title).'</h1><p>Status: '.esc_html($p->post_status).' · Version '.esc_html(substr($version,0,16)).' · '.($archive?'Verified published archive':($approved?'Approved version locked':'Not client-approved')).'</p><p>Proposed release date: '.esc_html($snap['release_date'] ?: ($planning?'Not set — planning only':'Awaiting '.hmpd_brand())).' · Category: '.esc_html($snap['category'] ?: 'Awaiting '.hmpd_brand()).'</p><article class="hm-release-copy">'.wp_kses_post($p->post_content).'</article><section class="hm-assets"><h2>Review imagery and files</h2><div class="hm-asset-grid">';
  $private=get_post_meta($id,'_hmpd_private_assets',true) ?: [];
  if(is_array($private))foreach($private as $asset){
   if(!is_array($asset) || !is_string($asset['storage_file'] ?? null) ||
      !preg_match('/^[a-f0-9]{64}\.(?:png|jpg|pdf)$/D',$asset['storage_file']))continue;
   $url=home_url('/review-asset/'.$id.'/'.$asset['storage_file']);
   $mime=is_string($asset['mime'] ?? null)?$asset['mime']:'';
   $caption=is_string($asset['caption'] ?? null)?$asset['caption']:'';
   $credit=is_string($asset['credit'] ?? null)?$asset['credit']:'';
   $filename=is_string($asset['filename'] ?? null)?$asset['filename']:'Attachment';
   $publishable=hmpd_is_publishable_sha((int)$id,(string)($asset['sha256']??''));
   echo '<figure>';
   if(strpos($mime,'image/')===0)echo '<img src="'.esc_url($url).'" alt="'.esc_attr($caption).'">';
   echo '<figcaption>'.($publishable?'':'<p><strong>Not selected for publication. This file stays private.</strong></p>').'<p>'.esc_html($caption).'</p><small>'.esc_html($credit).'</small><a href="'.esc_url($url).'">'.esc_html($filename).'</a></figcaption></figure>';
  }
  if(!$private)foreach((array)get_post_meta($id,'_hmpd_assets',true) as $asset){
   if(!is_array($asset) || !is_string($asset['url'] ?? null))continue;
   $caption=is_string($asset['caption'] ?? null)?$asset['caption']:'';
   $credit=is_string($asset['credit'] ?? null)?$asset['credit']:'';
   echo '<figure><img src="'.esc_url($asset['url']).'" alt="'.esc_attr($caption).'"><figcaption>'.esc_html($caption).'<small>'.esc_html($credit).'</small></figcaption></figure>';
  }
  echo '</div></section>';
  if(function_exists('hpmp_pubedit_client_panel'))hpmp_pubedit_client_panel((int)$id);
  if($archive)echo '<p>This is an immutable published archive. Prepare a new draft for the next announcement; it cannot be approved again here.</p>';
  else{
   echo '<section class="hm-review-form"><h2>Specific revision feedback</h2><form method="post">';wp_nonce_field('hmpd_client_review_'.$id,'hm_review_nonce');echo '<input type="hidden" name="hm_version" value="'.esc_attr($version).'"><label>Passage, heading or asset <input required name="hm_location" maxlength="250"></label><label>Requested revision <textarea required name="hm_feedback" rows="5" maxlength="10000"></textarea></label><button class="hm-button" name="hm_review_action" value="feedback">Record feedback</button></form></section>';
   if(hmpd_is_genuine_client_reviewer(get_current_user_id(),(int)$id)&&$p->post_status==='pending'&&(!function_exists('hmpd_newsroom_verification_hold')||!hmpd_newsroom_verification_hold($id))){echo '<section class="hm-review-form"><h2>'.($planning?'Accept this planning version':'Approve this exact version').'</h2><p>'.($planning?'Planning acceptance does not authorize public publication or wire submission.':'Approval includes the displayed copy, files and links.').' Any later change requires a new approval.</p><form method="post">';wp_nonce_field('hmpd_client_review_'.$id,'hm_review_nonce');echo '<input type="hidden" name="hm_version" value="'.esc_attr($version).'"><label><input type="checkbox" required name="hm_explicit_approval" value="1"> '.($planning?'I accept this version for pitch planning only.':'I explicitly approve this version for public publication and wire submission.').'</label><button class="hm-button" name="hm_review_action" value="approve">'.($planning?'Accept planning version':'Approve version').'</button></form></section>';}
  }
  echo '<section class="hm-review-history"><h2>Revision and decision history</h2><p>Native WordPress revisions preserve editorial copy. Approval snapshots preserve the accepted copy and asset hashes.</p>';
  $show_audit = hmpd_review_operator() && (sanitize_key(wp_unslash($_GET['hm_audit'] ?? '')) === 'all'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
  if (hmpd_review_operator()) {
   $audit_url = $show_audit ? home_url('/review/'.$id.'/') : add_query_arg('hm_audit','all',home_url('/review/'.$id.'/'));
   echo '<p style="font-size:12px"><a href="'.esc_url($audit_url).'">'.($show_audit ? 'Show clean review history' : 'View full internal audit history').'</a></p>';
  }
  foreach (hmpd_review_visible_events(get_post_meta($id,'_hmpd_review_event',false), $show_audit) as $event) {if(!is_array($event)||!is_string($event['type'] ?? null)||!is_string($event['version_sha256'] ?? null))continue;$actor=get_userdata((int)($event['actor_id'] ?? 0));echo '<article><p><strong>'.esc_html(ucfirst($event['type'])).'</strong> · '.esc_html($event['at']).' · '.esc_html($actor?$actor->display_name:'Authorized user').' · '.esc_html(substr($event['version_sha256'],0,16)).'</p>';if($event['type']==='feedback')echo '<p><strong>'.esc_html($event['location']).'</strong><br>'.nl2br(esc_html($event['feedback'])).'</p>';echo '</article>';}echo '</section>';
 }echo '</main><footer class="hm-site-footer">Private editorial review · '.esc_html(hmpd_brand()).' · <a href="mailto:'.esc_attr(hmpd_contact_email()).'">'.esc_html(hmpd_contact_email()).'</a></footer></body></html>';
}

// REST taxonomy changes cannot leave a stale approved version public.
add_action('set_object_terms',function($id,$terms,$tt_ids,$taxonomy){
 if($taxonomy!=='hmpd_client' || get_post_type($id)!=='hmpd_release' || get_post_meta($id,'_hmpd_archival_immutable',true))return;
 if(in_array(get_post_status($id),['publish','future'],true) && !hmpd_review_approval_valid($id,hmpd_review_snapshot($id)))wp_update_post(['ID'=>$id,'post_status'=>'pending']);
},20,4);

add_filter('rest_pre_insert_hmpd_release',function($prepared,$request){
 $id=(int)$request->get_param('id');$clients=$request->get_param('hmpd_client');if(!$id || $clients===null)return $prepared;
 $old=wp_get_object_terms($id,'hmpd_client',['fields'=>'ids']);if(is_wp_error($old))return new WP_Error('hm_client_terms','Client assignment unavailable.',['status'=>409]);
 $old=array_map('intval',$old);$next=array_values(array_unique(array_map('intval',(array)$clients)));sort($old);sort($next);
 if($old!==$next && (get_post_meta($id,'_hmpd_archival_immutable',true) || in_array(get_post_status($id),['publish','future'],true) || in_array($request->get_param('status'),['publish','future'],true)))return new WP_Error('hm_client_review_required','Client reassignment must remain unpublished and receive a new client approval. Published archives retain their original client.',['status'=>409]);
 return $prepared;
},10,2);

/** Accepted exports keep the issuing client's slug as their file prefix. */
function hmpd_export_prefix($id){
 $terms=wp_get_post_terms((int)$id,'hmpd_client',['fields'=>'slugs']);
 return !is_wp_error($terms)&&count($terms)===1 ? sanitize_file_name($terms[0]).'-' : '';
}
