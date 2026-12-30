<?php
if(!defined('ABSPATH'))exit;
/** Editorial readiness rows keyed by release ID; supplied by site profiles, part of the approval snapshot. */
function hmpd_newsroom_map(){$map=apply_filters('hmpd_newsroom_map',[]);return is_array($map)?$map:[];}
function hmpd_newsroom_readiness($id){
 $map=hmpd_newsroom_map();if(!isset($map[$id]))return [];$row=$map[$id];
 return ['story_id'=>$row['story_id'],'gate'=>get_post_meta($id,'_hmpd_editorial_gate',true) ?: $row['current_gate'],'verification_hold'=>metadata_exists('post',$id,'_hmpd_verification_hold')?(bool)get_post_meta($id,'_hmpd_verification_hold',true):$row['verification_hold'],'publication_hold'=>metadata_exists('post',$id,'_hmpd_publication_hold')?(bool)get_post_meta($id,'_hmpd_publication_hold',true):true];
}
function hmpd_newsroom_verification_hold($id){$r=hmpd_newsroom_readiness($id);return !empty($r['verification_hold']);}
function hmpd_newsroom_publication_hold($id){$r=hmpd_newsroom_readiness($id);return !empty($r['publication_hold']) || !empty($r['verification_hold']);}
function hmpd_newsroom_public_release($id){
 if(get_post_type($id)!=='hmpd_release'||get_post_status($id)!=='publish'||hmpd_review_purpose($id)!=='release'||hmpd_newsroom_publication_hold($id)||get_post_meta($id,'_hmpd_contained',true))return false;
 if(get_post_meta($id,'_hmpd_archival_immutable',true))return true;
 $p=get_post($id);$a=get_post_meta($id,'_hmpd_editorial_approval',true);
 return hmpd_review_approval_valid($id,hmpd_review_snapshot($id)) && is_array($a) && !empty($a['user_id']) && user_can((int)$a['user_id'],'publish_posts') && isset($a['content_sha256']) && hash_equals($a['content_sha256'],hash('sha256',$p->post_content));
}
function hmpd_newsroom_public_ids(){return array_values(array_filter(get_posts(['post_type'=>'hmpd_release','post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','orderby'=>'date','order'=>'DESC']), 'hmpd_newsroom_public_release'));}
// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a client newsroom lists only that room's releases
function hmpd_newsroom_query_args($limit=30,$term=0){$args=['post_type'=>'hmpd_release','post_status'=>'publish','post__in'=>hmpd_newsroom_public_ids() ?: [0],'posts_per_page'=>$limit,'orderby'=>['date'=>'DESC','ID'=>'DESC']];if($term)$args['tax_query']=[['taxonomy'=>'hmpd_client','field'=>'term_id','terms'=>[$term],'include_children'=>false]];return $args;}
function hmpd_newsroom_primary_term($id){$terms=wp_get_object_terms($id,'hmpd_client');return !is_wp_error($terms)&&$terms ? $terms[0] : null;}
function hmpd_newsroom_url($term){$url=get_term_link($term);return apply_filters('hmpd_newsroom_url',is_wp_error($url)?home_url('/'):$url,$term);}
function hmpd_newsroom_public_rooms(){
 $rooms=[];foreach(hmpd_newsroom_public_ids() as $id)foreach((array)wp_get_object_terms($id,'hmpd_client') as $term){if(!($term instanceof WP_Term))continue;$rooms[$term->term_id]['term']=$term;$rooms[$term->term_id]['count']=($rooms[$term->term_id]['count'] ?? 0)+1;}return $rooms;
}
function hmpd_newsroom_guard_publication($data,$arr){
 if(($data['post_type'] ?? '')==='hmpd_release' && !empty($arr['ID']) && in_array($data['post_status'],['publish','future'],true) && hmpd_newsroom_publication_hold((int)$arr['ID'])){
  $old=get_post_status((int)$arr['ID']);$data['post_status']=in_array($old,['draft','pending','private'],true)?$old:'pending';
 }return $data;
}
add_filter('wp_insert_post_data','hmpd_newsroom_guard_publication',35,2);
add_filter('rest_hmpd_release_query',function($args,$request){if(!current_user_can('edit_posts')){$args['post_status']='publish';$allowed=hmpd_newsroom_public_ids();$args['post__in']=!empty($args['post__in'])?array_values(array_intersect($args['post__in'],$allowed)):$allowed;if(!$args['post__in'])$args['post__in']=[0];}return $args;},10,2);
add_filter('rest_prepare_hmpd_release',function($response,$post){return !current_user_can('edit_posts')&&!hmpd_newsroom_public_release($post->ID)?new WP_Error('hm_not_public','This release is not publicly available.',['status'=>404]):$response;},10,2);
/** Feeds, search, date and author archives and theme loops never list a published but unapproved release. */
function hmpd_newsroom_hidden_ids(){
 static $hidden=null;if($hidden!==null)return $hidden;
 $hidden=[];
 $all=get_posts(['post_type'=>'hmpd_release','post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','hmpd_internal'=>true]);
 $public=array_flip(hmpd_newsroom_public_ids());
 foreach($all as $id)if(!isset($public[(int)$id]))$hidden[]=(int)$id;
 return $hidden;
}
add_action('pre_get_posts',function($q){
 static $busy=false;
 if($busy||is_admin()||!($q instanceof WP_Query)||$q->get('hmpd_internal')||current_user_can('edit_posts'))return;
 $types=(array)$q->get('post_type');
 if($types && !array_intersect($types,['hmpd_release','any']) && !$q->is_search())return;
 $busy=true;
 try{$hidden=hmpd_newsroom_hidden_ids();}finally{$busy=false;}
 if($hidden)$q->set('post__not_in',array_values(array_unique(array_merge(array_map('intval',(array)$q->get('post__not_in')),$hidden))));
},20);
add_filter('wp_sitemaps_posts_query_args',function($args,$type){if($type==='hmpd_release')$args['post__in']=hmpd_newsroom_public_ids() ?: [0];return $args;},10,2);
add_action('template_redirect',function(){if(is_tax('hmpd_client')){$q=new WP_Query(hmpd_newsroom_query_args(1,get_queried_object_id()));if(!$q->have_posts()){status_header(404);nocache_headers();wp_die('No approved public materials are available for this newsroom.','Newsroom unavailable',['response'=>404]);}}if(is_singular('hmpd_release') && get_post_status(get_queried_object_id())==='publish' && !hmpd_newsroom_public_release(get_queried_object_id())){status_header(404);nocache_headers();wp_die('This release is not publicly available.','Release unavailable',['response'=>404]);}},5);
function hmpd_newsroom_review_note($id){$r=hmpd_newsroom_readiness($id);if(!$r)return;echo '<p><strong>'.esc_html($r['story_id'].' · '.$r['gate']).'</strong><br>'.($r['verification_hold']?'Source verification is on hold. Feedback is welcome; version acceptance is disabled.':'Source review is recorded; editorial/client sign-off is still required.').'<br>Publication remains locked. Historical source appearance is not permission to publish here.</p>';if($date=get_post_meta($id,'_hmpd_event_date',true))echo '<p>Original event/source date: '.esc_html($date).' · A separate publication date must be approved before release.</p>';}
