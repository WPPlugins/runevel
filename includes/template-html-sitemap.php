<?php

if (!defined('ABSPATH')) {
    exit;
}

$runevel_sitemap_title = Runevel_Copy::text('seo.sitemap.page_title');
if (Runevel_Site::request_method() === 'HEAD') {
    return;
}
?>
<!doctype html>
<html lang="<?php echo esc_attr(str_replace('_', '-', Runevel_Copy::locale())); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <?php if (has_action('wp_head', '_block_template_viewport_meta_tag') === false) : ?>
        <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php endif; ?>
    <?php if (!current_theme_supports('title-tag') && has_action('wp_head', '_block_template_render_title_tag') === false) : ?>
        <title><?php echo esc_html($runevel_sitemap_title); ?></title>
    <?php endif; ?>
    <?php wp_head(); ?>
</head>
<body <?php body_class('runevel-html-sitemap'); ?>>
    <?php wp_body_open(); ?>
    <main class="wp-site-blocks">
        <header>
            <p><a href="<?php echo esc_url(home_url('/')); ?>"><?php echo esc_html(get_bloginfo('name')); ?></a></p>
            <h1><?php echo esc_html($runevel_sitemap_title); ?></h1>
        </header>
        <?php echo Runevel_SEO_Sitemap::standalone_navigation(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The sitemap renderer escapes its attributes and text. ?>
    </main>
    <?php wp_footer(); ?>
</body>
</html>
