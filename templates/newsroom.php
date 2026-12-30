<?php
if (!defined('ABSPATH')) exit;
$hmpd_view = hmpd_public_view();
$hmpd_name = (string) hmpd_setting('newsroom_name');
$hmpd_identity = hmpd_room_brand(hmpd_public_room());
$hmpd_org = $hmpd_identity['name'];
$hmpd_email = $hmpd_identity['email'];
$hmpd_logo = $hmpd_identity['logo'];
$hmpd_home = hmpd_newsroom_home_url();
$hmpd_archive = get_post_type_archive_link('hmpd_release') ?: $hmpd_home;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class('hm-public hmpd-newsroom'); ?>><?php wp_body_open(); ?>
<a class="hm-skip" href="#main"><?php esc_html_e('Skip to content', 'holmedia-press-desk'); ?></a>
<header class="hm-site-header"><a class="hm-wordmark" href="<?php echo esc_url($hmpd_home); ?>"><?php if ($hmpd_logo): ?><img src="<?php echo esc_url($hmpd_logo); ?>" alt="" width="36" height="36"><?php endif; ?><span><?php echo esc_html($hmpd_org); ?><span class="hm-wordmark-sub"><?php esc_html_e('NEWSROOM', 'holmedia-press-desk'); ?></span></span></a><nav aria-label="<?php esc_attr_e('Newsroom navigation', 'holmedia-press-desk'); ?>"><a href="<?php echo esc_url($hmpd_archive); ?>"><?php esc_html_e('News', 'holmedia-press-desk'); ?></a><?php if ($hmpd_email): ?><a href="<?php echo esc_url('mailto:' . $hmpd_email); ?>"><?php esc_html_e('Media contact', 'holmedia-press-desk'); ?></a><?php endif; ?></nav></header>
<main id="main" class="hm-shell">
<?php if ($hmpd_view === 'release'): while (have_posts()): the_post();
    $hmpd_id = get_the_ID();
    $hmpd_source = get_post_meta($hmpd_id, '_hmpd_source_url', true);
    $hmpd_date = get_post_meta($hmpd_id, '_hmpd_release_date', true) ?: get_the_date('Y-m-d');
    $hmpd_media = hmpd_public_media($hmpd_id);
    $hmpd_assets = $hmpd_media['assets'];
    $hmpd_pdf = $hmpd_media['pdf'];
    $hmpd_category = get_post_meta($hmpd_id, '_hmpd_product_category', true);
    $hmpd_room = hmpd_newsroom_primary_term($hmpd_id);
    $hmpd_room_name = $hmpd_room ? $hmpd_room->name : $hmpd_name;
    $hmpd_room_url = $hmpd_room ? hmpd_newsroom_url($hmpd_room) : $hmpd_archive;
    $hmpd_archive = (bool) get_post_meta($hmpd_id, '_hmpd_archival_immutable', true);
    $hmpd_public = hmpd_newsroom_public_release($hmpd_id) || current_user_can('edit_post', $hmpd_id); ?>
<a class="hm-back" href="<?php echo esc_url($hmpd_room_url); ?>">← <?php echo esc_html($hmpd_room_name); ?></a>
<?php if (!$hmpd_public): ?>
<article class="hm-article"><h1><?php esc_html_e('This release is not publicly available.', 'holmedia-press-desk'); ?></h1></article>
<?php else: ?>
<article class="hm-article"><header class="hm-release-header"><p class="hm-kicker"><?php echo esc_html($hmpd_room_name); ?> · <?php esc_html_e('PRESS RELEASE', 'holmedia-press-desk'); ?></p><h1><?php the_title(); ?></h1><p class="hm-release-meta"><time datetime="<?php echo esc_attr($hmpd_date); ?>"><?php echo esc_html(date_i18n('F j, Y', strtotime($hmpd_date))); ?></time><?php if ($hmpd_category): ?> · <?php echo esc_html($hmpd_category); ?><?php endif; ?></p><div class="hm-actions"><?php if ($hmpd_pdf): ?><a class="hm-button" href="<?php echo esc_url($hmpd_pdf); ?>" download><?php esc_html_e('Release PDF', 'holmedia-press-desk'); ?> <span aria-hidden="true">↓</span></a><?php endif; ?><?php if ($hmpd_assets): ?><a class="hm-button hm-button-secondary" href="#media-assets"><?php esc_html_e('Media assets', 'holmedia-press-desk'); ?> <span aria-hidden="true">↓</span></a><?php endif; ?><?php if ($hmpd_source): ?><a class="hm-distribution" href="<?php echo esc_url($hmpd_source); ?>" rel="noopener noreferrer" target="_blank"><?php echo $hmpd_archive ? esc_html__('Original distribution', 'holmedia-press-desk') : esc_html__('Source reference', 'holmedia-press-desk'); ?> ↗</a><?php endif; ?></div></header>
<?php if ($hmpd_email): ?><aside class="hm-journalist-tools"><p><strong><?php esc_html_e('Media contact:', 'holmedia-press-desk'); ?></strong> <a href="<?php echo esc_url('mailto:' . $hmpd_email); ?>"><?php echo esc_html($hmpd_email); ?></a></p></aside><?php endif; ?>
<div id="release-text" class="entry-content hm-release-copy"><?php echo wp_kses_post(apply_filters('the_content', get_the_content())); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter ?></div>
<?php if ($hmpd_assets): ?><section id="media-assets" class="hm-assets"><p class="hm-kicker"><?php esc_html_e('FOR EDITORIAL USE', 'holmedia-press-desk'); ?></p><h2><?php esc_html_e('Media assets', 'holmedia-press-desk'); ?></h2><div class="hm-asset-grid"><?php foreach ($hmpd_assets as $hmpd_asset): if (!is_array($hmpd_asset) || empty($hmpd_asset['url'])) continue; ?><figure><a href="<?php echo esc_url($hmpd_asset['url']); ?>" download><img loading="lazy" src="<?php echo esc_url($hmpd_asset['url']); ?>" alt="<?php echo esc_attr($hmpd_asset['caption'] ?? ''); ?>" width="<?php echo (int) ($hmpd_asset['width'] ?? 0); ?>" height="<?php echo (int) ($hmpd_asset['height'] ?? 0); ?>"></a><figcaption><p><?php echo esc_html($hmpd_asset['caption'] ?? ''); ?></p><?php if (!empty($hmpd_asset['width'])): ?><small><?php echo (int) $hmpd_asset['width']; ?> × <?php echo (int) $hmpd_asset['height']; ?> px<?php if (!empty($hmpd_asset['bytes'])): ?> · <?php echo esc_html(size_format((int) $hmpd_asset['bytes'])); ?><?php endif; ?></small><?php endif; ?><a class="hm-asset-download" href="<?php echo esc_url($hmpd_asset['url']); ?>" download><?php esc_html_e('Download', 'holmedia-press-desk'); ?> <?php echo esc_html($hmpd_asset['file'] ?? ''); ?> ↓</a><?php if (!empty($hmpd_asset['credit'])): ?><small><?php echo esc_html($hmpd_asset['credit']); ?></small><?php endif; ?></figcaption></figure><?php endforeach; ?></div></section><?php endif; ?>
</article>
<?php endif; endwhile;
else:
    $hmpd_term = $hmpd_view === 'client' ? get_queried_object() : null;
    $hmpd_is_home = $hmpd_view === 'home';
    $hmpd_q = new WP_Query(hmpd_newsroom_query_args($hmpd_is_home ? 6 : 100, $hmpd_term ? (int) $hmpd_term->term_id : 0)); ?>
<section class="hm-landing-hero"><p class="hm-kicker"><?php echo $hmpd_term ? esc_html__('NEWSROOM', 'holmedia-press-desk') : esc_html(strtoupper($hmpd_org)); ?></p><h1><?php echo esc_html($hmpd_term ? $hmpd_term->name : $hmpd_name); ?></h1><?php $hmpd_lead = $hmpd_term ? term_description($hmpd_term) : (string) hmpd_setting('description'); if ($hmpd_lead): ?><p><?php echo esc_html(wp_strip_all_tags($hmpd_lead)); ?></p><?php endif; ?><?php if ($hmpd_email): ?><div class="hm-actions"><a class="hm-text-link" href="<?php echo esc_url('mailto:' . $hmpd_email); ?>"><?php /* translators: %s: media contact email address */ printf(esc_html__('Media inquiries: %s', 'holmedia-press-desk'), esc_html($hmpd_email)); ?> ↗</a></div><?php endif; ?></section>
<?php if (!$hmpd_term): $hmpd_rooms = hmpd_newsroom_public_rooms(); if (count($hmpd_rooms) > 1): ?>
<section id="newsrooms" class="hm-newsrooms"><div class="hm-section-heading"><h2><?php esc_html_e('Newsrooms', 'holmedia-press-desk'); ?></h2></div><?php foreach ($hmpd_rooms as $hmpd_entry): $hmpd_client = $hmpd_entry['term']; ?><a class="hm-client-card" href="<?php echo esc_url(hmpd_newsroom_url($hmpd_client)); ?>"><div><p class="hm-kicker"><?php esc_html_e('NEWSROOM', 'holmedia-press-desk'); ?></p><h3><?php echo esc_html($hmpd_client->name); ?></h3><p><?php /* translators: %d: number of published announcements */ printf(esc_html(_n('%d published announcement', '%d published announcements', (int) $hmpd_entry['count'], 'holmedia-press-desk')), (int) $hmpd_entry['count']); ?></p></div><span class="hm-client-arrow" aria-hidden="true">↗</span></a><?php endforeach; ?></section>
<?php endif; endif; ?>
<section aria-labelledby="releases-heading"><div class="hm-section-heading"><h2 id="releases-heading"><?php echo $hmpd_is_home ? esc_html__('Latest announcements', 'holmedia-press-desk') : esc_html__('Press releases', 'holmedia-press-desk'); ?></h2><span><?php /* translators: %d: number of releases */ printf(esc_html(_n('%d release', '%d releases', (int) $hmpd_q->found_posts, 'holmedia-press-desk')), (int) $hmpd_q->found_posts); ?></span></div><div class="hm-release-list"><?php $hmpd_position = 0; while ($hmpd_q->have_posts()): $hmpd_q->the_post(); $hmpd_position++; $hmpd_date = get_post_meta(get_the_ID(), '_hmpd_release_date', true) ?: get_the_date('Y-m-d'); ?>
<article class="hm-release-card <?php echo $hmpd_position === 1 ? 'hm-latest' : ''; ?>"><div class="hm-card-date"><time datetime="<?php echo esc_attr($hmpd_date); ?>"><?php echo esc_html(date_i18n('M j, Y', strtotime($hmpd_date))); ?></time><span><?php echo esc_html(get_post_meta(get_the_ID(), '_hmpd_product_category', true)); ?></span></div><div><h3><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3><p><?php echo esc_html(get_the_excerpt()); ?></p><?php $hmpd_card_room = $hmpd_term ? null : hmpd_newsroom_primary_term(get_the_ID()); if ($hmpd_card_room): ?><p class="hm-newsroom-label"><a href="<?php echo esc_url(hmpd_newsroom_url($hmpd_card_room)); ?>"><?php echo esc_html($hmpd_card_room->name); ?></a></p><?php endif; ?><div class="hm-card-links"><a href="<?php the_permalink(); ?>"><?php esc_html_e('Full release', 'holmedia-press-desk'); ?> ↗</a></div></div></article>
<?php endwhile; wp_reset_postdata(); if (!$hmpd_position): ?><p><?php esc_html_e('No announcements have been published yet.', 'holmedia-press-desk'); ?></p><?php endif; ?></div><?php if ($hmpd_is_home && $hmpd_position): ?><p><a class="hm-text-link" href="<?php echo esc_url($hmpd_archive); ?>"><?php esc_html_e('Browse all announcements', 'holmedia-press-desk'); ?> ↗</a></p><?php endif; ?></section>
<?php endif; ?>
</main><footer class="hm-site-footer"><div><strong><?php echo esc_html($hmpd_identity['room'] ? $hmpd_org : $hmpd_name); ?></strong><?php if ($hmpd_email): ?><span class="hm-footer-note"><a href="<?php echo esc_url('mailto:' . $hmpd_email); ?>"><?php echo esc_html($hmpd_email); ?></a></span><?php endif; ?></div></footer><?php wp_footer(); ?></body></html>
