<?php
/**
 * Allowed markup for helper output printed on the screens.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The tags and attributes helper output may carry, for wp_kses() at the point of output.
 */
final class Markup {

	/**
	 * What AxleUi::relative_time() prints: a time element, or a muted span when there is no time.
	 *
	 * Spelled out because older WordPress versions leave time out of wp_kses_post().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function time(): array {
		return array(
			'time' => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
			'span' => array(
				'class' => true,
			),
		);
	}
}
