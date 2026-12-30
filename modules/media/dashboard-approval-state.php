<?php
/**
 * Accurate pending-release status on the EXISTING organization desk.
 * WordPress `pending` is a publication state, not evidence that client
 * approval is missing. Never modify the approval or publish state here.
 */
if (!defined('ABSPATH')) exit;

function hpmp_dashboard_release_states() {
    if (!is_user_logged_in() || !function_exists('hmcp_workspace_post_allowed')
        || !function_exists('hmpd_review_snapshot') || !function_exists('hmpd_review_approval_valid')) return [];
    $ids=get_posts(['post_type'=>'hmpd_release','post_status'=>['draft','pending'],
        'numberposts'=>100,'fields'=>'ids','orderby'=>'modified','order'=>'DESC']);
    $states=[];
    foreach($ids as $postId) {
        $id=(int)$postId;
        if (!$id || get_post_status($id)!=='pending' || !hmcp_workspace_post_allowed($id)) continue;
        $snap=hmpd_review_snapshot($id);
        $approved=hmpd_review_approval_valid($id,$snap);
        // A release that was already signed and published is NOT an ordinary
        // pending approval. Expose the recovery status without bypassing gates.
        $hadPublication=false;
        foreach((array)get_post_meta($id,'_hmpd_review_event',false) as $ev) {
            if(is_array($ev) && in_array((string)($ev['type']??''),
               ['publisher_signoff','publication','publication_reopened'],true)) {
                $hadPublication=true;break;
            }
        }
        $previous=function_exists('hpmp_recovery_retained_approval')
            ? hpmp_recovery_retained_approval($id) : null;
        if($hadPublication) {
            $states[(string)$id]=[
                'label'=>'Publication needs reconciliation',
                'action'=>'Inspect previous publication',
                'url'=>home_url('/my-newsroom/article/'.$id.'/#hpmp-publication-recovery'),
                'class'=>'needs-verification'
            ];
        } elseif($approved) {
            $canPublish=current_user_can(HMPD_CAP_OPERATE) && current_user_can('publish_posts')
                && function_exists('hpmp_workflow_publisher_ready')
                && hpmp_workflow_publisher_ready($id);
            $states[(string)$id]=[
                'label'=>$canPublish?'Approved · Ready to publish':'Approved · Awaiting publication',
                'action'=>$canPublish?'Complete final publisher sign-off':'View approved release',
                'url'=>home_url('/my-newsroom/article/'.$id.'/'.($canPublish?'#hpmp-publisher-signoff':'#hpmp-release-workflow')),
                'class'=>'approved'
            ];
        } elseif(is_array($previous) && !empty($previous['reviewer_id'])
                && !empty($previous['version_sha256'])) {
            // Prior acceptance may be invalidated by actual changes or metadata.
            // Never label that prior acceptance as a new valid approval.
            $states[(string)$id]=[
                'label'=>'Previous approval · Needs verification',
                'action'=>'Inspect approval and changes',
                'url'=>home_url('/my-newsroom/article/'.$id.'/#hpmp-release-workflow'),
                'class'=>'needs-verification'
            ];
        }
    }
    return $states;
}

/**
 * The existing Press Center renders its own full HTML and exits. Annotate only
 * its dashboard rows; do not replace its queries, authorization or UI layout.
 */
add_action('template_redirect', static function() {
    if(!is_user_logged_in() || !in_array(hmpd_request_method(),['GET','HEAD'],true)) return;
    $path=hmpd_request_path();
    if($path!=='my-newsroom') return;
    $states=hpmp_dashboard_release_states();
    if(!$states) return;
    $json=wp_json_encode($states);
    if(!is_string($json))return;
    wp_enqueue_style('hmpd-desk-status', hmpd_asset_url('media/desk-status.css'), [], HMPD_VERSION);
    wp_enqueue_script('hmpd-desk-status', hmpd_asset_url('media/desk-status.js'), [], HMPD_VERSION, ['in_footer' => true]);
    wp_add_inline_script('hmpd-desk-status', 'window.hmpdDeskStates='.$json.';', 'before');
},-20000);
