<?php

namespace AIOSEO\Plugin\Common\Models {

	#[\AllowDynamicProperties]
	class Post {

		/** @var array<int,array<string,mixed>> */
		public static array $rows = array();

		/** @var array<int,array<string,mixed>> */
		public static array $saves = array();

		private const COLUMNS = array(
			'title'               => 'title',
			'description'         => 'description',
			'canonical_url'       => 'canonical_url',
			'focus_keyword'       => 'focus_keyword',
			'og_title'            => 'og_title',
			'og_description'      => 'og_description',
			'twitter_title'       => 'twitter_title',
			'twitter_description' => 'twitter_description',
			'twitter_use_og'      => 'twitter_use_og',
			'default'             => 'robots_default',
			'noindex'             => 'robots_noindex',
			'nofollow'            => 'robots_nofollow',
			'primary_term'        => 'primary_term',
		);

		public static function getPost( $post_id ) {
			$post               = new self();
			$post->robots_default = true;
			$post->twitter_use_og = true;
			foreach ( self::$rows[ $post_id ] ?? array() as $column => $value ) {
				$post->$column = $value;
			}
			return $post;
		}

		public static function savePost( $post_id, $data ) {
			self::$saves[ $post_id ][] = $data;
			foreach ( $data as $key => $value ) {
				self::$rows[ $post_id ][ self::COLUMNS[ $key ] ] = empty( $value ) && ! is_bool( $value ) ? null : $value;
			}
		}
	}
}

namespace {

	if ( ! function_exists( 'aioseo' ) ) {
		function aioseo() {
			return (object) array(
				'access' => new class() {
					public function hasAccess( $capability ) {
						return current_user_can( $capability );
					}
				},
			);
		}
	}
}
