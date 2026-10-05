<?php
/**
 * The widgets Gather Grove ships, so a fresh site has something to place.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §6, wave 1 (Rob, 2026-10-05, decisions 4 and 5): flashcards,
 * hotspots, compare, steps. Chosen for the studios and teachers Gather Grove
 * serves. Each is one dependency-free script under `assets/js/interactive/`,
 * themed by GG tokens, keyboard operable, and saves its progress to the
 * member's account (§6.1).
 *
 * They register on the same hook as anybody else's, so a site can remove one
 * with `$registry->unregister( 'gg/compare' )` at a later priority.
 * Tier-neutral: whether a host surface offers them is that host's call.
 */
final class BuiltinWidgets {

	private function __construct() {
	}

	public static function register( WidgetRegistry $registry ): void {
		$provider = __( 'Gather Grove', 'gather-grove-core' );

		$registry->register(
			'gg/flashcards',
			array(
				'label'        => __( 'Flashcards', 'gather-grove-core' ),
				'description'  => __( 'Flip cards and rate yourself; the ones marked "again" come back.', 'gather-grove-core' ),
				'provider'     => $provider,
				'script'       => Assets::builtin_handle( 'gg/flashcards' ),
				'options'      => array(
					'cards'   => array(
						'type'   => 'items',
						'label'  => __( 'Cards', 'gather-grove-core' ),
						'max'    => 50,
						'min'    => 1,
						'fields' => array(
							'front' => array(
								'type'      => 'text',
								'label'     => __( 'Front', 'gather-grove-core' ),
								'maxlength' => 200,
							),
							'back'  => array(
								'type'      => 'html',
								'label'     => __( 'Back', 'gather-grove-core' ),
								'maxlength' => 1000,
							),
							'image' => array(
								'type'  => 'attachment',
								'media' => 'image',
								'label' => __( 'Image (optional)', 'gather-grove-core' ),
							),
						),
					),
					'shuffle' => array(
						'type'    => 'bool',
						'label'   => __( 'Shuffle the deck', 'gather-grove-core' ),
						'default' => true,
					),
				),
				'can_complete' => true,
				'has_state'    => true,
				'fallback'     => __( 'A set of flashcards. Enable JavaScript to use them.', 'gather-grove-core' ),
			)
		);

		$registry->register(
			'gg/hotspots',
			array(
				'label'        => __( 'Hotspots', 'gather-grove-core' ),
				'description'  => __( 'An image with numbered points; tap one to read its note.', 'gather-grove-core' ),
				'provider'     => $provider,
				'script'       => Assets::builtin_handle( 'gg/hotspots' ),
				'options'      => array(
					'image'  => array(
						'type'  => 'attachment',
						'media' => 'image',
						'label' => __( 'Image', 'gather-grove-core' ),
					),
					'points' => array(
						'type'   => 'items',
						'label'  => __( 'Points', 'gather-grove-core' ),
						'max'    => 30,
						'min'    => 1,
						'fields' => array(
							'x'     => array(
								'type'    => 'number',
								'label'   => __( 'Across, in percent', 'gather-grove-core' ),
								'min'     => 0,
								'max'     => 100,
								'step'    => 0.1,
								'default' => 50,
							),
							'y'     => array(
								'type'    => 'number',
								'label'   => __( 'Down, in percent', 'gather-grove-core' ),
								'min'     => 0,
								'max'     => 100,
								'step'    => 0.1,
								'default' => 50,
							),
							'title' => array(
								'type'  => 'text',
								'label' => __( 'Title', 'gather-grove-core' ),
							),
							'text'  => array(
								'type'      => 'html',
								'label'     => __( 'Note', 'gather-grove-core' ),
								'maxlength' => 1000,
							),
						),
					),
				),
				'can_complete' => true,
				'has_state'    => true,
				'fallback'     => __( 'An image with notes on its parts. Enable JavaScript to explore it.', 'gather-grove-core' ),
			)
		);

		$registry->register(
			'gg/compare',
			array(
				'label'        => __( 'Compare', 'gather-grove-core' ),
				'description'  => __( 'Before and after: drag between two images, or switch between two audio clips in sync.', 'gather-grove-core' ),
				'provider'     => $provider,
				'script'       => Assets::builtin_handle( 'gg/compare' ),
				'options'      => array(
					'mode'    => array(
						'type'    => 'select',
						'label'   => __( 'Compare', 'gather-grove-core' ),
						'choices' => array(
							'images' => __( 'Two images', 'gather-grove-core' ),
							'audio'  => __( 'Two audio clips', 'gather-grove-core' ),
						),
						'default' => 'images',
					),
					'a_label' => array(
						'type'    => 'text',
						'label'   => __( 'First label', 'gather-grove-core' ),
						'default' => __( 'Before', 'gather-grove-core' ),
					),
					'b_label' => array(
						'type'    => 'text',
						'label'   => __( 'Second label', 'gather-grove-core' ),
						'default' => __( 'After', 'gather-grove-core' ),
					),
					'a_image' => array(
						'type'  => 'attachment',
						'media' => 'image',
						'label' => __( 'First image', 'gather-grove-core' ),
					),
					'b_image' => array(
						'type'  => 'attachment',
						'media' => 'image',
						'label' => __( 'Second image', 'gather-grove-core' ),
					),
					'a_audio' => array(
						'type'  => 'attachment',
						'media' => 'audio',
						'label' => __( 'First clip', 'gather-grove-core' ),
					),
					'b_audio' => array(
						'type'  => 'attachment',
						'media' => 'audio',
						'label' => __( 'Second clip', 'gather-grove-core' ),
					),
				),
				'can_complete' => true,
				'has_state'    => true,
				'fallback'     => __( 'A before-and-after comparison. Enable JavaScript to use it.', 'gather-grove-core' ),
			)
		);

		$registry->register(
			'gg/steps',
			array(
				'label'        => __( 'Steps', 'gather-grove-core' ),
				'description'  => __( 'One step at a time, with next and back: a routine, a recipe, a setup.', 'gather-grove-core' ),
				'provider'     => $provider,
				'script'       => Assets::builtin_handle( 'gg/steps' ),
				'options'      => array(
					'steps' => array(
						'type'   => 'items',
						'label'  => __( 'Steps', 'gather-grove-core' ),
						'max'    => 30,
						'min'    => 1,
						'fields' => array(
							'title' => array(
								'type'  => 'text',
								'label' => __( 'Title', 'gather-grove-core' ),
							),
							'text'  => array(
								'type'      => 'html',
								'label'     => __( 'Text', 'gather-grove-core' ),
								'maxlength' => 2000,
							),
							'image' => array(
								'type'  => 'attachment',
								'media' => 'image',
								'label' => __( 'Image (optional)', 'gather-grove-core' ),
							),
						),
					),
				),
				'can_complete' => true,
				'has_state'    => true,
				'fallback'     => __( 'A step-by-step guide. Enable JavaScript to step through it.', 'gather-grove-core' ),
			)
		);
	}
}
