<?php
/**
 * WP-CLI: wp f2000cs prom sync-categories | set-token | status | chars-export | chars-import | chars-restore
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

		/**
		 * Export the characteristics still empty in each product's Prom category.
		 *
		 * Writes one JSON line per product (what to fill, what is known, the product
		 * text) and a dictionary of official values per category next to it.
		 *
		 * ## OPTIONS
		 *
		 * --out=<file>
		 * : JSONL file with the products.
		 *
		 * [--dict=<file>]
		 * : Dictionary file. Default: <out without .jsonl>-dict.json.
		 *
		 * [--category=<ids>]
		 * : Only these Prom categories (comma-separated).
		 *
		 * [--ids=<ids>]
		 * : Only these products (comma-separated).
		 *
		 * [--limit=<n>]
		 * : Stop after this many exported products.
		 *
		 * [--all]
		 * : Also products with nothing left to fill.
		 *
		 * ## EXAMPLES
		 *
		 *     wp f2000cs prom chars-export --out=prom-chars-export.jsonl --category=30807 --limit=200
		 *
		 * @subcommand chars-export
		 * @param array $args       Positional arguments.
		 * @param array $assoc_args Options.
		 * @return void
		 */
		public function chars_export( $args, $assoc_args ) {
			$out_file  = (string) ( $assoc_args['out'] ?? '' );
			$dict_file = (string) ( $assoc_args['dict'] ?? preg_replace( '/\.jsonl?$/', '', $out_file ) . '-dict.json' );
			$cats      = self::id_list( $assoc_args['category'] ?? '' );
			$limit     = (int) ( $assoc_args['limit'] ?? 0 );
			$all       = ! empty( $assoc_args['all'] );

			if ( '' === $out_file ) {
				\WP_CLI::error( '--out is required.' );
			}

			$ids = self::id_list( $assoc_args['ids'] ?? '' );

			if ( array() === $ids ) {
				$ids = get_posts(
					array(
						'post_type'      => 'product',
						'post_status'    => 'publish',
						'fields'         => 'ids',
						'posts_per_page' => -1,
						'orderby'        => 'ID',
						'order'          => 'ASC',
					)
				);
			}

			$out   = fopen( $out_file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$dict  = array();
			$count = array(
				'products'        => 0,
				'exported'        => 0,
				'no_category'     => 0,
				'nothing_to_fill' => 0,
				'to_fill'         => 0,
			);

			if ( ! $out ) {
				\WP_CLI::error( 'Cannot write ' . $out_file );
			}

			foreach ( $ids as $id ) {
				$ctx = Prom_Chars_Exchange::context( (int) $id );

				if ( null === $ctx || ( $cats && ! in_array( (string) $ctx['category'], $cats, true ) ) ) {
					continue;
				}

				++$count['products'];
				$item = Prom_Chars_Exchange::export_item( $ctx );

				if ( null === $item ) {
					++$count['no_category'];
					continue;
				}

				if ( ! $all && array() === $item['fill'] ) {
					++$count['nothing_to_fill'];
					continue;
				}

				$cat = $item['category']['id'];

				if ( ! isset( $dict[ $cat ] ) ) {
					$dict[ $cat ] = Prom_Chars_Exchange::dictionary( $cat );
				}

				fwrite( $out, Marketplace_Text::json( $item ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				++$count['exported'];
				$count['to_fill'] += count( $item['fill'] );

				if ( 0 === $count['exported'] % 500 ) {
					\WP_CLI::log( sprintf( '... %d products exported', $count['exported'] ) );
				}

				if ( $limit > 0 && $count['exported'] >= $limit ) {
					break;
				}
			}

			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			file_put_contents( $dict_file, Marketplace_Text::json( (object) $dict ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			\WP_CLI::success(
				sprintf(
					'%d products: exported %d (%d characteristics to fill, %d categories), no Prom category %d, nothing to fill %d. Dictionary: %s',
					$count['products'],
					$count['exported'],
					$count['to_fill'],
					count( $dict ),
					$count['no_category'],
					$count['nothing_to_fill'],
					$dict_file
				)
			);
		}

		/**
		 * Fill empty characteristics from a JSONL file ({"id":1,"values":{"<key>":"<value>"}}).
		 *
		 * Only empty characteristics are written (not mapped, not set by hand, not
		 * the variation axes); each value is checked against Prom's list.
		 *
		 * ## OPTIONS
		 *
		 * <file>
		 * : JSONL with id, values and optionally category and source.
		 *
		 * [--dry-run]
		 * : Check and count only.
		 *
		 * [--backup=<file>]
		 * : Where to keep the meta before the change (required without --dry-run).
		 *
		 * [--log=<file>]
		 * : CSV of every change: time, id, key, name, before, after, source.
		 *
		 * [--overwrite]
		 * : Also replace mapped and hand-set values.
		 *
		 * ## EXAMPLES
		 *
		 *     wp f2000cs prom chars-import approved.jsonl --dry-run
		 *     wp f2000cs prom chars-import approved.jsonl --backup=chars-backup.jsonl --log=chars-log.csv
		 *
		 * @subcommand chars-import
		 * @param array $args       Positional arguments.
		 * @param array $assoc_args Options.
		 * @return void
		 */
		public function chars_import( $args, $assoc_args ) {
			$file      = (string) ( $args[0] ?? '' );
			$dry_run   = ! empty( $assoc_args['dry-run'] );
			$overwrite = ! empty( $assoc_args['overwrite'] );
			$backup    = null;
			$log       = null;

			if ( '' === $file || ! is_readable( $file ) ) {
				\WP_CLI::error( 'File not readable: ' . $file );
			}

			if ( ! $dry_run ) {
				if ( empty( $assoc_args['backup'] ) ) {
					\WP_CLI::error( '--backup=<file> is required to write.' );
				}

				$backup = fopen( (string) $assoc_args['backup'], 'a' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

				if ( ! $backup ) {
					\WP_CLI::error( 'Cannot write the backup.' );
				}
			}

			if ( ! empty( $assoc_args['log'] ) ) {
				$log = fopen( (string) $assoc_args['log'], 'a' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			}

			$count    = array_fill_keys( array( 'lines', 'changed', 'values', 'rejected', 'skipped', 'missing', 'category_changed' ), 0 );
			$rejected = array();
			$handle   = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$data = json_decode( $line, true );

				if ( ! is_array( $data ) || empty( $data['id'] ) || ! is_array( $data['values'] ?? null ) ) {
					continue;
				}

				++$count['lines'];
				$post_id = (int) $data['id'];
				$ctx     = Prom_Chars_Exchange::context( $post_id );

				if ( null === $ctx ) {
					++$count['missing'];
					continue;
				}

				if ( ! empty( $data['category'] ) && (string) $data['category'] !== (string) $ctx['category'] ) {
					++$count['category_changed'];
					continue;
				}

				if ( $backup ) {
					$before = array(
						'id'   => $post_id,
						'meta' => (string) get_post_meta( $post_id, Prom_Characteristics::META, true ),
					);
					fwrite( $backup, Marketplace_Text::json( $before ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				}

				$report = Prom_Chars_Exchange::import_item( $ctx, $data['values'], $dry_run, $overwrite );

				$count['changed']  += 'unchanged' === $report['status'] ? 0 : 1;
				$count['values']   += count( $report['changes'] );
				$count['rejected'] += count( $report['rejected'] );
				$count['skipped']  += count( $report['skipped'] );

				foreach ( $report['rejected'] as $rej ) {
					if ( count( $rejected ) < 20 ) {
						$rejected[] = '#' . $post_id . ' ' . implode( ' — ', $rej );
					}
				}

				if ( $log ) {
					foreach ( $report['changes'] as $change ) {
						fputcsv( $log, array( gmdate( 'c' ), $post_id, $change[0], $change[1], $change[2], $change[3], (string) ( $data['source'] ?? '' ) ) );
					}
				}
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			foreach ( array( $backup, $log ) as $fh ) {
				if ( $fh ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
			}

			foreach ( $rejected as $item ) {
				\WP_CLI::log( 'rejected: ' . $item );
			}

			\WP_CLI::success(
				sprintf(
					'%s%d lines: %d products %s, %d values; rejected %d, skipped (not empty) %d, no product %d, category changed %d.',
					$dry_run ? 'DRY RUN. ' : '',
					$count['lines'],
					$count['changed'],
					$dry_run ? 'would change' : 'changed',
					$count['values'],
					$count['rejected'],
					$count['skipped'],
					$count['missing'],
					$count['category_changed']
				)
			);
		}

		/**
		 * Put «Характеристики Prom» back from a chars-import backup.
		 *
		 * ## OPTIONS
		 *
		 * <file>
		 * : Backup JSONL ({"id":1,"meta":"..."}).
		 *
		 * [--dry-run]
		 * : Count only.
		 *
		 * @subcommand chars-restore
		 * @param array $args       Positional arguments.
		 * @param array $assoc_args Options.
		 * @return void
		 */
		public function chars_restore( $args, $assoc_args ) {
			$file = (string) ( $args[0] ?? '' );

			if ( '' === $file || ! is_readable( $file ) ) {
				\WP_CLI::error( 'File not readable: ' . $file );
			}

			$first = array();

			// The first line of a product is its state before any import into this backup.
			foreach ( file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$data = json_decode( $line, true );

				if ( is_array( $data ) && ! empty( $data['id'] ) && ! isset( $first[ (int) $data['id'] ] ) ) {
					$first[ (int) $data['id'] ] = (string) ( $data['meta'] ?? '' );
				}
			}

			if ( empty( $assoc_args['dry-run'] ) ) {
				foreach ( $first as $id => $raw ) {
					Prom_Chars_Exchange::restore( $id, $raw );
				}
			}

			\WP_CLI::success( sprintf( '%s%d products restored.', empty( $assoc_args['dry-run'] ) ? '' : 'DRY RUN. ', count( $first ) ) );
		}

		/**
		 * Comma-separated ids.
		 *
		 * @param mixed $value Option value.
		 * @return array<int,string>
		 */
		private static function id_list( $value ): array {
			return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) );
		}
	}

	\WP_CLI::add_command( 'f2000cs prom', Prom_CLI::class );
}
