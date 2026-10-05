<?php
/**
 * The Elementor "Interactive" widget.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

use Elementor\Controls_Manager;
use Elementor\Repeater;
use Elementor\Widget_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §1.4 and §7.2 (decision 4): any registered widget in an Elementor
 * layout. One **Widget** control picks it; every widget's options appear as
 * controls shown only while that widget is chosen ({@see ControlMap}), with
 * `items` as a Repeater and `attachment` as Media. The render goes through the
 * same {@see Renderer} as a lesson block or the shortcode.
 *
 * Saved progress is keyed `post:{post id}:{element id}`. Elementor's element
 * id is stable for the life of the element, so moving the widget up the page
 * keeps a member's place.
 *
 * Loaded only from {@see Interactive::register_elementor()}, after Elementor
 * itself, so `Widget_Base` always exists when this class does.
 */
final class ElementorWidget extends Widget_Base {

	public const NAME     = 'gg_interactive';
	public const CATEGORY = 'gather-grove';

	public function get_name(): string {
		return self::NAME;
	}

	public function get_title(): string {
		return esc_html__( 'Interactive', 'gather-grove-core' );
	}

	public function get_icon(): string {
		return 'eicon-apps';
	}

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
		return array( 'interactive', 'flashcards', 'hotspots', 'compare', 'steps', 'widget' );
	}

	/**
	 * Every widget's script, so the editor preview can mount whichever one
	 * the author picks without a reload.
	 *
	 * @return list<string>
	 */
	public function get_script_depends(): array {
		Assets::register();
		$handles = array( Assets::RUNTIME );
		foreach ( WidgetRegistry::all() as $widget ) {
			$handles[] = $widget['script'];
		}
		return array_values( array_unique( $handles ) );
	}

	/**
	 * @return list<string>
	 */
	public function get_style_depends(): array {
		Assets::register();
		$handles = array( Assets::STYLE );
		foreach ( WidgetRegistry::all() as $widget ) {
			if ( '' !== $widget['style'] ) {
				$handles[] = $widget['style'];
			}
		}
		return array_values( array_unique( $handles ) );
	}

	protected function register_controls(): void {
		$widgets = WidgetRegistry::all();

		$this->start_controls_section(
			'section_widget',
			array( 'label' => esc_html__( 'Interactive', 'gather-grove-core' ) )
		);

		$choices = array( '' => esc_html__( 'Choose a widget…', 'gather-grove-core' ) );
		foreach ( $widgets as $slug => $widget ) {
			$choices[ $slug ] = '' !== $widget['provider'] ? $widget['label'] . ' — ' . $widget['provider'] : $widget['label'];
		}

		$this->add_control(
			'widget',
			array(
				'label'   => esc_html__( 'Widget', 'gather-grove-core' ),
				'type'    => Controls_Manager::SELECT,
				'options' => $choices,
				'default' => '',
			)
		);

		foreach ( $widgets as $slug => $widget ) {
			foreach ( $widget['options'] as $key => $option ) {
				$args = $this->control_args( $option );
				if ( null === $args ) {
					continue;
				}
				$args['condition'] = array( 'widget' => $slug );
				$this->add_control( ControlMap::control_id( $slug, $key ), $args );
			}
		}

		$this->add_control(
			'caption',
			array(
				'label'       => esc_html__( 'Caption', 'gather-grove-core' ),
				'type'        => Controls_Manager::TEXT,
				'label_block' => true,
				'separator'   => 'before',
			)
		);

		$this->end_controls_section();
	}

	/**
	 * The Elementor control for one option, or null for a type it can't show.
	 *
	 * @param array<string, mixed> $option A normalised option.
	 * @return array<string, mixed>|null
	 */
	private function control_args( array $option ): ?array {
		$args = array( 'label' => '' !== $option['label'] ? $option['label'] : ' ' );
		if ( ! empty( $option['help'] ) ) {
			$args['description'] = $option['help'];
		}

		switch ( $option['type'] ) {
			case 'number':
				$args['type'] = Controls_Manager::NUMBER;
				foreach ( array( 'min', 'max', 'step' ) as $k ) {
					if ( null !== $option[ $k ] ) {
						$args[ $k ] = $option[ $k ];
					}
				}
				break;

			case 'select':
				$args['type']    = Controls_Manager::SELECT;
				$args['options'] = $option['choices'];
				break;

			case 'bool':
				$args['type']         = Controls_Manager::SWITCHER;
				$args['return_value'] = 'yes';
				if ( array_key_exists( 'default', $option ) ) {
					$args['default'] = $option['default'] ? 'yes' : '';
				}
				return $args;

			case 'html':
				$args['type'] = Controls_Manager::TEXTAREA;
				break;

			case 'attachment':
				$args['type']        = Controls_Manager::MEDIA;
				$args['media_types'] = array( $option['media'] );
				return $args;

			case 'items':
				$repeater = new Repeater();
				$title    = '';
				foreach ( $option['fields'] as $fkey => $field ) {
					$fargs = $this->control_args( $field );
					if ( null !== $fargs ) {
						$repeater->add_control( $fkey, $fargs );
						if ( '' === $title && 'text' === $field['type'] ) {
							$title = '{{{ ' . $fkey . ' }}}';
						}
					}
				}
				$args['type']   = Controls_Manager::REPEATER;
				$args['fields'] = $repeater->get_controls();
				if ( '' !== $title ) {
					$args['title_field'] = $title;
				}
				return $args;

			default: // text, note, list.
				$args['type']        = Controls_Manager::TEXT;
				$args['label_block'] = true;
				if ( 'list' === $option['type'] ) {
					$args['description'] = esc_html__( 'Separate items with commas.', 'gather-grove-core' );
				}
		}

		if ( array_key_exists( 'default', $option ) && ! is_array( $option['default'] ) ) {
			$args['default'] = $option['default'];
		}

		return $args;
	}

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$slug     = is_string( $settings['widget'] ?? null ) ? $settings['widget'] : '';
		$widget   = '' !== $slug ? WidgetRegistry::get( $slug ) : null;

		if ( null === $widget ) {
			if ( '' !== $slug && current_user_can( 'edit_posts' ) ) {
				echo wp_kses( Renderer::notice(), Renderer::allowed_html() );
			}
			return;
		}

		$config = Config::sanitize( $slug, ControlMap::config_from_settings( $slug, $settings, $widget['options'] ) ) ?? array();
		$post   = (int) get_the_ID();

		$html = Renderer::render(
			$slug,
			$config,
			array(
				'context' => $post > 0 ? StateContext::build( 'post', $post, (string) $this->get_id() ) : '',
				'block'   => (string) $this->get_id(),
				'caption' => (string) ( $settings['caption'] ?? '' ),
				'surface' => 'elementor',
			)
		);

		echo wp_kses( $html, Renderer::allowed_html() );
	}
}
