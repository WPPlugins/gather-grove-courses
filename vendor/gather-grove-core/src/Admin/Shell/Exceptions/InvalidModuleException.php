<?php
/**
 * Thrown by Registry::add() when a module registration is malformed.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell\Exceptions;

defined( 'ABSPATH' ) || exit;

final class InvalidModuleException extends \InvalidArgumentException {}
