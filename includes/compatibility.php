<?php
/** Legacy filter aliases keep existing site customizations working. @package PaceQuillPostScheduler */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Apply the historical extension point before its PaceQuill replacement. */
function pacequill_filter( $suffix, $value ) {
    // These names are compatibility aliases only; all new declarations use pacequill_.
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the predecessor's documented public filters for existing integrations.
    $value = apply_filters( 'aps_' . $suffix, $value );
    return apply_filters( 'pacequill_' . $suffix, $value );
}
