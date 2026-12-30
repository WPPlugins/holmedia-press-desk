<?php
/**
 * holPress / H016.2: General published-article revision surface, in the existing
 * private Press Desk. No release ID, wording, or content migration is hardcoded.
 *
 * Stage: a *native WP revision* only, never modifies the public release.
 * Publish: exact-version CAS, authorized owner action, new canonical approval,
 * native editorial signoff, and mandatory integrity readback in one DB tx.
 */
if (!defined('ABSPATH')) exit;

function hpmp_pubedit_authorized($id) {
    $id=(int)$id;
    if (!$id || !is_user_logged_in() || !function_exists('hpmp_workflow_is_superowner') ||
        !hpmp_workflow_is_superowner() || !current_user_can(HMPD_CAP_OPERATE) ||
        !current_user_can('publish_posts') || !current_user_can('edit_post',$id)) return false;
    $post=get_post($id);
    return $post instanceof WP_Post && $post->post_type==='hmpd_release' &&
        $post->post_status==='publish' && !get_post_meta($id,'_hmpd_archival_immutable',true);
}

function hpmp_pubedit_url($id,$params=[]) {
    $url=home_url('/my-newsroom/revise/'.(int)$id.'/');
    return $params ? add_query_arg($params,$url) : $url;
}

/** All non-content review identity is part of the compare-and-swap fingerprint. */
function hpmp_pubedit_fingerprint($post) {
    $id=(int)$post->ID;
    $payload=[
        'id'=>$id, 'status'=>$post->post_status,'type'=>$post->post_type,
        'title'=>(string)$post->post_title,'excerpt'=>(string)$post->post_excerpt,
        'slug'=>(string)$post->post_name, 'content'=>(string)$post->post_content,
        'featured'=>(int)get_post_thumbnail_id($id),
        'core_version'=>function_exists('hmpd_review_snapshot')&&function_exists('hmpd_review_version')
            ?hmpd_review_version(hmpd_review_snapshot($id)):'',
        'media_version'=>function_exists('hpmp_effective_version')?hpmp_effective_version($id):'',
    ];
    return hash('sha256',wp_json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}

/** Extract bounded, exact H2 sections without rewriting the document. */
function hpmp_pubedit_sections($html) {
    preg_match_all('~<h2\b[^>]*>.*?</h2>~is',(string)$html,$hits,PREG_OFFSET_CAPTURE);
    $res=[];
    foreach (($hits[0]??[]) as $i=>$hit) {
        $markup=(string)$hit[0];
        $res[]=['index'=>$i,'title'=>trim(wp_strip_all_tags($markup)),
            'heading'=>$markup,'start'=>(int)$hit[1],
            'end'=>isset($hits[0][$i+1])?(int)$hits[0][$i+1][1]:strlen((string)$html)];
    }
    return $res;
}

/** Move a whole existing section before another whole section, byte-for-byte. */
function hpmp_pubedit_move($html,$from,$before) {
    $html=(string)$html;
    $sections=hpmp_pubedit_sections($html);
    if (!isset($sections[$from]) || ($before!==count($sections) && !isset($sections[$before])) ||
        $from===$before || $from+1===$before)
        return new WP_Error('hpmp_pubedit_move','Select a different destination for the existing section.');
    $a=$sections[$from];$b=$before===count($sections)?null:$sections[$before];
    $block=substr($html,$a['start'],$a['end']-$a['start']);
    if ($block==='' || strpos($block,$a['heading'])!==0)
        return new WP_Error('hpmp_pubedit_section','The exact section could not be isolated.');
    $trimmed=substr($html,0,$a['start']).substr($html,$a['end']);
    $target=$b===null?strlen($html):$b['start'];
    if ($from<$before)$target-=strlen($block);
    if ($target<0 || $target>strlen($trimmed))return new WP_Error('hpmp_pubedit_target','Invalid target.');
    $new=substr($trimmed,0,$target).$block.substr($trimmed,$target);
    if (strlen($new)!==strlen($html) ||
        substr($new,0,$sections[0]['start'])!==substr($html,0,$sections[0]['start']) ||
        str_replace($block,'',$new)!==str_replace($block,'',$html) ||
        substr_count($new,$a['heading'])!==substr_count($html,$a['heading']))
        return new WP_Error('hpmp_pubedit_invariant','Unrelated content would change. Nothing was saved.');
    return $new;
}

/** Check canonical source and asset readiness without changing other ownership. */
function hpmp_pubedit_ready($id) {
    if (!hpmp_pubedit_authorized($id) || !hpmp_core_ready($id))
        return new WP_Error('hpmp_pubedit_auth','Only the authorized owner can revise this published release.');
    if ((function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id)) ||
        (function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($id)))
        return new WP_Error('hpmp_pubedit_hold','This release has a verification or publication hold.');
    if (hmpd_release_workspace_paused((int)$id))
        return new WP_Error('hpmp_pubedit_paused','This client workspace is paused; corrections cannot be published.');
    if (function_exists('hmpd_review_purpose') && hmpd_review_purpose($id)!=='release')
        return new WP_Error('hpmp_pubedit_purpose','Only editorial press releases may be revised.');
    $snap=hmpd_review_snapshot($id);
    if (!hmpd_review_asset_integrity($snap) || !hpmp_integrity(hpmp_snapshot($id)))
        return new WP_Error('hpmp_pubedit_media','Current media integrity is not verified.');
    $package=hpmp_package($id);
    foreach ((array)($package['selected_assets']??[]) as $asset)
        if (!is_array($asset)||($asset['rights']??'pending')!=='confirmed')
            return new WP_Error('hpmp_pubedit_rights','Approved image rights must be intact.');
    foreach ((array)($package['videos']??[]) as $video)
        if (!is_array($video)||($video['rights']??'pending')!=='confirmed')
            return new WP_Error('hpmp_pubedit_rights','Approved video rights must be intact.');
    return true;
}

/** Produce an auditable preview backed by a normal WordPress revision, not a new store. */
function hpmp_pubedit_stage($id,$expected,$mode,$args) {
    $ready=hpmp_pubedit_ready($id);if(is_wp_error($ready))return $ready;
    $p=get_post($id);
    if (!preg_match('/^[a-f0-9]{64}$/D',(string)$expected) ||
        !hash_equals(hpmp_pubedit_fingerprint($p),$expected))
        return new WP_Error('hpmp_pubedit_conflict','The live release changed. Reload and review the current version.');
    $old=(string)$p->post_content;
    if ($mode==='move') {
        $from=filter_var($args['from']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $before=filter_var($args['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($from===false||$before===false)return new WP_Error('hpmp_pubedit_move','Invalid section selection.');
        $content=hpmp_pubedit_move($old,$from,$before);
        if(is_wp_error($content))return $content;
        $title=(string)$p->post_title;$excerpt=(string)$p->post_excerpt;
        $note='Existing H2 section moved intact from position '.($from+1).' to before position '.($before+1).'.';
    } elseif($mode==='html') {
        if(!isset($args['content']) || !is_string($args['content']))
            return new WP_Error('hpmp_pubedit_content','Missing edited article.');
        $content=wp_kses_post($args['content']);
        if($content!==$args['content'])
            return new WP_Error('hpmp_pubedit_unsafe','The submitted HTML contains markup WordPress would strip. Review it before retrying.');
        if (strlen($content)>1000000 || trim(wp_strip_all_tags($content))==='')
            return new WP_Error('hpmp_pubedit_length','Article content is empty or too large.');
        $changeIdentity=!empty($args['edit_identity']);
        if($changeIdentity){
            $title=trim(sanitize_text_field((string)($args['title']??'')));
            $excerpt=trim(sanitize_text_field((string)($args['excerpt']??'')));
            $length=static function($s){return function_exists('mb_strlen')?mb_strlen($s,'UTF-8'):strlen($s);};
            if($title==='' || $length($title)>120 || $length($excerpt)>160)
                return new WP_Error('hpmp_pubedit_headline','Headline must be 1–120 characters and summary at most 160 characters.');
        }else{
            $title=(string)$p->post_title;$excerpt=(string)$p->post_excerpt;
        }
        $note=$changeIdentity?'Explicit article and headline/summary revision.':'Explicit owner-reviewed HTML article edit.';
    } else return new WP_Error('hpmp_pubedit_mode','Unsupported revision mode.');
    if($content===$old && $title===$p->post_title && $excerpt===$p->post_excerpt)
        return new WP_Error('hpmp_pubedit_noop','Nothing changed.');
    if(!function_exists('wp_insert_post'))return new WP_Error('hpmp_pubedit_wp','WordPress revision support is unavailable.');
    $revision=wp_insert_post(wp_slash([
        'post_type'=>'revision','post_status'=>'inherit','post_parent'=>$id,
        'post_title'=>$title,'post_excerpt'=>$excerpt,'post_content'=>$content,
        'post_author'=>get_current_user_id(),
        'post_name'=>'hpmp-proposal-'.$id.'-'.wp_generate_uuid4(),
    ]),true);
    if(is_wp_error($revision)||!(int)$revision)
        return is_wp_error($revision)?$revision:new WP_Error('hpmp_pubedit_stage','Could not save the private WordPress revision.');
    $revisionReadback=get_post((int)$revision);
    if (!$revisionReadback || !hash_equals(hash('sha256',$content),hash('sha256',(string)$revisionReadback->post_content)) ||
        $revisionReadback->post_title!==$title || $revisionReadback->post_excerpt!==$excerpt) {
        wp_delete_post((int)$revision,true);
        return new WP_Error('hpmp_pubedit_stage_verify','Native WordPress revision readback differed; the published release was not changed.');
    }
    $metadata=[
        'schema'=>'holpress.published-revision.v1','id'=>(int)$id,
        'actor'=>(int)get_current_user_id(), 'created'=>gmdate('c'),
        'origin_fingerprint'=>$expected,'old_content_sha256'=>hash('sha256',$old),
        'candidate_content_sha256'=>hash('sha256',$content),
        'mode'=>$mode,'note'=>$note,
        'edit_identity'=>$mode==='html' && !empty($changeIdentity),
    ];
    // update_post_meta() redirects revision IDs to the parent; bind the proposal to the revision itself.
    if(!update_metadata('post',(int)$revision,'_hpmp_revision_proposal',$metadata)) {
        wp_delete_post((int)$revision,true);
        return new WP_Error('hpmp_pubedit_meta','Could not bind the exact native revision.');
    }
    return ['revision_id'=>(int)$revision,'state'=>'staged','mode'=>$mode,
        'old_sha256'=>hash('sha256',$old),'new_sha256'=>hash('sha256',$content)];
}

/** Verify that the staged native revision still matches the live article. */
function hpmp_pubedit_stage_valid($id,$revision_id,$require_actor=true) {
    $rev=get_post($revision_id);$p=get_post($id);
    if(!$p || !$rev || $rev->post_type!=='revision' || (int)$rev->post_parent!==(int)$id)
        return new WP_Error('hpmp_pubedit_revision','Not a revision for this release.');
    $meta=get_metadata('post',(int)$revision_id,'_hpmp_revision_proposal',true);
    if(!is_array($meta) || ($meta['schema']??'')!=='holpress.published-revision.v1' ||
        (int)($meta['id']??0)!==(int)$id ||
        ($require_actor && (int)($meta['actor']??0)!==(int)get_current_user_id()))
        return new WP_Error('hpmp_pubedit_owner','Only its original authorized publisher may apply this staged revision.');
    if(!hash_equals((string)($meta['origin_fingerprint']??''),hpmp_pubedit_fingerprint($p)) ||
        !hash_equals((string)($meta['old_content_sha256']??''),hash('sha256',(string)$p->post_content)) ||
        !hash_equals((string)($meta['candidate_content_sha256']??''),hash('sha256',(string)$rev->post_content)))
        return new WP_Error('hpmp_pubedit_stale','The public article or staged revision changed. No publication occurred.');
    if (empty($meta['edit_identity']) &&
        ($rev->post_title!==$p->post_title || $rev->post_excerpt!==$p->post_excerpt))
        return new WP_Error('hpmp_pubedit_identity','Headline or summary changed outside the explicit identity-edit option.');
    if(($meta['mode']??'')==='move' && empty($meta['edit_identity']) &&
        strlen((string)$rev->post_content)!==strlen((string)$p->post_content))
        return new WP_Error('hpmp_pubedit_move_invariant','A moved section must preserve article byte count.');
    return [$rev,$p,$meta];
}

/** The exact staged correction a client approves: content, headline, summary and the live version it replaces. */
function hpmp_pubedit_correction_digest($rev,$meta) {
    return hash('sha256',wp_json_encode([
        'revision_id'=>(int)$rev->ID,'content'=>hash('sha256',(string)$rev->post_content),
        'title'=>(string)$rev->post_title,'excerpt'=>(string)$rev->post_excerpt,
        'origin_fingerprint'=>(string)($meta['origin_fingerprint']??''),
    ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}

/** The assigned client's approval of this exact staged correction, or null. */
function hpmp_pubedit_client_approval($id,$revision_id) {
    $verified=hpmp_pubedit_stage_valid($id,$revision_id,false);
    if(is_wp_error($verified))return null;
    [$rev,,$meta]=$verified;
    $approval=get_metadata('post',(int)$revision_id,'_hpmp_revision_client_approval',true);
    if(!is_array($approval) || empty($approval['reviewer_id']) ||
       !hash_equals((string)($approval['digest']??''),hpmp_pubedit_correction_digest($rev,$meta)) ||
       !hmpd_is_genuine_client_reviewer((int)$approval['reviewer_id'],(int)$id)) return null;
    return $approval;
}

/** Newest staged correction for a published release that still matches the live article. */
function hpmp_pubedit_pending_correction($id) {
    if(get_post_status($id)!=='publish')return null;
    foreach(wp_get_post_revisions($id,['orderby'=>'ID','order'=>'DESC','posts_per_page'=>20]) as $rev) {
        if(!get_metadata('post',(int)$rev->ID,'_hpmp_revision_proposal',true))continue;
        $verified=hpmp_pubedit_stage_valid($id,(int)$rev->ID,false);
        if(!is_wp_error($verified))return $verified;
    }
    return null;
}

/** Client side of a published correction: review the exact change and approve it. The live article is unchanged. */
function hpmp_pubedit_client_panel($id) {
    $pending=hpmp_pubedit_pending_correction($id);
    if(!$pending)return;
    [$rev,$orig,$meta]=$pending;
    $approval=hpmp_pubedit_client_approval($id,(int)$rev->ID);
    echo '<section class="hm-review-form" id="hm-correction"><h2>Proposed correction to the published release</h2>';
    echo '<p>The published article stays unchanged until you approve this correction and the desk publishes it.</p>';
    echo '<p><strong>Proposed headline:</strong> '.esc_html($rev->post_title).'<br><strong>Proposed summary:</strong> '.esc_html($rev->post_excerpt).'</p>';
    echo '<div class="hm-release-copy">'.wp_kses_post(hpmp_pubedit_diff($orig->post_content,$rev->post_content)).'</div>';
    if($approval){echo '<p><strong>You approved this correction.</strong> It will be published by the desk.</p></section>';return;}
    if(!hmpd_is_genuine_client_reviewer(get_current_user_id(),(int)$id)){echo '<p>Awaiting approval from the assigned client reviewer.</p></section>';return;}
    echo '<form method="post">';wp_nonce_field('hpmp_correction_'.(int)$id.'_'.(int)$rev->ID,'hpmp_correction_nonce');
    echo '<input type="hidden" name="hm_review_action" value="approve_correction"><input type="hidden" name="revision_id" value="'.(int)$rev->ID.'"><input type="hidden" name="correction_digest" value="'.esc_attr(hpmp_pubedit_correction_digest($rev,$meta)).'">';
    echo '<label><input type="checkbox" required name="hm_explicit_approval" value="1"> I approve this exact correction for publication.</label><button class="hm-button" type="submit">Approve correction</button></form></section>';
}

function hpmp_pubedit_client_approve_handler() {
    if(hmpd_request_method()!=='POST')return;
    $action=isset($_POST['hm_review_action'])?sanitize_key(wp_unslash($_POST['hm_review_action'])):'';
    if($action!=='approve_correction')return;
    $path=hmpd_request_path();
    if(!preg_match('~^(?:review|my-newsroom/article)/([1-9][0-9]*)$~D',$path,$m))return;
    nocache_headers();
    if(!is_user_logged_in()){auth_redirect();exit;}
    $id=(int)$m[1];$revision=absint($_POST['revision_id']??0);
    check_admin_referer('hpmp_correction_'.$id.'_'.$revision,'hpmp_correction_nonce');
    if(!hmpd_is_genuine_client_reviewer(get_current_user_id(),$id))
        wp_die('Only the assigned client reviewer can approve a correction.','Correction approval',['response'=>403]);
    if(sanitize_key(wp_unslash($_POST['hm_explicit_approval']??''))!=='1')wp_die('Explicit approval required.','Correction approval',['response'=>400]);
    $submitted=isset($_POST['correction_digest'])?sanitize_text_field(wp_unslash($_POST['correction_digest'])):'';
    $recorded=hpmp_pubedit_record_client_approval($id,$revision,$submitted);
    if(is_wp_error($recorded))wp_die(esc_html($recorded->get_error_message()),'Correction approval',['response'=>409]);
    hmpd_review_action_result($id,'approval');
}

/** Records the current user's approval of an exact staged correction. Only a genuine assigned client reviewer may. */
function hpmp_pubedit_record_client_approval($id,$revision,$digest) {
    if(!hmpd_is_genuine_client_reviewer(get_current_user_id(),(int)$id))
        return new WP_Error('hpmp_correction_reviewer','Only the assigned client reviewer can approve a correction.');
    if(hmpd_release_workspace_paused((int)$id) || (function_exists('hmcp_workspace_post_allowed') && !hmcp_workspace_post_allowed((int)$id)))
        return new WP_Error('hpmp_correction_paused','This client workspace is unavailable.');
    $verified=hpmp_pubedit_stage_valid($id,$revision,false);
    if(is_wp_error($verified))return $verified;
    [$rev,,$meta]=$verified;
    $expected=hpmp_pubedit_correction_digest($rev,$meta);
    if(!hash_equals($expected,(string)$digest))return new WP_Error('hpmp_correction_changed','The correction changed. Reload and review the current proposal.');
    $record=['reviewer_id'=>get_current_user_id(),'approved_at'=>gmdate('c'),'digest'=>$expected,'revision_id'=>(int)$revision];
    update_metadata('post',(int)$revision,'_hpmp_revision_client_approval',$record);
    hmpd_review_event($id,['type'=>'correction_approval','version_sha256'=>hmpd_review_version(hmpd_review_snapshot($id)),'revision_id'=>(int)$revision,'digest'=>$expected]);
    return $record;
}
add_action('template_redirect','hpmp_pubedit_client_approve_handler',-20001);

/**
 * A published-to-published revision cannot run through core wp_update_post():
 * that hook intentionally demotes unapproved candidate text to pending. Instead
 * perform an exact-content CAS inside a DB transaction and reissue the existing
 * *canonical* approval/author signoff for this exact owner-approved revision.
 * The site owner clicks a separate explicit confirm button (never GET/cron).
 */
function hpmp_pubedit_commit($id,$revision_id,$expected_candidate) {
    global $wpdb;
    $ready=hpmp_pubedit_ready($id);if(is_wp_error($ready))return $ready;
    $verified=hpmp_pubedit_stage_valid($id,$revision_id);
    if(is_wp_error($verified))return $verified;
    [$rev,$old,$meta]=$verified;
    $new=(string)$rev->post_content;
    if(!hash_equals((string)$expected_candidate,hash('sha256',$new)))
        return new WP_Error('hpmp_pubedit_candidate','The reviewed revision differs from the submitted confirmation.');
    if(!hash_equals((string)($meta['candidate_content_sha256']??''),hash('sha256',$new)))
        return new WP_Error('hpmp_pubedit_change','The staged content changed after review.');
    $oldString=(string)$old->post_content;
    if($new===$oldString && $rev->post_title===$old->post_title && $rev->post_excerpt===$old->post_excerpt)
        return new WP_Error('hpmp_pubedit_noop','The proposed release matches the live version.');
    $clientApproval=hpmp_pubedit_client_approval($id,$revision_id);
    if(!$clientApproval)
        return new WP_Error('hpmp_pubedit_client','The assigned client reviewer has not approved this exact correction. The published release is unchanged.');
    // Retain the exact old public article in WordPress's existing revisions
    // before publishing its replacement. Never depend on automatic revisions
    // from wp_update_post, because the status-preserving CAS bypasses that hook.
    $backup=wp_insert_post(wp_slash([
        'post_type'=>'revision','post_status'=>'inherit','post_parent'=>$id,
        'post_title'=>$old->post_title,'post_excerpt'=>$old->post_excerpt,
        'post_content'=>$oldString,'post_author'=>get_current_user_id(),
        'post_name'=>'hpmp-before-'.$id.'-'.wp_generate_uuid4(),
    ]),true);
    if(is_wp_error($backup)||!(int)$backup)
        return new WP_Error('hpmp_pubedit_backup','The original release could not be preserved as a native WordPress revision.');
    $backupSaved=get_post((int)$backup);
    if(!$backupSaved || !hash_equals(hash('sha256',$oldString),hash('sha256',(string)$backupSaved->post_content))) {
        wp_delete_post((int)$backup,true);
        return new WP_Error('hpmp_pubedit_backup','The native backup did not match the published source exactly.');
    }
    $preThumbnail=(int)get_post_thumbnail_id($id);
    $oldSlug=(string)$old->post_name; $oldTitle=(string)$old->post_title;
    $oldExcerpt=(string)$old->post_excerpt;
    $newTitle=(string)$rev->post_title;$newExcerpt=(string)$rev->post_excerpt;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the correction is applied under a row lock (SELECT ... FOR UPDATE) so concurrent edits cannot be overwritten
    $wpdb->query('START TRANSACTION');
    try {
        // InnoDB row lock plus byte-exact comparison. A case-insensitive
        // database collation must never turn a concurrent edit into a match.
        $locked=$wpdb->get_row($wpdb->prepare(
            'SELECT post_status, post_content, post_title, post_excerpt, post_name FROM '.$wpdb->posts.' WHERE ID=%d FOR UPDATE',$id),ARRAY_A);
        if(!is_array($locked) || ($locked['post_status']??'')!=='publish' ||
           ($locked['post_content']??'')!==$oldString ||
           ($locked['post_title']??'')!==$oldTitle ||
           ($locked['post_excerpt']??'')!==$oldExcerpt ||
           ($locked['post_name']??'')!==$oldSlug)
            throw new RuntimeException('The published article changed during revision approval.');
        $rows=$wpdb->update($wpdb->posts,
          ['post_content'=>$new,'post_title'=>$newTitle,'post_excerpt'=>$newExcerpt,
           'post_modified'=>current_time('mysql'),
            'post_modified_gmt'=>current_time('mysql',true)],
          ['ID'=>$id,'post_type'=>'hmpd_release','post_status'=>'publish','post_content'=>$oldString,
           'post_title'=>$oldTitle,'post_excerpt'=>$oldExcerpt,'post_name'=>$oldSlug],
          ['%s','%s','%s','%s','%s'],['%d','%s','%s','%s','%s','%s','%s']);
        if($rows!==1)throw new RuntimeException('Concurrent edit blocked.');
        clean_post_cache($id);
        $saved=get_post($id);
        if(!$saved || $saved->post_status!=='publish' ||
           $saved->post_title!==$newTitle || $saved->post_excerpt!==$newExcerpt ||
           $saved->post_name!==$oldSlug ||
           (int)get_post_thumbnail_id($id)!==$preThumbnail ||
           !hash_equals(hash('sha256',$new),hash('sha256',(string)$saved->post_content)))
           throw new RuntimeException('Readback differs from authorized article-only revision.');
        $snapshot=hmpd_review_snapshot($id);
        if(!function_exists('hmpd_review_snapshot_complete') || !hmpd_review_snapshot_complete($snapshot) ||
           !hmpd_review_asset_integrity($snapshot) || !hpmp_integrity(hpmp_snapshot($id)))
            throw new RuntimeException('The revised release fails existing canonical completeness or media-integrity checks.');
        $version=hmpd_review_version($snapshot);
        $approval=[
          'purpose'=>'release','reviewer_id'=>(int)$clientApproval['reviewer_id'],
          'approved_at'=>(string)$clientApproval['approved_at'],'version_sha256'=>$version,
          'revision_ids'=>array_map('intval',array_keys(wp_get_post_revisions($id))),
          'snapshot'=>$snapshot,'scope'=>hmpd_review_approval_scope($id),
          'correction'=>['revision_id'=>(int)$revision_id,'digest'=>(string)$clientApproval['digest']],
        ];
        if(!update_post_meta($id,'_hmpd_client_approval',$approval))
            throw new RuntimeException('Canonical exact-version approval could not be saved.');
        $editorial=get_post_meta($id,'_hmpd_editorial_approval',true);
        if(!is_array($editorial))$editorial=[];
        $editorial['user_id']=get_current_user_id();
        $editorial['content_sha256']=hash('sha256',$new);
        $editorial['approved_at']=gmdate('c');
        $editorial['approved_by']=get_current_user_id();
        if(!update_post_meta($id,'_hmpd_editorial_approval',$editorial))
            throw new RuntimeException('Canonical publisher signoff could not be saved.');
        if(!hmpd_review_approval_valid($id,hmpd_review_snapshot($id)))
            throw new RuntimeException('The existing client-approval contract rejected the revised release.');
        if (function_exists('hpmp_effective_version') && !hpmp_effective_version($id))
            throw new RuntimeException('Media binding failed after content revision.');
        hmpd_review_event($id,[
          'type'=>'approved_published_revision','authority'=>'client',
          'client_reviewer_id'=>(int)$clientApproval['reviewer_id'],
          'actor_id'=>get_current_user_id(),'revision_id'=>$revision_id,
          'old_sha256'=>hash('sha256',$oldString),'new_sha256'=>hash('sha256',$new),
          'version_sha256'=>$version,'note'=>(string)($meta['note']??'Exact published content revision.'),
        ]);
        $wpdb->query('COMMIT');
    }catch(Throwable $e){
        $wpdb->query('ROLLBACK');
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        clean_post_cache($id);wp_cache_delete($id,'post_meta');
        return new WP_Error('hpmp_pubedit_rollback',$e->getMessage());
    }
    clean_post_cache($id);wp_cache_delete($id,'post_meta');
    if(function_exists('wp_cache_flush_group'))wp_cache_flush_group('posts');
    do_action('litespeed_purge_post',$id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public purge hook
    return ['state'=>'published','id'=>$id,'revision_id'=>$revision_id,
       'new_sha256'=>hash('sha256',$new),'permalink'=>get_permalink($id)];
}

function hpmp_pubedit_post_handler() {
    $id=absint($_POST['release_id']??0);
    $action=(string)sanitize_key(wp_unslash($_POST['hpmp_pubedit_op']??''));
    if(!hpmp_pubedit_authorized($id))wp_die('Not authorized.','Published editor',['response'=>403]);
    check_admin_referer('hpmp_pubedit_'.$id,'hpmp_pubedit_nonce');
    if($action==='stage'){
        $expected=(string)sanitize_text_field(wp_unslash($_POST['expected_fingerprint']??''));
        $mode=sanitize_key(wp_unslash((string)($_POST['mode']??'')));
        $args=$mode==='move' ? [
            'from'=>sanitize_text_field(wp_unslash($_POST['move_from']??'')),
            'before'=>sanitize_text_field(wp_unslash($_POST['move_before']??'')),
        ] : [
            'content'=>(string)wp_unslash($_POST['revised_content']??''), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- rejected unless identical to its wp_kses_post() result
            'edit_identity'=>!empty($_POST['edit_identity']),
            'title'=>sanitize_text_field(wp_unslash($_POST['revised_title']??'')),
            'excerpt'=>sanitize_text_field(wp_unslash($_POST['revised_excerpt']??'')),
        ];
        $out=hpmp_pubedit_stage($id,$expected,$mode,$args);
        if(is_wp_error($out))wp_die(esc_html($out->get_error_message()),'Revision not staged',['response'=>409]);
        nocache_headers();wp_safe_redirect(hpmp_pubedit_url($id,['staged'=>$out['revision_id']]));exit;
    }
    if($action==='publish') {
        $rev=absint($_POST['revision_id']??0);
        $expected=(string)sanitize_text_field(wp_unslash($_POST['expected_candidate_sha256']??''));
        if(sanitize_key(wp_unslash($_POST['publisher_confirm']??''))!=='1')wp_die('Explicit approval required.','Published editor',['response'=>400]);
        $out=hpmp_pubedit_commit($id,$rev,$expected);
        if(is_wp_error($out))wp_die(esc_html($out->get_error_message()),'Published revision blocked',['response'=>409]);
        nocache_headers();
        wp_safe_redirect(hpmp_pubedit_url($id,['published_revision'=>$rev]));exit;
    }
    wp_die('Unknown action.','Published editor',['response'=>400]);
}
add_action('admin_post_hpmp_pubedit','hpmp_pubedit_post_handler');

/** Show WordPress's native, escaped text comparison for any freeform article edit. */
function hpmp_pubedit_diff($old,$new) {
    if(function_exists('wp_text_diff')) {
        $html=wp_text_diff((string)$old,(string)$new,[
            'title'=>'Currently published','title_right'=>'Proposed revision','show_split_view'=>true,
        ]);
        if(is_string($html) && $html!=='')return wp_kses_post($html);
    }
    return '<details><summary>Full article source comparison</summary><h4>Currently published</h4><pre>'.
        esc_html((string)$old).'</pre><h4>Proposed revision</h4><pre>'.esc_html((string)$new).'</pre></details>';
}

/** Press Desk-owned private editor route; no wp-admin or third-party plugin. */
function hpmp_pubedit_page() {
    $path=hmpd_request_path();
    if(!preg_match('~^my-newsroom/revise/(\d+)$~',$path,$m))return;
    if(!is_user_logged_in()){auth_redirect();exit;}
    $id=(int)$m[1];
    if(!hpmp_pubedit_authorized($id))wp_die('Not authorized.','Published editor',['response'=>403]);
    $p=get_post($id);$fingerprint=hpmp_pubedit_fingerprint($p);
    $sections=hpmp_pubedit_sections($p->post_content);
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only editor state; every change is a nonce-verified POST
    $prefFrom=(string)sanitize_text_field(wp_unslash($_GET['move_section']??''));
    $prefBefore=(string)sanitize_text_field(wp_unslash($_GET['before_section']??''));
    $preferredFrom=-1;$preferredBefore=-1;
    foreach($sections as $section){
        if($prefFrom!=='' && $section['title']===$prefFrom)$preferredFrom=$section['index'];
        if($prefBefore!=='' && $section['title']===$prefBefore)$preferredBefore=$section['index'];
    }
    $staged=absint($_GET['staged']??0);
    $detail=$staged?hpmp_pubedit_stage_valid($id,$staged):null;
    $ready=hpmp_pubedit_ready($id);
    $published=absint($_GET['published_revision']??0);
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    // Private custom route must not inherit WordPress's catch-all 404 response.
    global $wp_query;
    if (is_object($wp_query))$wp_query->is_404=false;
    status_header(200);
    nocache_headers();header('X-Robots-Tag: noindex, nofollow, noarchive');
    if(function_exists('wp_enqueue_editor'))wp_enqueue_editor();
    ?><!doctype html><html <?php language_attributes();?>><head><meta charset="<?php bloginfo('charset');?>"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><title>Edit published release · <?php echo esc_html($p->post_title);?></title>
    <?php hmpd_print_style('hmpd-press-center', 'experience/press-center.css'); ?>
    <?php wp_enqueue_style('hmpd-published-editor', hmpd_asset_url('media/published-editor.css'), ['hmpd-press-center'], HMPD_VERSION); wp_enqueue_script('hmpd-published-editor', hmpd_asset_url('media/published-editor.js'), [], HMPD_VERSION, ['in_footer' => true]); ?>
    <?php wp_head();?></head><body class="hpmp-public-editor">
    <header class="hpmp-pubnav"><strong><?php echo esc_html(hmpd_brand()); ?> · PRIVATE PRESS DESK</strong><a href="<?php echo esc_url(home_url('/my-newsroom/article/'.$id.'/'));?>">Release review</a><a href="<?php echo esc_url(get_permalink($id));?>">Published article</a><a href="<?php echo esc_url(home_url('/my-newsroom/'));?>">My desk</a></header>
    <main class="hpmp-pubpage"><section class="hpmp-pubpanel"><p class="hpmp-pubmetadata">Published release #<?php echo (int)$id;?> · Editing a WordPress-native revision</p>
    <h1><?php echo esc_html($p->post_title);?></h1><p>The public URL, media and featured image remain fixed. Existing headline and summary are preserved unless the owner explicitly opts into changing them. Every change is staged and reviewed before publication.</p>
    <p class="hpmp-pubmetadata">Current version: <code><?php echo esc_html(substr(hash('sha256',$p->post_content),0,16));?></code></p></section>
    <?php if($published): ?><div class="hpmp-pubnotice hpmp-pubsuccess" role="status"><strong>Revision published.</strong> The change was applied to the live article and reapproved through the existing publishing ledger. <a href="<?php echo esc_url(get_permalink($id));?>">View published release</a>.</div><?php endif;?>
    <?php if(is_wp_error($ready)):?><div class="hpmp-pubnotice" role="alert"><?php echo esc_html($ready->get_error_message());?></div><?php endif;?>
    <?php if($staged): ?>
      <section class="hpmp-pubpanel"><h2>Review staged revision #<?php echo (int)$staged;?></h2>
      <?php if(is_wp_error($detail)):?><div class="hpmp-pubnotice" role="alert"><?php echo esc_html($detail->get_error_message());?></div>
      <?php else: [$rev,$orig,$meta]=$detail; ?>
      <p><?php echo esc_html($meta['note']);?></p><p class="hpmp-pubmetadata">Original SHA256 <?php echo esc_html($meta['old_content_sha256']);?> · Proposed SHA256 <?php echo esc_html($meta['candidate_content_sha256']);?></p>
      <p><strong>Proposed headline:</strong> <?php echo esc_html($rev->post_title);?></p><p><strong>Proposed summary:</strong> <?php echo esc_html($rev->post_excerpt);?></p>
      <h3>Heading order in proposed article</h3><ol><?php foreach(hpmp_pubedit_sections($rev->post_content) as $s):?><li><?php echo esc_html($s['title']);?></li><?php endforeach;?></ol>
      <?php if(($meta['mode']??'')==='html'):?><h3>Exact source comparison</h3><div class="hpmp-pubdiff"><?php echo wp_kses_post(hpmp_pubedit_diff($orig->post_content,$rev->post_content));?></div><?php endif;?>
      <h3>Rendered proposed article</h3><div class="hpmp-pubpreview"><?php echo wp_kses_post(apply_filters('the_content',$rev->post_content)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter ?></div>
      <?php $clientApproval=hpmp_pubedit_client_approval($id,$staged); ?>
      <?php if(!$clientApproval):?>
      <div class="hpmp-pubnotice" role="status"><strong>Awaiting client approval.</strong> The assigned client reviewer must approve this exact correction on their review page before it can be published. The live article is unchanged. Share: <a href="<?php echo esc_url(home_url('/review/'.$id.'/#hm-correction'));?>"><?php echo esc_html(home_url('/review/'.$id.'/'));?></a></div>
      <?php else:?>
      <div class="hpmp-pubnotice hpmp-pubsuccess" role="status"><strong>Client approved this correction</strong> on <?php echo esc_html((string)$clientApproval['approved_at']);?>.</div>
      <?php endif;?>
      <?php if(!is_wp_error($ready) && $clientApproval):?>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="hpmp_pubedit">
      <input type="hidden" name="release_id" value="<?php echo (int)$id;?>"><input type="hidden" name="revision_id" value="<?php echo (int)$staged;?>">
      <input type="hidden" name="hpmp_pubedit_op" value="publish"><input type="hidden" name="expected_candidate_sha256" value="<?php echo esc_attr($meta['candidate_content_sha256']);?>">
      <?php wp_nonce_field('hpmp_pubedit_'.$id,'hpmp_pubedit_nonce'); ?>
      <label><input type="checkbox" name="publisher_confirm" value="1" required> I reviewed the exact proposed article and authorize this published revision.</label>
      <div class="hpmp-pubcontrols"><button type="submit" class="hpmp-pubbutton">Publish reviewed revision</button><a href="<?php echo esc_url(hpmp_pubedit_url($id));?>">Back to editor</a></div></form>
      <?php endif;endif; ?></section>
    <?php else: ?>
      <section class="hpmp-pubpanel"><h2>Edit the article</h2>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="hpmp_pubedit"><input type="hidden" name="hpmp_pubedit_op" value="stage">
      <input type="hidden" name="release_id" value="<?php echo (int)$id;?>"><input type="hidden" name="expected_fingerprint" value="<?php echo esc_attr($fingerprint);?>"><input type="hidden" name="mode" value="html">
      <?php wp_nonce_field('hpmp_pubedit_'.$id,'hpmp_pubedit_nonce'); ?>
      <label for="hpmp-revised-content">Article body</label>
      <textarea id="hpmp-revised-content" name="revised_content" spellcheck="false"><?php echo esc_textarea((string)$p->post_content);?></textarea>
      <fieldset><legend>Headline and summary</legend><label><input type="checkbox" name="edit_identity" value="1" id="hpmp-edit-identity"> Also change the headline and summary</label>
      <div id="hpmp-identity-fields" hidden><label for="hpmp-revised-title">Headline (up to 120 characters)</label><input id="hpmp-revised-title" name="revised_title" maxlength="120" value="<?php echo esc_attr($p->post_title);?>">
      <label for="hpmp-revised-excerpt">Summary (up to 160 characters)</label><input id="hpmp-revised-excerpt" name="revised_excerpt" maxlength="160" value="<?php echo esc_attr($p->post_excerpt);?>"></div></fieldset>
      <p class="hpmp-pubmetadata">Nothing goes live until you review the preview and approve it.</p>
      <div class="hpmp-pubcontrols"><button class="hpmp-pubbutton hpmp-pubsecondary" type="submit" <?php disabled(is_wp_error($ready));?>>Preview changes</button></div>
      </form></section>
      <?php if(count($sections)>1): ?>
      <section class="hpmp-pubpanel"><details <?php echo $preferredFrom>=0?'open':''; ?>><summary><strong>Optional: reorder sections</strong></summary>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="hpmp_pubedit"><input type="hidden" name="hpmp_pubedit_op" value="stage">
      <input type="hidden" name="release_id" value="<?php echo (int)$id;?>"><input type="hidden" name="expected_fingerprint" value="<?php echo esc_attr($fingerprint);?>"><input type="hidden" name="mode" value="move">
      <?php wp_nonce_field('hpmp_pubedit_'.$id,'hpmp_pubedit_nonce'); ?>
      <label for="hpmp-move-from">Section to move</label><select name="move_from" id="hpmp-move-from">
      <?php foreach($sections as $s):?><option value="<?php echo (int)$s['index'];?>" <?php echo $preferredFrom===$s['index']?'selected':''; ?>><?php echo esc_html($s['title']);?></option><?php endforeach;?></select>
      <label for="hpmp-move-before">Place it immediately before</label><select name="move_before" id="hpmp-move-before">
      <?php foreach($sections as $s):?><option value="<?php echo (int)$s['index'];?>" <?php echo $preferredBefore===$s['index']?'selected':''; ?>><?php echo esc_html($s['title']);?></option><?php endforeach;?><option value="<?php echo count($sections);?>">End of article</option></select>
      <p class="hpmp-pubmetadata">The section moves with its wording, links and formatting unchanged.</p>
      <div class="hpmp-pubcontrols"><button class="hpmp-pubbutton hpmp-pubsecondary" type="submit" <?php disabled(is_wp_error($ready));?>>Preview new order</button></div>
      </form></details></section>
      <?php endif; ?>
    <?php endif; ?></main><?php wp_footer();?></body></html><?php exit;
}
add_action('template_redirect','hpmp_pubedit_page',-25000);
