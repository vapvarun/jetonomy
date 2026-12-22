<?php
/**
 * Recent posts widget.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Widgets;

defined( 'ABSPATH' ) || exit;

class Recent_Posts_Widget extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			'jetonomy_recent_posts',
			__( 'Jetonomy: Recent Posts', 'jetonomy' ),
			array( 'description' => __( 'Display recent forum posts.', 'jetonomy' ) )
		);
	}

	public function widget( $args, $instance ): void {
		if ( ! \Jetonomy\Visibility::can_view_community() ) {
			return; // A private community shows outsiders no forum content, title included.
		}
		$count = absint( $instance['count'] ?? 5 ) ?: 5;
		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( ! empty( $instance['title'] ) ) {
			echo $args['before_title'] . esc_html( $instance['title'] ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo do_shortcode( '[jetonomy_recent_posts count="' . $count . '"]' );
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function form( $instance ): void {
		$title = $instance['title'] ?? __( 'Recent Discussions', 'jetonomy' );
		$count = $instance['count'] ?? 5;
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'jetonomy' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" value="<?php echo esc_attr( $title ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>"><?php esc_html_e( 'Number of posts:', 'jetonomy' ); ?></label>
			<input class="tiny-text" type="number" id="<?php echo esc_attr( $this->get_field_id( 'count' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'count' ) ); ?>" value="<?php echo esc_attr( $count ); ?>" min="1" max="20" />
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ): array {
		return array(
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
			'count' => absint( $new_instance['count'] ?? 5 ),
		);
	}
}
