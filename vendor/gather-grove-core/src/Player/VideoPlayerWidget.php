<?php
/**
 * The Elementor Video Player widget.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * `gg_video_player`, the name Courses registered it under, unchanged.
 */
final class VideoPlayerWidget extends MediaPlayerWidget {

	public function get_name(): string {
		return 'gg_video_player';
	}

	public function get_title(): string {
		return esc_html__( 'Video Player', 'gather-grove-core' );
	}

	public function get_icon(): string {
		return 'eicon-play';
	}

	protected function media_type(): string {
		return 'video';
	}
}
