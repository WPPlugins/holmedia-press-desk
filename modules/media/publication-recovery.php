<?php
/**
 * holPress publication reconciliation for the EXISTING Press Desk contracts.
 * No auto-publish, no approval bypass, no independent approval datastore.
 * A previously approved, published release may be restored only if its exact
 * editorial/media substance and prior native publisher receipt still agree.
 */
if (!defined('ABSPATH')) exit;

/** Bypass only this companion's metadata-read veto to inspect retained evidence.
 * A false approval from the regular getter is NOT proof that evidence is absent. */
function hpmp_recovery_retained_approval($id) {
    $previous = $GLOBALS['hpmp_internal_approval_read'] ?? null;
    $GLOBALS['hpmp_internal_approval_read'] = true;
    try { return get_post_meta((int)$id, '_hmpd_client_approval', true); }
    finally {
        if ($previous === null) unset($GLOBALS['hpmp_internal_approval_read']);
        else $GLOBALS['hpmp_internal_approval_read'] = $previous;
    }
}
function hpmp_recovery_snapshot_changes($approved, $current) {
    if (!is_array($approved) || !is_array($current)) return ['unknown'];
    $changes = [];
    foreach (array_unique(array_merge(array_keys($approved), array_keys($current))) as $key) {
        if (!array_key_exists($key,$approved) || !array_key_exists($key,$current) ||
            wp_json_encode($approved[$key],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)
              !== wp_json_encode($current[$key],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)) $changes[] = (string)$key;
    }
    return $changes;
}
/** Report the first reason an already signed release cannot be restored. */
function hpmp_recovery_diagnose($id) {
    $id=(int)$id;
    $out=['eligible'=>false,'normalize_runtime'=>false,'changes'=>[],
          'reason'=>'','previously_signed'=>false,'current_version'=>'',
          'previous_version'=>'','media_version'=>''];
    if (!$id || !function_exists('hpmp_core_ready') || !hpmp_core_ready($id) ||
        get_post_type($id)!=='hmpd_release') { $out['reason']='Not an editable Press Desk release.'; return $out; }
    if(get_post_status($id)==='publish') {
        $out['reason']='This release is already published. No recovery is needed.'; return $out;
    }
    if(get_post_status($id)!=='pending' || get_post_meta($id,'_hmpd_archival_immutable',true)) {
        $out['reason']='The current release is not an eligible Pending Review item.'; return $out;
    }
    $record=hpmp_recovery_retained_approval($id);
    if(!is_array($record) || empty($record['reviewer_id']) ||
        !is_array($record['snapshot']??null) ||
        !preg_match('/^[a-f0-9]{64}$/D',(string)($record['version_sha256']??''))) {
        $out['reason']='No complete retained client approval record was found. The release needs a new explicit review.';
        return $out;
    }
    $previous=(string)$record['version_sha256'];
    $out['previous_version']=$previous;
    $priorSnapshot=$record['snapshot'];
    if (!hash_equals($previous,hmpd_review_version($priorSnapshot))) {
        $out['reason']='The retained approval record does not verify against its own snapshot.'; return $out;
    }
    if (!hmpd_is_genuine_client_reviewer((int)$record['reviewer_id'],$id)) {
        $out['reason']='The recorded approval was not given by an assigned client reviewer, or that reviewer no longer has access. A new client review is required.'; return $out;
    }
    $current=hmpd_review_snapshot($id);
    $out['current_version']=hmpd_review_version($current);
    $out['media_version']=hpmp_effective_version($id);
    $out['changes']=hpmp_recovery_snapshot_changes($priorSnapshot,$current);
    $post=get_post($id);
    $native=get_post_meta($id,'_hmpd_editorial_approval',true);
    if (!$post instanceof WP_Post || !is_array($native) || empty($native['user_id']) ||
        !user_can((int)$native['user_id'],'publish_posts') ||
        !hash_equals((string)($native['content_sha256']??''),hash('sha256',(string)$post->post_content))) {
        $out['reason']='The prior native publisher sign-off is missing or no longer matches the saved release text. Existing approval cannot authorize this version.';
        return $out;
    }
    $out['previously_signed']=true;
    $substantive=array_values(array_diff($out['changes'],['editorial_readiness']));
    if($substantive) {
        $labels=['content'=>'release text','title'=>'headline','excerpt'=>'summary','assets'=>'image and file inventory',
            'clients'=>'client ownership','release_date'=>'release date','category'=>'release topic',
            'related_links'=>'source links','pdf'=>'PDF','event_date'=>'event date','purpose'=>'release purpose'];
        $names=array_map(static function($key)use($labels){return $labels[$key]??$key;},$substantive);
        $out['reason']='The saved approval predates changes to: '.implode(', ',$names).'. A new review is required for these substantive changes.';
        return $out;
    }
    $package=hpmp_package($id);
    $media=hpmp_snapshot($id);
    if(!hmpd_review_snapshot_complete($current) || !hmpd_review_asset_integrity($current) || !hpmp_integrity($media)) {
        $out['reason']='The current release or one of its protected assets fails integrity checks.'; return $out;
    }
    if ((function_exists('hmpd_newsroom_verification_hold') && hmpd_newsroom_verification_hold($id)) ||
        (function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($id))) {
        $out['reason']='An existing source or publication hold blocks recovery.'; return $out;
    }
    foreach((array)($package['selected_assets']??[]) as $item) {
        if(!is_array($item) || ($item['rights']??'pending')!=='confirmed') {
            $out['reason']='A selected image still lacks confirmed usage rights.'; return $out;
        }
    }
    foreach((array)($package['videos']??[]) as $item) {
        if(!is_array($item) || ($item['rights']??'pending')!=='confirmed') {
            $out['reason']='A selected video still lacks confirmed usage rights.'; return $out;
        }
    }
    if($package) {
        $binding=get_post_meta($id,'_hpmp_approval_binding',true);
        if(!is_array($binding) || !hash_equals((string)($binding['core_version']??''),$previous) ||
           (int)($binding['media_revision']??-1)!==(int)get_post_meta($id,'_hpmp_media_revision',true)) {
            $out['reason']='The approved media revision does not match the current package. Media requires a new review.';
            return $out;
        }
        $primary=(string)($package['primary_image_sha256']??'');
        if(function_exists('hpmp_mlib_sha_for_attachment') && $primary) {
            $featured=(int)get_post_thumbnail_id($id);
            if(!$featured || !hash_equals($primary,(string)hpmp_mlib_sha_for_attachment($id,$featured))) {
                $out['reason']='The WordPress featured image and approved release lead no longer match.';
                return $out;
            }
        }
    }
    // Only derived editorial_readiness may have drifted. All user-approved
    // fields, the exact native publisher text and media revision remain intact.
    $out['normalize_runtime']=count($out['changes'])===1 && $out['changes'][0]==='editorial_readiness';
    if(!$out['normalize_runtime'] && !hash_equals($out['current_version'],$previous)) {
        $out['reason']='The current saved review digest does not match the retained approval.';
        return $out;
    }
    if(!$out['normalize_runtime'] && !hmpd_review_approval_valid($id,$current)) {
        $out['reason']='The retained client approval fails the current canonical approval validator. It cannot be reused.';
        return $out;
    }
    $out['eligible']=true;
    $out['reason']=$out['normalize_runtime']
        ? 'Only the system-generated readiness state changed. The approved text, media, rights and native publisher receipt still match.'
        : 'The retained approval, approved media revision and prior native publisher sign-off still match exactly.';
    return $out;
}

/** Explicit recovery through the same approved Press Desk native publish handler. */
function hpmp_recovery_restore() {
    $id=absint($_POST['release_id']??0);
    if(!$id || !is_user_logged_in() || !current_user_can(HMPD_CAP_OPERATE) ||
       !current_user_can('publish_posts') || !hpmp_workflow_can_review($id))
        wp_die('Publisher authorization required.','Publication recovery',['response'=>403]);
    check_admin_referer('hpmp_recovery_restore_'.$id,'hpmp_recovery_nonce');
    if(sanitize_key(wp_unslash($_POST['restore_confirm']??''))!=='1')
        wp_die('You must explicitly confirm publication recovery.','Publication recovery',['response'=>400]);
    $expected=sanitize_text_field(wp_unslash((string)($_POST['expected_version']??'')));
    $expectedMedia=sanitize_text_field(wp_unslash((string)($_POST['expected_media_version']??'')));
    $d=hpmp_recovery_diagnose($id);
    if(!$d['eligible'] || !hash_equals((string)$d['current_version'],$expected) ||
        !hash_equals((string)$d['media_version'],$expectedMedia))
        wp_die('The release changed or is not eligible for exact-version recovery. No approval or publication was changed.','Recovery blocked',['response'=>409]);
    if($d['normalize_runtime']) {
        // Narrowly align only the derived readiness field, with an auditable
        // record. Never normalize changed copy, ownership, media, dates or rights.
        $before=hpmp_recovery_retained_approval($id);
        $priorBinding=get_post_meta($id,'_hpmp_approval_binding',true);
        $now=hmpd_review_snapshot($id);
        $normalized=$before;
        $normalized['version_sha256']=hmpd_review_version($now);
        $normalized['snapshot']=$now;
        $saved=update_post_meta($id,'_hmpd_client_approval',$normalized);
        $verified=$saved && hmpd_review_approval_valid($id,hmpd_review_snapshot($id));
        if(!$verified) {
            update_post_meta($id,'_hmpd_client_approval',$before);
            if(is_array($priorBinding)) update_post_meta($id,'_hpmp_approval_binding',$priorBinding);
            wp_die('Technical reconciliation did not verify. The original approval was retained and publication is blocked.','Recovery blocked',['response'=>409]);
        }
        try {
            hmpd_review_event($id,['type'=>'system_readiness_reconciliation',
                'version_sha256'=>$normalized['version_sha256'],
                'previous_version_sha256'=>$d['previous_version'],
                'publisher_id'=>get_current_user_id(),
                'note'=>'Reconciled editorial_readiness only; signed release text and media unchanged.']);
        } catch(Throwable $e) {
            update_post_meta($id,'_hmpd_client_approval',$before);
            if(is_array($priorBinding)) update_post_meta($id,'_hpmp_approval_binding',$priorBinding);
            wp_die('Recovery audit could not be saved. The original approval was restored and publication remains blocked.','Recovery blocked',['response'=>503]);
        }
    }
    // The existing handler will independently recheck nonce, rights, holds,
    // current version, and the canonical WordPress publisher checkbox.
    $_POST['publisher_confirm']='1';
    $_POST['expected_version']=hmpd_review_version(hmpd_review_snapshot($id));
    $_POST['expected_media_version']=hpmp_effective_version($id);
    $_POST['hpmp_publish_nonce']=wp_create_nonce('hpmp_publish_release_'.$id);
    hpmp_workflow_publish_release(); // exits with a verified redirect or error
}
add_action('admin_post_hpmp_recovery_restore','hpmp_recovery_restore');

/** Operator-facing diagnostics. Never display sensitive approval records. */
function hpmp_recovery_render($id) {
    if(!is_user_logged_in() || !current_user_can(HMPD_CAP_OPERATE) || !hpmp_workflow_can_review($id) ||
        get_post_status($id)!=='pending') return '';
    $d=hpmp_recovery_diagnose($id);
    if(!$d['previous_version']) return '';
    ob_start(); ?>
    <section class="hpmp-owner-approval hpmp-recovery" id="hpmp-publication-recovery" aria-label="Publication status recovery">
      <h3><?php echo $d['previously_signed']?'Previous publisher sign-off detected':'Previous release approval detected'; ?></h3>
      <p><?php echo esc_html($d['reason']); ?></p>
      <?php if($d['eligible']): ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="hpmp_recovery_restore">
          <input type="hidden" name="release_id" value="<?php echo (int)$id; ?>">
          <input type="hidden" name="expected_version" value="<?php echo esc_attr($d['current_version']); ?>">
          <input type="hidden" name="expected_media_version" value="<?php echo esc_attr($d['media_version']); ?>">
          <?php wp_nonce_field('hpmp_recovery_restore_'.$id,'hpmp_recovery_nonce'); ?>
          <label><input type="checkbox" required name="restore_confirm" value="1"> I confirm restoration of the previously approved release, with no substantive copy or media changes.</label>
          <button class="hpmp-button hpmp-button-primary" type="submit">Restore approved publication</button>
        </form>
      <?php else: ?>
        <p><strong>Publication cannot be restored using the old sign-off.</strong> Inspect the differences above. An authorized reviewer must approve any substantive changes.</p>
      <?php endif; ?>
    </section>
    <?php return ob_get_clean();
}

/** Preserve a read-only, source-backed reason if publication later reopens. */
add_action('transition_post_status', static function($next,$prior,$post){
    if($prior!=='publish' || $next!=='pending' || !$post instanceof WP_Post ||
       $post->post_type!=='hmpd_release' || !function_exists('hmpd_review_event'))return;
    try {
        $d=hpmp_recovery_diagnose((int)$post->ID);
        hmpd_review_event((int)$post->ID,[
            'type'=>'publication_reopened',
            'version_sha256'=>hmpd_review_version(hmpd_review_snapshot((int)$post->ID)),
            'previous_version_sha256'=>(string)$d['previous_version'],
            'reason'=>(string)$d['reason'],
            'note'=>'Published release returned to Pending Review. No automatic reapproval or republish.'
        ]);
    } catch(Throwable $e) {
        hmpd_log('Could not record publication transition for release '.(int)$post->ID);
    }
},90,3);
