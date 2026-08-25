<?php
/**
 * Plugin Name: Snippet Direct Migration Tool (TEMPORARY)
 * Description: Copies snippets directly from the rhs_snippet-* options into Simple HTML Snippets' html_snippet post type, in a single PHP execution (no textarea/JSON round trip, so no risk of backslash mangling). Requires Simple HTML Snippets to be active. Delete after use.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_menu', function () {
    add_management_page(
        'Migrate Snippets (Direct)',
        'Migrate Snippets (Direct)',
        'manage_options',
        'shs-direct-migrate',
        'shs_direct_migrate_page'
    );
} );

function shs_direct_migrate_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Not allowed.' );
    }

    echo '<div class="wrap"><h1>Migrate Snippets (Direct)</h1>';

    if ( ! post_type_exists( 'html_snippet' ) ) {
        echo '<p><strong>The "html_snippet" post type isn\'t registered.</strong> Activate Simple HTML Snippets first.</p></div>';
        return;
    }

    global $wpdb;

    // Find every option matching the rhs_snippet-<id> pattern (excludes rhs_snippet_list itself).
    $options = $wpdb->get_results(
        "SELECT option_name, option_value FROM {$wpdb->options}
         WHERE option_name LIKE 'rhs\\_snippet-%'"
    );

    if ( empty( $options ) ) {
        echo '<p>No <code>rhs_snippet-*</code> options were found.</p></div>';
        return;
    }

    echo '<p>Found ' . count( $options ) . ' snippet option(s).</p>';

    $overwrite = ! empty( $_POST['shs_overwrite'] );

    if ( ! isset( $_POST['shs_do_migrate'] ) ) {
        // Preview step: show the first snippet's raw content untouched, so you can
        // eyeball that backslashes etc. are intact before committing anything.
        $sample = $options[0];
        $id     = preg_replace( '/^rhs_snippet-/', '', $sample->option_name );

        echo '<h2>Preview (no changes made yet)</h2>';
        echo '<p>Sample snippet: <code>' . esc_html( $id ) . '</code></p>';
        echo '<textarea readonly style="width:100%; min-height:200px; font-family:monospace;">' . esc_textarea( $sample->option_value ) . '</textarea>';
        echo '<p>Backslash count in this sample: <strong>' . substr_count( $sample->option_value, '\\' ) . '</strong> (compare this against the original source if you want to double-check before migrating everything).</p>';

        echo '<form method="post">';
        wp_nonce_field( 'shs_direct_migrate' );
        echo '<p><label><input type="checkbox" name="shs_overwrite" value="1"> Overwrite existing html_snippet posts with the same title</label></p>';
        echo '<p><button class="button button-primary" name="shs_do_migrate" value="1">Migrate all ' . count( $options ) . ' snippets now</button></p>';
        echo '</form></div>';
        return;
    }

    check_admin_referer( 'shs_direct_migrate' );

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $report  = array();

    foreach ( $options as $row ) {
        $id      = preg_replace( '/^rhs_snippet-/', '', $row->option_name );
        $content = $row->option_value; // Raw from the DB, genuinely un-slashed.

        // update_post_meta()/add_post_meta() ALWAYS call wp_unslash() internally on the
        // value (they assume it's coming straight from $_POST, which WordPress auto-slashes
        // on the way in). Since $content here is raw - never slashed - we add exactly one
        // level of slashing with wp_slash() so that internal wp_unslash() cancels it back
        // out to the original value instead of eating a real backslash (e.g. \d -> d).
        $content_for_meta = wp_slash( $content );

        $existing = get_page_by_title( $id, OBJECT, 'html_snippet' );

        if ( $existing && ! $overwrite ) {
            $skipped++;
            $report[] = "SKIPPED (exists): $id";
            continue;
        }

        if ( $existing && $overwrite ) {
            update_post_meta( $existing->ID, '_shs_raw_content', $content_for_meta );
            $updated++;
            $report[] = "UPDATED: $id (" . strlen( $content ) . ' bytes, ' . substr_count( $content, '\\' ) . ' backslashes)';
            continue;
        }

        // Insert with an empty title first, then set post_title via a direct $wpdb update
        // to avoid wp_insert_post's own wp_unslash() pass on the title field touching content
        // stored separately as meta (title itself rarely has backslashes, but this keeps
        // the two fully decoupled).
        $post_id = wp_insert_post( array(
            'post_type'   => 'html_snippet',
            'post_title'  => $id,
            'post_status' => 'publish',
        ) );

        if ( $post_id && ! is_wp_error( $post_id ) ) {
            update_post_meta( $post_id, '_shs_raw_content', $content_for_meta );
            $created++;
            $report[] = "CREATED: $id (" . strlen( $content ) . ' bytes, ' . substr_count( $content, '\\' ) . ' backslashes)';
        } else {
            $report[] = "FAILED: $id";
        }
    }

    echo '<div class="notice notice-success"><p>Done. Created: ' . $created . ', Updated: ' . $updated . ', Skipped: ' . $skipped . '.</p></div>';
    echo '<h2>Per-snippet report</h2><textarea readonly style="width:100%; min-height:400px; font-family:monospace;">' . esc_textarea( implode( "\n", $report ) ) . '</textarea>';
    echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=html_snippet' ) ) . '">View HTML Snippets</a></p>';
    echo '</div>';
}