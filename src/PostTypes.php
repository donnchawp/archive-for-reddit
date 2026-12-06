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
	const TAXONOMIES = array( self::SUBREDDIT, self::SOURCE, self::KIND );

	/**
	 * Runs $work with term counting deferred, so a job writing many items recounts each term it touched once, at
	 * the end, instead of after every write. Nested calls leave it to the outermost.
	 *
	 * @return mixed What $work returns.
	 */
	public static function deferring_term_counts( callable $work ) {
		if ( wp_defer_term_counting() ) {
			return $work();
		}
		wp_defer_term_counting( true );
		try {
			return $work();
		} finally {
			wp_defer_term_counting( false );
		}
	}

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
				// No wp-admin screens: the archive is read at /reddit-archive/ and written only by its jobs.
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				// Nobody creates, edits, deletes or publishes items through WordPress; Privacy refuses
				// edit_post and delete_post outright and narrows read_post to the item's author.
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'capabilities'        => array(
					'edit_posts'             => Plugin::CAP,
					'edit_private_posts'     => Plugin::CAP,
					'edit_published_posts'   => Plugin::CAP,
					'delete_posts'           => Plugin::CAP,
					'delete_private_posts'   => Plugin::CAP,
					'delete_published_posts' => Plugin::CAP,
					'create_posts'           => 'do_not_allow',
					'publish_posts'          => 'do_not_allow',
					'edit_others_posts'      => 'do_not_allow',
					'delete_others_posts'    => 'do_not_allow',
					'read_private_posts'     => 'do_not_allow',
				),
				// No editor: items aren't edited by hand, and an editor would make autosaves.
				'supports'            => array( 'title', 'author' ),
				'taxonomies'          => self::TAXONOMIES,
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
					// Terms are shared by every user's items: their names would tell one user what
					// another archived, so there's no term screen, meta box or tag search.
					'show_ui'            => false,
					'show_in_nav_menus'  => false,
					'capabilities'       => array(
						'manage_terms' => 'do_not_allow',
						'edit_terms'   => 'do_not_allow',
						'delete_terms' => 'do_not_allow',
						'assign_terms' => 'do_not_allow',
					),
					'show_in_rest'       => false,
					'hierarchical'       => false,
					'rewrite'            => false,
					'query_var'          => false,
				)
			);
		}
	}
}
