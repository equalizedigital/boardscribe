<?php
/**
 * Tests for the optional `time` key on BoardScribeEndpoint::build_meeting_row()
 * rows, and the time_format route argument.
 *
 * @package EqualizeDigital\BoardScribe
 */

use EqualizeDigital\BoardScribe\REST\BoardScribeEndpoint;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Covers when a row carries a time, what it looks like, and what must not
 * change when it does.
 */
class BoardScribeEndpointTimeRowTest extends TestCase {

	/**
	 * Format args matching the REST route's shape.
	 *
	 * @var array<string, string>
	 */
	private array $format_args = [
		'held_date_format'     => 'Y/m/d',
		'not_held_date_format' => 'Y/m',
		'agenda_link_label'    => 'View Agenda',
		'minutes_link_label'   => 'View Minutes',
	];

	/**
	 * Creates a meeting with the given meta.
	 *
	 * @param array $meta Meta key/value pairs.
	 * @return int The post ID.
	 */
	private function create_meeting( array $meta = [] ): int {
		$post_id = self::factory()->post->create(
			[
				'post_type'  => 'edbs_meeting',
				'post_title' => 'Regular Meeting',
			]
		);

		$meta = array_merge( [ 'edbs_meeting_date' => '2026-03-12' ], $meta );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}

		return $post_id;
	}

	/**
	 * Builds the row for a meeting.
	 *
	 * @param int   $post_id     Meeting ID.
	 * @param array $format_args Extra format args.
	 * @return array
	 */
	private function row( int $post_id, array $format_args = [] ): array {
		return ( new BoardScribeEndpoint() )->build_meeting_row( $post_id, array_merge( $this->format_args, $format_args ) );
	}

	/**
	 * A meeting with a start time carries one <time> element.
	 */
	public function test_start_time_only(): void {
		$row = $this->row( $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] ) );

		$this->assertSame( '<time datetime="17:00">5:00 pm</time>', $row['time'] );
	}

	/**
	 * A start and end time read as a range.
	 */
	public function test_start_and_end_time(): void {
		$row = $this->row(
			$this->create_meeting(
				[
					'edbs_meeting_start_time' => '17:00',
					'edbs_meeting_end_time'   => '19:30',
				]
			)
		);

		$this->assertSame( '<time datetime="17:00">5:00 pm</time> to <time datetime="19:30">7:30 pm</time>', $row['time'] );
	}

	/**
	 * An end time without a start time is still shown.
	 */
	public function test_end_time_only(): void {
		$row = $this->row( $this->create_meeting( [ 'edbs_meeting_end_time' => '19:00' ] ) );

		$this->assertSame( 'Ends <time datetime="19:00">7:00 pm</time>', $row['time'] );
	}

	/**
	 * The time_format arg formats the time; an empty one falls back to the default.
	 */
	public function test_time_format_arg(): void {
		$id = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:05' ] );

		$this->assertSame( '<time datetime="17:05">17:05</time>', $this->row( $id, [ 'time_format' => 'H:i' ] )['time'] );
		$this->assertSame( '<time datetime="17:05">5:05 pm</time>', $this->row( $id, [ 'time_format' => '' ] )['time'] );
	}

	/**
	 * A time_format that isn't a plain time format (one that would print the
	 * server's timezone) falls back to the default when the row is built
	 * directly, not only through the route.
	 */
	public function test_invalid_time_format_falls_back_to_the_default(): void {
		$id = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:05' ] );

		$this->assertSame( '<time datetime="17:05">5:05 pm</time>', $this->row( $id, [ 'time_format' => 'T e Y' ] )['time'] );
	}

	/**
	 * Pulls the aria-label out of an agenda or minutes link.
	 *
	 * @param string $link The link markup.
	 * @return string
	 */
	private function label( string $link ): string {
		preg_match( '/aria-label="([^"]*)"/', $link, $matches );

		return html_entity_decode( $matches[1] ?? '' );
	}

	/**
	 * Link meta used by the label tests.
	 *
	 * @var array<string, string>
	 */
	private array $links = [
		'edbs_agenda_url'  => 'https://example.com/a.pdf',
		'edbs_minutes_url' => 'https://example.com/m.pdf',
	];

	/**
	 * The date string is unchanged by a time, and the agenda/minutes link
	 * labels carry it so same-day meetings are told apart.
	 */
	public function test_link_labels_include_the_time_and_the_date_does_not(): void {
		$plain = $this->row( $this->create_meeting( $this->links ) );
		$timed = $this->row(
			$this->create_meeting(
				array_merge(
					$this->links,
					[
						'edbs_meeting_start_time' => '17:00',
						'edbs_meeting_end_time'   => '19:00',
					]
				)
			)
		);

		$this->assertSame( $plain['date'], $timed['date'] );
		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12', $this->label( $plain['agenda'] ) );
		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12, 5:00 pm to 7:00 pm', $this->label( $timed['agenda'] ) );
		$this->assertSame( 'View Minutes for Regular Meeting on 2026/03/12, 5:00 pm to 7:00 pm', $this->label( $timed['minutes'] ) );
	}

	/**
	 * hide_time hides the visible time on the client only. The server never
	 * receives it, and the link labels keep the time on purpose so same-day
	 * meetings can be told apart; the row still carries `time` for any template.
	 */
	public function test_hide_time_does_not_remove_the_time_from_link_labels(): void {
		$row = $this->row(
			$this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '17:00' ] ) ),
			[ 'hide_time' => true ]
		);

		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12, 5:00 pm', $this->label( $row['agenda'] ) );
		$this->assertArrayHasKey( 'time', $row );
	}

	/**
	 * A callback on edbs_agenda_link / edbs_minutes_link that rebuilds the anchor
	 * with build_link() can keep the time by passing the filter's seventh and eighth arguments.
	 */
	public function test_link_filters_pass_the_time_markup_so_a_rebuilt_link_keeps_it(): void {
		$callback = static function ( $link, $url, $label, $new_window, $post_id, $formatted_date, $time_markup, $meeting_title ) {
			return BoardScribeEndpoint::build_link( $url, $label, $formatted_date, $new_window, $time_markup, $meeting_title );
		};
		add_filter( 'edbs_agenda_link', $callback, 10, 8 );
		add_filter( 'edbs_minutes_link', $callback, 10, 8 );

		$row = $this->row( $this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '17:00' ] ) ) );

		remove_filter( 'edbs_agenda_link', $callback, 10 );
		remove_filter( 'edbs_minutes_link', $callback, 10 );

		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12, 5:00 pm', $this->label( $row['agenda'] ) );
		$this->assertSame( 'View Minutes for Regular Meeting on 2026/03/12, 5:00 pm', $this->label( $row['minutes'] ) );
	}

	/**
	 * A start time alone is used as is.
	 */
	public function test_link_label_with_a_start_time_only(): void {
		$row = $this->row( $this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '09:00' ] ) ) );

		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12, 9:00 am', $this->label( $row['agenda'] ) );
	}

	/**
	 * Same-day, same-time meetings with different titles get different labels (PRO-1755).
	 */
	public function test_same_day_meetings_with_different_titles_get_different_link_labels(): void {
		$first  = $this->create_meeting( $this->links );
		$second = $this->create_meeting( $this->links );
		wp_update_post(
			[
				'ID'         => $second,
				'post_title' => 'Committee of the Whole',
			]
		);

		$this->assertNotSame( $this->label( $this->row( $first )['minutes'] ), $this->label( $this->row( $second )['minutes'] ) );
		$this->assertSame( 'View Minutes for Committee of the Whole on 2026/03/12', $this->label( $this->row( $second )['minutes'] ) );
	}

	/**
	 * A title that already contains the date is not followed by the date again.
	 */
	public function test_link_label_does_not_repeat_a_date_the_title_has(): void {
		$link = BoardScribeEndpoint::build_link( 'https://example.com/m.pdf', 'View Minutes', 'March 12, 2026', false, '', 'Board Meeting - March 12, 2026' );

		$this->assertSame( 'View Minutes for Board Meeting - March 12, 2026', $this->label( $link ) );
	}

	/**
	 * Entity-encoded text in the title still matches the same text in the date.
	 */
	public function test_link_label_matches_a_title_date_with_entities(): void {
		$link = BoardScribeEndpoint::build_link( 'https://example.com/m.pdf', 'View Minutes', 'March 12 &amp; 13, 2026', false, '', 'Board Meeting - March 12 &amp; 13, 2026' );

		$this->assertSame( 'View Minutes for Board Meeting - March 12 & 13, 2026', $this->label( $link ) );
	}

	/**
	 * A date that is only the start of a longer number in the title is still shown.
	 */
	public function test_link_label_keeps_a_date_that_is_only_a_prefix_of_the_title_text(): void {
		$link = BoardScribeEndpoint::build_link( 'https://example.com/m.pdf', 'View Minutes', 'March 1', false, '5:00 pm', 'Board Meeting - March 12' );

		$this->assertSame( 'View Minutes for Board Meeting - March 12 on March 1, 5:00 pm', $this->label( $link ) );
	}

	/**
	 * A date written directly against unspaced text (e.g. Japanese) is still recognised.
	 */
	public function test_link_label_matches_a_date_next_to_unspaced_text(): void {
		$link = BoardScribeEndpoint::build_link( 'https://example.com/m.pdf', 'View Minutes', '2026/03/12', false, '', '2026/03/12定例会' );

		$this->assertSame( 'View Minutes for 2026/03/12定例会', $this->label( $link ) );
	}

	/**
	 * Two meetings on one day get different link labels.
	 */
	public function test_same_day_meetings_get_different_link_labels(): void {
		$morning = $this->row( $this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '09:00' ] ) ) );
		$evening = $this->row( $this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '18:00' ] ) ) );

		$this->assertNotSame( $this->label( $morning['agenda'] ), $this->label( $evening['agenda'] ) );
		$this->assertNotSame( $this->label( $morning['minutes'] ), $this->label( $evening['minutes'] ) );
	}

	/**
	 * The new-window warning still ends the label.
	 */
	public function test_new_window_label_keeps_its_suffix_after_the_time(): void {
		$row = $this->row(
			$this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '17:00' ] ) ),
			[ 'open_links_new_window' => true ]
		);

		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12, 5:00 pm (opens in a new window)', $this->label( $row['agenda'] ) );
	}

	/**
	 * A replaced date, or a time the filter removed, adds nothing to the label.
	 */
	public function test_label_has_no_time_when_the_row_has_none(): void {
		$id     = $this->create_meeting( array_merge( $this->links, [ 'edbs_meeting_start_time' => '17:00' ] ) );
		$filter = static fn() => 'TBD';
		add_filter( 'edbs_meeting_formatted_date', $filter );
		$replaced = $this->row( $id );
		remove_filter( 'edbs_meeting_formatted_date', $filter );

		add_filter( 'edbs_meeting_formatted_time', '__return_empty_string' );
		$removed = $this->row( $id );
		remove_filter( 'edbs_meeting_formatted_time', '__return_empty_string' );

		$this->assertSame( 'View Agenda for Regular Meeting on TBD', $this->label( $replaced['agenda'] ) );
		$this->assertSame( 'View Agenda for Regular Meeting on 2026/03/12', $this->label( $removed['agenda'] ) );
	}

	/**
	 * A meeting with no time, or only invalid stored values, has no time key.
	 */
	public function test_no_time_key_without_a_valid_time(): void {
		$this->assertArrayNotHasKey( 'time', $this->row( $this->create_meeting() ) );

		// Legacy or direct-database junk: written around the sanitizers.
		global $wpdb;
		$id = $this->create_meeting();
		$wpdb->insert(
			$wpdb->postmeta,
			[
				'post_id'    => $id,
				'meta_key'   => 'edbs_meeting_start_time', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'soon', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		$this->assertArrayNotHasKey( 'time', $this->row( $id ) );
	}

	/**
	 * A not-held meeting has no time, however it was set.
	 */
	public function test_not_held_meeting_has_no_time(): void {
		$row = $this->row(
			$this->create_meeting(
				[
					'edbs_meeting_not_held'   => '1',
					'edbs_meeting_start_time' => '17:00',
				]
			)
		);

		$this->assertArrayNotHasKey( 'time', $row );
	}

	/**
	 * A missing or unparseable date leaves the "not available" placeholder
	 * alone, with no time beside it.
	 */
	public function test_undated_meeting_has_no_time(): void {
		foreach ( [ 'garbage', '' ] as $date ) {
			$row = $this->row(
				$this->create_meeting(
					[
						'edbs_meeting_date'       => $date,
						'edbs_meeting_start_time' => '17:00',
					]
				)
			);

			$this->assertArrayNotHasKey( 'time', $row, "date '{$date}'" );
		}
	}

	/**
	 * When a filter replaces the date (Pro's Date display override), the time
	 * is not added to wording the author chose in full.
	 */
	public function test_replaced_date_has_no_time(): void {
		$id     = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );
		$filter = static fn() => 'TBD';
		add_filter( 'edbs_meeting_formatted_date', $filter );

		$row = $this->row( $id );

		remove_filter( 'edbs_meeting_formatted_date', $filter );

		$this->assertSame( 'TBD', $row['date'] );
		$this->assertArrayNotHasKey( 'time', $row );
	}

	/**
	 * A filter that returns the date unchanged does not suppress the time.
	 */
	public function test_unchanged_date_filter_keeps_the_time(): void {
		$id     = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );
		$filter = static fn( $date ) => $date;
		add_filter( 'edbs_meeting_formatted_date', $filter );

		$row = $this->row( $id );

		remove_filter( 'edbs_meeting_formatted_date', $filter );

		$this->assertArrayHasKey( 'time', $row );
	}

	/**
	 * The time markup filter can change what is shown, and is sanitized after.
	 */
	public function test_time_filter_output_is_sanitized(): void {
		$id     = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );
		$filter = static fn() => '<strong>Evening</strong><script>alert(1)</script>';
		add_filter( 'edbs_meeting_formatted_time', $filter );

		$row = $this->row( $id );

		remove_filter( 'edbs_meeting_formatted_time', $filter );

		$this->assertSame( '<strong>Evening</strong>alert(1)', $row['time'] );
	}

	/**
	 * The time filter can drop the time entirely.
	 */
	public function test_time_filter_can_remove_the_time(): void {
		$id = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );
		add_filter( 'edbs_meeting_formatted_time', '__return_empty_string' );

		$row = $this->row( $id );

		remove_filter( 'edbs_meeting_formatted_time', '__return_empty_string' );

		$this->assertArrayNotHasKey( 'time', $row );
	}

	/**
	 * The edbs_meeting_row_data filter sees the time key.
	 */
	public function test_row_data_filter_receives_the_time(): void {
		$id       = $this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );
		$seen     = null;
		$callback = static function ( array $row ) use ( &$seen ): array {
			$seen = $row['time'] ?? null;
			return $row;
		};
		add_filter( 'edbs_meeting_row_data', $callback );

		$this->row( $id );

		remove_filter( 'edbs_meeting_row_data', $callback );

		$this->assertSame( '<time datetime="17:00">5:00 pm</time>', $seen );
	}

	/**
	 * The time_format route arg accepts a valid format and rejects one with a
	 * date or timezone character, and omitting it works (older callers).
	 */
	public function test_route_time_format_arg(): void {
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );

		$request = new \WP_REST_Request( 'GET', '/edbs/v1/boardscribe' );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		$request = new \WP_REST_Request( 'GET', '/edbs/v1/boardscribe' );
		$request->set_param( 'time_format', 'H:i' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '<time datetime="17:00">17:00</time>', $response->get_data()['meetings'][0]['time'] );

		$request = new \WP_REST_Request( 'GET', '/edbs/v1/boardscribe' );
		$request->set_param( 'time_format', 'g:i a T' );
		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
	}
	/**
	 * An empty time_format param is accepted and means "use the default". The
	 * front-end request builder sends '' for a config key an instance doesn't
	 * have (e.g. a cached page whose shortcode HTML predates the setting), and
	 * WordPress validates a REST arg before sanitizing it, so rejecting '' would
	 * stop every list on the site loading. The date format args still reject it,
	 * as they always have.
	 */
	public function test_route_accepts_an_empty_time_format(): void {
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->create_meeting();
		$this->create_meeting( [ 'edbs_meeting_start_time' => '17:00' ] );

		$request = new \WP_REST_Request( 'GET', '/edbs/v1/boardscribe' );
		$request->set_param( 'time_format', '' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$meetings = $response->get_data()['meetings'];
		$this->assertCount( 2, $meetings );
		$this->assertSame( '<time datetime="17:00">5:00 pm</time>', $meetings[0]['time'] ?? $meetings[1]['time'] );
		$this->assertCount( 1, array_filter( $meetings, static fn( $row ) => isset( $row['time'] ) ), 'Only the timed meeting has a time key.' );
	}

	/**
	 * The posts_clauses callback is untyped: a core filter fired with other
	 * arguments must pass straight through, not throw.
	 */
	public function test_tie_break_callback_ignores_foreign_arguments(): void {
		$endpoint = new BoardScribeEndpoint();

		$this->assertSame( 'x', $endpoint->add_start_time_tie_break( 'x' ) );
		$this->assertSame( [ 'orderby' => 'a' ], $endpoint->add_start_time_tie_break( [ 'orderby' => 'a' ], null ) );
		$this->assertSame( [ 'orderby' => 'a' ], $endpoint->add_start_time_tie_break( [ 'orderby' => 'a' ], new \WP_Query() ) );
	}
}
