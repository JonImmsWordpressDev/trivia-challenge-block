<?php
/**
 * API Handler Class
 *
 * Handles API requests to Open Trivia Database with caching
 *
 * @package TriviaChallenge
 */

namespace TriviaChallenge;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API Handler class
 */
class Trivia_Challenge_API {
	/**
	 * API Base URL
	 *
	 * @var string
	 */
	const API_BASE_URL = 'https://opentdb.com/api.php';

	/**
	 * Open Trivia DB question count URL
	 *
	 * @var string
	 */
	const API_COUNT_URL = 'https://opentdb.com/api_count.php';

	/**
	 * Category mapping
	 *
	 * @var array
	 */
	const CATEGORY_MAP = array(
		'mixed'        => null,
		'science'      => 17,
		'history'      => 23,
		'geography'    => 22,
		'entertainment' => 11,
		'sports'       => 21,
		'general'      => 9,
		'computers'    => 18,
		'mathematics'  => 19,
		'mythology'    => 20,
		'animals'      => 27,
	);

	/**
	 * Questions to request from Open Trivia DB for a cached pool (its per-call maximum).
	 *
	 * @var int
	 */
	const POOL_SIZE = 50;

	/**
	 * Seconds Open Trivia DB wants between requests from one IP.
	 *
	 * @var int
	 */
	const RATE_LIMIT_WAIT = 5;

	/**
	 * Option holding the cache generation, which clear_cache() bumps.
	 *
	 * @var string
	 */
	const CACHE_GEN_OPTION = 'trivia_challenge_cache_gen';

	/**
	 * Initialize the API handler
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
	}

	/**
	 * Register REST API routes
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'trivia-challenge/v1',
			'/questions',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_questions' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'category'   => array(
						'required'          => false,
						'default'           => 'mixed',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_category' ),
					),
					'difficulty' => array(
						'required'          => false,
						'default'           => 'medium',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_difficulty' ),
					),
					'amount'     => array(
						'required'          => false,
						'default'           => 10,
						'sanitize_callback' => 'absint',
						'validate_callback' => array( __CLASS__, 'validate_amount' ),
					),
				),
			)
		);

		register_rest_route(
			'trivia-challenge/v1',
			'/clear-cache',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'clear_cache' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	/**
	 * Validate category parameter
	 *
	 * @param string $param Category parameter.
	 * @return bool
	 */
	public static function validate_category( $param ): bool {
		return array_key_exists( $param, self::CATEGORY_MAP );
	}

	/**
	 * Validate difficulty parameter
	 *
	 * @param string $param Difficulty parameter.
	 * @return bool
	 */
	public static function validate_difficulty( $param ): bool {
		return in_array( $param, array( 'easy', 'medium', 'hard', 'any' ), true );
	}

	/**
	 * Validate amount parameter
	 *
	 * @param int $param Amount parameter.
	 * @return bool
	 */
	public static function validate_amount( $param ): bool {
		return $param >= 1 && $param <= 50;
	}

	/**
	 * Get questions from API or cache
	 *
	 * A pool of questions is cached per category and difficulty, and each request
	 * gets a random selection from it, so a replay does not repeat the last quiz.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_questions( $request ) {
		$category   = $request->get_param( 'category' );
		$difficulty = $request->get_param( 'difficulty' );
		$amount     = $request->get_param( 'amount' );

		$cache_key = self::cache_key( 'pool', $category, $difficulty );
		$pool      = get_transient( $cache_key );
		$cached    = is_array( $pool ) && count( $pool ) >= $amount;

		if ( ! $cached ) {
			$pool = self::fetch_pool( $category, $difficulty, $amount );

			if ( is_wp_error( $pool ) ) {
				return $pool;
			}

			$settings       = Trivia_Challenge_Admin::get_settings();
			$cache_hours    = max( 1, absint( $settings['cache_duration'] ) );
			$cache_duration = apply_filters( 'trivia_challenge_api_cache_duration', $cache_hours * HOUR_IN_SECONDS );
			set_transient( $cache_key, $pool, $cache_duration );
		}

		return new \WP_REST_Response(
			array(
				'success' => true,
				'data'    => self::pick_questions( $pool, $difficulty, $amount ),
				'cached'  => $cached,
			),
			200
		);
	}

	/**
	 * Fetch a question pool for a category and difficulty
	 *
	 * Asks for a full pool first. Some category and difficulty pairs have fewer
	 * questions than that, so Open Trivia DB answers "not enough results"; for
	 * those pairs the largest pool they can fill is fetched instead, and that size
	 * is remembered for a week so later fetches go straight to it. A size the
	 * pair cannot fill even then is also remembered for a week, so a request for
	 * that many questions or more is refused without calling Open Trivia DB again.
	 *
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @param int    $amount     Number of questions the quiz needs.
	 * @return array|WP_Error
	 */
	private static function fetch_pool( $category, $difficulty, $amount ) {
		// Hard mode fetches extra so the long-question filter has some to choose
		// from, capped at the Open Trivia DB limit of 50.
		$small_size = 'hard' === $difficulty ? min( self::POOL_SIZE, max( 15, $amount + 5 ) ) : $amount;
		$small_key  = self::cache_key( 'small', $category, $difficulty );
		$known_size = get_transient( $small_key );
		$short_key  = self::cache_key( 'short', $category, $difficulty );
		$short_size = get_transient( $short_key );

		if ( false !== $short_size && $small_size >= (int) $short_size ) {
			return self::not_enough_questions();
		}

		if ( false !== $known_size ) {
			// Older versions stored 1 here, which means the quiz size.
			$size = max( $small_size, (int) $known_size );
			$pool = self::fetch_with_retry( $category, $difficulty, $size );

			if ( $size > $small_size && is_wp_error( $pool ) && 'not_enough_questions' === $pool->get_error_code() ) {
				delete_transient( $small_key );
				$pool = self::fetch_with_retry( $category, $difficulty, $small_size );
			}

			self::remember_short_size( $pool, $short_key, $small_size );

			return $pool;
		}

		$pool = self::fetch_with_retry( $category, $difficulty, self::POOL_SIZE );

		if ( ! is_wp_error( $pool ) || 'not_enough_questions' !== $pool->get_error_code() ) {
			return $pool;
		}

		// Try the most questions the pair has, then half that (the count includes
		// true/false questions, which the quiz does not use), then the quiz size.
		// A size of 50 or more already failed as the probe, so it is skipped.
		$available = self::count_available( $category, $difficulty );
		$sizes     = array_unique(
			array_filter(
				array_map(
					function ( $size ) {
						return $size < self::POOL_SIZE ? $size : 0;
					},
					array( $available, intdiv( $available, 2 ) )
				),
				function ( $size ) use ( $small_size ) {
					return $size > $small_size;
				}
			)
		);
		$sizes[]   = $small_size;

		foreach ( $sizes as $size ) {
			$pool = self::fetch_with_retry( $category, $difficulty, $size );

			if ( ! is_wp_error( $pool ) ) {
				set_transient( $small_key, $size, WEEK_IN_SECONDS );
				return $pool;
			}

			if ( 'not_enough_questions' !== $pool->get_error_code() ) {
				return $pool;
			}
		}

		set_transient( $small_key, $small_size, WEEK_IN_SECONDS );
		self::remember_short_size( $pool, $short_key, $small_size );

		return $pool;
	}

	/**
	 * Remember the smallest size a pair could not fill, after a fetch of that size
	 *
	 * @param array|WP_Error $pool      Result of the fetch.
	 * @param string         $short_key Transient name.
	 * @param int            $size      Number of questions the fetch asked for.
	 */
	private static function remember_short_size( $pool, $short_key, $size ) {
		if ( is_wp_error( $pool ) && 'not_enough_questions' === $pool->get_error_code() ) {
			set_transient( $short_key, $size, WEEK_IN_SECONDS );
		}
	}

	/**
	 * Error for a category and difficulty with fewer questions than asked for
	 *
	 * @return WP_Error
	 */
	private static function not_enough_questions() {
		return new \WP_Error(
			'not_enough_questions',
			__( 'API returned no questions', 'trivia-challenge-block' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Fetch questions, waiting out Open Trivia DB's rate limit once if refused
	 *
	 * Open Trivia DB serves one request per IP every 5 seconds, so a call right
	 * after another one (the probe before a smaller pool, or another visitor's
	 * quiz on a different category) is usually refused.
	 *
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @param int    $amount     Number of questions to request.
	 * @return array|WP_Error
	 */
	private static function fetch_with_retry( $category, $difficulty, $amount ) {
		$pool = self::fetch_from_api( $category, $difficulty, $amount );

		if ( is_wp_error( $pool ) && 'rate_limited' === $pool->get_error_code() ) {
			$wait = (int) apply_filters( 'trivia_challenge_rate_limit_wait', self::RATE_LIMIT_WAIT );
			if ( $wait > 0 ) {
				sleep( $wait );
			}
			$pool = self::fetch_from_api( $category, $difficulty, $amount );
		}

		return $pool;
	}

	/**
	 * Count the questions Open Trivia DB has for a category and difficulty
	 *
	 * The count covers every question type, so it is an upper bound for the
	 * multiple-choice questions the quiz uses. Returns 0 when unknown.
	 *
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @return int
	 */
	private static function count_available( $category, $difficulty ) {
		if ( ! self::CATEGORY_MAP[ $category ] ) {
			return 0;
		}

		$response = wp_remote_get(
			self::API_COUNT_URL . '?category=' . self::CATEGORY_MAP[ $category ],
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return 0;
		}

		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$field = 'any' === $difficulty ? 'total_question_count' : 'total_' . $difficulty . '_question_count';

		if ( ! is_array( $data ) || ! isset( $data['category_question_count'][ $field ] ) ) {
			return 0;
		}

		return absint( $data['category_question_count'][ $field ] );
	}

	/**
	 * Pick a random set of questions from a pool
	 *
	 * @param array  $pool       Formatted questions.
	 * @param string $difficulty Difficulty.
	 * @param int    $amount     Number of questions.
	 * @return array
	 */
	public static function pick_questions( $pool, $difficulty, $amount ) {
		$questions = array_values( $pool );
		shuffle( $questions );

		// Prefer long questions for hard mode when there are enough of them.
		if ( 'hard' === $difficulty ) {
			$long_questions = array_filter(
				$questions,
				function ( $q ) {
					return strlen( $q['q'] ) > 50;
				}
			);

			if ( count( $long_questions ) >= $amount ) {
				$questions = array_values( $long_questions );
			}
		}

		return array_slice( $questions, 0, $amount );
	}

	/**
	 * Fetch questions from external API
	 *
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @param int    $amount     Number of questions to request.
	 * @return array|WP_Error
	 */
	private static function fetch_from_api( $category, $difficulty, $amount ) {
		$url = self::API_BASE_URL . '?amount=' . $amount . '&type=multiple';

		if ( self::CATEGORY_MAP[ $category ] ) {
			$url .= '&category=' . self::CATEGORY_MAP[ $category ];
		}

		if ( 'any' !== $difficulty ) {
			$url .= '&difficulty=' . $difficulty;
		}

		// Make API request.
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'api_error',
				__( 'Failed to fetch questions from API', 'trivia-challenge-block' ),
				array( 'status' => 500 )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// Open Trivia DB response code 1: the category has fewer questions than asked for.
		if ( is_array( $data ) && isset( $data['response_code'] ) && 1 === $data['response_code'] ) {
			return self::not_enough_questions();
		}

		// Open Trivia DB response code 5: rate limited (one request per IP every 5 seconds).
		if ( is_array( $data ) && isset( $data['response_code'] ) && 5 === $data['response_code'] ) {
			return new \WP_Error(
				'rate_limited',
				__( 'API rate limit reached', 'trivia-challenge-block' ),
				array( 'status' => 500 )
			);
		}

		if ( ! $data || 0 !== $data['response_code'] || empty( $data['results'] ) ) {
			return new \WP_Error(
				'api_error',
				__( 'API returned no questions', 'trivia-challenge-block' ),
				array( 'status' => 500 )
			);
		}

		// Process and format questions.
		$questions = array();
		foreach ( $data['results'] as $item ) {
			$all_answers = array_merge( $item['incorrect_answers'], array( $item['correct_answer'] ) );
			shuffle( $all_answers );
			$correct_index = array_search( $item['correct_answer'], $all_answers, true );

			$questions[] = array(
				'q'          => html_entity_decode( $item['question'], ENT_QUOTES, 'UTF-8' ),
				'a'          => array_map(
					function ( $ans ) {
						return html_entity_decode( $ans, ENT_QUOTES, 'UTF-8' );
					},
					$all_answers
				),
				'correct'    => $correct_index,
				'difficulty' => $item['difficulty'],
			);
		}

		return $questions;
	}

	/**
	 * Transient name for a category and difficulty in the current cache generation
	 *
	 * Generation 0 (never cleared) keeps the original names, so existing pools
	 * stay valid after an update.
	 *
	 * @param string $type       'pool', 'small' or 'short'.
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @return string
	 */
	private static function cache_key( $type, $category, $difficulty ) {
		$generation = absint( get_option( self::CACHE_GEN_OPTION, 0 ) );
		$key        = 'trivia_challenge_' . $type . '_' . md5( $category . $difficulty );

		return $generation ? $key . '_' . $generation : $key;
	}

	/**
	 * Clear API cache
	 *
	 * With a persistent object cache, transients never reach the options table,
	 * so the delete below finds nothing there. Bumping the cache generation
	 * moves every pool to a new transient name instead; the old entries are
	 * never read again and expire on their own.
	 *
	 * @return WP_REST_Response
	 */
	public static function clear_cache() {
		global $wpdb;

		update_option( self::CACHE_GEN_OPTION, absint( get_option( self::CACHE_GEN_OPTION, 0 ) ) + 1 );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_trivia_challenge_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_trivia_challenge_' ) . '%'
			)
		);

		return new \WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Cache cleared successfully', 'trivia-challenge-block' ),
			),
			200
		);
	}
}
