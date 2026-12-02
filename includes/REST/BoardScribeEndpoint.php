<?php
/**
 * REST API endpoint for BoardScribe meetings.
 *
 * @package EqualizeDigital\BoardScribe
 */

namespace EqualizeDigital\BoardScribe\REST;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use EqualizeDigital\BoardScribe\Helpers\MeetingTime;
use EqualizeDigital\BoardScribe\Shortcode\FieldRegistry;

/**
 * Registers and handles the /edbs/v1/boardscribe/ REST endpoint.
 *
 * This endpoint is intentionally public (permission_callback: __return_true)
 * because meeting agendas and minutes are public records. No authentication is required
 * to read them, just as no authentication is required to view a public archive page.
 */
class BoardScribeEndpoint {

	/**
	 * Hooks REST route registration into WordPress.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_route' ] );
		add_filter( 'posts_clauses', [ $this, 'add_start_time_tie_break' ], 10, 2 );
	}

	/**
	 * Orders meetings that share a date by start time, ahead of the ID tie-break.
	 *
	 * Done with a join restricted to the start time key, applied only to this
	 * endpoint's query (flagged by the edbs_sort_by_start_time query var). A
	 * meta_query clause can't do this: WP_Query's EXISTS clause joins every
	 * meta row of the post and orders by an arbitrary one of them, which
	 * would reorder meetings that have no time at all. A meeting with no start
	 * time sorts as NULL, so a site where none has one ties every time and
	 * keeps the order it always had. The direction follows the ID tie-break's,
	 * which MeetingSort flips together with the date when order=asc.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $clauses The query's SQL clauses.
	 * @param mixed $query   The query.
	 * @return mixed The clauses, unchanged unless this is the endpoint's query.
	 */
	public function add_start_time_tie_break( $clauses, $query = null ) {
		global $wpdb;

		// Untyped: posts_clauses is a core filter other code also fires.
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Query || ! $query->get( 'edbs_sort_by_start_time' ) ) {
			return $clauses;
		}

		$orderby = preg_replace(
			'/,\s*' . preg_quote( $wpdb->posts, '/' ) . '\.ID\s+(ASC|DESC)\s*$/i',
			', edbs_start_time.meta_value $1, ' . $wpdb->posts . '.ID $1',
			$clauses['orderby'],
			1,
			$replaced
		);

		if ( ! $replaced ) {
			return $clauses;
		}

		// The join takes every start-time row; the sort key assumes one normalized
		// row per meeting, which every write path guarantees (sanitize + prune).
		$clauses['orderby'] = $orderby;
		$clauses['join']   .= $wpdb->prepare(
			" LEFT JOIN {$wpdb->postmeta} AS edbs_start_time ON ( {$wpdb->posts}.ID = edbs_start_time.post_id AND edbs_start_time.meta_key = %s )",
			MeetingTime::META_START
		);

		return $clauses;
	}

	/**
	 * Registers the custom REST route.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_route(): void {
		// "page" is REST-only pagination, not a shortcode/builder/block
		// field, so it isn't sourced from the field registry.
		$args = [
			'page' => [
				'default'           => 1,
				'sanitize_callback' => 'absint',
			],
		];

		// Every field the registry flags rest_arg => true (shared with the
		// shortcode attribute / instance config it's built from — see
		// FieldRegistry::resolve_value()) becomes a REST route arg too.
		foreach ( FieldRegistry::all() as $field ) {
			if ( empty( $field['rest_arg'] ) ) {
				continue;
			}

			$args[ $field['key'] ] = [
				'default'           => $field['default'] ?? '',
				'sanitize_callback' => static function ( $value ) use ( $field ) {
					return FieldRegistry::resolve_value( $field, $value );
				},
			];

			if ( ! empty( $field['validate_callback'] ) ) {
				$args[ $field['key'] ]['validate_callback'] = $field['validate_callback'];
			}
		}

		/**
		 * Filters the registered args schema for the boardscribe REST route.
		 * Pro plugin uses this to add REST-only params that aren't backed by any
		 * shortcode/builder/block field (e.g. full-text search) — fields that do
		 * need a builder/block field should be registered on
		 * edbs_shortcode_field_registry with rest_arg => true instead.
		 *
		 * @since 1.0.0
		 *
		 * @param array $args The REST route args schema.
		 */
		$args = apply_filters( 'edbs_rest_route_args', $args );

		register_rest_route(
			'edbs/v1',
			'/boardscribe/',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_meetings' ],
				'permission_callback' => '__return_true', // Public data — meeting agendas and minutes are public records.
				'args'                => $args,
			]
		);
	}

	/**
	 * Handles GET requests to the boardscribe endpoint.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return \WP_REST_Response
	 */
	public function get_meetings( \WP_REST_Request $request ): \WP_REST_Response {
		$page                  = $request->get_param( 'page' );
		$posts_per_page        = $request->get_param( 'posts_per_page' );
		$held_date_format      = $request->get_param( 'held_date_format' );
		$not_held_date_format  = $request->get_param( 'not_held_date_format' );
		$time_format           = $request->get_param( 'time_format' );
		$included_years        = $request->get_param( 'included_years' );
		$start_date            = $request->get_param( 'start_date' );
		$end_date              = $request->get_param( 'end_date' );
		$agenda_link_label     = $request->get_param( 'agenda_link_label' ) ? $request->get_param( 'agenda_link_label' ) : __( 'View Agenda', 'boardscribe' );
		$minutes_link_label    = $request->get_param( 'minutes_link_label' ) ? $request->get_param( 'minutes_link_label' ) : __( 'View Minutes', 'boardscribe' );
		$open_links_new_window = $request->get_param( 'open_links_new_window' );

		$posts_per_page = (int) $posts_per_page;

		// 0 and -1 (and anything non-numeric, which the route sanitizer maps to -1)
		// mean "show all" - a feature the shortcode builder and block rely on. Kept
		// explicit here so a non-positive value is always the bounded ceiling, never
		// passed to WP_Query raw (0 returns WordPress's default of 10, -1 everything).
		if ( $posts_per_page <= 0 ) {
			/**
			 * Filters the absolute ceiling applied to "show all" (`0` / `-1`) requests.
			 *
			 * The endpoint is public, so even the shortcode builder's explicit
			 * no-limit option must resolve to a bounded query - otherwise any
			 * anonymous caller could request every record in one response.
			 *
			 * @since 1.0.0
			 *
			 * @param int $absolute_max Upper bound substituted for "show all". Default 500.
			 */
			$posts_per_page = (int) apply_filters( 'edbs_rest_absolute_max_per_page', 500 );
		} else {
			/**
			 * Filters the maximum number of meetings a single REST request may return.
			 *
			 * Bounds every positive value sent directly to the public endpoint.
			 *
			 * @since 1.0.0
			 *
			 * @param int $max_per_page Maximum posts_per_page. Default 100.
			 */
			$posts_per_page = min( $posts_per_page, (int) apply_filters( 'edbs_rest_max_per_page', 100 ) );
		}

		$args = [
			'post_type'               => 'edbs_meeting',
			'post_status'             => 'publish',
			// A "Password protected" meeting has no real public page for this
			// endpoint to link to (meetings have no content of their own to
			// gate) - the option protects nothing here, so such a meeting is
			// excluded from every list rather than appearing with live
			// agenda/minutes links as if it weren't protected at all.
			'has_password'            => false,
			'posts_per_page'          => $posts_per_page,
			'paged'                   => $page,
			'meta_key'                => 'edbs_meeting_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- required to order results by meeting date.
			// Same-day meetings order by start time before the ID tie-break
			// below: see add_start_time_tie_break().
			'edbs_sort_by_start_time' => true,
			// ID is a tie-break, not a second sort criterion: two meetings
			// sharing the same edbs_meeting_date otherwise have no
			// guaranteed relative order between pages (MySQL doesn't
			// stably order ties under LIMIT/OFFSET), so one could appear on
			// two pages and another on none. MeetingSort::apply_order()
			// rewrites both directions together when order=asc.
			'orderby'                 => [
				'meta_value' => 'DESC', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- required to order results by meeting date.
				'ID'         => 'DESC',
			],
			'meta_query'              => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to filter to posts that have a meeting date set.
				'relation' => 'AND',
				[
					'key'     => 'edbs_meeting_date',
					'compare' => 'EXISTS',
				],
			],
		];

		if ( ! empty( $start_date ) || ! empty( $end_date ) ) {
			// start_date/end_date support arbitrary ranges (e.g. a
			// July-to-June fiscal year) that included_years can't express,
			// so they take priority over it entirely rather than being
			// combined — a caller sending both almost certainly means the
			// explicit range, not an intersection with whole calendar years.
			if ( ! empty( $start_date ) && ! empty( $end_date ) ) {
				$args['meta_query'][] = [
					'key'     => 'edbs_meeting_date',
					'value'   => [ $start_date, $end_date ],
					'compare' => 'BETWEEN',
					'type'    => 'DATE',
				];
			} elseif ( ! empty( $start_date ) ) {
				$args['meta_query'][] = [
					'key'     => 'edbs_meeting_date',
					'value'   => $start_date,
					'compare' => '>=',
					'type'    => 'DATE',
				];
			} else {
				$args['meta_query'][] = [
					'key'     => 'edbs_meeting_date',
					'value'   => $end_date,
					'compare' => '<=',
					'type'    => 'DATE',
				];
			}
		} elseif ( ! empty( $included_years ) ) {
			$years        = explode( ',', $included_years );
			$year_queries = [ 'relation' => 'OR' ];

			foreach ( $years as $year ) {
				$year           = intval( $year );
				$year_queries[] = [
					'key'     => 'edbs_meeting_date',
					'value'   => [ $year . '-01-01', $year . '-12-31' ],
					'compare' => 'BETWEEN',
					'type'    => 'DATE',
				];
			}

			$args['meta_query'][] = $year_queries;
		}

		/**
		 * Filters the WP_Query args before querying meetings.
		 * Pro plugin can add taxonomy queries, additional meta filters, etc.
		 *
		 * @since 1.0.0
		 *
		 * @param array            $args    The WP_Query args.
		 * @param \WP_REST_Request $request The REST request.
		 */
		$args = apply_filters( 'edbs_rest_query_args', $args, $request );

		$query    = new \WP_Query( $args );
		$meetings = [];

		if ( $query->have_posts() ) {
			while ( $query->have_posts() ) {
				$query->the_post();

				$meetings[] = $this->build_meeting_row(
					get_the_ID(),
					[
						'held_date_format'      => $held_date_format,
						'not_held_date_format'  => $not_held_date_format,
						'time_format'           => $time_format,
						'agenda_link_label'     => $agenda_link_label,
						'minutes_link_label'    => $minutes_link_label,
						'open_links_new_window' => $open_links_new_window,
					],
					$request
				);
			}
			wp_reset_postdata();
		}

		$response = [
			'meetings'      => $meetings,
			'max_num_pages' => $query->max_num_pages,
			'current_page'  => $page,
			'total_entries' => $query->found_posts,
			// The effective per-page count actually applied to the query -
			// read back off the query itself (reflects any edbs_rest_query_args
			// or pre_get_posts change to posts_per_page, not just this
			// method's own $posts_per_page local) and distinct from the
			// request's raw posts_per_page param, which may be -1 ("show
			// all") or exceed the edbs_rest_max_per_page cap. The client
			// needs this real value to compute "Showing X to Y of N"
			// correctly (see src/js/defaults/renderInfo.js).
			'per_page'      => (int) $query->get( 'posts_per_page' ),
		];

		/**
		 * Filters the full REST response before it is returned.
		 * Pro plugin can add top-level fields (e.g., available categories).
		 *
		 * @since 1.0.0
		 *
		 * @param array            $response The response data.
		 * @param \WP_REST_Request $request  The REST request.
		 */
		$response = apply_filters( 'edbs_rest_response', $response, $request );

		return rest_ensure_response( $response );
	}

	/**
	 * Builds the public-facing row data for a single meeting post.
	 *
	 * Extracted so Pro plugin features that need the exact same
	 * escaped/formatted output as this endpoint (CSV/PDF export, an iCal
	 * feed, a "most recent meeting" widget) can call this directly instead
	 * of re-implementing the same escaping logic themselves.
	 *
	 * @since 1.0.0
	 *
	 * @param int                   $post_id     The meeting post ID.
	 * @param array                 $format_args {
	 *    Formatting options.
	 *
	 *     @type string $held_date_format      PHP date() format for held meetings.
	 *     @type string $not_held_date_format  PHP date() format for not-held meetings.
	 *     @type string $time_format           PHP date() format for the meeting time. Default 'g:i a'.
	 *     @type string $agenda_link_label     Link text for the agenda link.
	 *     @type string $minutes_link_label    Link text for the minutes link.
	 *     @type bool   $open_links_new_window Whether the agenda/minutes links open in a new window.
	 * }
	 * @param \WP_REST_Request|null $request     The originating REST request, if any.
	 * @return array
	 */
	public function build_meeting_row( int $post_id, array $format_args, ?\WP_REST_Request $request = null ): array {
		$held_date_format     = $format_args['held_date_format'] ?? 'l, F j, Y';
		$not_held_date_format = $format_args['not_held_date_format'] ?? 'F Y';
		$time_format          = MeetingTime::sanitize_format( $format_args['time_format'] ?? '', MeetingTime::DEFAULT_FORMAT );
		$agenda_link_label    = ! empty( $format_args['agenda_link_label'] ) ? $format_args['agenda_link_label'] : __( 'View Agenda', 'boardscribe' );
		$minutes_link_label   = ! empty( $format_args['minutes_link_label'] ) ? $format_args['minutes_link_label'] : __( 'View Minutes', 'boardscribe' );

		$meeting_date     = get_post_meta( $post_id, 'edbs_meeting_date', true );
		$meeting_not_held = (bool) get_post_meta( $post_id, 'edbs_meeting_not_held', true );
		$agenda_url       = get_post_meta( $post_id, 'edbs_agenda_url', true );
		$minutes_url      = get_post_meta( $post_id, 'edbs_minutes_url', true );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional, gated behind WP_DEBUG for troubleshooting date parsing.
			error_log( 'EDBS: Raw meeting date for post ' . $post_id . ': ' . $meeting_date );
		}

		$date_object    = self::parse_date( $meeting_date );
		$formatted_date = $date_object
			? esc_html( $date_object->format( $meeting_not_held ? $not_held_date_format : $held_date_format ) )
			: '<span class="sr-text screen-reader-text">' . esc_html__( 'Date not available', 'boardscribe' ) . '</span>';

		/**
		 * Filters the formatted date string before it's used in the visible date
		 * cell and in the agenda/minutes link aria-labels below. Pro plugin uses
		 * this to substitute a per-meeting text override (e.g. "March Special",
		 * "TBD") for the computed date, honored whenever set regardless of
		 * held/not-held status. Sort order is unaffected — it's driven by the
		 * raw edbs_meeting_date value, not this display string.
		 *
		 * @since 1.0.0
		 *
		 * @param string $formatted_date   The computed/escaped date display string.
		 * @param int    $post_id          The post ID.
		 * @param bool   $meeting_not_held Whether the meeting is marked not held.
		 */
		$filtered_date = apply_filters( 'edbs_meeting_formatted_date', $formatted_date, $post_id, $meeting_not_held );

		// A callback that replaced the computed date (Pro's Date display
		// override) supplied the author's complete wording for it, so the time
		// is only shown with a date this method computed itself. Compared on the
		// raw filter result, before wp_kses_post() below can alter it.
		$date_is_computed = $date_object && $filtered_date === $formatted_date;
		$formatted_date   = is_string( $filtered_date ) ? wp_kses_post( $filtered_date ) : $formatted_date;

		// Only a meeting that has a time gets a `time` key, so the row of every
		// untimed meeting is exactly what it was before meeting times existed.
		$time_markup = '';

		if ( $date_is_computed && ! $meeting_not_held ) {
			$times       = MeetingTime::get( $post_id );
			$time_markup = MeetingTime::markup( $times['start'], $times['end'], $time_format );

			if ( '' !== $time_markup ) {
				/**
				 * Filters the escaped markup for a meeting's time, shown under its date.
				 *
				 * @since 1.2.0
				 *
				 * @param string $time_markup The time markup (one or two <time> elements).
				 * @param int    $post_id     The meeting post ID.
				 * @param string $start       The start time as HH:MM, or ''.
				 * @param string $end         The end time as HH:MM, or ''.
				 */
				$time_markup = apply_filters( 'edbs_meeting_formatted_time', $time_markup, $post_id, $times['start'], $times['end'] );
				$time_markup = is_string( $time_markup ) ? wp_kses( $time_markup, MeetingTime::allowed_html() ) : '';
			}
		}

		$open_links_new_window = ! empty( $format_args['open_links_new_window'] );
		$meeting_title         = (string) get_the_title( $post_id );

		/**
		 * Filters the built agenda link markup. A callback that rebuilds the
		 * anchor from scratch (the entire point of this filter) previously
		 * had no way to know $open_links_new_window was enabled, so it
		 * silently discarded that setting - the extra args are additive and
		 * don't change behavior for a callback that only reads the first.
		 * $formatted_date is included so such a callback can call
		 * build_link() itself with the same (possibly filtered, via
		 * edbs_meeting_formatted_date) date used above, rather than
		 * reformatting the date itself and risking drift from that filter.
		 *
		 * @since 1.0.0
		 *
		 * @param string $link                  The built `<a>` markup.
		 * @param string $agenda_url            The raw agenda URL.
		 * @param string $agenda_link_label     The link's visible text.
		 * @param bool   $open_links_new_window Whether the link opens in a new window.
		 * @param int    $post_id               The meeting post ID.
		 * @param string $formatted_date        The formatted date string used to build $link.
		 * @param string $time_markup           The meeting time markup ('' when it has none); pass it as
		 *                                      build_link()'s fifth argument to keep it in the aria-label.
		 * @param string $meeting_title         The meeting's title, unescaped; pass it as build_link()'s
		 *                                      sixth argument to keep it in the aria-label.
		 */
		$agenda_item = $agenda_url
			? apply_filters(
				'edbs_agenda_link',
				self::build_link( $agenda_url, $agenda_link_label, $formatted_date, $open_links_new_window, $time_markup, $meeting_title ),
				$agenda_url,
				$agenda_link_label,
				$open_links_new_window,
				$post_id,
				$formatted_date,
				$time_markup,
				$meeting_title
			)
			: '<span class="sr-text screen-reader-text">' . esc_html__( 'Agenda not available', 'boardscribe' ) . '</span>';

		/**
		 * Filters the built minutes link markup. See edbs_agenda_link above.
		 *
		 * @since 1.0.0
		 *
		 * @param string $link                  The built `<a>` markup.
		 * @param string $minutes_url           The raw minutes URL.
		 * @param string $minutes_link_label    The link's visible text.
		 * @param bool   $open_links_new_window Whether the link opens in a new window.
		 * @param int    $post_id               The meeting post ID.
		 * @param string $formatted_date        The formatted date string used to build $link.
		 * @param string $time_markup           The meeting time markup ('' when it has none); pass it as
		 *                                      build_link()'s fifth argument to keep it in the aria-label.
		 * @param string $meeting_title         The meeting's title, unescaped; pass it as build_link()'s
		 *                                      sixth argument to keep it in the aria-label.
		 */
		$minutes_item = $minutes_url
			? apply_filters(
				'edbs_minutes_link',
				self::build_link( $minutes_url, $minutes_link_label, $formatted_date, $open_links_new_window, $time_markup, $meeting_title ),
				$minutes_url,
				$minutes_link_label,
				$open_links_new_window,
				$post_id,
				$formatted_date,
				$time_markup,
				$meeting_title
			)
			: '<span class="sr-text screen-reader-text">' . esc_html__( 'Minutes not available', 'boardscribe' ) . '</span>';

		$row = [
			'title'   => esc_html( $meeting_title ),
			'date'    => $formatted_date,
			'agenda'  => $meeting_not_held ? esc_html__( 'Meeting not held', 'boardscribe' ) : $agenda_item,
			'minutes' => $minutes_item,
		];

		if ( '' !== $time_markup ) {
			$row['time'] = $time_markup;
		}

		/**
		 * Filters a single meeting row before it is added to the response.
		 * Pro plugin can add extra fields (e.g., category, attachments).
		 *
		 * @since 1.0.0
		 *
		 * @param array                  $row     The meeting row data.
		 * @param int                    $post_id The post ID.
		 * @param \WP_REST_Request|null $request  The REST request, if any.
		 */
		return apply_filters( 'edbs_meeting_row_data', $row, $post_id, $request );
	}

	/**
	 * Builds one agenda/minutes anchor tag. When $new_window is true, adds
	 * target="_blank" and an aria-label suffix warning screen reader users
	 * before they activate it, per WCAG 3.2.2 / Technique H83 — accessibility-checker's
	 * own link_blank rule flags target="_blank" without this warning.
	 *
	 * Public so Pro (or another plugin building its own row output, e.g. a
	 * CSV/PDF export or iCal feed) can reuse the exact same link markup
	 * instead of re-implementing this escaping/aria-label logic - see this
	 * repo's own AGENTS.md note on why extracted per-row formatting logic
	 * should be public.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url            The agenda/minutes URL.
	 * @param string $label          Visible link text.
	 * @param string $formatted_date Escaped, formatted meeting date (used in the aria-label).
	 * @param bool   $new_window     Whether to open the link in a new window/tab.
	 * @param string $time_markup    Escaped time markup for the meeting (used in the aria-label, after the date), or ''. Added in 1.2.0.
	 * @param string $title          The meeting's title, unescaped, or ''. When set, the aria-label names the meeting ("View Minutes for Committee of the Whole on February 26, 2025") so same-day meetings with different titles get different names. Added in 1.2.1.
	 * @return string
	 */
	public static function build_link( string $url, string $label, string $formatted_date, bool $new_window, string $time_markup = '', string $title = '' ): string {
		// $formatted_date arrives esc_html()'d (and possibly wp_kses_post()'d,
		// via Pro's edbs_meeting_formatted_date override) - decoding entities
		// back to raw characters before stripping tags avoids double-escaping
		// once esc_attr() below runs over the assembled aria-label. Otherwise
		// a raw apostrophe in an overridden date string (e.g. "Mayor's
		// Special") round-trips as the literal text "&#039;s" once a browser
		// decodes the attribute value, instead of an apostrophe.
		$date_for_label = wp_strip_all_tags( html_entity_decode( $formatted_date, ENT_QUOTES, get_bloginfo( 'charset' ) ) );

		$plain_date     = $date_for_label;
		$time_for_label = wp_strip_all_tags( html_entity_decode( $time_markup, ENT_QUOTES, get_bloginfo( 'charset' ) ) );

		if ( '' !== $time_for_label ) {
			/* translators: 1: meeting date, 2: meeting time or time range, e.g. "5:00 pm to 7:00 pm". Tells apart links for meetings on the same day. */
			$date_for_label = sprintf( __( '%1$s, %2$s', 'boardscribe' ), $date_for_label, $time_for_label );
		}

		// Decoded the same way as the date, so entity-encoded text on one side ("&amp;") still matches the other.
		$title_for_label = trim( wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES, get_bloginfo( 'charset' ) ) ) );

		if ( '' !== $title_for_label ) {
			if ( '' !== $plain_date && 1 === preg_match( '/(?<!\p{N})' . preg_quote( $plain_date, '/' ) . '(?!\p{N})/iu', $title_for_label ) ) {
				// The title already carries the whole date, not just a prefix of it like "March 1" in "March 12". Only digits count as a boundary violation so a date beside unspaced text ("2026/03/12定例会") still matches (e.g. the auto-generated "Board Meeting - {date}"), so don't say it twice.
				$date_for_label = '' !== $time_for_label ? $title_for_label . ', ' . $time_for_label : $title_for_label;
			} else {
				/* translators: 1: meeting title, 2: meeting date (and time), e.g. "Committee of the Whole on February 26, 2025". */
				$date_for_label = sprintf( __( '%1$s on %2$s', 'boardscribe' ), $title_for_label, $date_for_label );
			}
		}

		$aria_label = $new_window
			/* translators: 1: link label e.g. "View Agenda", 2: meeting date. Keep the parenthetical wording's key phrase ("new window"/"new tab"/"new document") consistent with what accessibility-checker's link_blank rule looks for in this locale, since that plugin's check runs against this same translated string. */
			? sprintf( __( '%1$s for %2$s (opens in a new window)', 'boardscribe' ), $label, $date_for_label )
			/* translators: 1: link label e.g. "View Agenda", 2: meeting date */
			: sprintf( __( '%1$s for %2$s', 'boardscribe' ), $label, $date_for_label );

		return '<a href="' . esc_url( $url ) . '"'
			. ( $new_window ? ' target="_blank" rel="noopener noreferrer"' : '' )
			. ' aria-label="' . esc_attr( $aria_label ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Validates that a date format string only contains recognized PHP
	 * date() format characters and safe literal separators.
	 *
	 * Rejects backslashes so a caller cannot force otherwise-reserved
	 * format characters to be output as literal text via DateTime's
	 * escape syntax. Also caps the length to avoid feeding pathologically
	 * long strings into DateTime::format() once per result row.
	 *
	 * Requires at least one character: an empty string would otherwise
	 * pass (trivially matching zero repetitions) and silently produce a
	 * blank date instead of falling back to the field's own default -
	 * notably when sanitize_text_field() strips a disallowed value like
	 * "<script>" down to "" before it ever reaches this check.
	 *
	 * No type hint on $value: REST validate_callbacks can receive
	 * non-string raw request values (e.g. an array from a repeated query
	 * param), and a strict type hint would throw a TypeError instead of
	 * just failing validation.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value The raw held_date_format/not_held_date_format value.
	 * @return bool
	 */
	public static function validate_date_format( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		return strlen( $value ) <= 32 && (bool) preg_match( '/^[A-Za-z0-9\/\-.: ,]+$/', $value );
	}

	/**
	 * Attempts to parse a date string using multiple common formats.
	 *
	 * Supports Y-m-d (native/ISO), Ymd (ACF default), d/m/Y and m/d/Y
	 * to handle data previously stored by ACF with varying format settings.
	 *
	 * Each format's shape is checked with a strict regex before construction,
	 * and its extracted day/month/year validated with checkdate(), rather
	 * than handed straight to DateTime::createFromFormat(). That function is
	 * lenient about out-of-range values within a format (e.g. month 15 rolls
	 * over into the next year instead of failing), so trying d/m/Y before
	 * m/d/Y could otherwise silently misdate an m/d/Y value with day > 12 -
	 * e.g. "03/15/2023" (March 15) rolling over to 2024-03-03 under d/m/Y
	 * before m/d/Y is ever tried. Validating first means only a format whose
	 * components are genuinely in range is ever accepted.
	 *
	 * Public and static so Pro features that derive values from the raw
	 * edbs_meeting_date meta (e.g. year grouping) parse the stored value
	 * with the exact same format list as this endpoint, instead of
	 * maintaining a copy that could silently diverge.
	 *
	 * @since 1.0.0
	 *
	 * @param string $date_string The raw date string from post meta.
	 * @return \DateTime|null
	 */
	public static function parse_date( string $date_string ): ?\DateTime {
		if ( empty( $date_string ) ) {
			return null;
		}

		// [ format => [ regex, day group, month group, year group ] ].
		// Groups are fixed-width to match what each format's picker actually
		// stores (zero-padded day/month, 4-digit year) - not a general date
		// parser, just enough to disambiguate this plugin's own legacy
		// storage formats.
		$formats = [
			'Y-m-d' => [ '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})$/', 'day', 'month', 'year' ],
			'Ymd'   => [ '/^(?<year>\d{4})(?<month>\d{2})(?<day>\d{2})$/', 'day', 'month', 'year' ],
			'd/m/Y' => [ '/^(?<day>\d{2})\/(?<month>\d{2})\/(?<year>\d{4})$/', 'day', 'month', 'year' ],
			'm/d/Y' => [ '/^(?<month>\d{2})\/(?<day>\d{2})\/(?<year>\d{4})$/', 'day', 'month', 'year' ],
		];

		foreach ( $formats as $format => [ $regex, $day_key, $month_key, $year_key ] ) {
			if ( ! preg_match( $regex, $date_string, $matches ) ) {
				continue;
			}

			if ( ! checkdate( (int) $matches[ $month_key ], (int) $matches[ $day_key ], (int) $matches[ $year_key ] ) ) {
				continue;
			}

			$date = \DateTime::createFromFormat( $format, $date_string );
			if ( false !== $date ) {
				return $date;
			}
		}

		return null;
	}
}
