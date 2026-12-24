<?php
/**
 * The playlist as an Elementor widget.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Repeater;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Playlist\Automatic;
use ImaginaPlayer\Playlist\Posts;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Rest\ListController;
use ImaginaPlayer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PlaylistWidget extends PlayerWidget {

	public function get_name(): string {
		return 'imagina-playlist';
	}

	public function get_title(): string {
		return __( 'Imagina Playlist', 'imagina-player' );
	}

	public function get_icon(): string {
		return 'eicon-post-list';
	}

	public function get_keywords(): array {
		return array( 'playlist', 'audio', 'tracks', 'album', 'podcast', 'imagina' );
	}

	protected function register_controls(): void {
		$this->start_controls_section(
			'tracks_section',
			array( 'label' => __( 'Tracks', 'imagina-player' ) )
		);

		$this->filling_controls();

		$items = new Repeater();
		$items->add_control( 'media', array( 'label' => __( 'Audio file', 'imagina-player' ), 'type' => Controls_Manager::MEDIA, 'media_types' => array( 'audio', 'video' ) ) );
		$items->add_control( 'url', array( 'label' => __( 'Or an address', 'imagina-player' ), 'type' => Controls_Manager::URL, 'options' => false, 'dynamic' => array( 'active' => true ), 'description' => __( 'Used when no file is chosen above.', 'imagina-player' ) ) );
		$items->add_control( 'title', array( 'label' => __( 'Title', 'imagina-player' ), 'type' => Controls_Manager::TEXT, 'dynamic' => array( 'active' => true ) ) );
		$items->add_control( 'artist', array( 'label' => __( 'Artist', 'imagina-player' ), 'type' => Controls_Manager::TEXT, 'dynamic' => array( 'active' => true ) ) );
		// Text, since a list inside a list is something Elementor does not have.
		$items->add_control( 'subtitles', array( 'label' => __( 'Subtitles or transcript (.vtt or .srt)', 'imagina-player' ), 'type' => Controls_Manager::URL, 'options' => false, 'description' => __( 'Upload it to the media library and paste its address.', 'imagina-player' ) ) );
		$items->add_control( 'srclang', array( 'label' => __( 'Their language code', 'imagina-player' ), 'type' => Controls_Manager::TEXT, 'placeholder' => 'es' ) );
		$items->add_control( 'chapters', array( 'label' => __( 'Chapters', 'imagina-player' ), 'type' => Controls_Manager::TEXTAREA, 'placeholder' => "0:00 …\n1:30 …", 'description' => __( 'One a line, starting with its time.', 'imagina-player' ) ) );

		$this->add_control(
			'items',
			array(
				'label'       => __( 'Tracks', 'imagina-player' ),
				'type'        => Controls_Manager::REPEATER,
				'fields'      => $items->get_controls(),
				'default'     => array(),
				'title_field' => '{{{ title || url.url || "Track" }}}',
				'condition'   => array( 'source' => '' ),
			)
		);

		$this->add_control( 'heading', array( 'label' => __( 'Heading', 'imagina-player' ), 'type' => Controls_Manager::TEXT, 'dynamic' => array( 'active' => true ) ) );

		$this->add_control(
			'heading_level',
			array(
				'label'     => __( 'Heading level', 'imagina-player' ),
				'type'      => Controls_Manager::SELECT,
				'default'   => '3',
				'options'   => array(
					'2' => 'H2',
					'3' => 'H3',
					'4' => 'H4',
					'5' => 'H5',
					'6' => 'H6',
				),
				'condition' => array( 'heading!' => '' ),
			)
		);

		$this->add_control(
			'layout',
			array(
				'label'   => __( 'Layout', 'imagina-player' ),
				'type'    => Controls_Manager::SELECT,
				'default' => 'list',
				'options' => array(
					'list'   => __( 'List', 'imagina-player' ),
					'grid'   => __( 'Grid', 'imagina-player' ),
					'side'   => __( 'Video with the list beside it', 'imagina-player' ),
					'rail'   => __( 'Video with a rail of thumbnails under it', 'imagina-player' ),
					'slider' => __( 'Video with a slider of cards under it', 'imagina-player' ),
				),
			)
		);

		$presets = array();

		foreach ( Settings::presets() as $key => $preset ) {
			$presets[ (string) $key ] = (string) ( $preset['label'] ?? $key );
		}

		$this->add_control(
			'preset',
			array(
				'label'   => __( 'Preset', 'imagina-player' ),
				'type'    => Controls_Manager::SELECT,
				'default' => Settings::DEFAULT_PRESET,
				'options' => $presets,
			)
		);

		$this->add_control( 'stations', array( 'label' => __( 'They are live radio stations', 'imagina-player' ), 'type' => Controls_Manager::SWITCHER, 'description' => __( 'Every one in the list. Each shows that it is live and what it is playing, and is dialled again when it drops.', 'imagina-player' ) ) );
		$this->add_control( 'course', array( 'label' => __( 'This list is a course', 'imagina-player' ), 'type' => Controls_Manager::SWITCHER, 'description' => __( 'Marks each lesson once watched, counts them, and carries on where the student stopped.', 'imagina-player' ) ) );
		$this->add_control( 'course_sequential', array( 'label' => __( 'One lesson at a time', 'imagina-player' ), 'type' => Controls_Manager::SWITCHER, 'condition' => array( 'course' => 'yes' ) ) );
		$this->lesson_control( array( 'course' => 'yes' ) );

		$this->end_controls_section();

		$this->access_controls();
	}

	/** Where the tracks come from: these, or what is found each time. */
	private function filling_controls(): void {
		$this->add_control(
			'source',
			array(
				'label'       => __( 'Where its tracks come from', 'imagina-player' ),
				'type'        => Controls_Manager::SELECT,
				// Its answers are sentences, cut short beside the label.
				'label_block' => true,
				'default'     => '',
				'options'     => array(
					''               => __( 'Chosen one by one', 'imagina-player' ),
					Automatic::POSTS => __( 'The posts of this site', 'imagina-player' ),
					Automatic::FEED  => __( 'A podcast or a YouTube channel', 'imagina-player' ),
				),
			)
		);

		$posts = array( 'source' => Automatic::POSTS );
		$any   = array( 'source!' => '' );

		$this->add_control(
			'feed',
			array(
				'label'       => __( 'Its address', 'imagina-player' ),
				'type'        => Controls_Manager::URL,
				'options'     => false,
				'description' => __( 'The podcast’s RSS feed, or the page of the YouTube channel or playlist. YouTube gives the latest fifteen videos.', 'imagina-player' ),
				'condition'   => array( 'source' => Automatic::FEED ),
			)
		);

		$this->add_control(
			'post_type',
			array(
				'label'     => __( 'Kind of post', 'imagina-player' ),
				'type'      => Controls_Manager::SELECT,
				'default'   => 'post',
				'options'   => Posts::types(),
				'condition' => $posts,
			)
		);

		$this->add_control(
			'terms',
			array(
				'label'       => __( 'Only from these categories', 'imagina-player' ),
				'type'        => Controls_Manager::SELECT2,
				'multiple'    => true,
				'label_block' => true,
				'options'     => self::terms(),
				'condition'   => $posts,
			)
		);

		$this->add_control(
			'order',
			array(
				'label'     => __( 'Order', 'imagina-player' ),
				'type'      => Controls_Manager::SELECT,
				'default'   => 'new',
				'options'   => array(
					'new'   => __( 'Newest first', 'imagina-player' ),
					'old'   => __( 'Oldest first', 'imagina-player' ),
					'title' => __( 'By title', 'imagina-player' ),
					'menu'  => __( 'By their “Order” field', 'imagina-player' ),
				),
				'condition' => $any,
			)
		);

		$this->add_control(
			'number',
			array(
				'label'     => __( 'How many at most', 'imagina-player' ),
				'type'      => Controls_Manager::NUMBER,
				'default'   => 10,
				'min'       => 1,
				'max'       => Automatic::MOST,
				'condition' => $any,
			)
		);

		$this->add_control(
			'field',
			array(
				'label'       => __( 'Custom field with the file', 'imagina-player' ),
				'type'        => Controls_Manager::TEXT,
				'description' => __( 'Only if the posts keep their file in a field, as with ACF or JetEngine: its name. Left empty, the first player in each post is used.', 'imagina-player' ),
				'condition'   => $posts,
			)
		);
	}

	/**
	 * The categories of every kind of post, for the panel. Controls are
	 * registered on the site too, where nobody chooses among them.
	 *
	 * @return array<int, string>
	 */
	private static function terms(): array {
		if ( ! is_admin() ) {
			return array();
		}

		$terms = array();

		foreach ( array_keys( Posts::types() ) as $type ) {
			foreach ( ListController::found( (string) $type, '', 200 ) as $term ) {
				$terms[ $term['id'] ] = $term['name'];
			}
		}

		return $terms;
	}

	public function attributes_from( array $settings ): array {
		$items = array();

		foreach ( is_array( $settings['items'] ?? null ) ? $settings['items'] : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$media = is_array( $row['media'] ?? null ) ? $row['media'] : array();
			$id    = (int) ( $media['id'] ?? 0 );
			$src   = (string) ( $media['url'] ?? '' );

			if ( 0 === $id && '' === $src ) {
				$src = self::url_from( $row['url'] ?? '' );
			}

			if ( 0 === $id && '' === $src ) {
				continue;
			}

			$items[] = array(
				'id'     => $id,
				'src'    => $src,
				'title'  => (string) ( $row['title'] ?? '' ),
				'artist' => (string) ( $row['artist'] ?? '' ),
				'tracks'   => Attributes::tracks_from_text( self::url_from( $row['subtitles'] ?? '' ), (string) ( $row['srclang'] ?? '' ) ),
				'chapters' => Attributes::chapters_from_text( (string) ( $row['chapters'] ?? '' ) ),
			);
		}

		return array(
			'source'   => (string) ( $settings['source'] ?? '' ),
			'feed'     => self::url_from( $settings['feed'] ?? '' ),
			'postType' => (string) ( $settings['post_type'] ?? '' ),
			'terms'    => (array) ( $settings['terms'] ?? array() ),
			'order'    => (string) ( $settings['order'] ?? '' ),
			'number'   => (int) ( $settings['number'] ?? 0 ),
			'field'    => (string) ( $settings['field'] ?? '' ),
			'items'   => $items,
			'heading' => (string) ( $settings['heading'] ?? '' ),
			'headingLevel' => (int) ( $settings['heading_level'] ?? 3 ),
			'layout'  => PlaylistRenderer::layout( (string) ( $settings['layout'] ?? 'list' ) ),
			'preset'  => (string) ( $settings['preset'] ?? 'default' ),
			'stations'         => self::switch_from( $settings, 'stations' ),
			'course'           => self::switch_from( $settings, 'course' ),
			'courseSequential' => self::switch_from( $settings, 'course_sequential' ),
			'completeLesson'   => self::switch_from( $settings, 'complete_lesson' ),
			// The widget's own id: it stays as lessons come and go.
			'courseKey'        => method_exists( $this, 'get_id' ) ? 'el' . (string) $this->get_id() : '',
		) + self::access_from( $settings );
	}

	public function markup( array $settings ): string {
		$html = ( new PlaylistRenderer() )->render( $this->attributes_from( $settings ) );

		return '' === $html ? '' : '<div class="imgp-block imgp-block--elementor">' . $html . '</div>';
	}
}
