<?php
/** Administrator-approved company memberships and access requests. No public roster. */
if (!defined('ABSPATH')) exit;

add_action('init',function(){
    if(!get_role('hmcp_org_editor')) add_role('hmcp_org_editor','Client Editor',[
      'read'=>true,'hmpd_review_client'=>true,'hmcp_edit_client'=>true
    ]);
    else { $role=get_role('hmcp_org_editor');
      if(!$role->has_cap('hmpd_review_client'))$role->add_cap('hmpd_review_client');
      if(!$role->has_cap('hmcp_edit_client'))$role->add_cap('hmcp_edit_client');
    }
},11);

const HMPD_ACCESS_PENDING_CAP = 250;
const HMPD_ACCESS_HOURLY_CAP = 20;
const HMPD_ACCESS_CLIENT_DAILY_CAP = 3;

/** Keyed hash of the requesting connection; raw addresses are never stored. */
function hmpd_access_client_key(): string {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ip = implode(':', array_slice(explode(':', (string) inet_ntop((string) inet_pton($ip))), 0, 4));
    }
    return hash_hmac('sha256', $ip, wp_salt('nonce'));
}

/** Empty string when a new request is allowed; otherwise the reason it is refused. */
function hmpd_access_request_limited(string $email): string {
    if (get_transient('hmpd_req_email_' . hash_hmac('sha256', strtolower($email), wp_salt('nonce')))) return 'A request for this email is already recorded.';
    if ((int) get_transient('hmpd_req_client_' . hmpd_access_client_key()) >= HMPD_ACCESS_CLIENT_DAILY_CAP) return 'Too many requests from this connection today.';
    if ((int) get_transient('hmpd_req_hour') >= HMPD_ACCESS_HOURLY_CAP) return 'Access requests are temporarily limited.';
    return '';
}

function hmpd_access_request_record(string $email): void {
    set_transient('hmpd_req_email_' . hash_hmac('sha256', strtolower($email), wp_salt('nonce')), 1, 12 * HOUR_IN_SECONDS);
    $client = 'hmpd_req_client_' . hmpd_access_client_key();
    set_transient($client, (int) get_transient($client) + 1, DAY_IN_SECONDS);
    set_transient('hmpd_req_hour', (int) get_transient('hmpd_req_hour') + 1, HOUR_IN_SECONDS);
}

/** Pending requests are never evicted; only already-handled history is trimmed. */
function hmpd_access_requests_trim(array $rows): array {
    $handled = array_keys(array_filter($rows, static fn($r) => !is_array($r) || ($r['status'] ?? '') !== 'pending'));
    while (count($rows) > HMPD_ACCESS_PENDING_CAP * 2 && $handled) unset($rows[array_shift($handled)]);
    return array_values($rows);
}

function hmcp_org_access_request_page() {
    if (!hmcp_ready()) return;
    $path=hmpd_request_path();
    if($path!=='client-access')return;
    nocache_headers();header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex,nofollow,noarchive');
    if(is_user_logged_in() && (hmpd_user_can_review(get_current_user_id()) || current_user_can(HMPD_CAP_OPERATE))){
      wp_safe_redirect(home_url('/my-newsroom/'));exit;
    }
    $message='';
    if(hmpd_request_method()==='POST'){
      check_admin_referer('hmcp_request_access','hmcp_request_nonce');
      if(!empty($_POST['company_website'])){wp_safe_redirect(home_url('/client-access/?requested=1'));exit;}
      $name=sanitize_text_field(wp_unslash($_POST['request_name'] ?? ''));
      $email=sanitize_email(wp_unslash($_POST['request_email'] ?? ''));
      $company=sanitize_text_field(wp_unslash($_POST['request_company'] ?? ''));
      if(!$name || !is_email($email) || !$company)wp_die('Please provide contact name, email and organization.','Access request',['response'=>400]);
      $busy=hmpd_access_request_limited($email);
      if($busy!=='')wp_die(esc_html($busy.' Please contact '.hmpd_contact_email().'.'),'Access request',['response'=>429]);
      $rows=(array)get_option('hmcp_access_requests',[]);
      $pending=array_values(array_filter($rows,static fn($r)=>is_array($r)&&($r['status']??'')==='pending'));
      if(count($pending)>=HMPD_ACCESS_PENDING_CAP)wp_die(esc_html('The access request queue is full. Please contact '.hmpd_contact_email().'.'),'Access request',['response'=>503]);
      $rows[]=['id'=>wp_generate_uuid4(),'name'=>$name,'email'=>$email,'company'=>$company,'created_at'=>gmdate('c'),'status'=>'pending'];
      $rows=hmpd_access_requests_trim($rows);
      update_option('hmcp_access_requests',$rows,false);
      hmpd_access_request_record($email);
      wp_safe_redirect(home_url('/client-access/?requested=1'));exit;
    }
    hmcp_workspace_page_top('Request private client access');
    if(!empty($_GET['requested'])){echo '<p>Your request has been recorded for human review. Nothing is activated automatically. Existing clients can also use password recovery on the WordPress login page.</p>';}
    else{echo '<p class="hmcp-lead">Each organization has a private subscription-based press desk. Request access for your own company; '.esc_html(hmpd_brand()).' verifies the organization and its authorized contacts before enabling any private materials.</p>';
    echo '<form method="post" class="hmcp-editor">';wp_nonce_field('hmcp_request_access','hmcp_request_nonce');
    echo '<label>Your name<input required name="request_name" maxlength="120"></label>';
    echo '<label>Work email<input required type="email" name="request_email" maxlength="180"></label>';
    echo '<label>Organization<input required name="request_company" maxlength="180"></label>';
    echo '<div class="hmcp-honeypot" aria-hidden="true"><label>Company website<input name="company_website" autocomplete="off" tabindex="-1"></label></div>';
    echo '<button type="submit" class="hmcp-button">Request organization access</button></form>';}
    hmcp_workspace_page_bottom();exit;
}
add_action('template_redirect','hmcp_org_access_request_page',-130);

// phpcs:disable WordPress.Security.NonceVerification.Missing -- called only from hmcp_org_admin_page() after check_admin_referer('hmcp_org_action')
function hmcp_org_membership_save() {
    if(!current_user_can(HMPD_CAP_OPERATE) || !current_user_can('create_users') || !current_user_can('promote_users'))
      return new WP_Error('forbidden','Administrator permission required.');
    $email=sanitize_email(wp_unslash($_POST['org_user_email'] ?? ''));
    $term_id=absint($_POST['org_term_id'] ?? 0);
    $kind=sanitize_key(wp_unslash($_POST['org_user_role'] ?? ''));
    $mode=sanitize_key(wp_unslash($_POST['org_membership_mode'] ?? 'replace'));
    if(!is_email($email) || !$term_id || !term_exists($term_id,'hmpd_client') || !in_array($kind,['reviewer','editor'],true))
      return new WP_Error('bad_input','Valid email, organization and role required.');
    $user=get_user_by('email',$email);
    if($user && user_can($user,HMPD_CAP_OPERATE))return new WP_Error('admin','Administrator memberships cannot be downgraded or replaced. They already have global access.');
    $created=false;
    if(!$user){
      $login='hm_contact_'.substr(hash('sha256',strtolower($email)),0,16);
      if(username_exists($login))return new WP_Error('name_collision','Reserved contact login already exists.');
      $id=wp_insert_user(['user_login'=>$login,'user_email'=>$email,'user_pass'=>wp_generate_password(48,true,true),
        'display_name'=>$email,'role'=>$kind==='editor'?'hmcp_org_editor':hmpd_reviewer_role()]);
      if(is_wp_error($id))return $id;
      $created=true;$user=get_user_by('id',(int)$id);
    }
    $role=$kind==='editor'?'hmcp_org_editor':hmpd_reviewer_role();
    if(!get_role($role))return new WP_Error('missing_role','Client role is unavailable.');
    $prev_roles=(array)$user->roles;$prev_scope=(array)get_user_meta($user->ID,'_hmpd_review_clients',true);
    $user->set_role($role);
    $next=$mode==='add'?$prev_scope:[];
    $next[]=$term_id;$next=array_values(array_unique(array_map('intval',$next)));
    update_user_meta($user->ID,'_hmpd_review_clients',$next);
    $check=get_user_by('id',$user->ID);
    if(!in_array($role,$check->roles,true) || !in_array($term_id,hmcp_workspace_term_ids($user->ID),true)){
      $user->set_role('');foreach($prev_roles as $r)if(get_role($r))$user->add_role($r);
      update_user_meta($user->ID,'_hmpd_review_clients',$prev_scope);
      return new WP_Error('verify_failed','Scope readback failed. Previous roles were restored.');
    }
    if($created)wp_new_user_notification($user->ID,null,'user');
    return 'Contact '.esc_html($email).' assigned as '.esc_html($kind).' to '.esc_html(get_term($term_id,'hmpd_client')->name).'. '.($created?'Account invitation requested through WordPress; delivery unverified.':'Existing account reused.');
}
function hmcp_org_create() {
    if(!current_user_can(HMPD_CAP_OPERATE)||!current_user_can('manage_categories'))return new WP_Error('forbidden','Administrator permission required.');
    $name=sanitize_text_field(wp_unslash($_POST['org_new_name']??''));
    $slug=sanitize_title($name);
    if(strlen($name)<2||strlen($name)>160||!$slug)return new WP_Error('bad_name','Use a valid organization name.');
    if(term_exists($slug,'hmpd_client'))return new WP_Error('exists','An organization with that slug already exists.');
    $result=wp_insert_term($name,'hmpd_client',['slug'=>$slug]);
    if(is_wp_error($result))return $result;
    update_term_meta((int)$result['term_id'],'_hmcp_account_status','pending');
    return 'Organization '.esc_html($name).' created with Pending access. Assign contacts and activate only after contract and identity verification.';
}
function hmcp_org_status_save() {
    if(!current_user_can(HMPD_CAP_OPERATE))return new WP_Error('forbidden','Administrator only.');
    $term_id=absint($_POST['org_term_id'] ?? 0);
    $status=sanitize_key(wp_unslash($_POST['org_status'] ?? ''));
    if(!$term_id||!term_exists($term_id,'hmpd_client')||!in_array($status,['active','grace','pending','paused'],true))return new WP_Error('bad_input','Invalid company or entitlement.');
    update_term_meta($term_id,'_hmcp_account_status',$status);
    return 'Organization '.esc_html(get_term($term_id,'hmpd_client')->name).' set to '.esc_html($status).'.';
}
// phpcs:enable WordPress.Security.NonceVerification.Missing
add_action('admin_menu',function(){if(current_user_can(HMPD_CAP_OPERATE))add_management_page('Organization Desks','Organization Desks',HMPD_CAP_OPERATE,'hmcp-organizations','hmcp_org_admin_page');});
function hmcp_org_admin_page() {
    if(!current_user_can(HMPD_CAP_OPERATE))wp_die('Administrator required.');
    $message=null;
    if(hmpd_request_method()==='POST' && isset($_POST['org_action'])){
      check_admin_referer('hmcp_org_action','hmcp_org_nonce');
      $action=sanitize_key(wp_unslash($_POST['org_action']));
      if($action==='membership')$message=hmcp_org_membership_save();
      elseif($action==='status')$message=hmcp_org_status_save();
      elseif($action==='create')$message=hmcp_org_create();
    }
    $terms=get_terms(['taxonomy'=>'hmpd_client','hide_empty'=>false]);
    echo '<div class="wrap"><h1>'.esc_html(hmpd_brand()).' · Organization desks</h1><p>Private organizations use individual WordPress contacts. Client memberships never make a public client list. New organizations are pending until explicitly activated.</p>';
    if(is_wp_error($message))echo '<div class="notice notice-error"><p>'.esc_html($message->get_error_message()).'</p></div>';
    elseif($message)echo '<div class="notice notice-success"><p>'.wp_kses_post($message).'</p></div>';
    echo '<h2>Create a new organization account</h2><p>Creates its private tenant identity; does not activate access, send invitations or publish any client directory entry.</p><form method="post">';
    wp_nonce_field('hmcp_org_action','hmcp_org_nonce');
    echo '<input type="hidden" name="org_action" value="create"><input type="text" name="org_new_name" placeholder="Organization name" required maxlength="160"> <button type="submit" class="button button-primary">Create pending organization</button></form>';
    echo '<h2>Organization access state</h2><table class="widefat striped"><tr><th>Organization</th><th>Term</th><th>Account</th><th>Change status</th></tr>';
    foreach($terms as $term) {
      $status=hmcp_workspace_account_status($term->term_id);
      echo '<tr><td>'.esc_html($term->name).'</td><td>'.(int)$term->term_id.'</td><td>'.esc_html(ucfirst($status)).'</td><td><form method="post">';wp_nonce_field('hmcp_org_action','hmcp_org_nonce');
      echo '<input type="hidden" name="org_action" value="status"><input type="hidden" name="org_term_id" value="'.(int)$term->term_id.'"><select name="org_status">';
      foreach(['pending','active','grace','paused'] as $s)echo '<option value="'.esc_attr($s).'" '.selected($status,$s,false).'>'.esc_html(ucfirst($s)).'</option>';
      echo '</select> <button class="button">Save</button></form></td></tr>';
    }echo '</table><h2>Add or update an authorized contact</h2><p>The contact receives access only to selected organizations. The editor role can save pre-publication copy. Reviewers can record feedback and approve versions; only desk operators can publish after all approval gates.</p>';
    echo '<form method="post" class="form-table">';wp_nonce_field('hmcp_org_action','hmcp_org_nonce');
    echo '<input type="hidden" name="org_action" value="membership"><p><label>Email <input type="email" name="org_user_email" required size="34"></label></p><p><label>Organization <select name="org_term_id">';
    foreach($terms as $term)echo '<option value="'.(int)$term->term_id.'">'.esc_html($term->name).'</option>';
    echo '</select></label></p><p><label>Role <select name="org_user_role"><option value="reviewer">Reviewer (feedback &amp; approval)</option><option value="editor">Editor (edit, feedback &amp; approval)</option></select></label></p>';
    echo '<p><label>Scope <select name="org_membership_mode"><option value="replace">Only selected organization</option><option value="add">Add this organization to existing access</option></select></label></p>';
    submit_button('Assign and verify contact');echo '</form>';
    $requests=(array)get_option('hmcp_access_requests',[]);
    echo '<h2>Signup requests (manual verification required)</h2>';
    if(!$requests)echo '<p>No requests recorded.</p>';
    else{echo '<table class="widefat striped"><tr><th>Date</th><th>Contact</th><th>Organization claimed</th><th>Status</th></tr>';
      foreach(array_reverse(array_slice($requests,-40)) as $request)echo '<tr><td>'.esc_html($request['created_at']).'</td><td>'.esc_html($request['name']).' · '.esc_html($request['email']).'</td><td>'.esc_html($request['company']).'</td><td>'.esc_html($request['status']).'</td></tr>';
      echo '</table>';
    }
    echo '<p><strong>Safety:</strong> verify contracts, identity and account status before assigning memberships. WordPress setup messages do not guarantee email delivery. Administrators retain full cross-company access.</p></div>';
}

// The underlying hmpd_client taxonomy is public for published issuer archives.
// Its unapproved tenant names must not become a public "customer directory"
// through the WordPress REST term collection or term ID lookups.
function hmcp_publicly_disclosable_term_ids() {
    if(!function_exists('hmpd_newsroom_public_rooms'))return [];
    return array_values(array_map('intval',array_keys((array)hmpd_newsroom_public_rooms())));
}
function hmcp_rest_visible_client_ids(){
    if(current_user_can(HMPD_CAP_OPERATE))return null; // Administrator may see all companies.
    $allowed=hmcp_publicly_disclosable_term_ids();
    if(is_user_logged_in() && hmpd_user_can_review(get_current_user_id())){
        foreach(hmcp_workspace_term_ids() as $id)if(hmcp_workspace_account_allowed($id))$allowed[]=$id;
    }
    return array_values(array_unique(array_map('intval',$allowed)));
}
add_filter('rest_hmpd_client_query',function($args){
    $allowed=hmcp_rest_visible_client_ids();
    if($allowed===null)return $args;
    $requested=isset($args['include'])?array_map('intval',(array)$args['include']):$allowed;
    $args['include']=array_values(array_intersect($requested,$allowed)) ?: [0];
    return $args;
},99);
add_filter('rest_prepare_hmpd_client',function($response,$term){
    $allowed=hmcp_rest_visible_client_ids();
    if($allowed!==null && !in_array((int)$term->term_id,$allowed,true))return new WP_Error('hmcp_private_account','Private client organizations are not listed.',['status'=>404]);
    return $response;
},99,2);
