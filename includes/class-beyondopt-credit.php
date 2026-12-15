<?php
/**
 * Agency credit: a short "Made by Beyond Agency" line at the foot of the plugin screens and a
 * "Custom development" link in the plugins list. Nothing is shown on the public site.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Credit {

	const URL = 'https://www.beyondagency.cl/';

	/**
	 * Adds the link under the plugin description in the plugins list.
	 */
	public static function init() {
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/**
	 * Agency website with campaign tags, so visits from each plugin can be told apart.
	 *
	 * @param string $medium Where the link is shown.
	 * @return string
	 */
	private static function url( $medium ) {
		return add_query_arg(
			array(
				'utm_source'   => 'beyond-optimization',
				'utm_medium'   => $medium,
				'utm_campaign' => 'plugin-credit',
			),
			self::URL
		);
	}

	/**
	 * @param string[] $links Links under the plugin description.
	 * @param string   $file  Plugin file of the row.
	 * @return string[]
	 */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( BEYONDOPT_FILE ) === $file ) {
			$links[] = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
				esc_url( self::url( 'plugins-list' ) ),
				esc_html__( 'Custom development', 'beyond-optimization' )
			);
		}
		return $links;
	}

	/**
	 * Prints the credit line. Called at the end of each plugin screen.
	 */
	public static function render() {
		$url  = self::url( 'settings-page' );
		$link = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Beyond Agency</a>';
		?>
		<p class="beyond-credit">
			<?php
			/* translators: %s: agency name, linked to its website. */
			echo wp_kses( sprintf( __( 'Made by %s.', 'beyond-optimization' ), $link ), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) );
			?>
			<?php esc_html_e( 'Need custom WordPress development?', 'beyond-optimization' ); ?>
			<a class="beyond-credit-cta" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( "Let's talk", 'beyond-optimization' ); ?> <span aria-hidden="true">&rarr;</span></a>
		</p>
		<?php
	}
}
