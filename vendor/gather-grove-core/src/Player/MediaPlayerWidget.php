<?php
/**
 * The Elementor Video Player and Audio Player widgets' shared body.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use GatherGrove\Core\Elementor\Kit\PaletteControls;

defined( 'ABSPATH' ) || exit;

/**
 * Moved from Courses' `AbstractMediaPlayerWidget` (core 0.74.0, spec Part 3
 * §3.3). **Everything a saved page depends on is unchanged**: the widget
 * names (`gg_video_player`, `gg_audio_player`), the control ids (`media_url`,
 * `gg_palette`), the wrapper classes and the palette marker, so a page built
 * with Courses' widget renders identically with this one.
 *
 * Registered only while `gather_grove/player/elementor_widgets` is true. Core
 * turns it on for no one: a plugin that offers the widgets says so, and a
 * plugin still shipping its own copy keeps them off, so a widget name is
 * never registered twice.
 */
abstract class MediaPlayerWidget extends Widget_Base {

	use PaletteControls;

	public const CATEGORY        = 'gather-grove';
	private const WRAPPER_BASE   = 'gg-courses-widget-inner gg-courses-media-widget';
	private const PALETTE_MARKER = 'gg-courses--gg';

	abstract protected function media_type(): string;

	/**
	 * @return list<string>
	 */
	public function get_categories(): array {
		return array( self::CATEGORY );
	}

	/**
	 * @return list<string>
	 */
	public function get_keywords(): array {
		return array( 'gather grove', 'media', 'player', $this->media_type(), 'playback', 'speed' );
	}

	/**
	 * @return list<string>
	 */
	public function get_style_depends(): array {
		Assets::register();
		return array( Assets::HANDLE );
	}

	/**
	 * @return list<string>
	 */
	public function get_script_depends(): array {
		Assets::register();
		return array( Assets::HANDLE );
	}

	protected function register_controls(): void {
		$this->start_controls_section(
			'section_content',
			array(
				'label' => esc_html__( 'Media', 'gather-grove-core' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'media_url',
			array(
				'label'       => esc_html__( 'File or URL', 'gather-grove-core' ),
				'type'        => Controls_Manager::MEDIA,
				'media_types' => array( $this->media_type() ),
				'description' => esc_html__( 'Choose a file from your media library, or paste a direct link to one. YouTube and Vimeo links work too, but they play in that service\'s own player: the Gather Grove controls, including playback speed, only apply to files you host yourself.', 'gather-grove-core' ),
			)
		);

		$this->gg_register_palette_control(
			array(
				'description' => esc_html__( 'Inherit the page brand, use the Gather Grove default, or apply a named palette to this widget.', 'gather-grove-core' ),
			)
		);

		$this->end_controls_section();
	}

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$media    = is_array( $settings['media_url'] ?? null ) ? $settings['media_url'] : array();
		$url      = esc_url_raw( trim( (string) ( $media['url'] ?? '' ) ) );
		$allowed  = Renderer::allowed_html();

		echo wp_kses(
			self::gg_widget_wrapper_open(
				$settings,
				array(
					'base'   => self::WRAPPER_BASE,
					'marker' => self::PALETTE_MARKER,
				)
			),
			array(
				'div' => array(
					'class' => true,
					'style' => true,
				),
			)
		);

		if ( '' === $url ) {
			// Visible on the canvas so the studio can see what they're choosing a
			// file for; nothing at all on the published page.
			if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
				echo '<p class="gg-courses-media-widget__empty">' . esc_html__( 'Choose a file to play.', 'gather-grove-core' ) . '</p>';
			}
			echo '</div>';
			return;
		}

		$type = $this->media_type();
		echo wp_kses( Renderer::render( $url, $type, array( 'wrapper_class' => 'gg-courses-lesson__' . $type ) ), $allowed );
		echo '</div>';
	}
}
