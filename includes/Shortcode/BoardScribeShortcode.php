<?php
/**
 * BoardScribe shortcode registration and asset enqueuing.
 *
 * @package EqualizeDigital\BoardScribe
 */

namespace EqualizeDigital\BoardScribe\Shortcode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the [edbs_boardscribe] shortcode and manages
 * conditional asset enqueuing.
 */
class BoardScribeShortcode {

	/**
	 * Incrementing counter used to generate unique instance IDs.
	 *
	 * @var int
	 */
	private static int $instance_count = 0;

	/**
	 * Hooks shortcode and asset enqueuing into WordPress.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'edbs_boardscribe', [ $this, 'render' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_assets' ] );
	}

	/**
	 * Enqueues assets early when the shortcode is detected in the current post
	 * content. Page builders that render shortcodes late are handled by the
	 * fallback enqueue inside render().
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_enqueue_assets(): void {
		global $post;
		if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'edbs_boardscribe' ) ) {
			$this->enqueue_assets();
		}
	}

	/**
	 * Enqueues the plugin stylesheet. Public and static so the block editor
	 * can add it to its canvas on enqueue_block_assets, as well as the normal
	 * front-end enqueue in enqueue_assets().
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function enqueue_styles(): void {
		wp_enqueue_style(
			'edbs-boardscribe',
			EDBS_URL . 'assets/css/boardscribe.css',
			[],
			EDBS_VERSION
		);
	}

	/**
	 * Registers and enqueues the plugin stylesheet and script.
	 * Safe to call multiple times — WordPress deduplicates by handle.
	 *
	 * Public so the admin Shortcode Builder page (SettingsPage) can
	 * enqueue the real frontend pipeline for its live preview — including
	 * the edbsConfig localization and the edbs_enqueue_assets action, so
	 * Pro's extra columns/templates render in the preview too.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		self::enqueue_styles();

		// The bundle is built from src/js/ by `npm run build` and is
		// not committed. @wordpress/* imports resolve to wp.* globals via
		// the externals map in webpack.config.js — this dependency list is
		// maintained by hand and must stay in sync with that map.
		wp_enqueue_script(
			'edbs-boardscribe',
			EDBS_URL . 'assets/build/boardscribe.js',
			[ 'wp-escape-html', 'wp-i18n' ],
			EDBS_VERSION,
			true // Load in footer.
		);

		// Load the JS translation files (JSON) for __() calls in the bundle.
		wp_set_script_translations( 'edbs-boardscribe', 'boardscribe' );

		$this->localize_script();

		/**
		 * Fires after the plugin assets are enqueued.
		 * Pro plugin can enqueue its own assets here.
		 *
		 * @since 1.0.0
		 */
		do_action( 'edbs_enqueue_assets' );
	}

	/**
	 * Calls wp_localize_script once per page load to pass global
	 * config and i18n strings to the JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function localize_script(): void {
		// Checks the script's actual data, not a static flag: core's block editor
		// preload restores $wp_scripts after rendering the block, discarding the
		// localization while a flag would still read as done (PRO-1413).
		//
		// Specifically for edbsConfig, not merely "any data at all" - the
		// 'data' slot is one concatenated string covering every
		// wp_localize_script()/wp_add_inline_script() call ever made against
		// this handle. Another integration localizing a different variable
		// onto 'edbs-boardscribe' first would otherwise make this guard
		// wrongly conclude edbsConfig was already set and skip localizing it
		// at all, leaving the front-end bundle with no config.
		$existing_data = wp_scripts()->get_data( 'edbs-boardscribe', 'data' );
		if ( $existing_data && false !== strpos( $existing_data, 'edbsConfig' ) ) {
			return;
		}

		wp_localize_script(
			'edbs-boardscribe',
			'edbsConfig',
			[
				'apiUrl'     => rest_url( 'edbs/v1/boardscribe/' ),
				// Drives defaultBuildRequestUrl() so any field a plugin
				// (free or Pro) marks rest_arg forwards to the endpoint
				// automatically — see FieldRegistry::rest_arg_map().
				'restArgMap' => FieldRegistry::rest_arg_map(),
				'i18n'       => [
					'colTitle'           => __( 'Title', 'boardscribe' ),
					'colDate'            => __( 'Date', 'boardscribe' ),
					'colAgenda'          => __( 'Agenda', 'boardscribe' ),
					'colMinutes'         => __( 'Minutes', 'boardscribe' ),
					'previous'           => __( 'Previous', 'boardscribe' ),
					'next'               => __( 'Next', 'boardscribe' ),
					'previousPage'       => __( 'Previous Page', 'boardscribe' ),
					'nextPage'           => __( 'Next Page', 'boardscribe' ),
					'pagination'         => __( 'Meeting table pagination', 'boardscribe' ),
					/* translators: %d: position of this meeting table among the tables on the page */
					'paginationNumbered' => __( 'Meeting table %d pagination', 'boardscribe' ),
					/* translators: %s: page number */
					'pageNum'            => __( 'Page %s', 'boardscribe' ),
					/* translators: 1: first entry number, 2: last entry number, 3: total entries */
					'showingEntries'     => __( 'Showing %1$s to %2$s of %3$s entries', 'boardscribe' ),
				],
			]
		);
	}

	/**
	 * Renders the [edbs_boardscribe] shortcode output.
	 *
	 * @since 1.0.0
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public function render( array $atts ): string {
		$fields = FieldRegistry::all();

		$defaults = [];
		foreach ( $fields as $field ) {
			$defaults[ $field['key'] ] = $field['default'] ?? '';
		}

		$atts = shortcode_atts( $defaults, $atts, 'edbs_boardscribe' );

		// Ensure assets are enqueued even when page builders call shortcodes late.
		$this->enqueue_assets();

		// Generate a unique instance ID for this shortcode invocation.
		++self::$instance_count;
		$instance_id = 'edbs_' . self::$instance_count;

		// Every recognized attribute (free's own plus anything Pro/third
		// parties added via edbs_shortcode_field_registry) is resolved into
		// the instance config here, by type — see FieldRegistry::resolve_value().
		// Display template name resolves client-side against the
		// window.edbsTemplates registry; unknown/empty names fall back to
		// the built-in table template.
		$instance_config = [ 'instanceId' => $instance_id ];
		foreach ( $fields as $field ) {
			$instance_config[ FieldRegistry::config_key( $field ) ] = FieldRegistry::resolve_value( $field, $atts[ $field['key'] ] );
		}

		ob_start();
		?>
		<div
			class="edbs-boardscribe-wrap"
			data-config="<?php echo esc_attr( wp_json_encode( $instance_config ) ); ?>"
		>
			<?php
			/**
			 * Fires inside the shortcode wrapper, before the table container.
			 * Pro plugin can use this to render e.g. a search box, a date
			 * range picker, or an "add to calendar" button.
			 *
			 * @since 1.0.0
			 *
			 * @param string $instance_id The unique instance ID for this shortcode invocation.
			 * @param array  $atts        The resolved shortcode attributes.
			 */
			do_action( 'edbs_before_table', $instance_id, $atts );
			?>
			<div id="edbs-table-<?php echo esc_attr( $instance_id ); ?>" class="edbs-table-container"></div>
			<div id="edbs-pagination-<?php echo esc_attr( $instance_id ); ?>" class="edbs-pagination-container"></div>
			<div
				id="edbs-info-<?php echo esc_attr( $instance_id ); ?>"
				class="edbs-pagination-info"
				aria-live="polite"
				aria-atomic="true"
				style="position: absolute; left: -9999px;"
			></div>
			<?php
			/**
			 * Fires inside the shortcode wrapper, after the table container.
			 * Pro plugin can use this to render e.g. a comment/feedback form
			 * or a print button.
			 *
			 * @since 1.0.0
			 *
			 * @param string $instance_id The unique instance ID for this shortcode invocation.
			 * @param array  $atts        The resolved shortcode attributes.
			 */
			do_action( 'edbs_after_table', $instance_id, $atts );
			?>
		</div>
		<?php
		return ob_get_clean();
	}
}
