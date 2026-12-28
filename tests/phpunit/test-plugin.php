<?php
/**
 * Class Plugin_Test
 *
 * @package TriviaChallenge
 */

/**
 * Sample test case.
 */
class Plugin_Test extends WP_UnitTestCase {

	/**
	 * Test plugin is loaded
	 */
	public function test_plugin_loaded() {
		$this->assertTrue( defined( 'TRIVIA_CHALLENGE_BLOCK_VERSION' ) );
		$this->assertEquals( '2.0.0', TRIVIA_CHALLENGE_BLOCK_VERSION );
	}

	/**
	 * Test block is registered
	 */
	public function test_block_registered() {
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'trivia-challenge/quiz-block' ) );
	}

	/**
	 * Test REST API routes are registered
	 */
	public function test_rest_routes() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/trivia-challenge/v1/questions', $routes );
		$this->assertArrayHasKey( '/trivia-challenge/v1/clear-cache', $routes );
	}

	/**
	 * Test settings defaults
	 */
	public function test_settings_defaults() {
		$settings = \TriviaChallenge\Trivia_Challenge_Admin::get_default_settings();
		$this->assertIsArray( $settings );
		$this->assertEquals( 'mixed', $settings['default_category'] );
		$this->assertEquals( 'medium', $settings['default_difficulty'] );
		$this->assertEquals( 10, $settings['questions_per_quiz'] );
		$this->assertEquals( 20, $settings['timer_duration'] );
	}

	/**
	 * Hard mode returns the requested number of questions, even above 15
	 */
	public function test_hard_mode_returns_requested_amount() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$results = array();
			for ( $i = 0; $i < (int) $query['amount']; $i++ ) {
				$results[] = array(
					'question'          => 'Hard question number ' . $i . ' with enough words to count as long?',
					'correct_answer'    => 'Right',
					'incorrect_answers' => array( 'Wrong 1', 'Wrong 2', 'Wrong 3' ),
					'difficulty'        => 'hard',
				);
			}
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'response_code' => 0,
						'results'       => $results,
					)
				),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );

		$request = new WP_REST_Request( 'GET', '/trivia-challenge/v1/questions' );
		$request->set_param( 'category', 'science' );
		$request->set_param( 'difficulty', 'hard' );
		$request->set_param( 'amount', 20 );
		$response = \TriviaChallenge\Trivia_Challenge_API::get_questions( $request );

		remove_filter( 'pre_http_request', $fake_api, 10 );

		$data = $response->get_data();
		$this->assertCount( 20, $data['data'] );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
	}

	/**
	 * Build a fake Open Trivia DB reply for the pre_http_request filter
	 *
	 * @param array $results       Raw question results.
	 * @param int   $response_code Open Trivia DB response code.
	 * @return array
	 */
	private function fake_api_reply( $results, $response_code = 0 ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'response_code' => $response_code,
					'results'       => $results,
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Build a request for the questions route
	 *
	 * @param string $category   Category.
	 * @param string $difficulty Difficulty.
	 * @param int    $amount     Amount.
	 * @return WP_REST_Request
	 */
	private function questions_request( $category, $difficulty, $amount ) {
		$request = new WP_REST_Request( 'GET', '/trivia-challenge/v1/questions' );
		$request->set_param( 'category', $category );
		$request->set_param( 'difficulty', $difficulty );
		$request->set_param( 'amount', $amount );
		return $request;
	}

	/**
	 * Play Again gets a new selection from the cached pool, without a new API call
	 */
	public function test_replay_draws_new_questions_from_cached_pool() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$results = array();
			for ( $i = 0; $i < (int) $query['amount']; $i++ ) {
				$results[] = array(
					'question'          => 'Question ' . $i,
					'correct_answer'    => 'Right',
					'incorrect_answers' => array( 'Wrong 1', 'Wrong 2', 'Wrong 3' ),
					'difficulty'        => 'medium',
				);
			}
			return $this->fake_api_reply( $results );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );

		$first  = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'medium', 10 ) )->get_data();
		$second = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'medium', 10 ) )->get_data();

		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertCount( 1, $requested_urls );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
		$this->assertFalse( $first['cached'] );
		$this->assertTrue( $second['cached'] );
		$this->assertCount( 10, $first['data'] );
		$this->assertCount( 10, $second['data'] );
		$this->assertNotSame( wp_list_pluck( $first['data'], 'q' ), wp_list_pluck( $second['data'], 'q' ) );
	}

	/**
	 * Build a fake Open Trivia DB api_count.php reply
	 *
	 * @param int $count Questions at every difficulty.
	 * @return array
	 */
	private function fake_count_reply( $count ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'category_id'             => 20,
					'category_question_count' => array(
						'total_question_count'        => $count * 3,
						'total_easy_question_count'   => $count,
						'total_medium_question_count' => $count,
						'total_hard_question_count'   => $count,
					),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Build fake multiple-choice results
	 *
	 * @param int    $amount     Number of questions.
	 * @param string $difficulty Difficulty.
	 * @return array
	 */
	private function fake_results( $amount, $difficulty ) {
		$results = array();
		for ( $i = 0; $i < $amount; $i++ ) {
			$results[] = array(
				'question'          => 'Question ' . $i,
				'correct_answer'    => 'Right',
				'incorrect_answers' => array( 'Wrong 1', 'Wrong 2', 'Wrong 3' ),
				'difficulty'        => $difficulty,
			);
		}
		return $results;
	}

	/**
	 * A category with fewer questions than a full pool caches the most it has
	 *
	 * So Play Again still draws a new selection instead of reshuffling one quiz.
	 */
	public function test_small_category_caches_largest_pool_it_can_fill() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			if ( false !== strpos( $url, 'api_count.php' ) ) {
				return $this->fake_count_reply( 30 );
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( (int) $query['amount'] > 30 ) {
				return $this->fake_api_reply( array(), 1 );
			}
			return $this->fake_api_reply( $this->fake_results( (int) $query['amount'], 'easy' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		$first  = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();
		$second = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();

		// Once the pool expires, the next fetch goes straight to the size that worked.
		delete_transient( 'trivia_challenge_pool_' . md5( 'mythology' . 'easy' ) );
		$third = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertCount( 10, $first['data'] );
		$this->assertCount( 10, $second['data'] );
		$this->assertCount( 10, $third['data'] );
		$this->assertTrue( $second['cached'] );
		$this->assertCount( 30, get_transient( 'trivia_challenge_pool_' . md5( 'mythology' . 'easy' ) ) );
		$this->assertNotSame( wp_list_pluck( $first['data'], 'q' ), wp_list_pluck( $second['data'], 'q' ) );
		$this->assertCount( 4, $requested_urls );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
		$this->assertStringContainsString( 'api_count.php?category=20', $requested_urls[1] );
		$this->assertStringContainsString( 'amount=30', $requested_urls[2] );
		$this->assertStringContainsString( 'amount=30', $requested_urls[3] );
	}

	/**
	 * A small category still gets a quiz when its question count is unknown
	 */
	public function test_small_category_falls_back_to_quiz_size() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			if ( false !== strpos( $url, 'api_count.php' ) ) {
				return new WP_Error( 'http_request_failed', 'Count unavailable' );
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( (int) $query['amount'] > 20 ) {
				return $this->fake_api_reply( array(), 1 );
			}
			return $this->fake_api_reply( $this->fake_results( (int) $query['amount'], 'easy' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		$first = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();

		// Once the pool expires, the next fetch goes straight to the quiz size.
		delete_transient( 'trivia_challenge_pool_' . md5( 'mythology' . 'easy' ) );
		$second = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertCount( 10, $first['data'] );
		$this->assertCount( 10, $second['data'] );
		$this->assertCount( 4, $requested_urls );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
		$this->assertStringContainsString( 'api_count.php', $requested_urls[1] );
		$this->assertStringContainsString( 'amount=10', $requested_urls[2] );
		$this->assertStringContainsString( 'amount=10', $requested_urls[3] );
	}

	/**
	 * A quiz larger than a small category can fill is refused from then on without another API call
	 *
	 * Otherwise every request for it calls Open Trivia DB again, and when rate
	 * limited holds the PHP worker for the retry wait.
	 */
	public function test_size_a_small_category_cannot_fill_is_not_fetched_again() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			if ( false !== strpos( $url, 'api_count.php' ) ) {
				return $this->fake_count_reply( 30 );
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( (int) $query['amount'] > 30 ) {
				return $this->fake_api_reply( array(), 1 );
			}
			return $this->fake_api_reply( $this->fake_results( (int) $query['amount'], 'easy' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		\TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) );
		$calls_after_pool = count( $requested_urls );

		$first_large     = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 50 ) );
		$calls_after_one = count( $requested_urls );
		$second_large    = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 50 ) );
		$small           = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'easy', 10 ) )->get_data();

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertSame( 3, $calls_after_pool );
		$this->assertSame( 4, $calls_after_one );
		$this->assertSame( 'not_enough_questions', $first_large->get_error_code() );
		$this->assertSame( 'not_enough_questions', $second_large->get_error_code() );
		$this->assertCount( 10, $small['data'] );
		$this->assertTrue( $small['cached'] );
		$this->assertCount( 4, $requested_urls );
	}

	/**
	 * A small category still gets real questions when the retry is rate limited
	 */
	public function test_small_category_retries_after_rate_limit() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			if ( false !== strpos( $url, 'api_count.php' ) ) {
				return $this->fake_count_reply( 12 );
			}
			$requested_urls[] = $url;
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( (int) $query['amount'] > 12 ) {
				return $this->fake_api_reply( array(), 1 );
			}
			// The call right after the probe is refused, as Open Trivia DB does within 5 seconds.
			if ( 2 === count( $requested_urls ) ) {
				return $this->fake_api_reply( array(), 5 );
			}
			return $this->fake_api_reply( $this->fake_results( (int) $query['amount'], 'medium' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		$response = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'mythology', 'medium', 10 ) );

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertCount( 10, $response->get_data()['data'] );
		$this->assertCount( 3, $requested_urls );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
		$this->assertStringContainsString( 'amount=12', $requested_urls[1] );
		$this->assertStringContainsString( 'amount=12', $requested_urls[2] );
	}

	/**
	 * A cold pool fetched inside Open Trivia DB's rate limit waits and retries once
	 */
	public function test_full_pool_retries_after_rate_limit() {
		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			// The first request is refused, as when another quiz fetched less than 5 seconds ago.
			if ( 1 === count( $requested_urls ) ) {
				return $this->fake_api_reply( array(), 5 );
			}
			return $this->fake_api_reply( $this->fake_results( 50, 'medium' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		$response = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'medium', 10 ) );

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertCount( 10, $response->get_data()['data'] );
		$this->assertCount( 2, $requested_urls );
		$this->assertStringContainsString( 'amount=50', $requested_urls[0] );
		$this->assertStringContainsString( 'amount=50', $requested_urls[1] );
	}

	/**
	 * A category with a remembered pool size also retries once when rate limited
	 */
	public function test_known_size_pool_retries_after_rate_limit() {
		// As a previous fetch would leave it: this pair fills at most 12 questions.
		set_transient( 'trivia_challenge_small_' . md5( 'geographymedium' ), 12, WEEK_IN_SECONDS );

		$requested_urls = array();
		$fake_api       = function ( $pre, $args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			if ( 1 === count( $requested_urls ) ) {
				return $this->fake_api_reply( array(), 5 );
			}
			return $this->fake_api_reply( $this->fake_results( 12, 'medium' ) );
		};
		add_filter( 'pre_http_request', $fake_api, 10, 3 );
		add_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );

		$response = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'geography', 'medium', 10 ) );

		remove_filter( 'trivia_challenge_rate_limit_wait', '__return_zero' );
		remove_filter( 'pre_http_request', $fake_api, 10 );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertCount( 10, $response->get_data()['data'] );
		$this->assertCount( 2, $requested_urls );
		$this->assertStringContainsString( 'amount=12', $requested_urls[0] );
		$this->assertStringContainsString( 'amount=12', $requested_urls[1] );
	}

	/**
	 * Two blocks on one page each render their own settings, with no shared id
	 */
	public function test_each_block_renders_its_own_settings() {
		$science = render_block(
			array(
				'blockName'    => 'trivia-challenge/quiz-block',
				'attrs'        => array(
					'defaultCategory'  => 'science',
					'questionsPerQuiz' => 5,
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$history = render_block(
			array(
				'blockName'    => 'trivia-challenge/quiz-block',
				'attrs'        => array( 'defaultCategory' => 'history' ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		foreach ( array( $science, $history ) as $html ) {
			$this->assertStringNotContainsString( 'id="trivia-challenge-root"', $html );
			$this->assertStringContainsString( 'class="trivia-challenge-root"', $html );
		}

		preg_match( '/data-settings="([^"]*)"/', $science, $science_match );
		preg_match( '/data-settings="([^"]*)"/', $history, $history_match );
		$science_settings = json_decode( html_entity_decode( $science_match[1], ENT_QUOTES ), true );
		$history_settings = json_decode( html_entity_decode( $history_match[1], ENT_QUOTES ), true );

		$this->assertSame( 'science', $science_settings['defaultCategory'] );
		$this->assertSame( 5, $science_settings['questionsPerQuiz'] );
		$this->assertSame( 'history', $history_settings['defaultCategory'] );
		$this->assertSame( 10, $history_settings['questionsPerQuiz'] );
	}

	/**
	 * The admin settings become the block's attribute defaults
	 */
	public function test_admin_settings_become_block_defaults() {
		update_option(
			'trivia_challenge_settings',
			array(
				'default_category'   => 'history',
				'default_difficulty' => 'hard',
				'questions_per_quiz' => 15,
				'timer_duration'     => 30,
			)
		);

		$metadata = \TriviaChallenge\Trivia_Challenge_Block::get_instance()->apply_admin_defaults(
			wp_json_file_decode( TRIVIA_CHALLENGE_BLOCK_PATH . 'build/block.json', array( 'associative' => true ) )
		);

		$this->assertSame( 'history', $metadata['attributes']['defaultCategory']['default'] );
		$this->assertSame( 'hard', $metadata['attributes']['defaultDifficulty']['default'] );
		$this->assertSame( 15, $metadata['attributes']['questionsPerQuiz']['default'] );
		$this->assertSame( 30, $metadata['attributes']['timerDuration']['default'] );
		$this->assertTrue( $metadata['attributes']['showTimer']['default'] );

		delete_option( 'trivia_challenge_settings' );
	}

	/**
	 * An unknown category or difficulty in the option keeps the block.json default
	 */
	public function test_invalid_admin_values_keep_block_json_defaults() {
		update_option(
			'trivia_challenge_settings',
			array(
				'default_category'   => 'not-a-category',
				'default_difficulty' => 'impossible',
			)
		);

		$metadata = \TriviaChallenge\Trivia_Challenge_Block::get_instance()->apply_admin_defaults(
			wp_json_file_decode( TRIVIA_CHALLENGE_BLOCK_PATH . 'build/block.json', array( 'associative' => true ) )
		);

		$this->assertSame( 'mixed', $metadata['attributes']['defaultCategory']['default'] );
		$this->assertSame( 'medium', $metadata['attributes']['defaultDifficulty']['default'] );

		delete_option( 'trivia_challenge_settings' );
	}

	/**
	 * A block renders the admin defaults for attributes it has not saved, and keeps saved ones
	 */
	public function test_render_uses_admin_defaults_for_unsaved_attributes() {
		update_option(
			'trivia_challenge_settings',
			array(
				'default_category'   => 'history',
				'questions_per_quiz' => 15,
			)
		);
		unregister_block_type( 'trivia-challenge/quiz-block' );
		\TriviaChallenge\Trivia_Challenge_Block::get_instance()->register_block();

		$html = render_block(
			array(
				'blockName'    => 'trivia-challenge/quiz-block',
				'attrs'        => array( 'questionsPerQuiz' => 5 ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		preg_match( '/data-settings="([^"]*)"/', $html, $match );
		$settings = json_decode( html_entity_decode( $match[1], ENT_QUOTES ), true );

		$this->assertSame( 'history', $settings['defaultCategory'] );
		$this->assertSame( 5, $settings['questionsPerQuiz'] );

		delete_option( 'trivia_challenge_settings' );
		unregister_block_type( 'trivia-challenge/quiz-block' );
		\TriviaChallenge\Trivia_Challenge_Block::get_instance()->register_block();
	}

	/**
	 * The question pool is cached for the admin cache duration, in hours
	 */
	public function test_cache_duration_setting_sets_pool_expiry() {
		update_option( 'trivia_challenge_settings', array( 'cache_duration' => 24 ) );
		delete_transient( 'trivia_challenge_pool_' . md5( 'geographyeasy' ) );

		$results = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$results[] = array(
				'question'          => 'Geography question ' . $i . '?',
				'correct_answer'    => 'Right',
				'incorrect_answers' => array( 'Wrong 1', 'Wrong 2', 'Wrong 3' ),
				'difficulty'        => 'easy',
			);
		}
		$fake_api = function () use ( $results ) {
			return $this->fake_api_reply( $results );
		};
		$duration = null;
		$capture  = function ( $seconds ) use ( &$duration ) {
			$duration = $seconds;
			return $seconds;
		};
		add_filter( 'pre_http_request', $fake_api );
		add_filter( 'trivia_challenge_api_cache_duration', $capture );

		\TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'geography', 'easy', 10 ) );

		remove_filter( 'pre_http_request', $fake_api );
		remove_filter( 'trivia_challenge_api_cache_duration', $capture );
		delete_option( 'trivia_challenge_settings' );

		$this->assertSame( 24 * HOUR_IN_SECONDS, $duration );
	}

	/**
	 * Clear Cache makes the next request fetch a fresh pool, even when
	 * transients live in a persistent object cache instead of wp_options
	 */
	public function test_clear_cache_with_object_cache_fetches_fresh_pool() {
		$requests = 0;
		$fake_api = function () use ( &$requests ) {
			$requests++;
			return $this->fake_api_reply( $this->fake_results( 50, 'easy' ) );
		};
		add_filter( 'pre_http_request', $fake_api );
		$was_external = wp_using_ext_object_cache( true );

		$first = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'easy', 10 ) )->get_data();
		$clear = \TriviaChallenge\Trivia_Challenge_API::clear_cache()->get_data();
		$after = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'easy', 10 ) )->get_data();
		$again = \TriviaChallenge\Trivia_Challenge_API::get_questions( $this->questions_request( 'history', 'easy', 10 ) )->get_data();

		wp_using_ext_object_cache( $was_external );
		remove_filter( 'pre_http_request', $fake_api );
		delete_option( 'trivia_challenge_cache_gen' );

		$this->assertFalse( $first['cached'] );
		$this->assertTrue( $clear['success'] );
		$this->assertFalse( $after['cached'] );
		$this->assertTrue( $again['cached'] );
		$this->assertSame( 2, $requests );
	}
}
