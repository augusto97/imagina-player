<?php
/**
 * A lesson of a course plugin, finished by watching it.
 *
 * LearnDash, Tutor LMS, LifterLMS and Sensei each have a button for a student
 * to say that they are done. Here the player says it for them, once nine
 * tenths of the file has really been watched.
 *
 * Each plugin keeps the last word: a lesson with a quiz to pass, an assignment
 * to approve or a minimum time is not finished by watching a video, and each
 * one is asked in the way its own button asks it. What is answered is what the
 * plugin says afterwards, never what was asked of it.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Integrations;

use ImaginaPlayer\Support\Signature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Lessons {

	/** What the page's claim is signed for. */
	public const CONTEXT = 'lesson';

	/** As long as the nonce beside it lasts, and a night. */
	private const TTL = 2 * DAY_IN_SECONDS;

	/** What each one is called, by the name it has here. */
	private const NAMES = array(
		'learndash' => 'LearnDash',
		'tutor'     => 'Tutor LMS',
		'lifterlms' => 'LifterLMS',
		'sensei'    => 'Sensei LMS',
	);

	/** Which of them this site has, for the editor to offer it. */
	public static function here(): string {
		foreach ( array_keys( self::NAMES ) as $system ) {
			if ( self::has( $system ) ) {
				return self::NAMES[ $system ];
			}
		}

		return '';
	}

	/** Whose lesson a post is, or empty when it is none. */
	public static function system( int $post_id ): string {
		$type  = $post_id > 0 ? (string) get_post_type( $post_id ) : '';
		$found = '';

		if ( in_array( $type, array( 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			$found = self::has( 'learndash' ) ? 'learndash' : '';
		} elseif ( 'lesson' === $type ) {
			// The same name in all three, which is why there is never but one.
			foreach ( array( 'tutor', 'lifterlms', 'sensei' ) as $system ) {
				if ( self::has( $system ) ) {
					$found = $system;
					break;
				}
			}
		}

		/**
		 * Filter whose lesson a post is, to add another course plugin.
		 *
		 * Give it a name of its own here and finish the lesson in
		 * `imagina_player_complete_lesson`.
		 *
		 * @param string $found   One of the known ones, or empty.
		 * @param int    $post_id The post the player is in.
		 */
		return sanitize_key( (string) apply_filters( 'imagina_player_lesson_system', $found, $post_id ) );
	}

	/**
	 * What the page is told: a claim it can send back, and nothing when there
	 * is nothing to finish — not a lesson, nobody signed in, or done already.
	 */
	public static function claim( int $post_id ): string {
		$user   = get_current_user_id();
		$system = $user > 0 ? self::system( $post_id ) : '';

		if ( '' === $system || self::is_done( $system, $post_id, $user, self::course( $system, $post_id ) ) ) {
			return '';
		}

		return Signature::create(
			array(
				'post'   => $post_id,
				// A lesson of LearnDash may be in several courses, and which
				// one this is only the page knows.
				'course' => self::course( $system, $post_id ),
			),
			self::TTL,
			self::CONTEXT
		);
	}

	/**
	 * Finish it for whoever is signed in.
	 *
	 * @return array{done: bool, next: string} Whether it is, and where to go on.
	 */
	public static function complete( string $claim ): array {
		$claims = Signature::verify( $claim, self::CONTEXT );
		$user   = get_current_user_id();
		$post   = (int) ( $claims['post'] ?? 0 );
		$course = (int) ( $claims['course'] ?? 0 );
		$system = null !== $claims && $user > 0 ? self::system( $post ) : '';
		$no     = array(
			'done' => false,
			'next' => '',
		);

		if ( '' === $system ) {
			return $no;
		}

		if ( ! self::is_done( $system, $post, $user, $course ) ) {
			self::finish( $system, $post, $user, $course );

			if ( ! self::is_done( $system, $post, $user, $course ) ) {
				return $no;
			}

			/**
			 * A lesson was finished by watching it.
			 *
			 * @param int    $post   The lesson.
			 * @param int    $user   The student.
			 * @param string $system Whose lesson it is.
			 */
			do_action( 'imagina_player_lesson_completed', $post, $user, $system );
		}

		return array(
			'done' => true,
			'next' => esc_url_raw( self::next( $system, $post ) ),
		);
	}

	private static function has( string $system ): bool {
		return match ( $system ) {
			'learndash' => function_exists( 'learndash_process_mark_complete' ),
			'tutor'     => function_exists( 'tutor_utils' ) && is_callable( array( '\Tutor\Models\LessonModel', 'mark_lesson_complete' ) ),
			'lifterlms' => function_exists( 'llms_mark_complete' ),
			'sensei'    => function_exists( 'Sensei' ) && is_callable( array( '\Sensei_Utils', 'sensei_start_lesson' ) ),
			default     => false,
		};
	}

	private static function course( string $system, int $post ): int {
		return 'learndash' === $system && function_exists( 'learndash_get_course_id' ) ? (int) learndash_get_course_id( $post ) : 0;
	}

	private static function is_done( string $system, int $post, int $user, int $course ): bool {
		switch ( $system ) {
			case 'learndash':
				return function_exists( 'learndash_user_progress_is_step_complete' ) && (bool) learndash_user_progress_is_step_complete( $user, $course, $post );

			case 'tutor':
				return (bool) tutor_utils()->is_completed_lesson( $post, $user );

			case 'lifterlms':
				return (bool) llms_is_complete( $user, $post, 'lesson' );

			case 'sensei':
				return (bool) \Sensei_Utils::user_completed_lesson( $post, $user );
		}

		/**
		 * Whether a lesson of another course plugin is finished.
		 *
		 * @param bool   $done   Whether it is.
		 * @param int    $post   The lesson.
		 * @param int    $user   The student.
		 * @param string $system The name it was given.
		 */
		return (bool) apply_filters( 'imagina_player_lesson_is_complete', false, $post, $user, $system );
	}

	private static function finish( string $system, int $post, int $user, int $course ): void {
		switch ( $system ) {
			case 'learndash':
				// The quiz, the assignment, the timer and the lesson before
				// are its to look at: without being forced, it refuses.
				if (
					( ! function_exists( 'sfwd_lms_has_access' ) || sfwd_lms_has_access( $post, $user ) )
					&& ( ! function_exists( 'learndash_can_complete_step' ) || learndash_can_complete_step( $user, $post, $course ) )
				) {
					learndash_process_mark_complete( $user, $post, false, $course );
				}

				return;

			case 'tutor':
				// What its own button does, in the same order: the emails, the
				// drip and the course itself hang from these.
				if ( tutor_utils()->is_enrolled( tutor_utils()->get_course_id_by( 'lesson', $post ), $user ) && apply_filters( 'tutor_validate_lesson_complete', true, $user, $post ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Tutor's.
					do_action( 'tutor_lesson_completed_before', $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Tutor's.
					\Tutor\Models\LessonModel::mark_lesson_complete( $post, $user );
					self::keep_here();
					do_action( 'tutor_lesson_completed_email_after', $post, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Tutor's.
					do_action( 'tutor_lesson_completed_after', $post, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Tutor's.
				}

				return;

			case 'lifterlms':
				if ( llms_is_user_enrolled( $user, $post ) ) {
					// Its way in for others, which looks at the quiz first.
					do_action( 'llms_trigger_lesson_completion', $user, $post, 'imagina_player', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- LifterLMS's.
				}

				return;

			case 'sensei':
				$lesson = Sensei()->lesson;

				if (
					\Sensei_Course::is_user_enrolled( $lesson->get_course_id( $post ), $user )
					&& ! $lesson->lesson_has_quiz_with_questions_and_pass_required( $post )
					&& \Sensei_Lesson::is_prerequisite_complete( $post, $user )
				) {
					\Sensei_Utils::sensei_start_lesson( $post, $user, true );
				}

				return;
		}

		/**
		 * Finish a lesson of another course plugin.
		 *
		 * @param int    $post   The lesson.
		 * @param int    $user   The student.
		 * @param string $system The name it was given in `imagina_player_lesson_system`.
		 */
		do_action( 'imagina_player_complete_lesson', $post, $user, $system );
	}

	/**
	 * Tutor's own button is a form, and what follows it sends the browser to
	 * the next page and stops there. Nobody pressed a form here.
	 */
	private static function keep_here(): void {
		$hook = 'tutor_lesson_completed_after';

		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$run = $callback['function'];

				if ( is_array( $run ) && is_a( $run[0], '\TUTOR\Lesson', true ) ) {
					remove_action( $hook, $run, $priority );
				}
			}
		}
	}

	/** The address of the one after, or empty when it is the last. */
	private static function next( string $system, int $post ): string {
		$next = 0;

		switch ( $system ) {
			case 'learndash':
				return function_exists( 'learndash_next_post_link' ) ? (string) learndash_next_post_link( '', true, get_post( $post ) ) : '';

			case 'tutor':
				$next = (int) ( tutor_utils()->get_course_prev_next_contents_by_id( $post )->next_id ?? 0 );
				break;

			case 'lifterlms':
				$next = class_exists( '\LLMS_Lesson' ) ? (int) ( new \LLMS_Lesson( $post ) )->get_next_lesson() : 0;
				break;

			case 'sensei':
				$links = function_exists( 'sensei_get_prev_next_lessons' ) ? (array) sensei_get_prev_next_lessons( $post ) : array();

				return (string) ( $links['next']['url'] ?? '' );
		}

		return $next > 0 ? (string) get_permalink( $next ) : '';
	}
}
