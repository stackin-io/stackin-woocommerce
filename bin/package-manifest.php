<?php
/**
 * Prints the composer.json that ships in the package, without what only development uses.
 *
 * @package Stackin\WooCommerce
 */

$manifest = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/composer.json' ), true );
$shipped  = array( 'name', 'description', 'type', 'license', 'homepage', 'require', 'replace', 'autoload' );

echo json_encode( array_intersect_key( $manifest, array_flip( $shipped ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ), "\n";
