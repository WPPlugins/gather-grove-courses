<?php
/**
 * The Elementor Audio Player widget.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * `gg_audio_player`, the name Courses registered it under, unchanged.
 */
final class AudioPlayerWidget extends MediaPlayerWidget {

	public function get_name(): string {
		return 'gg_audio_player';
	}

	public function get_title(): string {
		return esc_html__( 'Audio Player', 'gather-grove-core' );
	}

	public function get_icon(): string {
		return 'eicon-headphones';
	}

	protected function media_type(): string {
		return 'audio';
	}
}
