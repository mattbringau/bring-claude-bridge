<?php
/**
 * Plugin Name: Bring Claude Bridge
 * Description: Full SEO content pipeline. Allows Claude to research, write, optimise, and publish draft pages with keyword analysis, internal linking, metadata, and GSC data access.
 * Version: 2.1.0
 * Author: Bring Digital Performance
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ──────────────────────────────────────────────
// 1. REGISTER ALL REST API ROUTES
// ──────────────────────────────────────────────

add_action( 'rest_api_init', function () {

    $auth = 'bcb_authenticate';

    // Content
    register_rest_route( 'bring-claude/v1', '/page',        [ 'methods' => 'POST', 'callback' => 'bcb_create_page',       'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/page/(?P<id>\d+)', [ 'methods' => 'GET', 'callback' => 'bcb_get_page',       'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/drafts',      [ 'methods' => 'GET',  'callback' => 'bcb_list_drafts',        'permission_callback' => $auth ] );

    // Media
    register_rest_route( 'bring-claude/v1', '/media',       [ 'methods' => 'POST', 'callback' => 'bcb_upload_media',       'permission_callback' => $auth ] );

    // SEO Intelligence
    register_rest_route( 'bring-claude/v1', '/site-map',    [ 'methods' => 'GET',  'callback' => 'bcb_get_site_map',       'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/page-index',  [ 'methods' => 'GET',  'callback' => 'bcb_get_page_index',     'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/keywords',    [ 'methods' => 'GET',  'callback' => 'bcb_extract_keywords',   'permission_callback' => $auth ] );

    // GSC OAuth + Data
    register_rest_route( 'bring-claude/v1', '/gsc/auth',    [ 'methods' => 'GET',  'callback' => 'bcb_gsc_auth_url',       'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/gsc/callback',[ 'methods' => 'GET',  'callback' => 'bcb_gsc_callback',       'permission_callback' => '__return_true' ] );
    register_rest_route( 'bring-claude/v1', '/gsc/queries', [ 'methods' => 'POST', 'callback' => 'bcb_gsc_queries',        'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/gsc/pages',   [ 'methods' => 'POST', 'callback' => 'bcb_gsc_pages',          'permission_callback' => $auth ] );
    register_rest_route( 'bring-claude/v1', '/gsc/status',  [ 'methods' => 'GET',  'callback' => 'bcb_gsc_status',         'permission_callback' => $auth ] );

    // Health
    register_rest_route( 'bring-claude/v1', '/ping',        [ 'methods' => 'GET',  'callback' => fn() => new WP_REST_Response([ 'status' => 'ok', 'site' => get_bloginfo('name'), 'url' => get_site_url(), 'version' => '2.1.0' ], 200), 'permission_callback' => '__return_true' ] );

    // Claude API proxy — routes browser requests through WP server to avoid CORS
    register_rest_route( 'bring-claude/v1', '/claude',         [ 'methods' => 'POST', 'callback' => 'bcb_claude_proxy',         'permission_callback' => $auth ] );

    // Image generation via DALL-E, uploaded to WP media library
    register_rest_route( 'bring-claude/v1', '/generate-image', [ 'methods' => 'POST', 'callback' => 'bcb_generate_image',        'permission_callback' => $auth ] );

});

// ──────────────────────────────────────────────
// 2. AUTHENTICATION
// ──────────────────────────────────────────────

function bcb_authenticate( WP_REST_Request $request ) {
    $header = $request->get_header('X-Claude-Key');
    $stored = defined('BRING_CLAUDE_API_KEY') ? BRING_CLAUDE_API_KEY : get_option('bring_claude_api_key');
    if ( empty($stored) ) return new WP_Error('no_key', 'API key not configured.', ['status' => 500]);
    if ( ! hash_equals( (string)$stored, (string)$header ) ) return new WP_Error('forbidden', 'Invalid API key.', ['status' => 403]);
    return true;
}

// ──────────────────────────────────────────────
// CLAUDE API PROXY
// Routes Claude API calls through WP server to
// avoid browser CORS restrictions
// ──────────────────────────────────────────────

function bcb_claude_proxy( WP_REST_Request $request ) {
    $p      = $request->get_json_params();
    $prompt = sanitize_textarea_field( $p['prompt'] ?? '' );
    $system = sanitize_textarea_field( $p['system'] ?? '' );
    $tokens = intval( $p['max_tokens'] ?? 4000 );

    // Accept Anthropic key from request body (sent from browser tool) OR from WP settings
    $anthropic_key = sanitize_text_field( $p['anthropic_key'] ?? '' );
    if ( ! $anthropic_key ) {
        $anthropic_key = get_option('bcb_anthropic_key', '');
    }

    if ( ! $anthropic_key ) {
        return new WP_REST_Response([
            'success' => false,
            'error'   => 'Anthropic API key required. Add it in the pipeline tool setup panel or in Settings > Claude Bridge.',
        ], 400);
    }

    if ( ! $prompt ) return new WP_REST_Response([ 'success' => false, 'error' => 'No prompt provided.' ], 400);

    $body = [
        'model'      => 'claude-sonnet-4-20250514',
        'max_tokens' => min( $tokens, 8000 ),
        'messages'   => [ [ 'role' => 'user', 'content' => $prompt ] ],
    ];
    if ( $system ) $body['system'] = $system;

    $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
        'timeout' => 120,
        'headers' => [
            'x-api-key'         => $anthropic_key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ],
        'body' => wp_json_encode( $body ),
    ]);

    if ( is_wp_error($response) ) {
        return new WP_REST_Response([ 'success' => false, 'error' => $response->get_error_message() ], 500);
    }

    $data = json_decode( wp_remote_retrieve_body($response), true );

    if ( isset($data['error']) ) {
        return new WP_REST_Response([ 'success' => false, 'error' => $data['error']['message'] ?? 'Claude API error' ], 400);
    }

    // Strip markdown code fences that Claude sometimes wraps output in
    $raw_text = $data['content'][0]['text'] ?? '';
    $raw_text = preg_replace('/^```[a-z]*\n?/im', '', $raw_text);
    $raw_text = preg_replace('/\n?```$/m', '', $raw_text);
    $raw_text = trim($raw_text);

    return new WP_REST_Response([
        'success' => true,
        'text'    => $raw_text,
        'usage'   => $data['usage'] ?? [],
    ], 200);
}

// ──────────────────────────────────────────────
// IMAGE GENERATION VIA DALL-E
// Generates image, uploads to WP media library
// ──────────────────────────────────────────────

function bcb_generate_image( WP_REST_Request $request ) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $p       = $request->get_json_params();
    $prompt  = sanitize_textarea_field( $p['prompt'] ?? '' );
    $alt     = sanitize_text_field( $p['alt_text'] ?? '' );
    $section = sanitize_text_field( $p['section'] ?? 'image' );
    $width   = intval( $p['width'] ?? 1792 );
    $height  = intval( $p['height'] ?? 1024 );

    // Accept Anthropic key from request or from settings
    $anthropic_key = sanitize_text_field( $p['anthropic_key'] ?? get_option('bcb_anthropic_key','') );
    if ( ! $anthropic_key ) return new WP_REST_Response([ 'success' => false, 'error' => 'Anthropic API key required.' ], 400);
    if ( ! $prompt )         return new WP_REST_Response([ 'success' => false, 'error' => 'Prompt required.' ], 400);

    // Map dimensions to DALL-E 3 supported sizes
    $size = '1792x1024'; // default landscape
    if ( $width === $height )     $size = '1024x1024';
    if ( $height > $width )       $size = '1024x1792';
    if ( $width > $height * 1.2 ) $size = '1792x1024';

    $response = wp_remote_post( 'https://api.openai.com/v1/images/generations', [
        'timeout' => 90,
        'headers' => [
            'Authorization' => 'Bearer ' . get_option('bcb_openai_key',''),
            'Content-Type'  => 'application/json',
        ],
        'body' => wp_json_encode([
            'model'   => 'dall-e-3',
            'prompt'  => $prompt,
            'n'       => 1,
            'size'    => $size,
            'quality' => 'standard',
        ]),
    ]);

    // If no OpenAI key, fall back to a placeholder approach
    if ( is_wp_error($response) || empty(get_option('bcb_openai_key','')) ) {
        // Return a descriptive placeholder so pipeline can continue
        return new WP_REST_Response([
            'success'       => true,
            'url'           => '',
            'attachment_id' => 0,
            'html_tag'      => '<!-- IMAGE PLACEHOLDER: ' . esc_attr($alt) . ' — upload manually -->',
            'note'          => 'Add OpenAI API key in Settings > Claude Bridge to enable automatic image generation.',
        ], 200);
    }

    $body = json_decode( wp_remote_retrieve_body($response), true );
    if ( isset($body['error']) ) {
        return new WP_REST_Response([ 'success' => false, 'error' => $body['error']['message'] ?? 'DALL-E error' ], 400);
    }

    $image_url = $body['data'][0]['url'] ?? '';
    if ( ! $image_url ) return new WP_REST_Response([ 'success' => false, 'error' => 'No image URL returned.' ], 400);

    // Download and upload to WP media library
    $filename  = sanitize_file_name( strtolower(str_replace(' ','-',$section)) . '-' . time() . '.jpg' );
    $tmp       = download_url( $image_url );
    if ( is_wp_error($tmp) ) return new WP_REST_Response([ 'success' => false, 'error' => $tmp->get_error_message() ], 400);

    $file_array = [ 'name' => $filename, 'tmp_name' => $tmp ];
    $att_id     = media_handle_sideload( $file_array, 0, $alt );
    @unlink($tmp);

    if ( is_wp_error($att_id) ) return new WP_REST_Response([ 'success' => false, 'error' => $att_id->get_error_message() ], 400);
    if ( $alt ) update_post_meta( $att_id, '_wp_attachment_image_alt', $alt );

    $att_url  = wp_get_attachment_url($att_id);
    $html_tag = wp_get_attachment_image($att_id, 'large', false, ['alt' => $alt, 'style' => 'max-width:100%;height:auto;']);

    return new WP_REST_Response([
        'success'       => true,
        'attachment_id' => $att_id,
        'url'           => $att_url,
        'html_tag'      => $html_tag,
        'size'          => $size,
    ], 200);
}

// ──────────────────────────────────────────────
// 3. CREATE / UPDATE PAGE WITH FULL SEO
// ──────────────────────────────────────────────

function bcb_create_page( WP_REST_Request $request ) {
    $p = $request->get_json_params();

    $title          = sanitize_text_field( $p['title'] ?? 'Untitled Draft' );
    $content        = wp_kses_post( $p['content'] ?? '' );
    $type           = in_array( $p['type'] ?? 'page', ['page','post'], true ) ? $p['type'] : 'page';
    $slug           = sanitize_title( $p['slug'] ?? '' );
    $parent         = intval( $p['parent_id'] ?? 0 );
    $post_id        = intval( $p['post_id'] ?? 0 );
    $excerpt        = sanitize_textarea_field( $p['excerpt'] ?? '' );

    // Schema markup (JSON-LD passed as string)
    $schema         = $p['schema_json_ld'] ?? '';

    // Inject schema into content if provided
    if ( $schema ) {
        $content .= "\n\n<!-- Bring SEO Schema -->\n<script type=\"application/ld+json\">\n" . wp_slash( $schema ) . "\n</script>";
    }

    $post_data = [
        'post_title'   => $title,
        'post_content' => $content,
        'post_excerpt' => $excerpt,
        'post_status'  => 'draft',
        'post_type'    => $type,
        'post_name'    => $slug,
        'post_parent'  => $parent,
    ];

    if ( $post_id > 0 ) {
        $post_data['ID'] = $post_id;
        $result = wp_update_post( $post_data, true );
        $action = 'updated';
    } else {
        $result = wp_insert_post( $post_data, true );
        $action = 'created';
    }

    if ( is_wp_error($result) ) return new WP_REST_Response([ 'success' => false, 'error' => $result->get_error_message() ], 400);

    // Featured image
    if ( ! empty($p['featured_media_id']) ) set_post_thumbnail( $result, intval($p['featured_media_id']) );

    // SEO metadata - Yoast
    if ( ! empty($p['meta_title']) ) {
        update_post_meta( $result, '_yoast_wpseo_title', sanitize_text_field($p['meta_title']) );
        update_post_meta( $result, 'rank_math_title',    sanitize_text_field($p['meta_title']) );
    }
    if ( ! empty($p['meta_description']) ) {
        update_post_meta( $result, '_yoast_wpseo_metadesc',  sanitize_textarea_field($p['meta_description']) );
        update_post_meta( $result, 'rank_math_description',  sanitize_textarea_field($p['meta_description']) );
    }
    if ( ! empty($p['focus_keyword']) ) {
        update_post_meta( $result, '_yoast_wpseo_focuskw',   sanitize_text_field($p['focus_keyword']) );
        update_post_meta( $result, 'rank_math_focus_keyword',sanitize_text_field($p['focus_keyword']) );
    }

    // Open Graph overrides
    if ( ! empty($p['og_title']) )       update_post_meta( $result, '_yoast_wpseo_opengraph-title',       sanitize_text_field($p['og_title']) );
    if ( ! empty($p['og_description']) ) update_post_meta( $result, '_yoast_wpseo_opengraph-description',  sanitize_textarea_field($p['og_description']) );

    // Canonical URL override
    if ( ! empty($p['canonical_url']) )  update_post_meta( $result, '_yoast_wpseo_canonical', esc_url_raw($p['canonical_url']) );

    // Store keyword research data as meta for reference
    if ( ! empty($p['keyword_data']) )   update_post_meta( $result, '_bcb_keyword_data', $p['keyword_data'] );
    if ( ! empty($p['content_brief']) )  update_post_meta( $result, '_bcb_content_brief', sanitize_textarea_field($p['content_brief']) );

    return new WP_REST_Response([
        'success'  => true,
        'action'   => $action,
        'post_id'  => $result,
        'edit_url' => get_edit_post_link( $result, 'raw' ),
        'preview'  => get_preview_post_link( $result ),
        'slug'     => get_post_field( 'post_name', $result ),
    ], 200);
}

// ──────────────────────────────────────────────
// 4. GET SINGLE PAGE (for content audit)
// ──────────────────────────────────────────────

function bcb_get_page( WP_REST_Request $request ) {
    $id   = intval( $request->get_param('id') );
    $post = get_post($id);
    if ( ! $post ) return new WP_REST_Response([ 'success' => false, 'error' => 'Post not found.' ], 404);

    return new WP_REST_Response([
        'success'          => true,
        'post_id'          => $id,
        'title'            => $post->post_title,
        'content'          => $post->post_content,
        'excerpt'          => $post->post_excerpt,
        'status'           => $post->post_status,
        'slug'             => $post->post_name,
        'type'             => $post->post_type,
        'url'              => get_permalink($id),
        'meta_title'       => get_post_meta($id, '_yoast_wpseo_title', true) ?: get_post_meta($id, 'rank_math_title', true),
        'meta_description' => get_post_meta($id, '_yoast_wpseo_metadesc', true) ?: get_post_meta($id, 'rank_math_description', true),
        'focus_keyword'    => get_post_meta($id, '_yoast_wpseo_focuskw', true) ?: get_post_meta($id, 'rank_math_focus_keyword', true),
        'word_count'       => str_word_count( wp_strip_all_tags($post->post_content) ),
        'edit_url'         => get_edit_post_link($id, 'raw'),
        'modified'         => $post->post_modified,
    ], 200);
}

// ──────────────────────────────────────────────
// 5. LIST DRAFTS
// ──────────────────────────────────────────────

function bcb_list_drafts( WP_REST_Request $request ) {
    $type  = $request->get_param('type') ?? 'any';
    $posts = get_posts([
        'post_status'    => 'draft',
        'post_type'      => in_array($type, ['page','post','any'], true) ? $type : 'any',
        'posts_per_page' => 30,
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ]);
    return new WP_REST_Response([
        'success' => true,
        'drafts'  => array_map( fn($p) => [
            'post_id'  => $p->ID,
            'title'    => $p->post_title,
            'type'     => $p->post_type,
            'modified' => $p->post_modified,
            'edit_url' => get_edit_post_link($p->ID, 'raw'),
            'preview'  => get_preview_post_link($p->ID),
        ], $posts )
    ], 200);
}

// ──────────────────────────────────────────────
// 6. MEDIA UPLOAD
// ──────────────────────────────────────────────

function bcb_upload_media( WP_REST_Request $request ) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $p        = $request->get_json_params();
    $alt      = sanitize_text_field( $p['alt_text'] ?? '' );
    $filename = sanitize_file_name( $p['filename'] ?? 'bring-image.jpg' );
    $caption  = sanitize_text_field( $p['caption'] ?? '' );

    if ( ! empty($p['image_url']) ) {
        $tmp  = download_url( esc_url_raw($p['image_url']) );
        if ( is_wp_error($tmp) ) return new WP_REST_Response([ 'success' => false, 'error' => $tmp->get_error_message() ], 400);
        $file_array = [ 'name' => $filename, 'tmp_name' => $tmp ];
        $attachment_id = media_handle_sideload( $file_array, 0, $caption );
        @unlink($tmp);

    } elseif ( ! empty($p['image_base64']) ) {
        $data   = base64_decode( $p['image_base64'] );
        $upload = wp_upload_bits( $filename, null, $data );
        if ( $upload['error'] ) return new WP_REST_Response([ 'success' => false, 'error' => $upload['error'] ], 400);
        $wp_filetype   = wp_check_filetype($filename);
        $attachment    = [ 'post_mime_type' => $wp_filetype['type'], 'post_title' => preg_replace('/\.[^.]+$/', '', $filename), 'post_content' => '', 'post_status' => 'inherit', 'post_excerpt' => $caption ];
        $attachment_id = wp_insert_attachment( $attachment, $upload['file'] );
        $attach_data   = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
        wp_update_attachment_metadata( $attachment_id, $attach_data );
    } else {
        return new WP_REST_Response([ 'success' => false, 'error' => 'Provide image_url or image_base64.' ], 400);
    }

    if ( is_wp_error($attachment_id) ) return new WP_REST_Response([ 'success' => false, 'error' => $attachment_id->get_error_message() ], 400);
    if ( $alt ) update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );

    return new WP_REST_Response([
        'success'       => true,
        'attachment_id' => $attachment_id,
        'url'           => wp_get_attachment_url($attachment_id),
        'full'          => wp_get_attachment_image_url($attachment_id, 'full'),
        'large'         => wp_get_attachment_image_url($attachment_id, 'large'),
        'thumbnail'     => wp_get_attachment_image_url($attachment_id, 'thumbnail'),
        'html_tag'      => wp_get_attachment_image($attachment_id, 'large', false, ['alt' => $alt]),
    ], 200);
}

// ──────────────────────────────────────────────
// 7. SITE MAP (all published pages + posts)
// ──────────────────────────────────────────────

function bcb_get_site_map( WP_REST_Request $request ) {
    $posts = get_posts([
        'post_status'    => ['publish', 'draft'],
        'post_type'      => ['page', 'post'],
        'posts_per_page' => 200,
        'orderby'        => 'post_type',
        'order'          => 'ASC',
    ]);

    return new WP_REST_Response([
        'success' => true,
        'total'   => count($posts),
        'pages'   => array_map( fn($p) => [
            'post_id'          => $p->ID,
            'title'            => $p->post_title,
            'slug'             => $p->post_name,
            'type'             => $p->post_type,
            'status'           => $p->post_status,
            'url'              => get_permalink($p->ID),
            'parent_id'        => $p->post_parent,
            'focus_keyword'    => get_post_meta($p->ID, '_yoast_wpseo_focuskw', true) ?: get_post_meta($p->ID, 'rank_math_focus_keyword', true),
            'meta_title'       => get_post_meta($p->ID, '_yoast_wpseo_title', true) ?: get_post_meta($p->ID, 'rank_math_title', true),
            'meta_description' => get_post_meta($p->ID, '_yoast_wpseo_metadesc', true) ?: '',
            'word_count'       => str_word_count( wp_strip_all_tags($p->post_content) ),
            'modified'         => $p->post_modified,
        ], $posts )
    ], 200);
}

// ──────────────────────────────────────────────
// 8. PAGE INDEX (slugs + titles only, for internal linking)
// ──────────────────────────────────────────────

function bcb_get_page_index( WP_REST_Request $request ) {
    $posts = get_posts([
        'post_status'    => 'publish',
        'post_type'      => ['page', 'post'],
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ]);

    $index = [];
    foreach ( $posts as $id ) {
        $index[] = [
            'post_id' => $id,
            'title'   => get_the_title($id),
            'url'     => get_permalink($id),
            'slug'    => get_post_field('post_name', $id),
            'type'    => get_post_type($id),
        ];
    }

    return new WP_REST_Response([ 'success' => true, 'pages' => $index ], 200);
}

// ──────────────────────────────────────────────
// 9. KEYWORD EXTRACTION (from existing content)
// ──────────────────────────────────────────────

function bcb_extract_keywords( WP_REST_Request $request ) {
    $post_id = intval( $request->get_param('post_id') );
    if ( ! $post_id ) {
        // Return all focus keywords across site
        $posts = get_posts([ 'post_status' => 'publish', 'post_type' => ['page','post'], 'posts_per_page' => -1 ]);
        $kws   = [];
        foreach ( $posts as $p ) {
            $kw = get_post_meta($p->ID, '_yoast_wpseo_focuskw', true) ?: get_post_meta($p->ID, 'rank_math_focus_keyword', true);
            if ( $kw ) $kws[] = [ 'post_id' => $p->ID, 'title' => $p->post_title, 'url' => get_permalink($p->ID), 'keyword' => $kw ];
        }
        return new WP_REST_Response([ 'success' => true, 'keywords' => $kws ], 200);
    }

    $post = get_post($post_id);
    if ( ! $post ) return new WP_REST_Response([ 'success' => false, 'error' => 'Post not found.' ], 404);

    $text  = wp_strip_all_tags($post->post_content);
    $words = preg_split('/\s+/', strtolower($text));
    $stop  = ['the','a','an','and','or','but','in','on','at','to','for','of','with','is','are','was','were','be','been','have','has','had','it','its','this','that','by','from','as','not','they','their','we','our','you','your','i','my','he','she','his','her'];
    $freq  = array_count_values( array_diff($words, $stop) );
    arsort($freq);
    $top   = array_slice($freq, 0, 30, true);

    return new WP_REST_Response([
        'success'        => true,
        'post_id'        => $post_id,
        'title'          => $post->post_title,
        'word_count'     => count($words),
        'top_terms'      => $top,
        'focus_keyword'  => get_post_meta($post_id, '_yoast_wpseo_focuskw', true) ?: get_post_meta($post_id, 'rank_math_focus_keyword', true),
    ], 200);
}

// ──────────────────────────────────────────────
// 10. GOOGLE SEARCH CONSOLE - OAuth
// ──────────────────────────────────────────────

function bcb_gsc_get_client_id()     { return get_option('bcb_gsc_client_id', ''); }
function bcb_gsc_get_client_secret() { return get_option('bcb_gsc_client_secret', ''); }
function bcb_gsc_redirect_uri()      { return get_rest_url(null, 'bring-claude/v1/gsc/callback'); }

function bcb_gsc_auth_url( WP_REST_Request $request ) {
    $client_id = bcb_gsc_get_client_id();
    if ( ! $client_id ) return new WP_REST_Response([ 'success' => false, 'error' => 'GSC Client ID not configured. Add it in Settings > Claude Bridge.' ], 400);

    // Use a stored random token instead of a nonce — nonces fail on WP Engine due to page caching
    $state_token = bin2hex( random_bytes(16) );
    update_option( 'bcb_gsc_oauth_state', $state_token );
    update_option( 'bcb_gsc_oauth_state_expiry', time() + 600 ); // 10 minute window

    $params = http_build_query([
        'client_id'     => $client_id,
        'redirect_uri'  => bcb_gsc_redirect_uri(),
        'response_type' => 'code',
        'scope'         => 'https://www.googleapis.com/auth/webmasters.readonly',
        'access_type'   => 'offline',
        'prompt'        => 'consent',
        'state'         => $state_token,
    ]);

    return new WP_REST_Response([
        'success'  => true,
        'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . $params,
        'message'  => 'Open auth_url in your browser to authorise GSC access.',
    ], 200);
}

function bcb_gsc_callback( WP_REST_Request $request ) {
    $code         = sanitize_text_field( $request->get_param('code') ?? '' );
    $state        = sanitize_text_field( $request->get_param('state') ?? '' );
    $stored_state = get_option('bcb_gsc_oauth_state', '');
    $state_expiry = intval( get_option('bcb_gsc_oauth_state_expiry', 0) );

    // Validate stored state token (cache-safe, no nonce required)
    if ( empty($stored_state) || ! hash_equals($stored_state, $state) || time() > $state_expiry ) {
        wp_die('Invalid or expired state parameter. Please try again from the plugin settings. (Error: state mismatch)');
    }

    // Clear the used state token
    delete_option('bcb_gsc_oauth_state');
    delete_option('bcb_gsc_oauth_state_expiry');

    $response = wp_remote_post('https://oauth2.googleapis.com/token', [
        'body' => [
            'code'          => $code,
            'client_id'     => bcb_gsc_get_client_id(),
            'client_secret' => bcb_gsc_get_client_secret(),
            'redirect_uri'  => bcb_gsc_redirect_uri(),
            'grant_type'    => 'authorization_code',
        ]
    ]);

    if ( is_wp_error($response) ) wp_die('OAuth error: ' . $response->get_error_message());

    $tokens = json_decode( wp_remote_retrieve_body($response), true );
    if ( empty($tokens['access_token']) ) wp_die('No access token received. Check your OAuth credentials.');

    update_option( 'bcb_gsc_access_token',  $tokens['access_token'] );
    update_option( 'bcb_gsc_token_expiry',  time() + intval($tokens['expires_in'] ?? 3600) );
    if ( ! empty($tokens['refresh_token']) ) update_option( 'bcb_gsc_refresh_token', $tokens['refresh_token'] );

    wp_redirect( admin_url('options-general.php?page=bring-claude-bridge&gsc=connected') );
    exit;
}

function bcb_gsc_get_valid_token() {
    $expiry = intval( get_option('bcb_gsc_token_expiry', 0) );
    $token  = get_option('bcb_gsc_access_token', '');

    if ( $token && time() < ($expiry - 60) ) return $token;

    // Attempt refresh
    $refresh = get_option('bcb_gsc_refresh_token', '');
    if ( ! $refresh ) return null;

    $response = wp_remote_post('https://oauth2.googleapis.com/token', [
        'body' => [
            'refresh_token' => $refresh,
            'client_id'     => bcb_gsc_get_client_id(),
            'client_secret' => bcb_gsc_get_client_secret(),
            'grant_type'    => 'refresh_token',
        ]
    ]);

    if ( is_wp_error($response) ) return null;

    $tokens = json_decode( wp_remote_retrieve_body($response), true );
    if ( empty($tokens['access_token']) ) return null;

    update_option( 'bcb_gsc_access_token', $tokens['access_token'] );
    update_option( 'bcb_gsc_token_expiry', time() + intval($tokens['expires_in'] ?? 3600) );

    return $tokens['access_token'];
}

function bcb_gsc_status( WP_REST_Request $request ) {
    $token     = bcb_gsc_get_valid_token();
    $connected = (bool) $token;
    $property  = get_option('bcb_gsc_property', '');

    return new WP_REST_Response([
        'success'        => true,
        'connected'      => $connected,
        'property'       => $property,
        'client_id_set'  => (bool) bcb_gsc_get_client_id(),
        'refresh_stored' => (bool) get_option('bcb_gsc_refresh_token'),
    ], 200);
}

function bcb_gsc_api_request( $endpoint, $body = null ) {
    $token = bcb_gsc_get_valid_token();
    if ( ! $token ) return new WP_Error('no_token', 'GSC not authorised. Run /gsc/auth first.');

    $args = [
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        ],
        'timeout' => 30,
    ];

    if ( $body ) {
        $args['method'] = 'POST';
        $args['body']   = wp_json_encode($body);
        $response = wp_remote_post($endpoint, $args);
    } else {
        $response = wp_remote_get($endpoint, $args);
    }

    if ( is_wp_error($response) ) return $response;
    return json_decode( wp_remote_retrieve_body($response), true );
}

// ──────────────────────────────────────────────
// 11. GSC - SEARCH QUERIES
// ──────────────────────────────────────────────

function bcb_gsc_queries( WP_REST_Request $request ) {
    $p        = $request->get_json_params();
    $property = sanitize_text_field( $p['property'] ?? get_option('bcb_gsc_property', get_site_url()) );
    $start    = sanitize_text_field( $p['start_date'] ?? date('Y-m-d', strtotime('-90 days')) );
    $end      = sanitize_text_field( $p['end_date']   ?? date('Y-m-d', strtotime('-3 days')) );
    $rows     = intval( $p['row_limit'] ?? 100 );
    $page_url = sanitize_text_field( $p['page_url'] ?? '' );

    $body = [
        'startDate'  => $start,
        'endDate'    => $end,
        'dimensions' => ['query'],
        'rowLimit'   => min($rows, 1000),
        'dataState'  => 'all',
    ];

    // Filter to a specific page if provided
    if ( $page_url ) {
        $body['dimensionFilterGroups'] = [[
            'filters' => [[
                'dimension'  => 'page',
                'operator'   => 'equals',
                'expression' => $page_url,
            ]]
        ]];
    }

    $url  = 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query';
    $data = bcb_gsc_api_request($url, $body);

    if ( is_wp_error($data) ) return new WP_REST_Response([ 'success' => false, 'error' => $data->get_error_message() ], 500);
    if ( isset($data['error']) ) return new WP_REST_Response([ 'success' => false, 'error' => $data['error']['message'] ?? 'GSC API error' ], 400);

    $rows_data = $data['rows'] ?? [];
    usort( $rows_data, fn($a,$b) => $b['impressions'] <=> $a['impressions'] );

    return new WP_REST_Response([
        'success'     => true,
        'property'    => $property,
        'date_range'  => [ 'start' => $start, 'end' => $end ],
        'total_rows'  => count($rows_data),
        'queries'     => array_map( fn($r) => [
            'query'       => $r['keys'][0] ?? '',
            'clicks'      => $r['clicks'] ?? 0,
            'impressions' => $r['impressions'] ?? 0,
            'ctr'         => round(($r['ctr'] ?? 0) * 100, 2),
            'position'    => round($r['position'] ?? 0, 1),
        ], $rows_data )
    ], 200);
}

// ──────────────────────────────────────────────
// 12. GSC - TOP PAGES
// ──────────────────────────────────────────────

function bcb_gsc_pages( WP_REST_Request $request ) {
    $p        = $request->get_json_params();
    $property = sanitize_text_field( $p['property'] ?? get_option('bcb_gsc_property', get_site_url()) );
    $start    = sanitize_text_field( $p['start_date'] ?? date('Y-m-d', strtotime('-90 days')) );
    $end      = sanitize_text_field( $p['end_date']   ?? date('Y-m-d', strtotime('-3 days')) );
    $rows     = intval( $p['row_limit'] ?? 50 );

    $body = [
        'startDate'  => $start,
        'endDate'    => $end,
        'dimensions' => ['page'],
        'rowLimit'   => min($rows, 1000),
        'dataState'  => 'all',
    ];

    $url  = 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . urlencode($property) . '/searchAnalytics/query';
    $data = bcb_gsc_api_request($url, $body);

    if ( is_wp_error($data) ) return new WP_REST_Response([ 'success' => false, 'error' => $data->get_error_message() ], 500);
    if ( isset($data['error']) ) return new WP_REST_Response([ 'success' => false, 'error' => $data['error']['message'] ?? 'GSC API error' ], 400);

    $rows_data = $data['rows'] ?? [];
    usort( $rows_data, fn($a,$b) => $b['clicks'] <=> $a['clicks'] );

    return new WP_REST_Response([
        'success'    => true,
        'property'   => $property,
        'date_range' => [ 'start' => $start, 'end' => $end ],
        'pages'      => array_map( fn($r) => [
            'url'         => $r['keys'][0] ?? '',
            'clicks'      => $r['clicks'] ?? 0,
            'impressions' => $r['impressions'] ?? 0,
            'ctr'         => round(($r['ctr'] ?? 0) * 100, 2),
            'position'    => round($r['position'] ?? 0, 1),
        ], $rows_data )
    ], 200);
}

// ──────────────────────────────────────────────
// 13. ADMIN SETTINGS PAGE
// ──────────────────────────────────────────────

add_action( 'admin_menu', function () {
    add_options_page( 'Bring Claude Bridge', 'Claude Bridge', 'manage_options', 'bring-claude-bridge', 'bcb_settings_page' );
});

function bcb_settings_page() {
    if ( isset($_POST['bcb_save']) && check_admin_referer('bcb_settings') ) {
        update_option( 'bring_claude_api_key',   sanitize_text_field($_POST['bring_claude_api_key']) );
        update_option( 'bcb_anthropic_key',      sanitize_text_field($_POST['bcb_anthropic_key']) );
        update_option( 'bcb_openai_key',          sanitize_text_field($_POST['bcb_openai_key']) );
        update_option( 'bcb_gsc_client_id',      sanitize_text_field($_POST['bcb_gsc_client_id']) );
        update_option( 'bcb_gsc_client_secret',  sanitize_text_field($_POST['bcb_gsc_client_secret']) );
        update_option( 'bcb_gsc_property',       sanitize_text_field($_POST['bcb_gsc_property']) ); // sanitize_text_field not esc_url_raw — preserves sc-domain: prefix
        echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
    }

    $key      = get_option('bring_claude_api_key', '');
    $ant_key  = get_option('bcb_anthropic_key', '');
    $oai_key  = get_option('bcb_openai_key', '');
    $gsc_id   = get_option('bcb_gsc_client_id', '');
    $gsc_sec  = get_option('bcb_gsc_client_secret', '');
    $gsc_prop = get_option('bcb_gsc_property', '');
    $gsc_ok   = (bool) get_option('bcb_gsc_refresh_token');
    $gsc_msg  = isset($_GET['gsc']) && $_GET['gsc'] === 'connected' ? '<div class="notice notice-success"><p>GSC connected successfully.</p></div>' : '';
    ?>
    <div class="wrap">
        <h1>Bring Claude Bridge <span style="font-size:13px;color:#888;font-weight:normal;">v2.1.0</span></h1>
        <?php echo $gsc_msg; ?>
        <p>Full SEO content pipeline. Gives Claude access to build pages, upload media, read your site structure, and pull GSC data.</p>

        <h2>API Endpoints</h2>
        <code><?php echo esc_url( get_rest_url(null, 'bring-claude/v1') ); ?></code>
        <table class="widefat" style="margin-top:10px">
            <tr><th>POST /page</th><td>Create/update a draft with full SEO metadata, schema, internal links</td></tr>
            <tr><th>GET /page/{id}</th><td>Read a page for content auditing</td></tr>
            <tr><th>GET /drafts</th><td>List current drafts</td></tr>
            <tr><th>POST /media</th><td>Upload image (URL or base64)</td></tr>
            <tr><th>GET /site-map</th><td>Full site structure with keyword and metadata status</td></tr>
            <tr><th>GET /page-index</th><td>All published URLs for internal linking decisions</td></tr>
            <tr><th>GET /keywords</th><td>Extract keyword data from existing content</td></tr>
            <tr><th>GET /gsc/status</th><td>Check GSC connection status</td></tr>
            <tr><th>GET /gsc/auth</th><td>Get OAuth URL to connect GSC</td></tr>
            <tr><th>POST /gsc/queries</th><td>Pull search queries (all site or per page)</td></tr>
            <tr><th>POST /gsc/pages</th><td>Pull top performing pages from GSC</td></tr>
        </table>

        <form method="post" style="margin-top:20px">
            <?php wp_nonce_field('bcb_settings'); ?>
            <h2>Claude API Key</h2>
            <table class="form-table">
                <tr>
                    <th>Secret Key</th>
                    <td>
                        <input type="text" name="bring_claude_api_key" value="<?php echo esc_attr($key); ?>" class="regular-text" />
                        <p class="description">Used in the <code>X-Claude-Key</code> header on all API calls. <a href="#" onclick="document.getElementsByName('bring_claude_api_key')[0].value='<?php echo esc_js(wp_generate_password(48,false)); ?>';return false;">Generate</a></p>
                    </td>
                </tr>
            </table>

            <h2>Anthropic API Key</h2>
            <p>Required for Claude content generation. <a href="https://console.anthropic.com/settings/keys" target="_blank">Get from Anthropic Console →</a></p>
            <table class="form-table">
                <tr>
                    <th>Anthropic API Key</th>
                    <td>
                        <input type="password" name="bcb_anthropic_key" value="<?php echo esc_attr($ant_key); ?>" class="regular-text" />
                        <p class="description">Starts with <code>sk-ant-</code>. Can also be passed per-request from the pipeline tool.</p>
                    </td>
                </tr>
            </table>

            <h2>OpenAI API Key (Image Generation)</h2>
            <p>Required for automatic AI image generation via DALL-E 3. <a href="https://platform.openai.com/api-keys" target="_blank">Get from OpenAI Platform →</a> — without this, image placeholders are inserted instead.</p>
            <table class="form-table">
                <tr>
                    <th>OpenAI API Key</th>
                    <td>
                        <input type="password" name="bcb_openai_key" value="<?php echo esc_attr($oai_key); ?>" class="regular-text" />
                        <p class="description">Starts with <code>sk-</code>. Used only for DALL-E 3 image generation calls.</p>
                    </td>
                </tr>
            </table>

            <h2>Google Search Console</h2>
            <p>Status: <?php echo $gsc_ok ? '<strong style="color:green;">Connected</strong>' : '<strong style="color:red;">Not connected</strong>'; ?></p>
            <p>You need a Google Cloud project with the Search Console API enabled. <a href="https://console.cloud.google.com/" target="_blank">Google Cloud Console</a> &rarr; Create OAuth 2.0 credentials &rarr; Web application &rarr; Add this redirect URI: <code><?php echo esc_url(bcb_gsc_redirect_uri()); ?></code></p>
            <table class="form-table">
                <tr><th>OAuth Client ID</th><td><input type="text" name="bcb_gsc_client_id" value="<?php echo esc_attr($gsc_id); ?>" class="regular-text" /></td></tr>
                <tr><th>OAuth Client Secret</th><td><input type="password" name="bcb_gsc_client_secret" value="<?php echo esc_attr($gsc_sec); ?>" class="regular-text" /></td></tr>
                <tr><th>GSC Property URL</th><td><input type="text" name="bcb_gsc_property" value="<?php echo esc_attr($gsc_prop); ?>" class="regular-text" /><p class="description">Exact URL as it appears in GSC, e.g. <code>https://www.bring.au/</code></p></td></tr>
            </table>

            <?php submit_button('Save Settings', 'primary', 'bcb_save'); ?>
        </form>

        <?php if ( $gsc_id && $gsc_sec ) : ?>
        <h2>Connect GSC</h2>
        <p>Click the button below to connect Google Search Console. You must be logged into WP admin in this browser.</p>
        <?php
            // Generate and store a fresh state token (cache-safe, avoids nonce issues on WP Engine)
            $state_token = bin2hex( random_bytes(16) );
            update_option( 'bcb_gsc_oauth_state', $state_token );
            update_option( 'bcb_gsc_oauth_state_expiry', time() + 600 );
            $params = http_build_query([
                'client_id'     => $gsc_id,
                'redirect_uri'  => bcb_gsc_redirect_uri(),
                'response_type' => 'code',
                'scope'         => 'https://www.googleapis.com/auth/webmasters.readonly',
                'access_type'   => 'offline',
                'prompt'        => 'consent',
                'state'         => $state_token,
            ]);
            $auth_url = 'https://accounts.google.com/o/oauth2/v2/auth?' . $params;
        ?>
        <a href="<?php echo esc_url($auth_url); ?>" class="button button-secondary">Connect Google Search Console</a>
        <p class="description" style="margin-top:8px;">This link is valid for 10 minutes. If it expires, refresh this page to generate a new one.</p>
        <?php endif; ?>

        <h2>Quick Health Check</h2>
        <a href="<?php echo esc_url( get_rest_url(null, 'bring-claude/v1/ping') ); ?>" target="_blank" class="button">Ping endpoint</a>

        <?php bcb_settings_update_section(); ?>

    </div>
    <?php
}


// ──────────────────────────────────────────────
// SELF-UPDATE SYSTEM
// Checks GitHub for new plugin versions and
// enables one-click update from WP Admin
// ──────────────────────────────────────────────

define( 'BCB_VERSION', '2.1.0' );
define( 'BCB_UPDATE_URL', 'https://raw.githubusercontent.com/mattbringau/bring-claude-bridge/main/bring-claude-bridge.php' );
define( 'BCB_VERSION_URL', 'https://raw.githubusercontent.com/mattbringau/bring-claude-bridge/main/version.json' );

// Check for updates — hooked into WP update checks
add_filter( 'pre_set_site_transient_update_plugins', 'bcb_check_for_update' );

function bcb_check_for_update( $transient ) {
    if ( empty($transient->checked) ) return $transient;

    $remote = get_transient('bcb_update_info');
    if ( ! $remote ) {
        $response = wp_remote_get( BCB_VERSION_URL, [ 'timeout' => 10, 'headers' => [ 'Accept' => 'application/json' ] ] );
        if ( is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 ) return $transient;
        $remote = json_decode( wp_remote_retrieve_body($response), true );
        if ( empty($remote['version']) ) return $transient;
        set_transient( 'bcb_update_info', $remote, 6 * HOUR_IN_SECONDS );
    }

    if ( version_compare( BCB_VERSION, $remote['version'], '<' ) ) {
        $plugin_file = plugin_basename( __FILE__ );
        $transient->response[ $plugin_file ] = (object) [
            'slug'        => 'bring-claude-bridge',
            'plugin'      => $plugin_file,
            'new_version' => $remote['version'],
            'url'         => 'https://github.com/mattbringau/bring-claude-bridge',
            'package'     => $remote['download_url'] ?? BCB_UPDATE_URL,
            'icons'       => [],
            'banners'     => [],
            'tested'      => $remote['tested_wp'] ?? '6.7',
            'requires_php'=> '7.4',
        ];
    }

    return $transient;
}

// Provide plugin info in the update popup
add_filter( 'plugins_api', 'bcb_plugin_info', 20, 3 );

function bcb_plugin_info( $res, $action, $args ) {
    if ( $action !== 'plugin_information' ) return $res;
    if ( 'bring-claude-bridge' !== $args->slug ) return $res;

    $remote = get_transient('bcb_update_info');
    if ( ! $remote ) return $res;

    return (object) [
        'name'          => 'Bring Claude Bridge',
        'slug'          => 'bring-claude-bridge',
        'version'       => $remote['version'] ?? BCB_VERSION,
        'author'        => 'Bring Digital Performance',
        'author_profile'=> 'https://bring.au',
        'download_link' => $remote['download_url'] ?? BCB_UPDATE_URL,
        'trunk'         => $remote['download_url'] ?? BCB_UPDATE_URL,
        'requires'      => '5.6',
        'tested'        => $remote['tested_wp'] ?? '6.7',
        'requires_php'  => '7.4',
        'last_updated'  => $remote['last_updated'] ?? date('Y-m-d'),
        'sections'      => [
            'description' => 'Full SEO content pipeline for Bring Digital Performance. Connects Claude AI to WordPress for automated content research, brief generation, writing, image creation, metadata, and draft publishing.',
            'changelog'   => $remote['changelog'] ?? 'See GitHub for full changelog.',
        ],
    ];
}

// Manual update check button in plugin settings
add_action( 'admin_notices', 'bcb_maybe_show_update_notice' );

function bcb_maybe_show_update_notice() {
    $screen = get_current_screen();
    if ( ! $screen || $screen->id !== 'settings_page_bring-claude-bridge' ) return;

    // Handle manual check request
    if ( isset($_GET['bcb_check_update']) && current_user_can('manage_options') ) {
        delete_transient('bcb_update_info');
        wp_redirect( admin_url('options-general.php?page=bring-claude-bridge') );
        exit;
    }

    $remote = get_transient('bcb_update_info');
    if ( ! $remote ) return;
    if ( ! version_compare( BCB_VERSION, $remote['version'], '<' ) ) return;

    echo '<div class="notice notice-warning"><p>';
    echo '<strong>Bring Claude Bridge update available:</strong> Version ' . esc_html($remote['version']) . ' is ready. ';
    echo '<a href="' . esc_url( admin_url('update-core.php') ) . '">Update now →</a>';
    echo '</p></div>';
}

// Add update check link to plugin settings page footer
function bcb_settings_update_section() {
    $current = BCB_VERSION;
    $check_url = admin_url('options-general.php?page=bring-claude-bridge&bcb_check_update=1');
    $remote = get_transient('bcb_update_info');
    $latest = $remote['version'] ?? null;
    $up_to_date = $latest ? ! version_compare( $current, $latest, '<' ) : null;
    ?>
    <h2>Plugin Updates</h2>
    <p>Current version: <strong>v<?php echo esc_html($current); ?></strong>
    <?php if ( $latest ) : ?>
        &nbsp;|&nbsp; Latest: <strong>v<?php echo esc_html($latest); ?></strong>
        &nbsp;|&nbsp; <?php echo $up_to_date ? '<span style="color:green">✓ Up to date</span>' : '<span style="color:orange">⚠ Update available</span>'; ?>
    <?php endif; ?>
    </p>
    <p>
        <a href="<?php echo esc_url($check_url); ?>" class="button">Check for Updates</a>
        <?php if ( $latest && ! $up_to_date ) : ?>
            &nbsp; <a href="<?php echo esc_url( admin_url('update-core.php') ); ?>" class="button button-primary">Update Now →</a>
        <?php endif; ?>
    </p>
    <p class="description">Updates are pulled automatically from GitHub. WordPress will notify you when a new version is available, just like any other plugin.</p>
    <?php
}
