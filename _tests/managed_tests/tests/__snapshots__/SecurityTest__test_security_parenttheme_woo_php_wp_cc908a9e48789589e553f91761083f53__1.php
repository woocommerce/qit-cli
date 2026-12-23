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
            "status": "success",
            "test_result_aws_url": "https:\\/\\/test-results-aws.com",
            "test_result_aws_expiration": 1234567890,
            "is_development": true,
            "send_notifications": false,
            "woo_extension": {
                "id": 1822936,
                "host": "wccom",
                "name": "Bistro",
                "type": "theme"
            },
            "client": "qit_cli",
            "event": "cli_development_extension_test",
            "optional_features": {
                "hpos": false,
                "new_product_editor": false
            },
            "test_results_manager_url": "https:\\/\\/test-results-manager.com",
            "test_results_manager_expiration": 1234567890,
            "test_summary": "Errors: 0 Warnings: 0",
            "debug_log": "",
            "version": "1.0.15",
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
                            "errors": 0,
                            "warnings": 0,
                            "fixable": 0
                        },
                        "files": {
                            "\\/home\\/runner\\/work\\/qit-runner\\/qit-runner\\/ci\\/themes\\/bistro\\/index.php": {
                                "errors": 0,
                                "warnings": 0,
                                "messages": []
                            }
                        }
                    },
                    "semgrep": {
                        "totals": {
                            "errors": 0,
                            "warnings": 0,
                            "info": 0,
                            "fixable": 0
                        },
                        "files": {
                            "\\/bistro\\/index.php": {
                                "errors": 0,
                                "warnings": 0,
                                "messages": []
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
