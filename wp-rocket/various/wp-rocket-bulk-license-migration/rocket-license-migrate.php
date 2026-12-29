<?php
/**
 * Migrate one site's WP Rocket license.
 *
 * Fill in the credentials below, then run one of these commands:
 * wp --path=/path/to/wordpress eval-file /secure/rocket-license-migrate.php check-only
 * wp --path=/path/to/wordpress eval-file /secure/rocket-license-migrate.php apply
 *
 * To use an INI file instead, pass its path before the mode. Use the same field
 * names and quote the values. Keep credentials and backups outside the web root.
 * Check-only is the default. Each run reports one JSON result.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

( static function ( array $cli_args ) {
	// Fill in these values in a private copy of this file.
	$config = [
		'old_key'   => '', // Required for all runs.
		'new_key'   => '', // Required for apply.
		'new_email' => '', // Leave blank to keep the site's current email.
	];

	$modes     = [ 'check-only', 'apply' ];
	$first_arg = $cli_args[0] ?? 'check-only';
	$uses_ini  = ! in_array( $first_arg, $modes, true );
	$mode      = $uses_ini ? ( $cli_args[1] ?? 'check-only' ) : $first_arg;
	$site      = wp_parse_url( home_url() );
	$site_name = ( $site['host'] ?? '' ) . ( isset( $site['port'] ) ? ':' . $site['port'] : '' ) . ( $site['path'] ?? '' );
	$site_url  = isset( $site['scheme'] ) ? $site['scheme'] . '://' . $site_name : $site_name;

	$rocket_version = defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : '';
	if ( '' === $rocket_version ) {
		$plugin_file = defined( 'WP_ROCKET_FILE' ) ? WP_ROCKET_FILE : WP_PLUGIN_DIR . '/wp-rocket/wp-rocket.php';
		if ( is_file( $plugin_file ) && is_readable( $plugin_file ) ) {
			$plugin_data    = get_file_data( $plugin_file, [ 'version' => 'Version' ] );
			$rocket_version = $plugin_data['version'];
		}
	}

	$report = static function ( $status, $exit_code = 0, $backup = '' ) use ( $site_name, $site_url, $mode, $modes, $rocket_version ) {
		$result = [
			'site'              => $site_name,
			'site_url'          => $site_url,
			'mode'              => in_array( $mode, $modes, true ) ? $mode : 'invalid',
			'status'            => $status,
			'wp_rocket_version' => '' !== $rocket_version ? $rocket_version : null,
		];
		if ( '' !== $backup ) {
			$result['backup'] = basename( $backup );
		}
		WP_CLI::line( wp_json_encode( $result ) );
		if ( 0 !== $exit_code ) {
			WP_CLI::halt( $exit_code );
		}
	};

	if ( count( $cli_args ) > ( $uses_ini ? 2 : 1 ) || ! in_array( $mode, $modes, true ) ) {
		$report( 'invalid_arguments', 1 );
		return;
	}

	$backup_dir = __DIR__;
	if ( $uses_ini ) {
		$config_file = realpath( $first_arg );
		$config      = false !== $config_file && is_file( $config_file ) ? @parse_ini_file( $config_file, false, INI_SCANNER_RAW ) : false;
		if ( ! is_array( $config ) ) {
			$report( 'credentials_file_unreadable', 1 );
			return;
		}
		$backup_dir = dirname( $config_file );
	}

	$old_key   = $config['old_key'] ?? '';
	$new_key   = $config['new_key'] ?? '';
	$new_email = $config['new_email'] ?? '';
	$valid_key = static function ( $key ) {
		return is_string( $key ) && 8 === strlen( $key ) && sanitize_text_field( $key ) === $key;
	};

	if (
		! $valid_key( $old_key )
		|| ( ( 'apply' === $mode || '' !== $new_key ) && ( ! $valid_key( $new_key ) || hash_equals( $old_key, $new_key ) ) )
		|| ( '' !== $new_email && ( ! is_string( $new_email ) || ! is_email( $new_email ) ) )
	) {
		$report( 'invalid_credentials', 1 );
		return;
	}

	if ( ! function_exists( 'rocket_check_key' ) || ! function_exists( 'get_rocket_option' ) || ! function_exists( 'rocket_valid_key' ) ) {
		$report( 'wp_rocket_unavailable', 1 );
		return;
	}

	$option_name = 'wp_rocket_settings';
	$settings    = get_option( $option_name );
	if ( ! is_array( $settings ) ) {
		$report( 'invalid_settings', 1 );
		return;
	}

	$matches_key = static function ( $expected, $actual ) {
		return is_string( $actual ) && hash_equals( $expected, $actual );
	};
	$matches_email = static function ( $expected, $actual ) {
		return is_string( $actual ) && 0 === strcasecmp( $expected, $actual );
	};

	$saved_key       = $settings['consumer_key'] ?? '';
	$effective_key   = get_rocket_option( 'consumer_key', '' );
	$effective_email = get_rocket_option( 'consumer_email', '' );
	$new_email       = '' !== $new_email ? $new_email : (string) ( $settings['consumer_email'] ?? '' );
	if (
		'' !== $new_key
		&& $matches_key( $new_key, $saved_key )
		&& $matches_key( $new_key, $effective_key )
		&& $matches_email( $new_email, $settings['consumer_email'] ?? null )
		&& $matches_email( $new_email, $effective_email )
	) {
		$report( 'already_current' );
		return;
	}

	$saved_is_old     = $matches_key( $old_key, $saved_key );
	$effective_is_old = $matches_key( $old_key, $effective_key );
	if ( ! $effective_is_old ) {
		$report( 'skipped_other_license' );
		return;
	}

	if (
		! $saved_is_old
		|| ! $matches_email( (string) ( $settings['consumer_email'] ?? '' ), $effective_email )
		|| ( defined( 'WP_ROCKET_KEY' ) && ! $matches_key( $new_key, WP_ROCKET_KEY ) )
		|| ( defined( 'WP_ROCKET_EMAIL' ) && ! $matches_email( $new_email, WP_ROCKET_EMAIL ) )
	) {
		$report( 'config_override', 1 );
		return;
	}

	if ( ! is_email( $new_email ) ) {
		$report( 'invalid_account_email', 1 );
		return;
	}

	if ( 'check-only' === $mode ) {
		$report( 'eligible' );
		return;
	}

	$bulk_backup_dir = getenv( 'ROCKET_MIGRATION_BACKUP_DIR' );
	if ( false !== $bulk_backup_dir && '' !== $bulk_backup_dir ) {
		$backup_dir = realpath( $bulk_backup_dir );
	}
	if ( false === $backup_dir || ! is_dir( $backup_dir ) || ! is_writable( $backup_dir ) ) {
		$report( 'backup_failed', 1 );
		return;
	}

	// Take a private backup before validation, which can update license metadata.
	$backup_host   = trim( preg_replace( '/[^a-z0-9.-]+/i', '-', $site['host'] ?? '' ), '.-' );
	// Keep the hostname and trailing delimiter inside tempnam()'s 63-byte prefix limit.
	$backup_prefix = 'wp-rocket-settings-' . substr( $backup_host ?: 'site', 0, 43 ) . '-';
	$backup_data   = wp_json_encode( $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	$backup        = is_string( $backup_data ) ? @tempnam( $backup_dir, $backup_prefix ) : false;
	if (
		false === $backup
		|| dirname( $backup ) !== $backup_dir
		|| ! @chmod( $backup, 0600 )
		|| @file_put_contents( $backup, $backup_data ) !== strlen( $backup_data )
	) {
		if ( false !== $backup ) {
			@unlink( $backup );
		}
		$report( 'backup_failed', 1 );
		return;
	}

	$previous_no_license = get_option( 'wp_rocket_no_licence', null );
	$previous_transients = [
		$option_name              => get_transient( $option_name ),
		'rocket_check_key_errors' => get_transient( 'rocket_check_key_errors' ),
	];
	$restore_validation_state = static function () use ( $previous_no_license, $previous_transients ) {
		if ( null === $previous_no_license ) {
			delete_option( 'wp_rocket_no_licence' );
		} else {
			update_option( 'wp_rocket_no_licence', $previous_no_license );
		}
		foreach ( $previous_transients as $name => $value ) {
			if ( false === $value ) {
				delete_transient( $name );
			} else {
				set_transient( $name, $value );
			}
		}
	};

	// Use temporary option filters so WP Rocket validates the proposed credentials online.
	$filters = [
		'pre_get_rocket_option_consumer_key'   => static function () use ( $new_key ) {
			return $new_key;
		},
		'pre_get_rocket_option_consumer_email' => static function () use ( $new_email ) {
			return $new_email;
		},
		'pre_get_rocket_option_secret_key'     => static function () {
			return '';
		},
	];
	foreach ( $filters as $tag => $filter ) {
		add_filter( $tag, $filter, PHP_INT_MAX );
	}
	$validated = false;
	try {
		if (
			get_rocket_option( 'consumer_key' ) === $new_key
			&& get_rocket_option( 'consumer_email' ) === $new_email
			&& '' === get_rocket_option( 'secret_key' )
		) {
			$validated = rocket_check_key();
		}
	} catch ( Throwable $error ) {
		$validated = false;
	} finally {
		foreach ( $filters as $tag => $filter ) {
			remove_filter( $tag, $filter, PHP_INT_MAX );
		}
	}

	if (
		! is_array( $validated )
		|| ! $matches_key( $new_key, $validated['consumer_key'] ?? null )
		|| ! $matches_email( $new_email, $validated['consumer_email'] ?? null )
		|| ! is_string( $validated['secret_key'] ?? null )
		|| '' === $validated['secret_key']
	) {
		$restore_validation_state();
		$report( 'validation_failed', 1, $backup );
		return;
	}

	// Re-read after the network call so unrelated settings changed in the meantime are preserved.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( $option_name, 'options' );
	$current      = get_option( $option_name );
	$license_keys = array_flip( [ 'consumer_key', 'consumer_email', 'secret_key', 'license' ] );
	if ( ! is_array( $current ) || array_intersect_key( $current, $license_keys ) !== array_intersect_key( $settings, $license_keys ) ) {
		$restore_validation_state();
		$report( 'settings_changed', 1, $backup );
		return;
	}

	$updated = array_replace( $current, array_intersect_key( $validated, $license_keys ) );
	try {
		update_option( $option_name, $updated );
		$verified = get_option( $option_name ) === $updated
			&& $matches_key( $new_key, get_rocket_option( 'consumer_key', '' ) )
			&& $matches_email( $new_email, get_rocket_option( 'consumer_email', '' ) )
			&& rocket_valid_key();
	} catch ( Throwable $error ) {
		$verified = false;
	}

	if ( ! $verified ) {
		try {
			if ( get_option( $option_name ) !== $current ) {
				update_option( $option_name, $current );
			}
			$restored = get_option( $option_name ) === $current;
		} catch ( Throwable $error ) {
			$restored = false;
		}
		$restore_validation_state();
		$report( $restored ? 'write_failed_rolled_back' : 'rollback_failed', 1, $backup );
		return;
	}

	delete_transient( $option_name );
	delete_transient( 'wp_rocket_licence_rejected' );
	$report( 'changed', 0, $backup );
} )( $args ?? [] );
