<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The private reddit_item post type and its facets. Nothing here is public, searchable or in REST. */
class PostTypes {
	const ITEM      = 'reddit_item';
	const SUBREDDIT = 'reddit_subreddit';
	const SOURCE    = 'reddit_source';
	const KIND      = 'reddit_kind';

	public static function register(): void {
		register_post_type(
			self::ITEM,
			array(
				'labels'              => array(
					'name'          => __( 'Reddit items', 'archive-for-reddit' ),
					'singular_name' => __( 'Reddit item', 'archive-for-reddit' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'supports'            => array( 'title', 'editor', 'author' ),
				'taxonomies'          => array( self::SUBREDDIT, self::SOURCE, self::KIND ),
			)
		);

		$taxonomies = array(
			self::SUBREDDIT => __( 'Subreddits', 'archive-for-reddit' ),
			self::SOURCE    => __( 'Sources', 'archive-for-reddit' ),
			self::KIND      => __( 'Kinds', 'archive-for-reddit' ),
		);
		foreach ( $taxonomies as $taxonomy => $label ) {
			register_taxonomy(
				$taxonomy,
				self::ITEM,
				array(
					'label'              => $label,
					'public'             => false,
					'publicly_queryable' => false,
					'show_ui'            => true,
					'show_in_nav_menus'  => false,
					'show_in_rest'       => false,
					'hierarchical'       => false,
					'rewrite'            => false,
					'query_var'          => false,
				)
			);
		}
	}
}
