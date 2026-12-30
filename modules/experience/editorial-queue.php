<?php
/** Read-only publication readiness board. Existing release approval/holds remain authoritative. */
if (!defined('ABSPATH')) exit;
add_action('admin_menu',function(){
    if(current_user_can(HMPD_CAP_OPERATE)) add_management_page('Release Queue','Release Queue',HMPD_CAP_OPERATE,'hmcp-release-queue','hmcp_editorial_queue_page');
});
function hmcp_editorial_queue_page(){
    if(!current_user_can(HMPD_CAP_OPERATE))wp_die('Administrator only.');
    $items=get_posts(['post_type'=>'hmpd_release','post_status'=>['draft','pending','publish','future'],'posts_per_page'=>-1,'orderby'=>'modified','order'=>'DESC']);
    echo '<div class="wrap"><h1>'.esc_html(hmpd_brand()).' · Release queue</h1><p>Full editorial copy is saved in WordPress. Publishing an actual press release requires a source check, a complete release date, client-approved version, and publisher approval. Items with verification or publication holds cannot go public by simply changing a post status.</p>';
    $counts=['published'=>0,'pending'=>0,'draft'=>0];foreach($items as $p)if(isset($counts[$p->post_status]))$counts[$p->post_status]++;
    echo '<p><strong>'.(int)$counts['published'].' published · '.(int)$counts['pending'].' pending · '.(int)$counts['draft'].' drafts</strong></p>';
    echo '<p><a class="button" href="'.esc_url(admin_url('edit.php?post_type=hmpd_release&post_status=pending')).'">Pending releases</a> <a class="button" href="'.esc_url(admin_url('tools.php?page=hmcp-organizations')).'">Organization membership</a></p>';
    echo '<table class="widefat striped"><thead><tr><th>Article</th><th>Owner</th><th>State</th><th>Source verification</th><th>Client approval</th><th>Actions</th></tr></thead><tbody>';
    foreach($items as $p){
       $terms=wp_get_object_terms($p->ID,'hmpd_client');$room=!is_wp_error($terms)&&$terms?implode(', ',array_map(function($x){return $x->name;},$terms)):'Unassigned';
       $hold=function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($p->ID);
       $pubhold=function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($p->ID);
       $approved=function_exists('hmpd_review_approval_valid') && hmpd_review_approval_valid($p->ID,hmpd_review_snapshot($p->ID));
       echo '<tr><td><strong>'.esc_html($p->post_title).'</strong><br><small>ID '.(int)$p->ID.'</small></td><td>'.esc_html($room).'</td><td>'.esc_html($p->post_status).'</td>';
       echo '<td>'.($hold?'HOLD — original evidence incomplete':'Source check recorded').'</td><td>'.($approved?'Approved exact version':'Needs client sign-off').($pubhold?' · publication hold':'').'</td><td>';
       echo '<a href="'.esc_url(admin_url('post.php?post='.$p->ID.'&action=edit')).'">Edit</a> · <a href="'.esc_url(home_url('/review/'.$p->ID.'/')).'">Review</a> · <a href="'.esc_url(home_url('/my-newsroom/publish/'.$p->ID.'/')).'">Publish checks</a></td></tr>';
    }
    echo '</tbody></table><p>Historical announcements must retain original event dates and link primary publisher evidence. VoxQI V2 should remain a development announcement until production launch is independently accepted. This board does not create releases, clear holds, send messages, or publish automatically.</p></div>';
}
