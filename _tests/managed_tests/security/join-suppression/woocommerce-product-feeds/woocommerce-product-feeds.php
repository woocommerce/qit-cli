<?php

/*
 * Plugin name: Security - Join rule suppression
 * Version: 0.1-test-version
 */

/*
 * Each Semgrep join rule below has two findings. The first carries the suppression
 * comment that the security report suggests for that rule, so it must not be reported.
 * The second has no comment, so it must still be reported, with the suggestion in its
 * message. See QIT-1253.
 */

// audit.php.wp.security.xss.shortcode-attr
add_shortcode( 'qit_join_a', 'qit_join_shortcode_a' );
function qit_join_shortcode_a( $atts ) {
	$a = shortcode_atts( array( 'name' => '' ), $atts );
	return '<input value="' . $a['name'] . '">'; // nosemgrep: audit.php.wp.security.xss.shortcode-attr, shortcode-callback
}

add_shortcode( 'qit_join_b', 'qit_join_shortcode_b' );
function qit_join_shortcode_b( $atts ) {
	$a = shortcode_atts( array( 'name' => '' ), $atts );
	return '<input value="' . $a['name'] . '">';
}

// audit.php.wp.security.xss.unescaped-stored-option
update_option( 'qit_join_option_a', $_POST['qit_join_option_a'] );
echo get_option( 'qit_join_option_a' ); // nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed

update_option( 'qit_join_option_b', $_POST['qit_join_option_b'] );
echo get_option( 'qit_join_option_b' );

// scanner.php.wp.security.rest-route.permission-callback.incorrect-return, join variant.
register_rest_route( 'qit-join/v1', '/a', array( 'methods' => 'GET', 'callback' => 'qit_join_rest_a', 'permission_callback' => 'qit_join_permission_a' ) );
function qit_join_permission_a() {
	return get_option( 'qit_join_allow_a' ); // nosemgrep: scanner.php.wp.security.rest-route.permission-callback.incorrect-return, callback
}

register_rest_route( 'qit-join/v1', '/b', array( 'methods' => 'GET', 'callback' => 'qit_join_rest_b', 'permission_callback' => 'qit_join_permission_b' ) );
function qit_join_permission_b() {
	return get_option( 'qit_join_allow_b' );
}

// scanner.php.wp.security.rest-route.permission-callback.incorrect-return, non-join variant with the same ID.
register_rest_route( 'qit-join/v1', '/c', array( 'methods' => 'GET', 'callback' => 'qit_join_rest_c', 'permission_callback' => function () {
	return get_option( 'qit_join_allow_c' ); // nosemgrep: scanner.php.wp.security.rest-route.permission-callback.incorrect-return, callback
} ) );

register_rest_route( 'qit-join/v1', '/d', array( 'methods' => 'GET', 'callback' => 'qit_join_rest_d', 'permission_callback' => function () {
	return get_option( 'qit_join_allow_d' );
} ) );

// scanner.php.wp.security.wc.order-update-status
function qit_join_order_status_a() {
	$order = wc_get_order( $_POST['order_id'] );
	$order->update_status( $_POST['status'] ); // nosemgrep: scanner.php.wp.security.wc.order-update-status, update_status
}

function qit_join_order_status_b() {
	$order = wc_get_order( $_POST['order_id'] );
	$order->update_status( $_POST['status'] );
}
