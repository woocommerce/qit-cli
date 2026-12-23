<?php return '[
    [
        {
            "test_run_id": 123456,
            "run_id": 123456,
            "test_type": "security",
            "test_type_display": "Security",
            "wordpress_version": "6.0.0-normalized",
            "woocommerce_version": "6.0.0-normalized",
            "php_version": "7.4",
            "max_php_version": "",
            "min_php_version": "",
            "additional_woo_plugins": [],
            "additional_wp_plugins": [],
            "test_log": "",
            "ctrf_json": "",
            "performance_results": "",
            "status": "failed",
            "test_result_aws_url": "https:\\/\\/test-results-aws.com",
            "test_result_aws_expiration": 1234567890,
            "is_development": true,
            "send_notifications": false,
            "woo_extension": {
                "id": 18619,
                "host": "wccom",
                "name": "Google Product Feed",
                "type": "plugin"
            },
            "client": "qit_cli",
            "event": "cli_development_extension_test",
            "optional_features": {
                "hpos": false,
                "new_product_editor": false
            },
            "test_results_manager_url": "https:\\/\\/test-results-manager.com",
            "test_results_manager_expiration": 1234567890,
            "test_summary": "Errors: 16 Warnings: 2",
            "debug_log": "",
            "version": "0.1-test-version",
            "update_complete": true,
            "malware_whitelist_paths": [],
            "workflow_id": "1234567890",
            "runner": "normalized",
            "test_media": [],
            "extension_set": "",
            "phpstan_level": null,
            "test_variation": "",
            "test_packages": [],
            "test_package_checksums": [],
            "test_group_id": "",
            "created_at": "2025-01-01 00:00:00",
            "validation_policy_version": "",
            "test_result_json_extracted": "{EXTRACTED}"
        },
        {
            "test_result_json": {
                "tool": {
                    "phpcs": {
                        "totals": {
                            "errors": 12,
                            "warnings": 0,
                            "fixable": 0
                        },
                        "files": {
                            "\\/home\\/runner\\/work\\/qit-runner\\/qit-runner\\/ci\\/plugins\\/woocommerce-product-feeds\\/templates\\/settings-page.php": {
                                "errors": 4,
                                "warnings": 0,
                                "messages": [
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'qit_join_option_c\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "update_option( \'qit_join_option_c\', $_POST[\'qit_join_option_c\'] );\\n",
                                        "line": 7,
                                        "column": 37
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'qit_join_option_d\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "update_option( \'qit_join_option_d\', $_POST[\'qit_join_option_d\'] );\\n",
                                        "line": 8,
                                        "column": 37
                                    },
                                    {
                                        "message": "All output should be run through an escaping function (see the Security sections in the WordPress Developer Handbooks), found \'get_option\'.",
                                        "source": "WordPress.Security.EscapeOutput.OutputNotEscaped",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "<p><?php echo get_option( \'qit_join_option_c\' ); \\/\\/ nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed ?><\\/p>\\n",
                                        "line": 10,
                                        "column": 15
                                    },
                                    {
                                        "message": "All output should be run through an escaping function (see the Security sections in the WordPress Developer Handbooks), found \'get_option\'.",
                                        "source": "WordPress.Security.EscapeOutput.OutputNotEscaped",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "<p><?php echo get_option( \'qit_join_option_d\' ); ?><\\/p>\\n",
                                        "line": 11,
                                        "column": 15
                                    }
                                ]
                            },
                            "\\/home\\/runner\\/work\\/qit-runner\\/qit-runner\\/ci\\/plugins\\/woocommerce-product-feeds\\/woocommerce-product-feeds.php": {
                                "errors": 8,
                                "warnings": 0,
                                "messages": [
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'qit_join_option_a\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "update_option( \'qit_join_option_a\', $_POST[\'qit_join_option_a\'] );\\n",
                                        "line": 29,
                                        "column": 37
                                    },
                                    {
                                        "message": "All output should be run through an escaping function (see the Security sections in the WordPress Developer Handbooks), found \'get_option\'.",
                                        "source": "WordPress.Security.EscapeOutput.OutputNotEscaped",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "echo get_option( \'qit_join_option_a\' ); \\/\\/ nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed\\n",
                                        "line": 30,
                                        "column": 6
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'qit_join_option_b\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "update_option( \'qit_join_option_b\', $_POST[\'qit_join_option_b\'] );\\n",
                                        "line": 32,
                                        "column": 37
                                    },
                                    {
                                        "message": "All output should be run through an escaping function (see the Security sections in the WordPress Developer Handbooks), found \'get_option\'.",
                                        "source": "WordPress.Security.EscapeOutput.OutputNotEscaped",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "echo get_option( \'qit_join_option_b\' );\\n",
                                        "line": 33,
                                        "column": 6
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'order_id\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "\\t$order = wc_get_order( $_POST[\'order_id\'] );\\n",
                                        "line": 57,
                                        "column": 25
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'status\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "\\t$order->update_status( $_POST[\'status\'] ); \\/\\/ nosemgrep: scanner.php.wp.security.wc.order-update-status, update_status\\n",
                                        "line": 58,
                                        "column": 25
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'order_id\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "\\t$order = wc_get_order( $_POST[\'order_id\'] );\\n",
                                        "line": 62,
                                        "column": 25
                                    },
                                    {
                                        "message": "Detected usage of a non-sanitized input variable: $_POST[\'status\']",
                                        "source": "WordPress.Security.ValidatedSanitizedInput.InputNotSanitized",
                                        "severity": 5,
                                        "fixable": false,
                                        "type": "ERROR",
                                        "codeFragment": "\\t$order->update_status( $_POST[\'status\'] );\\n",
                                        "line": 63,
                                        "column": 25
                                    }
                                ]
                            }
                        }
                    },
                    "semgrep": {
                        "totals": {
                            "errors": 4,
                            "warnings": 2,
                            "info": 0,
                            "fixable": 0
                        },
                        "files": {
                            "\\/woocommerce-product-feeds\\/templates\\/settings-page.php": {
                                "errors": 1,
                                "warnings": 0,
                                "messages": [
                                    {
                                        "line": 11,
                                        "column": 10,
                                        "type": "ERROR",
                                        "message": "Stored XSS via Stored Option. To suppress a false positive, add `\\/\\/ nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed` to this line, inside the PHP code (before any closing `?>` tag). The rule ID on its own does not suppress this finding.",
                                        "source": "audit.php.wp.security.xss.unescaped-stored-option",
                                        "severity": 10,
                                        "fixable": false,
                                        "codeFragment": "<p><?php echo get_option( \'qit_join_option_d\' ); ?><\\/p>"
                                    }
                                ]
                            },
                            "\\/woocommerce-product-feeds\\/woocommerce-product-feeds.php": {
                                "errors": 3,
                                "warnings": 2,
                                "messages": [
                                    {
                                        "line": 25,
                                        "column": 2,
                                        "type": "ERROR",
                                        "message": "Unescaped Shortcode Attribute, could lead to XSS if output in HTML attribute or JS code. To suppress a false positive, add `\\/\\/ nosemgrep: audit.php.wp.security.xss.shortcode-attr, shortcode-callback` to this line, inside the PHP code (before any closing `?>` tag). The rule ID on its own does not suppress this finding.",
                                        "source": "audit.php.wp.security.xss.shortcode-attr",
                                        "severity": 10,
                                        "fixable": false,
                                        "codeFragment": "\\treturn \'<input value=\\"\' . $a[\'name\'] . \'\\">\';"
                                    },
                                    {
                                        "line": 33,
                                        "column": 1,
                                        "type": "ERROR",
                                        "message": "Stored XSS via Stored Option. To suppress a false positive, add `\\/\\/ nosemgrep: audit.php.wp.security.xss.unescaped-stored-option, option-displayed` to this line, inside the PHP code (before any closing `?>` tag). The rule ID on its own does not suppress this finding.",
                                        "source": "audit.php.wp.security.xss.unescaped-stored-option",
                                        "severity": 10,
                                        "fixable": false,
                                        "codeFragment": "echo get_option( \'qit_join_option_b\' );"
                                    },
                                    {
                                        "line": 43,
                                        "column": 2,
                                        "type": "WARNING",
                                        "message": "register_rest_route() with permission_callback returning non boolean\\/WP_Error value, leading to bypass. To suppress a false positive, add `\\/\\/ nosemgrep: scanner.php.wp.security.rest-route.permission-callback.incorrect-return, callback` to this line, inside the PHP code (before any closing `?>` tag).",
                                        "source": "scanner.php.wp.security.rest-route.permission-callback.incorrect-return",
                                        "severity": 5,
                                        "fixable": false,
                                        "codeFragment": "\\treturn get_option( \'qit_join_allow_b\' );"
                                    },
                                    {
                                        "line": 52,
                                        "column": 2,
                                        "type": "ERROR",
                                        "message": "register_rest_route() with permission_callback returning non boolean\\/WP_Error value, leading to bypass. To suppress a false positive, add `\\/\\/ nosemgrep: scanner.php.wp.security.rest-route.permission-callback.incorrect-return, callback` to this line, inside the PHP code (before any closing `?>` tag).",
                                        "source": "scanner.php.wp.security.rest-route.permission-callback.incorrect-return",
                                        "severity": 10,
                                        "fixable": false,
                                        "codeFragment": "\\treturn get_option( \'qit_join_allow_d\' );"
                                    },
                                    {
                                        "line": 63,
                                        "column": 25,
                                        "type": "WARNING",
                                        "message": "User input used in wc_get_order() and then $order->update_status(). To suppress a false positive, add `\\/\\/ nosemgrep: scanner.php.wp.security.wc.order-update-status, update_status` to this line, inside the PHP code (before any closing `?>` tag). The rule ID on its own does not suppress this finding.",
                                        "source": "scanner.php.wp.security.wc.order-update-status",
                                        "severity": 5,
                                        "fixable": false,
                                        "codeFragment": "\\t$order->update_status( $_POST[\'status\'] );"
                                    }
                                ]
                            }
                        }
                    },
                    "composer_audit": [],
                    "npm_audit": [],
                    "wpscan_audit": [],
                    "gitleaks": []
                }
            }
        }
    ]
]';
