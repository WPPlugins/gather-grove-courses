<?php
/**
 * Elementor widget — Course Card (ADR 0008 widget 1).
 *
 * A single-course teaser: featured image, title, short description, a lesson-count
 * meta line, and a "View Course" CTA linking to the course permalink. Reads only
 * public course meta — no member context, no gate state — so it renders the same
 * for everyone (the funnel teaser, not an in-experience surface).
 *
 * @package GatherGrove\Courses\Elementor
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\Widgets;

use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\ImageControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\Excerpts;
use GatherGrove\Courses\Support\Kses;

defined( 'ABSPATH' ) || exit;

final class CourseCardWidget extends AbstractCoursesWidget {

	use ButtonControls;
	use EditorPreviewControls;
	use ImageControls;
	use LayoutControls;

	public function get_name(): string {
		return 'gg_course_card';
	}

	public function get_title(): string {
		return esc_html__( 'Course Card', 'gather-grove-courses' );
	}

	public function get_icon(): string {
		return 'eicon-post';
	}

	public function get_keywords(): array {
		return array_merge( parent::get_keywords(), array( 'card', 'teaser', 'catalog' ) );
	}

	/**
	 * Register the widget's content + style controls.
	 */
	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		$this->start_controls_section(
			'section_course',
			array(
				'label' => esc_html__( 'Course', 'gather-grove-courses' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$options = $this->course_options( esc_html__( '— Current / select a course —', 'gather-grove-courses' ) );

		$this->add_control(
			'course_id',
			array(
				'label'       => esc_html__( 'Course', 'gather-grove-courses' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => $options,
				'default'     => '0',
				'description' => esc_html__( 'Leave on "Current" to show the course of the page this widget sits on (e.g. a Theme Builder course template).', 'gather-grove-courses' ),
			)
		);

		foreach ( $this->element_toggles() as $key => $label ) {
			$this->add_control(
				$key,
				array(
					'label'        => $label,
					'type'         => \Elementor\Controls_Manager::SWITCHER,
					'label_on'     => esc_html__( 'Show', 'gather-grove-courses' ),
					'label_off'    => esc_html__( 'Hide', 'gather-grove-courses' ),
					'return_value' => 'yes',
					'default'      => 'yes',
				)
			);
		}

		$this->add_control(
			'button_text',
			array(
				'label'       => esc_html__( 'Button Text', 'gather-grove-courses' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'View Course', 'gather-grove-courses' ),
				'placeholder' => esc_html__( 'View Course', 'gather-grove-courses' ),
				'label_block' => true,
				'condition'   => array( 'show_button' => 'yes' ),
			)
		);

		$this->add_control(
			'excerpt_words',
			array(
				'label'     => esc_html__( 'Description Length (words)', 'gather-grove-courses' ),
				'type'      => \Elementor\Controls_Manager::NUMBER,
				'min'       => 0,
				'max'       => 100,
				'default'   => 24,
				'condition' => array( 'show_excerpt' => 'yes' ),
			)
		);

		$this->register_courses_palette_control();

		$this->end_controls_section();

		// Editor preview — lets the studio style the card without a real course.
		$this->start_controls_section(
			'section_editor_preview',
			array(
				'label' => esc_html__( 'Editor Preview', 'gather-grove-courses' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);
		$this->gg_register_editor_preview_controls( array( 'with_real_data' => false ) );
		$this->gg_register_interactive_state_control( array( 'states' => array( 'hover' ) ) );
		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// Layout → Card → Image → Title → Description → Meta → Button (outside-in).
		$this->start_controls_section(
			'section_layout',
			array(
				'label' => esc_html__( 'Layout', 'gather-grove-courses' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			)
		);
		$this->gg_register_layout_controls(
			array(
				'frame'     => $this->frame_args(),
				'container' => array(
					'key'      => 'content_alignment',
					'label'    => esc_html__( 'Content Alignment', 'gather-grove-courses' ),
					'selector' => '{{WRAPPER}} .gg-courses-card-widget',
					'mode'     => 'text',
					'default'  => 'left',
				),
				'items'     => array(
					array(
						'key'       => 'button_align',
						'label'     => esc_html__( 'Button', 'gather-grove-courses' ),
						'selector'  => '{{WRAPPER}} .gg-courses-card__button',
						'mode'      => 'self',
						'condition' => array( 'show_button' => 'yes' ),
					),
				),
			)
		);
		$this->end_controls_section();

		$this->start_controls_section(
			'section_card_style',
			array(
				'label' => esc_html__( 'Card', 'gather-grove-courses' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			)
		);
		$this->add_control(
			'card_background',
			array(
				'label'     => esc_html__( 'Background', 'gather-grove-courses' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .gg-courses-card-widget' => 'background-color: {{VALUE}};',
				),
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			array(
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-courses-card-widget',
			)
		);
		$this->add_responsive_control(
			'card_radius',
			array(
				'label'      => esc_html__( 'Border Radius', 'gather-grove-courses' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array(
						'min' => 0,
						'max' => 48,
					),
				),
				'selectors'  => array(
					'{{WRAPPER}} .gg-courses-card-widget' => 'border-radius: {{SIZE}}{{UNIT}}; overflow: hidden;',
				),
			)
		);
		$this->add_responsive_control(
			'card_padding',
			array(
				'label'      => esc_html__( 'Padding', 'gather-grove-courses' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array(
					'{{WRAPPER}} .gg-courses-card-widget' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => 'card_shadow',
				'selector' => '{{WRAPPER}} .gg-courses-card-widget',
			)
		);
		$this->end_controls_section();

		// Image.
		$this->start_controls_section(
			'section_image_style',
			array(
				'label'     => esc_html__( 'Featured Image', 'gather-grove-courses' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array( 'show_image' => 'yes' ),
			)
		);
		$this->gg_register_image_controls(
			array(
				'prefix'           => 'card_image',
				'selector'         => '{{WRAPPER}} img.gg-courses-card__img, {{WRAPPER}} .gg-courses-card__img--placeholder',
				'wrapper_selector' => '{{WRAPPER}} .gg-courses-card__media',
				'default_aspect'   => '16/9',
				'with_padding'     => false,
			)
		);
		$this->end_controls_section();

		// Title.
		$this->start_controls_section(
			'section_title_style',
			array(
				'label'     => esc_html__( 'Title', 'gather-grove-courses' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array( 'show_title' => 'yes' ),
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => 'title_typography',
				'selector' => '{{WRAPPER}} .gg-courses-card__title',
			)
		);
		$this->add_control(
			'title_color',
			array(
				'label'     => esc_html__( 'Colour', 'gather-grove-courses' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .gg-courses-card__title, {{WRAPPER}} .gg-courses-card__title a' => 'color: {{VALUE}};',
				),
			)
		);
		$this->end_controls_section();

		// Description.
		$this->start_controls_section(
			'section_excerpt_style',
			array(
				'label'     => esc_html__( 'Description', 'gather-grove-courses' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array( 'show_excerpt' => 'yes' ),
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => 'excerpt_typography',
				'selector' => '{{WRAPPER}} .gg-courses-card__excerpt',
			)
		);
		$this->add_control(
			'excerpt_color',
			array(
				'label'     => esc_html__( 'Colour', 'gather-grove-courses' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .gg-courses-card__excerpt' => 'color: {{VALUE}};',
				),
			)
		);
		$this->end_controls_section();

		// Meta.
		$this->start_controls_section(
			'section_meta_style',
			array(
				'label'     => esc_html__( 'Meta', 'gather-grove-courses' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array( 'show_meta' => 'yes' ),
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => 'meta_typography',
				'selector' => '{{WRAPPER}} .gg-courses-card__meta',
			)
		);
		$this->add_control(
			'meta_color',
			array(
				'label'     => esc_html__( 'Colour', 'gather-grove-courses' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .gg-courses-card__meta' => 'color: {{VALUE}};',
				),
			)
		);
		$this->end_controls_section();

		// Button.
		$this->start_controls_section(
			'section_button_style',
			array(
				'label'     => esc_html__( 'Button', 'gather-grove-courses' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array( 'show_button' => 'yes' ),
			)
		);
		$this->gg_register_button_controls(
			array(
				'prefix'    => 'button',
				'selector'  => '{{WRAPPER}} .gg-courses-card__button',
				'primary'   => true,
				'is_anchor' => true,
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Frame args pinned to the Courses widget-inner element (the Kit default
	 * targets Booking's wrapper).
	 *
	 * @return array<string, array<string, string>>
	 */
	private function frame_args(): array {
		return array(
			'max_width' => array( 'selector' => '{{WRAPPER}} .' . self::WRAPPER_BASE ),
			'align'     => array( 'selector' => '{{WRAPPER}} .' . self::WRAPPER_BASE ),
		);
	}

	/**
	 * The per-element show/hide toggles, in render order.
	 *
	 * @return array<string, string>
	 */
	private function element_toggles(): array {
		return array(
			'show_image'   => esc_html__( 'Featured Image', 'gather-grove-courses' ),
			'show_title'   => esc_html__( 'Title', 'gather-grove-courses' ),
			'show_excerpt' => esc_html__( 'Description', 'gather-grove-courses' ),
			'show_meta'    => esc_html__( 'Lesson Count', 'gather-grove-courses' ),
			'show_button'  => esc_html__( 'Button', 'gather-grove-courses' ),
		);
	}

	/**
	 * Render the course card (live), or an editor sample when no published course
	 * is resolved.
	 */
	protected function render(): void {
		$settings  = $this->get_settings_for_display();
		$course_id = $this->resolve_course_id( $settings );

		echo wp_kses( $this->wrapper_open( $settings, 'gg-courses-card-widget', $this->gg_interactive_state_class() ), Kses::allowed() );

		$post  = $course_id > 0 ? get_post( $course_id ) : null;
		$valid = $post instanceof \WP_Post
			&& CoursePostType::POST_TYPE === $post->post_type
			&& 'publish' === $post->post_status;

		if ( ! $valid ) {
			if ( $this->is_editor() ) {
				$this->render_sample( $settings );
			}
			echo '</div>';
			return;
		}

		$this->render_card(
			$settings,
			(string) get_the_title( $course_id ),
			(string) get_permalink( $course_id ),
			$this->course_excerpt( $post, (int) ( $settings['excerpt_words'] ?? 24 ) ),
			(int) $this->service( 'lessons.repository' )->published_lesson_count( $course_id ),
			(string) get_the_post_thumbnail_url( $course_id, 'large' )
		);

		echo '</div>';
	}

	/**
	 * Render one card body. Shared by the live render and the editor sample so the
	 * markup (and therefore every Style control) stays identical (Booking rule 9).
	 */
	private function render_card( array $settings, string $title, string $permalink, string $excerpt, int $lessons, string $image_url ): void {
		$show = static fn ( string $key ): bool => 'yes' === ( $settings[ $key ] ?? 'yes' );

		echo '<div class="gg-courses-card-widget">';

		if ( $show( 'show_image' ) ) {
			echo '<div class="gg-courses-card__media">';
			if ( '' !== $image_url ) {
				printf(
					'<img class="gg-courses-card__img" src="%s" alt="%s" loading="lazy" />',
					esc_url( $image_url ),
					esc_attr( $title )
				);
			} else {
				echo '<div class="gg-courses-card__img gg-courses-card__img--placeholder" aria-hidden="true"></div>';
			}
			echo '</div>';
		}

		if ( $show( 'show_title' ) && '' !== $title ) {
			if ( '' !== $permalink ) {
				printf(
					'<h3 class="gg-courses-card__title"><a href="%s">%s</a></h3>',
					esc_url( $permalink ),
					esc_html( $title )
				);
			} else {
				printf( '<h3 class="gg-courses-card__title">%s</h3>', esc_html( $title ) );
			}
		}

		if ( $show( 'show_excerpt' ) && '' !== $excerpt ) {
			printf( '<p class="gg-courses-card__excerpt">%s</p>', esc_html( $excerpt ) );
		}

		if ( $show( 'show_meta' ) ) {
			printf(
				'<p class="gg-courses-card__meta">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: number of lessons in the course. */
						_n( '%d lesson', '%d lessons', $lessons, 'gather-grove-courses' ),
						$lessons
					)
				)
			);
		}

		if ( $show( 'show_button' ) ) {
			$label = '' !== trim( (string) ( $settings['button_text'] ?? '' ) )
				? (string) $settings['button_text']
				: esc_html__( 'View Course', 'gather-grove-courses' );

			$href = '' !== $permalink ? $permalink : '#';
			printf(
				'<a class="gg-courses-btn gg-courses-btn--primary gg-courses-card__button" href="%s">%s</a>',
				esc_url( $href ),
				esc_html( $label )
			);
		}

		echo '</div>';
	}

	/**
	 * Editor sample shown when no (published) course is selected, so the studio can
	 * style every element of the card before wiring real content.
	 */
	private function render_sample( array $settings ): void {
		$this->render_card(
			$settings,
			esc_html__( 'Sunrise Vinyasa Foundations', 'gather-grove-courses' ),
			'#',
			esc_html__( 'A four-week journey into a grounded morning practice — breath, alignment, and a steady flow you can return to.', 'gather-grove-courses' ),
			12,
			''
		);
	}

	/**
	 * A trimmed, plain-text course description. Prefers the manual excerpt, else
	 * the content, capped at the configured word count.
	 */
	private function course_excerpt( \WP_Post $post, int $words ): string {
		return Excerpts::for_course( $post, $words );
	}
}
