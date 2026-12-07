<?php
/*
 * In a template, the suggested suppression comment has to go inside the PHP code.
 * The first option below carries it before the closing tag, so it must not be
 * reported. The second has none, so it must still be reported.
 */
update_option( 'qit_join_option_c', $_POST['qit_join_option_c'] );
update_option( 'qit_join_option_d', $_POST['qit_join_option_d'] );
?>
<p><?php echo get_option( 'qit_join_option_c' ); // nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed ?></p>
<p><?php echo get_option( 'qit_join_option_d' ); ?></p>
