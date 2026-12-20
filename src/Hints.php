<?php
/**
 * The two hints of a flagged page: label, fix line and guide link (SPEC F4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * The words for each hint. The wording is SPEC F4's; the strings test and HintsTest keep it within Must never 4.
 */
final class Hints {

	const KEYS = array( 'shown-less', 'clicked-less' );

	/**
	 * Hint key to guide URL. Empty until a guide exists (SPEC §15 question 5): a key with no entry shows no link.
	 *
	 * @var array<string, string>
	 */
	const GUIDES = array();

	/**
	 * The short label shown in the What changed column.
	 *
	 * @param string $hint Hint key.
	 * @return string Label, or '' for an unknown key.
	 */
	public static function label( string $hint ): string {
		$labels = array(
			'shown-less'   => __( 'Shown less often in search', 'performant-content-decay-alerts' ),
			'clicked-less' => __( 'Shown as often, clicked less', 'performant-content-decay-alerts' ),
		);
		return $labels[ $hint ] ?? '';
	}

	/**
	 * The fix line that says what to look at next.
	 *
	 * @param string $hint Hint key.
	 * @return string Fix line, or '' for an unknown key.
	 */
	public static function fix( string $hint ): string {
		$fixes = array(
			'shown-less'   => __( 'It may rank lower than it did, or fewer people may be searching for this. Compare the two positions: if the position is worse, look at what ranks above the page now and bring it up to date. If the position held, demand may have fallen, and a rewrite may not bring the clicks back.', 'performant-content-decay-alerts' ),
			'clicked-less' => __( 'The results page may now answer the question itself, or another result may be drawing the click. Search for the page\'s main topic and look at what appears above it, then at your title and description.', 'performant-content-decay-alerts' ),
		);
		return $fixes[ $hint ] ?? '';
	}

	/**
	 * The "Learn more" address for a hint.
	 *
	 * @param string $hint Hint key.
	 * @return string|null URL, or null when the hint has no guide.
	 */
	public static function guide( string $hint ): ?string {
		/**
		 * The map, typed for PHPStan: the empty literal would be inferred as array{}.
		 *
		 * @var array<string, string>
		 */
		$guides = self::GUIDES;
		return $guides[ $hint ] ?? null;
	}
}
