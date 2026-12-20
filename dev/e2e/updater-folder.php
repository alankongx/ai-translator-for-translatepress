<?php
/**
 * e2e: updates from GitHub keep the plugin folder name (B16). Works in a temp folder only.
 *
 * @package AI_Translator_For_TranslatePress
 */
require_once ABSPATH . 'wp-admin/includes/file.php';
global $wp_filesystem; WP_Filesystem();
$base = get_temp_dir() . 'aitp-b16-' . wp_generate_password( 6, false );
$u = AITP_Updater::instance();
$mine = plugin_basename( AITP_FILE );
$out = array( 'mine' => $mine );
// 1. package folder named differently → renamed to the folder in use
wp_mkdir_p( "$base/a/ai-translator-for-translatepress-1.0" );
file_put_contents( "$base/a/ai-translator-for-translatepress-1.0/ai-translator-for-translatepress.php", '<?php' );
$r = $u->source_dir( "$base/a/ai-translator-for-translatepress-1.0/", "$base/a", null, array( 'plugin' => $mine ) );
$out['renamed'] = $r === "$base/a/" . dirname( $mine ) . '/' && file_exists( $r . 'ai-translator-for-translatepress.php' );
// 2. another plugin → untouched
$r2 = $u->source_dir( "$base/a/x/", "$base/a", null, array( 'plugin' => 'other/other.php' ) );
$out['other_untouched'] = $r2 === "$base/a/x/";
// 3. package without this plugin's main file → untouched
wp_mkdir_p( "$base/b/junk" );
$r3 = $u->source_dir( "$base/b/junk/", "$base/b", null, array( 'plugin' => $mine ) );
$out['junk_untouched'] = $r3 === "$base/b/junk/";
// 4. install from upload (no plugin key) → untouched
$r4 = $u->source_dir( "$base/b/junk/", "$base/b", null, array( 'type' => 'plugin', 'action' => 'install' ) );
$out['upload_untouched'] = $r4 === "$base/b/junk/";
// 5. already the right name → unchanged
wp_mkdir_p( "$base/c/" . dirname( $mine ) );
file_put_contents( "$base/c/" . dirname( $mine ) . '/ai-translator-for-translatepress.php', '<?php' );
$r5 = $u->source_dir( "$base/c/" . dirname( $mine ) . '/', "$base/c", null, array( 'plugin' => $mine ) );
$out['same_kept'] = $r5 === "$base/c/" . dirname( $mine ) . '/';
$out['hooked'] = has_filter( 'upgrader_source_selection', array( $u, 'source_dir' ) ) !== false;
$wp_filesystem->delete( $base, true );
echo wp_json_encode( $out );
