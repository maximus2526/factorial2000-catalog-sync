<?php
/**
 * WP-CLI: wp f2000cs prom sync-categories | set-token | status
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {

	/**
	 * Prom.ua seller API commands.
	 */
	class Prom_CLI {

		/**
		 * Read the Prom marketplace category of every Prom product into product meta.
		 *
		 * ## OPTIONS
		 *
		 * [--dry-run]
		 * : Read and count only; write nothing.
		 *
		 * [--max-pages=<n>]
		 * : Stop after this many pages of 100 (testing).
		 *
		 * [--changes=<format>]
		 * : Print the changed products: table, csv or json.
		 *
		 * ## EXAMPLES
		 *
		 *     wp f2000cs prom sync-categories --dry-run
		 *     wp f2000cs prom sync-categories --changes=csv
		 *
		 * @subcommand sync-categories
		 * @param array $args       Positional arguments.
		 * @param array $assoc_args Options.
		 * @return void
		 */
		public function sync_categories( $args, $assoc_args ) {
			if ( ! function_exists( 'f2000cs_is_pro' ) || ! f2000cs_is_pro() ) {
				\WP_CLI::error( 'Needs an active Pro license or trial.' );
			}

			if ( '' === Prom_Category_Sync::token() ) {
				\WP_CLI::error( 'No Prom API key. Set it with: wp f2000cs prom set-token < key.txt' );
			}

			$report = Prom_Category_Sync::run(
				array(
					'dry_run'   => ! empty( $assoc_args['dry-run'] ),
					'max_pages' => (int) ( $assoc_args['max-pages'] ?? 0 ),
				)
			);

			if ( 'done' !== $report['status'] ) {
				\WP_CLI::error( (string) $report['message'] );
			}

			if ( ! empty( $assoc_args['changes'] ) && ! empty( $report['changes'] ) ) {
				\WP_CLI\Utils\format_items( (string) $assoc_args['changes'], $report['changes'], array( 'post_id', 'old_id', 'old_name', 'new_id', 'new_name' ) );
			}

			\WP_CLI::success(
				sprintf(
					'%sProm products %d (pages %d): matched %d (external_id %d, sku %d), unmatched %d, no category %d. Woo posts %d: new %d, changed %d, unchanged %d.',
					$report['dry_run'] ? '[dry run] ' : '',
					$report['prom_total'],
					$report['pages'],
					$report['matched'],
					$report['by_external'],
					$report['by_sku'],
					$report['unmatched'],
					$report['no_category'],
					$report['posts'],
					$report['new'],
					$report['changed'],
					$report['unchanged']
				)
			);
		}

		/**
		 * Save the Prom API key from STDIN (keeps it out of the shell history).
		 *
		 * ## EXAMPLES
		 *
		 *     wp f2000cs prom set-token < key.txt
		 *
		 * @subcommand set-token
		 * @return void
		 */
		public function set_token() {
			$token = trim( (string) stream_get_contents( STDIN ) );

			if ( '' === $token ) {
				\WP_CLI::error( 'Empty key on STDIN.' );
			}

			Prom_Category_Sync::save_token( $token );
			Prom_Category_Sync::sync_schedule();
			\WP_CLI::success( 'Prom API key saved.' );
		}

		/**
		 * Show the settings, schedule and last run (never the key).
		 *
		 * @return void
		 */
		public function status() {
			$settings = Prom_Category_Sync::settings();
			$last     = Prom_Category_Sync::last_report();
			$next     = wp_next_scheduled( Prom_Category_Sync::CRON_HOOK );

			\WP_CLI::line( 'Key: ' . ( '' === Prom_Category_Sync::token() ? 'missing' : ( Prom_Category_Sync::token_from_constant() ? 'set (wp-config)' : 'set (option)' ) ) );
			\WP_CLI::line( 'Enabled: ' . ( $settings['enabled'] ? 'yes' : 'no' ) . ', frequency: ' . $settings['frequency'] );
			\WP_CLI::line( 'Next run: ' . ( $next ? gmdate( 'Y-m-d H:i', (int) $next ) . ' UTC' : '—' ) );

			$state = get_option( Prom_Category_Sync::STATE_OPTION, array() );
			if ( is_array( $state ) && ! empty( $state['prom_total'] ) ) {
				\WP_CLI::line( sprintf( 'In progress: %d Prom products read, step %d.', (int) $state['prom_total'], (int) $state['steps'] ) );
			}

			unset( $last['changes'], $last['unmatched_sample'] );
			\WP_CLI::line( 'Last run: ' . ( empty( $last ) ? '—' : (string) wp_json_encode( $last ) ) );
		}
	}

	\WP_CLI::add_command( 'f2000cs prom', Prom_CLI::class );
}
