<?php
/** Client workspace, organization access and editorial queue; public release cards. */
if (!defined('ABSPATH')) { exit; }

function hmcp_ready() {
    return hmpd_enabled()
        && function_exists('hmpd_newsroom_public_ids')
        && function_exists('hmpd_newsroom_public_release')
        && function_exists('hmpd_review_can_access');
}

function hmcp_public_releases($limit = -1) {
    if (!hmcp_ready()) { return []; }
    $ids = array_values(array_filter(array_map('intval', (array) hmpd_newsroom_public_ids())));
    if (!$ids) { return []; }
    $posts = get_posts([
        'post_type' => 'hmpd_release', 'post_status' => 'publish',
        'post__in' => $ids, 'numberposts' => $limit, 'orderby' => 'date',
        'order' => 'DESC', 'suppress_filters' => false,
    ]);
    return array_values(array_filter($posts, function ($post) {
        return hmpd_newsroom_public_release($post->ID);
    }));
}

function hmcp_release_date($id) {
    $date = (string) get_post_meta($id, '_hmpd_release_date', true);
    $time = $date ? strtotime($date) : false;
    return $time ? wp_date('M j, Y', $time) : get_the_date('M j, Y', $id);
}

function hmcp_release_card($post) {
    $id = (int) $post->ID;
    $url = get_permalink($id);
    $img = has_post_thumbnail($id) ? get_the_post_thumbnail($id, 'large', ['loading' => 'lazy', 'class' => 'hmcp-card-image']) : '';
    $terms = wp_get_object_terms($id, 'hmpd_client');
    $issuer = !is_wp_error($terms) && $terms ? $terms[0]->name : 'Press release';
    $out = '<article class="hmcp-news-card">';
    $out .= '<a class="hmcp-news-image" href="'.esc_url($url).'">';
    $out .= $img ? $img : '<img loading="lazy" class="hmcp-card-image" src="'.esc_url(hmcp_cover_url('source',$id)).'" alt="Illustrated cover; no publisher image supplied" width="800" height="500">';
    $out .= '</a><div class="hmcp-card-body">';
    $out .= '<div class="hmcp-card-meta">'.esc_html(hmcp_release_date($id)).' <span aria-hidden="true">·</span> '.esc_html($issuer).'</div>';
    $out .= '<h3><a href="'.esc_url($url).'">'.esc_html(get_the_title($id)).'</a></h3>';
    $out .= '<p>'.esc_html(wp_trim_words(wp_strip_all_tags(get_the_excerpt($id)), 26, '…')).'</p>';
    $out .= '<a class="hmcp-read" href="'.esc_url($url).'">Read the release <span aria-hidden="true">↗</span></a>';
    $out .= '</div></article>';
    return $out;
}

function hmcp_cover_url($kind, $index=0) {
    $names = ['research','beverage','interview','intelligence','innovation','media','editorial'];
    $name = $names[absint($index) % count($names)];
    if (in_array($kind,['digitalist','praxable','bevtrendy','natural-lifestyle','voxqi','editorial'],true)) $name=$kind;
    return hmpd_asset_url('experience/covers/'.$name.'.svg');
}

require_once __DIR__ . '/client-workspace.php';

add_action('template_redirect', 'hmcp_client_dashboard', -100);

// The original plugin redirects client reviewers to /review/ on login.
// The same protected review forms remain there, but the new unified dashboard
// should be the entry point after a successful client sign-in.
add_filter('login_redirect', function ($redirect, $requested, $user) {
    if (hmcp_ready() && $user instanceof WP_User && hmpd_user_can_review($user) && !user_can($user, HMPD_CAP_OPERATE)) {
        return home_url('/my-newsroom/');
    }
    return $redirect;
}, 50, 3);

add_action('template_redirect', function () {
    if (!hmcp_ready() || !is_user_logged_in() || current_user_can(HMPD_CAP_OPERATE) || !hmpd_user_can_review(get_current_user_id())) { return; }
    $path = hmpd_request_path();
    if ($path === 'review' && empty($_GET['hm_newsroom']) && hmpd_request_method() === 'GET') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
        wp_safe_redirect(home_url('/my-newsroom/'), 302); exit;
    }
}, -101);


require_once __DIR__ . '/org-access.php';
require_once __DIR__ . '/editorial-queue.php';
