<?php
/** holPress 0.2.2: only authenticated draft-preview routing and read-only status UI.
 * Publishes only after explicit desk sign-off through the existing native WP
 * editorial gate. Public published permalinks and client approvals are preserved.
 */
if (!defined('ABSPATH')) exit;

function hpmp_workflow_review_url($post_id) {
    return home_url('/my-newsroom/article/'.(int)$post_id.'/');
}
function hpmp_workflow_unpublished($post) {
    return $post instanceof WP_Post && $post->post_type==='hmpd_release'
        && in_array($post->post_status,['draft','pending','future'],true)
        && !get_post_meta($post->ID,'_hmpd_archival_immutable',true);
}
function hpmp_workflow_can_review($post_id) {
    return is_user_logged_in() && function_exists('hmcp_workspace_post_allowed')
        && hmcp_workspace_post_allowed((int)$post_id);
}
// WordPress preview button and list-table View action for an unpublished release.
add_filter('preview_post_link',static function($link,$post){
    if(hpmp_workflow_unpublished($post) && hpmp_workflow_can_review($post->ID))
        return hpmp_workflow_review_url($post->ID);
    return $link;
},30,2);
add_filter('post_row_actions',static function($actions,$post){
    if(!hpmp_workflow_unpublished($post) || !hpmp_workflow_can_review($post->ID))return $actions;
    $url=esc_url(hpmp_workflow_review_url($post->ID));
    $actions['view']='<a href="'.$url.'" aria-label="Review full release and media">View full review</a>';
    if(isset($actions['preview'])) $actions['preview']='<a href="'.$url.'">Preview full review</a>';
    return $actions;
},30,2);
// The Classic Editor's View Post button uses get_permalink(), not always preview_post_link.
// Keep the change admin-only; NEVER rewrite a public permalink or a published post.
add_filter('post_type_link',static function($url,$post,$leavename=false,$sample=false){
    if(is_admin() && !$sample && !$leavename && hpmp_workflow_unpublished($post)
        && hpmp_workflow_can_review($post->ID)) return hpmp_workflow_review_url($post->ID);
    return $url;
},30,4);
// WordPress admin toolbar also has a View Post node. It must lead to the same review.
add_action('admin_bar_menu',static function($bar){
    if(!is_admin() || !function_exists('get_current_screen'))return;
    $screen=get_current_screen();
    if(!$screen || $screen->base!=='post' || $screen->post_type!=='hmpd_release')return;
    $id=absint($_GET['post']??0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
    $post=$id?get_post($id):null;
    if(!hpmp_workflow_unpublished($post) || !hpmp_workflow_can_review($id))return;
    if($bar->get_node('view'))$bar->add_node(['id'=>'view','title'=>'View full review','href'=>hpmp_workflow_review_url($id)]);
},90);
// Canonical draft View Post URLs may be path-based or ?post_type=hmpd_release&p=ID.
// Redirect only signed-in authorized reviewers; unapproved/public visitors get no bypass.
add_action('template_redirect',static function(){
    if(!in_array(hmpd_request_method(),['GET','HEAD'],true) || !is_user_logged_in())return;
    $path=hmpd_request_path();
    if(preg_match('~^(?:my-newsroom|review)(?:/|$)~',$path))return;
    $id=absint($_GET['p']??$_GET['preview_id']??0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirects an authorized reviewer to the review page; no data changes
    $post=$id?get_post($id):null;
    if(!$post && preg_match('~^press-releases/([a-z0-9-]+)/?$~',$path,$m))
        $post=get_page_by_path($m[1],OBJECT,'hmpd_release');
    if(!hpmp_workflow_unpublished($post) || !hpmp_workflow_can_review($post->ID))return;
    nocache_headers();
    wp_safe_redirect(hpmp_workflow_review_url($post->ID),302);
    exit;
},-25000);

/** The desk owner (hmpd_owner, granted per user) has authority across desks. Do not grant it
 * to every administrator or to clients. Every approval remains an explicit, audited action
 * on the SAME canonical ledger. */
function hpmp_workflow_is_superowner($user_id=0) {
    return hmpd_is_owner((int)$user_id);
}
/** Owner approval on a client's behalf was removed in 1.0.1. Stale forms receive an explicit refusal. */
function hpmp_workflow_superowner_approve(){
    wp_die('Client approval must be given by the assigned client reviewer. Desk owners cannot approve on a client\'s behalf.','Release approval',['response'=>403]);
}
add_action('admin_post_hpmp_superowner_approve','hpmp_workflow_superowner_approve');

/** One existing approval across article and media. Wire suitability is independent. */
function hpmp_workflow_actor($id) {
    $user=wp_get_current_user();
    $publisher=current_user_can(HMPD_CAP_OPERATE);
    $superowner=hpmp_workflow_is_superowner();
    $reviewer=hpmp_workflow_can_review($id) && hmpd_is_genuine_client_reviewer(get_current_user_id(),(int)$id);
    return ['publisher'=>$publisher,'superowner'=>$superowner,'reviewer'=>$reviewer,
       'name'=>$user instanceof WP_User ? (string)$user->display_name : ''];
}
/** The publisher may finalize only the exact approved, still-pending version.
 * This is the same approval and asset-integrity contract used by the existing
 * Press Room. No second approval ledger, and no automatic publication. */
function hpmp_workflow_publisher_ready($id) {
    $id=(int)$id;
    if (!$id || !hpmp_core_ready($id) || get_post_type($id)!=='hmpd_release'
        || get_post_status($id)!=='pending'
        || get_post_meta($id,'_hmpd_archival_immutable',true)
        || !hpmp_workflow_can_review($id)
        || !current_user_can('publish_posts') || !current_user_can(HMPD_CAP_OPERATE)) return false;
    if (function_exists('hmpd_review_purpose') && hmpd_review_purpose($id)!=='release') return false;
    if (function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id)) return false;
    if (function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($id)) return false;
    $core=hmpd_review_snapshot($id); $media=hpmp_snapshot($id);
    if (!hmpd_review_snapshot_complete($core) || !hmpd_review_asset_integrity($core)
        || !hpmp_integrity($media) || !hmpd_review_approval_valid($id,$core)) return false;
    $package=hpmp_package($id);
    foreach((array)($package['selected_assets']??[]) as $asset)
        if(!is_array($asset) || ($asset['rights']??'pending')!=='confirmed')return false;
    foreach((array)($package['videos']??[]) as $video)
        if(!is_array($video) || ($video['rights']??'pending')!=='confirmed')return false;
    // If a provider-specific export is blocked, this does not grant wire send.
    return true;
}

/** Publish from the private Press Desk without exposing wp-admin to reviewers.
 * The existing native WordPress checkbox remains effective in the server-side
 * request through its same nonce and save_post hooks. */
function hpmp_workflow_publish_release() {
    $id=absint($_POST['release_id']??0);
    if (!$id || !is_user_logged_in() || !hpmp_workflow_can_review($id)
        || !current_user_can(HMPD_CAP_OPERATE) || !current_user_can('publish_posts'))
        wp_die('Only an authorized Press Desk publisher may publish this release.','Publication',['response'=>403]);
    check_admin_referer('hpmp_publish_release_'.$id,'hpmp_publish_nonce');
    if (sanitize_key(wp_unslash($_POST['publisher_confirm']??''))!=='1')
        wp_die('You must explicitly confirm final publication.','Publication',['response'=>400]);
    $result=hpmp_workflow_publish_core($id,
        (string)sanitize_text_field(wp_unslash($_POST['expected_version']??'')),
        (string)sanitize_text_field(wp_unslash($_POST['expected_media_version']??'')));
    if (is_wp_error($result))
        wp_die(esc_html($result->get_error_message()),esc_html((string)($result->get_error_data()['title']??'Publication')),['response'=>(int)($result->get_error_data()['status']??409)]);
    if ($result['status']==='published' && !$result['native_editorial_receipt_verified']) {
        // Do not claim an unverified native sign-off or ask for approval again.
        wp_safe_redirect(home_url('/my-newsroom/article/'.$id.'/?publication_audit=1#hpmp-release-workflow'));
        exit;
    }
    // Successful publication must lead to the published release, never into a
    // new review round. Its public permalink is still owned by Press Room.
    nocache_headers();
    wp_safe_redirect(get_permalink($id)); exit;
}

/** The one publication path for the desk form and the GPT tool. The caller has already
 * authenticated the publisher and obtained explicit confirmation of this exact version. */
function hpmp_workflow_publish_core($id,$expected,$expectedMedia) {
    $id=(int)$id;
    if (get_post_status($id)==='publish') {
        // Idempotent repeated submit. Do not create another approval or send.
        return ['status'=>'already_published','permalink'=>get_permalink($id)];
    }
    if (!hpmp_workflow_publisher_ready($id))
        return new WP_Error('hpmp_not_ready','The approved release is not ready for final publication. Return to its Press Desk checklist.',['status'=>409,'title'=>'Publication']);
    $core=hmpd_review_snapshot($id);
    $version=hmpd_review_version($core);
    if(!preg_match('/^[a-f0-9]{64}$/D',(string)$expected) || !hash_equals($version,(string)$expected)
       || !hash_equals(hpmp_effective_version($id),(string)$expectedMedia))
        return new WP_Error('hpmp_version_conflict','Release or media changed after the sign-off screen loaded. Refresh and review the current version.',['status'=>409,'title'=>'Version conflict']);
    hmpd_editorial_signoff($id,true);
    try {
        $result=wp_update_post(['ID'=>$id,'post_status'=>'publish'],true);
    } finally {
        hmpd_editorial_signoff($id,false);
    }
    if (is_wp_error($result) || (int)$result!==$id || get_post_status($id)!=='publish')
        return new WP_Error('hpmp_not_published','Publication did not complete. Your saved approval is not automatically discarded. Check the Press Desk readiness details.',['status'=>409,'title'=>'Publication not completed']);
    // Confirm the existing native editorial sign-off was actually recorded.
    $approval=get_post_meta($id,'_hmpd_editorial_approval',true);
    $post=get_post($id);
    $editorialVerified=is_array($approval) && $post instanceof WP_Post
        && !empty($approval['user_id']) && user_can((int)$approval['user_id'],'publish_posts')
        && isset($approval['content_sha256'])
        && hash_equals((string)$approval['content_sha256'],hash('sha256',(string)$post->post_content));
    hmpd_review_event($id,[
        'type'=>'publisher_signoff','version_sha256'=>$version,
        'media_version_sha256'=>(string)$expectedMedia,
        'publisher_id'=>get_current_user_id(),
        'status'=>'published',
        'native_editorial_receipt_verified'=>$editorialVerified,
        'note'=>'Explicit Press Desk final sign-off through existing WordPress publication checks; no wire send.'
    ]);
    return ['status'=>'published','permalink'=>get_permalink($id),'native_editorial_receipt_verified'=>$editorialVerified,'version_sha256'=>$version];
}
add_action('admin_post_hpmp_publish_release','hpmp_workflow_publish_release');

/** The legacy core requires a classification field, but never exposed it in the
 * review UI. Display it as 'Release topic' and save to the existing core key. */
function hpmp_workflow_save_release_details() {
    $id=absint($_POST['release_id']??0);
    if(!$id || !hpmp_core_ready($id) || !hpmp_can_edit($id) || get_post_type($id)!=='hmpd_release')
        wp_die('Only an authorized release editor may change release details.','Release details',['response'=>403]);
    check_admin_referer('hpmp_release_details_'.$id,'hpmp_details_nonce');
    $submitted=(string)sanitize_text_field(wp_unslash($_POST['expected_version']??''));
    $submittedMedia=(string)sanitize_text_field(wp_unslash($_POST['expected_media_version']??''));
    if(!preg_match('/^[a-f0-9]{64}$/D',$submitted) ||
       !hash_equals(hmpd_review_version(hmpd_review_snapshot($id)),$submitted) ||
       !hash_equals(hpmp_effective_version($id),$submittedMedia))
        wp_die('The release changed after this form loaded. Reload before saving.','Version conflict',['response'=>409]);
    if(get_post_status($id)==='publish' || get_post_meta($id,'_hmpd_archival_immutable',true))
        wp_die('Published releases cannot be modified here.','Release details',['response'=>409]);
    $topic=sanitize_text_field(wp_unslash((string)($_POST['release_topic']??'')));
    if($topic==='' || strlen($topic)>120)
        wp_die('Enter a release topic of 120 characters or fewer.','Release details',['response'=>400]);
    $prior=(string)get_post_meta($id,'_hmpd_product_category',true);
    if($topic!==$prior) {
        // The category already participates in the canonical exact-version snapshot.
        // Revoke any prior approval; never grandfather its hash into a changed release.
        delete_post_meta($id,'_hmpd_client_approval');
        update_post_meta($id,'_hmpd_product_category',$topic);
        $snap=hmpd_review_snapshot($id);
        $version=hmpd_review_version($snap);
        hmpd_review_event($id,['type'=>'release_details_revision','version_sha256'=>$version,
            'field'=>'_hmpd_product_category','note'=>'Release topic updated; prior approval requires renewal.']);
        update_post_meta($id,'_hmpd_review_last_version',$version);
    }
    nocache_headers();
    wp_safe_redirect(home_url('/my-newsroom/article/'.$id.'/?details_saved=1#hpmp-release-workflow'));
    exit;
}
add_action('admin_post_hpmp_release_details','hpmp_workflow_save_release_details');

function hpmp_workflow_state($id) {
    if(!hpmp_core_ready($id) || get_post_type($id)!=='hmpd_release')return null;
    $actor=hpmp_workflow_actor($id);
    $core=hmpd_review_snapshot($id);
    $media=hpmp_snapshot($id);
    $package=hpmp_package($id);
    $complete=function_exists('hmpd_review_snapshot_complete') && hmpd_review_snapshot_complete($core)
        && hmpd_review_asset_integrity($core) && (!$package || hpmp_integrity($media));
    $reviewUrl=hpmp_workflow_review_url($id);
    $editUrl=home_url('/my-newsroom/edit/'.(int)$id.'/');
    $mediaUrl=home_url('/my-newsroom/media/'.(int)$id.'/');
    $topicMissing=trim((string)($core['category']??''))==='';
    // Every issue has an actual destination, not a link that merely reloads this page.
    $issues=[];
    if(empty($core['clients']))$issues[]=['label'=>'Ask a Press Desk operator to assign this release to a client','url'=>''];
    if(trim((string)($core['title']??''))==='')$issues[]=['label'=>'Add a release headline','url'=>$editUrl];
    if(trim(wp_strip_all_tags((string)($core['content']??'')))==='')$issues[]=['label'=>'Write the release body','url'=>$editUrl];
    if($topicMissing)$issues[]=['label'=>'Set the release topic','url'=>'#hpmp-release-details'];
    if(($core['purpose']??'release')!=='pitch_options') {
        $date=(string)($core['release_date']??'');
        if(!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/',$date,$dm) ||
           !checkdate((int)($dm[2]??0),(int)($dm[3]??0),(int)($dm[1]??0)))
            $issues[]=['label'=>'Ask a Press Desk operator to set a valid release date','url'=>''];
    }
    if(!hmpd_review_asset_integrity($core))$issues[]=['label'=>'Repair missing or altered attached files','url'=>$mediaUrl.'#assets'];
    if($package && !hpmp_integrity($media))$issues[]=['label'=>'Repair invalid media selections','url'=>$mediaUrl.'#assets'];
    // Featured-image parity is enforced by the installed Media Library approval
    // guard; display it here too rather than letting a seemingly ready button fail.
    $leadMismatch=false;
    if($package && function_exists('hpmp_mlib_sha_for_attachment') && function_exists('get_post_thumbnail_id')) {
        $syncError=(string)get_post_meta($id,'_hpmp_thumbnail_sync_error',true);
        $synced=(bool)get_post_meta($id,'_hpmp_mlib_synced',true);
        if($syncError){$leadMismatch=true;}
        elseif($synced) {
            $lead=(string)($package['primary_image_sha256']??'');
            $featured=(int)get_post_thumbnail_id($id);
            $leadMismatch=($lead!=='' && (!$featured || !hash_equals($lead,hpmp_mlib_sha_for_attachment($id,$featured))))
                || ($lead==='' && $featured>0);
        }
    }
    if($leadMismatch){
        $complete=false;
        $issues[]=['label'=>'Match the WordPress featured image to the reviewed lead photo','url'=>$mediaUrl.'#assets'];
    }
    if(!$complete && !$issues)$issues[]=['label'=>'Resolve the outstanding Press Desk readiness check','url'=>''];
    $rights=[];
    $index=hpmp_asset_index($id);
    foreach(($package['selected_assets']??[]) as $item) {
        if(!is_array($item) || ($item['rights']??'')==='confirmed')continue;
        $sha=(string)($item['sha256']??'');
        $rights[]=(string)($index[$sha]['filename']??'Selected photo').' — rights unconfirmed';
    }
    foreach(($package['videos']??[]) as $video) {
        if(!is_array($video) || ($video['rights']??'')==='confirmed')continue;
        $rights[]=(string)($video['title']??'Video').' — rights unconfirmed';
    }
    $sourceHold=function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id);
    $clientApproved=hmpd_review_approval_valid($id,$core);
    $priorApproval=function_exists('hpmp_recovery_retained_approval')
        ? hpmp_recovery_retained_approval($id) : null;
    $priorApprovedAt=is_array($priorApproval) && !empty($priorApproval['reviewer_id'])
        && is_string($priorApproval['version_sha256']??null);
    $priorApprovalMatches=$priorApprovedAt && hash_equals(
        (string)$priorApproval['version_sha256'],hmpd_review_version($core));
    $wire=hpmp_wire_check($media);
    $isPublished=get_post_status($id)==='publish';
    // Publication itself must not be presented as an invitation to approve again.
    // A historical approval event is evidence of a previous decision, not a
    // bypass of the canonical current-version validator.
    $priorDecision=false;
    if($isPublished)foreach((array)get_post_meta($id,'_hmpd_review_event',false) as $event){
        if(is_array($event) && in_array(($event['type']??''),['approval','planning_approval'],true)){
            $priorDecision=true;break;
        }
    }
    $canEdit=hpmp_can_edit($id);
    $rightsDone=(bool)($package && !$rights && hpmp_integrity($media));
    $canApprove=$actor['reviewer'] && $rightsDone && get_post_status($id)==='pending'
        && !$sourceHold && $complete && !get_post_meta($id,'_hmpd_archival_immutable',true);

    $approvalStep=['title'=>'Approve this release and its media','done'=>(bool)$clientApproved,'detail'=>'','url'=>'','action'=>''];
    if($clientApproved){
        $approvalStep['detail']='The complete saved version has an explicit, verified approval.';
    } elseif($isPublished) {
        if(!$priorDecision)$approvalStep['title']='Audit published approval history';
        $approvalStep['done']=$priorDecision;
        $approvalStep['detail']=$priorDecision
          ? 'A prior approval is recorded. The release is already published; any version mismatch needs audit, not another approval.'
          : 'This release is published. Its approval evidence needs an operator audit; do not restart the review on a published release.';
    } elseif($priorApprovedAt && !$clientApproved) {
        $approvalStep['title']='Previous approval needs verification';
        if(!$priorApprovalMatches){
            $diff=(function_exists('hpmp_recovery_snapshot_changes') && is_array($priorApproval['snapshot']??null))
                ? hpmp_recovery_snapshot_changes($priorApproval['snapshot'],$core) : [];
            $approvalStep['detail']='A prior approval exists, but this saved release has changed since that decision.'
                .($diff?' Changed sections: '.implode(', ',array_map('sanitize_text_field',$diff)).'.':'');
        } else {
            $approvalStep['detail']='A prior approval exists for these saved words, but a media, access or integrity check is blocking its validation. Do not approve repeatedly. Inspect the outstanding checks.';
        }
        $approvalStep['url']='#hpmp-approval-diagnostic';
        $approvalStep['action']='Inspect existing approval';
    } elseif(!$complete) {
        $count=count($issues);
        $approvalStep['detail']='Approval is locked by '.($count===1?'one incomplete release detail':$count.' incomplete release details').'. Resolve the field'.($count===1?'':'s').' listed in step 1.';
        if($issues){$approvalStep['url']=$issues[0]['url'];$approvalStep['action']=$issues[0]['label'];}
    } elseif(!$rightsDone) {
        $approvalStep['detail']='Confirm rights for every selected photo and video before approving the saved version.';
        $approvalStep['url']=$mediaUrl.'#assets';$approvalStep['action']='Review media rights';
    } elseif($sourceHold) {
        $approvalStep['detail']='Source verification is on hold. Publication approval cannot be recorded yet.';
    } elseif(get_post_status($id)!=='pending') {
        $approvalStep['detail']='The release must be submitted for review before approval can be recorded.';
        $approvalStep['url']=$editUrl;$approvalStep['action']='Open the release editor';
    } elseif($canApprove) {
        $approvalStep['detail']='As an assigned client reviewer, you can approve the complete saved version.';
        $approvalStep['url']='#hpmp-client-approval';
        $approvalStep['action']='Go to approval form';
    } elseif($actor['publisher']) {
        $approvalStep['detail']='This session can publish but is not authorized for client approval. An assigned client reviewer must approve.';
    } else {
        $approvalStep['detail']='An assigned client reviewer must approve this release and media.';
    }
    $steps=[];
    $detail=$complete?'Headline, release text, topic, date and original files are verified.':
        'Missing: '.implode('; ',array_map(static function($i){return $i['label'];},$issues)).'.';
    $steps[]=['title'=>'Release content and details','done'=>$isPublished||((bool)$complete),'detail'=>$isPublished?'Published release content is available.':$detail,
        'url'=>($isPublished||$complete)?'':($issues[0]['url']??''), 'action'=>($isPublished||$complete)?'':($issues[0]['label']??'')];
    $steps[]=['title'=>'Images, video and usage rights','done'=>$isPublished||$rightsDone,
        'detail'=>!$package?'Add or select the media that belongs to this release.':
                  ($rights?implode('; ',$rights):'All selected media usage rights are confirmed.'),
        'url'=>($isPublished||$rightsDone)?'':$mediaUrl.'#assets','action'=>($isPublished||$rightsDone)?'':'Open media and rights editor'];
    $steps[]=$approvalStep;
    // The Press Desk is the only publisher-facing completion surface. WordPress's
    // pre-existing approval and publish hooks still execute for the actual write.
    $publisherCanProceed=!$isPublished && $actor['publisher'] && hpmp_workflow_publisher_ready($id);
    $steps[]=['title'=>'Publisher sign-off and publication','done'=>$isPublished,
        'detail'=>$isPublished?'Published. No further approval is required simply to view this release.':
            ($publisherCanProceed?'Release and media are approved. Confirm the final sign-off below to publish through the existing WordPress gate.':
            ($clientApproved?'Waiting for the authorized publisher to complete the Press Desk sign-off.':'Locked until the complete release and media are approved.')),
        'url'=>$publisherCanProceed?'#hpmp-publisher-signoff':'',
        'action'=>$publisherCanProceed?'Go to final publisher sign-off':''];
    // Restoration is only offered by the separate guarded reconciliation screen.
    $blocking=!$rightsDone || !$complete || $sourceHold || !$clientApproved;
    return ['steps'=>$steps,'issues'=>$issues,'topic_missing'=>$topicMissing,'topic'=>(string)($core['category']??''),
        'prior_approval_recorded'=>(bool)$priorApprovedAt,'prior_approval_matches'=>(bool)$priorApprovalMatches,
        'ready_for_publisher'=>!$blocking,'client_approved'=>$clientApproved,
        'wire_ready'=>(bool)($wire['ready']??false),'wire_errors'=>is_array($wire['errors']??null)?$wire['errors']:[],
        'published'=>$isPublished,'can_edit'=>$canEdit,'source_hold'=>$sourceHold,'actor'=>$actor,
        'can_approve'=>$canApprove,'publisher_can_proceed'=>$publisherCanProceed];
}
function hpmp_workflow_render($id) {
    $state=hpmp_workflow_state($id);
    if(!$state || !hpmp_workflow_can_review($id))return '';
    $recovery=($state['actor']['publisher'] && !$state['published'] && function_exists('hpmp_recovery_diagnose'))
        ? hpmp_recovery_diagnose($id) : null;
    $next=null;
    foreach($state['steps'] as $step) {if(!$step['done']) {$next=$step;break;}}
    ob_start(); ?>
    <section class="hpmp hpmp-flow" id="hpmp-release-workflow" aria-label="Release approval and readiness">
      <div class="hpmp-flow-heading"><div><p class="hpmp-overline">One release · One review decision</p><h2>Release readiness and approval</h2><p>The existing client approval covers the complete saved release and its selected media.</p></div>
        <span class="hpmp-flow-pill <?php echo $state['published']?'is-done':($state['ready_for_publisher']?'is-ready':'is-pending'); ?>"><?php echo $state['published']?'Published':(($recovery && $recovery['eligible'])?'Previous approval verified':($state['ready_for_publisher']?'Ready for publisher sign-off':'Approval incomplete')); ?></span></div>
      <?php if($state['actor']['publisher'] && !$state['client_approved']): ?>
        <p class="hpmp-flow-identity" role="status"><strong>Current session: Publisher<?php echo $state['actor']['name']?' · '.esc_html($state['actor']['name']):''; ?></strong> This account can publish after the release has been approved. A permitted reviewer must make that decision.</p>
      <?php elseif($state['actor']['reviewer'] && !$state['client_approved'] && !$state['published']): ?>
        <p class="hpmp-flow-identity" role="status"><strong>Current session: Client reviewer<?php echo $state['actor']['name']?' · '.esc_html($state['actor']['name']):''; ?></strong> <?php echo $state['can_approve']?'Approval is available below.':'Approval becomes available when the existing review requirements pass.'; ?></p>
      <?php endif; ?>
      <?php if($recovery && $recovery['eligible']): ?>
        <div class="hpmp-flow-next"><strong>Previous approval and publisher receipt verified.</strong><a href="#hpmp-publication-recovery">Restore approved publication</a></div>
      <?php elseif($next): ?><div class="hpmp-flow-next"><strong>Next required step: <?php echo esc_html($next['title']); ?></strong><?php if(!empty($next['url']) && !empty($next['action'])): ?><a href="<?php echo esc_url($next['url']); ?>"><?php echo esc_html($next['action']); ?></a><?php endif; ?></div><?php endif; ?>
      <?php if(!empty($_GET['approved']) && $state['client_approved'] && !$state['published']): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice ?>
        <div class="hpmp-flow-next hpmp-approval-confirmed" role="status">
          <strong>Approval recorded for this release and media.</strong>
          <?php if($state['publisher_can_proceed']): ?>
            <a href="#hpmp-publisher-signoff">Next: Complete final publisher sign-off</a>
          <?php else: ?>
            <span>The approved release is awaiting publisher checks. No new approval is needed while the exact approved version remains unchanged.</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if(!empty($_GET['details_saved'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice ?><p class="hpmp-flow-saved" role="status">Release details saved. The approval checklist has been refreshed.</p><?php endif; ?>
      <?php if($state['can_edit'] && $state['topic_missing']): ?>
      <section class="hpmp-release-details" id="hpmp-release-details" aria-labelledby="hpmp-release-topic-heading">
        <div><h3 id="hpmp-release-topic-heading">Complete the release details</h3>
          <p>The existing Press Room requires a release topic, but it was not available in this review. Set it here to unlock the existing approval check. This classifies the announcement; it does not change the published copy.</p></div>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="hpmp_release_details">
          <input type="hidden" name="release_id" value="<?php echo (int)$id; ?>">
          <input type="hidden" name="expected_version" value="<?php echo esc_attr(hmpd_review_version(hmpd_review_snapshot($id))); ?>">
          <input type="hidden" name="expected_media_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>">
          <?php wp_nonce_field('hpmp_release_details_'.$id,'hpmp_details_nonce'); ?>
          <label for="hpmp-release-topic">Release topic</label>
          <div class="hpmp-topic-controls"><input id="hpmp-release-topic" name="release_topic" type="text" required maxlength="120" autocomplete="off" placeholder="e.g., SEMA 2026 · Radar detectors and scanners" value="<?php echo esc_attr($state['topic']); ?>"><button class="hpmp-button hpmp-button-primary" type="submit">Save release topic</button></div>
        </form>
      </section>
      <?php endif; ?>
      <ol class="hpmp-flow-steps">
      <?php foreach($state['steps'] as $i=>$step): ?>
       <li class="<?php echo $step['done']?'is-done':'is-open'; ?>"><span class="hpmp-flow-icon" aria-hidden="true"><?php echo $step['done']?'✓':(int)($i+1); ?></span><div><strong><?php echo esc_html($step['title']); ?></strong><p><?php echo esc_html($step['detail']); ?></p>
       <?php if(!empty($step['url']) && !empty($step['action'])): ?><a href="<?php echo esc_url($step['url']); ?>"><?php echo esc_html($step['action']); ?></a><?php endif; ?>
       <?php if($i===3 && !$state['published']): ?><small class="hpmp-publisher-explanation">Final publishing is performed here in Press Desk and never sends reviewers into WordPress.</small><?php endif; ?>
       </div></li>
      <?php endforeach; ?>
      </ol>
      <?php if(!empty($state['prior_approval_recorded']) && !$state['client_approved'] && !$state['published']): ?>
      <section class="hpmp-owner-approval hpmp-approval-diagnostic" id="hpmp-approval-diagnostic" aria-labelledby="hpmp-approval-diagnostic-heading">
        <h3 id="hpmp-approval-diagnostic-heading">Previous approval recorded</h3>
        <p>The saved approval no longer passes the current version checks. This is not an instruction to approve repeatedly. The changed fields or failed safeguards must be reconciled first.</p>
        <?php
          $prior=function_exists('hpmp_recovery_retained_approval')?hpmp_recovery_retained_approval($id):null;
          $approvedSnapshot=is_array($prior)?($prior['snapshot']??null):null;
          $currentSnapshot=hmpd_review_snapshot($id);
          $changes=function_exists('hpmp_recovery_snapshot_changes') && is_array($approvedSnapshot)
              ? hpmp_recovery_snapshot_changes($approvedSnapshot,$currentSnapshot):[];
          if($changes) echo '<p><strong>Changed since approval:</strong> '.esc_html(implode(', ',array_map('sanitize_text_field',$changes))).'.</p>';
          else echo '<p><strong>Current saved text matches the approved snapshot, or the original snapshot is unavailable.</strong> Check media integrity, ownership and the approval binding before any further approval.</p>';
        ?>
      </section>
      <?php endif; ?>
      <?php if(function_exists('hpmp_recovery_render'))echo wp_kses(hpmp_recovery_render($id), hmpd_kses_panel()); ?>
      <?php if($state['publisher_can_proceed']): ?>
      <section id="hpmp-publisher-signoff" class="hpmp-owner-approval hpmp-publisher-signoff" aria-labelledby="hpmp-publisher-heading">
        <h3 id="hpmp-publisher-heading">Final publisher sign-off</h3>
        <p>The complete release, selected images and videos have already been approved. Confirm publication of this exact saved version. This does not distribute the release to any wire provider.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="hpmp_publish_release">
          <input type="hidden" name="release_id" value="<?php echo (int)$id; ?>">
          <input type="hidden" name="expected_version" value="<?php echo esc_attr(hmpd_review_version(hmpd_review_snapshot($id))); ?>">
          <input type="hidden" name="expected_media_version" value="<?php echo esc_attr(hpmp_effective_version($id)); ?>">
          <?php wp_nonce_field('hpmp_publish_release_'.$id,'hpmp_publish_nonce'); ?>
          <label><input type="checkbox" name="publisher_confirm" value="1" required> I confirm the final approved release and authorize public publication now.</label>
          <button class="hpmp-button hpmp-button-primary" type="submit">Publish approved release</button>
        </form>
      </section>
      <?php endif; ?>
      <?php if($state['published']): ?>
      <div class="hpmp-flow-next" role="status"><strong>Published.</strong> The release is publicly available. <a href="<?php echo esc_url(get_permalink($id)); ?>">View published release</a></div>
      <?php endif; ?>
      <div class="hpmp-flow-footer"><strong>Wire distribution:</strong> <?php echo $state['wire_ready']?'Provider checks passed.':'Provider requirements are not yet satisfied.'; ?>
        <?php if(!$state['wire_ready'] && $state['wire_errors']): ?><span><?php echo esc_html(implode(' · ',array_slice($state['wire_errors'],0,3))); ?></span><?php endif; ?>
        <a href="<?php echo esc_url($GLOBALS['hpmp_workflow_wire_url']??home_url('/my-newsroom/media/'.(int)$id.'/#distribution')); ?>">See wire readiness</a></div>
    </section>
    <?php return ob_get_clean();
}
